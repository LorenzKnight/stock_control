<?php

use App\AiSales\SalesResearchViewModel;
use PHPUnit\Framework\TestCase;

/**
 * Canonical research presentation contract, driven by
 * sanitized production-derived fixtures (PR #25 validation):
 * contradictory indicators, duplicate claims/sources and a
 * historical verified profile next to an insufficient latest
 * attempt must be resolved once, in PHP.
 */
final class SalesResearchViewModelTest extends TestCase
{
	private function fixture(string $key): array
	{
		$all = json_decode(
			(string)file_get_contents(
				__DIR__ . '/fixtures/production-research-companies.json'
			),
			true,
			512,
			JSON_THROW_ON_ERROR
		);
		return $all[$key];
	}

	private function fieldsByName(array $viewModel): array
	{
		$byField = [];
		foreach ($viewModel['fields'] as $field) {
			$byField[$field['field']] = $field;
		}
		return $byField;
	}

	public function testRodasiCountsMatchRenderedItemsAndSourcesUnique(): void
	{
		$vm = SalesResearchViewModel::fromCompany(
			$this->fixture('rodasi')
		);
		$fields = $this->fieldsByName($vm);
		$this->assertSame('verified', $fields['city']['state']);
		$this->assertSame('Santo Domingo', $fields['city']['value']);

		// Claims repeating identity field values fold into
		// the grid (presentation dedupe); unknown pruned.
		$texts = array_column($vm['claims']['verified'], 'text');
		$this->assertSame(
			0,
			count(array_filter(
				$texts,
				static fn ($t) => stripos($t, 'distribution of auto parts') !== false
			))
		);
		$this->assertSame([], array_filter(
			$vm['claims']['inferred'],
			static fn ($c) => $c['field'] === 'country'
		));
		foreach (['verified', 'inferred', 'unknown'] as $state) {
			$this->assertSame(
				count($vm['claims'][$state]),
				$vm['counts'][$state],
				"count must equal rendered $state items"
			);
		}
		$unknownTexts = array_column($vm['claims']['unknown'], 'text');
		$this->assertNotContains(
			'Verified city could not be established from the evidence.',
			$unknownTexts
		);

		// Unique source registry; every reference resolves.
		$urls = array_column($vm['sources'], 'url');
		$this->assertSame($urls, array_values(array_unique($urls)));
		$ids = array_column($vm['sources'], 'id');
		foreach ($vm['claims']['verified'] as $claim) {
			foreach ($claim['source_ids'] as $id) {
				$this->assertContains($id, $ids);
			}
			$this->assertSame('last_successful', $claim['attempt']);
		}
		$this->assertTrue($vm['qualification']['stale']);
		$this->assertSame(73, $vm['qualification']['score']);
	}

	public function testProAmericanVerifiedCountryCityNoContradictoryUnknowns(): void
	{
		$vm = SalesResearchViewModel::fromCompany(
			$this->fixture('pro_american')
		);
		$fields = $this->fieldsByName($vm);
		$this->assertSame('verified', $fields['country']['state']);
		$this->assertSame('verified', $fields['city']['state']);
		// Country verified does not fabricate a country code.
		$this->assertSame('unknown', $fields['country_code']['state']);
		$unknownTexts = implode(
			' ',
			array_column($vm['claims']['unknown'], 'text')
		);
		$this->assertStringNotContainsString(
			'Verified country could not',
			$unknownTexts
		);
		$this->assertStringNotContainsString(
			'Verified city could not',
			$unknownTexts
		);
		$this->assertTrue($vm['qualification']['stale']);
		$this->assertSame(88, $vm['qualification']['score']);
	}

	public function testOneluxHistoricalSeparateFromInsufficientLatestAttempt(): void
	{
		$vm = SalesResearchViewModel::fromCompany(
			$this->fixture('onelux')
		);
		$this->assertSame(
			'Oneluxcar',
			$vm['last_successful_research']['fields']['verified_name']['value']
		);
		$this->assertSame(
			'INSUFFICIENT_EVIDENCE',
			$vm['latest_attempt']['status']
		);
		$this->assertFalse($vm['latest_attempt']['succeeded']);
		// Historical verification is never presented as a
		// successful latest attempt.
		$this->assertSame(
			'last_successful',
			$vm['last_successful_research']['fields']['verified_name']['attempt']
		);
		$codes = array_column($vm['diagnostics'], 'code');
		$this->assertContains('name_mismatch', $codes);
		foreach ($vm['diagnostics'] as $diagnostic) {
			$this->assertArrayHasKey('message_key', $diagnostic);
		}
		// Manual city preserved as verified/manual.
		$fields = $this->fieldsByName($vm);
		$this->assertSame('verified', $fields['city']['state']);
		$this->assertSame('manual', $fields['city']['strength']);
		$this->assertTrue($vm['qualification']['stale']);
		$this->assertSame(82, $vm['qualification']['score']);
		$this->assertSame(
			'INSUFFICIENT_EVIDENCE',
			$vm['job']['status']
		);
	}

	public function testUnsupportedFlatValueNeverVerified(): void
	{
		$vm = SalesResearchViewModel::fromCompany([
			'company_name' => 'Legacy Co',
			'verified_name' => 'Legacy Co SRL',
			'country' => 'Panama',
			'identity_source' => 'VERIFIED',
			'research_status' => 'COMPLETED',
			'research_evidence' => ['claims' => [], 'unknowns' => []]
		]);
		$fields = $this->fieldsByName($vm);
		$this->assertSame('inferred', $fields['verified_name']['state']);
		$this->assertSame('inferred', $fields['country']['state']);
		$this->assertSame('Legacy Co SRL', $vm['profile']['verified_name']);
	}

	public function testIndexOnlyProvenanceAndAttemptNamespaces(): void
	{
		// Index 0 means a different source in each attempt;
		// duplicate URL variants collapse to one registry entry
		// carrying both attempt provenances.
		$vm = SalesResearchViewModel::fromCompany([
			'company_name' => 'Index Co',
			'research_status' => 'INSUFFICIENT_EVIDENCE',
			'researched_at' => '2026-12-21 10:00:00',
			'verified_name' => 'Index Co SRL',
			'country' => 'Panama',
			'research_evidence' => [
				'identity_fields' => [[
					'field' => 'verified_name',
					'value' => 'Index Co SRL',
					'state' => 'verified',
					'strength' => 'official',
					'source_indexes' => [0]
				]],
				'claims' => [[
					'field' => 'country',
					'text' => 'Panama',
					'status' => 'verified',
					'strength' => 'official',
					'source_indexes' => [0, 1]
				]],
				'unknowns' => [],
				'evidence' => [
					['url' => 'https://index.example.com/'],
					['url' => 'https://www.index.example.com']
				],
				'diagnostics' => ['gate_code' => 'research_completed'],
				'latest_attempt' => [
					'outcome' => 'INSUFFICIENT_EVIDENCE',
					'attempted_at' => '2026-12-22 10:00:00',
					'identity_fields' => [[
						'field' => 'country',
						'value' => 'Panama',
						'state' => 'verified',
						'strength' => 'official',
						'source_indexes' => [0]
					]],
					'claims' => [],
					'unknowns' => [],
					'evidence' => [
						['url' => 'https://other.example.com/']
					],
					'diagnostics' => [
						'gate_code' => 'research_completed',
						'reasons' => [['code' => 'name_mismatch']]
					]
				]
			]
		]);
		$byId = [];
		foreach ($vm['sources'] as $source) {
			$byId[$source['id']] = $source;
		}
		$this->assertCount(2, $vm['sources']);
		$fields = $this->fieldsByName($vm);
		$nameSource = $byId[$fields['verified_name']['source_ids'][0]];
		$this->assertStringContainsString(
			'index.example.com',
			$nameSource['url']
		);
		// Duplicate variants resolved to the same single id;
		// the country claim folds into the country field and
		// its source reference survives there.
		$this->assertCount(1, $fields['country']['source_ids']);
		// Latest index 0 is its own namespace, not historical.
		$latestByField = [];
		foreach ($vm['latest_attempt']['fields'] as $entry) {
			$latestByField[$entry['field']] = $entry;
		}
		$latestField = $latestByField['country'];
		$latestSource = $byId[$latestField['source_ids'][0]];
		$this->assertStringContainsString(
			'other.example.com',
			$latestSource['url']
		);
		$this->assertSame(['latest_attempt'], $latestSource['attempts']);
		// Same diagnostic code in both attempts stays distinct
		// with provenance and a localizable message key.
		$completed = array_values(array_filter(
			$vm['diagnostics'],
			static fn ($d) => $d['code'] === 'research_completed'
		));
		$this->assertCount(2, $completed);
		$this->assertSame(
			['last_successful', 'latest_attempt'],
			array_column($completed, 'attempt')
		);
		foreach ($vm['diagnostics'] as $diagnostic) {
			$this->assertSame(
				'diag_' . $diagnostic['code'],
				$diagnostic['message_key']
			);
			$this->assertContains($diagnostic['attempt'], [
				'last_successful', 'latest_attempt'
			]);
		}
	}

	public function testNoPreviousSuccessAndManualIsNotAiResearch(): void
	{
		$vm = SalesResearchViewModel::fromCompany([
			'company_name' => 'Manual Co',
			'research_status' => 'INSUFFICIENT_EVIDENCE',
			'researched_at' => null,
			'city' => 'Panama City',
			'manually_verified_fields' => ['city'],
			'research_evidence' => [
				'identity_fields' => [],
				'claims' => [],
				'unknowns' => [],
				'latest_attempt' => [
					'outcome' => 'INSUFFICIENT_EVIDENCE',
					'attempted_at' => '2026-12-22 10:00:00',
					'identity_fields' => [],
					'claims' => [],
					'unknowns' => [],
					'diagnostics' => ['code' => 'name_mismatch']
				]
			]
		]);
		// No fabricated successful historical research.
		$this->assertNull($vm['last_successful_research']);
		$this->assertSame(
			'INSUFFICIENT_EVIDENCE',
			$vm['latest_attempt']['status']
		);
		$this->assertFalse($vm['latest_attempt']['succeeded']);
		// Manual field preserved, labelled manual, not AI.
		$fields = $this->fieldsByName($vm);
		$this->assertSame('verified', $fields['city']['state']);
		$this->assertSame('manual', $fields['city']['attempt']);
		$this->assertSame('manual', $fields['city']['origin']);
		$this->assertSame('Panama City', $vm['profile']['city']);
		// Job, profile and latest outcome remain distinct.
		$this->assertSame('INSUFFICIENT_EVIDENCE', $vm['job']['status']);
		$this->assertSame(
			'latest_attempt',
			$vm['diagnostics'][0]['attempt']
		);
	}
	public function testPresentationDedupeFoldsFieldClaimsAndNotice(): void
	{
		foreach (['rodasi', 'pro_american', 'onelux'] as $key) {
			$vm = SalesResearchViewModel::fromCompany(
				$this->fixture($key)
			);
			$fieldValues = [];
			foreach ($vm['fields'] as $field) {
				if ($field['value'] !== null) {
					$fieldValues[] = strtolower($field['value']);
				}
			}
			foreach ($vm['claims'] as $group) {
				foreach ($group as $claim) {
					$this->assertStringNotContainsString(
						'could not be verified from the evidence and were removed',
						$claim['text'],
						$key . ': removed-claims notice is not an unknown'
					);
					if ($claim['status'] !== 'unknown') {
						$this->assertNotContains(
							strtolower(rtrim($claim['text'], '.')),
							$fieldValues,
							$key . ': claim repeats identity field: '
								. $claim['text']
						);
					}
				}
			}
			// Latest attempt never re-displays retained facts.
			$shown = $fieldValues;
			foreach ($vm['claims'] as $group) {
				foreach ($group as $claim) {
					$shown[] = strtolower($claim['text']);
				}
			}
			foreach ($vm['latest_attempt']['claims'] ?? [] as $group) {
				foreach ($group as $claim) {
					$this->assertNotContains(
						strtolower($claim['text']),
						$shown,
						$key . ': latest attempt repeats shown fact'
					);
				}
			}
			$this->assertSame(
				count($vm['claims']['unknown']),
				$vm['counts']['unknown']
			);
		}
	}

	public function testLatestAttemptDedupeUsesFieldValueAndStateNotPrefix(): void
	{
		$activity = 'Wholesale distribution of automotive LED lighting';
		$vm = SalesResearchViewModel::fromCompany([
			'company_name' => 'Oneluxcar',
			'verified_name' => 'Oneluxcar',
			'city' => 'Santo Domingo',
			'business_activity' => $activity,
			'research_status' => 'INSUFFICIENT_EVIDENCE',
			'researched_at' => '2026-12-21 10:00:00',
			'research_evidence' => [
				'identity_fields' => [
					[
						'field' => 'verified_name',
						'value' => 'Oneluxcar',
						'state' => 'verified',
						'strength' => 'official',
						'source_urls' => ['https://hist-name.example.com/']
					],
					[
						'field' => 'city',
						'value' => 'Santo Domingo',
						'state' => 'verified',
						'strength' => 'official',
						'source_urls' => ['https://hist-city.example.com/']
					],
					[
						'field' => 'business_activity',
						'value' => $activity,
						'state' => 'verified',
						'strength' => 'official',
						'source_urls' => ['https://hist-activity.example.com/']
					]
				],
				'claims' => [
					[
						'field' => 'city',
						'text' => 'Santo Domingo',
						'status' => 'verified',
						'strength' => 'official',
						'source_urls' => ['https://hist-city-claim.example.com/']
					],
					[
						// Same words, different canonical field and
						// weaker state: not provenance for the
						// verified city field.
						'field' => 'general',
						'text' => 'Santo Domingo',
						'status' => 'inferred',
						'strength' => 'inferred',
						'source_urls' => ['https://inferred-general.example.com/']
					]
				],
				'unknowns' => [],
				'latest_attempt' => [
					'outcome' => 'INSUFFICIENT_EVIDENCE',
					'attempted_at' => '2026-12-22 10:00:00',
					'identity_fields' => [],
					'claims' => [
						[
							'field' => 'verified_name',
							'text' => 'Onelux',
							'status' => 'verified',
							'strength' => 'official',
							'source_urls' => ['https://latest-onelux.example.com/']
						],
						[
							'field' => 'verified_name',
							'text' => 'Oneluxcar Accessories',
							'status' => 'verified',
							'strength' => 'official',
							'source_urls' => ['https://latest-accessories.example.com/']
						],
						[
							'field' => 'city',
							'text' => 'Santo Domingo Este',
							'status' => 'verified',
							'strength' => 'official',
							'source_urls' => ['https://latest-este.example.com/']
						],
						[
							'field' => 'business_activity',
							'text' => $activity . ' and accessories',
							'status' => 'verified',
							'strength' => 'official',
							'source_urls' => ['https://latest-activity.example.com/']
						],
						[
							// Same normalized value, different field.
							'field' => 'country',
							'text' => 'Santo Domingo',
							'status' => 'verified',
							'strength' => 'official',
							'source_urls' => ['https://latest-country.example.com/']
						],
						[
							// Exact canonical duplicate (labelled form):
							// folded, but its evidence is preserved.
							'field' => 'city',
							'text' => 'Verified city: Santo Domingo',
							'status' => 'verified',
							'strength' => 'official',
							'source_urls' => ['https://latest-city-exact.example.com/']
						],
						[
							// Same field/value, weaker state: kept
							// separate, provenance not merged upward.
							'field' => 'city',
							'text' => 'Santo Domingo',
							'status' => 'inferred',
							'strength' => 'inferred',
							'source_urls' => ['https://latest-city-inferred.example.com/']
						]
					],
					'unknowns' => [
						'Oneluxcar Accessories registration could not be established.'
					],
					'diagnostics' => ['code' => 'name_mismatch']
				]
			]
		]);

		$sourceIdByHost = [];
		foreach ($vm['sources'] as $source) {
			$sourceIdByHost[parse_url($source['url'], PHP_URL_HOST)]
				= $source['id'];
		}
		$fields = $this->fieldsByName($vm);
		$citySourceIds = $fields['city']['source_ids'];

		// Verified same-field claim folds and keeps evidence;
		// inferred/other-field provenance does not merge in.
		$this->assertContains(
			$sourceIdByHost['hist-city-claim.example.com'],
			$citySourceIds
		);
		$this->assertContains(
			$sourceIdByHost['latest-city-exact.example.com'],
			$citySourceIds
		);
		$this->assertNotContains(
			$sourceIdByHost['inferred-general.example.com'],
			$citySourceIds
		);
		$this->assertNotContains(
			$sourceIdByHost['latest-city-inferred.example.com'],
			$citySourceIds
		);
		$historicalInferred = array_column(
			$vm['claims']['inferred'],
			'text'
		);
		$this->assertContains('Santo Domingo', $historicalInferred);

		$latestVerified = array_column(
			$vm['latest_attempt']['claims']['verified'],
			'text'
		);
		foreach ([
			'Onelux',
			'Oneluxcar Accessories',
			'Santo Domingo Este',
			$activity . ' and accessories',
			'Santo Domingo'
		] as $distinctFact) {
			$this->assertContains(
				$distinctFact,
				$latestVerified,
				'distinct fact suppressed: ' . $distinctFact
			);
		}
		$this->assertNotContains(
			'Verified city: Santo Domingo',
			$latestVerified
		);
		$latestInferred = array_column(
			$vm['latest_attempt']['claims']['inferred'],
			'text'
		);
		$this->assertContains('Santo Domingo', $latestInferred);
		$this->assertContains(
			'Oneluxcar Accessories registration could not be established.',
			$vm['latest_attempt']['unknowns']
		);
	}

	public function testCanonicalStalenessAndHistoricalLatestBreakdown(): void
	{
		$historical = ['outcome' => 'COMPLETED', 'contributions' => []];
		$latest = ['outcome' => 'INSUFFICIENT_EVIDENCE', 'contributions' => []];
		$vm = SalesResearchViewModel::fromCompany([
			'company_name' => 'Canon Co',
			'research_status' => 'COMPLETED',
			'qualification_status' => 'INSUFFICIENT',
			'qualification_score' => 55,
			'qualification_level' => 'MEDIUM',
			'business_fit_score' => 55,
			'qualified_at' => '2026-12-01 10:00:00',
			'qualification_model_version' => 'evidence-v0',
			'qualification_breakdown' => json_encode([
				'historical' => $historical,
				'latest_attempt' => $latest,
			]),
		], []);
		$this->assertTrue($vm['qualification']['stale']);
		$this->assertSame(
			'model_version_mismatch',
			$vm['qualification']['stale_reason_code']
		);
		$this->assertSame($historical, $vm['qualification']['historical']['breakdown']);
		$this->assertSame($latest, $vm['qualification']['latest_attempt']['breakdown']);
		$this->assertSame(
			'INSUFFICIENT_EVIDENCE',
			$vm['qualification']['latest_attempt']['outcome']
		);
	}

	public function testLegacyEngineRemovedAndResearchIsResearchOnly(): void
	{
		$this->assertFalse(method_exists(
			\App\AiSales\AiSalesAgentClient::class,
			'qualifyCompany'
		));
		foreach ([
			'completeQualification', 'markQualifying',
			'deferQualification', 'markQualificationFailed'
		] as $method) {
			$this->assertFalse(method_exists(
				\App\AiSales\SalesCompanyService::class,
				$method
			), $method);
		}
		$this->assertFalse(method_exists(
			\App\AiSales\SalesCompanyRepository::class,
			'updateQualification'
		));
		$endpoint = (string)file_get_contents(
			__DIR__ . '/../../public/api/research_sales_company.php'
		);
		foreach ([
			'qualifyCompany', 'completeQualification',
			'SalesLeadService', 'SalesConversationService',
			'createOutreach', 'discoverContacts'
		] as $forbidden) {
			$this->assertStringNotContainsString($forbidden, $endpoint);
		}
		$this->assertStringContainsString('$researchOnly = true;', $endpoint);
	}
	public function testPreliminaryAndIntegrityInCanonicalQualification(): void
	{
		// Onelux production payload after refresh: the
		// persisted preliminary flag and a 25/15 contribution
		// must reach the canonical contract verbatim.
		$company = array_merge($this->fixture('onelux'), [
			'research_status' => 'INSUFFICIENT_EVIDENCE',
			'qualification_status' => 'COMPLETED',
			'qualification_score' => 51,
			'qualification_level' => 'MEDIUM',
			'qualified_at' => '2026-12-26 22:33:21',
			'qualification_model_version' => 'evidence-v1',
			'business_fit_score' => 51,
			'evidence_confidence_score' => 71,
			'contact_readiness_score' => 75,
			'qualification_breakdown' => json_encode([
				'preliminary' => true,
				'outcome' => 'COMPLETED',
				'reason_code' => 'preliminary_insufficient_research',
				'evidence_sufficiency' => ['preliminary' => true],
				'dimensions' => [
					'business_fit' => 51,
					'evidence_confidence' => 71,
					'contact_readiness' => 75,
				],
				'contributions' => [[
					'dimension' => 'contact_readiness',
					'criterion' => 'contact_form',
					'kind' => 'normal',
					'points' => 25,
					'max_points' => 15,
				]],
			]),
		]);
		$vm = SalesResearchViewModel::fromCompany($company, []);
		$qualification = $vm['qualification'];
		$this->assertTrue($qualification['preliminary']);
		$this->assertTrue(
			$qualification['evidence_sufficiency']['preliminary']
		);
		$this->assertSame(
			'preliminary_insufficient_research',
			$qualification['reason_code']
		);
		$this->assertTrue($qualification['historical']['preliminary']);
		$this->assertFalse(
			$qualification['breakdown_integrity']['valid']
		);
		$violations = $qualification['breakdown_integrity']['violations'];
		$this->assertSame(
			'points_exceed_maximum',
			$violations[0]['violation']
		);
	}
}
