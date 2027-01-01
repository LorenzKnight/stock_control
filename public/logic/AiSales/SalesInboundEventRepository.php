<?php

namespace App\AiSales;

/**
 * Durable inbound event log and mailbox sync state
 * (migration 008, Phase 5A-1).
 *
 * Guarantees:
 * - One event per (mailbox, folder, uidvalidity, uid),
 *   enforced by a UNIQUE constraint.
 * - The UID cursor advances in the same transaction
 *   that persists the event, so it can never skip an
 *   unpersisted message and a database failure cannot
 *   cause silent email loss.
 * - Persisted PENDING/FAILED events are retried from
 *   the event log; recovery never moves the IMAP
 *   cursor backward.
 * - Bootstrap is fail-closed: without a valid UIDNEXT
 *   boundary no state is initialized or reset, so
 *   historical mail can never be misclassified as
 *   active. Cursor updates are scoped to the expected
 *   UIDVALIDITY namespace; a stale namespace rolls
 *   back the event persistence too.
 *
 * Lock ordering: the per-mailbox session advisory lock
 * (namespace 6960) is acquired before any message-id
 * lock and before the conversation lock (6955). No
 * other flow acquires 6960, so it cannot cycle with
 * the global 6954 -> 6958 -> 6955 order.
 */
class SalesInboundEventRepository
{
    public const SYNC_LOCK_NAMESPACE = 6960;

    private function connection()
    {
        global $sql;

        if (!$sql) {
            $sql = \get_pg_connection();
        }

        if (!$sql) {
            throw new \RuntimeException(
                "PostgreSQL connection unavailable."
            );
        }

        return $sql;
    }

    /**
     * Try to acquire the per-mailbox sync session lock.
     * Returns false when another worker already holds
     * it; the caller must releaseSyncLock() in finally.
     */
    public function tryAcquireSyncLock(
        string $mailboxKey,
        string $folder
    ): bool {
        $result = pg_query_params(
            $this->connection(),
            "SELECT pg_try_advisory_lock($1, hashtext($2))",
            [
                self::SYNC_LOCK_NAMESPACE,
                $mailboxKey . '|' . $folder
            ]
        );

        if ($result === false) {
            throw new \RuntimeException(
                "Could not acquire mailbox sync lock."
            );
        }

        return pg_fetch_result($result, 0, 0) === 't';
    }

    public function releaseSyncLock(
        string $mailboxKey,
        string $folder
    ): void {
        $result = pg_query_params(
            $this->connection(),
            "SELECT pg_advisory_unlock($1, hashtext($2))",
            [
                self::SYNC_LOCK_NAMESPACE,
                $mailboxKey . '|' . $folder
            ]
        );

        if (
            $result === false
            || pg_fetch_result($result, 0, 0) !== 't'
        ) {
            throw new \RuntimeException(
                "Could not release mailbox sync lock."
            );
        }
    }

    public function getSyncState(
        string $mailboxKey,
        string $folder
    ): ?array {
        $result = pg_query_params(
            $this->connection(),
            "SELECT * FROM sales_mailbox_sync_state
             WHERE mailbox_key = $1 AND folder = $2",
            [$mailboxKey, $folder]
        );

        if ($result === false) {
            throw new \RuntimeException(
                "Could not retrieve mailbox sync state."
            );
        }

        $row = pg_fetch_assoc($result);

        return $row === false ? null : $row;
    }

    /**
     * Create the sync state on first synchronization, or
     * reset it after a UIDVALIDITY change.
     *
     * Bootstrap semantics: $uidnext is the boundary
     * observed now. Messages below it are historical
     * (ingested durably, never replayed commercially);
     * the active cursor starts at $uidnext - 1 so only
     * messages arriving from now on are processed as
     * new commercial replies.
     */
    public function initializeSyncState(
        string $mailboxKey,
        string $folder,
        int $uidvalidity,
        ?int $uidnext
    ): array {
        if ($uidvalidity <= 0) {
            throw new SalesInboundSyncException(
                'invalid_uidvalidity'
            );
        }

        $existing = $this->getSyncState(
            $mailboxKey,
            $folder
        );

        $needsBootstrap = $existing === null
            || ($existing['uidvalidity'] ?? null) === null
            || (int)$existing['uidvalidity']
                !== $uidvalidity
            || ($existing['bootstrap_uidnext'] ?? null)
                === null;

        if (!$needsBootstrap) {
            // Already bootstrapped under this namespace:
            // keep cursors; UIDNEXT is not needed and a
            // missing/invalid one must not reset them.
            return $existing;
        }

        if ($uidnext === null || $uidnext <= 0) {
            // Fail closed. Never fabricate a boundary
            // (the previous default of 1 classified the
            // whole historical mailbox as active). No
            // state is created or reset here; the caller
            // records the controlled diagnostic.
            throw new SalesInboundSyncException(
                'invalid_uidnext'
            );
        }

        $boundary = $uidnext;

        $result = pg_query_params(
            $this->connection(),
            "INSERT INTO sales_mailbox_sync_state
                (mailbox_key, folder, uidvalidity,
                 last_uid, bootstrap_uidnext,
                 historical_last_uid)
             VALUES ($1, $2, $3, $4, $5, 0)
             ON CONFLICT (mailbox_key, folder)
             DO UPDATE SET
                uidvalidity = EXCLUDED.uidvalidity,
                last_uid = EXCLUDED.last_uid,
                bootstrap_uidnext =
                    EXCLUDED.bootstrap_uidnext,
                historical_last_uid = 0,
                bootstrap_completed_at = NULL,
                last_error = NULL,
                updated_at = CURRENT_TIMESTAMP
             WHERE sales_mailbox_sync_state.uidvalidity
                    IS NULL
                OR sales_mailbox_sync_state.uidvalidity
                    <> EXCLUDED.uidvalidity
                OR sales_mailbox_sync_state
                        .bootstrap_uidnext IS NULL
             RETURNING *",
            [
                $mailboxKey,
                $folder,
                $uidvalidity,
                $boundary - 1,
                $boundary
            ]
        );

        if ($result === false) {
            throw new \RuntimeException(
                "Could not initialize mailbox sync state."
            );
        }

        $row = pg_fetch_assoc($result);

        if ($row !== false) {
            return $row;
        }

        // Concurrent initialization under the same
        // namespace won the race: keep its cursors, but
        // only if it really completed bootstrap setup.
        $existing = $this->getSyncState(
            $mailboxKey,
            $folder
        );

        if (
            $existing === null
            || (int)($existing['uidvalidity'] ?? 0)
                !== $uidvalidity
            || ($existing['bootstrap_uidnext'] ?? null)
                === null
        ) {
            throw new SalesInboundSyncException(
                'invalid_uidnext'
            );
        }

        return $existing;
    }

    /**
     * Persist one event and advance the given cursor in
     * a single transaction. Idempotent on the UNIQUE
     * mailbox message identity: a duplicate UID returns
     * the existing event with created=false.
     *
     * @param string $cursorField last_uid|historical_last_uid
     * @return array{event:array,created:bool}
     */
    public function persistEventAndAdvanceCursor(
        array $event,
        string $cursorField
    ): array {
        if (
            !in_array(
                $cursorField,
                ['last_uid', 'historical_last_uid'],
                true
            )
        ) {
            throw new \InvalidArgumentException(
                "Invalid cursor field."
            );
        }

        if (
            (int)($event['uidvalidity'] ?? 0) <= 0
            || (int)($event['uid'] ?? 0) <= 0
        ) {
            throw new SalesInboundSyncException(
                'invalid_uidvalidity'
            );
        }

        $connection = $this->connection();

        if (!pg_query($connection, "BEGIN")) {
            throw new \RuntimeException(
                "Could not begin transaction."
            );
        }

        try {
            // The event and the cursor belong to one
            // UIDVALIDITY namespace. Lock the state row
            // and reject a stale namespace before writing
            // anything; the cursor UPDATE below repeats
            // the condition so a namespace change can
            // never be overwritten by this transaction.
            $stateResult = pg_query_params(
                $connection,
                "SELECT uidvalidity
                 FROM sales_mailbox_sync_state
                 WHERE mailbox_key = $1 AND folder = $2
                 FOR UPDATE",
                [
                    $event['mailbox_key'],
                    $event['folder']
                ]
            );

            if ($stateResult === false) {
                throw new \RuntimeException(
                    "Could not load mailbox sync state."
                );
            }

            $stateRow = pg_fetch_assoc($stateResult);

            if ($stateRow === false) {
                throw new SalesInboundSyncException(
                    'sync_state_missing'
                );
            }

            if (
                (int)($stateRow['uidvalidity'] ?? 0)
                    !== (int)$event['uidvalidity']
            ) {
                throw new SalesInboundSyncException(
                    'uidvalidity_changed'
                );
            }

            $result = pg_query_params(
                $connection,
                "INSERT INTO sales_inbound_events
                    (mailbox_key, folder, uidvalidity,
                     uid, provider_message_id_normalized,
                     from_email, to_email, subject,
                     email_date_at, body_text, headers,
                     processing_status, match_status,
                     status_reason, conversation_id,
                     sales_contact_id, sales_message_id,
                     classification, classification_reason,
                     classification_policy_version,
                     classification_signals, review_status,
                     affected_recipient, blocking_email)
                 VALUES
                    ($1, $2, $3, $4, $5, $6, $7, $8,
                     $9, $10, $11::jsonb, $12, $13, $14,
                     $15, $16, $17, $18, $19, $20,
                     $21::jsonb, $22, $23, $24)
                 ON CONFLICT
                    (mailbox_key, folder, uidvalidity, uid)
                 DO NOTHING
                 RETURNING *",
                [
                    $event['mailbox_key'],
                    $event['folder'],
                    $event['uidvalidity'],
                    $event['uid'],
                    $event['provider_message_id_normalized']
                        ?? null,
                    $event['from_email'] ?? null,
                    $event['to_email'] ?? null,
                    $event['subject'] ?? null,
                    $event['email_date_at'] ?? null,
                    $event['body_text'] ?? null,
                    json_encode(
                        (object)($event['headers'] ?? []),
                        JSON_UNESCAPED_SLASHES
                    ),
                    $event['processing_status'] ?? 'PENDING',
                    $event['match_status']
                        ?? 'NOT_EVALUATED',
                    $event['status_reason'] ?? null,
                    $event['conversation_id'] ?? null,
                    $event['sales_contact_id'] ?? null,
                    $event['sales_message_id'] ?? null,
                    $event['classification'] ?? null,
                    $event['classification_reason'] ?? null,
                    $event['classification_policy_version']
                        ?? null,
                    json_encode(
                        array_values(
                            $event['classification_signals']
                            ?? []
                        ),
                        JSON_UNESCAPED_SLASHES
                    ),
                    $event['review_status'] ?? 'NOT_REQUIRED',
                    $event['affected_recipient'] ?? null,
                    $event['blocking_email'] ?? null
                ]
            );

            if ($result === false) {
                throw new \RuntimeException(
                    "Could not persist inbound event."
                );
            }

            $row = pg_fetch_assoc($result);
            $created = $row !== false;

            if (!$created) {
                $existing = pg_query_params(
                    $connection,
                    "SELECT * FROM sales_inbound_events
                     WHERE mailbox_key = $1
                       AND folder = $2
                       AND uidvalidity = $3
                       AND uid = $4",
                    [
                        $event['mailbox_key'],
                        $event['folder'],
                        $event['uidvalidity'],
                        $event['uid']
                    ]
                );

                if ($existing === false) {
                    throw new \RuntimeException(
                        "Could not load existing inbound event."
                    );
                }

                $row = pg_fetch_assoc($existing);

                if ($row === false) {
                    throw new \RuntimeException(
                        "Inbound event conflict without row."
                    );
                }
            }

            $advance = pg_query_params(
                $connection,
                "UPDATE sales_mailbox_sync_state
                 SET {$cursorField} = GREATEST(
                        {$cursorField}, $3::bigint),
                     updated_at = CURRENT_TIMESTAMP
                 WHERE mailbox_key = $1 AND folder = $2
                   AND uidvalidity = $4",
                [
                    $event['mailbox_key'],
                    $event['folder'],
                    $event['uid'],
                    $event['uidvalidity']
                ]
            );

            if ($advance === false) {
                throw new \RuntimeException(
                    "Could not advance mailbox cursor."
                );
            }

            if (pg_affected_rows($advance) !== 1) {
                // Namespace changed under us: roll back
                // the event insert with the cursor.
                throw new SalesInboundSyncException(
                    'uidvalidity_changed'
                );
            }

            if (!pg_query($connection, "COMMIT")) {
                throw new \RuntimeException(
                    "Could not commit inbound event."
                );
            }

            return ['event' => $row, 'created' => $created];
        } catch (\Throwable $e) {
            pg_query($connection, "ROLLBACK");
            throw $e;
        }
    }

    public function findEvent(int $eventId): ?array
    {
        $result = pg_query_params(
            $this->connection(),
            "SELECT * FROM sales_inbound_events
             WHERE sales_inbound_event_id = $1",
            [$eventId]
        );

        if ($result === false) {
            throw new \RuntimeException(
                "Could not retrieve inbound event."
            );
        }

        $row = pg_fetch_assoc($result);

        return $row === false ? null : $row;
    }

    /**
     * Another already-routed event with the same
     * provider Message-ID, if any. Non-commercial
     * messages never register a sales_message, so
     * Message-ID dedupe must also consult the event
     * log or a duplicate copy would route twice.
     */
    public function findRoutedEventByMessageId(
        string $messageId,
        int $excludeEventId
    ): ?array {
        $result = pg_query_params(
            $this->connection(),
            "SELECT * FROM sales_inbound_events
             WHERE provider_message_id_normalized = $1
               AND sales_inbound_event_id <> $2
               AND processing_status IN
                   ('PROCESSED', 'QUARANTINED')
             ORDER BY sales_inbound_event_id ASC
             LIMIT 1",
            [$messageId, $excludeEventId]
        );

        if ($result === false) {
            throw new \RuntimeException(
                "Could not check duplicate inbound event."
            );
        }

        $row = pg_fetch_assoc($result);

        return $row === false ? null : $row;
    }

    /**
     * Events awaiting (re)processing from the durable
     * log, oldest first. Recovery path after a crash
     * between persistence and processing.
     *
     * @return array<int,array>
     */
    public function dueEvents(
        string $mailboxKey,
        string $folder,
        int $limit
    ): array {
        // Scoped to the mailbox/folder whose sync lock
        // the caller holds, so one mailbox worker can
        // never process (or race) another mailbox's
        // events. Deliberately NOT scoped by
        // uidvalidity: pending events from a previous
        // namespace stay recoverable after a reset.
        $result = pg_query_params(
            $this->connection(),
            "SELECT * FROM sales_inbound_events
             WHERE mailbox_key = $1
               AND folder = $2
               AND ((processing_status = 'PENDING'
                    AND (next_attempt_at IS NULL
                         OR next_attempt_at
                                <= CURRENT_TIMESTAMP))
                OR (processing_status = 'FAILED'
                    AND next_attempt_at IS NOT NULL
                    AND next_attempt_at
                            <= CURRENT_TIMESTAMP))
             ORDER BY sales_inbound_event_id ASC
             LIMIT $3",
            [$mailboxKey, $folder, $limit]
        );

        if ($result === false) {
            throw new \RuntimeException(
                "Could not retrieve due inbound events."
            );
        }

        $rows = [];

        while ($row = pg_fetch_assoc($result)) {
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * Update processing outcome. Only allowlisted
     * columns can be written.
     */
    public function updateEvent(
        int $eventId,
        array $fields
    ): void {
        $this->updateEventInTransaction(
            $this->connection(),
            $eventId,
            $fields
        );
    }

    /**
     * Same allowlisted update on a caller-owned
     * transaction connection, so hold association,
     * review resolution and the event row commit or
     * roll back together. The caller owns BEGIN,
     * COMMIT and ROLLBACK; this method never commits.
     */
    public function updateEventInTransaction(
        $connection,
        int $eventId,
        array $fields
    ): void {
        $allowed = [
            'processing_status',
            'match_status',
            'status_reason',
            'conversation_id',
            'sales_contact_id',
            'sales_message_id',
            'attempts',
            'next_attempt_at',
            'last_error',
            'processed_at',
            'classification',
            'classification_reason',
            'classification_policy_version',
            'classification_signals',
            'review_status',
            'reviewed_by',
            'reviewed_at',
            'review_action',
            'classification_override_by',
            'classification_override_at',
            'classification_override_reason',
            'affected_recipient',
            'blocking_email'
        ];

        $sets = [];
        $params = [$eventId];

        foreach ($fields as $column => $value) {
            if (!in_array($column, $allowed, true)) {
                throw new \InvalidArgumentException(
                    "Invalid inbound event field."
                );
            }

            if ($column === 'classification_signals'
                && is_array($value)
            ) {
                $value = json_encode(
                    array_values($value),
                    JSON_UNESCAPED_SLASHES
                );
            }

            $params[] = $value;
            $sets[] = $column . ' = $' . count($params)
                . ($column === 'classification_signals'
                    ? '::jsonb' : '');
        }

        if ($sets === []) {
            return;
        }

        $result = pg_query_params(
            $connection,
            "UPDATE sales_inbound_events SET "
            . implode(', ', $sets)
            . ", updated_at = CURRENT_TIMESTAMP
               WHERE sales_inbound_event_id = $1",
            $params
        );

        if (
            $result === false
            || pg_affected_rows($result) !== 1
        ) {
            throw new \RuntimeException(
                "Could not update inbound event."
            );
        }
    }

    public function markBootstrapCompleted(
        string $mailboxKey,
        string $folder,
        int $expectedUidvalidity
    ): void {
        $result = pg_query_params(
            $this->connection(),
            "UPDATE sales_mailbox_sync_state
             SET bootstrap_completed_at =
                    COALESCE(bootstrap_completed_at,
                             CURRENT_TIMESTAMP),
                 updated_at = CURRENT_TIMESTAMP
             WHERE mailbox_key = $1 AND folder = $2
               AND uidvalidity = $3",
            [$mailboxKey, $folder, $expectedUidvalidity]
        );

        if ($result === false) {
            throw new \RuntimeException(
                "Could not complete mailbox bootstrap."
            );
        }

        if (pg_affected_rows($result) !== 1) {
            throw new SalesInboundSyncException(
                'uidvalidity_changed'
            );
        }
    }

    /**
     * Persist the controlled outcome category of a sync
     * run (null only on complete success). Creates a
     * diagnostic-only state row when the very first
     * sync fails before bootstrap: uidvalidity and
     * bootstrap_uidnext stay NULL, so the next run
     * still requires a valid boundary and no mail is
     * classified active. A stale worker never
     * overwrites the diagnostic of a newer namespace.
     */
    public function recordSyncOutcome(
        string $mailboxKey,
        string $folder,
        ?string $errorCategory,
        ?int $expectedUidvalidity = null
    ): void {
        if (
            $errorCategory !== null
            && !in_array(
                $errorCategory,
                SalesInboundSyncException::CATEGORIES,
                true
            )
        ) {
            $errorCategory = 'sync_failed';
        }

        $result = pg_query_params(
            $this->connection(),
            "INSERT INTO sales_mailbox_sync_state
                (mailbox_key, folder, uidvalidity,
                 last_uid, bootstrap_uidnext,
                 historical_last_uid, last_sync_at,
                 last_error)
             VALUES ($1, $2, NULL, 0, NULL, 0,
                     CURRENT_TIMESTAMP, $3)
             ON CONFLICT (mailbox_key, folder)
             DO UPDATE SET
                last_sync_at = CURRENT_TIMESTAMP,
                last_error = EXCLUDED.last_error,
                updated_at = CURRENT_TIMESTAMP
             WHERE $4::bigint IS NULL
                OR sales_mailbox_sync_state.uidvalidity
                        IS NULL
                OR sales_mailbox_sync_state.uidvalidity
                        = $4::bigint",
            [
                $mailboxKey,
                $folder,
                $errorCategory,
                $expectedUidvalidity
            ]
        );

        if ($result === false) {
            throw new \RuntimeException(
                "Could not record mailbox sync outcome."
            );
        }
    }

    /**
     * Operator review queue: classified and quarantined
     * events, pending review first, newest first.
     * Bounded; body text and raw headers are never
     * returned here. The exact blocking identity comes
     * from the persisted snapshot and the ACTIVE hold
     * association, never from the mutable contact row.
     *
     * @return array<int,array>
     */
    public function listForReview(
        int $limit = 50,
        ?string $reviewStatus = null,
        ?string $classification = null
    ): array {
        $limit = max(1, min(200, $limit));
        $where = [];
        $params = [];

        if ($reviewStatus !== null) {
            $params[] = $reviewStatus;
            $where[] = 'e.review_status = $'
                . count($params);
        }
        if ($classification !== null) {
            $params[] = $classification;
            $where[] = 'e.classification = $'
                . count($params);
        }

        $params[] = $limit;
        $result = pg_query_params(
            $this->connection(),
            self::reviewSelect(false)
            . ($where !== []
                ? ' WHERE ' . implode(' AND ', $where)
                : '')
            . " ORDER BY
                    (e.review_status = 'PENDING_REVIEW')
                        DESC,
                    e.sales_inbound_event_id DESC
                LIMIT $" . count($params),
            $params
        );

        if ($result === false) {
            throw new \RuntimeException(
                "Could not list inbound events."
            );
        }

        $rows = [];
        while ($row = pg_fetch_assoc($result)) {
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * One event for the authorized operator detail
     * view, including the bounded evidence excerpt
     * source (body_text). Callers must sanitize and
     * bound the excerpt before rendering; the list
     * view never carries it.
     */
    public function findForReview(
        int $eventId
    ): ?array {
        $result = pg_query_params(
            $this->connection(),
            self::reviewSelect(true)
            . ' WHERE e.sales_inbound_event_id = $1',
            [$eventId]
        );

        if ($result === false) {
            throw new \RuntimeException(
                "Could not retrieve inbound event."
            );
        }

        $row = pg_fetch_assoc($result);

        return $row === false ? null : $row;
    }

    private static function reviewSelect(
        bool $withBody
    ): string {
        return "SELECT e.sales_inbound_event_id,
                    e.mailbox_key, e.folder, e.uid,
                    e.provider_message_id_normalized,
                    e.from_email, e.to_email, e.subject,
                    e.email_date_at,
                    e.processing_status, e.match_status,
                    e.status_reason, e.classification,
                    e.classification_reason,
                    e.classification_policy_version,
                    e.classification_signals,
                    e.review_status, e.reviewed_by,
                    e.reviewed_at, e.review_action,
                    e.conversation_id,
                    e.sales_contact_id,
                    e.sales_message_id, e.attempts,
                    e.last_error, e.affected_recipient,
                    e.blocking_email, e.created_at,
                    e.updated_at"
            . ($withBody ? ', e.body_text' : '')
            . ", ha.sales_communication_hold_event_id
                    AS hold_event_id,
                    ha.email AS hold_event_email,
                    ha.reason AS hold_event_reason,
                    h.sales_communication_hold_id
                    AS hold_id,
                    h.email AS hold_email,
                    h.reason AS hold_reason,
                    h.status AS hold_status,
                    h.sales_company_id AS hold_company_id,
                    h.sales_contact_id AS hold_contact_id,
                    (SELECT COUNT(*)
                     FROM sales_communication_hold_events
                         active_events
                     WHERE active_events
                             .sales_communication_hold_id
                         = h.sales_communication_hold_id
                       AND active_events.status
                         = 'ACTIVE')
                    AS blocking_events_count
             FROM sales_inbound_events e
             LEFT JOIN LATERAL (
                    SELECT *
                    FROM sales_communication_hold_events
                    WHERE sales_inbound_event_id
                        = e.sales_inbound_event_id
                    ORDER BY (status = 'ACTIVE') DESC,
                             sales_communication_hold_event_id
                                 DESC
                    LIMIT 1
                  ) ha ON TRUE
             LEFT JOIN sales_communication_holds h
                    ON h.sales_communication_hold_id
                        = ha.sales_communication_hold_id";
    }

    /**
     * Operational visibility: event counts by status.
     *
     * @return array<string,int>
     */
    public function countsByStatus(): array
    {
        $result = pg_query(
            $this->connection(),
            "SELECT processing_status, COUNT(*) AS total
             FROM sales_inbound_events
             GROUP BY processing_status"
        );

        if ($result === false) {
            throw new \RuntimeException(
                "Could not count inbound events."
            );
        }

        $counts = [];

        while ($row = pg_fetch_assoc($result)) {
            $counts[$row['processing_status']] =
                (int)$row['total'];
        }

        return $counts;
    }
}
