<?php

namespace App\AiSales;

/**
 * Processes discovery jobs. No database transaction is open
 * during external provider calls.
 */
class SalesDiscoveryJobProcessor
{
	/** @var null|callable */
	private $auditLogger;

	public function __construct(
		private SalesDiscoveryJobRepository $jobs,
		private AiSalesAgentClient $client,
		?callable $auditLogger = null
	) {
		$this->auditLogger = $auditLogger;
	}

	private function logCompletion(array $job, array $companies): void
	{
		$count = count($companies);
		try {
			if ($this->auditLogger !== null) {
				($this->auditLogger)(
					(int)$job['user_id'],
					'discover_sales_companies',
					"Discovered {$count} AI Sales " .
					'company candidates.',
					'sales_companies',
					0
				);
			} elseif (function_exists('log_activity')) {
				\log_activity(
					(int)$job['user_id'],
					'discover_sales_companies',
					"Discovered {$count} AI Sales " .
					'company candidates.',
					'sales_companies',
					0
				);
			}
		} catch (\Throwable $error) {
			error_log(
				'Could not log AI Sales company discovery [' .
				get_class($error) . ']'
			);
		}
	}

	public function process(int $limit = 10): array
	{
		$stats = [
			'recovered' => $this->jobs->recoverAbandoned(),
			'claimed' => 0,
			'completed' => 0,
			'retried' => 0,
			'failed' => 0,
			'errors' => [],
		];
		for ($i = 0; $i < max(0, $limit); $i++) {
			$token = bin2hex(random_bytes(32));
			$job = $this->jobs->claimNext($token);
			if ($job === null) {
				break;
			}
			$stats['claimed']++;
			try {
				$payload = is_array($job['request_payload'] ?? null)
					? $job['request_payload']
					: [];
				$companies =
					$this->client->discoverCompanies($payload);
				$completed = $this->jobs->markCompleted(
					(int)$job['sales_discovery_job_id'],
					$token,
					$companies
				);
				if ($completed) {
					$stats['completed']++;
					// markCompleted only succeeds on the
					// PROCESSING -> COMPLETED transition, so
					// this audit entry is written once.
					$this->logCompletion($job, $companies);
				}
			} catch (\Throwable $error) {
				$updated = $this->jobs->recordFailure(
					(int)$job['sales_discovery_job_id'],
					$token,
					'Discovery provider failed (' .
					(new \ReflectionClass($error))
						->getShortName() . ').',
					$error instanceof \InvalidArgumentException
				);
				if ($updated !== null) {
					$key = $updated['status'] === 'FAILED'
						? 'failed'
						: 'retried';
					$stats[$key]++;
				}
				$stats['errors'][] = [
					'job_id' =>
						(int)$job['sales_discovery_job_id'],
					'error' => 'Discovery job failed.',
				];
			}
		}
		return $stats;
	}
}
