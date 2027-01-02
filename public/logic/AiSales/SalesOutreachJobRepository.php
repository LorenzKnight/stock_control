<?php

namespace App\AiSales;

/**
 * Durable PostgreSQL queue for asynchronous initial
 * outreach generation (migration 007), following the
 * research/contact-discovery job pattern: idempotent
 * enqueue per (user, request_key), one active job per
 * conversation, atomic SKIP LOCKED claims with fencing
 * tokens, bounded retries, stale-claim recovery.
 * No transaction is held during the external AI call.
 */
class SalesOutreachJobRepository
{
	public const MAX_ATTEMPTS = 3;
	public const STALE_AFTER_SECONDS = 180;

	private $connection;

	public function __construct($connection = null)
	{
		$this->connection = $connection;
	}

	private function connection()
	{
		if ($this->connection !== null) {
			return $this->connection;
		}
		global $sql;
		if (!$sql) {
			$sql = \get_pg_connection();
		}
		return $sql;
	}

	private function normalize(array $row): array
	{
		foreach ([
			'sales_outreach_job_id',
			'sales_company_id', 'conversation_id',
			'sales_contact_id', 'attempts',
		] as $key) {
			$row[$key] = (int)($row[$key] ?? 0);
		}
		// Nullable since migration 011 (system-scheduled
		// follow-ups have no operator).
		$row['user_id'] = isset($row['user_id'])
			? (int)$row['user_id'] : null;
		$row['sequence_step'] = isset($row['sequence_step'])
			? (int)$row['sequence_step'] : null;
		$row['anchor_message_id'] =
			isset($row['anchor_message_id'])
				? (int)$row['anchor_message_id'] : null;
		$row['sales_message_id'] =
			isset($row['sales_message_id'])
				? (int)$row['sales_message_id'] : null;
		$row['target_message_id'] =
			isset($row['target_message_id'])
				? (int)$row['target_message_id'] : null;
		$row['kind'] = (string)($row['kind'] ?? 'INITIAL');
		$row['channel'] = (string)($row['channel'] ?? 'EMAIL');
		$payload = $row['request_payload'] ?? null;
		$row['request_payload'] = is_string($payload)
			? (json_decode($payload, true) ?: [])
			: (is_array($payload) ? $payload : []);
		if (!empty($row['last_error'])) {
			$row['last_error'] =
				SalesAiDraftJobRepository::sanitizeError(
					(string)$row['last_error']
				);
		}
		return $row;
	}

	/**
	 * Idempotent enqueue. Same key+payload returns the same
	 * job; same key with different payload is a conflict.
	 * An active job for the conversation owned by the same
	 * user is returned; another user's active job yields a
	 * generic conflict without leaking ids.
	 */
	public function enqueue(
		int $userId,
		int $companyId,
		int $conversationId,
		int $contactId,
		string $requestKey,
		array $payload,
		string $kind = 'INITIAL',
		?int $targetMessageId = null,
		?string $expectedUpdatedAt = null
	): array {
		$kind = strtoupper($kind);
		if (!in_array($kind, ['INITIAL', 'REGENERATE'], true)
			|| ($kind === 'REGENERATE'
				&& ($targetMessageId === null
					|| $targetMessageId <= 0
					|| $expectedUpdatedAt === null
					|| $expectedUpdatedAt === ''))) {
			throw new \InvalidArgumentException(
				'Invalid outreach job kind or target.'
			);
		}
		$conn = $this->connection();
		$payloadJson = json_encode($payload) ?: '{}';
		// Inside the recipient-integration transaction a
		// unique violation (request key or active scope)
		// must not poison the transaction before the
		// existing/active job can be resolved: isolate the
		// insert behind a savepoint and roll back to it on
		// conflict. The caller then decides whether the
		// whole transaction commits (idempotent replay) or
		// rolls back (conflict), leaving no partial lead
		// or conversation behind.
		$inTransaction = pg_transaction_status($conn)
			!== PGSQL_TRANSACTION_IDLE;
		if ($inTransaction
			&& !pg_query($conn, 'SAVEPOINT outreach_enqueue')) {
			throw new \RuntimeException(
				'Could not enqueue outreach generation.'
			);
		}
		$result = pg_query_params(
			$conn,
			"INSERT INTO sales_outreach_jobs (
				user_id, sales_company_id, conversation_id,
				sales_contact_id, kind, channel,
				target_message_id, expected_updated_at,
				request_key, request_payload
			) VALUES (
				$1,$2,$3,$4,$7,'EMAIL',$8,$9::timestamp,
				$5,$6::jsonb
			)
			ON CONFLICT (user_id, request_key) DO NOTHING
			RETURNING *",
			[
				$userId, $companyId, $conversationId,
				$contactId, $requestKey, $payloadJson,
				$kind, $targetMessageId, $expectedUpdatedAt,
			]
		);
		if ($result !== false && pg_num_rows($result) === 1) {
			if ($inTransaction) {
				pg_query(
					$conn, 'RELEASE SAVEPOINT outreach_enqueue'
				);
			}
			$job = $this->normalize(
				pg_fetch_assoc($result) ?: []
			);
			$job['created'] = true;
			return $job;
		}
		if ($inTransaction) {
			pg_query(
				$conn,
				'ROLLBACK TO SAVEPOINT outreach_enqueue'
			);
			pg_query(
				$conn, 'RELEASE SAVEPOINT outreach_enqueue'
			);
		}
		$existing = pg_query_params(
			$conn,
			"SELECT * FROM sales_outreach_jobs
			 WHERE user_id = $1 AND request_key = $2",
			[$userId, $requestKey]
		);
		if ($existing !== false
			&& pg_num_rows($existing) === 1) {
			$job = $this->normalize(
				pg_fetch_assoc($existing) ?: []
			);
			if ((int)$job['conversation_id'] !== $conversationId
				|| (int)$job['sales_contact_id'] !== $contactId
				|| (int)$job['sales_company_id'] !== $companyId
				|| ($job['kind'] ?? 'INITIAL') !== $kind
				|| ($job['target_message_id'] ?? null)
					!== $targetMessageId
				|| ($job['request_payload']['language'] ?? null)
					!== ($payload['language'] ?? null)
				|| json_encode(SalesOutreachPolicy::canonicalize(
					$job['request_payload']
				)) !== json_encode(
					SalesOutreachPolicy::canonicalize($payload)
				)) {
				throw new \RuntimeException(
					'OUTREACH_REQUEST_CONFLICT'
				);
			}
			$job['created'] = false;
			return $job;
		}
		// Active job for conversation or company/contact/
		// channel scope (partial unique indexes).
		$active = pg_query_params(
			$conn,
			"SELECT * FROM sales_outreach_jobs
			 WHERE status IN ('PENDING','PROCESSING')
			   AND (conversation_id = $1
			     OR (sales_company_id = $2
			       AND sales_contact_id = $3
			       AND channel = 'EMAIL'))
			 ORDER BY sales_outreach_job_id LIMIT 1",
			[$conversationId, $companyId, $contactId]
		);
		if ($active !== false && pg_num_rows($active) === 1) {
			$job = $this->normalize(
				pg_fetch_assoc($active) ?: []
			);
			if ((int)$job['user_id'] !== $userId
				|| (int)$job['conversation_id'] !== $conversationId
				|| (int)$job['sales_contact_id'] !== $contactId
				|| ($job['kind'] ?? 'INITIAL') !== $kind
				|| ($job['target_message_id'] ?? null)
					!== $targetMessageId) {
				throw new \RuntimeException(
					'OUTREACH_REQUEST_CONFLICT'
				);
			}
			$job['created'] = false;
			return $job;
		}
		throw new \RuntimeException(
			'Could not enqueue outreach generation.'
		);
	}

	/**
	 * Atomic recipient integration: run $work (lead +
	 * conversation + job enqueue) in one transaction
	 * serialized per company by advisory lock namespace
	 * 6959, so concurrent Generate requests cannot create
	 * duplicate leads/conversations/jobs and a failure at
	 * any step leaves no partial rows. The lock is taken
	 * alone (no other advisory lock is acquired inside),
	 * which cannot invert the global order
	 * 6954 send -> 6958 recipient -> 6955 conversation;
	 * it is released by COMMIT/ROLLBACK. A foreign open
	 * transaction is never joined, committed or rolled
	 * back. No external call may run inside $work.
	 */
	public function withCompanyRecipientLock(
		int $companyId,
		callable $work
	): mixed {
		if ($companyId <= 0) {
			throw new \InvalidArgumentException(
				'Invalid sales company ID.'
			);
		}
		$conn = $this->connection();
		// Lead/conversation repositories use the global
		// connection; align it so every write in $work
		// participates in this transaction.
		$GLOBALS['sql'] = $conn;
		if (pg_transaction_status($conn)
			!== PGSQL_TRANSACTION_IDLE) {
			throw new \RuntimeException(
				'OUTREACH_TRANSACTION_UNAVAILABLE'
			);
		}
		if (!pg_query(
			$conn, 'BEGIN ISOLATION LEVEL READ COMMITTED'
		)) {
			throw new \RuntimeException(
				'Could not begin outreach transaction.'
			);
		}
		try {
			$lock = pg_query_params(
				$conn,
				'SELECT pg_advisory_xact_lock(6959, $1)',
				[$companyId]
			);
			if ($lock === false) {
				throw new \RuntimeException(
					'Could not lock outreach recipient scope.'
				);
			}
			$result = $work();
			if (!pg_query($conn, 'COMMIT')) {
				throw new \RuntimeException(
					'Could not commit outreach transaction.'
				);
			}
			return $result;
		} catch (\Throwable $e) {
			@pg_query($conn, 'ROLLBACK');
			throw $e;
		}
	}

	public function findForUser(int $jobId, int $userId): ?array
	{
		$result = pg_query_params(
			$this->connection(),
			"SELECT * FROM sales_outreach_jobs
			 WHERE sales_outreach_job_id = $1 AND user_id = $2",
			[$jobId, $userId]
		);
		if ($result === false || pg_num_rows($result) !== 1) {
			return null;
		}
		return $this->normalize(pg_fetch_assoc($result) ?: []);
	}

	public function latestForCompany(
		int $companyId,
		int $userId
	): ?array {
		$result = pg_query_params(
			$this->connection(),
			"SELECT * FROM sales_outreach_jobs
			 WHERE sales_company_id = $1 AND user_id = $2
			 ORDER BY sales_outreach_job_id DESC LIMIT 1",
			[$companyId, $userId]
		);
		if ($result === false || pg_num_rows($result) !== 1) {
			return null;
		}
		return $this->normalize(pg_fetch_assoc($result) ?: []);
	}

	public function claimNext(): ?array
	{
		$conn = $this->connection();
		// Recover abandoned claims first, bounded: a
		// worker that keeps dying after claiming must
		// not cycle forever. Stale claims at the attempt
		// cap fail terminally instead of requeueing.
		$staleFailed = pg_query_params(
			$conn,
			"UPDATE sales_outreach_jobs
			 SET status = 'FAILED', claim_token = NULL,
			     claimed_at = NULL,
			     last_error = 'OUTREACH_JOB_STALE_EXHAUSTED',
			     updated_at = CURRENT_TIMESTAMP
			 WHERE status = 'PROCESSING'
			   AND attempts >= $2::int
			   AND claimed_at < CURRENT_TIMESTAMP
			       - ($1::int * INTERVAL '1 second')",
			[self::STALE_AFTER_SECONDS, self::MAX_ATTEMPTS]
		);
		if ($staleFailed === false) {
			throw new \RuntimeException(
				'OUTREACH_JOB_CLAIM_UNVERIFIABLE'
			);
		}
		$staleRequeued = pg_query_params(
			$conn,
			"UPDATE sales_outreach_jobs
			 SET status = 'PENDING', claim_token = NULL,
			     claimed_at = NULL,
			     next_attempt_at = CURRENT_TIMESTAMP,
			     updated_at = CURRENT_TIMESTAMP
			 WHERE status = 'PROCESSING'
			   AND attempts < $2::int
			   AND claimed_at < CURRENT_TIMESTAMP
			       - ($1::int * INTERVAL '1 second')",
			[self::STALE_AFTER_SECONDS, self::MAX_ATTEMPTS]
		);
		if ($staleRequeued === false) {
			throw new \RuntimeException(
				'OUTREACH_JOB_CLAIM_UNVERIFIABLE'
			);
		}
		$token = bin2hex(random_bytes(16));
		$result = pg_query_params(
			$conn,
			"UPDATE sales_outreach_jobs SET
				status = 'PROCESSING',
				claim_token = $1,
				claimed_at = CURRENT_TIMESTAMP,
				attempts = attempts + 1,
				updated_at = CURRENT_TIMESTAMP
			 WHERE sales_outreach_job_id = (
				SELECT sales_outreach_job_id
				FROM sales_outreach_jobs
				WHERE status = 'PENDING'
				  AND next_attempt_at <= CURRENT_TIMESTAMP
				  AND (kind <> 'FOLLOW_UP'
				       OR due_at <= CURRENT_TIMESTAMP)
				ORDER BY sales_outreach_job_id
				FOR UPDATE SKIP LOCKED
				LIMIT 1
			 )
			 RETURNING *",
			[$token]
		);
		if ($result === false) {
			// A DB failure is not "no job available".
			throw new \RuntimeException(
				'OUTREACH_JOB_CLAIM_UNVERIFIABLE'
			);
		}
		if (pg_num_rows($result) !== 1) {
			return null;
		}
		return $this->normalize(pg_fetch_assoc($result) ?: []);
	}

	/** True only while this worker still owns the claim. */
	public function isClaimCurrent(
		int $jobId,
		string $claimToken
	): bool {
		$result = pg_query_params(
			$this->connection(),
			"SELECT 1 FROM sales_outreach_jobs
			 WHERE sales_outreach_job_id = $1
			   AND status = 'PROCESSING'
			   AND claim_token = $2",
			[$jobId, $claimToken]
		);
		if ($result === false) {
			throw new \RuntimeException(
				'OUTREACH_JOB_FENCE_UNVERIFIABLE'
			);
		}
		return pg_num_rows($result) === 1;
	}

	public function markCompleted(
		int $jobId,
		string $claimToken,
		int $salesMessageId
	): bool {
		$result = pg_query_params(
			$this->connection(),
			"UPDATE sales_outreach_jobs SET
				status = 'COMPLETED', claim_token = NULL,
				sales_message_id = $3,
				updated_at = CURRENT_TIMESTAMP
			 WHERE sales_outreach_job_id = $1
			   AND status = 'PROCESSING'
			   AND claim_token = $2",
			[$jobId, $claimToken, $salesMessageId]
		);
		return $result !== false
			&& pg_affected_rows($result) === 1;
	}

	/** Bounded retry for transient failures. */
	public function recordFailure(
		int $jobId,
		string $claimToken,
		string $error,
		bool $definitive = false
	): bool {
		$job = pg_query_params(
			$this->connection(),
			"SELECT attempts FROM sales_outreach_jobs
			 WHERE sales_outreach_job_id = $1
			   AND status = 'PROCESSING'
			   AND claim_token = $2",
			[$jobId, $claimToken]
		);
		if ($job === false || pg_num_rows($job) !== 1) {
			return false;
		}
		$attempts = (int)pg_fetch_result($job, 0, 0);
		$terminal = $definitive
			|| $attempts >= self::MAX_ATTEMPTS;
		$delay = min(300, 30 * (2 ** max(0, $attempts - 1)));
		$result = pg_query_params(
			$this->connection(),
			"UPDATE sales_outreach_jobs SET
				status = $3, claim_token = NULL,
				last_error = $4,
				next_attempt_at = CURRENT_TIMESTAMP
					+ ($5::int * INTERVAL '1 second'),
				updated_at = CURRENT_TIMESTAMP
			 WHERE sales_outreach_job_id = $1
			   AND status = 'PROCESSING'
			   AND claim_token = $2",
			[
				$jobId, $claimToken,
				$terminal ? 'FAILED' : 'PENDING',
				SalesAiDraftJobRepository::sanitizeError($error),
				$delay,
			]
		);
		return $result !== false
			&& pg_affected_rows($result) === 1;
	}

	/**
	 * Lower-cased emails that must not be contacted:
	 * permanent suppressions plus active communication
	 * holds (pending-review opt-out/bounce). Callers
	 * treat both as blocked; fail-closed on error.
	 *
	 * @return string[]
	 */
	public function suppressedEmails(): array
	{
		$result = pg_query(
			$this->connection(),
			"SELECT lower(email) AS email
			 FROM sales_contact_suppressions
			 UNION
			 SELECT lower(email) AS email
			 FROM sales_communication_holds
			 WHERE status = 'ACTIVE'"
		);
		if ($result === false) {
			// Fail closed: an unverifiable suppression list
			// is never an empty suppression list.
			throw new \RuntimeException(
				'OUTREACH_SUPPRESSION_UNVERIFIABLE'
			);
		}
		$emails = [];
		while ($row = pg_fetch_assoc($result)) {
			$emails[] = (string)$row['email'];
		}
		return $emails;
	}

	public function suppressEmail(
		string $email,
		string $reason = 'OPT_OUT',
		?int $companyId = null,
		?int $contactId = null,
		?int $userId = null
	): bool {
		$email = mb_strtolower(trim($email));
		if (!filter_var($email, FILTER_VALIDATE_EMAIL)
			|| !in_array($reason, ['OPT_OUT','DO_NOT_CONTACT','HARD_BOUNCE'], true)) return false;
		$conn = $this->connection();
		if (pg_transaction_status($conn) !== PGSQL_TRANSACTION_IDLE || !pg_query($conn,'BEGIN')) return false;
		try {
			// Same recipient lock (6958) as claimForSend
			// and approve, taken alone here, which fits
			// the global order 6954 -> 6958 -> 6955:
			// suppression and the final send gate cannot
			// interleave. A failed acquisition must not
			// fall through to the insert unserialized.
			$recipientLock = pg_query_params($conn,"SELECT pg_advisory_xact_lock(6958, hashtext($1))",[$email]);
			if ($recipientLock === false) throw new \RuntimeException('suppress lock failed');
			$this->suppressEmailInTransaction($conn, $email, $reason, $companyId, $contactId, $userId, true);
			return pg_query($conn,'COMMIT') !== false;
		} catch (\Throwable $e) { pg_query($conn,'ROLLBACK'); return false; }
	}

	/**
	 * Suppression insert on a caller-owned transaction
	 * (inbound review resolves event, association, hold
	 * and suppression atomically). The caller must hold
	 * the recipient lock (6958) for the exact email and
	 * owns BEGIN/COMMIT/ROLLBACK.
	 *
	 * Reason precedence: an existing OPT_OUT /
	 * DO_NOT_CONTACT is never overwritten by a later
	 * HARD_BOUNCE confirmation, and a HARD_BOUNCE is
	 * upgraded when the operator later confirms an
	 * opt-out for the same exact address.
	 *
	 * $contactMustMatch keeps the standalone contract
	 * (mismatched contact rolls everything back). Review
	 * passes false: the suppressed identity is the exact
	 * snapshot email, and a contact whose email changed
	 * since the hold must neither be marked nor abort
	 * the suppression of the snapshot address.
	 */
	public function suppressEmailInTransaction(
		$conn,
		string $email,
		string $reason,
		?int $companyId,
		?int $contactId,
		?int $userId,
		bool $contactMustMatch
	): void {
		$email = mb_strtolower(trim($email));
		if (!filter_var($email, FILTER_VALIDATE_EMAIL)
			|| !in_array($reason, ['OPT_OUT','DO_NOT_CONTACT','HARD_BOUNCE'], true)) {
			throw new \InvalidArgumentException('Invalid suppression request.');
		}
		$result = pg_query_params($conn,"INSERT INTO sales_contact_suppressions (email, reason, sales_company_id, sales_contact_id, created_by) VALUES ($1,$2,$3,$4,$5) ON CONFLICT (lower(email)) DO UPDATE SET reason=CASE WHEN sales_contact_suppressions.reason IN ('OPT_OUT','DO_NOT_CONTACT') THEN sales_contact_suppressions.reason ELSE EXCLUDED.reason END, sales_company_id=COALESCE(EXCLUDED.sales_company_id,sales_contact_suppressions.sales_company_id), sales_contact_id=COALESCE(EXCLUDED.sales_contact_id,sales_contact_suppressions.sales_contact_id), created_by=COALESCE(EXCLUDED.created_by,sales_contact_suppressions.created_by)",[$email,$reason,$companyId,$contactId,$userId]);
		if ($result === false) throw new \RuntimeException('suppress failed');
		if ($contactId !== null && $contactId > 0) {
			$u=pg_query_params($conn,"UPDATE sales_contacts SET do_not_contact=TRUE, updated_at=CURRENT_TIMESTAMP WHERE sales_contact_id=$1 AND lower(email)=$2",[$contactId,$email]);
			if ($u===false || ($contactMustMatch && pg_affected_rows($u)!==1)) throw new \RuntimeException('contact mismatch');
		}
		// Phase 5C-1: suppression cancels live follow-ups
		// for the exact recipient in the same transaction
		// (caller holds recipient lock 6958; conversation
		// locks 6955 follow in sorted order). Prepared
		// drafts lose approval and can never be sent.
		(new SalesFollowUpService($conn))
			->cancelForRecipientInTransaction(
				$conn, $email, 'suppressed_opt_out'
			);
	}

	public static function publicView(?array $job): array
	{
		if ($job === null) {
			return [
				'has_job' => false,
				'sales_outreach_job_id' => null,
				'status' => null,
				'attempts' => 0,
				'sales_message_id' => null,
				'kind' => null,
				'target_message_id' => null,
				'last_error' => null,
				'failure_diagnostics' => null,
			];
		}
		return [
			'has_job' => true,
			'sales_outreach_job_id' =>
				(int)$job['sales_outreach_job_id'],
			'status' => (string)$job['status'],
			'attempts' => (int)$job['attempts'],
			'sales_message_id' => $job['sales_message_id'],
			'kind' => $job['kind'] ?? 'INITIAL',
			'target_message_id' =>
				$job['target_message_id'] ?? null,
			'last_error' => $job['last_error'] ?? null,
			// Safe structured diagnostics of the failed
			// attempt, separate from the preserved
			// draft's generation metadata.
			'failure_diagnostics' => self::failureDiagnostics(
				$job['last_error'] ?? null
			),
			'created_at' => $job['created_at'] ?? null,
			'updated_at' => $job['updated_at'] ?? null,
			'sequence_step' => $job['sequence_step'] ?? null,
			'anchor_message_id' =>
				$job['anchor_message_id'] ?? null,
			'due_at' => $job['due_at'] ?? null,
			'cancellation_reason' =>
				$job['cancellation_reason'] ?? null,
			'cancelled_at' => $job['cancelled_at'] ?? null,
		];
	}

	/** Parse allowlisted diagnostics encoded on the job. */
	public static function failureDiagnostics(
		?string $lastError
	): ?array {
		if ($lastError === null
			|| !str_contains($lastError, ' | ')) {
			return null;
		}
		$tail = substr(
			$lastError, strpos($lastError, ' | ') + 3
		);
		$out = [];
		foreach (explode(' ', $tail) as $pair) {
			if (!str_contains($pair, '=')) {
				continue;
			}
			[$key, $value] = explode('=', $pair, 2);
			if (!in_array($key, [
				'stage', 'failure_category',
				'correlation_id', 'validation_codes',
				'fallback_attempted',
				'usable_personalization_evidence',
			], true) || preg_match(
				'/[^A-Za-z0-9_,.-]/', $value
			)) {
				continue;
			}
			$out[$key] = match ($key) {
				'validation_codes' => $value === ''
					? [] : explode(',', $value),
				'fallback_attempted',
				'usable_personalization_evidence' =>
					$value === '1',
				default => $value,
			};
		}
		return $out === [] ? null : $out;
	}
}
