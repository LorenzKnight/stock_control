<?php

namespace App\AiSales;

/**
 * Durable PostgreSQL queue for asynchronous prospect discovery.
 */
class SalesDiscoveryJobRepository
{
	public const MAX_ATTEMPTS = 3;
	public const STALE_AFTER_SECONDS = 900;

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
		$row['sales_discovery_job_id'] =
			(int)$row['sales_discovery_job_id'];
		$row['user_id'] = (int)$row['user_id'];
		$row['attempts'] = (int)$row['attempts'];
		foreach (['request_payload', 'result_payload'] as $key) {
			$row[$key] = isset($row[$key])
				? json_decode((string)$row[$key], true)
				: null;
		}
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

	public function enqueue(
		int $userId,
		string $requestKey,
		array $payload
	): array {
		if (
			$userId <= 0 ||
			!preg_match('/^[A-Za-z0-9._-]{8,64}$/', $requestKey)
		) {
			throw new \InvalidArgumentException(
				'Invalid discovery job request.'
			);
		}
		$json = json_encode(
			$payload,
			JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
		);
		if ($json === false) {
			throw new \InvalidArgumentException(
				'Invalid discovery payload.'
			);
		}
		$result = pg_query_params(
			$this->connection(),
			'INSERT INTO sales_discovery_jobs ' .
			'(user_id, request_key, request_payload) ' .
			'VALUES ($1, $2, $3::jsonb) ' .
			'ON CONFLICT (user_id, request_key) DO NOTHING ' .
			'RETURNING *',
			[$userId, $requestKey, $json]
		);
		if ($result === false) {
			throw new \RuntimeException(
				'Could not enqueue discovery job.'
			);
		}
		$row = pg_fetch_assoc($result);
		if ($row !== false) {
			return $this->normalize($row) + ['created' => true];
		}
		$existing = $this->findByRequestKey($userId, $requestKey);
		if ($existing === null) {
			throw new \RuntimeException(
				'Could not retrieve discovery job.'
			);
		}
		if (
			$this->canonicalize($existing['request_payload']) !==
			$this->canonicalize($payload)
		) {
			throw new \DomainException(
				'Idempotency key already used with a different payload.',
				409
			);
		}
		return $existing + ['created' => false];
	}

	public function findByRequestKey(
		int $userId,
		string $requestKey
	): ?array {
		$result = pg_query_params(
			$this->connection(),
			'SELECT * FROM sales_discovery_jobs ' .
			'WHERE user_id = $1 AND request_key = $2',
			[$userId, $requestKey]
		);
		if ($result === false) {
			throw new \RuntimeException(
				'Could not retrieve discovery job.'
			);
		}
		$row = pg_fetch_assoc($result);
		return $row === false ? null : $this->normalize($row);
	}

	public function findForUser(int $jobId, int $userId): ?array
	{
		if ($jobId <= 0 || $userId <= 0) {
			return null;
		}
		$result = pg_query_params(
			$this->connection(),
			'SELECT * FROM sales_discovery_jobs ' .
			'WHERE sales_discovery_job_id = $1 AND user_id = $2',
			[$jobId, $userId]
		);
		if ($result === false) {
			throw new \RuntimeException(
				'Could not retrieve discovery job.'
			);
		}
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
		$result = pg_query_params(
			$this->connection(),
			"UPDATE sales_discovery_jobs " .
			"SET status = 'PROCESSING', " .
			'claimed_at = CURRENT_TIMESTAMP, ' .
			'claim_token = $1, ' .
			'updated_at = CURRENT_TIMESTAMP ' .
			'WHERE sales_discovery_job_id = (' .
			'SELECT sales_discovery_job_id ' .
			'FROM sales_discovery_jobs ' .
			"WHERE status = 'PENDING' " .
			'AND next_attempt_at <= CURRENT_TIMESTAMP ' .
			'ORDER BY next_attempt_at, sales_discovery_job_id ' .
			'FOR UPDATE SKIP LOCKED LIMIT 1' .
			') RETURNING *',
			[$claimToken]
		);
		if ($result === false) {
			throw new \RuntimeException(
				'Could not claim discovery job.'
			);
		}
		$row = pg_fetch_assoc($result);
		return $row === false ? null : $this->normalize($row);
	}

	public function markCompleted(
		int $jobId,
		string $claimToken,
		array $companies
	): bool {
		$json = json_encode(
			['companies' => array_values($companies)],
			JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
		);
		if ($json === false) {
			throw new \InvalidArgumentException(
				'Invalid discovery result.'
			);
		}
		$result = pg_query_params(
			$this->connection(),
			"UPDATE sales_discovery_jobs " .
			"SET status = 'COMPLETED', " .
			'result_payload = $3::jsonb, last_error = NULL, ' .
			'claimed_at = NULL, claim_token = NULL, ' .
			'completed_at = CURRENT_TIMESTAMP, ' .
			'updated_at = CURRENT_TIMESTAMP ' .
			'WHERE sales_discovery_job_id = $1 ' .
			"AND status = 'PROCESSING' AND claim_token = $2 " .
			'RETURNING sales_discovery_job_id',
			[$jobId, $claimToken, $json]
		);
		if ($result === false) {
			throw new \RuntimeException(
				'Could not complete discovery job.'
			);
		}
		return pg_num_rows($result) === 1;
	}

	public function recordFailure(
		int $jobId,
		string $claimToken,
		string $error,
		bool $definitive = false
	): ?array {
		$result = pg_query_params(
			$this->connection(),
			'UPDATE sales_discovery_jobs SET ' .
			'attempts = attempts + 1, ' .
			"status = CASE WHEN $3::boolean " .
			"OR attempts + 1 >= $4 THEN 'FAILED' " .
			"ELSE 'PENDING' END, " .
			'next_attempt_at = CURRENT_TIMESTAMP + ' .
			"(60 * power(2, attempts) || ' seconds')::interval, " .
			'last_error = $5, claimed_at = NULL, ' .
			'claim_token = NULL, ' .
			'completed_at = CASE WHEN $3::boolean ' .
			'OR attempts + 1 >= $4 ' .
			'THEN CURRENT_TIMESTAMP ELSE NULL END, ' .
			'updated_at = CURRENT_TIMESTAMP ' .
			'WHERE sales_discovery_job_id = $1 ' .
			"AND status = 'PROCESSING' AND claim_token = $2 " .
			'RETURNING *',
			[
				$jobId,
				$claimToken,
				$definitive ? 'true' : 'false',
				self::MAX_ATTEMPTS,
				SalesAiDraftJobRepository::sanitizeError($error),
			]
		);
		if ($result === false) {
			throw new \RuntimeException(
				'Could not update discovery job.'
			);
		}
		$row = pg_fetch_assoc($result);
		return $row === false ? null : $this->normalize($row);
	}

	public function recoverAbandoned(
		int $staleAfterSeconds = self::STALE_AFTER_SECONDS
	): int {
		if ($staleAfterSeconds < 1) {
			throw new \InvalidArgumentException(
				'Invalid stale threshold.'
			);
		}
		$result = pg_query_params(
			$this->connection(),
			'UPDATE sales_discovery_jobs SET ' .
			'attempts = attempts + 1, ' .
			"status = CASE WHEN attempts + 1 >= $2 " .
			"THEN 'FAILED' ELSE 'PENDING' END, " .
			'next_attempt_at = CURRENT_TIMESTAMP, ' .
			"last_error = 'Recovered abandoned discovery job.', " .
			'claimed_at = NULL, claim_token = NULL, ' .
			'completed_at = CASE WHEN attempts + 1 >= $2 ' .
			'THEN CURRENT_TIMESTAMP ELSE NULL END, ' .
			'updated_at = CURRENT_TIMESTAMP ' .
			"WHERE status = 'PROCESSING' " .
			'AND claimed_at < CURRENT_TIMESTAMP - ' .
			"($1 || ' seconds')::interval " .
			'RETURNING sales_discovery_job_id',
			[$staleAfterSeconds, self::MAX_ATTEMPTS]
		);
		if ($result === false) {
			throw new \RuntimeException(
				'Could not recover discovery jobs.'
			);
		}
		return pg_num_rows($result);
	}

	public static function publicView(array $job): array
	{
		$view = [
			'job_id' => (int)$job['sales_discovery_job_id'],
			'status' => (string)$job['status'],
			'attempts' => (int)$job['attempts'],
			'created_at' => $job['created_at'] ?? null,
			'updated_at' => $job['updated_at'] ?? null,
			'completed_at' => $job['completed_at'] ?? null,
		];
		if ($job['status'] === 'COMPLETED') {
			$view['companies'] =
				$job['result_payload']['companies'] ?? [];
		}
		if ($job['status'] === 'FAILED') {
			$view['error'] =
				'Prospect discovery failed. ' .
				'Please try a new search.';
		}
		return $view;
	}
}
