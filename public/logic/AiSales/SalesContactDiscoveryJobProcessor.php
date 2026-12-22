<?php

namespace App\AiSales;

/**
 * Processes asynchronous verified contact-discovery jobs
 * (Phase 2).
 *
 * Each job discovers contacts for one existing qualified
 * prospect and nothing else: lead creation, conversation
 * creation and outreach generation are never started, so
 * existing leads, conversations and messages are
 * preserved untouched and no commercial email can be sent
 * from this path. Contacts are persisted through
 * SalesContactService::persistDiscoveredContacts, which
 * deduplicates, merges missing fields only, never
 * downgrades manual/verified rows and never deletes
 * historical contacts.
 *
 * The agent is called with
 * execution_profile=async_contact_discovery and a 100s PHP
 * timeout (Python bounds itself to <= 90s under that
 * profile; the slack covers transport), with the company
 * identity plus the official evidence URLs from stored
 * research. No database transaction is open during the
 * call: the job and company are claimed first (claim
 * tokens fence stale workers), then contacts are persisted
 * and the job completed in one short transaction.
 *
 * COMPLETED, NO_CONTACTS_FOUND and INSUFFICIENT_EVIDENCE
 * are valid completed outcomes and are not retried — a
 * genuine no-contacts result is not a failure. An outcome
 * whose diagnostics explicitly classify it as transient
 * (`diagnostics.retryable === true`) is instead recorded
 * as a retryable attempt failure, preserving diagnostics
 * and restoring the pre-run contact_search_status.
 * Provider/timeout failures retry with backoff up to the
 * repository attempt cap; permanent provider errors fail
 * terminally. A busy company (contact search, research
 * re-run or qualification in flight) defers the job
 * without consuming an attempt.
 */
class SalesContactDiscoveryJobProcessor
{
	/** PHP worker timeout: Python async budget + slack. */
	public const CONTACT_TIMEOUT_SECONDS =
		AiSalesAgentClient::ASYNC_CONTACT_TIMEOUT_SECONDS;

	/** @var null|callable */
	private $auditLogger;

	public function __construct(
		private SalesContactDiscoveryJobRepository $jobs,
		private SalesCompanyRepository $companies,
		private SalesContactService $contactService,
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
			$message = 'AI discovered contacts for sales ' .
				'company: ' . $companyName .
				' (' . $outcome . ').';
			if ($this->auditLogger !== null) {
				($this->auditLogger)(
					(int)$job['user_id'],
					'find_sales_contacts',
					$message,
					'sales_companies',
					(int)$job['sales_company_id']
				);
			} elseif (function_exists('log_activity')) {
				\log_activity(
					(int)$job['user_id'],
					'find_sales_contacts',
					$message,
					'sales_companies',
					(int)$job['sales_company_id']
				);
			}
		} catch (\Throwable $error) {
			error_log(
				'Could not log AI Sales contact ' .
				'discovery [' . get_class($error) . ']'
			);
		}
	}

	/**
	 * Official evidence URLs from stored research, so the
	 * agent starts from verified sources. Tolerates the
	 * stored shapes: research_evidence.evidence[] entries
	 * with an official source_type, official claims'
	 * source_urls, and the flat research_sources list.
	 *
	 * @return string[]
	 */
	public static function evidenceUrls(
		array $company
	): array {
		$urls = [];
		$add = function ($url) use (&$urls): void {
			if (!is_string($url)) {
				return;
			}
			$url = trim($url);
			$scheme = strtolower(
				(string)parse_url($url, PHP_URL_SCHEME)
			);
			if (
				$url !== '' &&
				in_array($scheme, ['http', 'https'], true) &&
				!in_array($url, $urls, true)
			) {
				$urls[] = $url;
			}
		};

		$evidence = $company['research_evidence'] ?? null;
		if (is_string($evidence)) {
			$decoded = json_decode($evidence, true);
			$evidence = is_array($decoded) ? $decoded : [];
		}
		if (is_array($evidence)) {
			$entries = $evidence['evidence'] ?? [];
			foreach (
				is_array($entries) ? $entries : []
				as $entry
			) {
				if (!is_array($entry)) {
					continue;
				}
				$sourceType = strtolower((string)(
					$entry['source_type'] ?? ''
				));
				if (
					str_contains($sourceType, 'official')
				) {
					$add($entry['url'] ?? null);
				}
			}
			$claims = $evidence['claims'] ?? [];
			foreach (
				is_array($claims) ? $claims : []
				as $claim
			) {
				if (
					!is_array($claim) ||
					strtolower((string)(
						$claim['strength'] ?? ''
					)) !== 'official'
				) {
					continue;
				}
				$sourceUrls =
					$claim['source_urls'] ?? [];
				foreach (
					is_array($sourceUrls)
						? $sourceUrls
						: [] as $url
				) {
					$add($url);
				}
			}
		}

		$sources = $company['research_sources'] ?? null;
		if (is_string($sources)) {
			$decoded = json_decode($sources, true);
			$sources = is_array($decoded) ? $decoded : [];
		}
		if (is_array($sources)) {
			foreach ($sources as $source) {
				$add(
					is_array($source)
						? ($source['url'] ?? null)
						: $source
				);
			}
		}

		return array_slice($urls, 0, 20);
	}

	/**
	 * Classify a failure into an understandable,
	 * secret-free reason plus retryability.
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
				'Contact discovery took too long and ' .
				'timed out. It will be retried ' .
				'automatically.';
			return [
				$message,
				SalesResearchDiagnostics::forReason(
					'contact_discovery_timeout',
					$message,
					[
						'timeout_seconds' =>
							self::CONTACT_TIMEOUT_SECONDS,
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
			$message = $retryable
				? 'The contact discovery provider was ' .
					'unavailable. It will be retried ' .
					'automatically.'
				: 'The contact discovery provider ' .
					'returned an error.';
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
				'The company data is not valid for ' .
				'contact discovery.';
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
		// failures are transient: retrying discovery is
		// safe because persistence is fenced and
		// deduplicated per claim.
		$message =
			'The contact discovery provider was ' .
			'unavailable. It will be retried ' .
			'automatically.';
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
			'no_contacts_found' => 0,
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
			$jobId = (int)$job[
				'sales_contact_discovery_job_id'
			];
			$companyId = (int)$job['sales_company_id'];

			try {
				$claimedCompany =
					$this->jobs->claimCompany(
						$jobId,
						$token
					);
				if ($claimedCompany === null) {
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
						'company_busy',
						'Another research or contact ' .
						'stage is already running for ' .
						'this company.'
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
				// Re-read after the claim so identity
				// corrections and research evidence
				// saved since enqueue are the ones sent
				// to the agent.
				$company = $this->companies->findById(
					$companyId
				);
				if ($company === null) {
					throw new \InvalidArgumentException(
						'Sales company not found.'
					);
				}

				$result = $this->client
					->findCompanyContacts(
						$company,
						self::CONTACT_TIMEOUT_SECONDS,
						self::evidenceUrls($company),
						AiSalesAgentClient::ASYNC_CONTACT_PROFILE
					);

				$contacts = $result['contacts'] ?? null;
				if (!is_array($contacts)) {
					throw new \RuntimeException(
						'Invalid contact discovery ' .
						'response.'
					);
				}
				$contacts = array_values($contacts);

				$outcome = strtoupper(trim((string)(
					$result['outcome'] ?? ''
				)));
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
					// Older agents send no outcome.
					$outcome = $contacts !== []
						? 'COMPLETED'
						: 'NO_CONTACTS_FOUND';
				}
				if (
					$outcome === 'COMPLETED' &&
					$contacts === []
				) {
					$outcome = 'NO_CONTACTS_FOUND';
				}
				if (
					$outcome !== 'COMPLETED' &&
					$contacts !== []
				) {
					// Contacts were returned and will
					// be persisted; that is a completed
					// discovery whatever the label.
					$outcome = 'COMPLETED';
				}

				$diagnostics =
					SalesResearchDiagnostics::normalize(
						$result['diagnostics'] ?? null
					);

				if (
					$outcome !== 'COMPLETED' &&
					($diagnostics['retryable'] ?? null)
						=== true
				) {
					// Transient cause, not a genuine
					// verdict: do not finalize as
					// no-contacts/insufficient and do
					// not touch existing contacts.
					// recordFailure restores the
					// pre-run status, keeps these
					// diagnostics on the job and
					// schedules the next attempt (or
					// fails terminally at the cap).
					$terminal =
						(int)($job['attempts'] ?? 0) + 1 >=
						SalesContactDiscoveryJobRepository::MAX_ATTEMPTS;
					$message = $terminal
						? 'Contact discovery was ' .
							'interrupted by a temporary ' .
							'problem and could not be ' .
							'completed. Please retry.'
						: 'Contact discovery was ' .
							'interrupted by a temporary ' .
							'problem. It will be ' .
							'retried automatically.';
					$retryDiagnostics =
						SalesResearchDiagnostics::merge(
							$diagnostics,
							SalesResearchDiagnostics::forReason(
								$terminal
									? 'transient_contact_discovery_failed'
									: 'transient_contact_discovery_failure',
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

				$userId = (int)$job['user_id'];
				$finalized = $this->jobs->finalize(
					$jobId,
					$token,
					$outcome,
					$diagnostics,
					function (array $lockedCompany) use (
						$companyId,
						$contacts,
						$userId,
						$outcome,
						$diagnostics
					): array {
						$counts = $this->contactService
							->persistDiscoveredContacts(
								$companyId,
								$contacts,
								$userId,
								$diagnostics
							);
						$searchedAt =
							date('Y-m-d H:i:s');
						$this->companies
							->updateContactSearch(
								$companyId,
								[
									'contact_search_status' =>
										$outcome ===
											'COMPLETED'
											? 'COMPLETED'
											: 'NOT_FOUND',
									'contact_searched_at' =>
										$searchedAt,
									'updated_at' =>
										$searchedAt,
								]
							);
						$counts['returned'] =
							count($contacts);
						return $counts;
					}
				);

				if (!$finalized) {
					$stats['fenced']++;
					continue;
				}

				$stats['completed']++;
				if ($outcome === 'NO_CONTACTS_FOUND') {
					$stats['no_contacts_found']++;
				}
				if (
					$outcome === 'INSUFFICIENT_EVIDENCE'
				) {
					$stats['insufficient_evidence']++;
				}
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
					'AI Sales contact discovery job ' .
					$jobId . ' failed [' .
					get_class($error) . ']'
				);
			}
		}

		return $stats;
	}
}
