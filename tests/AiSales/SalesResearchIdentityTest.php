<?php

use App\AiSales\AiSalesAgentClient;
use App\AiSales\SalesCompanyRepository;
use App\AiSales\SalesCompanyService;
use App\AiSales\SalesResearchIdentity;
use PHPUnit\Framework\TestCase;

/**
 * Identity consistency: the grid indicator derives from
 * identity_fields + claims + flat values, unknowns never
 * contradict verified fields, and stale qualification scores
 * are preserved but flagged.
 */
final class SalesResearchIdentityTest extends TestCase
{
	private function byField(array $identityFields): array
	{
		$byField = [];
		foreach ($identityFields as $entry) {
			$byField[$entry['field']] = $entry;
		}
		return $byField;
	}


	public function testRodasiVerifiedCityClaimUpgradesUnknownGrid(): void
	{
		$reconciled = SalesResearchIdentity::reconcile(
			[
				[
					'field' => 'verified_city',
					'value' => null,
					'status' => 'unknown',
					'strength' => 'none',
					'source_indexes' => [],
					'source_urls' => []
				]
			],
			[
				[
					'field' => 'location',
					'text' => 'Verified city: Santo Domingo',
					'status' => 'verified',
					'strength' => 'official',
					'source_indexes' => [2],
					'source_urls' => [
						'https://www.rodasi.example.com/contacto/',
						'https://rodasi.example.com/contacto'
					]
				],
				[
					'field' => 'city',
					'text' => 'Verified city could not be established from the evidence.',
					'status' => 'unknown'
				]
			],
			[
				'Verified city could not be established from the evidence.',
				'Employee count could not be established.',
				'Employee count could not be established'
			],
			['city' => 'Santo Domingo'],
			[],
			false
		);

		$city = $this->byField($reconciled['identity_fields'])['city'];
		$this->assertSame('Santo Domingo', $city['value']);
		$this->assertSame('verified', $city['state']);
		$this->assertSame('official', $city['strength']);
		$this->assertCount(1, $city['source_urls']);
		$this->assertSame(
			['Employee count could not be established.'],
			$reconciled['unknowns']
		);
		$this->assertSame('city', $reconciled['claims'][0]['field']);
		$this->assertFalse(
			array_filter(
				$reconciled['claims'],
				static fn (array $claim): bool =>
					$claim['status'] === 'unknown'
					&& str_contains($claim['text'], 'city')
			) !== []
		);
	}


	public function testProAmericanVerifiedClaimsFillCountryAndCity(): void
	{
		$evidence = SalesResearchIdentity::reconcileEvidence(
			[
				'identity_fields' => [
					[
						'field' => 'verified_country',
						'value' => null,
						'status' => 'unknown',
						'strength' => 'none'
					],
					[
						'field' => 'city',
						'value' => 'Santo Domingo',
						'state' => 'inferred',
						'strength' => 'inferred'
					]
				],
				'claims' => [
					[
						'field' => 'country',
						'text' => 'Verified country: Dominican Republic',
						'status' => 'verified',
						'strength' => 'official',
						'source_urls' => ['https://proamerican.example.com/']
					],
					[
						'field' => 'headquarters_city',
						'text' => 'Verified city: Santo Domingo',
						'status' => 'verified',
						'strength' => 'official',
						'source_urls' => ['https://proamerican.example.com/']
					]
				],
				'unknowns' => [
					'Verified country could not be established from the evidence.',
					'Verified city could not be established from the evidence.'
				],
				'evidence' => [
					['index' => 0, 'url' => 'https://www.proamerican.example.com/'],
					['index' => 1, 'url' => 'https://proamerican.example.com']
				],
				'latest_attempt' => [
					'outcome' => 'INSUFFICIENT_EVIDENCE',
					'unknowns' => [
						'Verified city could not be established from the evidence.',
						'Legal identity not reconfirmed',
						'Legal identity not reconfirmed'
					],
					'claims' => [],
					'identity_fields' => [],
					'sources' => [
						'https://www.proamerican.example.com/',
						'https://proamerican.example.com'
					],
					'attempted_at' => '2026-12-22 07:30:00'
				]
			],
			[
				'country' => 'Dominican Republic',
				'city' => 'Santo Domingo'
			],
			[],
			'VERIFIED'
		);

		$byField = $this->byField($evidence['identity_fields']);
		$this->assertSame('verified', $byField['country']['state']);
		$this->assertSame('verified', $byField['city']['state']);
		$this->assertSame([], $evidence['unknowns']);
		$this->assertCount(1, $evidence['evidence']);
		$this->assertSame(
			['Legal identity not reconfirmed'],
			$evidence['latest_attempt']['unknowns']
		);
		$this->assertCount(1, $evidence['latest_attempt']['sources']);
	}


	public function testClientReconcilesAgentPayload(): void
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
		$research = $method->invoke($client, [
			'status' => 'verified',
			'outcome' => 'VERIFIED',
			'summary' => 'Rodasi summary.',
			'verified_name' => 'Rodasi, S.R.L.',
			'verified_city' => 'Santo Domingo',
			'identity_fields' => [
				[
					'field' => 'verified_city',
					'value' => null,
					'status' => 'unknown',
					'strength' => 'none',
					'source_indexes' => [],
					'source_urls' => []
				]
			],
			'claims' => [
				[
					'field' => 'city',
					'text' => 'Verified city: Santo Domingo',
					'status' => 'verified',
					'strength' => 'official',
					'source_indexes' => [2],
					'source_urls' => []
				]
			],
			'unknowns' => [
				'Verified city could not be established from the evidence.'
			],
			'evidence' => [
				[
					'index' => 2,
					'url' => 'https://rodasi.example.com/contacto',
					'source_type' => 'official_website',
					'title' => 'Contacto',
					'page_kind' => 'contact',
					'retrieved' => true,
					'corroborated' => true
				]
			],
			'sources' => [
				'https://www.rodasi.example.com/contacto/',
				'https://rodasi.example.com/contacto'
			],
			'model' => 'research-model-1'
		]);

		$city = $this->byField($research['identity_fields'])['city'];
		$this->assertSame('verified', $city['state']);
		$this->assertSame(
			['https://rodasi.example.com/contacto'],
			$city['source_urls']
		);
		$this->assertSame([], $research['unknowns']);
		$this->assertCount(1, $research['sources']);
		$this->assertSame('city', $research['claims'][0]['field']);
		$this->assertSame('official', $research['claims'][0]['strength']);
	}


	public function testQualificationStaleness(): void
	{
		$base = [
			'qualification_score' => 88,
			'qualification_level' => 'HIGH',
			'qualified_at' => '2026-12-20 09:00:00',
			'researched_at' => '2026-12-19 09:00:00',
			'research_status' => 'COMPLETED',
			'research_evidence' => '{}'
		];
		$this->assertFalse(
			SalesResearchIdentity::qualificationStaleness($base)['stale']
		);

		// Research newer than the qualification.
		$newer = array_merge($base, [
			'researched_at' => '2026-12-22 09:00:00'
		]);
		$this->assertTrue(
			SalesResearchIdentity::qualificationStaleness($newer)['stale']
		);

		// Insufficient / failed research leaves the score stale.
		foreach (['INSUFFICIENT_EVIDENCE', 'FAILED', 'RESEARCHING'] as $status) {
			$this->assertTrue(
				SalesResearchIdentity::qualificationStaleness(
					array_merge($base, ['research_status' => $status])
				)['stale'],
				$status
			);
		}

		// Latest attempt newer than the qualification.
		$attempt = array_merge($base, [
			'research_evidence' => json_encode([
				'latest_attempt' => [
					'attempted_at' => '2026-12-22 07:30:00'
				]
			])
		]);
		$staleness = SalesResearchIdentity::qualificationStaleness($attempt);
		$this->assertTrue($staleness['stale']);
		$this->assertSame(
			'2026-12-22 07:30:00',
			$staleness['latest_research_at']
		);

		// No score: never stale.
		$this->assertFalse(
			SalesResearchIdentity::qualificationStaleness(
				array_merge($base, [
					'qualification_score' => null,
					'research_status' => 'FAILED'
				])
			)['stale']
		);
	}


	public function testGetCompaniesEnrichesStaleAndReconciledEvidence(): void
	{
		$repository = $this->createMock(SalesCompanyRepository::class);
		$repository->method('findAll')->willReturn([
			'success' => true,
			'data' => [[
				'sales_company_id' => 78,
				'company_name' => 'ProAmerican',
				'verified_name' => 'ProAmerican, S.R.L.',
				'country' => 'Dominican Republic',
				'city' => 'Santo Domingo',
				'identity_source' => 'VERIFIED',
				'manually_verified_fields' => '[]',
				'research_status' => 'INSUFFICIENT_EVIDENCE',
				'researched_at' => '2026-12-21 10:00:00',
				'qualification_score' => 88,
				'qualification_level' => 'HIGH',
				'qualified_at' => '2026-12-20 09:00:00',
				'research_evidence' => json_encode([
					'identity_fields' => [
						[
							'field' => 'verified_country',
							'value' => null,
							'status' => 'unknown',
							'strength' => 'none'
						]
					],
					'claims' => [
						[
							'field' => 'country',
							'text' => 'Verified country: Dominican Republic',
							'status' => 'verified',
							'strength' => 'official',
							'source_urls' => ['https://proamerican.example.com/']
						]
					],
					'unknowns' => [
						'Verified country could not be established from the evidence.'
					],
					'latest_attempt' => [
						'attempted_at' => '2026-12-22 07:30:00',
						'unknowns' => [
							'Verified country could not be established from the evidence.'
						]
					]
				])
			]]
		]);

		$companies = (new SalesCompanyService($repository))
			->getCompanies();
		$this->assertCount(1, $companies);
		$company = $companies[0];
		$this->assertTrue($company['qualification_stale']);
		$this->assertSame(
			'2026-12-22 07:30:00',
			$company['latest_research_at']
		);
		// Score and time preserved.
		$this->assertSame(88, $company['qualification_score']);
		$this->assertSame(
			'2026-12-20 09:00:00',
			$company['qualified_at']
		);
		$evidence = json_decode($company['research_evidence'], true);
		$byField = $this->byField($evidence['identity_fields']);
		$this->assertSame('verified', $byField['country']['state']);
		$this->assertSame([], $evidence['unknowns']);
		$this->assertSame(
			[],
			$evidence['latest_attempt']['unknowns']
		);
	}

	public function testFlatAndLegacyValuesAreNotVerifiedWithoutProvenance(): void
	{
		$flat = SalesResearchIdentity::reconcile(
			[],
			[],
			['Verified name could not be established.'],
			['verified_name' => 'Unsupported Legal Name SRL'],
			[],
			false
		);
		$name = $this->byField($flat['identity_fields'])['verified_name'];
		$this->assertSame('inferred', $name['state']);
		$this->assertSame('inferred', $name['strength']);
		$this->assertSame(
			['Verified name could not be established.'],
			$flat['unknowns']
		);

		$legacy = SalesResearchIdentity::reconcileEvidence(
			[
				'identity_fields' => [],
				'claims' => [],
				'unknowns' => [
					'Verified country could not be established.',
					'Verified city could not be established.'
				]
			],
			[
				'verified_name' => 'Legacy Name SRL',
				'country' => 'Dominican Republic',
				'country_code' => 'DO',
				'city' => 'Santo Domingo'
			],
			[],
			'VERIFIED'
		);
		$byField = $this->byField($legacy['identity_fields']);
		foreach (['verified_name', 'country', 'country_code', 'city'] as $field) {
			$this->assertSame('inferred', $byField[$field]['state'], $field);
			$this->assertSame('inferred', $byField[$field]['strength'], $field);
		}
		$this->assertCount(2, $legacy['unknowns']);
	}


	public function testUnsupportedVerifiedEntryAndClaimDowngrade(): void
	{
		$reconciled = SalesResearchIdentity::reconcile(
			[[
				'field' => 'city',
				'value' => 'Santo Domingo',
				'state' => 'verified',
				'strength' => 'official',
				'source_indexes' => [],
				'source_urls' => []
			]],
			[[
				'field' => 'city',
				'text' => 'Verified city: Santo Domingo',
				'status' => 'verified',
				'strength' => 'official',
				'source_indexes' => [],
				'source_urls' => []
			]],
			[],
			['city' => 'Santo Domingo'],
			[],
			false
		);
		$city = $this->byField($reconciled['identity_fields'])['city'];
		$this->assertSame('inferred', $city['state']);
		$this->assertSame('inferred', $reconciled['claims'][0]['status']);
	}


	public function testGenuineHistoricalAndManualProvenancePreserved(): void
	{
		$reconciled = SalesResearchIdentity::reconcile(
			[[
				'field' => 'verified_name',
				'value' => 'Rodasi SRL',
				'state' => 'verified',
				'strength' => 'official',
				'source_indexes' => [0],
				'source_urls' => ['https://rodasi.example.com/']
			]],
			[],
			[],
			[
				'verified_name' => 'Rodasi SRL',
				'city' => 'Santo Domingo'
			],
			['city'],
			true
		);
		$byField = $this->byField($reconciled['identity_fields']);
		$this->assertSame('verified', $byField['verified_name']['state']);
		$this->assertSame('official', $byField['verified_name']['strength']);
		$this->assertSame(
			['https://rodasi.example.com/'],
			$byField['verified_name']['source_urls']
		);
		$this->assertSame('verified', $byField['city']['state']);
		$this->assertSame('manual', $byField['city']['strength']);
	}


	public function testClaimSupportRejectsSubstringAndNegation(): void
	{
		$this->assertFalse(SalesResearchIdentity::claimSupportsValue(
			'The company serves Dominican customers.',
			'DO'
		));
		$this->assertFalse(SalesResearchIdentity::claimSupportsValue(
			'The company is not located in Santo Domingo.',
			'Santo Domingo'
		));
		$this->assertFalse(SalesResearchIdentity::claimSupportsValue(
			'Formerly based in Santo Domingo, now elsewhere.',
			'Santo Domingo'
		));
		$this->assertTrue(SalesResearchIdentity::claimSupportsValue(
			'Verified city: Santo Domingo',
			'Santo Domingo'
		));
		$this->assertTrue(SalesResearchIdentity::claimSupportsValue(
			'Headquarters in Santo Domingo, Dominican Republic.',
			'Santo Domingo'
		));

		$reconciled = SalesResearchIdentity::reconcile(
			[],
			[[
				'field' => 'country_code',
				'text' => 'The company serves Dominican customers.',
				'status' => 'verified',
				'strength' => 'official',
				'source_urls' => ['https://example.com/']
			]],
			['Country code could not be established.'],
			['country_code' => 'DO'],
			[],
			false
		);
		$code = $this->byField($reconciled['identity_fields'])['country_code'];
		$this->assertSame('inferred', $code['state']);
		$this->assertSame(
			['Country code could not be established.'],
			$reconciled['unknowns']
		);
	}


	public function testVerifiedCountryDoesNotVerifyCountryCode(): void
	{
		$reconciled = SalesResearchIdentity::reconcile(
			[],
			[[
				'field' => 'country',
				'text' => 'Verified country: Dominican Republic',
				'status' => 'verified',
				'strength' => 'official',
				'source_urls' => ['https://example.com/']
			]],
			['Country code could not be established.'],
			[
				'country' => 'Dominican Republic',
				'country_code' => 'DO'
			],
			[],
			false
		);
		$byField = $this->byField($reconciled['identity_fields']);
		$this->assertSame('verified', $byField['country']['state']);
		$this->assertSame('inferred', $byField['country_code']['state']);
		$this->assertSame(
			['Country code could not be established.'],
			$reconciled['unknowns']
		);
	}

}
