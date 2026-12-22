<?php

namespace App\AiSales;

/**
 * Processes asynchronous research-only re-run/retry jobs.
 *
 * Each job re-runs verified company research for one
 * existing prospect and nothing else: qualification,
 * contact search, lead creation and outreach are never
 * started, so existing scores, contacts, leads,
 * conversations and messages are preserved untouched.
 * Historical evidence and manually verified identity fields
 * are preserved by SalesCompanyService::completeResearch,
 * which is reused exactly as in the synchronous workflow.
 *
 * The agent is called with execution_profile=async_research
 * and a 100s PHP timeout (Python bounds itself to <= 90s
 * under that profile; the slack covers transport). No
 * database transaction is open during the call: the job and
 * company are claimed first (claim tokens fence stale
 * workers), then results are persisted and the job
 * completed in one short transaction.
 *
 * A genuine INSUFFICIENT_EVIDENCE completes the job with
 * that outcome and is not retried. An insufficient outcome
 * whose diagnostics classify it as transient
 * (SalesResearchDiagnostics::isRetryable: the agent's
 * explicit boolean `diagnostics.retryable`, with a narrow
 * timeout fallback for older agents) is instead recorded
 * as a retryable attempt failure: the company is NOT
 * finalized as insufficient, its pre-run status/evidence
 * are restored/preserved, and the diagnostics are kept on
 * the job for the next attempt / terminal failure. The
 * synchronous workflow is unchanged and still completes
 * insufficient outcomes immediately. Provider/timeout failures
 * retry with backoff up to the repository attempt cap,
 * restoring the company's pre-run research_status between
 * attempts so previous evidence stays visible. A busy
 * company (synchronous research or a downstream stage in
 * flight) defers the job without consuming an attempt.
 */
class SalesResearchJobProcessor
{
	/** PHP worker timeout: Python async budget + slack. */
	public const RESEARCH_TIMEOUT_SECONDS =
		AiSalesAgentClient::ASYNC_RESEARCH_TIMEOUT_SECONDS;

	/** @var null|callable */
	private $auditLogger;

	public function __construct(
		private SalesResearchJobRepository $jobs,
		private SalesCompanyRepository $companies,
		private SalesCompanyService $companyService,
		private AiSalesAgentClient $client,
		?callable $auditLogger = null
	) {
		$this->auditLogger = $auditLogger;
	}

	private function logCompletion(
		array $job,
		string $outcome,
		string $companyName
	): void {
		try {
			$message = 'AI re-researched sales company: ' .
				$companyName . ' (' . $outcome . ').';
			if ($this->auditLogger !== null) {
				($this->auditLogger)(
					(int)$job['user_id'],
					'research_sales_company',
					$message,
					'sales_companies',
					(int)$job['sales_company_id']
				);
			} elseif (function_exists('log_activity')) {
				\log_activity(
					(int)$job['user_id'],
					'research_sales_company',
					$message,
					'sales_companies',
					(int)$job['sales_company_id']
				);
			}
		} catch (\Throwable $error) {
			error_log(
				'Could not log AI Sales company research [' .
				get_class($error) . ']'
			);
		}
	}

	/**
	 * Classify a failure into an understandable,
	 * secret-free reason plus retryability. Agent
	 * diagnostics are preserved and merged under the
	 * worker reason.
	 *
	 * @return array{0: string, 1: array, 2: bool}
	 *         [error message, diagnostics, definitive]
	 */
	private function classifyFailure(
		\Throwable $error
	): array {
		if (
			$error instanceof AiSalesAgentTimeoutException
		) {
			$message =
				SalesResearchDiagnostics::reasonMessage(
					'research_timeout'
				);
			return [
				$message,
				SalesResearchDiagnostics::forReason(
					'research_timeout',
					$message,
					[
						'timeout_seconds' =>
							self::RESEARCH_TIMEOUT_SECONDS,
					]
				),
				false,
			];
		}

		if (
			$error instanceof AiSalesAgentRequestException
		) {
			$retryable = $error->isRetryable();
			$code = $retryable
				? 'provider_unavailable'
				: 'provider_error';
			$message =
				SalesResearchDiagnostics::reasonMessage(
					$code
				);
			$diagnostics = SalesResearchDiagnostics::merge(
				$error->diagnostics(),
				SalesResearchDiagnostics::forReason(
					$code,
					$message,
					[
						'http_status' =>
							$error->httpStatus(),
					]
				)
			);
			return [
				$message,
				$diagnostics ??
					SalesResearchDiagnostics::forReason(
						$code,
						$message
					),
				!$retryable,
			];
		}

		if ($error instanceof \InvalidArgumentException) {
			$message =
				SalesResearchDiagnostics::reasonMessage(
					'invalid_company'
				);
			return [
				$message,
				SalesResearchDiagnostics::forReason(
					'invalid_company',
					$message
				),
				true,
			];
		}

		// Malformed provider responses and transport
		// failures are treated as transient: retrying a
		// research re-run is safe because persistence is
		// fenced and idempotent per claim.
		$message =
			SalesResearchDiagnostics::reasonMessage(
				'provider_unavailable'
			);
		return [
			$message,
			SalesResearchDiagnostics::forReason(
				'provider_unavailable',
				$message,
				[
					'error_type' =>
						(new \ReflectionClass($error))
							->getShortName(),
				]
			),
			false,
		];
	}

	public function process(int $limit = 10): array
	{
		$stats = [
			'recovered' => $this->jobs->recoverAbandoned(),
			'claimed' => 0,
			'completed' => 0,
			'insufficient_evidence' => 0,
			'deferred' => 0,
			'retried' => 0,
			'failed' => 0,
			'fenced' => 0,
			'errors' => [],
		];

		for ($i = 0; $i < max(0, $limit); $i++) {
			$token = bin2hex(random_bytes(32));
			$job = $this->jobs->claimNext($token);
			if ($job === null) {
				break;
			}
			$stats['claimed']++;
			$jobId = (int)$job['sales_research_job_id'];
			$companyId = (int)$job['sales_company_id'];

			try {
				$claimedCompany =
					$this->jobs->claimCompany($jobId, $token);
				if ($claimedCompany === null) {
					// Lost the claim (recovered by
					// another worker) or the company is
					// gone: persist nothing.
					$stats['fenced']++;
					continue;
				}
			} catch (\DomainException $busy) {
				if ($busy->getCode() !== 409) {
					throw $busy;
				}
				$deferred = $this->jobs->defer(
					$jobId,
					$token,
					SalesResearchDiagnostics::forReason(
						'company_busy'
					)
				);
				if ($deferred !== null) {
					$stats['deferred']++;
				} else {
					$stats['fenced']++;
				}
				continue;
			}

			try {
				// Re-read after the claim so manual
				// identity corrections and historical
				// evidence saved since enqueue are the
				// ones sent to the agent and preserved.
				$company = $this->companies->findById(
					$companyId
				);
				if ($company === null) {
					throw new \InvalidArgumentException(
						'Sales company not found.'
					);
				}

				$research = $this->client->researchCompany(
					$company,
					self::RESEARCH_TIMEOUT_SECONDS,
					AiSalesAgentClient::ASYNC_RESEARCH_PROFILE
				);

				$outcome = strtoupper(
					trim(
						(string)(
							$research['outcome'] ??
							$research['status'] ??
							'COMPLETED'
						)
					)
				);
				if (
					!in_array(
						$outcome,
						[
							'COMPLETED',
							'INSUFFICIENT_EVIDENCE',
						],
						true
					)
				) {
					throw new \RuntimeException(
						'Invalid research outcome.'
					);
				}

				$diagnostics =
					SalesResearchDiagnostics::normalize(
						$research['diagnostics'] ?? null,
						$outcome ===
							'INSUFFICIENT_EVIDENCE'
							? 'insufficient_evidence'
							: null
					);
				// Persist the same diagnostics on the
				// company evidence and on the job.
				$research['diagnostics'] = $diagnostics;

				if (
					$outcome ===
						'INSUFFICIENT_EVIDENCE' &&
					SalesResearchDiagnostics::isRetryable(
						$diagnostics
					)
				) {
					// Transient cause, not a genuine
					// verdict: do not finalize the
					// company as insufficient and do
					// not touch its preserved evidence.
					// recordFailure restores the pre-run
					// status, keeps these diagnostics on
					// the job and schedules the next
					// attempt (or fails terminally at
					// the attempt cap).
					$reasonCode =
						((int)($job['attempts'] ?? 0) + 1 >=
						SalesResearchJobRepository::MAX_ATTEMPTS)
							? 'transient_research_failed'
							: 'transient_research_failure';
					$message =
						SalesResearchDiagnostics::reasonMessage(
							$reasonCode
						);
					$retryDiagnostics =
						SalesResearchDiagnostics::merge(
							$diagnostics,
							SalesResearchDiagnostics::forReason(
								$reasonCode,
								$message,
								['retryable' => true]
							)
						);
					$updated = $this->jobs->recordFailure(
						$jobId,
						$token,
						$message,
						$retryDiagnostics,
						false
					);
					if ($updated !== null) {
						$key = $updated['status'] ===
							'FAILED'
							? 'failed'
							: 'retried';
						$stats[$key]++;
					} else {
						$stats['fenced']++;
					}
					$stats['errors'][] = [
						'job_id' => $jobId,
						'error' => $message,
					];
					continue;
				}

				$finalized = $this->jobs->finalize(
					$jobId,
					$token,
					$outcome,
					$diagnostics,
					function (array $lockedCompany) use (
						$companyId,
						$research
					): void {
						$this->companyService
							->completeResearch(
								$companyId,
								$lockedCompany,
								$research
							);
					}
				);

				if (!$finalized) {
					$stats['fenced']++;
					continue;
				}

				$stats['completed']++;
				if (
					$outcome === 'INSUFFICIENT_EVIDENCE'
				) {
					$stats['insufficient_evidence']++;
				}
				// finalize() only succeeds on the
				// PROCESSING -> COMPLETED transition, so
				// this audit entry is written once.
				$this->logCompletion(
					$job,
					$outcome,
					(string)(
						$company['company_name'] ?? ''
					)
				);
			} catch (\Throwable $error) {
				[$message, $diagnostics, $definitive] =
					$this->classifyFailure($error);
				$updated = $this->jobs->recordFailure(
					$jobId,
					$token,
					$message,
					$diagnostics,
					$definitive
				);
				if ($updated !== null) {
					$key = $updated['status'] === 'FAILED'
						? 'failed'
						: 'retried';
					$stats[$key]++;
				} else {
					$stats['fenced']++;
				}
				$stats['errors'][] = [
					'job_id' => $jobId,
					'error' => $message,
				];
				error_log(
					'AI Sales async research job ' .
					$jobId . ' failed [' .
					get_class($error) . ']'
				);
			}
		}

		return $stats;
	}
}
