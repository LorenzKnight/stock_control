<?php

use App\AiSales\SalesContactDiscoveryEndpoint;
use App\AiSales\SalesContactDiscoveryJobProcessor;
use App\AiSales\SalesContactDiscoveryJobRepository;
use App\AiSales\SalesContactRepository;
use App\AiSales\SalesContactService;
use PHPUnit\Framework\TestCase;

/**
 * Phase 2 verified contact discovery: persistence
 * deduplication/merge/ranking/preservation, evidence URL
 * extraction and the job public view. Uses an in-memory
 * repository fake; PostgreSQL job claiming/fencing is
 * covered by the integration suite pattern.
 */
final class SalesContactDiscoveryTest extends TestCase
{
	private function fakeRepository(
		array $rows = []
	): SalesContactRepository {
		return new class($rows)
			extends SalesContactRepository {
			public array $rows;
			private int $nextId = 1000;

			public function __construct(array $rows)
			{
				$this->rows = $rows;
				foreach ($rows as $row) {
					$this->nextId = max(
						$this->nextId,
						(int)$row['sales_contact_id'] + 1
					);
				}
			}

			public function findByCompanyId(
				int $salesCompanyId,
				string $search = ''
			): array {
				return [
					'success' => true,
					'data' => array_values($this->rows),
				];
			}

			public function create(array $data): int
			{
				$id = $this->nextId++;
				$data['sales_contact_id'] = $id;
				$this->rows[] = $data;
				return $id;
			}

			public function update(
				int $salesContactId,
				array $data
			): void {
				foreach ($this->rows as &$row) {
					if (
						(int)$row['sales_contact_id'] ===
							$salesContactId
					) {
						$row = array_merge($row, $data);
					}
				}
				unset($row);
			}
		};
	}

	private function existingRow(
		array $overrides = []
	): array {
		return array_merge(
			[
				'sales_contact_id' => 10,
				'sales_company_id' => 77,
				'first_name' => 'Ana',
				'last_name' => 'Ruiz',
				'job_title' => 'Purchasing Manager',
				'email' => 'ana@example.com',
				'phone' => null,
				'linkedin_url' => null,
				'source_url' => null,
				'source_type' => 'COMPANY_WEBSITE',
				'language' => 'es',
				'is_primary' => false,
				'do_not_contact' => false,
				'contact_type' => 'named_person',
				'department' => 'purchasing',
				'whatsapp' => null,
				'contact_form_url' => null,
				'verification_status' => 'UNVERIFIED',
				'confidence_score' => 40,
				'relevance_score' => 50,
				'evidence' => null,
				'discovered_at' => null,
			],
			$overrides
		);
	}

	public function testCreatesVerifiedAndGenericContactsAndRanksPrimaryByRelevance(): void
	{
		$repository = $this->fakeRepository();
		$service = new SalesContactService($repository);

		$result = $service->persistDiscoveredContacts(
			77,
			[
				[
					'name' => 'Luis Pena',
					'job_title' => 'Warehouse Lead',
					'email' => 'LUIS@example.com',
					'source_url' =>
						'https://example.com/contacto',
					'source_type' => 'COMPANY_WEBSITE',
					'contact_type' => 'named_person',
					'department' => 'inventory_warehouse',
					'verification_status' =>
						'OFFICIAL_PUBLISHED',
					// Relevance and confidence are
					// independent: this contact wins
					// primary on relevance despite
					// lower confidence.
					'confidence_score' => 60,
					'relevance_score' => 95,
					'evidence' => [
						'Published on official contact page',
						'Role matches inventory',
					],
					'discovered_at' =>
						'2026-12-22T10:00:00Z',
				],
				[
					'first_name' => '',
					'email' => 'info@example.com',
					'contact_type' => 'generic_corporate',
					'department' => 'generic',
					'verification_status' =>
						'EXTERNALLY_CORROBORATED',
					'confidence_score' => 99,
					'relevance_score' => 30,
				],
				[
					'first_name' => '',
					'contact_form_url' =>
						'https://example.com/contacto',
					'contact_type' => 'contact_form',
					'department' => 'purchasing',
					'verification_status' =>
						'OFFICIAL_PUBLISHED',
					'confidence_score' => 90,
					'relevance_score' => 80,
				],
			],
			1
		);

		$this->assertSame(3, $result['created']);
		$this->assertSame(0, $result['updated']);
		$this->assertSame(0, $result['skipped']);

		$luis = $repository->rows[0];
		$this->assertSame('Luis', $luis['first_name']);
		$this->assertSame('Pena', $luis['last_name']);
		$this->assertSame(
			'luis@example.com',
			$luis['email']
		);
		$this->assertSame(
			'OFFICIAL_PUBLISHED',
			$luis['verification_status']
		);
		$this->assertStringContainsString(
			"official contact page\nRole matches",
			$luis['evidence']
		);
		$this->assertTrue($luis['is_primary']);
		$this->assertSame(
			$luis['sales_contact_id'],
			$result['primary_contact_id']
		);
		$this->assertFalse(
			$repository->rows[1]['is_primary']
		);
		$this->assertSame(
			'EXTERNALLY_CORROBORATED',
			$repository->rows[1]['verification_status']
		);
	}

	public function testDedupesByEmailMergesMissingAndUpgradesVerification(): void
	{
		$repository = $this->fakeRepository([
			$this->existingRow(),
		]);
		$service = new SalesContactService($repository);

		$result = $service->persistDiscoveredContacts(
			77,
			[
				[
					'first_name' => 'Ana',
					'last_name' => 'Ruiz',
					// Must not overwrite existing title.
					'job_title' => 'CEO',
					'email' => 'ANA@example.com',
					'whatsapp' => '+1 809 555 0100',
					'verification_status' =>
						'OFFICIAL_PUBLISHED',
					'confidence_score' => 90,
					'relevance_score' => 85,
					'evidence' => ['Official page'],
				],
				// Same batch duplicate: merges into the
				// same row, creates nothing new.
				[
					'email' => 'ana@example.com',
					'phone' => '+18095550100',
					'verification_status' =>
						'UNVERIFIED_SUGGESTION',
				],
			],
			1
		);

		$this->assertSame(0, $result['created']);
		$this->assertSame(2, $result['updated']);
		$this->assertCount(1, $repository->rows);

		$row = $repository->rows[0];
		$this->assertSame(
			'Purchasing Manager',
			$row['job_title']
		);
		$this->assertSame(
			'+1 809 555 0100',
			$row['whatsapp']
		);
		$this->assertSame('+18095550100', $row['phone']);
		// Upgraded once, never downgraded by the second,
		// weaker sighting.
		$this->assertSame(
			'OFFICIAL_PUBLISHED',
			$row['verification_status']
		);
		$this->assertSame(85, $row['relevance_score']);
		$this->assertTrue($row['is_primary']);
	}

	public function testManualContactAndExistingPrimaryArePreserved(): void
	{
		$repository = $this->fakeRepository([
			$this->existingRow([
				'source_type' => 'MANUAL',
				'verification_status' => 'MANUAL',
				'confidence_score' => 100,
				'relevance_score' => 70,
				'evidence' => 'Confirmed by phone',
				'is_primary' => true,
			]),
		]);
		$service = new SalesContactService($repository);

		$result = $service->persistDiscoveredContacts(
			77,
			[
				[
					'email' => 'ana@example.com',
					'phone' => '+18095550199',
					'verification_status' =>
						'UNVERIFIED_SUGGESTION',
					'confidence_score' => 10,
					'relevance_score' => 10,
					'evidence' => ['Weak guess'],
				],
				[
					'first_name' => 'New',
					'email' => 'new@example.com',
					'verification_status' =>
						'OFFICIAL_PUBLISHED',
					'confidence_score' => 95,
					'relevance_score' => 99,
				],
			],
			1
		);

		$this->assertSame(1, $result['created']);
		$manual = $repository->rows[0];
		// Manual contacts are preserved exactly:
		// discovery fills nothing on a manual row.
		$this->assertNull($manual['phone']);
		$this->assertSame(
			'MANUAL',
			$manual['verification_status']
		);
		$this->assertSame(100, $manual['confidence_score']);
		$this->assertSame(70, $manual['relevance_score']);
		$this->assertSame(
			'Confirmed by phone',
			$manual['evidence']
		);
		// Existing primary is never unset, even for a
		// higher-relevance newcomer.
		$this->assertTrue($manual['is_primary']);
		$this->assertFalse(
			$repository->rows[1]['is_primary']
		);
		$this->assertSame(
			10,
			$result['primary_contact_id']
		);
	}

	public function testSharedPhoneDoesNotMergeDifferentPeople(): void
	{
		$repository = $this->fakeRepository([
			$this->existingRow([
				'email' => null,
				'phone' => '+1 (809) 555-0100',
			]),
		]);
		$service = new SalesContactService($repository);

		$result = $service->persistDiscoveredContacts(
			77,
			[
				[
					'first_name' => 'Carlos',
					'last_name' => 'Diaz',
					// Same switchboard, different person.
					'phone' => '18095550100',
					'verification_status' =>
						'OFFICIAL_PUBLISHED',
					'relevance_score' => 60,
					'confidence_score' => 80,
				],
				[
					'first_name' => 'Ana',
					'last_name' => 'Ruiz',
					// Same person, WhatsApp formatting
					// differs: dedupes by digits.
					'whatsapp' => '1-809-555-0100',
					'verification_status' =>
						'OFFICIAL_PUBLISHED',
					'relevance_score' => 90,
					'confidence_score' => 85,
				],
			],
			1
		);

		$this->assertSame(1, $result['created']);
		$this->assertSame(1, $result['updated']);
		$this->assertCount(2, $repository->rows);
		$this->assertSame(
			'1-809-555-0100',
			$repository->rows[0]['whatsapp']
		);
	}

	public function testRejectedDoNotContactAndChannelLessAreSkipped(): void
	{
		$repository = $this->fakeRepository([
			$this->existingRow([
				'verification_status' => 'REJECTED',
			]),
			$this->existingRow([
				'sales_contact_id' => 11,
				'first_name' => 'Bob',
				'email' => 'bob@example.com',
				'do_not_contact' => true,
			]),
		]);
		$service = new SalesContactService($repository);

		$result = $service->persistDiscoveredContacts(
			77,
			[
				[
					'email' => 'ana@example.com',
					'phone' => '+18095550111',
				],
				[
					'email' => 'bob@example.com',
					'phone' => '+18095550222',
				],
				[
					'first_name' => 'No',
					'last_name' => 'Channel',
				],
				[
					// Invalid email dropped, WhatsApp
					// keeps the contact; agent MANUAL
					// claim is downgraded.
					'first_name' => 'Wanda',
					'email' => 'not-an-email',
					'whatsapp' => '+18095550333',
					'verification_status' => 'MANUAL',
					'relevance_score' => 55,
					'confidence_score' => 70,
				],
			],
			1
		);

		$this->assertSame(1, $result['created']);
		$this->assertSame(0, $result['updated']);
		$this->assertSame(3, $result['skipped']);
		$this->assertNull($repository->rows[0]['phone']);
		$this->assertNull($repository->rows[1]['phone']);

		$wanda = $repository->rows[2];
		$this->assertNull($wanda['email']);
		$this->assertSame(
			'UNVERIFIED_SUGGESTION',
			$wanda['verification_status']
		);
		// An unverified suggestion is never promoted
		// to the actionable primary target.
		$this->assertFalse($wanda['is_primary']);
		$this->assertNull($result['primary_contact_id']);
	}


	public function testManualDiscoveryEligibilityWithoutQualification(): void
	{
		// STALE historical qualification, LOW and
		// not-yet-qualified prospects are all eligible
		// for explicit manual contact discovery.
		foreach (
			[
				[
					'company_name' => 'Rodasi',
					'website' => 'https://rodasi.net',
					'qualification_status' => 'COMPLETED',
					'qualification_level' => 'HIGH',
				],
				[
					'company_name' => 'Pro American',
					'domain' => 'proamericanvdsrl.com',
					'qualification_status' => 'PENDING',
					'qualification_level' => null,
				],
				[
					'company_name' => 'Onelux',
					'website' => 'https://oneluxcar.com',
					'qualification_status' => 'COMPLETED',
					'qualification_level' => 'LOW',
				],
				[
					'company_name' => 'Acme',
					'country' => 'Dominican Republic',
					'industry' => 'Auto parts',
					'qualification_status' => 'FAILED',
				],
			] as $company
		) {
			SalesContactDiscoveryEndpoint::assertManualEligibility(
				$company
			);
			$this->addToAssertionCount(1);
		}

		$this->expectException(DomainException::class);
		SalesContactDiscoveryEndpoint::assertManualEligibility(
			['company_name' => 'Acme']
		);
	}

	public function testOfficialEmailDoesNotVerifyUnverifiedPhone(): void
	{
		$repository = $this->fakeRepository([
			$this->existingRow([
				'email' => 'ventas@example.com',
				'phone' => '+18095550100',
				'job_title' => 'Sales Manager',
				'source_url' =>
					'https://directorio.example/acme',
				'source_type' => 'WEB',
				'verification_status' =>
					'UNVERIFIED_SUGGESTION',
				'evidence' => 'Directory listing',
			]),
		]);
		$service = new SalesContactService($repository);

		$result = $service->persistDiscoveredContacts(
			77,
			[
				[
					'email' => 'ventas@example.com',
					'phone' => '+18095550100',
					'job_title' => 'Sales Manager',
					'source_url' =>
						'https://example.com/contacto',
					'source_type' => 'COMPANY_WEBSITE',
					'verification_status' =>
						'OFFICIAL_PUBLISHED',
					'confidence_score' => 95,
					'relevance_score' => 58,
					'evidence' => ['Official contact page'],
					'channel_provenance' => [
						'email' => [
							'verification_status' =>
								'OFFICIAL_PUBLISHED',
							'source_url' =>
								'https://example.com/contacto',
							'source_type' =>
								'COMPANY_WEBSITE',
							'confidence_score' => 95,
						],
						'phone' => [
							'verification_status' =>
								'UNVERIFIED_SUGGESTION',
							'source_url' =>
								'https://directorio.example/acme',
							'source_type' => 'WEB',
							'confidence_score' => 40,
						],
						'job_title' => [
							'verification_status' =>
								'UNVERIFIED_SUGGESTION',
							'source_url' =>
								'https://directorio.example/acme',
							'source_type' => 'WEB',
							'confidence_score' => 40,
						],
					],
				],
			],
			1
		);

		$this->assertSame(1, $result['updated']);
		$row = $repository->rows[0];
		$this->assertSame(
			'OFFICIAL_PUBLISHED',
			$row['verification_status']
		);
		// Headline status pairs with ITS source, never
		// the unrelated historical directory URL.
		$this->assertSame(
			'https://example.com/contacto',
			$row['source_url']
		);
		$provenance = json_decode(
			$row['channel_provenance'],
			true
		);
		$this->assertSame(
			'OFFICIAL_PUBLISHED',
			$provenance['email']['verification_status']
		);
		$this->assertSame(
			'UNVERIFIED_SUGGESTION',
			$provenance['phone']['verification_status']
		);
		$this->assertSame(
			'https://directorio.example/acme',
			$provenance['phone']['source_url']
		);
		$this->assertSame(
			'UNVERIFIED_SUGGESTION',
			$provenance['job_title']['verification_status']
		);
		// Historical evidence is preserved, not replaced.
		$this->assertStringContainsString(
			'Directory listing',
			$row['evidence']
		);
		$this->assertStringContainsString(
			'Official contact page',
			$row['evidence']
		);
	}

	public function testWeakerEvidenceDoesNotContaminateVerified(): void
	{
		$repository = $this->fakeRepository([
			$this->existingRow([
				'email' => 'ventas@example.com',
				'phone' => null,
				'source_url' =>
					'https://example.com/contacto',
				'verification_status' =>
					'OFFICIAL_PUBLISHED',
				'confidence_score' => 95,
				'channel_provenance' => json_encode([
					'email' => [
						'verification_status' =>
							'OFFICIAL_PUBLISHED',
						'source_url' =>
							'https://example.com/contacto',
						'source_type' =>
							'COMPANY_WEBSITE',
						'confidence_score' => 95,
					],
				]),
			]),
		]);
		$service = new SalesContactService($repository);

		$service->persistDiscoveredContacts(
			77,
			[
				[
					'email' => 'ventas@example.com',
					'phone' => '+18095550100',
					'verification_status' =>
						'UNVERIFIED_SUGGESTION',
					'confidence_score' => 30,
					'relevance_score' => 58,
					'channel_provenance' => [
						'email' => [
							'verification_status' =>
								'UNVERIFIED_SUGGESTION',
							'source_url' =>
								'https://directorio.example/x',
							'source_type' => 'WEB',
							'confidence_score' => 30,
						],
						'phone' => [
							'verification_status' =>
								'UNVERIFIED_SUGGESTION',
							'source_url' =>
								'https://directorio.example/x',
							'source_type' => 'WEB',
							'confidence_score' => 30,
						],
					],
				],
			],
			1
		);

		$row = $repository->rows[0];
		$this->assertSame(
			'OFFICIAL_PUBLISHED',
			$row['verification_status']
		);
		$this->assertSame(
			'https://example.com/contacto',
			$row['source_url']
		);
		$this->assertSame(95, $row['confidence_score']);
		$provenance = json_decode(
			$row['channel_provenance'],
			true
		);
		$this->assertSame(
			'OFFICIAL_PUBLISHED',
			$provenance['email']['verification_status']
		);
		$this->assertSame(
			'UNVERIFIED_SUGGESTION',
			$provenance['phone']['verification_status']
		);
	}


	public function testVerifiedIdentityAloneDoesNotPromoteUnverifiedChannel(): void
	{
		$repository = $this->fakeRepository();
		$service = new SalesContactService($repository);
		$provenance = static fn (
			string $status,
			string $url
		): array => [
			'verification_status' => $status,
			'source_url' => $url,
			'source_type' => 'COMPANY_WEBSITE',
			'confidence_score' => 90,
		];

		$result = $service->persistDiscoveredContacts(
			77,
			[
				[
					// Verified name/title/LinkedIn, but
					// every actionable channel is only
					// an unverified suggestion.
					'first_name' => 'Ana',
					'last_name' => 'Ruiz',
					'job_title' => 'Purchasing Manager',
					'email' => 'ana@example.com',
					'phone' => '+18095550100',
					'linkedin_url' =>
						'https://www.linkedin.com/in/ana-ruiz',
					'verification_status' =>
						'OFFICIAL_PUBLISHED',
					'confidence_score' => 95,
					'relevance_score' => 99,
					'channel_provenance' => [
						'name' => $provenance(
							'OFFICIAL_PUBLISHED',
							'https://example.com/equipo'
						),
						'job_title' => $provenance(
							'OFFICIAL_PUBLISHED',
							'https://example.com/equipo'
						),
						'linkedin_url' => $provenance(
							'EXTERNALLY_CORROBORATED',
							'https://www.linkedin.com/in/ana-ruiz'
						),
						'email' => $provenance(
							'UNVERIFIED_SUGGESTION',
							'https://directorio.example/ana'
						),
						'phone' => $provenance(
							'UNVERIFIED_SUGGESTION',
							'https://directorio.example/ana'
						),
					],
				],
				[
					// Lower relevance, but WhatsApp is
					// independently verified: this is
					// the automatic primary.
					'whatsapp' => '+18095550200',
					'contact_type' => 'whatsapp',
					'verification_status' =>
						'EXTERNALLY_CORROBORATED',
					'confidence_score' => 70,
					'relevance_score' => 40,
					'channel_provenance' => [
						'whatsapp' => $provenance(
							'EXTERNALLY_CORROBORATED',
							'https://example.com/contacto'
						),
					],
				],
			],
			1
		);

		$this->assertFalse($repository->rows[0]['is_primary']);
		$this->assertTrue($repository->rows[1]['is_primary']);
		$this->assertSame(
			$repository->rows[1]['sales_contact_id'],
			$result['primary_contact_id']
		);
	}

	public function testVerifiedContactFormAloneIsActionablePrimary(): void
	{
		$repository = $this->fakeRepository();
		$service = new SalesContactService($repository);

		$result = $service->persistDiscoveredContacts(
			77,
			[[
				'contact_form_url' =>
					'https://example.com/contacto',
				'contact_type' => 'contact_form',
				'verification_status' =>
					'OFFICIAL_PUBLISHED',
				'relevance_score' => 50,
				'channel_provenance' => [
					'contact_form_url' => [
						'verification_status' =>
							'OFFICIAL_PUBLISHED',
						'source_url' =>
							'https://example.com/contacto',
						'source_type' =>
							'COMPANY_WEBSITE',
						'confidence_score' => 90,
					],
				],
			]],
			1
		);

		$this->assertTrue($repository->rows[0]['is_primary']);
		$this->assertSame(
			$repository->rows[0]['sales_contact_id'],
			$result['primary_contact_id']
		);
	}

	public function testManualPrimaryPreservedAndDoNotContactNotActionable(): void
	{
		// Manually selected primary with an unverified
		// channel stays primary; discovery does not
		// reclassify that channel as verified.
		$repository = $this->fakeRepository([
			$this->existingRow([
				'source_type' => 'MANUAL',
				'verification_status' => 'MANUAL',
				'is_primary' => true,
				'channel_provenance' => json_encode([
					'name' => [
						'verification_status' => 'MANUAL',
						'source_url' => null,
						'source_type' => 'MANUAL',
						'confidence_score' => 100,
					],
					'email' => [
						'verification_status' =>
							'UNVERIFIED_SUGGESTION',
						'source_url' => null,
						'source_type' => 'WEB',
						'confidence_score' => 40,
					],
				]),
			]),
		]);
		$service = new SalesContactService($repository);
		$result = $service->persistDiscoveredContacts(
			77,
			[[
				'email' => 'ventas@example.com',
				'verification_status' =>
					'OFFICIAL_PUBLISHED',
				'relevance_score' => 99,
			]],
			1
		);
		$this->assertTrue($repository->rows[0]['is_primary']);
		$this->assertFalse($repository->rows[1]['is_primary']);
		$this->assertSame(10, $result['primary_contact_id']);
		$provenance = json_decode(
			$repository->rows[0]['channel_provenance'],
			true
		);
		$this->assertSame(
			'UNVERIFIED_SUGGESTION',
			$provenance['email']['verification_status']
		);

		// A do_not_contact primary is preserved as a
		// flag but is never the actionable target, and
		// no second primary is promoted beside it.
		$repository = $this->fakeRepository([
			$this->existingRow([
				'is_primary' => true,
				'do_not_contact' => true,
				'verification_status' =>
					'OFFICIAL_PUBLISHED',
			]),
		]);
		$service = new SalesContactService($repository);
		$result = $service->persistDiscoveredContacts(
			77,
			[[
				'email' => 'ventas@example.com',
				'verification_status' =>
					'OFFICIAL_PUBLISHED',
				'relevance_score' => 99,
			]],
			1
		);
		$this->assertTrue($repository->rows[0]['is_primary']);
		$this->assertFalse($repository->rows[1]['is_primary']);
		$this->assertNull($result['primary_contact_id']);
	}

	public function testNameProvenanceOnlyForRetainedName(): void
	{
		$repository = $this->fakeRepository([
			$this->existingRow(),
		]);
		$service = new SalesContactService($repository);

		$service->persistDiscoveredContacts(
			77,
			[
				[
					// Same email, different person: the
					// retained name stays Ana Ruiz, so
					// Carlos Diaz name provenance must
					// not be applied to her. The email
					// channel itself is verified.
					'first_name' => 'Carlos',
					'last_name' => 'Diaz',
					'email' => 'ana@example.com',
					'verification_status' =>
						'OFFICIAL_PUBLISHED',
					'relevance_score' => 80,
					'channel_provenance' => [
						'name' => [
							'verification_status' =>
								'OFFICIAL_PUBLISHED',
							'source_url' =>
								'https://example.com/equipo',
							'source_type' =>
								'COMPANY_WEBSITE',
							'confidence_score' => 95,
						],
						'email' => [
							'verification_status' =>
								'OFFICIAL_PUBLISHED',
							'source_url' =>
								'https://example.com/contacto',
							'source_type' =>
								'COMPANY_WEBSITE',
							'confidence_score' => 95,
						],
					],
				],
			],
			1
		);

		$row = $repository->rows[0];
		$this->assertSame('Ana', $row['first_name']);
		$this->assertSame('Ruiz', $row['last_name']);
		$provenance = json_decode(
			$row['channel_provenance'],
			true
		);
		$this->assertSame(
			'OFFICIAL_PUBLISHED',
			$provenance['email']['verification_status']
		);
		$this->assertNotSame(
			'OFFICIAL_PUBLISHED',
			$provenance['name']['verification_status']
				?? null
		);
		$this->assertTrue($row['is_primary']);

		// Matching retained name: provenance applies.
		$service->persistDiscoveredContacts(
			77,
			[
				[
					'first_name' => 'Ana',
					'last_name' => 'Ruiz',
					'email' => 'ana@example.com',
					'verification_status' =>
						'OFFICIAL_PUBLISHED',
					'channel_provenance' => [
						'name' => [
							'verification_status' =>
								'OFFICIAL_PUBLISHED',
							'source_url' =>
								'https://example.com/equipo',
							'source_type' =>
								'COMPANY_WEBSITE',
							'confidence_score' => 95,
						],
						'email' => [
							'verification_status' =>
								'OFFICIAL_PUBLISHED',
							'source_url' =>
								'https://example.com/contacto',
							'source_type' =>
								'COMPANY_WEBSITE',
							'confidence_score' => 95,
						],
					],
				],
			],
			1
		);
		$provenance = json_decode(
			$repository->rows[0]['channel_provenance'],
			true
		);
		$this->assertSame(
			'OFFICIAL_PUBLISHED',
			$provenance['name']['verification_status']
		);
	}

	public function testEvidenceUrlsOnlyOfficialSources(): void
	{
		$urls = SalesContactDiscoveryJobProcessor::evidenceUrls(
			[
				'research_evidence' => json_encode([
					'evidence' => [
						[
							'url' =>
								'https://example.com/contacto',
							'source_type' =>
								'official_website',
						],
						[
							'url' =>
								'https://directory.example/x',
							'source_type' => 'directory',
						],
					],
					'claims' => [
						[
							'strength' => 'official',
							'source_urls' => [
								'https://example.com/',
								'javascript:alert(1)',
							],
						],
						[
							'strength' => 'external',
							'source_urls' => [
								'https://news.example/a',
							],
						],
					],
				]),
				'research_sources' => json_encode([
					'https://example.com/contacto',
					'https://example.com/equipo',
				]),
			]
		);

		$this->assertSame(
			[
				'https://example.com/contacto',
				'https://example.com/',
				'https://example.com/equipo',
			],
			$urls
		);
	}

	public function testJobPublicViewAndEndpointStatusMapping(): void
	{
		$view = SalesContactDiscoveryJobRepository::publicView(
			[
				'sales_contact_discovery_job_id' => 5,
				'sales_company_id' => 77,
				'user_id' => 1,
				'status' => 'COMPLETED',
				'outcome' => 'NO_CONTACTS_FOUND',
				'attempts' => 1,
				'diagnostics' => [
					'pages_retrieved' => 3,
					'api_key' => 'should-not-leak',
				],
				'result_payload' => [
					'outcome' => 'NO_CONTACTS_FOUND',
					'contacts_created' => 0,
				],
				'claim_token' => 'secret-token',
				'created_at' => '2026-12-22 10:00:00',
				'updated_at' => '2026-12-22 10:01:00',
				'completed_at' => '2026-12-22 10:01:00',
			]
		);

		$this->assertSame(5, $view['job_id']);
		$this->assertSame('COMPLETED', $view['status']);
		$this->assertSame(
			'NO_CONTACTS_FOUND',
			$view['outcome']
		);
		$this->assertTrue($view['contact_discovery_only']);
		$this->assertSame(
			0,
			$view['result']['contacts_created']
		);
		$this->assertArrayNotHasKey('claim_token', $view);
		$this->assertArrayNotHasKey(
			'api_key',
			$view['diagnostics'] ?? []
		);

		$this->assertSame(
			409,
			SalesContactDiscoveryEndpoint::statusFor(
				new DomainException('busy', 409)
			)
		);
		$this->assertSame(
			404,
			SalesContactDiscoveryEndpoint::statusFor(
				new Exception(
					'Contact discovery job not found.'
				)
			)
		);
		$this->assertSame(
			400,
			SalesContactDiscoveryEndpoint::statusFor(
				new InvalidArgumentException('bad')
			)
		);
	}
}
