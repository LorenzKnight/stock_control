<?php

use App\AiSales\SalesQualificationScorer;
use PHPUnit\Framework\TestCase;

/**
 * Deterministic evidence-v1 scorer: business fit, evidence
 * confidence and contact readiness are independent dimensions,
 * unknowns stay unknown, and one evidence snippet never counts
 * twice. Fixtures are sanitized Rodasi/ProAmerican/Onelux shapes.
 */
final class SalesQualificationScorerTest extends TestCase
{
	private function contribution(
		array $result,
		string $dimension,
		string $criterion
	): array {
		foreach ($result['contributions'] as $contribution) {
			if (
				$contribution['dimension'] === $dimension
				&& $contribution['criterion'] === $criterion
			) {
				return $contribution;
			}
		}
		$this->fail("Missing contribution {$dimension}/{$criterion}");
	}

	private function rodasiLike(): array
	{
		return [
			'name' => 'Rodasi',
			'website' => 'https://rodasi.example.com',
			'industry' => 'Automotive Parts Wholesale',
			'business_activity' => 'distribution of auto parts',
			'research_status' => 'COMPLETED',
			'researched_at' => '2026-12-20 09:00:00',
			'scored_at' => '2026-12-26 09:00:00',
			'research_evidence' => [
				'identity_fields' => [
					[
						'field' => 'verified_name',
						'value' => 'Rodasi S.R.L.',
						'state' => 'verified',
						'strength' => 'official',
						'source_urls' => ['https://rodasi.example.com/']
					],
					[
						'field' => 'country',
						'value' => 'Dominican Republic',
						'state' => 'verified',
						'strength' => 'official',
						'source_urls' => ['https://rodasi.example.com/']
					],
					[
						'field' => 'industry',
						'value' => 'Automotive Parts Wholesale',
						'state' => 'verified',
						'strength' => 'official',
						'source_urls' => ['https://rodasi.example.com/']
					],
					[
						'field' => 'business_activity',
						'value' => 'Distribuidora mayorista de repuestos '
							. 'automotrices con almacén central',
						'state' => 'verified',
						'strength' => 'official',
						'source_urls' => ['https://rodasi.example.com/']
					]
				],
				'claims' => [
					[
						'field' => 'products',
						'text' => 'Amplio catálogo de autopartes disponible',
						'status' => 'verified',
						'strength' => 'official',
						'source_urls' => [
							'https://rodasi.example.com/catalogo'
						]
					],
					[
						'field' => 'city',
						'text' => 'Verified city: Santo Domingo',
						'status' => 'verified',
						'strength' => 'official',
						'source_urls' => [
							'https://www.rodasi.example.com/contacto/'
						]
					]
				],
				'evidence' => [
					[
						'url' => 'https://rodasi.example.com/',
						'source_type' => 'official_website'
					],
					[
						'url' => 'https://www.rodasi.example.com/contacto/',
						'source_type' => 'official_website'
					],
					[
						'url' => 'https://rodasi.example.com/catalogo',
						'source_type' => 'official_website'
					]
				]
			]
		];
	}

	private function proAmericanLike(): array
	{
		$company = $this->rodasiLike();
		$company['name'] = 'Pro American';
		$company['website'] = 'https://proamerican.example.com';
		$company['research_evidence']['claims'][] = [
			'field' => 'locations',
			'text' => 'Sucursales en Santo Domingo y Santiago',
			'status' => 'verified',
			'strength' => 'official',
			'source_urls' => ['https://proamerican.example.com/sucursales']
		];
		$company['research_evidence']['claims'][] = [
			'field' => 'operations',
			'text' => 'Control de inventario manual con hoja de cálculo',
			'status' => 'verified',
			'strength' => 'official',
			'source_urls' => ['https://proamerican.example.com/']
		];
		return $company;
	}

	private function oneluxLike(): array
	{
		return [
			'name' => 'Onelux',
			'website' => 'https://onelux.example.com',
			'industry' => 'Automotive Lighting / LED Headlights',
			'business_activity' => 'automotive LED lighting distribution',
			'research_status' => 'INSUFFICIENT_EVIDENCE',
			'researched_at' => '2026-12-20 09:00:00',
			'scored_at' => '2026-12-26 09:00:00',
			'manually_verified_fields' => '["city"]',
			'research_evidence' => [
				'identity_fields' => [
					[
						'field' => 'verified_name',
						'value' => 'Oneluxcar',
						'state' => 'verified',
						'strength' => 'official',
						'source_urls' => ['https://onelux.example.com/']
					],
					[
						'field' => 'business_activity',
						'value' => 'automotive LED lighting distribution',
						'state' => 'verified',
						'strength' => 'official',
						'source_urls' => ['https://onelux.example.com/']
					]
				],
				'claims' => [
					[
						'field' => 'business_activity',
						'text' => 'automotive LED lighting distribution',
						'status' => 'verified',
						'strength' => 'official',
						'source_urls' => ['https://onelux.example.com/']
					]
				],
				'evidence' => [
					[
						'url' => 'https://onelux.example.com/',
						'source_type' => 'official_website'
					],
					[
						'url' => 'https://onelux.example.com/contactos/',
						'source_type' => 'official_website'
					]
				]
			]
		];
	}

	private function genericContact(array $overrides = []): array
	{
		return array_merge(
			[
				'email' => 'ventas@rodasi.example.com',
				'phone' => '+18095550100',
				'whatsapp' => null,
				'contact_form_url' => 'https://rodasi.example.com/contacto',
				'name' => null,
				'job_title' => null,
				'department' => 'generic',
				'is_primary' => true,
				'do_not_contact' => false,
				'verification_status' => 'OFFICIAL_PUBLISHED',
				'channel_provenance' => [
					'email' => [
						'status' => 'OFFICIAL_PUBLISHED',
						'source_url' => 'https://rodasi.example.com/contacto'
					],
					'phone' => [
						'status' => 'OFFICIAL_PUBLISHED',
						'source_url' => 'https://rodasi.example.com/contacto'
					],
					'contact_form_url' => [
						'status' => 'OFFICIAL_PUBLISHED',
						'source_url' => 'https://rodasi.example.com/contacto'
					]
				]
			],
			$overrides
		);
	}

	public function testRodasiLikeScoresHighFitWithExplainedContributions(): void
	{
		$result = SalesQualificationScorer::score(
			$this->rodasiLike(),
			[$this->genericContact()]
		);

		$this->assertSame('evidence-v1', $result['model_version']);
		$this->assertSame('COMPLETED', $result['outcome']);
		$this->assertSame('HIGH', $result['level']);
		$this->assertGreaterThanOrEqual(70, $result['business_fit']);
		$this->assertSame(
			30,
			$this->contribution($result, 'business_fit', 'own_inventory')['points']
		);
		$this->assertSame(
			20,
			$this->contribution(
				$result,
				'business_fit',
				'warehouse_distribution'
			)['points']
		);
		// Catalog signal is a potential opportunity, never a
		// confirmed operational need.
		$operational = $this->contribution(
			$result,
			'business_fit',
			'operational_needs'
		);
		$this->assertSame(5, $operational['points']);
		$this->assertSame('potential_opportunity', $operational['reason_code']);
		$this->assertGreaterThanOrEqual(50, $result['evidence_confidence']);
		foreach ($result['contributions'] as $contribution) {
			$this->assertArrayHasKey('evidence', $contribution);
			$this->assertArrayHasKey('source_urls', $contribution);
			$this->assertArrayHasKey('verification_status', $contribution);
			$this->assertArrayHasKey('reason_code', $contribution);
		}
	}

	public function testProAmericanLikeExplicitNeedAndBranches(): void
	{
		$result = SalesQualificationScorer::score($this->proAmericanLike(), []);

		$this->assertSame('HIGH', $result['level']);
		$operational = $this->contribution(
			$result,
			'business_fit',
			'operational_needs'
		);
		$this->assertSame(10, $operational['points']);
		$this->assertSame(
			'explicit_operational_need',
			$operational['reason_code']
		);
		$this->assertSame(
			5,
			$this->contribution($result, 'business_fit', 'multi_location')['points']
		);
	}

	public function testOneluxLikeThinEvidenceIsCompletedLowNotInsufficient(): void
	{
		$result = SalesQualificationScorer::score($this->oneluxLike(), []);

		// Verified activity evidence exists, so this is a poor fit,
		// not insufficient evidence, despite the research status.
		$this->assertSame('COMPLETED', $result['outcome']);
		$this->assertSame('LOW', $result['level']);
		$this->assertLessThan(40, $result['business_fit']);
		$this->assertContains(
			'research_status_insufficient',
			$result['flags']
		);
	}

	public function testHighFitWithNoContactsKeepsFitAndZeroReadiness(): void
	{
		$withContacts = SalesQualificationScorer::score(
			$this->proAmericanLike(),
			[$this->genericContact()]
		);
		$without = SalesQualificationScorer::score(
			$this->proAmericanLike(),
			[]
		);

		$this->assertSame(
			$withContacts['business_fit'],
			$without['business_fit']
		);
		$this->assertSame(0, $without['contact_readiness']);
		$this->assertContains('no_contacts', $without['flags']);
		$this->assertSame('HIGH', $without['level']);
	}

	public function testGenericContactHasNoRelevantNamedPoints(): void
	{
		$result = SalesQualificationScorer::score(
			$this->rodasiLike(),
			[$this->genericContact()]
		);

		// 35 email + 0 named + 20 phone + 10 form + 10 primary.
		$this->assertSame(75, $result['contact_readiness']);
		$this->assertSame(
			0,
			$this->contribution(
				$result,
				'contact_readiness',
				'relevant_named_contact'
			)['points']
		);
		$email = $this->contribution(
			$result,
			'contact_readiness',
			'verified_corporate_email'
		);
		$this->assertSame(35, $email['points']);
		$this->assertSame(
			'email_published_not_deliverability_verified',
			$email['reason_code']
		);
	}

	public function testRelevantNamedContactCompletesReadiness(): void
	{
		$contact = $this->genericContact([
			'name' => 'Ana Pérez',
			'job_title' => 'Gerente de Operaciones',
			'department' => 'operaciones'
		]);
		$result = SalesQualificationScorer::score(
			$this->rodasiLike(),
			[$contact]
		);

		$this->assertSame(100, $result['contact_readiness']);
		$this->assertSame(
			25,
			$this->contribution(
				$result,
				'contact_readiness',
				'relevant_named_contact'
			)['points']
		);
	}

	public function testUnverifiedChannelsEarnNoReadiness(): void
	{
		$contact = $this->genericContact([
			'contact_form_url' => null,
			'verification_status' => 'UNVERIFIED',
			'channel_provenance' => [
				'email' => ['status' => 'UNVERIFIED', 'source_url' => ''],
				'phone' => ['status' => 'UNVERIFIED', 'source_url' => '']
			]
		]);
		$result = SalesQualificationScorer::score(
			$this->rodasiLike(),
			[$contact]
		);

		$this->assertSame(0, $result['contact_readiness']);
		$this->assertContains('unverified_contact_channels', $result['flags']);
	}

	public function testThirdPartyLogisticsWithoutOwnInventoryIsCapped(): void
	{
		$company = [
			'name' => 'LogiTerceros',
			'industry' => 'Third-party logistics',
			'business_activity' => '3PL warehousing for clients with a '
				. 'distribution center, catalog of client products and '
				. 'branches nationwide; no own inventory',
			'research_status' => 'COMPLETED',
			'researched_at' => '2026-12-20 09:00:00',
			'scored_at' => '2026-12-26 09:00:00',
			'research_evidence' => [
				'identity_fields' => [
					'business_activity' => [
						'value' => '3PL warehousing for clients with a '
							. 'distribution center, catalog of client '
							. 'products and branches nationwide; '
							. 'no own inventory',
						'status' => 'verified',
						'source_urls' => ['https://logi.example.com/']
					]
				],
				'claims' => ['verified' => [], 'inferred' => [], 'unknown' => []]
			]
		];
		$result = SalesQualificationScorer::score($company, []);

		$this->assertGreaterThan(35, $result['raw_business_fit']);
		$this->assertSame(35, $result['business_fit']);
		$this->assertContains('third_party_logistics', $result['flags']);
		$this->assertContains('no_own_inventory', $result['flags']);
		$applied = array_filter(
			$result['caps'],
			fn (array $cap): bool => $cap['applied']
		);
		$this->assertNotEmpty($applied);
	}

	public function testEnterpriseSystemsCapAt45WithReviewFlag(): void
	{
		$company = $this->proAmericanLike();
		$company['research_evidence']['claims'][] = [
			'field' => 'systems',
			'text' => 'Operaciones gestionadas con SAP S/4HANA y '
				. 'Manhattan WMS empresarial',
			'status' => 'verified',
			'source_urls' => ['https://proamerican.example.com/']
		];
		$result = SalesQualificationScorer::score($company, []);

		$this->assertGreaterThan(45, $result['raw_business_fit']);
		$this->assertSame(45, $result['business_fit']);
		$this->assertSame('MEDIUM', $result['level']);
		$this->assertContains('enterprise_systems_review', $result['flags']);
		$this->assertSame('fit_capped', $result['reason_code']);
	}

	public function testServiceOnlyIsCappedAt25(): void
	{
		$company = [
			'name' => 'Consultora Andina',
			'industry' => 'Consulting services',
			'business_activity' => 'Solo servicios de consultoría para '
				. 'clientes, con amplio catálogo de servicios y sucursales',
			'research_status' => 'COMPLETED',
			'researched_at' => '2026-12-20 09:00:00',
			'scored_at' => '2026-12-26 09:00:00',
			'research_evidence' => [
				'identity_fields' => [
					'business_activity' => [
						'value' => 'Solo servicios de consultoría para '
							. 'clientes, con amplio catálogo de '
							. 'servicios y sucursales',
						'status' => 'verified',
						'source_urls' => ['https://consultora.example.com/']
					]
				]
			]
		];
		$result = SalesQualificationScorer::score($company, []);

		$this->assertSame(25, $result['business_fit']);
		$this->assertContains('service_only', $result['flags']);
		$this->assertSame('LOW', $result['level']);
	}

	public function testSmallInventoryIntensiveBusinessScoresWell(): void
	{
		$company = [
			'name' => 'Ferretería El Tornillo',
			'industry' => 'Ferretería',
			'business_activity' => 'Ferretería pyme con tienda, almacén '
				. 'propio, amplio catálogo de productos y dos sucursales',
			'research_status' => 'COMPLETED',
			'researched_at' => '2026-12-20 09:00:00',
			'scored_at' => '2026-12-26 09:00:00',
			'research_evidence' => [
				'identity_fields' => [
					'business_activity' => [
						'value' => 'Ferretería pyme con tienda, almacén '
							. 'propio, amplio catálogo de productos y '
							. 'dos sucursales',
						'status' => 'verified',
						'source_urls' => ['https://tornillo.example.com/']
					]
				]
			]
		];
		$result = SalesQualificationScorer::score($company, []);

		$this->assertSame('COMPLETED', $result['outcome']);
		$this->assertGreaterThanOrEqual(60, $result['business_fit']);
		$this->assertContains($result['level'], ['MEDIUM', 'HIGH']);
	}

	public function testSwedishEvidenceScores(): void
	{
		$company = [
			'name' => 'NordGross',
			'industry' => 'Grossist',
			'business_activity' => 'Grossist med eget lager och brett '
				. 'sortiment, flera butiker i Sverige',
			'research_status' => 'COMPLETED',
			'researched_at' => '2026-12-20 09:00:00',
			'scored_at' => '2026-12-26 09:00:00',
			'research_evidence' => json_encode([
				'identity_fields' => [
					'business_activity' => [
						'value' => 'Grossist med eget lager och brett '
							. 'sortiment, flera butiker i Sverige',
						'status' => 'verified',
						'source_urls' => ['https://nordgross.example.se/']
					]
				],
				'claims' => [
					'verified' => [],
					'inferred' => [],
					'unknown' => [
						[
							'field' => 'city',
							'text' => 'City could not be established.'
						]
					]
				]
			])
		];
		$result = SalesQualificationScorer::score($company, []);

		$this->assertSame('HIGH', $result['level']);
		$this->assertGreaterThanOrEqual(70, $result['business_fit']);
	}

	public function testInsufficientEvidenceHasNullLevel(): void
	{
		$company = [
			'name' => 'Mystery Co',
			'industry' => null,
			'business_activity' => null,
			'research_status' => 'INSUFFICIENT_EVIDENCE',
			'researched_at' => '2026-12-20 09:00:00',
			'scored_at' => '2026-12-26 09:00:00',
			'research_evidence' => [
				'identity_fields' => [
					[
						'field' => 'verified_name',
						'value' => 'Mystery Co',
						'state' => 'verified',
						'source_urls' => ['https://mystery.example.com/']
					],
					[
						'field' => 'city',
						'value' => 'Santo Domingo',
						'state' => 'verified',
						'source_urls' => ['https://mystery.example.com/']
					]
				],
				'claims' => [
					[
						'field' => 'industry',
						'text' => 'Industry could not be established.',
						'status' => 'unknown',
						'source_urls' => []
					]
				]
			]
		];
		$result = SalesQualificationScorer::score($company, []);

		$this->assertSame('INSUFFICIENT_EVIDENCE', $result['outcome']);
		$this->assertNull($result['level']);
		$this->assertSame('insufficient_evidence', $result['reason_code']);
		$this->assertArrayHasKey('business_fit', $result);
	}

	public function testDuplicateOverlappingClaimsDoNotDoubleCount(): void
	{
		$claim = [
			'field' => 'industry',
			'text' => 'Wholesale',
			'status' => 'verified',
			'source_urls' => ['https://dup.example.com/']
		];
		$company = [
			'name' => 'Dup Co',
			'industry' => 'Wholesale',
			'business_activity' => 'Wholesale',
			'research_status' => 'COMPLETED',
			'researched_at' => '2026-12-20 09:00:00',
			'scored_at' => '2026-12-26 09:00:00',
			'research_evidence' => [
				'claims' => [$claim, $claim, $claim]
			]
		];
		$result = SalesQualificationScorer::score($company, []);

		// The single "Wholesale" snippet earns own_inventory once;
		// ICP compatibility cannot reuse the same keyword text.
		$this->assertSame(30, $result['business_fit']);
		$this->assertSame(
			0,
			$this->contribution(
				$result,
				'business_fit',
				'icp_compatibility'
			)['points']
		);
	}

	public function testInferredEvidenceEarnsHalfPoints(): void
	{
		$company = [
			'name' => 'Inferida SRL',
			'industry' => null,
			'business_activity' => null,
			'research_status' => 'COMPLETED',
			'researched_at' => '2026-12-20 09:00:00',
			'scored_at' => '2026-12-26 09:00:00',
			'research_evidence' => [
				'claims' => [
					'inferred' => [
						[
							'field' => 'business_activity',
							'text' => 'Distribuidora mayorista',
							'source_urls' => []
						]
					]
				]
			]
		];
		$result = SalesQualificationScorer::score($company, []);

		$own = $this->contribution($result, 'business_fit', 'own_inventory');
		$this->assertSame(15, $own['points']);
		$this->assertSame('inferred', $own['verification_status']);
		$this->assertSame('COMPLETED', $result['outcome']);
	}

	public function testConflictingEvidenceLowersConfidence(): void
	{
		$base = SalesQualificationScorer::score($this->rodasiLike(), []);
		$company = $this->rodasiLike();
		$company['research_evidence']['claims'][] = [
			'field' => 'industry',
			'text' => 'Food and beverage manufacturing',
			'status' => 'verified',
			'source_urls' => ['https://directory.example.net/rodasi']
		];
		$conflicting = SalesQualificationScorer::score($company, []);

		$this->assertLessThan(
			$base['evidence_confidence'],
			$conflicting['evidence_confidence']
		);
		$this->assertContains('conflicting_evidence', $conflicting['flags']);
		$penalty = $this->contribution(
			$conflicting,
			'evidence_confidence',
			'conflict_penalty'
		);
		$this->assertLessThan(0, $penalty['points']);
	}

	public function testStaleResearchLowersConfidence(): void
	{
		$fresh = SalesQualificationScorer::score($this->rodasiLike(), []);
		$company = $this->rodasiLike();
		$company['researched_at'] = '2025-01-01 09:00:00';
		$stale = SalesQualificationScorer::score($company, []);

		$this->assertLessThan(
			$fresh['evidence_confidence'],
			$stale['evidence_confidence']
		);
		$this->assertContains('stale_research', $stale['flags']);
	}

	public function testDoNotContactZeroesReadinessButNotFit(): void
	{
		$usable = SalesQualificationScorer::score(
			$this->rodasiLike(),
			[$this->genericContact()]
		);
		$blocked = SalesQualificationScorer::score(
			$this->rodasiLike(),
			[
				$this->genericContact(['do_not_contact' => true]),
				$this->genericContact([
					'email' => 'info@rodasi.example.com',
					'do_not_contact' => true
				])
			]
		);

		$this->assertSame(0, $blocked['contact_readiness']);
		$this->assertContains('do_not_contact', $blocked['flags']);
		$this->assertSame($usable['business_fit'], $blocked['business_fit']);
		$this->assertSame($usable['level'], $blocked['level']);
	}
}
