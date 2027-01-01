<?php

namespace App\AiSales;

/**
 * Reliable inbound synchronization (Phase 5A-1).
 *
 * Replaces the descending latest-N scan, which silently
 * lost replies pushed out of the window and discarded
 * unmatched mail without a trace.
 *
 * Flow per run (bounded by $limit per batch):
 * 1. Read folder UIDVALIDITY/UIDNEXT. First sync (or a
 *    UIDVALIDITY reset) records a bootstrap boundary:
 *    older mail is historical, newer mail is active.
 * 2. Retry due PENDING/FAILED events of this mailbox
 *    from the durable log (crash recovery, including
 *    events from previous UIDVALIDITY namespaces;
 *    cursor never moves backward).
 * 3. Fetch active messages by ascending UID after the
 *    durable cursor. Each message is persisted as an
 *    event and the cursor advances in the same
 *    transaction, before any matching decision.
 * 4. Process each persisted event with the existing
 *    matching rules. Unmatched, ambiguous or malformed
 *    events are quarantined durably; transient failures
 *    stay FAILED with bounded retry.
 * 5. Ingest one bounded historical batch below the
 *    bootstrap boundary as HISTORICAL events. They
 *    never generate drafts, change lead stages or
 *    replay commercial actions.
 *
 * Bootstrap is fail-closed: first sync and UIDVALIDITY
 * resets require a valid UIDNEXT boundary, otherwise
 * the run fails with a controlled diagnostic and no
 * commercial effect. Every fetch is verified against
 * the expected UIDVALIDITY namespace, and the outcome
 * is reported honestly as success, partial (some
 * errors, sync completed) or failure (sync aborted),
 * with the controlled error category persisted in
 * sales_mailbox_sync_state.last_error.
 *
 * No database transaction is held open during IMAP
 * operations. Messages are never deleted, moved,
 * expunged or marked read by this processor.
 *
 * Phase 5A-2: every active event is classified
 * deterministically (SalesInboundClassifier, no AI)
 * before any commercial transition. Only a matched
 * COMMERCIAL_REPLY from the expected sender enters
 * the reply lifecycle (lead REPLIED + AI draft job).
 * Auto-replies, out-of-office, bounces and opt-outs
 * are routed without drafts or stage changes;
 * opt-outs and bounces create a reversible
 * communication hold pending operator review. A DSN
 * is never authenticated - quoting our outbound
 * Message-ID and naming the exact recipient proves
 * nothing - so inbound mail alone never suppresses;
 * only an authorized operator confirming in review
 * registers permanent suppression, with the reason
 * of the event (hard bounce stays HARD_BOUNCE).
 * Ambiguous/unclassified events are quarantined for
 * human review. Historical events are classified for
 * visibility but never routed or replayed.
 */
class SalesMailboxProcessor
{
    public const MAX_EVENT_ATTEMPTS = 5;
    public const MAX_BODY_CHARS = 100000;
    public const MAX_HEADER_CHARS = 1000;

    private SalesAiDraftJobRepository $draftJobs;

    private SalesOperationalNotifier $notifier;

    private SalesInboundEventRepository $events;

    private SalesInboundClassifier $classifier;

    private SalesCommunicationHoldRepository $holds;

    public function __construct(
        private SalesInboundMailbox $mailbox,
        private SalesMessageRepository $messages,
        private SalesConversationRepository $conversations,
        private SalesContactRepository $contacts,
        private SalesMessageService $service,
        ?SalesAiDraftJobRepository $draftJobs = null,
        ?SalesOperationalNotifier $notifier = null,
        ?SalesInboundEventRepository $events = null,
        ?SalesInboundClassifier $classifier = null,
        ?SalesCommunicationHoldRepository $holds = null,
        ?SalesOutreachJobRepository $suppressions = null
    ) {
        $this->draftJobs = $draftJobs
            ?? new SalesAiDraftJobRepository();
        $this->notifier = $notifier
            ?? new SalesOperationalNotifier();
        $this->events = $events
            ?? new SalesInboundEventRepository();
        $this->classifier = $classifier
            ?? new SalesInboundClassifier();
        $this->holds = $holds
            ?? new SalesCommunicationHoldRepository();
        // $suppressions is accepted for constructor
        // compatibility only: inbound routing never
        // suppresses anymore (see routeHardBounce()).
        unset($suppressions);
    }

    public function process(
        int $limit = 30,
        bool $dryRun = true
    ): array {
        if ($limit < 1 || $limit > 100) {
            throw new \InvalidArgumentException(
                "Limit must be between 1 and 100."
            );
        }

        $stats = [
            "scanned" => 0,
            "matched" => 0,
            "processed" => 0,
            "skipped" => 0,
            "ingested" => 0,
            "historical" => 0,
            "quarantined" => 0,
            "duplicates" => 0,
            "retried" => 0,
            "classified" => [],
            "holds" => 0,
            "suppressions" => 0,
            "concurrent_skip" => false,
            "outcome" => null,
            "error_category" => null,
            "uidvalidity" => null,
            "cursor" => null,
            "historical_cursor" => null,
            "bootstrap_completed" => null,
            "errors" => []
        ];

        $mailboxKey = $this->mailbox->mailboxKey();
        $folder = $this->mailbox->folder();

        if ($dryRun) {
            return $this->dryRun(
                $mailboxKey,
                $folder,
                $limit,
                $stats
            );
        }

        if (
            !$this->events->tryAcquireSyncLock(
                $mailboxKey,
                $folder
            )
        ) {
            $stats["concurrent_skip"] = true;
            $stats["outcome"] = "concurrent_skip";
            $stats["skipped"]++;

            return $stats;
        }

        $failureCategory = null;
        $partialCategory = null;
        $expectedUidvalidity = null;
        $state = null;

        try {
            // Status and bootstrap first: a missing
            // UIDNEXT boundary (first sync or namespace
            // reset) fails closed before any commercial
            // effect, including recovery processing.
            $status = $this->validatedStatus();
            $expectedUidvalidity =
                $status["uidvalidity"];
            $stats["uidvalidity"] =
                $status["uidvalidity"];

            $state = $this->events->initializeSyncState(
                $mailboxKey,
                $folder,
                $status["uidvalidity"],
                $status["uidnext"]
            );

            if (
                (int)($state["uidvalidity"] ?? 0)
                    !== $expectedUidvalidity
                || ($state["bootstrap_uidnext"] ?? null)
                    === null
            ) {
                throw new SalesInboundSyncException(
                    'uidvalidity_changed'
                );
            }

            // Invariant: the active cursor never sits
            // below the bootstrap boundary, otherwise
            // historical mail would be processed as new.
            if (
                (int)$state["last_uid"]
                    < (int)$state["bootstrap_uidnext"] - 1
                || (int)$state["historical_last_uid"]
                    > (int)$state["bootstrap_uidnext"] - 1
            ) {
                throw new SalesInboundSyncException(
                    'sync_state_invalid'
                );
            }

            $partialCategory = $this->retryDueEvents(
                $mailboxKey,
                $folder,
                $limit,
                $stats
            ) ?? $partialCategory;

            $partialCategory = $this->syncActiveBatch(
                $mailboxKey,
                $folder,
                $state,
                $limit,
                $stats
            ) ?? $partialCategory;

            $state = $this->events->getSyncState(
                $mailboxKey,
                $folder
            ) ?? $state;

            $this->assertStateNamespace(
                $state,
                $expectedUidvalidity
            );

            $partialCategory =
                $this->syncHistoricalBatch(
                    $mailboxKey,
                    $folder,
                    $state,
                    $limit,
                    $stats
                ) ?? $partialCategory;

            $state = $this->events->getSyncState(
                $mailboxKey,
                $folder
            ) ?? $state;

            $this->assertStateNamespace(
                $state,
                $expectedUidvalidity
            );

            $stats["cursor"] = (int)$state["last_uid"];
            $stats["historical_cursor"] =
                (int)$state["historical_last_uid"];
            $stats["bootstrap_completed"] =
                $state["bootstrap_completed_at"] !== null;
        } catch (\Throwable $e) {
            $failureCategory =
                SalesInboundSyncException::categoryOf(
                    $e,
                    'sync_failed'
                );
            $stats["errors"][] = [
                "category" => $failureCategory,
                "error" => "Mailbox synchronization " .
                    "failed (" . $failureCategory . ")."
            ];
        } finally {
            if (
                $state !== null
                && $stats["cursor"] === null
                && (int)($state["uidvalidity"] ?? 0)
                    === $expectedUidvalidity
            ) {
                $stats["cursor"] =
                    (int)$state["last_uid"];
                $stats["historical_cursor"] =
                    (int)$state["historical_last_uid"];
                $stats["bootstrap_completed"] =
                    $state["bootstrap_completed_at"]
                        !== null;
            }

            $stats["outcome"] = $failureCategory !== null
                ? "failure"
                : ($stats["errors"] !== []
                    ? "partial"
                    : "success");
            $stats["error_category"] =
                $failureCategory ?? $partialCategory;

            try {
                $this->events->recordSyncOutcome(
                    $mailboxKey,
                    $folder,
                    $stats["error_category"],
                    $expectedUidvalidity
                );
            } catch (\Throwable) {
                // The outcome is already in stats; a
                // diagnostic write failure must not mask
                // it or leak the sync lock.
                if ($stats["outcome"] === "success") {
                    $stats["outcome"] = "partial";
                    $stats["error_category"] =
                        'sync_failed';
                    $stats["errors"][] = [
                        "category" => 'sync_failed',
                        "error" => "Mailbox sync " .
                            "diagnostic could not be " .
                            "recorded (sync_failed)."
                    ];
                }
            }

            try {
                $this->mailbox->disconnect();
            } finally {
                $this->events->releaseSyncLock(
                    $mailboxKey,
                    $folder
                );
            }
        }

        return $stats;
    }

    /**
     * Validate the adapter status shape. A missing or
     * invalid UIDNEXT stays null here; whether it is
     * fatal depends on bootstrap need and is decided
     * fail-closed by initializeSyncState().
     *
     * @return array{uidvalidity:int,uidnext:?int,exists:int}
     */
    private function validatedStatus(): array
    {
        try {
            /** @var array<string,mixed> $status */
            $status = $this->mailbox->status();
        } catch (SalesInboundSyncException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new SalesInboundSyncException(
                'mailbox_status_failed'
            );
        }

        $uidvalidity = $status["uidvalidity"] ?? null;

        if (!is_int($uidvalidity) || $uidvalidity <= 0) {
            throw new SalesInboundSyncException(
                'invalid_uidvalidity'
            );
        }

        $uidnext = $status["uidnext"] ?? null;

        if (!is_int($uidnext) || $uidnext <= 0) {
            $uidnext = null;
        }

        return [
            "uidvalidity" => $uidvalidity,
            "uidnext" => $uidnext,
            "exists" => max(
                0,
                (int)($status["exists"] ?? 0)
            )
        ];
    }

    private function assertStateNamespace(
        array $state,
        int $expectedUidvalidity
    ): void {
        if (
            (int)($state["uidvalidity"] ?? 0)
                !== $expectedUidvalidity
        ) {
            throw new SalesInboundSyncException(
                'uidvalidity_changed'
            );
        }
    }

    /**
     * A fetched batch must be strictly ascending above
     * the cursor before anything is persisted, so a
     * misordered or duplicate batch can never advance
     * the cursor past an unpersisted UID.
     */
    private function assertFetchOrder(
        array $messages,
        int $afterUid
    ): void {
        $previous = $afterUid;

        foreach ($messages as $message) {
            $uid = $message["uid"] ?? null;

            if (!is_int($uid) || $uid <= $previous) {
                throw new SalesInboundSyncException(
                    'fetch_order_invalid'
                );
            }

            $previous = $uid;
        }
    }

    private function fetchBatch(
        int $afterUid,
        int $limit,
        int $expectedUidvalidity
    ): array {
        try {
            $messages = $this->mailbox->fetchAfterUid(
                $afterUid,
                $limit,
                $expectedUidvalidity
            );
        } catch (SalesInboundSyncException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new SalesInboundSyncException(
                'fetch_failed'
            );
        }

        $this->assertFetchOrder($messages, $afterUid);

        return $messages;
    }

    private function dryRun(
        string $mailboxKey,
        string $folder,
        int $limit,
        array $stats
    ): array {
        try {
            $status = $this->validatedStatus();
            $stats["uidvalidity"] =
                $status["uidvalidity"];

            $state = $this->events->getSyncState(
                $mailboxKey,
                $folder
            );

            $bootstrapped = $state !== null
                && (int)($state["uidvalidity"] ?? 0)
                    === $status["uidvalidity"]
                && ($state["bootstrap_uidnext"] ?? null)
                    !== null;

            if ($bootstrapped) {
                $afterUid = (int)$state["last_uid"];
            } elseif ($status["uidnext"] !== null) {
                $afterUid = $status["uidnext"] - 1;
            } else {
                // Fail closed: without a boundary a dry
                // run would report historical mail as new.
                $stats["outcome"] = "failure";
                $stats["error_category"] =
                    'invalid_uidnext';
                $stats["errors"][] = [
                    "category" => 'invalid_uidnext',
                    "error" => "Mailbox synchronization " .
                        "failed (invalid_uidnext)."
                ];

                return $stats;
            }

            $stats["cursor"] = $afterUid;

            foreach (
                $this->fetchBatch(
                    $afterUid,
                    $limit,
                    $status["uidvalidity"]
                ) as $message
            ) {
                $stats["scanned"]++;

                $anchor = $this->resolveAnchor(
                    $this->normalizeId(
                        (string)($message["in_reply_to"]
                            ?? "")
                    ) ?: null,
                    $message["references"] ?? null
                );

                if ($anchor !== null) {
                    $stats["matched"]++;
                    echo "MATCHED: "
                        . ($message["message_id"] ?? "")
                        . PHP_EOL;
                    echo "Conversation: "
                        . $anchor["conversation_id"]
                        . PHP_EOL;
                } else {
                    $stats["skipped"]++;
                }
            }

            $stats["outcome"] = "success";
        } finally {
            $this->mailbox->disconnect();
        }

        return $stats;
    }

    /**
     * @return ?string first controlled error category
     *                 when any retried event failed
     */
    private function retryDueEvents(
        string $mailboxKey,
        string $folder,
        int $limit,
        array &$stats
    ): ?string {
        $category = null;

        foreach (
            $this->events->dueEvents(
                $mailboxKey,
                $folder,
                $limit
            ) as $event
        ) {
            $stats["retried"]++;

            if (!$this->processEventSafely(
                $event,
                $stats
            )) {
                $category ??=
                    'event_processing_failed';
            }
        }

        return $category;
    }

    /**
     * @return ?string first controlled error category
     *                 when the batch was incomplete
     */
    private function syncActiveBatch(
        string $mailboxKey,
        string $folder,
        array $state,
        int $limit,
        array &$stats
    ): ?string {
        $uidvalidity = (int)$state["uidvalidity"];
        $messages = $this->fetchBatch(
            (int)$state["last_uid"],
            $limit,
            $uidvalidity
        );
        $category = null;

        foreach ($messages as $message) {
            $stats["scanned"]++;

            try {
                $persisted = $this->events
                    ->persistEventAndAdvanceCursor(
                        $this->buildEvent(
                            $mailboxKey,
                            $folder,
                            $uidvalidity,
                            $message,
                            false
                        ),
                        'last_uid'
                    );
            } catch (SalesInboundSyncException $e) {
                if (
                    $e->category
                        === 'uidvalidity_changed'
                    || $e->category
                        === 'sync_state_missing'
                ) {
                    // Namespace is gone: abort the whole
                    // run instead of persisting anything
                    // else under the stale namespace.
                    throw $e;
                }

                $category ??=
                    'event_persistence_failed';
                $stats["errors"][] = [
                    "uid" => (int)$message["uid"],
                    "category" =>
                        'event_persistence_failed',
                    "error" => "Inbound event " .
                        "persistence failed " .
                        "(event_persistence_failed)."
                ];
                break;
            } catch (\Throwable $e) {
                // Cursor did not advance past this UID:
                // stop the batch so no later message can
                // skip it. The next run retries here.
                $category ??=
                    'event_persistence_failed';
                $stats["errors"][] = [
                    "uid" => (int)$message["uid"],
                    "category" =>
                        'event_persistence_failed',
                    "error" => "Inbound event " .
                        "persistence failed " .
                        "(event_persistence_failed)."
                ];
                break;
            }

            if ($persisted["created"]) {
                $stats["ingested"]++;
            } else {
                $stats["duplicates"]++;
            }

            if (!$this->processEventSafely(
                $persisted["event"],
                $stats
            )) {
                $category ??=
                    'event_processing_failed';
            }
        }

        return $category;
    }

    /**
     * @return ?string first controlled error category
     *                 when the batch was incomplete
     */
    private function syncHistoricalBatch(
        string $mailboxKey,
        string $folder,
        array $state,
        int $limit,
        array &$stats
    ): ?string {
        if ($state["bootstrap_completed_at"] !== null) {
            return null;
        }

        $uidvalidity = (int)$state["uidvalidity"];
        $boundary = $state["bootstrap_uidnext"] ?? null;

        if (
            $boundary === null
            || (int)$boundary <= 0
        ) {
            throw new SalesInboundSyncException(
                'invalid_uidnext'
            );
        }

        $boundary = (int)$boundary;
        $afterUid = (int)$state["historical_last_uid"];

        if ($afterUid >= $boundary - 1) {
            $this->events->markBootstrapCompleted(
                $mailboxKey,
                $folder,
                $uidvalidity
            );
            return null;
        }

        $messages = $this->fetchBatch(
            $afterUid,
            $limit,
            $uidvalidity
        );

        $reachedBoundary = count($messages) < $limit;

        foreach ($messages as $message) {
            if ((int)$message["uid"] >= $boundary) {
                $reachedBoundary = true;
                break;
            }

            $stats["scanned"]++;

            try {
                $persisted = $this->events
                    ->persistEventAndAdvanceCursor(
                        $this->buildEvent(
                            $mailboxKey,
                            $folder,
                            $uidvalidity,
                            $message,
                            true
                        ),
                        'historical_last_uid'
                    );
            } catch (SalesInboundSyncException $e) {
                if (
                    $e->category
                        === 'uidvalidity_changed'
                    || $e->category
                        === 'sync_state_missing'
                ) {
                    throw $e;
                }

                $stats["errors"][] = [
                    "uid" => (int)$message["uid"],
                    "category" =>
                        'historical_persistence_failed',
                    "error" => "Historical event " .
                        "persistence failed " .
                        "(historical_persistence_failed)."
                ];
                return 'historical_persistence_failed';
            } catch (\Throwable $e) {
                $stats["errors"][] = [
                    "uid" => (int)$message["uid"],
                    "category" =>
                        'historical_persistence_failed',
                    "error" => "Historical event " .
                        "persistence failed " .
                        "(historical_persistence_failed)."
                ];
                return 'historical_persistence_failed';
            }

            if ($persisted["created"]) {
                $stats["historical"]++;
            } else {
                $stats["duplicates"]++;
            }
        }

        if ($reachedBoundary) {
            $this->events->markBootstrapCompleted(
                $mailboxKey,
                $folder,
                $uidvalidity
            );
        }

        return null;
    }

    /**
     * Build the durable event row for one fetched
     * message. Content is bounded and headers are
     * allowlisted here as well as in the adapter, so a
     * hostile or oversized message cannot grow the log
     * without limit.
     */
    private function buildEvent(
        string $mailboxKey,
        string $folder,
        int $uidvalidity,
        array $message,
        bool $historical
    ): array {
        $messageId = $this->normalizeMessageId(
            $message["message_id"] ?? null
        );

        $body = trim(
            (string)($message["body_text"] ?? "")
        );

        if ($body === '') {
            $body = trim(strip_tags(
                (string)($message["body_html"] ?? "")
            ));
        }

        $headers = [];

        foreach ([
            "message_id",
            "in_reply_to",
            "references",
            "from",
            "to",
            "cc",
            "date",
            "subject",
            "auto_submitted",
            "precedence",
            "list_unsubscribe",
            "list_id",
            "return_path",
            "reply_to",
            "x_auto_response_suppress",
            "x_failed_recipients",
            "content_type"
        ] as $name) {
            $value = $message["headers"][$name] ?? null;

            if (is_string($value) && $value !== '') {
                $headers[$name] = mb_substr(
                    $value,
                    0,
                    self::MAX_HEADER_CHARS
                );
            }
        }

        $classification = $this->classifier->classify([
            'subject' => $message["subject"] ?? null,
            'body_text' => $body,
            'from_email' => $message["from_email"] ?? null,
            'headers' => $headers
        ]);

        $event = [
            'mailbox_key' => $mailboxKey,
            'folder' => $folder,
            'uidvalidity' => $uidvalidity,
            'uid' => (int)$message["uid"],
            'provider_message_id_normalized' =>
                $messageId,
            'from_email' => isset($message["from_email"])
                ? mb_substr(
                    strtolower(trim(
                        (string)$message["from_email"]
                    )),
                    0,
                    255
                )
                : null,
            'to_email' => isset($message["to_email"])
                ? mb_substr(
                    strtolower(trim(
                        (string)$message["to_email"]
                    )),
                    0,
                    255
                )
                : null,
            'subject' => isset($message["subject"])
                ? mb_substr(
                    (string)$message["subject"],
                    0,
                    500
                )
                : null,
            'email_date_at' =>
                $message["email_date_at"] ?? null,
            'body_text' => mb_substr(
                $body,
                0,
                self::MAX_BODY_CHARS
            ),
            'headers' => $headers,
            'processing_status' => $historical
                ? 'HISTORICAL'
                : 'PENDING',
            'match_status' => 'NOT_EVALUATED',
            'status_reason' => $historical
                ? 'historical_bootstrap'
                : null,
            'conversation_id' => null,
            'sales_contact_id' => null,
            'sales_message_id' => null,
            // Classification is recorded at ingestion
            // (also for historical mail, for visibility)
            // but historical events are never routed.
            'classification' =>
                $classification['classification'],
            'classification_reason' =>
                $classification['reason_code'],
            'classification_policy_version' =>
                $classification['policy_version'],
            'classification_signals' =>
                $classification['signals'],
            'review_status' => 'NOT_REQUIRED',
            // Exact DSN affected-recipient snapshot
            // (valid addresses only). blocking_email is
            // set atomically at routing time, never for
            // historical mail.
            'affected_recipient' => self::validEmail(
                $classification['affected_recipient']
                    ?? null
            ),
            'blocking_email' => null
        ];

        if ($historical && $messageId !== null) {
            $existing = $this->messages
                ->findByProviderMessageId($messageId);

            if ($existing !== null) {
                $event['match_status'] = 'DUPLICATE';
                $event['status_reason'] =
                    'historical_already_processed';
                $event['conversation_id'] =
                    (int)$existing["conversation_id"];
                $event['sales_message_id'] =
                    (int)$existing["sales_message_id"];
            }
        }

        return $event;
    }

    private function processEventSafely(
        array $event,
        array &$stats
    ): bool {
        try {
            $this->processEvent($event, $stats);
            return true;
        } catch (\Throwable $e) {
            $attempts = (int)($event["attempts"] ?? 0) + 1;
            $exhausted =
                $attempts >= self::MAX_EVENT_ATTEMPTS;

            try {
                $current = $this->events->findEvent(
                    (int)$event["sales_inbound_event_id"]
                );
                if (
                    $current !== null
                    && ($current['review_status'] ?? '')
                        === 'RESOLVED'
                ) {
                    // An operator decision landed while
                    // routing was in flight; never
                    // overwrite it with a retry state.
                    $stats["skipped"]++;
                    return true;
                }
                $this->events->updateEvent(
                    (int)$event["sales_inbound_event_id"],
                    [
                        'processing_status' => 'FAILED',
                        'status_reason' =>
                            'transient_processing_failure',
                        'attempts' => $attempts,
                        'next_attempt_at' => $exhausted
                            ? null
                            : gmdate(
                                'Y-m-d H:i:sP',
                                time() + min(
                                    3600,
                                    60 * (2 ** $attempts)
                                )
                            ),
                        'last_error' =>
                            'transient_processing_failure'
                    ]
                );
            } catch (\Throwable) {
                // The event stays PENDING/FAILED in the
                // log and will be retried; never mask
                // the original failure.
            }

            $stats["errors"][] = [
                "event_id" =>
                    (int)$event["sales_inbound_event_id"],
                "category" =>
                    'event_processing_failed',
                "error" => "Inbound event processing " .
                    "failed (event_processing_failed)."
            ];

            return false;
        }
    }

    /**
     * Classify, match and route one durable event.
     *
     * Classification happens before any commercial
     * transition or AI draft enqueue. Only a matched
     * COMMERCIAL_REPLY from the expected sender enters
     * the existing reply lifecycle. Every other
     * classification is terminal without drafts, lead
     * stage changes or outgoing communication:
     * - OPT_OUT: reversible communication hold pending
     *   operator review (From is forgeable, so an
     *   inbound opt-out alone never irreversibly
     *   suppresses; the hold still blocks sending).
     * - HARD_BOUNCE: always a pending-review hold on
     *   the exact affected recipient (or quarantine
     *   when none is known). Anchoring to our sent
     *   message does not authenticate a DSN, so it
     *   never suppresses by itself.
     * - SOFT_BOUNCE / AUTO_REPLY / OUT_OF_OFFICE:
     *   recorded, no suppression, no hold.
     * - AMBIGUOUS / UNCLASSIFIED: quarantine for human
     *   review (with a hold when an opt-out signal is
     *   part of the ambiguity).
     *
     * Side effects are idempotent and atomic per
     * event (one active hold per email, one active
     * association per event, Message-ID dedupe), so a
     * FAILED retry cannot duplicate them, and an
     * event an operator already resolved is never
     * routed again.
     */
    public function processEvent(
        array $event,
        array &$stats
    ): void {
        $eventId =
            (int)$event["sales_inbound_event_id"];

        if (in_array(
            $event["processing_status"],
            ['PROCESSED', 'QUARANTINED',
             'HISTORICAL', 'DUPLICATE'],
            true
        )) {
            $stats["skipped"]++;
            return;
        }

        if (
            ($event['review_status'] ?? '')
                === 'RESOLVED'
        ) {
            // Operator already decided (confirm,
            // release or dismiss) after an override
            // requeue: routing again could recreate a
            // released hold or register a message the
            // operator closed. Never replay.
            $stats["skipped"]++;
            return;
        }

        $headers = is_string($event["headers"] ?? null)
            ? (json_decode(
                $event["headers"],
                true
            ) ?: [])
            : ($event["headers"] ?? []);

        // An operator override wins over reclassification
        // on retry/reprocess; otherwise classify now.
        // Events persisted before migration 009 have no
        // classification and are classified here, before
        // any commercial action.
        $overridden = ($event[
            'classification_override_by'
        ] ?? null) !== null
            && ($event['classification'] ?? null) !== null;

        $classification = $overridden
            ? [
                'classification' =>
                    (string)$event['classification'],
                'reason_code' => (string)(
                    $event['classification_reason']
                    ?? 'operator_override'
                ),
                'policy_version' => (string)(
                    $event['classification_policy_version']
                    ?? SalesInboundClassifier::POLICY_VERSION
                ),
                'signals' => is_string(
                    $event['classification_signals'] ?? null
                ) ? (json_decode(
                    $event['classification_signals'],
                    true
                ) ?: []) : [],
                // Persisted DSN snapshot wins over any
                // reconstruction from the contact row.
                'affected_recipient' => self::validEmail(
                    $event['affected_recipient'] ?? null
                )
            ]
            : $this->classifier->classify([
                'subject' => $event['subject'] ?? null,
                'body_text' => $event['body_text'] ?? '',
                'from_email' => $event['from_email'] ?? null,
                'headers' => $headers
            ]);

        $class = $classification['classification'];
        $stats["classified"][$class] =
            ($stats["classified"][$class] ?? 0) + 1;

        $classFields = [
            'classification' => $class,
            'classification_reason' =>
                $classification['reason_code'],
            'classification_policy_version' =>
                $classification['policy_version'],
            'classification_signals' =>
                $classification['signals'],
            'affected_recipient' => self::validEmail(
                $classification['affected_recipient']
                    ?? null
            )
        ];

        $messageId =
            $event["provider_message_id_normalized"]
            ?? null;
        $hasMessageId = is_string($messageId)
            && $messageId !== '';

        if ($hasMessageId) {
            $existing = $this->messages
                ->findByProviderMessageId($messageId);

            if ($existing === null && !$overridden) {
                $routed = $this->events
                    ->findRoutedEventByMessageId(
                        $messageId,
                        $eventId
                    );
                if ($routed !== null) {
                    // A duplicate copy never creates its
                    // own blocking association or review
                    // entry: the original event carries
                    // the restriction, and a copy arriving
                    // after the operator resolved it must
                    // not recreate the hold.
                    $this->holds
                        ->detachBlockingEventAndRoute(
                            $eventId,
                            [
                                ...$classFields,
                                'processing_status' =>
                                    'DUPLICATE',
                                'match_status' =>
                                    'DUPLICATE',
                                'status_reason' =>
                                    'duplicate_message_id',
                                'review_status' =>
                                    'NOT_REQUIRED',
                                'conversation_id' =>
                                    $routed[
                                        'conversation_id'
                                    ],
                                'sales_contact_id' =>
                                    $routed[
                                        'sales_contact_id'
                                    ],
                                'sales_message_id' =>
                                    $routed[
                                        'sales_message_id'
                                    ],
                                'processed_at' =>
                                    gmdate('Y-m-d H:i:sP')
                            ]
                        );
                    $stats["duplicates"]++;
                    return;
                }
            }

            // An operator override requeues this same
            // event: its own registered message is not
            // a duplicate copy. Routing below stays
            // idempotent (one active association per
            // event, register returns duplicate).
            $ownMessage = $overridden
                && $existing !== null
                && (int)($event['sales_message_id'] ?? 0)
                    === (int)$existing['sales_message_id'];

            if ($existing !== null && !$ownMessage) {
                // Duplicate copy: no review entry and no
                // blocking association of its own, even
                // for non-commercial mail. The original
                // event/message carries any restriction.
                $this->holds->detachBlockingEventAndRoute(
                    $eventId,
                    [
                        ...$classFields,
                        'processing_status' => 'DUPLICATE',
                        'match_status' => 'DUPLICATE',
                        'status_reason' =>
                            'duplicate_message_id',
                        'review_status' => 'NOT_REQUIRED',
                        'conversation_id' =>
                            (int)$existing[
                                "conversation_id"
                            ],
                        'sales_message_id' =>
                            (int)$existing[
                                "sales_message_id"
                            ],
                        'processed_at' =>
                            gmdate('Y-m-d H:i:sP')
                    ]
                );
                $stats["duplicates"]++;
                return;
            }
        }

        $match = $this->resolveMatch($event, $headers);
        $refs = [
            'conversation_id' => $match['conversation_id'],
            'sales_contact_id' => $match['contact_id']
        ];

        if (
            $class ===
                SalesInboundClassifier::COMMERCIAL_REPLY
        ) {
            $this->routeCommercial(
                $event,
                $stats,
                $classFields,
                $match,
                $headers
            );
            return;
        }

        if (
            $class === SalesInboundClassifier::OPT_OUT
            || (
                $class ===
                    SalesInboundClassifier::AMBIGUOUS
                && self::hasOptOutSignal($classification)
            )
        ) {
            $target = $this->holdTarget(
                $event,
                $match,
                null
            );

            if ($target === null) {
                $this->quarantine(
                    $eventId,
                    $match['match_status'],
                    'opt_out_sender_unknown',
                    $stats,
                    $classFields,
                    $refs
                );
                return;
            }

            $hold = $this->holds
                ->attachBlockingEventAndRoute(
                    $target['email'],
                    $class ===
                        SalesInboundClassifier::OPT_OUT
                        ? 'OPT_OUT_PENDING_REVIEW'
                        : 'AMBIGUOUS_PENDING_REVIEW',
                    $eventId,
                    $target['company_id'],
                    $target['contact_id'],
                    [
                        ...$classFields,
                        'processing_status' => $class ===
                            SalesInboundClassifier::
                                OPT_OUT
                            ? 'PROCESSED' : 'QUARANTINED',
                        'match_status' =>
                            $match['match_status'],
                        'status_reason' =>
                            'communication_hold_created',
                        'review_status' =>
                            'PENDING_REVIEW',
                        'conversation_id' =>
                            $refs['conversation_id'],
                        'sales_contact_id' =>
                            $refs['sales_contact_id'],
                        'processed_at' =>
                            gmdate('Y-m-d H:i:sP'),
                        'last_error' => null,
                        'next_attempt_at' => null
                    ]
                );

            if ($hold === null) {
                $stats["skipped"]++;
                return;
            }

            $stats["holds"]++;
            if (
                $class ===
                    SalesInboundClassifier::OPT_OUT
            ) {
                $stats["processed"]++;
            } else {
                $stats["quarantined"]++;
            }
            return;
        }

        if (
            $class ===
                SalesInboundClassifier::HARD_BOUNCE
        ) {
            $this->routeHardBounce(
                $event,
                $stats,
                $classFields,
                $match,
                $classification
            );
            return;
        }

        if (in_array($class, [
            SalesInboundClassifier::SOFT_BOUNCE,
            SalesInboundClassifier::AUTO_REPLY,
            SalesInboundClassifier::OUT_OF_OFFICE
        ], true)) {
            // Recorded with its match refs; no draft, no
            // REPLIED stage, no hold, no suppression.
            $this->finishRouted(
                $eventId,
                'PROCESSED',
                $match['match_status'],
                $classification['reason_code'],
                'NOT_REQUIRED',
                $classFields,
                $refs,
                $stats
            );
            return;
        }

        // AMBIGUOUS / UNCLASSIFIED: human review.
        $this->quarantine(
            $eventId,
            $match['match_status'],
            $classification['reason_code'],
            $stats,
            $classFields,
            $refs
        );
    }

    /**
     * Existing matching rules, without side effects.
     *
     * @return array{
     *   match_status:string, reason:?string,
     *   conversation_id:?int, contact_id:?int,
     *   company_id:?int, contact_email:?string,
     *   sender_matches:bool, in_reply_to:?string,
     *   references:?string
     * }
     */
    private function resolveMatch(
        array $event,
        array $headers
    ): array {
        $none = [
            'match_status' => 'UNMATCHED',
            'reason' => null,
            'conversation_id' => null,
            'contact_id' => null,
            'company_id' => null,
            'contact_email' => null,
            'sender_matches' => false,
            'in_reply_to' => null,
            'references' => null
        ];

        $inReplyTo = $this->normalizeId(
            (string)($headers["in_reply_to"] ?? "")
        );
        $references = trim(
            (string)($headers["references"] ?? "")
        );
        $none['in_reply_to'] =
            $inReplyTo !== '' ? $inReplyTo : null;
        $none['references'] =
            $references !== '' ? $references : null;

        if ($inReplyTo === '' && $references === '') {
            $none['reason'] = 'no_threading_headers';
            return $none;
        }

        $anchor = $this->resolveAnchorDetailed(
            $none['in_reply_to'],
            $none['references']
        );

        if ($anchor["status"] === 'ambiguous') {
            $none['match_status'] = 'AMBIGUOUS';
            $none['reason'] = 'ambiguous_anchor';
            return $none;
        }

        if ($anchor["status"] !== 'matched') {
            $none['reason'] = 'no_anchor';
            return $none;
        }

        $conversationId =
            (int)$anchor["anchor"]["conversation_id"];
        $conversation = $this->conversations
            ->findById($conversationId);

        if (
            $conversation === null
            || strtoupper(
                (string)$conversation["channel"]
            ) !== "EMAIL"
        ) {
            $none['reason'] = 'conversation_not_email';
            $none['conversation_id'] = $conversationId;
            return $none;
        }

        $contactId = (int)(
            $conversation["sales_contact_id"] ?? 0
        );
        $contact = $this->contacts->findById($contactId);

        if ($contact === null) {
            $none['reason'] = 'contact_not_found';
            $none['conversation_id'] = $conversationId;
            return $none;
        }

        $senderEmail = strtolower(trim(
            (string)($event["from_email"] ?? "")
        ));
        $contactEmail = strtolower(trim(
            (string)($contact["email"] ?? "")
        ));

        $matched = $senderEmail !== ''
            && $senderEmail === $contactEmail;

        return [
            'match_status' => $matched
                ? 'MATCHED' : 'UNMATCHED',
            'reason' => $matched
                ? null : 'sender_mismatch',
            'conversation_id' => $conversationId,
            'contact_id' => $contactId,
            'company_id' => isset(
                $contact['sales_company_id']
            ) ? (int)$contact['sales_company_id'] : null,
            'contact_email' => $contactEmail !== ''
                ? $contactEmail : null,
            'sender_matches' => $matched,
            'in_reply_to' => $none['in_reply_to'],
            'references' => $none['references']
        ];
    }

    private function routeCommercial(
        array $event,
        array &$stats,
        array $classFields,
        array $match,
        array $headers
    ): void {
        $eventId =
            (int)$event["sales_inbound_event_id"];
        $refs = [
            'conversation_id' => $match['conversation_id'],
            'sales_contact_id' => $match['contact_id']
        ];
        $messageId =
            $event["provider_message_id_normalized"]
            ?? null;

        if (
            !is_string($messageId)
            || $messageId === ''
        ) {
            $this->quarantine(
                $eventId,
                'UNMATCHED',
                'malformed_message_id',
                $stats,
                $classFields,
                $refs
            );
            return;
        }

        if (!$match['sender_matches']) {
            $this->quarantine(
                $eventId,
                $match['match_status'],
                $match['reason'] ?? 'no_anchor',
                $stats,
                $classFields,
                $refs
            );
            return;
        }

        $body = $this->extractReplyText(
            trim((string)($event["body_text"] ?? ""))
        );

        if ($body === '') {
            $this->quarantine(
                $eventId,
                'UNMATCHED',
                'empty_body',
                $stats,
                $classFields,
                $refs
            );
            return;
        }

        $conversationId = (int)$match['conversation_id'];
        $stats["matched"]++;

        $received = $this->registerInboundMessage(
            $conversationId,
            $body,
            (string)($event["subject"] ?? ""),
            $messageId,
            $match['in_reply_to'],
            $match['references']
        );

        if ($received === null) {
            $duplicate = $this->messages
                ->findByProviderMessageId($messageId);

            $this->holds->detachBlockingEventAndRoute(
                $eventId,
                [
                    ...$classFields,
                    'processing_status' => 'DUPLICATE',
                    'match_status' => 'DUPLICATE',
                    'status_reason' =>
                        'duplicate_message_id',
                    'review_status' => 'NOT_REQUIRED',
                    'conversation_id' =>
                        $duplicate !== null
                            ? (int)$duplicate[
                                "conversation_id"
                            ]
                            : $conversationId,
                    'sales_contact_id' =>
                        $match['contact_id'],
                    'sales_message_id' =>
                        $duplicate !== null
                            ? (int)$duplicate[
                                "sales_message_id"
                            ]
                            : null,
                    'processed_at' =>
                        gmdate('Y-m-d H:i:sP')
                ]
            );
            $stats["duplicates"]++;
            return;
        }

        $this->holds->detachBlockingEventAndRoute(
            $eventId,
            [
                ...$classFields,
                'processing_status' => 'PROCESSED',
                'match_status' => 'MATCHED',
                'status_reason' => null,
                'review_status' => 'NOT_REQUIRED',
                'conversation_id' => $conversationId,
                'sales_contact_id' =>
                    $match['contact_id'],
                'sales_message_id' =>
                    (int)$received["sales_message_id"],
                'processed_at' =>
                    gmdate('Y-m-d H:i:sP'),
                'last_error' => null,
                'next_attempt_at' => null
            ]
        );

        $stats["processed"]++;

        $this->notifier->notifyNewInboundMessage();
        $this->notifier->notifyOperationalStatus(
            $conversationId,
            'draft_job',
            'PENDING',
            (int)($received["sales_message_id"] ?? 0)
        );
    }

    private function routeHardBounce(
        array $event,
        array &$stats,
        array $classFields,
        array $match,
        array $classification
    ): void {
        $eventId =
            (int)$event["sales_inbound_event_id"];
        $refs = [
            'conversation_id' => $match['conversation_id'],
            'sales_contact_id' => $match['contact_id']
        ];
        $affected = self::validEmail(
            $classification['affected_recipient'] ?? null
        );

        if (
            $affected === null
            && ($classification['reason_code'] ?? '')
                === 'operator_override'
        ) {
            // Operator reclassified this event as a hard
            // bounce without a DSN snapshot: the pending
            // hold targets the matched conversation
            // contact. Still only a hold - suppression
            // requires the operator to confirm it in
            // review, where the exact identity is shown.
            $affected = self::validEmail(
                $match['contact_email']
            );
        }

        // A DSN is unauthenticated inbound mail. Quoting
        // our outbound Message-ID (anchoring) and naming
        // the exact conversation recipient does not
        // prove the bounce is real: anyone who saw or
        // guessed the Message-ID can forge both. So a
        // hard bounce NEVER suppresses by itself; it
        // creates a reversible hold on the exact
        // affected recipient pending authorized human
        // confirmation (recorded as HARD_BOUNCE, never
        // converted to OPT_OUT).
        $target = $this->holdTarget(
            $event,
            $match,
            $affected
        );

        if ($target === null) {
            $this->quarantine(
                $eventId,
                $match['match_status'],
                'bounce_recipient_unknown',
                $stats,
                $classFields,
                $refs
            );
            return;
        }

        $hold = $this->holds->attachBlockingEventAndRoute(
            $target['email'],
            'BOUNCE_PENDING_REVIEW',
            $eventId,
            $target['company_id'],
            $target['contact_id'],
            [
                ...$classFields,
                'affected_recipient' => $affected,
                'processing_status' => 'PROCESSED',
                'match_status' => $match['match_status'],
                'status_reason' =>
                    'communication_hold_created',
                'review_status' => 'PENDING_REVIEW',
                'conversation_id' =>
                    $refs['conversation_id'],
                'sales_contact_id' =>
                    $refs['sales_contact_id'],
                'processed_at' => gmdate('Y-m-d H:i:sP'),
                'last_error' => null,
                'next_attempt_at' => null
            ]
        );

        if ($hold === null) {
            $stats["skipped"]++;
            return;
        }

        $stats["holds"]++;
        $stats["processed"]++;
    }

    /**
     * Resolve who a hold should block. Preference:
     * explicit affected recipient, then the matched
     * conversation contact (sender verified against
     * it), then a unique known contact with the From
     * address, then the From address itself when it
     * is a valid email. Contact/company refs are only
     * attached when identity is unambiguous.
     *
     * @return ?array{
     *   email:string, company_id:?int, contact_id:?int
     * }
     */
    private function holdTarget(
        array $event,
        array $match,
        ?string $affected
    ): ?array {
        $affected = self::validEmail($affected);
        if ($affected !== null) {
            if (
                $match['contact_email'] === $affected
                && $match['contact_id'] !== null
            ) {
                return [
                    'email' => $affected,
                    'company_id' => $match['company_id'],
                    'contact_id' => $match['contact_id']
                ];
            }
            $known = $this->contacts
                ->findByEmail($affected);
            return [
                'email' => $affected,
                'company_id' => count($known) === 1
                    ? (int)$known[0]['sales_company_id']
                    : null,
                'contact_id' => count($known) === 1
                    ? (int)$known[0]['sales_contact_id']
                    : null
            ];
        }

        if (
            $match['sender_matches']
            && $match['contact_email'] !== null
        ) {
            return [
                'email' => $match['contact_email'],
                'company_id' => $match['company_id'],
                'contact_id' => $match['contact_id']
            ];
        }

        $from = strtolower(trim(
            (string)($event['from_email'] ?? '')
        ));

        if (!filter_var($from, FILTER_VALIDATE_EMAIL)) {
            return null;
        }

        $known = $this->contacts->findByEmail($from);

        return [
            'email' => $from,
            'company_id' => count($known) === 1
                ? (int)$known[0]['sales_company_id']
                : null,
            'contact_id' => count($known) === 1
                ? (int)$known[0]['sales_contact_id']
                : null
        ];
    }

    /**
     * Lower-cased valid email or null. DSN affected
     * recipients are untrusted text; an invalid value
     * is never persisted as identity nor held.
     */
    private static function validEmail(
        mixed $value
    ): ?string {
        if (!is_string($value)) {
            return null;
        }
        $email = mb_strtolower(trim($value));

        return filter_var($email, FILTER_VALIDATE_EMAIL)
            ? $email : null;
    }

    private static function hasOptOutSignal(
        array $classification
    ): bool {
        return in_array(
            'opt_out_phrase',
            $classification['signals'] ?? [],
            true
        ) || in_array(
            'opt_out_subject',
            $classification['signals'] ?? [],
            true
        ) || ($classification['reason_code'] ?? '')
            === 'conflicting_ooo_opt_out';
    }

    private function finishRouted(
        int $eventId,
        string $processingStatus,
        string $matchStatus,
        string $reason,
        string $reviewStatus,
        array $classFields,
        array $refs,
        array &$stats
    ): void {
        // Non-blocking outcome: resolve any blocking
        // association this event carried from before an
        // operator reclassification, atomically with the
        // routed fields. Other events' associations -
        // and therefore their restrictions - survive.
        $this->holds->detachBlockingEventAndRoute(
            $eventId,
            [
                ...$classFields,
                'processing_status' => $processingStatus,
                'match_status' => $matchStatus,
                'status_reason' => $reason,
                'review_status' => $reviewStatus,
                'conversation_id' =>
                    $refs['conversation_id'],
                'sales_contact_id' =>
                    $refs['sales_contact_id'],
                'processed_at' =>
                    gmdate('Y-m-d H:i:sP'),
                'last_error' => null,
                'next_attempt_at' => null
            ]
        );

        if ($processingStatus === 'QUARANTINED') {
            $stats["quarantined"]++;
        } else {
            $stats["processed"]++;
        }
    }

    private function quarantine(
        int $eventId,
        string $matchStatus,
        string $reason,
        array &$stats,
        array $classFields = [],
        array $refs = []
    ): void {
        $this->holds->detachBlockingEventAndRoute(
            $eventId,
            [
                ...$classFields,
                'processing_status' => 'QUARANTINED',
                'match_status' => $matchStatus,
                'status_reason' => $reason,
                'review_status' => 'PENDING_REVIEW',
                'conversation_id' =>
                    $refs['conversation_id'] ?? null,
                'sales_contact_id' =>
                    $refs['sales_contact_id'] ?? null,
                'processed_at' =>
                    gmdate('Y-m-d H:i:sP'),
                'next_attempt_at' => null
            ]
        );
        $stats["quarantined"]++;
    }

    /**
     * Normalize and validate a provider Message-ID.
     * Returns null for missing or malformed values;
     * such events are quarantined, never registered.
     */
    public function normalizeMessageId(
        ?string $messageId
    ): ?string {
        if ($messageId === null) {
            return null;
        }

        $normalized = $this->normalizeId($messageId);

        if (
            strlen($normalized) < 3
            || strlen($normalized) > 500
            || preg_match(
                '/^[^\s<>]+$/',
                $normalized
            ) !== 1
        ) {
            return null;
        }

        return $normalized;
    }


    /**
     * Register an inbound message and its draft job in
     * one transaction. Any failure, including enqueue,
     * rolls back the message and every related change.
     * Returns null when the message already exists.
     */
    public function registerInboundMessage(
        int $conversationId,
        string $body,
        string $subject,
        string $messageId,
        ?string $inReplyTo = null,
        ?string $references = null
    ): ?array {
        global $sql;

        if (!$sql) {
            throw new \RuntimeException(
                "PostgreSQL connection unavailable."
            );
        }

        if (!pg_query($sql, "BEGIN")) {
            throw new \RuntimeException(
                "Could not begin transaction."
            );
        }

        try {
            // Prevent concurrent workers from processing
            // the same email.
            $lock = pg_query_params(
                $sql,
                "SELECT pg_advisory_xact_lock(
                    hashtext($1)
                )",
                [$messageId]
            );

            if ($lock === false) {
                throw new \RuntimeException(
                    "Could not acquire message lock."
                );
            }

            // Serialize with send claim per conversation
            // (namespace 6955, acquired after message lock).
            // Global order is 6954 -> 6958 -> 6955 for
            // claim/approval/suppression; reception never
            // acquires 6954/6958 after 6955, so holding the
            // message-id lock before 6955 cannot cycle.
            $convLock = pg_query_params(
                $sql,
                "SELECT pg_advisory_xact_lock(6955, $1)",
                [$conversationId]
            );
            if ($convLock === false) {
                throw new \RuntimeException(
                    "Could not acquire conversation lock."
                );
            }

            $existing = $this->messages
                ->findByProviderMessageId($messageId);

            if ($existing !== null) {
                pg_query($sql, "ROLLBACK");
                return null;
            }

            $received = $this->service->receiveMessage(
                $conversationId,
                $body,
                $subject,
                "<{$messageId}>",
                $inReplyTo,
                $references,
                // Already classified (or operator-
                // overridden) and routed as commercial
                // by processEvent() above.
                true
            );

            $this->draftJobs->enqueue(
                (int)$received["sales_message_id"]
            );

            if (!pg_query($sql, "COMMIT")) {
                throw new \RuntimeException(
                    "Could not commit transaction."
                );
            }

            return $received;
        } catch (\Throwable $e) {
            pg_query($sql, "ROLLBACK");
            throw $e;
        }
    }

	private function extractReplyText(string $body): string
	{
		$body = trim(
			str_replace(
				["\r\n", "\r"],
				"\n",
				$body
			)
		);

		if ($body === '') {
			return '';
		}

		// Common email reply separators.
		$patterns = [
			// Gmail in Spanish:
			// El dom, 1 nov 2026 ... escribió:
			'/^El[^\n]*(?:\n[^\n]*){0,2}\bescribi[oó]:[ \t]*$/miu',

			// Gmail in English:
			// On Sun, Nov 1, 2026 ... wrote:
			'/^On\s.+\bwrote:\s*$/mi',

			// Original message separator.
			'/^-{2,}\s*Original Message\s*-{2,}$/mi',

			// Quoted lines starting with >.
			'/^\s*>/m'
		];

		$cutPosition = strlen($body);

		foreach ($patterns as $pattern) {
			if (
				preg_match(
					$pattern,
					$body,
					$matches,
					PREG_OFFSET_CAPTURE
				) === 1
			) {
				$position = $matches[0][1];

				$cutPosition = min(
					$cutPosition,
					$position
				);
			}
		}

		$cleanBody = trim(
			substr(
				$body,
				0,
				$cutPosition
			)
		);

		// Preserve the original body if no
		// safe content was extracted.
		return $cleanBody !== ''
			? $cleanBody
			: $body;
	}



    /**
     * Resolve the conversation anchor from threading
     * headers. Headers are manipulable: only a message
     * we actually sent can anchor, invalid references
     * are skipped, and anchors spanning multiple
     * conversations are ambiguous and rejected.
     */
    public function resolveAnchor(
        ?string $inReplyTo,
        ?string $references
    ): ?array {
        $result = $this->resolveAnchorDetailed(
            $inReplyTo,
            $references
        );

        return $result["status"] === 'matched'
            ? $result["anchor"]
            : null;
    }

    /**
     * @return array{status:string,anchor:?array}
     *         status: matched|none|ambiguous
     */
    public function resolveAnchorDetailed(
        ?string $inReplyTo,
        ?string $references
    ): array {
        $candidateIds = [];

        if ($inReplyTo !== null && $inReplyTo !== '') {
            $candidateIds[] = $this->normalizeId(
                $inReplyTo
            );
        }

        $referenceIds = preg_split(
            '/\s+/',
            trim((string)$references)
        ) ?: [];

        foreach (
            array_reverse($referenceIds) as $referenceId
        ) {
            $candidateIds[] = $this->normalizeId(
                $referenceId
            );
        }

        $anchorConversations = [];

        foreach (
            array_unique($candidateIds) as $candidateId
        ) {
            if ($candidateId === '') {
                continue;
            }

            $candidate = $this->messages
                ->findByProviderMessageId($candidateId);

            if (
                $candidate === null ||
                !$this->isSentOutbound($candidate)
            ) {
                continue;
            }

            $anchorConversations[
                (int)$candidate["conversation_id"]
            ] = $candidate;
        }

        if (count($anchorConversations) === 0) {
            return ["status" => 'none', "anchor" => null];
        }

        if (count($anchorConversations) > 1) {
            return [
                "status" => 'ambiguous',
                "anchor" => null
            ];
        }

        return [
            "status" => 'matched',
            "anchor" => reset($anchorConversations)
        ];
    }

    public function isSentOutbound(array $message): bool
    {
        return ($message["direction"] ?? '') === "OUTBOUND"
            && in_array(
                $message["status"] ?? '',
                ["SENT", "DELIVERED"],
                true
            );
    }

    private function normalizeId(string $id): string
    {
        return trim($id, " <> \t\n\r");
    }
}
