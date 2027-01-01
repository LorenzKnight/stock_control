<?php

namespace App\AiSales;

/**
 * Reversible communication holds (Phase 5A-2).
 *
 * A hold is the pending-review block applied when an
 * inbound opt-out or bounce cannot yet be trusted as
 * an irreversible suppression: the From header and
 * any Authentication-Results header are forgeable, so
 * a forged opt-out must not permanently suppress a
 * real prospect, but communication must still stop
 * immediately until an authorized operator resolves
 * it (release, or convert to suppression).
 *
 * Lock ordering: creation and release take the
 * recipient advisory lock (6958), the same lock
 * claimForSend() holds across SMTP and approve()
 * takes before the conversation lock (6955). Global
 * order stays 6954 -> 6958 -> 6955; hold flows take
 * 6958 alone and never acquire 6954/6955 afterwards,
 * so a hold can never interleave between the final
 * send-eligibility check and delivery.
 */
class SalesCommunicationHoldRepository
{
    /** @var string[] */
    public const REASONS = [
        'OPT_OUT_PENDING_REVIEW',
        'BOUNCE_PENDING_REVIEW',
        'AMBIGUOUS_PENDING_REVIEW'
    ];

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
     * Create (or reuse) the active hold for a recipient.
     * Idempotent: the partial unique index guarantees
     * one ACTIVE hold per email, so retrying an inbound
     * event cannot stack holds. Returns the hold row.
     */
    public function createHold(
        string $email,
        string $reason,
        ?int $sourceEventId = null,
        ?int $companyId = null,
        ?int $contactId = null,
        ?int $createdBy = null
    ): array {
        $email = mb_strtolower(trim($email));

        if (
            !filter_var($email, FILTER_VALIDATE_EMAIL)
            || !in_array($reason, self::REASONS, true)
        ) {
            throw new \InvalidArgumentException(
                "Invalid communication hold request."
            );
        }

        $conn = $this->connection();

        if (
            pg_transaction_status($conn)
                !== PGSQL_TRANSACTION_IDLE
            || !pg_query($conn, 'BEGIN')
        ) {
            throw new \RuntimeException(
                "Could not begin hold transaction."
            );
        }

        try {
            $this->lockRecipient($conn, $email);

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

            if ($row === false) {
                $existing = pg_query_params(
                    $conn,
                    "SELECT * FROM
                        sales_communication_holds
                     WHERE lower(email) = $1
                       AND status = 'ACTIVE'",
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
                        "Communication hold conflict "
                        . "without row."
                    );
                }
            }

            if (!pg_query($conn, 'COMMIT')) {
                throw new \RuntimeException(
                    "Could not commit communication hold."
                );
            }

            return $row;
        } catch (\Throwable $e) {
            pg_query($conn, 'ROLLBACK');
            throw $e;
        }
    }

    /**
     * Release an active hold (operator decision).
     * Returns false when no active hold exists for the
     * recipient; the released row is kept for audit.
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

        if (
            pg_transaction_status($conn)
                !== PGSQL_TRANSACTION_IDLE
            || !pg_query($conn, 'BEGIN')
        ) {
            throw new \RuntimeException(
                "Could not begin hold release."
            );
        }

        try {
            $this->lockRecipient($conn, $email);

            $result = pg_query_params(
                $conn,
                "UPDATE sales_communication_holds
                 SET status = $3,
                     released_by = $2,
                     released_at = CURRENT_TIMESTAMP,
                     release_reason = $4,
                     updated_at = CURRENT_TIMESTAMP
                 WHERE lower(email) = $1
                   AND status = 'ACTIVE'",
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

            if (!pg_query($conn, 'COMMIT')) {
                throw new \RuntimeException(
                    "Could not commit hold release."
                );
            }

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

    private function lockRecipient(
        $conn,
        string $email
    ): void {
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
