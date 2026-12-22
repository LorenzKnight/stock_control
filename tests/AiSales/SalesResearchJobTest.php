<?php

use App\AiSales\AiSalesAgentClient;
use App\AiSales\AiSalesAgentRequestException;
use App\AiSales\AiSalesAgentTimeoutException;
use App\AiSales\SalesCompanyRepository;
use App\AiSales\SalesCompanyService;
use App\AiSales\SalesResearchDiagnostics;
use App\AiSales\SalesResearchEndpoint;
use App\AiSales\SalesResearchJobProcessor;
use App\AiSales\SalesResearchJobRepository;
use PHPUnit\Framework\TestCase;

/**
 * Unit coverage for asynchronous research-only re-runs:
 * diagnostics sanitization, agent profile/timeout contract,
 * endpoint auth/error mapping, processor classification and
 * preservation, and diagnostics persistence. Durable queue
 * behavior (claims, fencing, retries, isolation) is covered
 * against real PostgreSQL in the integration suite.
 */
final class SalesResearchJobTest extends TestCase
{
	public function testDiagnosticsSanitizesSecretsAndBounds(): void
	{
		$diagnostics = SalesResearchDiagnostics::normalize([
			'execution_profile' => 'async_research',
			'retrieved_count' => 7,
			'accepted_evidence_count' => 2,
			'api_key' => 'sk-live-secret-value',
			'headers' => [
				'authorization' => 'Bearer abc123',
				'note' => 'token=abc123 failed',
			],
			'events' => [
				[
					'stage' => 'evidence',
					'status' => 'failed',
					'code' => 'official_website_unreachable',
					'http_status' => 503,
				],
			],
			'stages' => [
				[
					'stage' => 'evidence',
					'status' => 'partial',
					'retrieved_count' => 7,
					'rejected_count' => 5,
					'codes' => ['official_website_unreachable'],
				],
			],
		], 'insufficient_evidence');

		$this->assertNotNull($diagnostics);
		$encoded = json_encode($diagnostics);
		$this->assertStringNotContainsString(
			'sk-live-secret-value',
			$encoded
		);
		$this->assertStringNotContainsString(
			'abc123',
			$encoded
		);
		$this->assertArrayNotHasKey(
			'api_key',
			$diagnostics
		);
		$this->assertSame(
			'async_research',
			$diagnostics['execution_profile']
		);
		$this->assertSame(
			7,
			$diagnostics['retrieved_count']
		);
		$this->assertSame(
			'official_website_unreachable',
			$diagnostics['stages'][0]['codes'][0]
		);

		// Understandable reasons: outcome first, then the
		// failed diagnostic event with a human message.
		$this->assertSame(
			'insufficient_evidence',
			$diagnostics['reasons'][0]['code']
		);
		$this->assertStringContainsString(
			'Not enough verified evidence',
			$diagnostics['reasons'][0]['message']
		);
		$this->assertSame(
			'official_website_unreachable',
			$diagnostics['reasons'][1]['code']
		);
		$this->assertStringContainsString(
			'could not be reached',
			$diagnostics['reasons'][1]['message']
		);
	}

	public function testDiagnosticsHumanizesUnknownEventCodes(): void
	{
		$diagnostics = SalesResearchDiagnostics::normalize([
			'events' => [
				[
					'stage' => 'robots',
					'status' => 'rejected',
					'code' => 'robots_disallowed_path',
				],
				[
					'stage' => 'ai',
					'status' => 'skipped',
					'code' => 'insufficient_evidence',
				],
			],
		], 'insufficient_evidence');

		$codes = array_column(
			$diagnostics['reasons'],
			'code'
		);
		$this->assertContains(
			'robots_disallowed_path',
			$codes
		);
		$messages = array_column(
			$diagnostics['reasons'],
			'message',
			'code'
		);
		$this->assertStringContainsString(
			'Robots disallowed path',
			$messages['robots_disallowed_path']
		);
	}

	public function testDiagnosticsMergeKeepsAgentAndWorkerReasons(): void
	{
		$merged = SalesResearchDiagnostics::merge(
			[
				'retrieved_count' => 3,
				'reasons' => [
					[
						'code' => 'no_official_website',
						'message' => 'No official site.',
					],
				],
			],
			SalesResearchDiagnostics::forReason(
				'provider_unavailable',
				null,
				['http_status' => 502]
			)
		);

		$this->assertSame(3, $merged['retrieved_count']);
		$this->assertSame(502, $merged['http_status']);
		$this->assertSame(
			[
				'provider_unavailable',
				'no_official_website',
			],
			array_column($merged['reasons'], 'code')
		);
		$this->assertNull(
			SalesResearchDiagnostics::normalize(null)
		);
		$this->assertNull(
			SalesResearchDiagnostics::normalize([])
		);
	}

	public function testDiagnosticsRetryableClassification(): void
	{
		// Explicit boolean is authoritative both ways,
		// even against contradictory event codes.
		$this->assertTrue(
			SalesResearchDiagnostics::isRetryable([
				'retryable' => true,
				'accepted_evidence_count' => 4,
				'events' => [
					[
						'stage' => 'evidence_validation',
						'status' => 'rejected',
						'code' => 'analysis_rejected',
					],
				],
			])
		);
		$this->assertFalse(
			SalesResearchDiagnostics::isRetryable([
				'retryable' => false,
				'accepted_evidence_count' => 0,
				'events' => [
					[
						'stage' => 'budget',
						'status' => 'timeout',
						'code' => 'total_budget_exhausted',
					],
				],
			]),
			'Genuine/permanent verdicts are never retried.'
		);

		// failure_class/failure_code are preserved and the
		// class alone decides when retryable is absent.
		$classified = SalesResearchDiagnostics::normalize([
			'failure_class' => 'transient',
			'failure_code' => 'official_retrieval_timeout',
			'code' => 'official_retrieval_timeout',
		]);
		$this->assertSame(
			'transient',
			$classified['failure_class']
		);
		$this->assertTrue(
			SalesResearchDiagnostics::isRetryable(
				$classified
			)
		);
		$this->assertFalse(
			SalesResearchDiagnostics::isRetryable([
				'failure_class' => 'permanent',
				'failure_code' => 'robots_disallowed',
			])
		);
		$this->assertFalse(
			SalesResearchDiagnostics::isRetryable([
				'failure_class' =>
					'genuine_insufficient_evidence',
				'failure_code' => 'insufficient_evidence',
			])
		);
		$invalidClass =
			SalesResearchDiagnostics::normalize([
				'failure_class' => 'sometimes',
				'failure_code' => 'Not A Code!',
				'retrieved_count' => 1,
			]);
		$this->assertArrayNotHasKey(
			'failure_class',
			$invalidClass
		);
		$this->assertArrayNotHasKey(
			'failure_code',
			$invalidClass
		);

		// Non-boolean values are dropped, never coerced:
		// the string "false" must not read as retryable.
		$normalized = SalesResearchDiagnostics::normalize([
			'retryable' => 'false',
			'retrieved_count' => 1,
		]);
		$this->assertArrayNotHasKey(
			'retryable',
			$normalized
		);
		$this->assertFalse(
			SalesResearchDiagnostics::isRetryable([
				'retryable' => 'true',
			])
		);

		// Older agents without the field: unambiguous
		// timeout/budget exhaustion activates a retry.
		foreach (
			[
				'research_timeout',
				'total_timeout',
				'evidence_budget_exhausted',
				'total_budget_exhausted',
			] as $code
		) {
			$this->assertTrue(
				SalesResearchDiagnostics::isRetryable([
					'accepted_evidence_count' => 2,
					'events' => [
						[
							'stage' => 'budget',
							'status' => 'timeout',
							'code' => $code,
						],
					],
				]),
				$code
			);
		}

		// Transient source failures retry only when no
		// evidence was accepted at all.
		$this->assertTrue(
			SalesResearchDiagnostics::isRetryable([
				'accepted_evidence_count' => 0,
				'events' => [
					[
						'stage' => 'http',
						'status' => 'timeout',
						'code' =>
							'official_retrieval_timeout',
					],
					[
						'stage' => 'http',
						'status' => 'failed',
						'code' => 'http_503',
					],
				],
			])
		);
		$this->assertFalse(
			SalesResearchDiagnostics::isRetryable([
				'accepted_evidence_count' => 3,
				'events' => [
					[
						'stage' => 'evidence_validation',
						'status' => 'failed',
						'code' => 'external_search_failed',
					],
					[
						'stage' => 'evidence_validation',
						'status' => 'rejected',
						'code' => 'analysis_rejected',
					],
				],
			]),
			'A genuine verdict from accepted evidence ' .
			'is not retried for one failed source.'
		);

		// Genuine/permanent causes never retry.
		foreach (
			[
				'no_accepted_evidence',
				'no_official_website',
				'robots_disallowed',
				'non_public_address',
				'unsupported_content_type',
				'analysis_rejected',
				'http_404',
			] as $code
		) {
			$this->assertFalse(
				SalesResearchDiagnostics::isRetryable([
					'accepted_evidence_count' => 0,
					'events' => [
						[
							'stage' => 'evidence_validation',
							'status' => 'rejected',
							'code' => $code,
						],
					],
				]),
				$code
			);
		}
		$this->assertFalse(
			SalesResearchDiagnostics::isRetryable(null)
		);
		$this->assertFalse(
			SalesResearchDiagnostics::isRetryable([])
		);
	}

	public function testClientPayloadAndTimeoutPerProfile(): void
	{
		$client = new AiSalesAgentClient(
			'https://agent.example.com',
			'test-token'
		);
		$payloadMethod = new ReflectionMethod(
			$client,
			'researchPayload'
		);
		$payloadMethod->setAccessible(true);
		$company = [
			'company_name' => 'Rodasi',
			'manually_verified_fields' => '["city"]',
		];

		$sync = $payloadMethod->invoke(
			$client,
			$company,
			'Rodasi',
			null
		);
		$this->assertArrayNotHasKey(
			'execution_profile',
			$sync,
			'Initial workflow must not send a profile.'
		);

		$async = $payloadMethod->invoke(
			$client,
			$company,
			'Rodasi',
			AiSalesAgentClient::ASYNC_RESEARCH_PROFILE
		);
		$this->assertSame(
			'async_research',
			$async['execution_profile']
		);
		$this->assertSame(
			['city'],
			$async['manually_verified_fields']
		);

		$timeoutMethod = new ReflectionMethod(
			$client,
			'researchTimeout'
		);
		$timeoutMethod->setAccessible(true);
		$this->assertSame(
			32,
			$timeoutMethod->invoke($client, null, null)
		);
		$this->assertSame(
			32,
			$timeoutMethod->invoke($client, 500, null),
			'Sync cap holds even if a caller asks for more.'
		);
		$this->assertSame(
			100,
			$timeoutMethod->invoke(
				$client,
				null,
				'async_research'
			)
		);
		$this->assertSame(
			100,
			$timeoutMethod->invoke(
				$client,
				500,
				'async_research'
			)
		);
		$this->assertSame(
			10,
			$timeoutMethod->invoke(
				$client,
				10,
				'async_research'
			)
		);
	}

	public function testClientRejectsUnknownExecutionProfile(): void
	{
		$client = new AiSalesAgentClient(
			'https://agent.example.com',
			'test-token'
		);
		$this->expectException(
			InvalidArgumentException::class
		);
		$client->researchCompany(
			['company_name' => 'Rodasi'],
			100,
			'turbo'
		);
	}

	public function testClientPreservesStructuredDiagnostics(): void
	{
		$client = new AiSalesAgentClient(
			'https://agent.example.com',
			'test-token'
		);
		$method = new ReflectionMethod(
			$client,
			'validateResearchResponse'
		);
		$method->setAccessible(true);

		$result = $method->invoke($client, [
			'outcome' => 'INSUFFICIENT_EVIDENCE',
			'summary' => null,
			'diagnostics' => [
				'execution_profile' => 'async_research',
				'total_budget_seconds' => 90.0,
				'elapsed_ms' => 45123.0,
				'retrieved_count' => 9,
				'accepted_evidence_count' => 0,
				'rejected_count' => 9,
				'stages' => [
					[
						'stage' => 'evidence',
						'status' => 'partial',
						'duration_ms' => 44000.0,
						'event_count' => 4,
						'retrieved_count' => 9,
						'rejected_count' => 9,
						'codes' => ['no_accepted_evidence'],
					],
				],
				'events' => [
					[
						'stage' => 'evidence_validation',
						'status' => 'rejected',
						'code' => 'no_accepted_evidence',
						'count' => 9,
					],
				],
			],
		]);

		$diagnostics = $result['diagnostics'];
		$this->assertSame(
			'async_research',
			$diagnostics['execution_profile']
		);
		$this->assertSame(
			90.0,
			$diagnostics['total_budget_seconds']
		);
		$this->assertSame(
			'evidence',
			$diagnostics['stages'][0]['stage']
		);
		$this->assertSame(
			'insufficient_evidence',
			$diagnostics['reasons'][0]['code']
		);
		$this->assertContains(
			'no_accepted_evidence',
			array_column($diagnostics['reasons'], 'code')
		);

		// Synchronous compatibility: the explicit retry
		// classification is preserved verbatim in the
		// diagnostics; the sync outcome itself is unchanged
		// (only the async job processor acts on it).
		$transient = $method->invoke($client, [
			'outcome' => 'INSUFFICIENT_EVIDENCE',
			'summary' => null,
			// Top-level mirror of the classification; the
			// diagnostics object below omits failure_class
			// so the fold-in is exercised.
			'retryable' => true,
			'failure_class' => 'transient',
			'failure_code' => 'official_retrieval_timeout',
			'diagnostics' => [
				'retryable' => true,
				'accepted_evidence_count' => 0,
				'events' => [
					[
						'stage' => 'http',
						'status' => 'timeout',
						'code' =>
							'official_retrieval_timeout',
					],
				],
			],
		]);
		$this->assertSame(
			'INSUFFICIENT_EVIDENCE',
			$transient['outcome']
		);
		$this->assertTrue(
			$transient['diagnostics']['retryable']
		);
		$this->assertSame(
			'transient',
			$transient['diagnostics']['failure_class']
		);
		$this->assertSame(
			'official_retrieval_timeout',
			$transient['diagnostics']['failure_code']
		);

		// Legacy completed response without diagnostics
		// stays null.
		$legacy = $method->invoke($client, [
			'outcome' => 'COMPLETED',
			'summary' => 'Summary.',
		]);
		$this->assertNull($legacy['diagnostics']);

		// Insufficient without diagnostics still explains
		// itself.
		$bare = $method->invoke($client, [
			'outcome' => 'INSUFFICIENT_EVIDENCE',
			'summary' => null,
		]);
		$this->assertSame(
			'insufficient_evidence',
			$bare['diagnostics']['reasons'][0]['code']
		);
	}

	public function testRequestExceptionRetryabilityAndDiagnostics(): void
	{
		$retryable = new AiSalesAgentRequestException(
			'AI Sales Agent returned HTTP 502.',
			502,
			['reasons' => ['provider_unavailable']]
		);
		$this->assertTrue($retryable->isRetryable());
		$this->assertSame(
			'provider_unavailable',
			$retryable->diagnostics()['reasons'][0]['code']
		);

		$definitive = new AiSalesAgentRequestException(
			'AI Sales Agent returned HTTP 422.',
			422
		);
		$this->assertFalse($definitive->isRetryable());

		// An explicit boolean diagnostics.retryable from
		// the agent is authoritative over the HTTP class.
		$explicitTransient =
			new AiSalesAgentRequestException(
				'AI Sales Agent returned HTTP 422.',
				422,
				['retryable' => true]
			);
		$this->assertTrue(
			$explicitTransient->isRetryable()
		);
		$explicitPermanent =
			new AiSalesAgentRequestException(
				'AI Sales Agent returned HTTP 502.',
				502,
				['retryable' => false]
			);
		$this->assertFalse(
			$explicitPermanent->isRetryable()
		);
		$this->assertInstanceOf(
			RuntimeException::class,
			$definitive
		);
	}

	public function testEndpointAuthorizeAndStatusMapping(): void
	{
		$this->assertSame(
			7,
			SalesResearchEndpoint::authorize(
				fn() => ['user_id' => 7],
				fn($id, $permission) =>
					$permission === 'root_access'
			)
		);
		$this->assertSame(
			401,
			SalesResearchEndpoint::statusFor(
				new Exception('Unauthorized access.')
			)
		);
		$this->assertSame(
			403,
			SalesResearchEndpoint::statusFor(
				new Exception('Permission denied.')
			)
		);
		$this->assertSame(
			404,
			SalesResearchEndpoint::statusFor(
				new Exception('Research job not found.')
			)
		);
		$this->assertSame(
			409,
			SalesResearchEndpoint::statusFor(
				new DomainException('active', 409)
			)
		);
		$this->assertSame(
			403,
			SalesResearchEndpoint::statusFor(
				new DomainException(
					'Permission denied.',
					403
				)
			)
		);
		$this->assertSame(
			400,
			SalesResearchEndpoint::statusFor(
				new InvalidArgumentException('bad')
			)
		);
		$this->assertSame(
			500,
			SalesResearchEndpoint::statusFor(
				new RuntimeException('secret detail')
			)
		);
	}

	public function testPublicViewHidesClaimAndPayload(): void
	{
		$view = SalesResearchJobRepository::publicView([
			'sales_research_job_id' => 5,
			'sales_company_id' => 78,
			'user_id' => 7,
			'status' => 'FAILED',
			'outcome' => null,
			'attempts' => 3,
			'diagnostics' => [
				'reasons' => ['research_timeout'],
				'token' => 'must-not-leak',
			],
			'claim_token' => 'must-not-leak',
			'request_payload' => ['x' => 1],
			'last_error' => 'Bearer must-not-leak failed',
			'created_at' => '2026-12-22 07:00:00',
			'updated_at' => '2026-12-22 07:05:00',
			'completed_at' => '2026-12-22 07:05:00',
		]);

		$this->assertArrayNotHasKey('claim_token', $view);
		$this->assertArrayNotHasKey(
			'request_payload',
			$view
		);
		$this->assertStringNotContainsString(
			'must-not-leak',
			json_encode($view)
		);
		$this->assertSame(
			'research_timeout',
			$view['diagnostics']['reasons'][0]['code']
		);
	}

	public function testStatusDataEmptyCompanyLookupAndExplicitJob404(): void
	{
		// Authorized company-level lookup with no job
		// for this user yet: explicit empty view with
		// exactly the publicView shape, not an error.
		$empty = SalesResearchEndpoint::statusData(
			null,
			false,
			78,
			7
		);
		$this->assertFalse($empty['has_job']);
		$this->assertNull($empty['job_id']);
		$this->assertSame(78, $empty['sales_company_id']);
		$this->assertSame(7, $empty['user_id']);
		$this->assertNull($empty['status']);
		$this->assertNull($empty['outcome']);
		$this->assertTrue($empty['research_only']);
		$this->assertSame(0, $empty['attempts']);
		$this->assertNull($empty['diagnostics']);
		$this->assertNull($empty['created_at']);
		$this->assertNull($empty['updated_at']);
		$this->assertNull($empty['completed_at']);

		$jobView = SalesResearchEndpoint::statusData(
			$this->jobRow([
				'status' => 'COMPLETED',
				'outcome' => 'COMPLETED',
			]),
			true,
			78,
			7
		);
		$this->assertTrue($jobView['has_job']);
		$this->assertSame(5, $jobView['job_id']);
		$this->assertSame(
			array_keys($jobView),
			array_keys($empty)
		);

		// Explicit job_id that does not resolve for
		// this user (missing or another account's):
		// 404, indistinguishable either way.
		try {
			SalesResearchEndpoint::statusData(
				null,
				true,
				78,
				7
			);
			$this->fail(
				'Explicit missing job must throw.'
			);
		} catch (Exception $error) {
			$this->assertSame(
				'Research job not found.',
				$error->getMessage()
			);
			$this->assertSame(
				404,
				SalesResearchEndpoint::statusFor($error)
			);
		}
		$this->assertSame(
			404,
			SalesResearchEndpoint::statusFor(
				new Exception(
					'Sales company not found.'
				)
			)
		);
	}

	private function processorWithMocks(
		$jobs,
		$companies,
		$service,
		$client,
		?array &$audit = null
	): SalesResearchJobProcessor {
		return new SalesResearchJobProcessor(
			$jobs,
			$companies,
			$service,
			$client,
			function (...$args) use (&$audit) {
				$audit[] = $args;
			}
		);
	}

	private function jobRow(array $overrides = []): array
	{
		return array_merge([
			'sales_research_job_id' => 5,
			'sales_company_id' => 78,
			'user_id' => 7,
			'status' => 'PROCESSING',
			'attempts' => 0,
			'diagnostics' => null,
		], $overrides);
	}

	public function testProcessorCompletesInsufficientWithoutDownstream(): void
	{
		$jobs = $this->createMock(
			SalesResearchJobRepository::class
		);
		$jobs->method('recoverAbandoned')->willReturn(0);
		$jobs->method('claimNext')
			->willReturnOnConsecutiveCalls(
				$this->jobRow(),
				null
			);
		$jobs->method('claimCompany')
			->willReturn(['sales_company_id' => 78]);
		$jobs->expects($this->once())
			->method('finalize')
			->with(
				5,
				$this->isType('string'),
				'INSUFFICIENT_EVIDENCE',
				$this->callback(
					fn($diagnostics) =>
						$diagnostics['reasons'][0]['code'] ===
						'insufficient_evidence'
				),
				$this->callback(
					function ($persist) {
						$persist([
							'sales_company_id' => 78,
						]);
						return true;
					}
				)
			)
			->willReturn(true);
		$jobs->expects($this->never())
			->method('recordFailure');

		$companies = $this->createMock(
			SalesCompanyRepository::class
		);
		$companies->method('findById')->willReturn([
			'sales_company_id' => 78,
			'company_name' => 'Onelux',
		]);

		$service = $this->createMock(
			SalesCompanyService::class
		);
		$service->expects($this->once())
			->method('completeResearch');
		// No downstream stage may be started.
		$service->expects($this->never())
			->method('markQualifying');
		$service->expects($this->never())
			->method('completeQualification');
		$service->expects($this->never())
			->method('markContactSearching');

		$client = $this->createMock(
			AiSalesAgentClient::class
		);
		$client->expects($this->once())
			->method('researchCompany')
			->with(
				$this->isType('array'),
				100,
				'async_research'
			)
			->willReturn([
				'outcome' => 'INSUFFICIENT_EVIDENCE',
				'summary' => null,
				'diagnostics' => null,
			]);
		$client->expects($this->never())
			->method('qualifyCompany');
		$client->expects($this->never())
			->method('findCompanyContacts');

		$audit = [];
		$stats = $this->processorWithMocks(
			$jobs,
			$companies,
			$service,
			$client,
			$audit
		)->process(5);

		$this->assertSame(1, $stats['completed']);
		$this->assertSame(
			1,
			$stats['insufficient_evidence']
		);
		$this->assertSame(0, $stats['failed']);
		$this->assertCount(1, $audit);
	}

	public function testProcessorRetriesTransientInsufficient(): void
	{
		$jobs = $this->createMock(
			SalesResearchJobRepository::class
		);
		$jobs->method('recoverAbandoned')->willReturn(0);
		$jobs->method('claimNext')
			->willReturnOnConsecutiveCalls(
				$this->jobRow(),
				null
			);
		$jobs->method('claimCompany')
			->willReturn(['sales_company_id' => 78]);
		$jobs->expects($this->never())->method('finalize');
		$jobs->expects($this->once())
			->method('recordFailure')
			->with(
				5,
				$this->isType('string'),
				$this->stringContains('temporary problem'),
				$this->callback(
					fn($diagnostics) =>
						($diagnostics['retryable'] ?? null)
							=== true &&
						$diagnostics['retrieved_count']
							=== 9 &&
						$diagnostics['reasons'][0]['code']
							=== 'transient_research_failure' &&
						in_array(
							'official_retrieval_timeout',
							array_column(
								$diagnostics['reasons'],
								'code'
							),
							true
						)
				),
				false
			)
			->willReturn(
				$this->jobRow([
					'status' => 'PENDING',
					'attempts' => 1,
				])
			);

		$companies = $this->createMock(
			SalesCompanyRepository::class
		);
		$companies->method('findById')->willReturn([
			'sales_company_id' => 78,
			'company_name' => 'Rodasi',
		]);
		$service = $this->createMock(
			SalesCompanyService::class
		);
		// The company is not finalized as insufficient and
		// no downstream stage is started.
		$service->expects($this->never())
			->method('completeResearch');
		$service->expects($this->never())
			->method('markQualifying');
		$service->expects($this->never())
			->method('markContactSearching');

		$client = $this->createMock(
			AiSalesAgentClient::class
		);
		$client->method('researchCompany')->willReturn([
			'outcome' => 'INSUFFICIENT_EVIDENCE',
			'summary' => null,
			'diagnostics' => [
				'retryable' => true,
				'retrieved_count' => 9,
				'accepted_evidence_count' => 0,
				'events' => [
					[
						'stage' => 'http',
						'status' => 'timeout',
						'code' =>
							'official_retrieval_timeout',
					],
				],
			],
		]);

		$audit = [];
		$stats = $this->processorWithMocks(
			$jobs,
			$companies,
			$service,
			$client,
			$audit
		)->process(5);

		$this->assertSame(1, $stats['retried']);
		$this->assertSame(0, $stats['completed']);
		$this->assertSame(
			0,
			$stats['insufficient_evidence']
		);
		$this->assertSame(0, $stats['failed']);
		$this->assertCount(0, $audit);
	}

	public function testProcessorTransientInsufficientTerminalAtCap(): void
	{
		$jobs = $this->createMock(
			SalesResearchJobRepository::class
		);
		$jobs->method('recoverAbandoned')->willReturn(0);
		$jobs->method('claimNext')
			->willReturnOnConsecutiveCalls(
				$this->jobRow(['attempts' => 2]),
				null
			);
		$jobs->method('claimCompany')
			->willReturn(['sales_company_id' => 78]);
		$jobs->expects($this->never())->method('finalize');
		$jobs->expects($this->once())
			->method('recordFailure')
			->with(
				5,
				$this->isType('string'),
				$this->stringContains(
					'could not be completed'
				),
				$this->callback(
					fn($diagnostics) =>
						$diagnostics['reasons'][0]['code']
							=== 'transient_research_failed' &&
						($diagnostics['retryable'] ?? null)
							=== true
				),
				false
			)
			->willReturn(
				$this->jobRow([
					'status' => 'FAILED',
					'attempts' => 3,
				])
			);

		$companies = $this->createMock(
			SalesCompanyRepository::class
		);
		$companies->method('findById')->willReturn([
			'sales_company_id' => 78,
			'company_name' => 'Rodasi',
		]);
		$service = $this->createMock(
			SalesCompanyService::class
		);
		$service->expects($this->never())
			->method('completeResearch');
		$client = $this->createMock(
			AiSalesAgentClient::class
		);
		$client->method('researchCompany')->willReturn([
			'outcome' => 'INSUFFICIENT_EVIDENCE',
			'summary' => null,
			'diagnostics' => [
				'retryable' => true,
				'failure_class' => 'transient',
				'failure_code' => 'research_timeout',
			],
		]);

		$stats = $this->processorWithMocks(
			$jobs,
			$companies,
			$service,
			$client
		)->process(5);

		$this->assertSame(1, $stats['failed']);
		$this->assertSame(0, $stats['retried']);
		$this->assertSame(0, $stats['completed']);
	}

	public function testProcessorGenuineInsufficientNotRetried(): void
	{
		$jobs = $this->createMock(
			SalesResearchJobRepository::class
		);
		$jobs->method('recoverAbandoned')->willReturn(0);
		$jobs->method('claimNext')
			->willReturnOnConsecutiveCalls(
				$this->jobRow(),
				null
			);
		$jobs->method('claimCompany')
			->willReturn(['sales_company_id' => 78]);
		$jobs->expects($this->never())
			->method('recordFailure');
		$jobs->expects($this->once())
			->method('finalize')
			->with(
				5,
				$this->isType('string'),
				'INSUFFICIENT_EVIDENCE',
				$this->callback(
					fn($diagnostics) =>
						($diagnostics['retryable'] ?? null)
							=== false
				),
				$this->callback(
					function ($persist) {
						$persist([
							'sales_company_id' => 78,
						]);
						return true;
					}
				)
			)
			->willReturn(true);

		$companies = $this->createMock(
			SalesCompanyRepository::class
		);
		$companies->method('findById')->willReturn([
			'sales_company_id' => 78,
			'company_name' => 'Onelux',
		]);
		$service = $this->createMock(
			SalesCompanyService::class
		);
		$service->expects($this->once())
			->method('completeResearch');

		$client = $this->createMock(
			AiSalesAgentClient::class
		);
		// Even with a timeout event present, the agent's
		// explicit genuine classification wins.
		$client->method('researchCompany')->willReturn([
			'outcome' => 'INSUFFICIENT_EVIDENCE',
			'summary' => null,
			'diagnostics' => [
				'retryable' => false,
				'accepted_evidence_count' => 3,
				'events' => [
					[
						'stage' => 'budget',
						'status' => 'timeout',
						'code' => 'total_budget_exhausted',
					],
				],
			],
		]);

		$stats = $this->processorWithMocks(
			$jobs,
			$companies,
			$service,
			$client
		)->process(5);

		$this->assertSame(1, $stats['completed']);
		$this->assertSame(
			1,
			$stats['insufficient_evidence']
		);
		$this->assertSame(0, $stats['retried']);
	}

	public function testProcessorDefersBusyCompanyWithoutAttempt(): void
	{
		$jobs = $this->createMock(
			SalesResearchJobRepository::class
		);
		$jobs->method('recoverAbandoned')->willReturn(0);
		$jobs->method('claimNext')
			->willReturnOnConsecutiveCalls(
				$this->jobRow(),
				null
			);
		$jobs->method('claimCompany')
			->willThrowException(
				new DomainException('busy', 409)
			);
		$jobs->expects($this->once())
			->method('defer')
			->with(
				5,
				$this->isType('string'),
				$this->callback(
					fn($diagnostics) =>
						$diagnostics['reasons'][0]['code'] ===
						'company_busy'
				)
			)
			->willReturn(
				$this->jobRow(['status' => 'PENDING'])
			);
		$jobs->expects($this->never())
			->method('recordFailure');

		$client = $this->createMock(
			AiSalesAgentClient::class
		);
		$client->expects($this->never())
			->method('researchCompany');

		$stats = $this->processorWithMocks(
			$jobs,
			$this->createMock(
				SalesCompanyRepository::class
			),
			$this->createMock(SalesCompanyService::class),
			$client
		)->process(5);

		$this->assertSame(1, $stats['deferred']);
		$this->assertSame(0, $stats['retried']);
	}

	public function testProcessorTimeoutRetriesWithDiagnostics(): void
	{
		$jobs = $this->createMock(
			SalesResearchJobRepository::class
		);
		$jobs->method('recoverAbandoned')->willReturn(0);
		$jobs->method('claimNext')
			->willReturnOnConsecutiveCalls(
				$this->jobRow(),
				null
			);
		$jobs->method('claimCompany')
			->willReturn(['sales_company_id' => 78]);
		$jobs->expects($this->once())
			->method('recordFailure')
			->with(
				5,
				$this->isType('string'),
				$this->stringContains('timed out'),
				$this->callback(
					fn($diagnostics) =>
						$diagnostics['reasons'][0]['code'] ===
							'research_timeout' &&
						$diagnostics['timeout_seconds'] ===
							100
				),
				false
			)
			->willReturn(
				$this->jobRow([
					'status' => 'PENDING',
					'attempts' => 1,
				])
			);

		$companies = $this->createMock(
			SalesCompanyRepository::class
		);
		$companies->method('findById')->willReturn([
			'sales_company_id' => 78,
			'company_name' => 'Onelux',
		]);
		$client = $this->createMock(
			AiSalesAgentClient::class
		);
		$client->method('researchCompany')
			->willThrowException(
				new AiSalesAgentTimeoutException(
					'timed out after 100s'
				)
			);

		$stats = $this->processorWithMocks(
			$jobs,
			$companies,
			$this->createMock(SalesCompanyService::class),
			$client
		)->process(5);

		$this->assertSame(1, $stats['retried']);
		$this->assertSame(0, $stats['completed']);
	}

	public function testProcessorDefinitiveHttpFailure(): void
	{
		$jobs = $this->createMock(
			SalesResearchJobRepository::class
		);
		$jobs->method('recoverAbandoned')->willReturn(0);
		$jobs->method('claimNext')
			->willReturnOnConsecutiveCalls(
				$this->jobRow(),
				null
			);
		$jobs->method('claimCompany')
			->willReturn(['sales_company_id' => 78]);
		$jobs->expects($this->once())
			->method('recordFailure')
			->with(
				5,
				$this->isType('string'),
				$this->isType('string'),
				$this->callback(
					fn($diagnostics) =>
						$diagnostics['http_status'] === 422
				),
				true
			)
			->willReturn(
				$this->jobRow(['status' => 'FAILED'])
			);

		$companies = $this->createMock(
			SalesCompanyRepository::class
		);
		$companies->method('findById')->willReturn([
			'sales_company_id' => 78,
			'company_name' => 'Onelux',
		]);
		$client = $this->createMock(
			AiSalesAgentClient::class
		);
		$client->method('researchCompany')
			->willThrowException(
				new AiSalesAgentRequestException(
					'AI Sales Agent returned HTTP 422.',
					422
				)
			);

		$stats = $this->processorWithMocks(
			$jobs,
			$companies,
			$this->createMock(SalesCompanyService::class),
			$client
		)->process(5);

		$this->assertSame(1, $stats['failed']);
	}

	public function testCompleteResearchPersistsDiagnostics(): void
	{
		$captured = null;
		$repository = $this->createMock(
			SalesCompanyRepository::class
		);
		$repository->method('updateResearch')
			->willReturnCallback(
				function ($id, $data) use (&$captured) {
					$captured = $data;
				}
			);
		$service = new SalesCompanyService($repository);

		$service->completeResearch(
			78,
			[
				'research_evidence' => json_encode([
					'claims' => [],
					'unknowns' => [],
					'evidence' => [],
					'identity_fields' => [],
				]),
				'manually_verified_fields' => '[]',
			],
			[
				'outcome' => 'COMPLETED',
				'summary' => 'Summary.',
				'claims' => [],
				'unknowns' => [],
				'evidence' => [],
				'sources' => [],
				'diagnostics' => [
					'execution_profile' =>
						'async_research',
					'retrieved_count' => 4,
				],
			]
		);
		$evidence = json_decode(
			$captured['research_evidence'],
			true
		);
		$this->assertSame(
			'async_research',
			$evidence['diagnostics']['execution_profile']
		);
		$this->assertSame(
			4,
			$evidence['diagnostics']['retrieved_count']
		);

		$service->completeResearch(
			78,
			[
				'research_evidence' => json_encode([
					'claims' => [
						[
							'field' => 'verified_name',
							'text' => 'Onelux',
							'status' => 'verified',
						],
					],
					'unknowns' => [],
					'evidence' => [],
					'identity_fields' => [
						[
							'field' => 'verified_name',
							'value' => 'Onelux',
							'state' => 'verified',
							'strength' => 'official',
							'source_indexes' => [],
							'source_urls' => [],
						],
					],
				]),
				'manually_verified_fields' => '[]',
				'research_model' => 'model-1',
			],
			[
				'outcome' => 'INSUFFICIENT_EVIDENCE',
				'summary' => null,
				'claims' => [],
				'unknowns' => ['Legal identity'],
				'evidence' => [],
				'sources' => [],
				'diagnostics' => [
					'events' => [
						[
							'stage' => 'evidence',
							'status' => 'failed',
							'code' =>
								'official_website_unreachable',
						],
					],
				],
			]
		);
		$evidence = json_decode(
			$captured['research_evidence'],
			true
		);
		// Previous verified claims stay at the top level;
		// the attempt diagnostics sit in latest_attempt.
		$this->assertSame(
			'Onelux',
			$evidence['claims'][0]['text']
		);
		$reasons = $evidence['latest_attempt']
			['diagnostics']['reasons'];
		$this->assertSame(
			'insufficient_evidence',
			$reasons[0]['code']
		);
		$this->assertContains(
			'official_website_unreachable',
			array_column($reasons, 'code')
		);
	}
}
