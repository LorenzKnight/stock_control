<?php

namespace App\AiSales;

/**
 * Durable PostgreSQL queue for asynchronous verified
 * contact discovery, mirroring the research-job pattern
 * (sales_research_jobs, migration 004).
 *
 * Guarantees:
 * - Idempotency: UNIQUE (user_id, request_key); replaying a
 *   key with the same payload returns the same job, with a
 *   different payload it is a 409.
 * - One active job per company across all users (partial
 *   unique index). A duplicate request from the job owner
 *   returns the active job; from another user it is a
 *   generic 409 that leaks no job id or owner.
 * - Atomic claims: claimNext uses FOR UPDATE SKIP LOCKED;
 *   every later transition requires status PROCESSING plus
 *   the exact claim token, so a stale worker that lost its
 *   claim is fenced out of finalization, failure recording
 *   and company-status restoration.
 * - Company fencing: claiming a job also stamps
 *   sales_companies.contact_discovery_claim_token and
 *   contact_search_status SEARCHING. Contacts are persisted
 *   and the job completed in one transaction that
 *   re-verifies both tokens under row locks, and the
 *   pre-run contact_search_status is restored on
 *   retry/terminal failure only while the company still
 *   carries the worker's token. Existing contacts, leads,
 *   conversations and messages are never touched by
 *   failure paths, and discovery never deletes contacts.
 * - COMPLETED, NO_CONTACTS_FOUND and
 *   INSUFFICIENT_EVIDENCE are valid completed outcomes
 *   (status COMPLETED + outcome), never job failures. A
 *   transient insufficient outcome (diagnostics retryable)
 *   is recorded via recordFailure instead, so the job
 *   retries with its diagnostics preserved.
 * - Diagnostics are structured and sanitized on the way in
 *   and on the way out (SalesResearchDiagnostics).
 *
 * No database transaction is held open during the external
 * agent call: claim, call, then a short finalization
 * transaction.
 */
class SalesContactDiscoveryJobRepository
{
	public const MAX_ATTEMPTS = 3;

	/**
	 * A PROCESSING job whose claim is older than this is
	 * abandoned: the PHP worker timeout is 100s (Python
	 * async profile <= 90s + slack), so a live worker can
	 * never look this old.
	 */
	public const STALE_AFTER_SECONDS = 180;

	/**
	 * A SEARCHING company older than this is an abandoned
	 * run (async contact discovery <= 100s) and may be
	 * claimed again; this is the crash-recovery path.
	 */
	public const COMPANY_SEARCH_STALE_SECONDS = 180;

	/** Fresh RESEARCHING/QUALIFYING stages block. */
	public const UPSTREAM_STALE_SECONDS = 300;

	/** Delay before re-checking a busy company. */
	public const BUSY_DEFER_SECONDS = 30;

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
		$row['sales_contact_discovery_job_id'] =
			(int)$row['sales_contact_discovery_job_id'];
		$row['user_id'] = (int)$row['user_id'];
		$row['sales_company_id'] =
			(int)$row['sales_company_id'];
		$row['attempts'] = (int)$row['attempts'];
		foreach (
			['request_payload', 'result_payload', 'diagnostics']
			as $key
		) {
			$row[$key] = isset($row[$key])
				? json_decode((string)$row[$key], true)
				: null;
		}
		$row['diagnostics'] =
			SalesResearchDiagnostics::normalize(
				$row['diagnostics']
			);
		if (!empty($row['last_error'])) {
			$row['last_error'] =
				SalesAiDraftJobRepository::sanitizeError(
					(string)$row['last_error']
				);
		}
		return $row;
	}

	private function canonicalize($value)
	{
		if (!is_array($value)) {
			return $value;
		}
		$isList = $value === [] ||
			array_keys($value) ===
				range(0, count($value) - 1);
		if (!$isList) {
			ksort($value);
		}
		foreach ($value as $key => $item) {
			$value[$key] = $this->canonicalize($item);
		}
		return $value;
	}

	private function query(string $sql, array $params)
	{
		$result = pg_query_params(
			$this->connection(),
			$sql,
			$params
		);
		if ($result === false) {
			throw new \RuntimeException(
				'Contact discovery job database operation failed.'
			);
		}
		return $result;
	}

	/**
	 * Run $work in a short transaction on the job
	 * connection. Nested calls join the open transaction.
	 */
	private function withTransaction(callable $work)
	{
		$connection = $this->connection();
		$ownTransaction =
			pg_transaction_status($connection) ===
				PGSQL_TRANSACTION_IDLE;
		if ($ownTransaction) {
			$this->query('BEGIN', []);
		}
		try {
			$result = $work();
			if ($ownTransaction) {
				$this->query('COMMIT', []);
			}
			return $result;
		} catch (\Throwable $error) {
			if ($ownTransaction) {
				@pg_query($connection, 'ROLLBACK');
			}
			throw $error;
		}
	}

	/** Lock and return a job row inside a transaction. */
	private function lockJob(int $jobId): ?array
	{
		$result = $this->query(
			'SELECT * FROM sales_contact_discovery_jobs ' .
			'WHERE sales_contact_discovery_job_id = $1 FOR UPDATE',
			[$jobId]
		);
		$row = pg_fetch_assoc($result);
		return $row === false ? null : $this->normalize($row);
	}

	private function isClaimedBy(array $job, string $token): bool
	{
		return ($job['status'] ?? null) === 'PROCESSING' &&
			is_string($job['claim_token'] ?? null) &&
			hash_equals($job['claim_token'], $token);
	}

	/**
	 * Enqueue a contact-discovery run, or return the
	 * idempotent/active job that already represents it.
	 *
	 * @return array job row plus 'created' => bool
	 */
	public function enqueue(
		int $userId,
		int $salesCompanyId,
		string $requestKey
	): array {
		if (
			$userId <= 0 ||
			$salesCompanyId <= 0 ||
			!preg_match(
				'/^[A-Za-z0-9._-]{8,64}$/',
				$requestKey
			)
		) {
			throw new \InvalidArgumentException(
				'Invalid contact discovery job request.'
			);
		}

		$payload = [
			'sales_company_id' => $salesCompanyId,
			'contact_discovery_only' => true,
			'execution_profile' =>
				AiSalesAgentClient::ASYNC_CONTACT_PROFILE,
		];
		$json = json_encode(
			$payload,
			JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
		);
		if ($json === false) {
			throw new \InvalidArgumentException(
				'Invalid contact discovery job payload.'
			);
		}

		// ON CONFLICT DO NOTHING covers both the
		// idempotency unique key and the one-active-job-
		// per-company partial index; whichever conflict
		// fired is resolved by the lookups below. The loop
		// covers the race where the conflicting job reaches
		// a terminal state between insert and lookup.
		for ($attempt = 0; $attempt < 3; $attempt++) {
			$result = $this->query(
				'INSERT INTO sales_contact_discovery_jobs ' .
				'(user_id, sales_company_id, request_key, ' .
				'request_payload) ' .
				'VALUES ($1, $2, $3, $4::jsonb) ' .
				'ON CONFLICT DO NOTHING RETURNING *',
				[$userId, $salesCompanyId, $requestKey, $json]
			);
			$row = pg_fetch_assoc($result);
			if ($row !== false) {
				return $this->normalize($row) +
					['created' => true];
			}

			$existing = $this->findByRequestKey(
				$userId,
				$requestKey
			);
			if ($existing !== null) {
				if (
					$this->canonicalize(
						$existing['request_payload']
					) !== $this->canonicalize($payload)
				) {
					throw new \DomainException(
						'Idempotency key already used ' .
						'with a different payload.',
						409
					);
				}
				return $existing + ['created' => false];
			}

			$active = $this->findActiveForCompany(
				$salesCompanyId
			);
			if ($active !== null) {
				if (
					(int)$active['user_id'] === $userId
				) {
					// Duplicate click / lost 202 from
					// the owner: hand back the active
					// job instead of queueing a second
					// contact-discovery run.
					return $active + ['created' => false];
				}
				throw new \DomainException(
					'Contact discovery is already in ' .
					'progress for this company.',
					409
				);
			}
		}

		throw new \RuntimeException(
			'Could not enqueue contact discovery job.'
		);
	}

	public function findByRequestKey(
		int $userId,
		string $requestKey
	): ?array {
		$result = $this->query(
			'SELECT * FROM sales_contact_discovery_jobs ' .
			'WHERE user_id = $1 AND request_key = $2',
			[$userId, $requestKey]
		);
		$row = pg_fetch_assoc($result);
		return $row === false ? null : $this->normalize($row);
	}

	/** User-scoped read: another user's job is invisible. */
	public function findForUser(int $jobId, int $userId): ?array
	{
		if ($jobId <= 0 || $userId <= 0) {
			return null;
		}
		$result = $this->query(
			'SELECT * FROM sales_contact_discovery_jobs ' .
			'WHERE sales_contact_discovery_job_id = $1 ' .
			'AND user_id = $2',
			[$jobId, $userId]
		);
		$row = pg_fetch_assoc($result);
		return $row === false ? null : $this->normalize($row);
	}

	/**
	 * Latest job of this user for this company; lets the UI
	 * recover polling/diagnostics after a refresh even when
	 * browser state was cleared. Never returns another
	 * user's job.
	 */
	public function findLatestForUserCompany(
		int $userId,
		int $salesCompanyId
	): ?array {
		if ($userId <= 0 || $salesCompanyId <= 0) {
			return null;
		}
		$result = $this->query(
			'SELECT * FROM sales_contact_discovery_jobs ' .
			'WHERE user_id = $1 AND sales_company_id = $2 ' .
			'ORDER BY created_at DESC, ' .
			'sales_contact_discovery_job_id DESC LIMIT 1',
			[$userId, $salesCompanyId]
		);
		$row = pg_fetch_assoc($result);
		return $row === false ? null : $this->normalize($row);
	}

	public function findActiveForCompany(
		int $salesCompanyId
	): ?array {
		$result = $this->query(
			'SELECT * FROM sales_contact_discovery_jobs ' .
			'WHERE sales_company_id = $1 ' .
			"AND status IN ('PENDING', 'PROCESSING') " .
			'ORDER BY sales_contact_discovery_job_id DESC LIMIT 1',
			[$salesCompanyId]
		);
		$row = pg_fetch_assoc($result);
		return $row === false ? null : $this->normalize($row);
	}

	public function claimNext(string $claimToken): ?array
	{
		if ($claimToken === '') {
			throw new \InvalidArgumentException(
				'Invalid claim token.'
			);
		}
		$result = $this->query(
			"UPDATE sales_contact_discovery_jobs " .
			"SET status = 'PROCESSING', " .
			'claimed_at = CURRENT_TIMESTAMP, ' .
			'claim_token = $1, ' .
			'updated_at = CURRENT_TIMESTAMP ' .
			'WHERE sales_contact_discovery_job_id = (' .
			'SELECT sales_contact_discovery_job_id ' .
			'FROM sales_contact_discovery_jobs ' .
			"WHERE status = 'PENDING' " .
			'AND next_attempt_at <= CURRENT_TIMESTAMP ' .
			'ORDER BY next_attempt_at, ' .
			'sales_contact_discovery_job_id ' .
			'FOR UPDATE SKIP LOCKED LIMIT 1' .
			') RETURNING *',
			[$claimToken]
		);
		$row = pg_fetch_assoc($result);
		return $row === false ? null : $this->normalize($row);
	}

	/**
	 * Claim the company itself for this job's worker.
	 *
	 * Atomically (row locks on job + company) verifies the
	 * job claim, refuses while a fresh contact search,
	 * research re-run or qualification holds the company,
	 * stamps contact_search_status SEARCHING plus the
	 * fencing token, and records the pre-run status for
	 * later restoration.
	 *
	 * Returns the company row as it was before the claim,
	 * or null when this worker no longer owns the job
	 * (fenced). Throws DomainException(409) when the
	 * company is busy; the caller defers without consuming
	 * an attempt.
	 */
	public function claimCompany(
		int $jobId,
		string $claimToken
	): ?array {
		return $this->withTransaction(
			function () use ($jobId, $claimToken) {
				$job = $this->lockJob($jobId);
				if (
					$job === null ||
					!$this->isClaimedBy($job, $claimToken)
				) {
					return null;
				}

				$result = $this->query(
					'SELECT *, ' .
					'(updated_at IS NULL OR updated_at < ' .
					'CURRENT_TIMESTAMP - ' .
					'($2 || \' seconds\')::interval) ' .
					'AS search_stale, ' .
					'(updated_at IS NULL OR updated_at < ' .
					'CURRENT_TIMESTAMP - ' .
					'($3 || \' seconds\')::interval) ' .
					'AS upstream_stale ' .
					'FROM sales_companies ' .
					'WHERE sales_company_id = $1 ' .
					'FOR UPDATE',
					[
						(int)$job['sales_company_id'],
						self::COMPANY_SEARCH_STALE_SECONDS,
						self::UPSTREAM_STALE_SECONDS,
					]
				);
				$company = pg_fetch_assoc($result);
				if ($company === false) {
					return null;
				}

				$searching =
					($company['contact_search_status']
						?? null) === 'SEARCHING';
				$upstreamBusy =
					in_array(
						$company['research_status']
							?? null,
						['RESEARCHING'],
						true
					) ||
					in_array(
						$company['qualification_status']
							?? null,
						['QUALIFYING'],
						true
					);

				if (
					($searching &&
						$company['search_stale'] !== 't') ||
					($upstreamBusy &&
						$company['upstream_stale'] !== 't')
				) {
					throw new \DomainException(
						'Contact discovery is already in ' .
						'progress for this company.',
						409
					);
				}

				// Preserve the status from before this
				// job first claimed the company; a retry
				// after a crash sees SEARCHING (its own
				// earlier claim) and must not overwrite
				// the original.
				$previous =
					$job['previous_contact_search_status']
						?? null;
				if (
					$previous === null ||
					$previous === '' ||
					$previous === 'SEARCHING'
				) {
					$previous = $searching
						? 'FAILED'
						: (string)(
							$company[
								'contact_search_status'
							] ?? 'PENDING'
						);
				}

				$this->query(
					'UPDATE sales_companies SET ' .
					"contact_search_status = 'SEARCHING', " .
					'contact_discovery_claim_token = $2, ' .
					'updated_at = CURRENT_TIMESTAMP ' .
					'WHERE sales_company_id = $1',
					[
						(int)$job['sales_company_id'],
						$claimToken,
					]
				);
				$this->query(
					'UPDATE sales_contact_discovery_jobs ' .
					'SET previous_contact_search_status ' .
					'= $2, ' .
					'updated_at = CURRENT_TIMESTAMP ' .
					'WHERE sales_contact_discovery_job_id ' .
					'= $1',
					[$jobId, $previous]
				);

				unset(
					$company['search_stale'],
					$company['upstream_stale']
				);
				$company['previous_contact_search_status'] =
					$previous;
				return $company;
			}
		);
	}

	/**
	 * Persist discovered contacts and complete the job in
	 * one transaction.
	 *
	 * $persist receives the locked, freshly-read company
	 * row and performs the contact persistence (plus the
	 * company contact_search_status completion) through
	 * the contact/company services, returning the
	 * created/updated/skipped counts stored in
	 * result_payload. Both claim tokens are re-verified
	 * under row locks first: a fenced worker persists
	 * nothing and returns false. $outcome is COMPLETED,
	 * NO_CONTACTS_FOUND or INSUFFICIENT_EVIDENCE; all
	 * complete the job.
	 */
	public function finalize(
		int $jobId,
		string $claimToken,
		string $outcome,
		?array $diagnostics,
		callable $persist
	): bool {
		if (
			!in_array(
				$outcome,
				[
					'COMPLETED',
					'NO_CONTACTS_FOUND',
					'INSUFFICIENT_EVIDENCE',
				],
				true
			)
		) {
			throw new \InvalidArgumentException(
				'Invalid contact discovery outcome.'
			);
		}
		$diagnostics =
			SalesResearchDiagnostics::normalize($diagnostics);

		return $this->withTransaction(
			function () use (
				$jobId,
				$claimToken,
				$outcome,
				$diagnostics,
				$persist
			) {
				$job = $this->lockJob($jobId);
				if (
					$job === null ||
					!$this->isClaimedBy($job, $claimToken)
				) {
					return false;
				}

				$result = $this->query(
					'SELECT * FROM sales_companies ' .
					'WHERE sales_company_id = $1 ' .
					'FOR UPDATE',
					[(int)$job['sales_company_id']]
				);
				$company = pg_fetch_assoc($result);
				if (
					$company === false ||
					($company['contact_discovery_claim_token']
						?? null) !== $claimToken
				) {
					return false;
				}

				// The contact/company services persist
				// through
				// the shared global connection; point it
				// at this transaction's connection so
				// company + job commit or roll back
				// together, then restore it.
				$previousGlobal = $GLOBALS['sql'] ?? null;
				$GLOBALS['sql'] = $this->connection();
				try {
					$counts = $persist($company);
				} finally {
					$GLOBALS['sql'] = $previousGlobal;
				}

				$counts = is_array($counts) ? $counts : [];
				$resultPayload = json_encode(
					[
						'outcome' => $outcome,
						'contact_discovery_only' => true,
						'contacts_returned' =>
							(int)($counts['returned'] ?? 0),
						'contacts_created' =>
							(int)($counts['created'] ?? 0),
						'contacts_updated' =>
							(int)($counts['updated'] ?? 0),
						'contacts_skipped' =>
							(int)($counts['skipped'] ?? 0),
						'primary_contact_id' =>
							$counts['primary_contact_id']
								?? null,
					],
					JSON_UNESCAPED_UNICODE |
						JSON_UNESCAPED_SLASHES
				);

				$this->query(
					'UPDATE sales_companies SET ' .
					'contact_discovery_claim_token = NULL ' .
					'WHERE sales_company_id = $1 ' .
					'AND contact_discovery_claim_token = $2',
					[
						(int)$job['sales_company_id'],
						$claimToken,
					]
				);
				$this->query(
					'UPDATE sales_contact_discovery_jobs SET ' .
					"status = 'COMPLETED', outcome = $2, " .
					'result_payload = $3::jsonb, ' .
					'diagnostics = $4::jsonb, ' .
					'last_error = NULL, claimed_at = NULL, ' .
					'claim_token = NULL, ' .
					'completed_at = CURRENT_TIMESTAMP, ' .
					'updated_at = CURRENT_TIMESTAMP ' .
					'WHERE sales_contact_discovery_job_id = $1',
					[
						$jobId,
						$outcome,
						$resultPayload,
						$diagnostics === null
							? null
							: json_encode(
								$diagnostics,
								JSON_UNESCAPED_UNICODE |
								JSON_UNESCAPED_SLASHES
							),
					]
				);
				return true;
			}
		);
	}

	/**
	 * Restore the pre-run company status while this worker
	 * still owns the company claim. Caller holds the job
	 * row lock inside a transaction.
	 */
	private function restoreCompanyStatus(array $job): void
	{
		$previous =
			$job['previous_contact_search_status'] ?? null;
		if (
			$previous === null ||
			$previous === '' ||
			$previous === 'SEARCHING'
		) {
			$previous = 'FAILED';
		}
		$this->query(
			'UPDATE sales_companies SET ' .
			'contact_search_status = $3, ' .
			'contact_discovery_claim_token = NULL, ' .
			'updated_at = CURRENT_TIMESTAMP ' .
			'WHERE sales_company_id = $1 ' .
			'AND contact_discovery_claim_token = $2',
			[
				(int)$job['sales_company_id'],
				(string)$job['claim_token'],
				$previous,
			]
		);
	}

	/**
	 * Defer a claimed job without consuming an attempt
	 * (company busy). Returns the updated job, or null
	 * when fenced.
	 */
	public function defer(
		int $jobId,
		string $claimToken,
		?array $diagnostics,
		int $delaySeconds = self::BUSY_DEFER_SECONDS
	): ?array {
		return $this->withTransaction(
			function () use (
				$jobId,
				$claimToken,
				$diagnostics,
				$delaySeconds
			) {
				$job = $this->lockJob($jobId);
				if (
					$job === null ||
					!$this->isClaimedBy($job, $claimToken)
				) {
					return null;
				}
				$merged = SalesResearchDiagnostics::merge(
					$job['diagnostics'],
					$diagnostics
				);
				$result = $this->query(
					'UPDATE sales_contact_discovery_jobs SET ' .
					"status = 'PENDING', " .
					'next_attempt_at = CURRENT_TIMESTAMP + ' .
					'($2 || \' seconds\')::interval, ' .
					'diagnostics = $3::jsonb, ' .
					'claimed_at = NULL, claim_token = NULL, ' .
					'updated_at = CURRENT_TIMESTAMP ' .
					'WHERE sales_contact_discovery_job_id = $1 ' .
					'RETURNING *',
					[
						$jobId,
						max(1, $delaySeconds),
						$merged === null
							? null
							: json_encode(
								$merged,
								JSON_UNESCAPED_UNICODE |
								JSON_UNESCAPED_SLASHES
							),
					]
				);
				$row = pg_fetch_assoc($result);
				return $row === false
					? null
					: $this->normalize($row);
			}
		);
	}

	/**
	 * Record a failed attempt: restore the company status,
	 * then either schedule the next attempt with backoff
	 * or fail the job terminally. Returns the updated job,
	 * or null when fenced (nothing was touched).
	 */
	public function recordFailure(
		int $jobId,
		string $claimToken,
		string $error,
		?array $diagnostics = null,
		bool $definitive = false
	): ?array {
		return $this->withTransaction(
			function () use (
				$jobId,
				$claimToken,
				$error,
				$diagnostics,
				$definitive
			) {
				$job = $this->lockJob($jobId);
				if (
					$job === null ||
					!$this->isClaimedBy($job, $claimToken)
				) {
					return null;
				}

				$this->restoreCompanyStatus($job);

				$attempts = (int)$job['attempts'] + 1;
				$terminal = $definitive ||
					$attempts >= self::MAX_ATTEMPTS;
				$merged = SalesResearchDiagnostics::merge(
					$job['diagnostics'],
					$diagnostics
				);

				$result = $this->query(
					'UPDATE sales_contact_discovery_jobs SET ' .
					'attempts = $2, status = $3, ' .
					'next_attempt_at = CURRENT_TIMESTAMP + ' .
					'($4 || \' seconds\')::interval, ' .
					'diagnostics = $5::jsonb, ' .
					'last_error = $6, claimed_at = NULL, ' .
					'claim_token = NULL, ' .
					'completed_at = CASE WHEN $7::boolean ' .
					'THEN CURRENT_TIMESTAMP ELSE NULL END, ' .
					'updated_at = CURRENT_TIMESTAMP ' .
					'WHERE sales_contact_discovery_job_id = $1 ' .
					'RETURNING *',
					[
						$jobId,
						$attempts,
						$terminal ? 'FAILED' : 'PENDING',
						60 * (2 ** (int)$job['attempts']),
						$merged === null
							? null
							: json_encode(
								$merged,
								JSON_UNESCAPED_UNICODE |
								JSON_UNESCAPED_SLASHES
							),
						SalesAiDraftJobRepository::sanitizeError(
							$error
						),
						$terminal ? 'true' : 'false',
					]
				);
				$row = pg_fetch_assoc($result);
				return $row === false
					? null
					: $this->normalize($row);
			}
		);
	}

	/**
	 * Recover abandoned PROCESSING jobs (worker crash):
	 * restore each company status, count the interrupted
	 * attempt, and requeue or fail terminally. The old
	 * claim token is cleared, fencing the crashed worker
	 * out if it ever resumes.
	 */
	public function recoverAbandoned(
		int $staleAfterSeconds = self::STALE_AFTER_SECONDS
	): int {
		if ($staleAfterSeconds < 1) {
			throw new \InvalidArgumentException(
				'Invalid stale threshold.'
			);
		}

		return $this->withTransaction(
			function () use ($staleAfterSeconds) {
				$result = $this->query(
					'SELECT * FROM sales_contact_discovery_jobs ' .
					"WHERE status = 'PROCESSING' " .
					'AND claimed_at < CURRENT_TIMESTAMP - ' .
					'($1 || \' seconds\')::interval ' .
					'ORDER BY sales_contact_discovery_job_id ' .
					'FOR UPDATE SKIP LOCKED',
					[$staleAfterSeconds]
				);

				$recovered = 0;
				while (
					($row = pg_fetch_assoc($result)) !== false
				) {
					$job = $this->normalize($row);
					$this->restoreCompanyStatus($job);

					$attempts = (int)$job['attempts'] + 1;
					$terminal =
						$attempts >= self::MAX_ATTEMPTS;
					$diagnostics =
						SalesResearchDiagnostics::merge(
							$job['diagnostics'],
							SalesResearchDiagnostics::forReason(
								'worker_interrupted',
								'The contact discovery ' .
								'worker was interrupted ' .
								'before finishing. The job ' .
								'was recovered for retry.'
							)
						);

					$this->query(
						'UPDATE sales_contact_discovery_jobs SET ' .
						'attempts = $2, status = $3, ' .
						'next_attempt_at = ' .
						'CURRENT_TIMESTAMP, ' .
						'diagnostics = $4::jsonb, ' .
						'last_error = $5, ' .
						'claimed_at = NULL, ' .
						'claim_token = NULL, ' .
						'completed_at = CASE ' .
						'WHEN $6::boolean ' .
						'THEN CURRENT_TIMESTAMP ' .
						'ELSE NULL END, ' .
						'updated_at = CURRENT_TIMESTAMP ' .
						'WHERE sales_contact_discovery_job_id = $1',
						[
							(int)$job[
								'sales_contact_discovery_job_id'
							],
							$attempts,
							$terminal
								? 'FAILED'
								: 'PENDING',
							$diagnostics === null
								? null
								: json_encode(
									$diagnostics,
									JSON_UNESCAPED_UNICODE |
									JSON_UNESCAPED_SLASHES
								),
							'The contact discovery worker ' .
						'was interrupted before ' .
						'finishing. The job was ' .
						'recovered for retry.',
							$terminal ? 'true' : 'false',
						]
					);
					$recovered++;
				}
				return $recovered;
			}
		);
	}

	/**
	 * Browser-safe view: no claim token, no request
	 * payload, diagnostics re-sanitized, understandable
	 * error on terminal failure.
	 */
	public static function publicView(array $job): array
	{
		$view = [
			'has_job' => true,
			'job_id' =>
				(int)$job['sales_contact_discovery_job_id'],
			'sales_company_id' =>
				(int)$job['sales_company_id'],
			'user_id' => (int)$job['user_id'],
			'status' => (string)$job['status'],
			'outcome' => $job['outcome'] ?? null,
			'contact_discovery_only' => true,
			'result' => is_array(
				$job['result_payload'] ?? null
			)
				? $job['result_payload']
				: null,
			'attempts' => (int)$job['attempts'],
			'diagnostics' =>
				SalesResearchDiagnostics::normalize(
					$job['diagnostics'] ?? null
				),
			'created_at' => $job['created_at'] ?? null,
			'updated_at' => $job['updated_at'] ?? null,
			'completed_at' => $job['completed_at'] ?? null,
		];
		if ($job['status'] === 'PENDING') {
			$view['next_attempt_at'] =
				$job['next_attempt_at'] ?? null;
		}
		if ($job['status'] === 'FAILED') {
			$view['error'] =
				!empty($job['last_error'])
					? SalesAiDraftJobRepository::sanitizeError(
						(string)$job['last_error']
					)
					: 'Contact discovery could not be ' .
						'completed. Please retry.';
		}
		return $view;
	}

	/**
	 * Explicit empty view for an authorized company-level
	 * lookup when this user has no contact-discovery job
	 * for the company yet. Same keys as publicView() so
	 * clients never have to special-case the shape;
	 * has_job=false and job_id/status null say there is
	 * nothing to poll. This is not an error and reveals
	 * nothing about any other account's jobs.
	 */
	public static function emptyView(
		int $salesCompanyId,
		int $userId
	): array {
		return [
			'has_job' => false,
			'job_id' => null,
			'sales_company_id' => $salesCompanyId,
			'user_id' => $userId,
			'status' => null,
			'outcome' => null,
			'contact_discovery_only' => true,
			'result' => null,
			'attempts' => 0,
			'diagnostics' => null,
			'created_at' => null,
			'updated_at' => null,
			'completed_at' => null,
		];
	}
}
