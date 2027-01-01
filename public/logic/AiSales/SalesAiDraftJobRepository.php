<?php
namespace App\AiSales;

/**
 * Durable queue for automatic AI draft generation.
 *
 * One job per source inbound message (primary key).
 * Lifecycle: PENDING -> PROCESSING -> COMPLETED, with
 * PENDING retries (60s, then 120s backoff) and FAILED
 * after the third failure or a definitive error.
 *
 * Claiming is atomic (FOR UPDATE SKIP LOCKED) and every
 * completion/failure update is guarded by a per-claim
 * ownership token, so a worker whose job was recovered
 * as abandoned cannot overwrite another worker's result.
 */
class SalesAiDraftJobRepository
{
    public const MAX_ATTEMPTS = 3;
    public const STALE_AFTER_SECONDS = 900;

    private SalesOperationalNotifier $notifier;

    public function __construct(
        ?SalesOperationalNotifier $notifier = null
    ) {
        $this->notifier = $notifier
            ?? new SalesOperationalNotifier();
    }

    private function connection()
    {
        global $sql;

        if (!$sql) {
            $sql = \get_pg_connection();
        }

        return $sql;
    }

    public function findBySourceInboundMessageId(
        int $sourceInboundMessageId
    ): ?array {
        if ($sourceInboundMessageId <= 0) {
            throw new \InvalidArgumentException(
                "Invalid source inbound message ID."
            );
        }

        $result = pg_query_params(
            $this->connection(),
            "SELECT * FROM sales_ai_draft_jobs
             WHERE source_inbound_message_id = $1",
            [$sourceInboundMessageId]
        );

        if ($result === false) {
            throw new \RuntimeException(
                "Could not retrieve AI draft job."
            );
        }

        $row = pg_fetch_assoc($result);

        return $row === false ? null : $row;
    }

    /**
     * Atomic, idempotent enqueue. Safe inside the same
     * transaction that registers the inbound message:
     * either both commit or both roll back.
     *
     * Returns true when a new job was inserted.
     */
    public function enqueue(
        int $sourceInboundMessageId
    ): bool {
        if ($sourceInboundMessageId <= 0) {
            throw new \InvalidArgumentException(
                "Invalid source inbound message ID."
            );
        }

        $result = pg_query_params(
            $this->connection(),
            "INSERT INTO sales_ai_draft_jobs
                (source_inbound_message_id, status, attempts)
             VALUES ($1, 'PENDING', 0)
             ON CONFLICT (source_inbound_message_id)
             DO NOTHING
             RETURNING source_inbound_message_id",
            [$sourceInboundMessageId]
        );

        if ($result === false) {
            throw new \RuntimeException(
                "Could not enqueue AI draft generation."
            );
        }

        return pg_num_rows($result) === 1;
    }

    /**
     * Atomically claim the next due PENDING job. Abandoned
     * PROCESSING jobs are first returned to PENDING/FAILED/
     * COMPLETED by recoverAbandoned() (the processor runs it
     * before claiming); claimNext itself never steals a
     * PROCESSING job. Two workers can never claim the same job.
     */
    public function claimNext(
        string $claimToken,
        int $staleAfterSeconds = self::STALE_AFTER_SECONDS
    ): ?array {
        if ($claimToken === '' || $staleAfterSeconds < 1) {
            throw new \InvalidArgumentException(
                "Invalid claim parameters."
            );
        }

        $result = pg_query_params(
            $this->connection(),
            "UPDATE sales_ai_draft_jobs
             SET status = 'PROCESSING',
                 claimed_at = CURRENT_TIMESTAMP,
                 claim_token = $1,
                 updated_at = CURRENT_TIMESTAMP
             WHERE source_inbound_message_id = (
                 SELECT source_inbound_message_id
                 FROM sales_ai_draft_jobs
                 WHERE status = 'PENDING'
                      AND next_attempt_at
                          <= CURRENT_TIMESTAMP
                 ORDER BY next_attempt_at ASC,
                          source_inbound_message_id ASC
                 FOR UPDATE SKIP LOCKED
                 LIMIT 1
             )
             RETURNING *",
            [$claimToken]
        );

        if ($result === false) {
            throw new \RuntimeException(
                "Could not claim AI draft job."
            );
        }

        $row = pg_fetch_assoc($result);

        return $row === false ? null : $row;
    }


    /**
     * Recover abandoned PROCESSING jobs. Each recovery
     * consumes one attempt, so repeated crashes before an
     * outcome is recorded cannot loop forever: after
     * MAX_ATTEMPTS the job ends FAILED.
     *
     * A discarded draft is terminal here too: an abandoned
     * PROCESSING job whose draft was discarded ends
     * FAILED/draft_discarded instead of returning to
     * PENDING, so recovery can never resurrect or
     * regenerate it.
     *
     * The stale threshold (900s) is far above the AI
     * client timeout (30s curl, 5s connect), so a live
     * worker is never recovered while generating; the
     * per-conversation advisory lock additionally prevents
     * duplicate generation if it ever were.
     */
    public function recoverAbandoned(
        int $staleAfterSeconds = self::STALE_AFTER_SECONDS
    ): int {
        $result = pg_query_params(
            $this->connection(),
            "UPDATE sales_ai_draft_jobs AS job
             SET attempts = CASE
                     WHEN EXISTS (
                         SELECT 1
                         FROM sales_messages draft
                         WHERE draft.source_inbound_message_id
                               = job.source_inbound_message_id
                           AND draft.status = 'DISCARDED'
                     ) AND NOT EXISTS (
                         SELECT 1 FROM sales_messages active
                         WHERE active.source_inbound_message_id
                               = job.source_inbound_message_id
                           AND active.status <> 'DISCARDED'
                     )
                     THEN attempts
                     WHEN EXISTS (
                         SELECT 1
                         FROM sales_messages draft
                         JOIN sales_messages source
                           ON source.sales_message_id =
                              job.source_inbound_message_id
                         WHERE draft.source_inbound_message_id
                               = job.source_inbound_message_id
                           AND draft.conversation_id
                               = source.conversation_id
                           AND draft.direction = 'OUTBOUND'
                           AND draft.status IN (
                               'DRAFT', 'PENDING_APPROVAL',
                               'APPROVED', 'SENT',
                               'DELIVERED'
                           )
                     )
                     THEN attempts
                     ELSE attempts + 1
                 END,
                 status = CASE
                     WHEN EXISTS (
                         SELECT 1
                         FROM sales_messages draft
                         WHERE draft.source_inbound_message_id
                               = job.source_inbound_message_id
                           AND draft.status = 'DISCARDED'
                     ) AND NOT EXISTS (
                         SELECT 1 FROM sales_messages active
                         WHERE active.source_inbound_message_id
                               = job.source_inbound_message_id
                           AND active.status <> 'DISCARDED'
                     )
                     THEN 'FAILED'
                     WHEN EXISTS (
                         SELECT 1
                         FROM sales_messages draft
                         JOIN sales_messages source
                           ON source.sales_message_id =
                              job.source_inbound_message_id
                         WHERE draft.source_inbound_message_id
                               = job.source_inbound_message_id
                           AND draft.conversation_id
                               = source.conversation_id
                           AND draft.direction = 'OUTBOUND'
                           AND draft.status IN (
                               'DRAFT', 'PENDING_APPROVAL',
                               'APPROVED', 'SENT',
                               'DELIVERED'
                           )
                     )
                     THEN 'COMPLETED'
                     WHEN attempts + 1 >= $2
                     THEN 'FAILED'
                     ELSE 'PENDING'
                 END,
                 next_attempt_at = CURRENT_TIMESTAMP,
                 last_error = CASE
                     WHEN EXISTS (
                         SELECT 1
                         FROM sales_messages draft
                         WHERE draft.source_inbound_message_id
                               = job.source_inbound_message_id
                           AND draft.status = 'DISCARDED'
                     ) AND NOT EXISTS (
                         SELECT 1 FROM sales_messages active
                         WHERE active.source_inbound_message_id
                               = job.source_inbound_message_id
                           AND active.status <> 'DISCARDED'
                     )
                     THEN 'draft_discarded'
                     ELSE 'Recovered abandoned job.'
                 END,
                 claimed_at = NULL,
                 claim_token = NULL,
                 updated_at = CURRENT_TIMESTAMP
             WHERE status = 'PROCESSING'
               AND claimed_at < CURRENT_TIMESTAMP
                   - ($1 || ' seconds')::interval
             RETURNING source_inbound_message_id, status,
                 (SELECT conversation_id
                  FROM sales_messages
                  WHERE sales_message_id =
                      job.source_inbound_message_id)
                     AS conversation_id",
            [$staleAfterSeconds, self::MAX_ATTEMPTS]
        );

        if ($result === false) {
            throw new \RuntimeException(
                "Could not recover abandoned AI draft jobs."
            );
        }

        $recovered = pg_fetch_all($result) ?: [];

        // The UPDATE above is a single autocommit
        // statement in the scheduler flow, so the new
        // states are already committed here. The
        // notifier itself refuses to deliver while a
        // transaction is still open.
        foreach ($recovered as $row) {
            $this->notifier->notifyOperationalStatus(
                (int)($row['conversation_id'] ?? 0),
                'draft_job',
                (string)($row['status'] ?? ''),
                (int)(
                    $row['source_inbound_message_id']
                    ?? 0
                )
            );
        }

        return count($recovered);
    }

    /**
     * Complete a claimed job. Returns false when the
     * caller no longer owns the job.
     */
    public function markCompleted(
        int $sourceInboundMessageId,
        string $claimToken
    ): bool {
        $result = pg_query_params(
            $this->connection(),
            "UPDATE sales_ai_draft_jobs
             SET status = 'COMPLETED',
                 last_error = NULL,
                 claimed_at = NULL,
                 claim_token = NULL,
                 updated_at = CURRENT_TIMESTAMP
             WHERE source_inbound_message_id = $1
               AND status = 'PROCESSING'
               AND claim_token = $2
             RETURNING source_inbound_message_id",
            [$sourceInboundMessageId, $claimToken]
        );

        if ($result === false) {
            throw new \RuntimeException(
                "Could not complete AI draft job."
            );
        }

        return pg_num_rows($result) === 1;
    }

    /**
     * Record a generation failure atomically: attempts
     * increments in SQL, backoff is 60s after the first
     * failure and 120s after the second, and the third
     * failure (or any definitive error) ends in FAILED.
     *
     * Returns the updated job, or null when the caller
     * no longer owns the job.
     */
    public function recordFailure(
        int $sourceInboundMessageId,
        string $claimToken,
        string $error,
        bool $definitive = false
    ): ?array {
        $result = pg_query_params(
            $this->connection(),
            "UPDATE sales_ai_draft_jobs
             SET attempts = attempts + 1,
                 status = CASE
                     WHEN $3::boolean
                          OR attempts + 1 >= $4
                     THEN 'FAILED'
                     ELSE 'PENDING'
                 END,
                 next_attempt_at = CURRENT_TIMESTAMP
                     + (60 * power(2, attempts)
                        || ' seconds')::interval,
                 last_error = $5,
                 claimed_at = NULL,
                 claim_token = NULL,
                 updated_at = CURRENT_TIMESTAMP
             WHERE source_inbound_message_id = $1
               AND status = 'PROCESSING'
               AND claim_token = $2
             RETURNING *",
            [
                $sourceInboundMessageId,
                $claimToken,
                $definitive ? 'true' : 'false',
                self::MAX_ATTEMPTS,
                self::sanitizeError($error)
            ]
        );

        if ($result === false) {
            throw new \RuntimeException(
                "Could not update AI draft retry status."
            );
        }

        $row = pg_fetch_assoc($result);

        return $row === false ? null : $row;
    }

    /**
     * Return a claimed job to PENDING without consuming
     * an attempt. Used when generation is blocked by the
     * per-conversation advisory lock held by someone else.
     */
    public function releaseWithoutAttempt(
        int $sourceInboundMessageId,
        string $claimToken,
        int $delaySeconds = 30
    ): bool {
        $result = pg_query_params(
            $this->connection(),
            "UPDATE sales_ai_draft_jobs
             SET status = 'PENDING',
                 next_attempt_at = CURRENT_TIMESTAMP
                     + ($3 || ' seconds')::interval,
                 claimed_at = NULL,
                 claim_token = NULL,
                 updated_at = CURRENT_TIMESTAMP
             WHERE source_inbound_message_id = $1
               AND status = 'PROCESSING'
               AND claim_token = $2
             RETURNING source_inbound_message_id",
            [
                $sourceInboundMessageId,
                $claimToken,
                $delaySeconds
            ]
        );

        if ($result === false) {
            throw new \RuntimeException(
                "Could not release AI draft job."
            );
        }

        return pg_num_rows($result) === 1;
    }

    /**
     * Limit stored/logged errors and redact anything that
     * looks like a credential.
     */
    public static function sanitizeError(
        string $error
    ): string {
        $error = preg_replace(
            '/(password|passwd|token|api[_-]?key|secret|authorization)'
            . '\s*[:=]\s*\S+/i',
            '$1=[redacted]',
            $error
        );

        $error = preg_replace(
            '/\b(sk-[A-Za-z0-9_-]{8,}|Bearer\s+\S+)/',
            '[redacted]',
            $error
        );

        return substr(trim($error), 0, 500);
    }

    public function listFailedByConversation(
        int $conversationId
    ): array {
        $result = pg_query_params(
            $this->connection(),
            "SELECT j.source_inbound_message_id,
                    j.status, j.attempts,
                    j.last_error, j.updated_at,
                    EXISTS (SELECT 1 FROM sales_messages d
                     WHERE d.source_inbound_message_id = j.source_inbound_message_id
                       AND d.status = 'DISCARDED')
                    AND NOT EXISTS (SELECT 1 FROM sales_messages a
                     WHERE a.source_inbound_message_id = j.source_inbound_message_id
                       AND a.status <> 'DISCARDED') AS draft_discarded
             FROM sales_ai_draft_jobs j
             JOIN sales_messages m
               ON m.sales_message_id =
                  j.source_inbound_message_id
             WHERE m.conversation_id = $1
               AND j.status = 'FAILED'
             ORDER BY j.updated_at DESC",
            [$conversationId]
        );
        if ($result === false) {
            return [];
        }
        $rows = [];
        while ($row = pg_fetch_assoc($result)) {
            $rows[] = $this->operationalRow($row);
        }
        return $rows;
    }

    /**
     * Operational state of every draft job in one
     * conversation: real lifecycle status (PENDING,
     * PROCESSING, COMPLETED, FAILED), attempts, next
     * automatic retry, claim/start time and the last
     * error sanitized on read as well as on write.
     * Claim tokens and other internals never leave
     * the repository. Scoped strictly by the source
     * message's conversation.
     */
    public function listOperationalByConversation(
        int $conversationId
    ): array {
        if ($conversationId <= 0) {
            return [];
        }

        $result = pg_query_params(
            $this->connection(),
            "SELECT j.source_inbound_message_id,
                    m.conversation_id,
                    j.status, j.attempts,
                    j.next_attempt_at, j.claimed_at,
                    j.last_error,
                    j.created_at, j.updated_at
             FROM sales_ai_draft_jobs j
             JOIN sales_messages m
               ON m.sales_message_id =
                  j.source_inbound_message_id
             WHERE m.conversation_id = $1
             ORDER BY j.updated_at DESC,
                      j.source_inbound_message_id DESC",
            [$conversationId]
        );

        if ($result === false) {
            return [];
        }

        $rows = [];
        while ($row = pg_fetch_assoc($result)) {
            $rows[] = $this->operationalRow($row);
        }
        return $rows;
    }

    private function operationalRow(array $row): array
    {
        $row['source_inbound_message_id'] = (int)(
            $row['source_inbound_message_id'] ?? 0
        );

        if (isset($row['conversation_id'])) {
            $row['conversation_id'] =
                (int)$row['conversation_id'];
        }

        $row['attempts'] =
            (int)($row['attempts'] ?? 0);

        // Errors are sanitized when stored; sanitize
        // again on exposure so no credential-shaped
        // text can reach the UI even from older rows.
        $row['last_error'] =
            isset($row['last_error']) &&
            $row['last_error'] !== ''
                ? self::sanitizeError(
                    (string)$row['last_error']
                )
                : null;

        if (array_key_exists('draft_discarded', $row)) {
            $discarded = in_array($row['draft_discarded'], [true, 't', 'true', 1, '1'], true);
            $row['draft_discarded'] = $discarded;
            $row['retry_eligible'] = !$discarded;
            $row['retry_blocked_reason'] = $discarded ? 'draft_discarded' : null;
        }

        return $row;
    }

    public function retryFailedWithAudit(
        int $sourceInboundMessageId,
        int $userId
    ): bool {
        if ($userId <= 0) {
            return false;
        }
        $conn = $this->connection();
        if (pg_transaction_status($conn) !== PGSQL_TRANSACTION_IDLE) {
            return false;
        }
        if (!pg_query($conn, 'BEGIN')) {
            return false;
        }
        try {
            if (!$this->retryFailed($sourceInboundMessageId)) {
                pg_query($conn, 'ROLLBACK');
                return false;
            }
            $audit = pg_query_params(
                $conn,
                "INSERT INTO activity_history
                 (user_id, action_type, action_description,
                  related_table, related_id)
                 VALUES ($1, 'manage_ai_sales_draft',
                         $2, 'sales_ai_draft_jobs', $3)",
                [$userId, 'AI Sales draft action retry_job for message/job ID: ' . $sourceInboundMessageId, $sourceInboundMessageId]
            );
            if ($audit === false) {
                pg_query($conn, 'ROLLBACK');
                return false;
            }
            if (!pg_query($conn, 'COMMIT')) {
                pg_query($conn, 'ROLLBACK');
                return false;
            }
        } catch (\Throwable $e) {
            @pg_query($conn, 'ROLLBACK');
            throw $e;
        }

        // Only after the retry + audit transaction is
        // committed. A notification failure never
        // undoes the retry or its audit record.
        $this->notifyJobStatus(
            $sourceInboundMessageId,
            'PENDING'
        );

        return true;
    }

    private function notifyJobStatus(
        int $sourceInboundMessageId,
        string $status
    ): void {
        try {
            $result = pg_query_params(
                $this->connection(),
                'SELECT conversation_id
                 FROM sales_messages
                 WHERE sales_message_id = $1',
                [$sourceInboundMessageId]
            );

            $conversationId =
                $result === false ||
                pg_num_rows($result) !== 1
                    ? 0
                    : (int)pg_fetch_result(
                        $result,
                        0,
                        0
                    );

            $this->notifier->notifyOperationalStatus(
                $conversationId,
                'draft_job',
                $status,
                $sourceInboundMessageId
            );
        } catch (\Throwable $e) {
            error_log(
                '[AI Sales] Operational notification ' .
                'lookup failed (' .
                (new \ReflectionClass($e))
                    ->getShortName() . ').'
            );
        }
    }

    public function retryFailed(
        int $sourceInboundMessageId
    ): bool {
        $conn = $this->connection();
        $status = pg_transaction_status($conn);
        if ($status === PGSQL_TRANSACTION_INERROR) {
            return false;
        }
        $ownTransaction = $status === PGSQL_TRANSACTION_IDLE;
        if ($ownTransaction && !pg_query($conn, 'BEGIN')) {
            return false;
        }
        try {
            // Same serialization as discardDraft(): the
            // NOT EXISTS discarded check and the discard
            // transition can no longer interleave.
            $lock = pg_query_params(
                $conn,
                'SELECT pg_advisory_xact_lock(6956, $1)',
                [$sourceInboundMessageId]
            );
            if ($lock === false) {
                throw new \RuntimeException('Could not acquire retry lock.');
            }
            $result = pg_query_params(
                $conn,
                "UPDATE sales_ai_draft_jobs
                 SET status = 'PENDING',
                     attempts = 0,
                     next_attempt_at = CURRENT_TIMESTAMP,
                     claimed_at = NULL,
                     claim_token = NULL,
                     updated_at = CURRENT_TIMESTAMP
                 WHERE source_inbound_message_id = $1
                   AND status = 'FAILED'
                   AND NOT (
                       EXISTS (SELECT 1 FROM sales_messages d WHERE d.source_inbound_message_id = $1 AND d.status = 'DISCARDED')
                       AND NOT EXISTS (SELECT 1 FROM sales_messages a WHERE a.source_inbound_message_id = $1 AND a.status <> 'DISCARDED')
                   )
                 RETURNING source_inbound_message_id",
                [$sourceInboundMessageId]
            );
            $retried = $result !== false &&
                pg_num_rows($result) === 1;
            if ($ownTransaction && !pg_query($conn, $retried ? 'COMMIT' : 'ROLLBACK')) {
                throw new \RuntimeException('Could not finish retry transaction.');
            }
            return $retried;
        } catch (\Throwable $e) {
            if ($ownTransaction) {
                @pg_query($conn, 'ROLLBACK');
            }
            throw $e;
        }
    }
}
