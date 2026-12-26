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
		// Wholesale/distribution is an indicator, not proof
		// of own inventory: conservative partial points.
		$this->assertSame(
			18,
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

	public function testOneluxLikeThinEvidenceIsPreliminaryNotPoorFit(): void
	{
		$result = SalesQualificationScorer::score($this->oneluxLike(), []);

		// One verified activity snippet ("automotive LED
		// lighting distribution") plus an inferred industry
		// label is limited knowledge, not affirmative evidence
		// of poor fit: the provisional fit stays reported, but
		// no definitive LOW level is assigned.
		$this->assertSame(18, $result['business_fit']);
		$this->assertSame('INSUFFICIENT_EVIDENCE', $result['outcome']);
		$this->assertNull($result['level']);
		$this->assertTrue($result['preliminary']);
		$this->assertContains('preliminary_assessment', $result['flags']);
		$this->assertContains(
			'limited_evidence_not_poor_fit',
			$result['flags']
		);
		$this->assertContains(
			'research_status_insufficient',
			$result['flags']
		);
		$sufficiency = $result['evidence_sufficiency'];
		$this->assertTrue($sufficiency['has_activity_evidence']);
		$this->assertFalse($sufficiency['affirmative_poor_fit']);
		$this->assertFalse($sufficiency['broad_coverage']);
		$this->assertFalse(
			$sufficiency['sufficient_for_definitive_low']
		);
		$this->assertContains('limited_evidence', $sufficiency['basis']);
	}

	public function testSparseDescriptionIsInsufficientPreliminary(): void
	{
		$result = SalesQualificationScorer::score([
			'name' => 'Sparse Co',
			'description' => 'Empresa familiar en Santo Domingo',
			'research_status' => 'COMPLETED',
			'researched_at' => '2026-12-20 09:00:00',
			'scored_at' => '2026-12-26 09:00:00',
			'research_evidence' => [],
		], []);

		$this->assertSame('INSUFFICIENT_EVIDENCE', $result['outcome']);
		$this->assertNull($result['level']);
		$this->assertTrue($result['preliminary']);
		$this->assertSame(
			1,
			$result['evidence_sufficiency']['informative_snippets']
		);
	}

	public function testBroadDocumentedLowFitIsDefinitiveLow(): void
	{
		// Three verified snippets across three fields document
		// the business model well; scoring low on that broad
		// coverage is a genuine poor fit, not uncertainty.
		$result = SalesQualificationScorer::score([
			'name' => 'Hotel Brisa',
			'research_status' => 'COMPLETED',
			'researched_at' => '2026-12-20 09:00:00',
			'scored_at' => '2026-12-26 09:00:00',
			'research_evidence' => [
				'identity_fields' => [
					[
						'field' => 'industry',
						'value' => 'Hospitality and tourism',
						'state' => 'verified',
						'source_urls' => ['https://brisa.example.com/'],
					],
					[
						'field' => 'business_activity',
						'value' => 'Operates a hotel with restaurant '
							. 'and guided tours for visitors',
						'state' => 'verified',
						'source_urls' => ['https://brisa.example.com/'],
					],
					[
						'field' => 'description',
						'value' => 'Family hotel offering rooms, '
							. 'breakfast and local excursions',
						'state' => 'verified',
						'source_urls' => ['https://brisa.example.com/'],
					],
				],
			],
		], []);

		$this->assertSame('COMPLETED', $result['outcome']);
		$this->assertSame('LOW', $result['level']);
		$this->assertFalse($result['preliminary']);
		$this->assertTrue(
			$result['evidence_sufficiency']['broad_coverage']
		);
		$this->assertSame('poor_business_fit', $result['reason_code']);
	}

	public function testAffirmativeIncompatibleEvidenceIsDefinitiveLow(): void
	{
		// A single verified snippet can still prove poor fit
		// when it affirmatively states an incompatible model.
		$result = SalesQualificationScorer::score([
			'name' => 'Carga Express',
			'research_status' => 'COMPLETED',
			'researched_at' => '2026-12-20 09:00:00',
			'scored_at' => '2026-12-26 09:00:00',
			'research_evidence' => [
				'identity_fields' => [
					[
						'field' => 'business_activity',
						'value' => 'Freight forwarding only; '
							. 'does not hold inventory',
						'state' => 'verified',
						'source_urls' => ['https://carga.example.com/'],
					],
				],
			],
		], []);

		$this->assertSame('COMPLETED', $result['outcome']);
		$this->assertSame('LOW', $result['level']);
		$this->assertFalse($result['preliminary']);
		$this->assertTrue(
			$result['evidence_sufficiency']['affirmative_poor_fit']
		);
	}

	public function testSparsePositiveEvidenceIsPreliminaryAssessment(): void
	{
		$result = SalesQualificationScorer::score([
			'name' => 'Ferretería Sol',
			'research_status' => 'COMPLETED',
			'researched_at' => '2026-12-20 09:00:00',
			'scored_at' => '2026-12-26 09:00:00',
			'research_evidence' => [
				'identity_fields' => [
					[
						'field' => 'business_activity',
						'value' => 'Ferretería pyme con almacén '
							. 'propio y amplio catálogo de productos',
						'state' => 'verified',
						'source_urls' => ['https://sol.example.com/'],
					],
				],
			],
		], []);

		// Positive evidence may indicate fit preliminarily;
		// uncertainty is never presented as a definitive
		// negative qualification.
		$this->assertSame('COMPLETED', $result['outcome']);
		$this->assertContains($result['level'], ['MEDIUM', 'HIGH']);
		$this->assertTrue($result['preliminary']);
		$this->assertContains('preliminary_assessment', $result['flags']);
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
			'department' => 'operaciones',
			'channel_provenance' => [
				'email' => ['status' => 'OFFICIAL_PUBLISHED', 'source_url' => 'https://rodasi.example.com/equipo'],
				'phone' => ['status' => 'OFFICIAL_PUBLISHED', 'source_url' => 'https://rodasi.example.com/equipo'],
				'contact_form_url' => ['status' => 'OFFICIAL_PUBLISHED', 'source_url' => 'https://rodasi.example.com/contacto'],
				'name' => ['status' => 'OFFICIAL_PUBLISHED', 'source_url' => 'https://rodasi.example.com/equipo'],
				'department' => ['status' => 'OFFICIAL_PUBLISHED', 'source_url' => 'https://rodasi.example.com/equipo']
			]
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

		$this->assertLessThanOrEqual(35, $result['business_fit']);
		$this->assertContains('third_party_logistics', $result['flags']);
		$this->assertContains('no_own_inventory', $result['flags']);
		$this->assertNotEmpty($result['caps']);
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

		// 'eget lager' is explicit own-stock evidence; the
		// same fact does not also earn warehouse points.
		$this->assertSame(
			30,
			$this->contribution($result, 'business_fit', 'own_inventory')['points']
		);
		$this->assertGreaterThanOrEqual(60, $result['business_fit']);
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
		$this->assertFalse($result['preliminary']);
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

		// The single "Wholesale" snippet earns moderate
		// own_inventory points once; ICP compatibility
		// cannot reuse the same fact.
		$this->assertSame(18, $result['business_fit']);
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
		// Moderate indicator (18) halved for inferred evidence.
		$this->assertSame(9, $own['points']);
		$this->assertSame('inferred', $own['verification_status']);
		// One inferred snippet is limited evidence: the
		// provisional points stand, but no definitive level.
		$this->assertSame('INSUFFICIENT_EVIDENCE', $result['outcome']);
		$this->assertNull($result['level']);
		$this->assertTrue($result['preliminary']);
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

	public function testHeadlineStatusNeverVerifiesUnsupportedChannel(): void
	{
		// Mixed: email provenance verified, phone/form only
		// headline OFFICIAL_PUBLISHED with no provenance.
		$contact = $this->genericContact([
			'channel_provenance' => [
				'email' => ['status' => 'OFFICIAL_PUBLISHED', 'source_url' => 'https://rodasi.example.com/contacto']
			]
		]);
		$result = SalesQualificationScorer::score($this->rodasiLike(), [$contact]);
		$this->assertSame(35, $this->contribution($result, 'contact_readiness', 'verified_corporate_email')['points']);
		$this->assertSame(0, $this->contribution($result, 'contact_readiness', 'verified_phone_or_whatsapp')['points']);
		$form = $this->contribution($result, 'contact_readiness', 'contact_form');
		$this->assertSame(0, $form['points']);
		$this->assertSame('unverified_contact_form', $form['reason_code']);
		// Primary actionable via verified email only: 35+10.
		$this->assertSame(45, $result['contact_readiness']);
	}

	public function testLegacyHeadlineOnlyAndRejectedAndManual(): void
	{
		$legacy = $this->genericContact(['channel_provenance' => null, 'verification_status' => 'VERIFIED']);
		$result = SalesQualificationScorer::score($this->rodasiLike(), [$legacy]);
		$this->assertSame(0, $result['contact_readiness']);

		$rejected = $this->genericContact(['verification_status' => 'REJECTED']);
		$result = SalesQualificationScorer::score($this->rodasiLike(), [$rejected]);
		$this->assertSame(0, $result['contact_readiness']);
		$this->assertContains('rejected_contacts_excluded', $result['flags']);

		// Genuine manual entry (source_type) verifies its channels;
		// MANUAL/VERIFIED provenance statuses also verify.
		$manual = $this->genericContact(['channel_provenance' => null, 'source_type' => 'MANUAL', 'verification_status' => 'MANUAL']);
		$result = SalesQualificationScorer::score($this->rodasiLike(), [$manual]);
		$this->assertSame(75, $result['contact_readiness']);
		$prov = $this->genericContact(['channel_provenance' => [
			'email' => ['status' => 'MANUAL'],
			'phone' => ['status' => 'VERIFIED'],
			'contact_form_url' => ['status' => 'VERIFIED']
		]]);
		$result = SalesQualificationScorer::score($this->rodasiLike(), [$prov]);
		$this->assertSame(75, $result['contact_readiness']);
	}

	public function testUnverifiedFormOnlyPrimaryIsNotActionable(): void
	{
		$contact = $this->genericContact([
			'email' => null, 'phone' => null,
			'channel_provenance' => []
		]);
		$result = SalesQualificationScorer::score($this->rodasiLike(), [$contact]);
		$this->assertSame(0, $result['contact_readiness']);
	}

	public function testVerifiedChannelDoesNotVerifyNameOrRole(): void
	{
		$contact = $this->genericContact([
			'first_name' => 'Ana', 'last_name' => 'Pérez',
			'job_title' => 'Gerente de Operaciones',
			'department' => 'operaciones'
		]);
		$result = SalesQualificationScorer::score($this->rodasiLike(), [$contact]);
		$named = $this->contribution($result, 'contact_readiness', 'relevant_named_contact');
		$this->assertLessThan(25, $named['points']);
		$this->assertGreaterThan(0, $named['points']);
	}

	public function testExplicitOwnStockFullIndirectPartialMultilingual(): void
	{
		foreach ([
			'Distribuidora mayorista de repuestos',
			'Wholesale distributor and importer of auto parts',
			'Grossist och importör av reservdelar'
		] as $activity) {
			$company = $this->rodasiLike();
			$company['business_activity'] = $activity;
			$company['research_evidence']['identity_fields'][3]['value'] = $activity;
			$result = SalesQualificationScorer::score($company, []);
			$this->assertLessThan(30, $this->contribution($result, 'business_fit', 'own_inventory')['points'], $activity);
		}
		foreach ([
			'Distribuidora con inventario propio de repuestos',
			'Wholesaler holding its own inventory of auto parts',
			'Grossist med eget lager av reservdelar'
		] as $activity) {
			$company = $this->rodasiLike();
			$company['business_activity'] = $activity;
			$company['research_evidence']['identity_fields'][3]['value'] = $activity;
			$result = SalesQualificationScorer::score($company, []);
			$this->assertSame(30, $this->contribution($result, 'business_fit', 'own_inventory')['points'], $activity);
		}
	}

	public function testGenericSystemsNotConfirmedNeedAndSingularBranch(): void
	{
		$company = $this->rodasiLike();
		$company['research_evidence']['claims'][] = [
			'field' => 'systems',
			'text' => 'Inventory management software and ERP warehouse services, gestión de inventario, lagerhantering',
			'status' => 'verified',
			'source_urls' => ['https://rodasi.example.com/']
		];
		$company['research_evidence']['claims'][] = [
			'field' => 'locations',
			'text' => 'Una sucursal en Santo Domingo, one branch, en filial',
			'status' => 'verified',
			'source_urls' => ['https://rodasi.example.com/']
		];
		$result = SalesQualificationScorer::score($company, []);
		$op = $this->contribution($result, 'business_fit', 'operational_needs');
		$this->assertNotSame('explicit_operational_need', $op['reason_code']);
		$this->assertLessThanOrEqual(5, $op['points']);
		$this->assertSame(0, $this->contribution($result, 'business_fit', 'multi_location')['points']);
	}

	public function testSameFactRewordedDoesNotDoubleCountDistinctDoes(): void
	{
		$company = $this->rodasiLike();
		$company['industry'] = 'Comercio';
		$company['business_activity'] = 'Comercio general';
		$company['research_evidence']['identity_fields'] = [];
		$company['research_evidence']['claims'] = [
			['field' => 'a', 'text' => 'Wholesale distributor', 'status' => 'verified', 'source_urls' => ['https://x.example.com/']],
			['field' => 'b', 'text' => 'Distribuidora mayorista', 'status' => 'verified', 'source_urls' => ['https://x.example.com/']],
			['field' => 'c', 'text' => 'Grossist och distributör', 'status' => 'verified', 'source_urls' => ['https://x.example.com/']]
		];
		$result = SalesQualificationScorer::score($company, []);
		$this->assertSame(0, $this->contribution($result, 'business_fit', 'icp_compatibility')['points']);
		// Distinct fact (branches) still contributes.
		$company['research_evidence']['claims'][] = [
			'field' => 'locations', 'text' => 'Sucursales en dos ciudades',
			'status' => 'verified', 'source_urls' => ['https://x.example.com/']
		];
		$result = SalesQualificationScorer::score($company, []);
		$this->assertSame(5, $this->contribution($result, 'business_fit', 'multi_location')['points']);
	}

	public function testFlatMismatchNotPromotedAndSourceIndexesPreserved(): void
	{
		$company = $this->rodasiLike();
		$company['country'] = 'Panama';
		$company['research_evidence']['claims'][] = [
			'field' => 'products',
			'text' => 'Inventario propio amplio',
			'status' => 'verified',
			'source_indexes' => [1]
		];
		$result = SalesQualificationScorer::score($company, []);
		$this->assertContains('conflicting_evidence', $result['flags']);
		$own = $this->contribution($result, 'business_fit', 'own_inventory');
		$this->assertSame([1], $own['source_indexes']);
		$this->assertContains('https://www.rodasi.example.com/contacto/', $own['source_urls']);
	}

	public function testManualPartialProvenanceDoesNotVerifyOtherChannels(): void
	{
		$contact = $this->genericContact([
			'source_type' => 'MANUAL',
			'verification_status' => 'MANUAL',
			'channel_provenance' => [
				'name' => ['status' => 'MANUAL'],
				'email' => ['status' => 'UNVERIFIED_SUGGESTION']
			]
		]);
		$result = SalesQualificationScorer::score($this->rodasiLike(), [$contact]);
		$this->assertSame(0, $this->contribution($result, 'contact_readiness', 'verified_phone_or_whatsapp')['points']);
		$this->assertSame(0, $this->contribution($result, 'contact_readiness', 'contact_form')['points']);
		$this->assertSame(0, $this->contribution($result, 'contact_readiness', 'primary_actionable_contact')['points']);
	}

	public function testNameAndRoleVerifiedPerField(): void
	{
		$base = $this->genericContact([
			'first_name' => 'Ana', 'last_name' => 'Pérez',
			'job_title' => 'Gerente de Operaciones', 'department' => 'operaciones'
		]);
		$base['channel_provenance']['job_title'] = ['status' => 'OFFICIAL_PUBLISHED'];
		$result = SalesQualificationScorer::score($this->rodasiLike(), [$base]);
		$this->assertSame(18, $this->contribution($result, 'contact_readiness', 'relevant_named_contact')['points']);
		$base['channel_provenance']['name'] = ['status' => 'OFFICIAL_PUBLISHED'];
		$result = SalesQualificationScorer::score($this->rodasiLike(), [$base]);
		$this->assertSame(25, $this->contribution($result, 'contact_readiness', 'relevant_named_contact')['points']);
	}

	public function testSnippetOrderDoesNotChangeFitAndDistinctWarehouseCounts(): void
	{
		$a = SalesQualificationScorer::score($this->rodasiLike(), []);
		$company = $this->rodasiLike();
		$fields = $company['research_evidence']['identity_fields'];
		$company['research_evidence']['identity_fields'] = [$fields[3], $fields[2], $fields[1], $fields[0]];
		$b = SalesQualificationScorer::score($company, []);
		$this->assertSame($a['business_fit'], $b['business_fit']);
		$company = $this->rodasiLike();
		$company['research_evidence']['claims'][] = [
			'field' => 'warehouse', 'text' => 'Centro de distribución regional',
			'status' => 'verified', 'source_urls' => ['https://rodasi.example.com/']
		];
		$result = SalesQualificationScorer::score($company, []);
		$this->assertSame(20, $this->contribution($result, 'business_fit', 'warehouse_distribution')['points']);
	}

	public function testThirdPartyInventoryAndServiceSellingAreNotOwnStock(): void
	{
		foreach ([
			'Tiene inventario de clientes y almacena productos de clientes',
			'Sin inventario propio pero vende productos en stock de terceros',
			'Vende servicios de consultoría'
		] as $activity) {
			$company = $this->rodasiLike();
			$company['industry'] = 'Servicios';
			$company['business_activity'] = $activity;
			$company['research_evidence']['identity_fields'] = [[
				'field' => 'business_activity', 'value' => $activity,
				'state' => 'verified', 'source_urls' => ['https://x.example.com/']
			]];
			$company['research_evidence']['claims'] = [];
			$result = SalesQualificationScorer::score($company, []);
			$this->assertLessThan(30, $this->contribution($result, 'business_fit', 'own_inventory')['points'], $activity);
		}
	}

	public function testMultilingualIndicatorsAndOperationalNeeds(): void
	{
		foreach (['Wholesaler of auto parts', 'Comercializadora de repuestos', 'Detaljhandlare och återförsäljare'] as $activity) {
			$company = $this->rodasiLike();
			$company['business_activity'] = $activity;
			$company['research_evidence']['identity_fields'][3]['value'] = $activity;
			$result = SalesQualificationScorer::score($company, []);
			$this->assertSame(18, $this->contribution($result, 'business_fit', 'own_inventory')['points'], $activity);
		}
		foreach (['Inventario gestionado manualmente', 'Manuell lagerhantering'] as $text) {
			$company = $this->rodasiLike();
			$company['research_evidence']['claims'][] = [
				'field' => 'operations', 'text' => $text, 'status' => 'verified',
				'source_urls' => ['https://rodasi.example.com/']
			];
			$result = SalesQualificationScorer::score($company, []);
			$this->assertSame('explicit_operational_need', $this->contribution($result, 'business_fit', 'operational_needs')['reason_code'], $text);
		}
		$company = $this->rodasiLike();
		$company['research_evidence']['claims'] = [[
			'field' => 'training', 'text' => 'Cursos de Microsoft Excel y un producto agotado',
			'status' => 'verified', 'source_urls' => ['https://rodasi.example.com/']
		]];
		$result = SalesQualificationScorer::score($company, []);
		$this->assertNotSame('explicit_operational_need', $this->contribution($result, 'business_fit', 'operational_needs')['reason_code']);
	}

	public function testStableSourceIndexResolution(): void
	{
		$company = $this->rodasiLike();
		$company['research_evidence']['evidence'] = [
			['index' => 0, 'url' => 'https://rodasi.example.com/', 'source_type' => 'official_website'],
			['index' => 2, 'url' => 'https://rodasi.example.com/almacen', 'source_type' => 'official_website'],
		];
		$company['research_evidence']['claims'] = [[
			'field' => 'products', 'text' => 'Inventario propio amplio',
			'status' => 'verified', 'source_indexes' => [2]
		]];
		$result = SalesQualificationScorer::score($company, []);
		$own = $this->contribution($result, 'business_fit', 'own_inventory');
		$this->assertContains('https://rodasi.example.com/almacen', $own['source_urls']);
	}
	public function testEquivalentCountryNamesAndCodesDoNotConflict(): void
	{
		// Production shape: flat country_code-style value
		// "DO" against verified "Dominican Republic" was
		// penalized as a country conflict.
		foreach ([
			'DO', 'DOM', 'Dominican Republic',
			'República Dominicana', 'Dominikanska republiken',
		] as $flat) {
			$company = $this->rodasiLike();
			$company['country'] = $flat;
			$result = SalesQualificationScorer::score($company, []);
			$this->assertNotContains(
				'conflicting_evidence',
				$result['flags'],
				$flat
			);
		}
		foreach (['ES', 'España', 'Spanien'] as $flat) {
			$company = $this->rodasiLike();
			$company['country'] = $flat;
			$company['research_evidence']['identity_fields'][1]['value']
				= 'Spain';
			$result = SalesQualificationScorer::score($company, []);
			$this->assertNotContains(
				'conflicting_evidence',
				$result['flags'],
				$flat
			);
		}
	}


	public function testCompositeMultilingualCountryAliasesDoNotConflict(): void
	{
		// Exact production Onelux shape: verified
		// "Dominican Republic" against a verified claim
		// "Dominican Republic (República Dominicana)"
		// drew a -20 conflict penalty.
		$base = SalesQualificationScorer::score(
			$this->rodasiLike(),
			[]
		);
		$variants = [
			'DO',
			'DOM',
			'Dominican Republic',
			'República Dominicana',
			'Dominikanska republiken',
			'Dominican Republic (República Dominicana)',
			'República Dominicana (Dominican Republic)',
			'Dominican Republic / República Dominicana',
			'Dominican Republic (DO)',
			'República Dominicana (DOM)',
			'Dominican Republic — República Dominicana',
			'  DOMINICAN   REPUBLIC  (  REPÚBLICA DOMINICANA ) ',
			'dominican republic - republica dominicana',
		];
		foreach ($variants as $variant) {
			// As the flat structured value.
			$company = $this->rodasiLike();
			$company['country'] = $variant;
			$result = SalesQualificationScorer::score(
				$company,
				[]
			);
			$this->assertNotContains(
				'conflicting_evidence',
				$result['flags'],
				'flat: ' . $variant
			);
			$this->assertSame(
				$base['business_fit'],
				$result['business_fit'],
				'fit: ' . $variant
			);
			$this->assertSame(
				$base['contact_readiness'],
				$result['contact_readiness'],
				'readiness: ' . $variant
			);
			// As an additional verified claim.
			$company = $this->rodasiLike();
			$company['country'] = 'DO';
			$company['research_evidence']['claims'][] = [
				'field' => 'country',
				'text' => 'Verified country: ' . $variant,
				'status' => 'verified',
				'source_urls' => [
					'https://rodasi.example.com/'
				]
			];
			$result = SalesQualificationScorer::score(
				$company,
				[]
			);
			$this->assertNotContains(
				'conflicting_evidence',
				$result['flags'],
				'claim: ' . $variant
			);
			$this->assertSame(
				$base['evidence_confidence'],
				$result['evidence_confidence'],
				'confidence: ' . $variant
			);
			// As the verified identity value itself.
			$company = $this->rodasiLike();
			$company['country'] = 'DO';
			$company['research_evidence']
				['identity_fields'][1]['value'] = $variant;
			$result = SalesQualificationScorer::score(
				$company,
				[]
			);
			$this->assertNotContains(
				'conflicting_evidence',
				$result['flags'],
				'identity: ' . $variant
			);
		}
	}

	public function testCompositeAliasesForOtherCountries(): void
	{
		foreach ([
			['Sweden', 'Sweden (Sverige)'],
			['Sweden', 'Sverige (SE)'],
			['Sweden', 'Suecia / Sverige'],
			['Sweden', 'SWE'],
			['Spain', 'Spain (España)'],
			['Spain', 'España (ESP)'],
			['Spain', 'Spanien — España'],
			['Spain', '  ESPAÑA  '],
		] as [$verified, $flat]) {
			$company = $this->rodasiLike();
			$company['country'] = $flat;
			$company['research_evidence']
				['identity_fields'][1]['value'] = $verified;
			$result = SalesQualificationScorer::score(
				$company,
				[]
			);
			$this->assertNotContains(
				'conflicting_evidence',
				$result['flags'],
				$verified . ' vs ' . $flat
			);
		}
	}

	public function testAmbiguousAndUnknownCountriesDoNotConflict(): void
	{
		// A composite naming two different countries is
		// ambiguous: never silently the first country, and
		// not a verified contradiction by itself.
		foreach ([
			'Dominican Republic / Spain',
			'Dominican Republic (España)',
			'Atlantis',
			'Dominican Republic (Caribbean)',
		] as $value) {
			$company = $this->rodasiLike();
			$company['country'] = $value;
			$result = SalesQualificationScorer::score(
				$company,
				[]
			);
			$this->assertNotContains(
				'conflicting_evidence',
				$result['flags'],
				'flat: ' . $value
			);
			$company = $this->rodasiLike();
			$company['country'] = 'DO';
			$company['research_evidence']['claims'][] = [
				'field' => 'country',
				'text' => 'Verified country: ' . $value,
				'status' => 'verified',
				'source_urls' => [
					'https://directory.example.net/rodasi'
				]
			];
			$result = SalesQualificationScorer::score(
				$company,
				[]
			);
			$this->assertNotContains(
				'conflicting_evidence',
				$result['flags'],
				'claim: ' . $value
			);
		}
	}

	public function testGenuineCountryConflictCountedOnceAcrossPaths(): void
	{
		// The same DO-vs-ES conflict reaches the scorer via
		// verified values and via the flat structured field:
		// one penalty, one conflict detail.
		$company = $this->rodasiLike();
		$company['country'] = 'Spain';
		$company['research_evidence']['claims'][] = [
			'field' => 'country',
			'text' => 'Verified country: España',
			'status' => 'verified',
			'source_urls' => [
				'https://directory.example.net/rodasi'
			]
		];
		$result = SalesQualificationScorer::score($company, []);
		$this->assertContains(
			'conflicting_evidence',
			$result['flags']
		);
		$penalty = $this->contribution(
			$result,
			'evidence_confidence',
			'conflict_penalty'
		);
		$this->assertSame(-10, $penalty['points']);
		$this->assertCount(1, $penalty['conflicts']);
		$this->assertSame(
			'country',
			$penalty['conflicts'][0]['field']
		);
		// Contribution invariants and dimension totals.
		$totals = [];
		foreach ($result['contributions'] as $item) {
			if ($item['kind'] === 'normal') {
				$this->assertGreaterThanOrEqual(
					0,
					$item['points']
				);
				$this->assertLessThanOrEqual(
					$item['max_points'],
					$item['points']
				);
			}
			$totals[$item['dimension']] =
				($totals[$item['dimension']] ?? 0)
				+ $item['points'];
		}
		$this->assertSame(
			$result['business_fit'],
			$totals['business_fit']
		);
		$this->assertSame(
			$result['evidence_confidence'],
			$totals['evidence_confidence']
		);
		$this->assertSame(
			$result['contact_readiness'],
			$totals['contact_readiness']
		);
	}

	public function testGenuineCountryConflictKeepsPenaltyWithValuesAndSources(): void
	{
		$company = $this->rodasiLike();
		$company['country'] = 'DO';
		$company['research_evidence']['claims'][] = [
			'field' => 'country',
			'text' => 'Verified country: Spain',
			'status' => 'verified',
			'source_urls' => ['https://directory.example.net/rodasi']
		];
		$result = SalesQualificationScorer::score($company, []);
		$this->assertContains('conflicting_evidence', $result['flags']);
		$penalty = $this->contribution(
			$result,
			'evidence_confidence',
			'conflict_penalty'
		);
		$this->assertSame('penalty', $penalty['kind']);
		$this->assertLessThan(0, $penalty['points']);
		$this->assertSame(0, $penalty['max_points']);
		$this->assertNotEmpty($penalty['conflicts']);
		$values = $penalty['conflicts'][0]['values'];
		$this->assertContains('Dominican Republic', $values);
		$this->assertContains('Spain', $values);
		$this->assertContains(
			'https://directory.example.net/rodasi',
			$penalty['conflicts'][0]['source_urls']
		);
	}

	public function testUnknownEvidenceDoesNotContradictVerifiedCountry(): void
	{
		$company = $this->rodasiLike();
		$company['country'] = 'DO';
		$company['research_evidence']['claims'][] = [
			'field' => 'country',
			'text' => 'Country unknown',
			'status' => 'unknown',
			'source_urls' => []
		];
		$result = SalesQualificationScorer::score($company, []);
		$this->assertNotContains(
			'conflicting_evidence',
			$result['flags']
		);
	}

	public function testSocialProfilesAreNotOfficialWebsiteSources(): void
	{
		// Production shape: Instagram/Facebook counted among
		// the "official" website sources.
		$company = $this->oneluxLike();
		$company['research_evidence']['evidence'] = [
			[
				'url' => 'https://onelux.example.com/contactos',
				'source_type' => 'official_website'
			],
			[
				'url' => 'https://www.facebook.com/onelux',
				'source_type' => 'official_social'
			],
			[
				'url' => 'https://www.instagram.com/onelux',
				'source_type' => 'official'
			],
			[
				'url' => 'https://www.linkedin.com/company/onelux',
				'source_type' => 'external'
			],
			[
				'url' => 'https://partner.example.net/onelux',
				'source_type' => 'official'
			],
			[
				'url' => 'https://spam.example.net/onelux',
				'source_type' => 'unverified'
			],
		];
		$result = SalesQualificationScorer::score($company, []);
		$sources = $this->contribution(
			$result,
			'evidence_confidence',
			'official_sources'
		);
		$byUrl = [];
		foreach ($sources['sources'] as $source) {
			$byUrl[$source['url']] = $source['classification'];
		}
		$this->assertSame(
			'official_website',
			$byUrl['https://onelux.example.com/contactos']
		);
		$this->assertSame(
			'official_social',
			$byUrl['https://www.facebook.com/onelux']
		);
		$this->assertSame(
			'official_social',
			$byUrl['https://www.instagram.com/onelux']
		);
		// No demonstrated association: independent external.
		$this->assertSame(
			'external',
			$byUrl['https://www.linkedin.com/company/onelux']
		);
		// Declared official never promotes an external domain
		// to a corporate website page.
		$this->assertSame(
			'external',
			$byUrl['https://partner.example.net/onelux']
		);
		$this->assertSame(
			'unverified',
			$byUrl['https://spam.example.net/onelux']
		);
		// The fixture identity evidence adds a second
		// official website page; social profiles never
		// inflate the website count.
		$this->assertStringContainsString(
			'Official website sources: 2',
			$sources['evidence']
		);
		$this->assertStringContainsString(
			'official social sources: 2',
			$sources['evidence']
		);
		// 2 website (16) + corroborated social bonus (3).
		$this->assertSame(19, $sources['points']);
	}

	public function testContributionInvariantsAndDimensionTotals(): void
	{
		$contacts = [[
			'email' => 'ventas@rodasi.example.com',
			'phone' => '8095550100',
			'whatsapp' => '8095550100',
			'contact_form_url' => 'https://rodasi.example.com/contacto',
			'is_primary' => true,
			'channel_provenance' => [
				'email' => ['status' => 'OFFICIAL_PUBLISHED'],
				'phone' => ['status' => 'OFFICIAL_PUBLISHED'],
				'whatsapp' => ['status' => 'OFFICIAL_PUBLISHED'],
				'contact_form_url' => [
					'status' => 'OFFICIAL_PUBLISHED'
				],
			],
		]];
		foreach ([
			$this->rodasiLike(),
			$this->proAmericanLike(),
			$this->oneluxLike(),
		] as $company) {
			$result = SalesQualificationScorer::score(
				$company,
				$contacts
			);
			$totals = [];
			foreach ($result['contributions'] as $item) {
				if ($item['kind'] === 'normal') {
					$this->assertGreaterThanOrEqual(
						0,
						$item['points']
					);
					$this->assertLessThanOrEqual(
						$item['max_points'],
						$item['points'],
						$item['dimension'] . '/' . $item['criterion']
					);
				} else {
					$this->assertSame(0, $item['max_points']);
					if (
						$item['kind'] === 'penalty'
						|| $item['kind'] === 'cap'
					) {
						$this->assertLessThanOrEqual(
							0,
							$item['points']
						);
					}
				}
				$totals[$item['dimension']] =
					($totals[$item['dimension']] ?? 0)
					+ $item['points'];
			}
			$this->assertSame(
				$result['business_fit'],
				$totals['business_fit']
			);
			$this->assertSame(
				$result['evidence_confidence'],
				$totals['evidence_confidence']
			);
			$this->assertSame(
				$result['contact_readiness'],
				$totals['contact_readiness']
			);
		}
	}
}
