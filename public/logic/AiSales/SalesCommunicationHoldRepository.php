<?php

namespace App\AiSales;

/**
 * Reversible communication holds (Phase 5A-2).
 *
 * A hold is the pending-review block applied when an
 * inbound opt-out or bounce cannot yet be trusted as
 * an irreversible suppression: the From header, any
 * Authentication-Results header and even a DSN quoting
 * our outbound Message-ID are forgeable, so inbound
 * mail alone never permanently suppresses anyone, but
 * communication must still stop immediately until an
 * authorized operator resolves it.
 *
 * Exact identity and multiple events:
 * - The blocked address is captured at routing time
 *   (event blocking_email + association email + hold
 *   email, all the same lower-cased snapshot) and is
 *   never reconstructed from the mutable contact row
 *   or the sender at review time.
 * - One ACTIVE hold exists per email, and EVERY
 *   unresolved blocking event is durably associated
 *   with it in sales_communication_hold_events.
 *   Resolving one event resolves only its own
 *   association; the hold is released (or converted
 *   to suppression) only when no ACTIVE association
 *   remains. A new blocking event arriving during
 *   review therefore keeps communication blocked.
 *
 * Lock ordering: flows that touch an event lock the
 * event row first, then the recipient advisory lock
 * (6958) - the same lock claimForSend() holds across
 * SMTP and approve() takes before the conversation
 * lock (6955). Global order stays 6954 -> 6958 ->
 * 6955; hold flows never acquire 6954/6955, and two
 * recipient locks (reclassification moving an event
 * between addresses) are taken in sorted email order,
 * so no cycle is possible. A hold can never
 * interleave between the final send-eligibility
 * check and delivery, and a release can never
 * interleave inside an in-flight claim either.
 */
class SalesCommunicationHoldRepository
{
    /** @var string[] */
    public const REASONS = [
        'OPT_OUT_PENDING_REVIEW',
        'BOUNCE_PENDING_REVIEW',
        'AMBIGUOUS_PENDING_REVIEW'
    ];

    private SalesInboundEventRepository $events;

    public function __construct(
        ?SalesInboundEventRepository $events = null
    ) {
        $this->events = $events
            ?? new SalesInboundEventRepository();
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
     * Create (or reuse) the active hold for a recipient,
     * optionally associating one blocking event.
     * Idempotent: one ACTIVE hold per email and one
     * ACTIVE association per event, so retrying an
     * inbound event cannot stack holds or associations.
     * Returns the hold row.
     */
    public function createHold(
        string $email,
        string $reason,
        ?int $sourceEventId = null,
        ?int $companyId = null,
        ?int $contactId = null,
        ?int $createdBy = null
    ): array {
        $email = self::normalizeEmail($email, $reason);
        $conn = $this->connection();
        $this->begin($conn);

        try {
            if ($sourceEventId !== null) {
                $event = $this->lockEvent(
                    $conn,
                    $sourceEventId
                );
                if ($event === null) {
                    throw new \RuntimeException(
                        "Hold source event not found."
                    );
                }
                if (
                    ($event['review_status'] ?? '')
                        === 'RESOLVED'
                    || ($event['processing_status'] ?? '')
                        === 'HISTORICAL'
                ) {
                    throw new \RuntimeException(
                        "Hold source event already "
                        . "resolved or historical."
                    );
                }
            }

            $this->lockRecipients(
                $conn,
                $this->emailsToLock(
                    $conn,
                    $email,
                    $sourceEventId
                )
            );

            $hold = $this->ensureActiveHold(
                $conn,
                $email,
                $reason,
                $sourceEventId,
                $companyId,
                $contactId,
                $createdBy
            );

            if ($sourceEventId !== null) {
                $this->attachAssociation(
                    $conn,
                    (int)$hold[
                        'sales_communication_hold_id'
                    ],
                    $sourceEventId,
                    $email,
                    $reason
                );
            }

            $this->cancelFollowUps($conn, $email, $reason);

            $this->commit($conn);

            return $hold;
        } catch (\Throwable $e) {
            pg_query($conn, 'ROLLBACK');
            throw $e;
        }
    }

    /**
     * Atomically route one blocking event: create or
     * reuse the hold, associate THIS event with it and
     * persist the routed event fields (including the
     * exact blocking_email snapshot) in one
     * transaction. Returns the hold row, or null when
     * the event was already resolved by an operator or
     * is historical - a worker retry must never
     * recreate a resolved hold or replay history.
     */
    public function attachBlockingEventAndRoute(
        string $email,
        string $reason,
        int $eventId,
        ?int $companyId,
        ?int $contactId,
        array $eventFields
    ): ?array {
        $email = self::normalizeEmail($email, $reason);
        $conn = $this->connection();
        $this->begin($conn);

        try {
            $event = $this->lockEvent($conn, $eventId);

            if (
                $event === null
                || ($event['review_status'] ?? '')
                    === 'RESOLVED'
                || ($event['processing_status'] ?? '')
                    === 'HISTORICAL'
            ) {
                pg_query($conn, 'ROLLBACK');
                return null;
            }

            $this->lockRecipients(
                $conn,
                $this->emailsToLock($conn, $email, $eventId)
            );

            $hold = $this->ensureActiveHold(
                $conn,
                $email,
                $reason,
                $eventId,
                $companyId,
                $contactId,
                null
            );

            $this->attachAssociation(
                $conn,
                (int)$hold['sales_communication_hold_id'],
                $eventId,
                $email,
                $reason
            );

            $eventFields['blocking_email'] = $email;
            $this->events->updateEventInTransaction(
                $conn,
                $eventId,
                $eventFields
            );

            $this->cancelFollowUps($conn, $email, $reason);

            $this->commit($conn);

            return $hold;
        } catch (\Throwable $e) {
            pg_query($conn, 'ROLLBACK');
            throw $e;
        }
    }

    /**
     * Atomically route one non-blocking event: resolve
     * its ACTIVE blocking association if it has one
     * (operator reclassification), finalize the hold
     * when no ACTIVE association remains, and persist
     * the routed event fields, in one transaction.
     * Other events' associations are untouched, so
     * their restrictions survive.
     */
    public function detachBlockingEventAndRoute(
        int $eventId,
        array $eventFields,
        string $resolutionAction = 'reclassified',
        ?int $userId = null
    ): bool {
        $conn = $this->connection();
        $this->begin($conn);

        try {
            $event = $this->lockEvent($conn, $eventId);

            if ($event === null) {
                throw new \RuntimeException(
                    "Inbound event not found."
                );
            }

            if (
                ($event['review_status'] ?? '')
                    === 'RESOLVED'
                || ($event['processing_status'] ?? '')
                    === 'HISTORICAL'
            ) {
                // An operator decision (or history) landed
                // while routing was in flight: never
                // overwrite it with routed fields.
                pg_query($conn, 'ROLLBACK');
                return false;
            }

            $association = $this->activeAssociation(
                $conn,
                $eventId
            );

            if ($association !== null) {
                $this->lockRecipients($conn, [
                    (string)$association['email']
                ]);
                // Re-read under the recipient lock: a
                // concurrent review may have resolved
                // this association first.
                $association = $this->activeAssociation(
                    $conn,
                    $eventId
                );
            }

            if ($association !== null) {
                $this->resolveAssociation(
                    $conn,
                    (int)$association[
                        'sales_communication_hold_event_id'
                    ],
                    $resolutionAction,
                    $userId
                );
                $this->finalizeHoldInTransaction(
                    $conn,
                    (int)$association[
                        'sales_communication_hold_id'
                    ],
                    $userId,
                    'All blocking events resolved.'
                );
            }

            $eventFields['blocking_email'] = null;
            $this->events->updateEventInTransaction(
                $conn,
                $eventId,
                $eventFields
            );

            $this->commit($conn);

            return true;
        } catch (\Throwable $e) {
            pg_query($conn, 'ROLLBACK');
            throw $e;
        }
    }


    /**
     * Phase 5C-1: an active hold cancels live follow-ups
     * for the exact blocked email in the same
     * transaction. The caller already holds the
     * recipient lock (6958); conversation locks (6955)
     * follow in sorted order, preserving the global
     * 6954 -> 6958 -> 6955 order.
     */
    private function cancelFollowUps(
        $conn,
        string $email,
        string $reason
    ): void {
        $code = match ($reason) {
            'OPT_OUT_PENDING_REVIEW' => 'opt_out_hold',
            'BOUNCE_PENDING_REVIEW' => 'hard_bounce_hold',
            default => 'communication_hold',
        };
        (new SalesFollowUpService($conn))
            ->cancelForRecipientInTransaction(
                $conn, $email, $code
            );
    }

    /**
     * Release an active hold that has NO unresolved
     * blocking event associated. Returns false when no
     * such hold exists - including when ACTIVE
     * associations remain, because releasing then
     * would silently drop other events' restrictions;
     * those must be resolved per event in review.
     */
    public function releaseHold(
        string $email,
        int $releasedBy,
        string $releaseReason,
        string $status = 'RELEASED'
    ): bool {
        $email = mb_strtolower(trim($email));

        if (
            !filter_var($email, FILTER_VALIDATE_EMAIL)
            || !in_array($status, [
                'RELEASED', 'CONVERTED_SUPPRESSION'
            ], true)
        ) {
            throw new \InvalidArgumentException(
                "Invalid hold release request."
            );
        }

        $conn = $this->connection();
        $this->begin($conn);

        try {
            $this->lockRecipients($conn, [$email]);

            $result = pg_query_params(
                $conn,
                "UPDATE sales_communication_holds h
                 SET status = $3,
                     released_by = $2,
                     released_at = CURRENT_TIMESTAMP,
                     release_reason = $4,
                     updated_at = CURRENT_TIMESTAMP
                 WHERE lower(h.email) = $1
                   AND h.status = 'ACTIVE'
                   AND NOT EXISTS (
                       SELECT 1
                       FROM sales_communication_hold_events
                           ha
                       WHERE ha
                               .sales_communication_hold_id
                           = h
                               .sales_communication_hold_id
                         AND ha.status = 'ACTIVE'
                   )",
                [
                    $email,
                    $releasedBy,
                    $status,
                    mb_substr(trim($releaseReason), 0, 255)
                ]
            );

            if ($result === false) {
                throw new \RuntimeException(
                    "Could not release communication hold."
                );
            }

            $released = pg_affected_rows($result) === 1;
            $this->commit($conn);

            return $released;
        } catch (\Throwable $e) {
            pg_query($conn, 'ROLLBACK');
            throw $e;
        }
    }

    public function activeHoldFor(
        string $email
    ): ?array {
        $result = pg_query_params(
            $this->connection(),
            "SELECT * FROM sales_communication_holds
             WHERE lower(email) = $1
               AND status = 'ACTIVE'",
            [mb_strtolower(trim($email))]
        );

        if ($result === false) {
            // Fail closed: an unverifiable hold lookup
            // is never "no hold".
            throw new \RuntimeException(
                'COMMUNICATION_HOLD_UNVERIFIABLE'
            );
        }

        $row = pg_fetch_assoc($result);

        return $row === false ? null : $row;
    }

    /** @return string[] lower-cased held emails */
    public function activeHoldEmails(): array
    {
        $result = pg_query(
            $this->connection(),
            "SELECT lower(email) AS email
             FROM sales_communication_holds
             WHERE status = 'ACTIVE'"
        );

        if ($result === false) {
            throw new \RuntimeException(
                'COMMUNICATION_HOLD_UNVERIFIABLE'
            );
        }

        $emails = [];
        while ($row = pg_fetch_assoc($result)) {
            $emails[] = (string)$row['email'];
        }

        return $emails;
    }

    /**
     * Number of unresolved blocking events keeping
     * this email blocked. Fail-closed on error.
     */
    public function blockingEventCount(
        string $email
    ): int {
        $result = pg_query_params(
            $this->connection(),
            "SELECT COUNT(*) FROM
                sales_communication_hold_events
             WHERE lower(email) = $1
               AND status = 'ACTIVE'",
            [mb_strtolower(trim($email))]
        );

        if ($result === false) {
            throw new \RuntimeException(
                'COMMUNICATION_HOLD_UNVERIFIABLE'
            );
        }

        return (int)pg_fetch_result($result, 0, 0);
    }

    // -------------------------------------------------
    // Transaction primitives for the review service.
    // The caller owns BEGIN/COMMIT/ROLLBACK, locks the
    // event row first and then the recipient lock via
    // lockRecipientInTransaction(), preserving the
    // event -> 6958 order used everywhere above.
    // -------------------------------------------------

    public function lockRecipientInTransaction(
        $conn,
        string $email
    ): void {
        $this->lockRecipients($conn, [
            mb_strtolower(trim($email))
        ]);
    }

    /**
     * Finalize a hold whose last ACTIVE association
     * was just resolved in this transaction: converted
     * when a permanent suppression exists for the exact
     * email, released otherwise. No-op (returns the
     * current status) while associations remain.
     */
    public function finalizeHoldInTransaction(
        $conn,
        int $holdId,
        ?int $userId,
        string $reason
    ): ?string {
        $result = pg_query_params(
            $conn,
            "SELECT h.status,
                    EXISTS (
                        SELECT 1
                        FROM sales_communication_hold_events
                            ha
                        WHERE ha
                                .sales_communication_hold_id
                            = h
                                .sales_communication_hold_id
                          AND ha.status = 'ACTIVE'
                    ) AS has_active,
                    EXISTS (
                        SELECT 1
                        FROM sales_contact_suppressions s
                        WHERE lower(s.email)
                            = lower(h.email)
                    ) AS suppressed
             FROM sales_communication_holds h
             WHERE h.sales_communication_hold_id = $1
             FOR UPDATE",
            [$holdId]
        );

        if ($result === false) {
            throw new \RuntimeException(
                "Could not load communication hold."
            );
        }

        $row = pg_fetch_assoc($result);

        if ($row === false) {
            return null;
        }

        if (
            $row['status'] !== 'ACTIVE'
            || $row['has_active'] === 't'
        ) {
            return (string)$row['status'];
        }

        $status = $row['suppressed'] === 't'
            ? 'CONVERTED_SUPPRESSION' : 'RELEASED';

        $update = pg_query_params(
            $conn,
            "UPDATE sales_communication_holds
             SET status = $2,
                 released_by = $3,
                 released_at = CURRENT_TIMESTAMP,
                 release_reason = $4,
                 updated_at = CURRENT_TIMESTAMP
             WHERE sales_communication_hold_id = $1
               AND status = 'ACTIVE'",
            [
                $holdId,
                $status,
                $userId,
                mb_substr(trim($reason), 0, 255)
            ]
        );

        if (
            $update === false
            || pg_affected_rows($update) !== 1
        ) {
            throw new \RuntimeException(
                "Could not finalize communication hold."
            );
        }

        return $status;
    }

    // -------------------------------------------------
    // Internals
    // -------------------------------------------------

    private static function normalizeEmail(
        string $email,
        string $reason
    ): string {
        $email = mb_strtolower(trim($email));

        if (
            !filter_var($email, FILTER_VALIDATE_EMAIL)
            || !in_array($reason, self::REASONS, true)
        ) {
            throw new \InvalidArgumentException(
                "Invalid communication hold request."
            );
        }

        return $email;
    }

    private function begin($conn): void
    {
        if (
            pg_transaction_status($conn)
                !== PGSQL_TRANSACTION_IDLE
            || !pg_query($conn, 'BEGIN')
        ) {
            throw new \RuntimeException(
                "Could not begin hold transaction."
            );
        }
    }

    private function commit($conn): void
    {
        if (!pg_query($conn, 'COMMIT')) {
            throw new \RuntimeException(
                "Could not commit hold transaction."
            );
        }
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
                "Could not lock inbound event."
            );
        }

        $row = pg_fetch_assoc($result);

        return $row === false ? null : $row;
    }

    /**
     * Recipient locks needed to (re)attach an event:
     * the new email plus the email of any ACTIVE
     * association the event already has, so moving an
     * event between addresses serializes with review
     * and sending on both addresses.
     *
     * @return string[]
     */
    private function emailsToLock(
        $conn,
        string $email,
        ?int $eventId
    ): array {
        $emails = [$email];

        if ($eventId !== null) {
            $association = $this->activeAssociation(
                $conn,
                $eventId
            );
            if ($association !== null) {
                $emails[] = (string)$association['email'];
            }
        }

        return $emails;
    }

    /** @param string[] $emails */
    private function lockRecipients(
        $conn,
        array $emails
    ): void {
        $emails = array_values(array_unique(array_map(
            static fn (string $e): string =>
                mb_strtolower(trim($e)),
            $emails
        )));
        // Sorted order: two flows moving events between
        // the same pair of addresses cannot deadlock.
        sort($emails, SORT_STRING);

        foreach ($emails as $email) {
            $lock = pg_query_params(
                $conn,
                "SELECT pg_advisory_xact_lock(
                    6958, hashtext($1))",
                [$email]
            );

            if ($lock === false) {
                throw new \RuntimeException(
                    "Could not acquire recipient lock."
                );
            }
        }
    }

    private function ensureActiveHold(
        $conn,
        string $email,
        string $reason,
        ?int $sourceEventId,
        ?int $companyId,
        ?int $contactId,
        ?int $createdBy
    ): array {
        $result = pg_query_params(
            $conn,
            "INSERT INTO sales_communication_holds
                (email, reason,
                 source_inbound_event_id,
                 sales_company_id, sales_contact_id,
                 created_by)
             VALUES ($1, $2, $3, $4, $5, $6)
             ON CONFLICT (lower(email))
                 WHERE status = 'ACTIVE'
             DO NOTHING
             RETURNING *",
            [
                $email,
                $reason,
                $sourceEventId,
                $companyId,
                $contactId,
                $createdBy
            ]
        );

        if ($result === false) {
            throw new \RuntimeException(
                "Could not create communication hold."
            );
        }

        $row = pg_fetch_assoc($result);

        if ($row !== false) {
            return $row;
        }

        $existing = pg_query_params(
            $conn,
            "SELECT * FROM sales_communication_holds
             WHERE lower(email) = $1
               AND status = 'ACTIVE'
             FOR UPDATE",
            [$email]
        );

        if ($existing === false) {
            throw new \RuntimeException(
                "Could not load communication hold."
            );
        }

        $row = pg_fetch_assoc($existing);

        if ($row === false) {
            throw new \RuntimeException(
                "Communication hold conflict without row."
            );
        }

        return $row;
    }

    private function activeAssociation(
        $conn,
        int $eventId
    ): ?array {
        $result = pg_query_params(
            $conn,
            "SELECT * FROM
                sales_communication_hold_events
             WHERE sales_inbound_event_id = $1
               AND status = 'ACTIVE'
             FOR UPDATE",
            [$eventId]
        );

        if ($result === false) {
            throw new \RuntimeException(
                "Could not load hold association."
            );
        }

        $row = pg_fetch_assoc($result);

        return $row === false ? null : $row;
    }

    /**
     * Associate the event with the hold, resolving any
     * ACTIVE association it had with a different hold
     * first (reclassification moved the target). The
     * previous hold is finalized when its last ACTIVE
     * association goes away.
     */
    private function attachAssociation(
        $conn,
        int $holdId,
        int $eventId,
        string $email,
        string $reason
    ): void {
        $previous = $this->activeAssociation(
            $conn,
            $eventId
        );

        if (
            $previous !== null
            && (int)$previous[
                'sales_communication_hold_id'
            ] !== $holdId
        ) {
            $this->resolveAssociation(
                $conn,
                (int)$previous[
                    'sales_communication_hold_event_id'
                ],
                'reclassified',
                null
            );
            $this->finalizeHoldInTransaction(
                $conn,
                (int)$previous[
                    'sales_communication_hold_id'
                ],
                null,
                'Blocking target reclassified.'
            );
        }

        $result = pg_query_params(
            $conn,
            "INSERT INTO sales_communication_hold_events
                (sales_communication_hold_id,
                 sales_inbound_event_id, email, reason,
                 status)
             VALUES ($1, $2, $3, $4, 'ACTIVE')
             ON CONFLICT (sales_communication_hold_id,
                          sales_inbound_event_id)
             DO UPDATE SET
                 email = EXCLUDED.email,
                 reason = EXCLUDED.reason,
                 status = 'ACTIVE',
                 resolved_by = NULL,
                 resolved_at = NULL,
                 resolution_action = NULL,
                 updated_at = CURRENT_TIMESTAMP",
            [$holdId, $eventId, $email, $reason]
        );

        if ($result === false) {
            throw new \RuntimeException(
                "Could not associate blocking event."
            );
        }
    }

    private function resolveAssociation(
        $conn,
        int $associationId,
        string $action,
        ?int $userId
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
            [$associationId, $userId, $action]
        );

        if (
            $result === false
            || pg_affected_rows($result) !== 1
        ) {
            throw new \RuntimeException(
                "Could not resolve hold association."
            );
        }
    }
}
