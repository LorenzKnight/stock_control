<?php

namespace App\AiSales;

/**
 * Operator review of classified/quarantined inbound
 * events (Phase 5A-2).
 *
 * Safety contract:
 * - Identity is exact and persisted: confirm/release
 *   act only on the event's blocking_email snapshot,
 *   which must equal its ACTIVE hold association email
 *   and the hold email. The mutable contact row and
 *   the (forgeable) sender are never used to
 *   reconstruct who is blocked or suppressed.
 * - Only an unresolved event can be resolved:
 *   review_status must be PENDING_REVIEW and the
 *   event must not be HISTORICAL. Confirm/release
 *   additionally require a valid ACTIVE association;
 *   dismiss requires that there is none. A repeated,
 *   stale or concurrent action therefore cannot
 *   overwrite a newer operator decision - the event
 *   row lock serializes reviewers and the second one
 *   sees the resolved state and is rejected. An
 *   optional expected_updated_at adds optimistic
 *   stale-view detection for the UI.
 * - Resolution is atomic: event, association, hold
 *   finalization and (on confirm) suppression commit
 *   or roll back together, under the event row lock
 *   then the recipient lock (6958), preserving the
 *   global 6954 -> 6958 -> 6955 order. A send claim
 *   holding 6958 across SMTP therefore cannot
 *   interleave with a release or a suppression.
 * - Resolving one event resolves only its own
 *   association. While other ACTIVE blocking events
 *   remain for the same email - including one that
 *   arrived during review - the hold stays ACTIVE
 *   and communication stays blocked.
 * - Suppression reason follows the event: a hard
 *   bounce confirms as HARD_BOUNCE, never OPT_OUT;
 *   an opt-out (or ambiguous opt-out) confirms as
 *   OPT_OUT. Inbound mail alone never suppresses:
 *   only this authorized human confirmation does.
 *
 * Actions:
 * - confirm_suppression (legacy alias confirm_opt_out):
 *   register permanent suppression for the exact
 *   blocking email and resolve this event.
 * - release_hold: resolve this event without
 *   suppression; the hold is released only when it
 *   was the last blocking event.
 * - dismiss: resolve a non-blocking quarantined
 *   event without side effects.
 * - override_classification: set a new classification
 *   with a mandatory reason and requeue routing. The
 *   blocking association stays ACTIVE (fail-closed)
 *   until the worker routes the reclassified event.
 *
 * The service never sends or approves communication.
 * Authorization (root_access/system_admin) is
 * enforced by the endpoints before calling here.
 */
class SalesInboundReviewService
{
    /** @var string[] */
    public const ACTIONS = [
        'confirm_suppression',
        'confirm_opt_out',
        'release_hold',
        'dismiss',
        'override_classification'
    ];

    public const MAX_EXCERPT_CHARS = 280;

    public function __construct(
        private SalesInboundEventRepository $events =
            new SalesInboundEventRepository(),
        private SalesCommunicationHoldRepository $holds =
            new SalesCommunicationHoldRepository(),
        private SalesOutreachJobRepository $suppressions =
            new SalesOutreachJobRepository(),
        private SalesContactRepository $contacts =
            new SalesContactRepository()
    ) {
    }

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
     * @return array<int,array> sanitized event views
     *         (structured evidence, no body text)
     */
    public function listEvents(
        int $limit = 50,
        ?string $reviewStatus = null,
        ?string $classification = null
    ): array {
        if (
            $reviewStatus !== null
            && !in_array($reviewStatus, [
                'NOT_REQUIRED',
                'PENDING_REVIEW',
                'RESOLVED'
            ], true)
        ) {
            throw new \InvalidArgumentException(
                'Invalid review status filter.'
            );
        }
        if (
            $classification !== null
            && !in_array(
                $classification,
                SalesInboundClassifier::CLASSIFICATIONS,
                true
            )
        ) {
            throw new \InvalidArgumentException(
                'Invalid classification filter.'
            );
        }

        return array_map(
            static fn (array $row): array =>
                self::publicView($row),
            $this->events->listForReview(
                $limit,
                $reviewStatus,
                $classification
            )
        );
    }

    /**
     * Authorized detail view: structured evidence plus
     * a bounded plain-text excerpt. No raw headers, no
     * HTML, no credentials.
     */
    public function getEventDetail(int $eventId): array
    {
        if ($eventId <= 0) {
            throw new \InvalidArgumentException(
                'Invalid review request.'
            );
        }

        $row = $this->events->findForReview($eventId);

        if ($row === null) {
            throw new \RuntimeException(
                'Inbound event not found.'
            );
        }

        $view = self::publicView($row);
        $view['evidence_excerpt'] =
            self::excerpt((string)($row['body_text'] ?? ''));

        return $view;
    }

    /**
     * Resolve one event atomically. Returns the updated
     * view, including hold state and how many blocking
     * events remain for the exact email.
     *
     * @param array{
     *   classification?:?string, reason?:?string,
     *   expected_updated_at?:?string
     * } $input
     */
    public function resolve(
        int $eventId,
        string $action,
        int $userId,
        array $input = []
    ): array {
        if ($eventId <= 0 || $userId <= 0) {
            throw new \InvalidArgumentException(
                'Invalid review request.'
            );
        }
        if (!in_array($action, self::ACTIONS, true)) {
            throw new \InvalidArgumentException(
                'Invalid review action.'
            );
        }
        if ($action === 'confirm_opt_out') {
            $action = 'confirm_suppression';
        }

        $reason = trim((string)($input['reason'] ?? ''));
        if (mb_strlen($reason) > 255) {
            throw new \InvalidArgumentException(
                'Review reason is too long.'
            );
        }

        $classification = trim(
            (string)($input['classification'] ?? '')
        );
        if ($action === 'override_classification') {
            if (!in_array(
                $classification,
                SalesInboundClassifier::CLASSIFICATIONS,
                true
            )) {
                throw new \InvalidArgumentException(
                    'Invalid classification override.'
                );
            }
            if ($reason === '') {
                throw new \InvalidArgumentException(
                    'Override reason is required.'
                );
            }
        }

        $expectedUpdatedAt = trim(
            (string)($input['expected_updated_at'] ?? '')
        );

        $conn = $this->connection();

        if (
            pg_transaction_status($conn)
                !== PGSQL_TRANSACTION_IDLE
            || !pg_query($conn, 'BEGIN')
        ) {
            throw new \RuntimeException(
                'Could not begin review transaction.'
            );
        }

        try {
            $event = $this->lockEvent($conn, $eventId);

            if ($event === null) {
                throw new \RuntimeException(
                    'Inbound event not found.'
                );
            }

            $this->assertResolvable(
                $event,
                $expectedUpdatedAt
            );

            switch ($action) {
                case 'confirm_suppression':
                    $this->confirmSuppression(
                        $conn,
                        $event,
                        $userId
                    );
                    break;
                case 'release_hold':
                    $this->releaseHold(
                        $conn,
                        $event,
                        $userId,
                        $reason
                    );
                    break;
                case 'dismiss':
                    $this->dismiss($conn, $event, $userId);
                    break;
                case 'override_classification':
                    $this->overrideClassification(
                        $conn,
                        $event,
                        $userId,
                        $classification,
                        $reason
                    );
                    break;
            }

            if (!pg_query($conn, 'COMMIT')) {
                throw new \RuntimeException(
                    'Could not commit review transaction.'
                );
            }
        } catch (\Throwable $e) {
            pg_query($conn, 'ROLLBACK');
            throw $e;
        }

        return $this->getEventDetail($eventId);
    }

    /**
     * Valid transitions only: an unresolved, non-
     * historical event, optionally matching the
     * version the operator actually saw.
     */
    private function assertResolvable(
        array $event,
        string $expectedUpdatedAt
    ): void {
        if (
            ($event['processing_status'] ?? '')
                === 'HISTORICAL'
        ) {
            // Historical mail is never replayed or
            // acted on, not even by an operator action
            // on a stale queue entry.
            throw new \RuntimeException(
                'Historical events cannot be reviewed.'
            );
        }

        if (
            ($event['review_status'] ?? '')
                !== 'PENDING_REVIEW'
        ) {
            throw new \RuntimeException(
                'Inbound event is not pending review.'
            );
        }

        if (
            $expectedUpdatedAt !== ''
            && $expectedUpdatedAt
                !== (string)($event['updated_at'] ?? '')
        ) {
            throw new \RuntimeException(
                'Inbound event changed since it was '
                . 'loaded; reload before resolving.'
            );
        }
    }

    private function confirmSuppression(
        $conn,
        array $event,
        int $userId
    ): void {
        [$association, $email] =
            $this->blockingIdentity($conn, $event);

        $suppressionReason = self::suppressionReason(
            $event,
            $association
        );

        if ($suppressionReason === null) {
            throw new \RuntimeException(
                'Event classification cannot be '
                . 'confirmed as suppression.'
            );
        }

        [$companyId, $contactId] =
            $this->exactContactRefs($event, $association, $email);

        $this->suppressions->suppressEmailInTransaction(
            $conn,
            $email,
            $suppressionReason,
            $companyId,
            $contactId,
            $userId,
            false
        );

        $this->resolveAssociationAndEvent(
            $conn,
            $event,
            $association,
            $userId,
            'confirm_suppression'
        );
    }

    private function releaseHold(
        $conn,
        array $event,
        int $userId,
        string $reason
    ): void {
        [$association] =
            $this->blockingIdentity($conn, $event);

        $this->resolveAssociationAndEvent(
            $conn,
            $event,
            $association,
            $userId,
            'release_hold',
            $reason !== ''
                ? $reason
                : 'Released by operator review.'
        );
    }

    private function dismiss(
        $conn,
        array $event,
        int $userId
    ): void {
        if ($this->activeAssociation(
            $conn,
            (int)$event['sales_inbound_event_id']
        ) !== null) {
            // Dismissing a blocking event would orphan
            // the hold: no pending event would remain to
            // release it. The operator must confirm or
            // release explicitly.
            throw new \RuntimeException(
                'Blocking events cannot be dismissed; '
                . 'confirm suppression or release the '
                . 'hold.'
            );
        }

        $this->markReviewed(
            $conn,
            (int)$event['sales_inbound_event_id'],
            $userId,
            'dismiss'
        );
    }

    private function overrideClassification(
        $conn,
        array $event,
        int $userId,
        string $classification,
        string $reason
    ): void {
        // The ACTIVE association (if any) deliberately
        // stays in place: communication remains blocked
        // until the worker routes the reclassified
        // event and detaches or re-attaches it.
        $this->events->updateEventInTransaction(
            $conn,
            (int)$event['sales_inbound_event_id'],
            [
                'classification' => $classification,
                'classification_reason' =>
                    'operator_override',
                'classification_policy_version' =>
                    SalesInboundClassifier::POLICY_VERSION,
                'classification_override_by' => $userId,
                'classification_override_at' =>
                    gmdate('Y-m-d H:i:sP'),
                'classification_override_reason' => $reason,
                'processing_status' => 'PENDING',
                'review_status' => 'PENDING_REVIEW',
                'reviewed_by' => $userId,
                'reviewed_at' => gmdate('Y-m-d H:i:sP'),
                'review_action' =>
                    'override_classification',
                'attempts' => 0,
                'next_attempt_at' => null,
                'last_error' => null,
                'processed_at' => null
            ]
        );
    }

    /**
     * The exact blocking identity for confirm/release:
     * event blocking_email snapshot, ACTIVE association
     * and ACTIVE hold must all agree. Anything else is
     * rejected without side effects - never repaired by
     * guessing from the contact or the sender.
     *
     * Locks the recipient (6958) after the event row,
     * then re-reads association and hold under it, so
     * a blocking event arriving during review is
     * either fully associated before finalization is
     * decided or creates a fresh hold afterwards.
     *
     * @return array{0:array,1:string}
     */
    private function blockingIdentity(
        $conn,
        array $event
    ): array {
        $eventId = (int)$event['sales_inbound_event_id'];
        $email = mb_strtolower(trim(
            (string)($event['blocking_email'] ?? '')
        ));

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new \RuntimeException(
                'Event has no exact blocking identity.'
            );
        }

        $this->holds->lockRecipientInTransaction(
            $conn,
            $email
        );

        $association = $this->activeAssociation(
            $conn,
            $eventId
        );

        if (
            $association === null
            || mb_strtolower(trim(
                (string)$association['email']
            )) !== $email
            || mb_strtolower(trim(
                (string)($association['hold_email'] ?? '')
            )) !== $email
            || ($association['hold_status'] ?? '')
                !== 'ACTIVE'
        ) {
            throw new \RuntimeException(
                'Event has no valid active hold '
                . 'association.'
            );
        }

        return [$association, $email];
    }

    /**
     * Suppression reason from the event itself: a hard
     * bounce is never recorded as an opt-out, and a
     * non-blocking classification can never be
     * confirmed into suppression.
     */
    private static function suppressionReason(
        array $event,
        array $association
    ): ?string {
        $classification =
            (string)($event['classification'] ?? '');
        $associationReason =
            (string)($association['reason'] ?? '');

        if (
            $classification
                === SalesInboundClassifier::HARD_BOUNCE
            || $associationReason
                === 'BOUNCE_PENDING_REVIEW'
        ) {
            return 'HARD_BOUNCE';
        }

        if (
            $classification
                === SalesInboundClassifier::OPT_OUT
            || (
                $classification
                    === SalesInboundClassifier::AMBIGUOUS
                && $associationReason
                    === 'AMBIGUOUS_PENDING_REVIEW'
            )
        ) {
            return 'OPT_OUT';
        }

        return null;
    }

    /**
     * Company/contact refs for the suppression audit
     * row, attached only when that contact's CURRENT
     * email is still exactly the blocked snapshot. A
     * contact whose email changed after the hold is
     * left untouched and unreferenced; the suppression
     * itself is keyed by the exact email.
     *
     * @return array{0:?int,1:?int}
     */
    private function exactContactRefs(
        array $event,
        array $association,
        string $email
    ): array {
        $candidates = [
            (int)($event['sales_contact_id'] ?? 0),
            (int)($association['hold_contact_id'] ?? 0)
        ];

        foreach (array_unique($candidates) as $contactId) {
            if ($contactId <= 0) {
                continue;
            }
            $contact = $this->contacts->findById($contactId);
            if (
                $contact !== null
                && mb_strtolower(trim(
                    (string)($contact['email'] ?? '')
                )) === $email
            ) {
                return [
                    (int)(
                        $contact['sales_company_id'] ?? 0
                    ) ?: null,
                    $contactId
                ];
            }
        }

        return [null, null];
    }

    /**
     * Resolve this event's association and review state
     * and finalize the hold only when no ACTIVE
     * blocking association remains for the email.
     */
    private function resolveAssociationAndEvent(
        $conn,
        array $event,
        array $association,
        int $userId,
        string $action,
        string $holdReason =
            'All blocking events resolved.'
    ): void {
        $result = pg_query_params(
            $conn,
            "UPDATE sales_communication_hold_events
             SET status = 'RESOLVED',
                 resolved_by = $2,
                 resolved_at = CURRENT_TIMESTAMP,
                 resolution_action = $3,
                 updated_at = CURRENT_TIMESTAMP
             WHERE sales_communication_hold_event_id = $1
               AND status = 'ACTIVE'",
            [
                (int)$association[
                    'sales_communication_hold_event_id'
                ],
                $userId,
                $action
            ]
        );

        if (
            $result === false
            || pg_affected_rows($result) !== 1
        ) {
            throw new \RuntimeException(
                'Could not resolve hold association.'
            );
        }

        $this->markReviewed(
            $conn,
            (int)$event['sales_inbound_event_id'],
            $userId,
            $action
        );

        $this->holds->finalizeHoldInTransaction(
            $conn,
            (int)$association[
                'sales_communication_hold_id'
            ],
            $userId,
            $holdReason
        );
    }

    private function markReviewed(
        $conn,
        int $eventId,
        int $userId,
        string $action
    ): void {
        $this->events->updateEventInTransaction(
            $conn,
            $eventId,
            [
                'review_status' => 'RESOLVED',
                'reviewed_by' => $userId,
                'reviewed_at' => gmdate('Y-m-d H:i:sP'),
                'review_action' => $action
            ]
        );
    }

    private function lockEvent(
        $conn,
        int $eventId
    ): ?array {
        $result = pg_query_params(
            $conn,
            "SELECT * FROM sales_inbound_events
             WHERE sales_inbound_event_id = $1
             FOR UPDATE",
            [$eventId]
        );

        if ($result === false) {
            throw new \RuntimeException(
                'Could not lock inbound event.'
            );
        }

        $row = pg_fetch_assoc($result);

        return $row === false ? null : $row;
    }

    private function activeAssociation(
        $conn,
        int $eventId
    ): ?array {
        $result = pg_query_params(
            $conn,
            "SELECT ha.*,
                    h.email AS hold_email,
                    h.status AS hold_status,
                    h.sales_company_id AS hold_company_id,
                    h.sales_contact_id AS hold_contact_id
             FROM sales_communication_hold_events ha
             JOIN sales_communication_holds h
               ON h.sales_communication_hold_id
                   = ha.sales_communication_hold_id
             WHERE ha.sales_inbound_event_id = $1
               AND ha.status = 'ACTIVE'
             FOR UPDATE OF ha, h",
            [$eventId]
        );

        if ($result === false) {
            throw new \RuntimeException(
                'Could not load hold association.'
            );
        }

        $row = pg_fetch_assoc($result);

        return $row === false ? null : $row;
    }

    /**
     * Bounded plain-text evidence excerpt: tags and
     * control characters stripped, whitespace
     * collapsed, hard character bound. Rendered by the
     * UI as escaped text, never as HTML.
     */
    public static function excerpt(string $body): string
    {
        $text = strip_tags($body);
        $text = preg_replace(
            '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u',
            ' ',
            $text
        ) ?? '';
        $text = preg_replace('/\s+/u', ' ', $text) ?? '';
        $text = trim($text);

        if (mb_strlen($text) > self::MAX_EXCERPT_CHARS) {
            $text = rtrim(mb_substr(
                $text,
                0,
                self::MAX_EXCERPT_CHARS
            )) . '…';
        }

        return $text;
    }

    /**
     * Sanitized operator view: exact affected/blocking
     * identity, classification and reason, hold state
     * and remaining blocking count. No body text (the
     * detail view adds a bounded excerpt), no raw
     * headers, controlled codes only.
     */
    public static function publicView(array $row): array
    {
        $signals = $row['classification_signals'] ?? [];
        if (is_string($signals)) {
            $signals = json_decode($signals, true) ?: [];
        }

        $subject = $row['subject'] ?? null;
        if (is_string($subject)) {
            $subject = mb_substr($subject, 0, 200);
        }

        return [
            'sales_inbound_event_id' =>
                (int)$row['sales_inbound_event_id'],
            'from_email' => $row['from_email'] ?? null,
            'to_email' => $row['to_email'] ?? null,
            'subject' => $subject,
            'email_date_at' =>
                $row['email_date_at'] ?? null,
            'processing_status' =>
                $row['processing_status'] ?? null,
            'match_status' => $row['match_status'] ?? null,
            'status_reason' =>
                $row['status_reason'] ?? null,
            'classification' =>
                $row['classification'] ?? null,
            'classification_reason' =>
                $row['classification_reason'] ?? null,
            'classification_policy_version' =>
                $row['classification_policy_version']
                ?? null,
            'classification_signals' =>
                array_values(array_filter(
                    (array)$signals,
                    'is_string'
                )),
            'affected_recipient' =>
                $row['affected_recipient'] ?? null,
            'blocking_email' =>
                $row['blocking_email'] ?? null,
            'hold_status' => $row['hold_status'] ?? null,
            'hold_reason' =>
                $row['hold_event_reason']
                ?? $row['hold_reason'] ?? null,
            'blocking_events_count' => isset(
                $row['blocking_events_count']
            ) ? (int)$row['blocking_events_count'] : 0,
            'review_status' =>
                $row['review_status'] ?? null,
            'review_action' =>
                $row['review_action'] ?? null,
            'conversation_id' =>
                isset($row['conversation_id'])
                    ? (int)$row['conversation_id'] : null,
            'sales_contact_id' =>
                isset($row['sales_contact_id'])
                    ? (int)$row['sales_contact_id'] : null,
            'created_at' => $row['created_at'] ?? null,
            'updated_at' => $row['updated_at'] ?? null
        ];
    }
}
