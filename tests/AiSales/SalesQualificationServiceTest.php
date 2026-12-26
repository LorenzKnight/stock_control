<?php

use App\AiSales\SalesCompanyRepository;
use App\AiSales\SalesContactRepository;
use App\AiSales\SalesQualificationService;
use PHPUnit\Framework\TestCase;


final class SalesQualificationServiceTest extends TestCase
{
	private function company(array $overrides = []): array
	{
		return $overrides + [
			'sales_company_id' => 7,
			'company_name' => 'EPS',
			'verified_name' => 'EPS Logistics',
			'website' => 'https://eps.com.do',
			'domain' => 'eps.com.do',
			'country' => 'Dominican Republic',
			'country_code' => 'DO',
			'city' => 'Santo Domingo',
			'industry' => 'Logistics',
			'business_activity' => 'Courier and warehousing',
			'identity_source' => 'VERIFIED',
			'research_status' => 'COMPLETED',
			'research_evidence' => '{"claims":["a"],"unknowns":[]}',
			'researched_at' => '2026-12-20 09:00:00',
			'qualification_status' => 'PENDING',
			'qualification_score' => null,
			'qualification_level' => null,
			'qualification_reason' => null,
			'qualified_at' => null,
		];
	}

	private function contact(array $overrides = []): array
	{
		return $overrides + [
			'sales_contact_id' => 11,
			'sales_company_id' => 7,
			'email' => 'ops@eps.com.do',
			'phone' => '+18095550100',
			'whatsapp' => null,
			'contact_form_url' => null,
			'contact_type' => 'GENERIC',
			'department' => 'Operations',
			'job_title' => null,
			'verification_status' => 'OFFICIAL_PUBLISHED',
			'channel_provenance' => '{"email":{"source_type":"OFFICIAL"}}',
			'confidence_score' => 90,
			'relevance_score' => 70,
			'is_primary' => true,
			'do_not_contact' => false,
			'updated_at' => '2026-12-21 09:00:00',
		];
	}

	private function scorerResult(array $overrides = []): array
	{
		$result = $overrides + [
			'model_version' => 'evidence-v1',
			'outcome' => 'COMPLETED',
			'business_fit' => 82,
			'evidence_confidence' => 76,
			'contact_readiness' => 64,
			'level' => 'HIGH',
			'reason_code' => 'STRONG_FIT',
			'flags' => [],
			'caps' => [],
		];
		if (!isset($result['contributions'])) {
			// Valid contributions: totals equal the
			// dimension scores, none above its maximum.
			$result['contributions'] = [];
			foreach ([
				'business_fit',
				'evidence_confidence',
				'contact_readiness',
			] as $dimension) {
				if ($result[$dimension] !== null) {
					$result['contributions'][] = [
						'dimension' => $dimension,
						'criterion' => 'fixture',
						'kind' => 'normal',
						'points' => $result[$dimension],
						'max_points' => 100,
					];
				}
			}
		}
		return $result;
	}

	/**
	 * Fake SQL executor: records every statement and
	 * answers from $state (companyRows/contactRows are
	 * queues, one entry per persist attempt).
	 */
	private function makeService(
		array $companyReturns,
		array $contacts,
		\stdClass $state,
		callable $scorer
	): SalesQualificationService {
		$companyRepository = $this->createMock(
			SalesCompanyRepository::class
		);
		$companyRepository->method('findById')
			->willReturnOnConsecutiveCalls(...$companyReturns);

		$contactRepository = $this->createMock(
			SalesContactRepository::class
		);
		$contactRepository->method('findByCompanyId')
			->willReturn([
				'success' => true,
				'data' => $contacts,
			]);

		$executor = function (string $sql, array $params) use ($state): array {
			$state->queries[] = [$sql, $params];
			if (
				$state->failOn !== null
				&& str_contains($sql, $state->failOn)
			) {
				throw new RuntimeException('forced failure');
			}
			if (str_contains($sql, 'FROM sales_companies')) {
				$row = array_shift($state->companyRows);
				return $row === null ? [] : [$row];
			}
			if (str_contains($sql, 'FROM sales_qualification_history')) {
				return $state->historyRows ?? [];
			}
			if (str_contains($sql, 'FROM sales_contacts')) {
				$rows = array_shift($state->contactRows);
				return $rows ?? [];
			}
			if (str_contains($sql, 'INSERT INTO sales_qualification_history')) {
				return [['sales_qualification_history_id' => 99]];
			}
			if (str_contains($sql, 'UPDATE sales_companies')) {
				return $state->updateRows;
			}
			return [];
		};

		return new SalesQualificationService(
			$companyRepository,
			$contactRepository,
			null,
			$executor,
			$scorer,
			static fn (): string => '2026-12-26 10:00:00'
		);
	}

	private function stateFor(array $company, array $contacts): \stdClass
	{
		$state = new \stdClass();
		$state->queries = [];
		$state->failOn = null;
		$state->companyRows = [$company];
		$state->contactRows = [$contacts];
		$state->updateRows = [['sales_company_id' => 7]];
		return $state;
	}

	private function sqlOf(\stdClass $state): string
	{
		return implode("\n", array_column($state->queries, 0));
	}

	public function testCompletedQualificationPersistsDimensionsAndHistory(): void
	{
		$company = $this->company();
		$contacts = [$this->contact()];
		$state = $this->stateFor($company, $contacts);
		$service = $this->makeService(
			[$company],
			$contacts,
			$state,
			fn (): array => $this->scorerResult()
		);

		$result = $service->qualify(7, 3);

		$this->assertSame(82, $result['score']);
		$this->assertSame('HIGH', $result['level']);
		$this->assertSame('COMPLETED', $result['status']);
		$this->assertSame(82, $result['business_fit']);
		$this->assertSame(76, $result['evidence_confidence']);
		$this->assertSame(64, $result['contact_readiness']);
		$this->assertFalse($result['preliminary']);
		$this->assertSame(99, $result['history_id']);
		$this->assertStringContainsString(
			'Business fit 82/100',
			$result['reason']
		);

		$sql = $this->sqlOf($state);
		$this->assertStringContainsString('BEGIN', $sql);
		$this->assertStringContainsString(
			'pg_advisory_xact_lock',
			$sql
		);
		$this->assertStringContainsString('FOR UPDATE', $sql);
		$this->assertStringContainsString(
			'INSERT INTO sales_qualification_history',
			$sql
		);
		$this->assertStringContainsString(
			'business_fit_score',
			$sql
		);
		$this->assertStringContainsString(
			'qualification_snapshot',
			$sql
		);
		$this->assertStringContainsString('COMMIT', $sql);
		// Qualification only: no lead/outreach side effects.
		$this->assertStringNotContainsString('sales_leads', $sql);
		$this->assertStringNotContainsString('sales_messages', $sql);
		$this->assertStringNotContainsString(
			'sales_conversations',
			$sql
		);

		// Advisory lock is namespaced per company.
		$this->assertSame(
			[SalesQualificationService::ADVISORY_LOCK_NAMESPACE, 7],
			$state->queries[1][1]
		);
	}

	public function testPreliminaryQualificationBeforeResearchCompleted(): void
	{
		$company = $this->company([
			'research_status' => 'INSUFFICIENT_EVIDENCE',
		]);
		$contacts = [$this->contact()];
		$state = $this->stateFor($company, $contacts);
		$service = $this->makeService(
			[$company],
			$contacts,
			$state,
			fn (): array => $this->scorerResult([
				'outcome' => 'COMPLETED',
				'business_fit' => 58,
				'level' => 'MEDIUM',
			])
		);

		$result = $service->qualify(7, 3);

		$this->assertSame('COMPLETED', $result['status']);
		$this->assertSame('COMPLETED', $result['outcome']);
		$this->assertTrue($result['preliminary']);
		$this->assertTrue($result['breakdown']['preliminary']);
		$this->assertStringContainsString(
			'Preliminary qualification',
			$result['reason']
		);
	}

	public function testInsufficientEvidencePreservesHistoricalScore(): void
	{
		$company = $this->company([
			'qualification_status' => 'COMPLETED',
			'qualification_score' => 55,
			'qualification_level' => 'MEDIUM',
			'qualification_reason' => 'Previous reason.',
			'qualified_at' => '2026-12-01 10:00:00',
		]);
		$contacts = [$this->contact()];
		$state = $this->stateFor($company, $contacts);
		$service = $this->makeService(
			[$company],
			$contacts,
			$state,
			fn (): array => $this->scorerResult([
				'outcome' => 'INSUFFICIENT_EVIDENCE',
				'business_fit' => null,
				'evidence_confidence' => 20,
				'contact_readiness' => null,
				'level' => null,
				'reason_code' => 'NO_ACTIVITY_EVIDENCE',
			])
		);

		$result = $service->qualify(7, 3);

		$this->assertSame('INSUFFICIENT', $result['status']);
		$this->assertSame(
			'INSUFFICIENT_EVIDENCE',
			$result['outcome']
		);
		$this->assertTrue($result['preserved_historical']);
		$this->assertSame(55, $result['score']);
		$this->assertSame('MEDIUM', $result['level']);
		$this->assertSame(
			'2026-12-01 10:00:00',
			$result['qualified_at']
		);

		$update = null;
		$insert = null;
		foreach ($state->queries as [$sql, $params]) {
			if (str_contains($sql, 'UPDATE sales_companies')) {
				$update = [$sql, $params];
			}
			if (str_contains($sql, 'INSERT INTO')) {
				$insert = [$sql, $params];
			}
		}
		$this->assertNotNull($update);
		// Historical columns are not touched.
		$this->assertStringNotContainsString(
			'qualification_score =',
			$update[0]
		);
		$this->assertStringNotContainsString(
			'qualification_snapshot =',
			$update[0]
		);
		$this->assertContains('INSUFFICIENT', $update[1]);
		// The attempt itself is still audited.
		$this->assertNotNull($insert);
		$this->assertContains('INSUFFICIENT_EVIDENCE', $insert[1]);
	}

	public function testSparsePreliminaryAttemptPreservesHistoricalScore(): void
	{
		// Research completed, but the scorer found only
		// limited evidence: preliminary comes from evidence
		// sufficiency, and the historical score survives.
		$company = $this->company([
			'qualification_status' => 'COMPLETED',
			'qualification_score' => 82,
			'qualification_level' => 'HIGH',
			'qualified_at' => '2026-12-01 10:00:00',
		]);
		$contacts = [$this->contact()];
		$state = $this->stateFor($company, $contacts);
		$service = $this->makeService(
			[$company],
			$contacts,
			$state,
			fn (): array => $this->scorerResult([
				'outcome' => 'INSUFFICIENT_EVIDENCE',
				'business_fit' => 18,
				'level' => null,
				'reason_code' => 'insufficient_evidence',
				'preliminary' => true,
				'flags' => [
					'insufficient_evidence',
					'limited_evidence_not_poor_fit',
					'preliminary_assessment',
				],
				'evidence_sufficiency' => [
					'has_activity_evidence' => true,
					'sufficient_for_definitive_low' => false,
					'preliminary' => true,
					'basis' => ['limited_evidence'],
				],
			])
		);

		$result = $service->qualify(7, 3);

		$this->assertSame('INSUFFICIENT', $result['status']);
		$this->assertTrue($result['preliminary']);
		$this->assertTrue($result['preserved_historical']);
		$this->assertSame(82, $result['score']);
		$this->assertSame('HIGH', $result['level']);
		$this->assertSame(18, $result['business_fit']);
		$this->assertTrue(
			$result['breakdown']['evidence_sufficiency']['preliminary']
		);
		$this->assertStringContainsString(
			'too limited to conclude',
			$result['reason']
		);
		$this->assertStringContainsString(
			'preserved as historical',
			$result['reason']
		);
	}

	public function testInsufficientEvidenceWithoutHistory(): void
	{
		$company = $this->company([
			'research_status' => 'PENDING',
			'research_evidence' => null,
			'researched_at' => null,
		]);
		$state = $this->stateFor($company, []);
		$service = $this->makeService(
			[$company],
			[],
			$state,
			fn (): array => $this->scorerResult([
				'outcome' => 'INSUFFICIENT_EVIDENCE',
				'business_fit' => null,
				'evidence_confidence' => null,
				'contact_readiness' => null,
				'level' => null,
				'reason_code' => 'NO_EVIDENCE',
			])
		);

		$result = $service->qualify(7, 3);

		$this->assertSame('INSUFFICIENT', $result['status']);
		$this->assertFalse($result['preserved_historical']);
		$this->assertNull($result['score']);
		$this->assertNull($result['level']);
	}

	public function testConcurrentChangeReloadsAndRescoresOnce(): void
	{
		$stale = $this->company();
		$fresh = $this->company([
			'qualification_status' => 'COMPLETED',
			'qualification_score' => 40,
			'qualification_level' => 'LOW',
			'qualified_at' => '2026-12-26 09:59:00',
		]);
		$contacts = [$this->contact()];
		$state = $this->stateFor($fresh, $contacts);
		// First persist sees the newer row (token mismatch),
		// second persist sees the reloaded row.
		$state->companyRows = [$fresh, $fresh];
		$state->contactRows = [$contacts, $contacts];

		$calls = 0;
		$service = $this->makeService(
			[$stale, $fresh],
			$contacts,
			$state,
			function () use (&$calls): array {
				$calls++;
				return $this->scorerResult();
			}
		);

		$result = $service->qualify(7, 3);

		$this->assertSame(2, $calls);
		$this->assertSame(82, $result['score']);
		$sql = $this->sqlOf($state);
		// The previous score (40) is archived before the
		// new attempt replaces it: two history inserts.
		$this->assertSame(
			2,
			substr_count($sql, 'INSERT INTO sales_qualification_history')
		);
		$this->assertSame(1, substr_count($sql, 'ROLLBACK'));
		$this->assertSame(1, substr_count($sql, 'COMMIT'));
	}

	public function testPersistentConcurrentChangeIsAConflict(): void
	{
		$company = $this->company();
		$changed = $this->company([
			'researched_at' => '2026-12-26 09:59:00',
		]);
		$contacts = [$this->contact()];
		$state = $this->stateFor($changed, $contacts);
		$state->companyRows = [$changed, $changed];
		$state->contactRows = [$contacts, $contacts];
		$service = $this->makeService(
			[$company, $company],
			$contacts,
			$state,
			fn (): array => $this->scorerResult()
		);

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage(
			'Company changed during qualification'
		);
		try {
			$service->qualify(7, 3);
		} finally {
			$this->assertStringNotContainsString(
				'INSERT INTO',
				$this->sqlOf($state)
			);
		}
	}

	public function testPersistFailureRollsBack(): void
	{
		$company = $this->company();
		$contacts = [$this->contact()];
		$state = $this->stateFor($company, $contacts);
		$state->failOn = 'INSERT INTO';
		$service = $this->makeService(
			[$company],
			$contacts,
			$state,
			fn (): array => $this->scorerResult()
		);

		$this->expectException(RuntimeException::class);
		try {
			$service->qualify(7, 3);
		} finally {
			$sql = $this->sqlOf($state);
			$this->assertStringContainsString('ROLLBACK', $sql);
			$this->assertStringNotContainsString('COMMIT', $sql);
		}
	}

	public function testInvalidScorerResultWritesNothing(): void
	{
		$company = $this->company();
		$state = $this->stateFor($company, []);
		$service = $this->makeService(
			[$company],
			[],
			$state,
			fn (): array => $this->scorerResult([
				'business_fit' => 101,
			])
		);

		$this->expectException(RuntimeException::class);
		try {
			$service->qualify(7, 3);
		} finally {
			$this->assertSame([], $state->queries);
		}
	}

	public function testCompanyNotFoundAndInvalidIds(): void
	{
		$state = $this->stateFor($this->company(), []);
		$service = $this->makeService(
			[null],
			[],
			$state,
			fn (): array => $this->scorerResult()
		);

		try {
			$service->qualify(0, 3);
			$this->fail('Expected InvalidArgumentException.');
		} catch (InvalidArgumentException $e) {
			$this->assertSame(
				'Invalid sales company ID.',
				$e->getMessage()
			);
		}

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('Sales company not found.');
		$service->qualify(7, 3);
	}

	public function testSnapshotIsDeterministic(): void
	{
		$company = $this->company();
		$a = SalesQualificationService::snapshotFor($company, [
			$this->contact(),
			$this->contact(['sales_contact_id' => 12]),
		]);
		// Contact order, evidence representation (JSON
		// string vs decoded array, key order) and pg
		// boolean representation must not change the hash.
		$companyB = $this->company([
			'research_evidence' => [
				'unknowns' => [],
				'claims' => ['a'],
			],
		]);
		$b = SalesQualificationService::snapshotFor($companyB, [
			$this->contact([
				'sales_contact_id' => 12,
				'is_primary' => 't',
				'do_not_contact' => 'f',
			]),
			$this->contact(['is_primary' => 't']),
		]);

		$this->assertSame($a['hash'], $b['hash']);
	}

	public function testIsStale(): void
	{
		$company = $this->company([
			'qualification_status' => 'COMPLETED',
			'qualification_score' => 82,
			'qualified_at' => '2026-12-26 10:00:00',
			'qualification_model_version' => 'evidence-v1',
		]);
		$contacts = [$this->contact()];
		$snapshot = SalesQualificationService::snapshotFor(
			$company,
			$contacts
		);
		$snapshot['model_version'] = 'evidence-v1';
		$company['qualification_snapshot'] = json_encode($snapshot);

		$this->assertFalse(
			SalesQualificationService::isStale($company, $contacts)
		);

		$newerResearch = $company;
		$newerResearch['researched_at'] = '2026-12-27 10:00:00';
		$this->assertTrue(
			SalesQualificationService::isStale(
				$newerResearch,
				$contacts
			)
		);

		$changedContact = [$this->contact([
			'updated_at' => '2026-12-27 10:00:00',
		])];
		$this->assertTrue(
			SalesQualificationService::isStale(
				$company,
				$changedContact
			)
		);

		$noSnapshot = $company;
		unset($noSnapshot['qualification_snapshot']);
		$this->assertTrue(
			SalesQualificationService::isStale($noSnapshot, $contacts)
		);

		$otherModel = $company;
		$otherModel['qualification_model_version'] = 'evidence-v2';
		$this->assertTrue(
			SalesQualificationService::isStale($otherModel, $contacts)
		);
	}

	public function testCanonicalStalenessCoversAllInputs(): void
	{
		$company = $this->company([
			'description' => 'Desc', 'language' => 'es',
			'research_summary' => 'Summary',
			'research_inventory_context' => 'Context',
			'research_sources' => 'https://eps.com.do/',
			'manually_verified_fields' => '["city"]',
			'qualification_status' => 'COMPLETED',
			'qualification_score' => 82,
			'qualified_at' => '2026-12-26 10:00:00',
			'qualification_model_version' => 'evidence-v1',
		]);
		$contacts = [$this->contact([
			'first_name' => 'Ana', 'last_name' => 'Pérez',
			'source_type' => 'OFFICIAL',
			'source_url' => 'https://eps.com.do/contacto',
		])];
		$snapshot = SalesQualificationService::snapshotFor($company, $contacts);
		$snapshot['model_version'] = 'evidence-v1';
		$company['qualification_snapshot'] = json_encode($snapshot);
		$this->assertSame(
			['stale' => false, 'reason_code' => null],
			SalesQualificationService::staleness($company, $contacts)
		);
		foreach ([
			'description', 'research_summary',
			'research_inventory_context', 'research_sources',
			'manually_verified_fields', 'city', 'language'
		] as $field) {
			$changed = $company;
			$changed[$field] = 'changed-value';
			$this->assertTrue(
				SalesQualificationService::staleness($changed, $contacts)['stale'],
				$field
			);
		}
		foreach ([
			['do_not_contact' => true],
			['first_name' => 'Otra'],
			['source_type' => 'MANUAL'],
			['verification_status' => 'REJECTED'],
			['email' => 'otra@eps.com.do'],
		] as $override) {
			$changed = [array_merge($contacts[0], $override)];
			$verdict = SalesQualificationService::staleness($company, $changed);
			$this->assertTrue($verdict['stale']);
			$this->assertSame('contacts_changed', $verdict['reason_code']);
		}
		$model = $company;
		$model['qualification_model_version'] = 'evidence-v0';
		$this->assertSame(
			'model_version_mismatch',
			SalesQualificationService::staleness($model, $contacts)['reason_code']
		);
		$missing = $company;
		unset($missing['qualification_snapshot']);
		$this->assertSame(
			'missing_snapshot',
			SalesQualificationService::staleness($missing, $contacts)['reason_code']
		);
	}

	public function testInsufficientAttemptKeepsHistoricalBreakdownSeparate(): void
	{
		$historical = ['outcome' => 'COMPLETED', 'contributions' => [['criterion' => 'own_inventory', 'points' => 18]]];
		$company = $this->company([
			'qualification_status' => 'COMPLETED',
			'qualification_score' => 55,
			'qualification_level' => 'MEDIUM',
			'qualified_at' => '2026-12-01 10:00:00',
			'qualification_breakdown' => json_encode($historical),
		]);
		$contacts = [$this->contact()];
		$state = $this->stateFor($company, $contacts);
		$service = $this->makeService(
			[$company], $contacts, $state,
			fn (): array => $this->scorerResult([
				'outcome' => 'INSUFFICIENT_EVIDENCE',
				'business_fit' => null, 'level' => null,
				'reason_code' => 'NO_ACTIVITY_EVIDENCE',
			])
		);
		$service->qualify(7, 3);
		$stored = null;
		foreach ($state->queries as [$sql, $params]) {
			if (str_contains($sql, 'UPDATE sales_companies')) {
				foreach ($params as $param) {
					if (is_string($param) && str_contains($param, 'latest_attempt')) {
						$stored = json_decode($param, true);
					}
				}
			}
		}
		$this->assertNotNull($stored);
		$this->assertEquals($historical, $stored['historical']);
		$this->assertSame('INSUFFICIENT_EVIDENCE', $stored['latest_attempt']['outcome']);
	}

	public function testPreliminarySnapshotNotStaleAndUnknownContacts(): void
	{
		$company = $this->company([
			'research_status' => 'INSUFFICIENT_EVIDENCE',
			'qualification_status' => 'COMPLETED',
			'qualification_score' => 55,
			'qualified_at' => '2026-12-26 10:00:00',
			'qualification_model_version' => 'evidence-v1',
		]);
		$contacts = [$this->contact()];
		$snapshot = SalesQualificationService::snapshotFor($company, $contacts);
		$snapshot['model_version'] = 'evidence-v1';
		$company['qualification_snapshot'] = json_encode($snapshot);
		$this->assertFalse(SalesQualificationService::staleness($company, $contacts)['stale']);
		$this->assertFalse(SalesQualificationService::staleness($company, null)['stale']);
	}
	public function testLegacyScoreArchivedBeforeReplacement(): void
	{
		// Production shape: Rodasi legacy 73 HIGH with no
		// model version/breakdown was replaced by evidence-v1
		// without being archived.
		$company = $this->company([
			'qualification_status' => 'COMPLETED',
			'qualification_score' => 73,
			'qualification_level' => 'HIGH',
			'qualification_reason' => 'Legacy AI reason.',
			'qualified_at' => '2026-12-21 12:04:26',
		]);
		$contacts = [$this->contact()];
		$state = $this->stateFor($company, $contacts);
		$service = $this->makeService(
			[$company],
			$contacts,
			$state,
			fn (): array => $this->scorerResult([
				'business_fit' => 62,
				'level' => 'MEDIUM',
			])
		);
		$service->qualify(7, 3);
		$inserts = [];
		foreach ($state->queries as [$sql, $params]) {
			if (str_contains($sql, 'INSERT INTO sales_qualification_history')) {
				$inserts[] = $params;
			}
		}
		$this->assertCount(2, $inserts);
		// First insert archives the legacy score verbatim.
		$this->assertSame('legacy-unknown', $inserts[0][2]);
		$this->assertSame(73, $inserts[0][4]);
		$this->assertSame('HIGH', $inserts[0][7]);
		$this->assertSame('Legacy AI reason.', $inserts[0][9]);
		$this->assertSame('2026-12-21 12:04:26', $inserts[0][12]);
		$breakdown = json_decode($inserts[0][10], true);
		$this->assertTrue($breakdown['archived_legacy']);
		$this->assertNull($breakdown['original_model_version']);
		// Second insert is the new evidence-v1 attempt.
		$this->assertSame('evidence-v1', $inserts[1][2]);
		$this->assertSame(62, $inserts[1][4]);
	}

	public function testAlreadyArchivedScoreIsNotDuplicated(): void
	{
		$company = $this->company([
			'qualification_status' => 'COMPLETED',
			'qualification_score' => 88,
			'qualification_level' => 'HIGH',
			'qualified_at' => '2026-12-21 12:09:23',
		]);
		$contacts = [$this->contact()];
		$state = $this->stateFor($company, $contacts);
		$state->historyRows = [
			['sales_qualification_history_id' => 41]
		];
		$service = $this->makeService(
			[$company],
			$contacts,
			$state,
			fn (): array => $this->scorerResult()
		);
		$service->qualify(7, 3);
		$this->assertSame(
			1,
			substr_count(
				$this->sqlOf($state),
				'INSERT INTO sales_qualification_history'
			)
		);
	}

	public function testContributionAboveMaximumRejectedBeforePersist(): void
	{
		// Production report: a 25/15 contribution must never
		// be persisted (and never silently clamped).
		$company = $this->company();
		$state = $this->stateFor($company, []);
		$service = $this->makeService(
			[$company],
			[],
			$state,
			fn (): array => $this->scorerResult([
				'contributions' => [[
					'dimension' => 'contact_readiness',
					'criterion' => 'contact_form',
					'kind' => 'normal',
					'points' => 25,
					'max_points' => 15,
				]],
			])
		);
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('exceeds its maximum');
		try {
			$service->qualify(7, 3);
		} finally {
			$this->assertSame([], $state->queries);
		}
	}

	public function testHistoryIsBoundedShapedAndCompanyScoped(): void
	{
		$company = $this->company([
			'qualification_score' => 51,
			'qualification_model_version' => 'evidence-v1',
			'qualified_at' => '2026-12-26 22:33:21',
		]);
		$state = $this->stateFor($company, []);
		$state->historyRows = [
			[
				'sales_qualification_history_id' => 9,
				'qualified_by' => 2,
				'model_version' => 'evidence-v1',
				'outcome' => 'COMPLETED',
				'business_fit' => 51,
				'evidence_confidence' => 71,
				'contact_readiness' => 75,
				'level' => 'MEDIUM',
				'reason_code' => 'preliminary_insufficient_research',
				'reason' => 'Preliminary.',
				'breakdown' => json_encode([
					'preliminary' => true,
					'evidence_sufficiency' => [
						'preliminary' => true
					],
				]),
				'qualified_at' => '2026-12-26 22:33:21',
				'created_at' => '2026-12-26 22:33:21',
			],
			[
				'sales_qualification_history_id' => 8,
				'qualified_by' => null,
				'model_version' => 'legacy-unknown',
				'outcome' => 'COMPLETED',
				'business_fit' => 82,
				'evidence_confidence' => null,
				'contact_readiness' => null,
				'level' => 'HIGH',
				'reason_code' => null,
				'reason' => 'Legacy.',
				'breakdown' => '{"archived_legacy":true}',
				'qualified_at' => '2026-12-21 12:15:07',
				'created_at' => '2026-12-26 22:33:21',
			],
		];
		$service = $this->makeService(
			[$company],
			[],
			$state,
			fn (): array => $this->scorerResult()
		);
		$history = $service->history(7, 500);
		$this->assertCount(2, $history);
		$this->assertTrue($history[0]['is_current']);
		$this->assertTrue($history[0]['preliminary']);
		$this->assertFalse($history[1]['is_current']);
		$this->assertTrue($history[1]['legacy']);
		$this->assertNull($history[1]['model_version']);
		$this->assertSame(82, $history[1]['business_fit']);
		// Bounded and scoped to the requested company only.
		$historyQuery = null;
		foreach ($state->queries as [$sql, $params]) {
			if (str_contains($sql, 'FROM sales_qualification_history')) {
				$historyQuery = [$sql, $params];
			}
		}
		$this->assertNotNull($historyQuery);
		$this->assertSame([7, 50], $historyQuery[1]);
	}
}
