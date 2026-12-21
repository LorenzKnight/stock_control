<?php

use App\AiSales\AiSalesAgentClient;
use App\AiSales\SalesCompanyRepository;
use App\AiSales\SalesCompanyService;
use PHPUnit\Framework\TestCase;


final class SalesCompanyServiceTest extends TestCase
{
	public function testCreateProspectStartsPendingResearch(): void
	{
		$repository =
			$this->createMock(
				SalesCompanyRepository::class
			);


		$repository
			->expects($this->once())
			->method('findByDomain')
			->with(
				'eps.com.do'
			)
			->willReturn(
				null
			);


		$repository
			->expects($this->once())
			->method('create')
			->with(
				$this->callback(
					function (array $data): bool {

						$this->assertSame(
							'EPS',
							$data['company_name']
						);

						$this->assertSame(
							'eps.com.do',
							$data['domain']
						);

						$this->assertSame(
							'LATAM',
							$data['market']
						);

						$this->assertSame(
							'Dominican Republic',
							$data['country']
						);

						$this->assertSame(
							'Logistics',
							$data['industry']
						);

						$this->assertSame(
							'WEB',
							$data['source']
						);

						$this->assertFalse(
							$data['ai_researched']
						);

						$this->assertSame(
							'PENDING',
							$data['research_status']
						);


						return true;
					}
				)
			)
			->willReturn(
				77
			);


		$service =
			new SalesCompanyService(
				$repository
			);


		$result =
			$service->createProspect(
				[
					'name' =>
						'EPS',

					'website' =>
						'https://www.eps.com.do',

					'domain' =>
						'eps.com.do',

					'country' =>
						'Dominican Republic',

					'industry' =>
						'Logistics',

					'source_type' =>
						'DISCOVERY',

					'source_url' =>
						'https://www.eps.com.do',

					'source_text' =>
						'Courier and logistics services.'
				],
				1,
				'LATAM',
				null
			);


		$this->assertSame(
			77,
			$result['sales_company_id']
		);

		$this->assertTrue(
			$result['created']
		);
	}


	public function testMarkResearchingUpdatesStatus(): void
	{
		$repository =
			$this->createMock(
				SalesCompanyRepository::class
			);


		$repository
			->expects($this->once())
			->method('updateResearch')
			->with(
				77,
				$this->callback(
					function (array $data): bool {

						$this->assertSame(
							'RESEARCHING',
							$data['research_status']
						);

						$this->assertMatchesRegularExpression(
							'/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/',
							$data['updated_at']
						);


						return true;
					}
				)
			);


		$service =
			new SalesCompanyService(
				$repository
			);


		$service->markResearching(
			77
		);
	}


	public function testCompleteResearchStoresResearchData(): void
	{
		$repository =
			$this->createMock(
				SalesCompanyRepository::class
			);


		$repository
			->expects($this->once())
			->method('updateResearch')
			->with(
				77,
				$this->callback(
					function (array $data): bool {

						$this->assertSame(
							'Santo Domingo',
							$data['city']
						);

						$this->assertSame(
							'Logistics',
							$data['industry']
						);

						$this->assertSame(
							'es',
							$data['language']
						);

						$this->assertSame(
							'EPS provides courier and logistics services.',
							$data['research_summary']
						);

						$this->assertSame(
							'The company handles cargo and physical goods distribution.',
							$data['research_inventory_context']
						);

						$this->assertSame(
							[
								'https://www.eps.com.do/',
								'https://www.eps.com.do/services/'
							],
							json_decode(
								$data['research_sources'],
								true
							)
						);

						$this->assertSame(
							'COMPLETED',
							$data['research_status']
						);

						$this->assertTrue(
							$data['ai_researched']
						);

						$this->assertMatchesRegularExpression(
							'/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/',
							$data['researched_at']
						);

						$this->assertSame(
							$data['researched_at'],
							$data['updated_at']
						);


						return true;
					}
				)
			);


		$service =
			new SalesCompanyService(
				$repository
			);


		$service->completeResearch(
			77,
			[
				'city' =>
					null,

				'industry' =>
					'Logistics',

				'language' =>
					null
			],
			[
				'summary' =>
					'EPS provides courier and logistics services.',

				'inventory_context' =>
					'The company handles cargo and physical goods distribution.',

				'city' =>
					'Santo Domingo',

				'industry' =>
					'Logistics',

				'language' =>
					'es',

				'sources' =>
					[
						'https://www.eps.com.do/',
						'https://www.eps.com.do/services/'
					]
			]
		);
	}


	public function testCompleteResearchKeepsExistingCompanyDataWhenResearchReturnsNull(): void
	{
		$repository =
			$this->createMock(
				SalesCompanyRepository::class
			);


		$repository
			->expects($this->once())
			->method('updateResearch')
			->with(
				77,
				$this->callback(
					function (array $data): bool {

						$this->assertSame(
							'Santo Domingo',
							$data['city']
						);

						$this->assertSame(
							'Logistics',
							$data['industry']
						);

						$this->assertSame(
							'es',
							$data['language']
						);


						return true;
					}
				)
			);


		$service =
			new SalesCompanyService(
				$repository
			);


		$service->completeResearch(
			77,
			[
				'city' =>
					'Santo Domingo',

				'industry' =>
					'Logistics',

				'language' =>
					'es'
			],
			[
				'summary' =>
					'EPS provides logistics services.',

				'inventory_context' =>
					null,

				'city' =>
					null,

				'industry' =>
					null,

				'language' =>
					null,

				'sources' =>
					[
						'https://www.eps.com.do/'
					]
			]
		);
	}


	public function testCompleteResearchRejectsEmptySummary(): void
	{
		$repository =
			$this->createMock(
				SalesCompanyRepository::class
			);


		$repository
			->expects($this->never())
			->method(
				'updateResearch'
			);


		$service =
			new SalesCompanyService(
				$repository
			);


		$this->expectException(
			InvalidArgumentException::class
		);

		$this->expectExceptionMessage(
			'Research summary is required.'
		);


		$service->completeResearch(
			77,
			[],
			[
				'summary' =>
					'   '
			]
		);
	}


	public function testMarkResearchFailedUpdatesStatus(): void
	{
		$repository =
			$this->createMock(
				SalesCompanyRepository::class
			);


		$repository
			->expects($this->once())
			->method('updateResearch')
			->with(
				77,
				$this->callback(
					function (array $data): bool {

						$this->assertSame(
							'FAILED',
							$data['research_status']
						);

						$this->assertFalse(
							$data['ai_researched']
						);

						$this->assertMatchesRegularExpression(
							'/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/',
							$data['updated_at']
						);


						return true;
					}
				)
			);


		$service =
			new SalesCompanyService(
				$repository
			);


		$service->markResearchFailed(
			77
		);
	}


    public function testMarkQualifyingUpdatesStatus(): void
	{
		$repository =
			$this->createMock(
				SalesCompanyRepository::class
			);


		$repository
			->expects($this->once())
			->method('updateQualification')
			->with(
				77,
				$this->callback(
					function (array $data): bool {

						$this->assertSame(
							'QUALIFYING',
							$data['qualification_status']
						);

						$this->assertMatchesRegularExpression(
							'/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/',
							$data['updated_at']
						);


						return true;
					}
				)
			);


		$service =
			new SalesCompanyService(
				$repository
			);


		$service->markQualifying(
			77
		);
	}


	public function testCompleteQualificationStoresQualificationData(): void
	{
		$repository =
			$this->createMock(
				SalesCompanyRepository::class
			);


		$repository
			->expects($this->once())
			->method('updateQualification')
			->with(
				77,
				$this->callback(
					function (array $data): bool {

						$this->assertSame(
							88,
							$data['qualification_score']
						);

						$this->assertSame(
							'HIGH',
							$data['qualification_level']
						);

						$this->assertSame(
							'Strong warehousing, storage and distribution relevance.',
							$data['qualification_reason']
						);

						$this->assertSame(
							'COMPLETED',
							$data['qualification_status']
						);

						$this->assertMatchesRegularExpression(
							'/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/',
							$data['qualified_at']
						);

						$this->assertSame(
							$data['qualified_at'],
							$data['updated_at']
						);


						return true;
					}
				)
			);


		$service =
			new SalesCompanyService(
				$repository
			);


		$service->completeQualification(
			77,
			[
				'score' =>
					88,

				'level' =>
					'HIGH',

				'reason' =>
					'Strong warehousing, storage and distribution relevance.'
			]
		);
	}


	public function testCompleteQualificationNormalizesLevel(): void
	{
		$repository =
			$this->createMock(
				SalesCompanyRepository::class
			);


		$repository
			->expects($this->once())
			->method('updateQualification')
			->with(
				77,
				$this->callback(
					function (array $data): bool {

						$this->assertSame(
							'MEDIUM',
							$data['qualification_level']
						);


						return true;
					}
				)
			);


		$service =
			new SalesCompanyService(
				$repository
			);


		$service->completeQualification(
			77,
			[
				'score' =>
					55,

				'level' =>
					' medium ',

				'reason' =>
					'Moderate inventory relevance.'
			]
		);
	}


	public function testCompleteQualificationRejectsInvalidScore(): void
	{
		$repository =
			$this->createMock(
				SalesCompanyRepository::class
			);


		$repository
			->expects($this->never())
			->method(
				'updateQualification'
			);


		$service =
			new SalesCompanyService(
				$repository
			);


		$this->expectException(
			InvalidArgumentException::class
		);

		$this->expectExceptionMessage(
			'Invalid qualification score.'
		);


		$service->completeQualification(
			77,
			[
				'score' =>
					101,

				'level' =>
					'HIGH',

				'reason' =>
					'Test reason.'
			]
		);
	}


	public function testCompleteQualificationRejectsInvalidLevel(): void
	{
		$repository =
			$this->createMock(
				SalesCompanyRepository::class
			);


		$repository
			->expects($this->never())
			->method(
				'updateQualification'
			);


		$service =
			new SalesCompanyService(
				$repository
			);


		$this->expectException(
			InvalidArgumentException::class
		);

		$this->expectExceptionMessage(
			'Invalid qualification level.'
		);


		$service->completeQualification(
			77,
			[
				'score' =>
					88,

				'level' =>
					'EXCELLENT',

				'reason' =>
					'Test reason.'
			]
		);
	}


	public function testCompleteQualificationRejectsEmptyReason(): void
	{
		$repository =
			$this->createMock(
				SalesCompanyRepository::class
			);


		$repository
			->expects($this->never())
			->method(
				'updateQualification'
			);


		$service =
			new SalesCompanyService(
				$repository
			);


		$this->expectException(
			InvalidArgumentException::class
		);

		$this->expectExceptionMessage(
			'Qualification reason is required.'
		);


		$service->completeQualification(
			77,
			[
				'score' =>
					88,

				'level' =>
					'HIGH',

				'reason' =>
					'   '
			]
		);
	}


	public function testMarkQualificationFailedUpdatesStatus(): void
	{
		$repository =
			$this->createMock(
				SalesCompanyRepository::class
			);


		$repository
			->expects($this->once())
			->method('updateQualification')
			->with(
				77,
				$this->callback(
					function (array $data): bool {

						$this->assertSame(
							'FAILED',
							$data['qualification_status']
						);

						$this->assertMatchesRegularExpression(
							'/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/',
							$data['updated_at']
						);


						return true;
					}
				)
			);


		$service =
			new SalesCompanyService(
				$repository
			);


		$service->markQualificationFailed(
			77
		);
	}


	public function testMarkContactSearchingUpdatesStatus(): void
	{
		$repository =
			$this->createMock(
				SalesCompanyRepository::class
			);


		$repository
			->expects($this->once())
			->method('updateContactSearch')
			->with(
				77,
				$this->callback(
					function (array $data): bool {

						$this->assertSame(
							'SEARCHING',
							$data['contact_search_status']
						);

						$this->assertMatchesRegularExpression(
							'/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/',
							$data['updated_at']
						);


						return true;
					}
				)
			);


		$service =
			new SalesCompanyService(
				$repository
			);


		$service->markContactSearching(
			77
		);
	}


	public function testCompleteContactSearchMarksCompletedWhenContactsFound(): void
	{
		$repository =
			$this->createMock(
				SalesCompanyRepository::class
			);


		$repository
			->expects($this->once())
			->method('updateContactSearch')
			->with(
				77,
				$this->callback(
					function (array $data): bool {

						$this->assertSame(
							'COMPLETED',
							$data['contact_search_status']
						);

						$this->assertMatchesRegularExpression(
							'/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/',
							$data['contact_searched_at']
						);

						$this->assertSame(
							$data['contact_searched_at'],
							$data['updated_at']
						);


						return true;
					}
				)
			);


		$service =
			new SalesCompanyService(
				$repository
			);


		$service->completeContactSearch(
			77,
			true
		);
	}


	public function testCompleteContactSearchMarksNotFoundWhenNoContactsFound(): void
	{
		$repository =
			$this->createMock(
				SalesCompanyRepository::class
			);


		$repository
			->expects($this->once())
			->method('updateContactSearch')
			->with(
				77,
				$this->callback(
					function (array $data): bool {

						$this->assertSame(
							'NOT_FOUND',
							$data['contact_search_status']
						);

						$this->assertMatchesRegularExpression(
							'/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/',
							$data['contact_searched_at']
						);


						return true;
					}
				)
			);


		$service =
			new SalesCompanyService(
				$repository
			);


		$service->completeContactSearch(
			77,
			false
		);
	}


	public function testMarkContactSearchFailedUpdatesStatus(): void
	{
		$repository =
			$this->createMock(
				SalesCompanyRepository::class
			);


		$repository
			->expects($this->once())
			->method('updateContactSearch')
			->with(
				77,
				$this->callback(
					function (array $data): bool {

						$this->assertSame(
							'FAILED',
							$data['contact_search_status']
						);

						$this->assertMatchesRegularExpression(
							'/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/',
							$data['updated_at']
						);


						return true;
					}
				)
			);


		$service =
			new SalesCompanyService(
				$repository
			);


		$service->markContactSearchFailed(
			77
		);
	}


	public function testMarkContactSearchSkippedUpdatesStatus(): void
	{
		$repository =
			$this->createMock(
				SalesCompanyRepository::class
			);


		$repository
			->expects($this->once())
			->method('updateContactSearch')
			->with(
				77,
				$this->callback(
					function (array $data): bool {

						$this->assertSame(
							'SKIPPED',
							$data['contact_search_status']
						);

						$this->assertMatchesRegularExpression(
							'/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/',
							$data['updated_at']
						);


						return true;
					}
				)
			);


		$service =
			new SalesCompanyService(
				$repository
			);


		$service->markContactSearchSkipped(
			77
		);
	}

	private function captureResearchUpdate(
		?array &$captured
	): SalesCompanyService {
		$repository =
			$this->createMock(
				SalesCompanyRepository::class
			);

		$repository
			->expects($this->once())
			->method('updateResearch')
			->willReturnCallback(
				function (
					int $salesCompanyId,
					array $data
				) use (&$captured): void {
					$captured = $data;
				}
			);

		return new SalesCompanyService(
			$repository
		);
	}


	public function testCompleteResearchStoresVerifiedIdentityRodasi(): void
	{
		$captured = null;

		$service =
			$this->captureResearchUpdate(
				$captured
			);

		$service->completeResearch(
			77,
			[
				'company_name' => 'Rodasi',
				'verified_name' => null,
				'country' => null,
				'city' => null,
				'industry' => null,
				'language' => null,
				'description' => null,
				'identity_source' => null,
				'manually_verified_fields' => '[]'
			],
			[
				'status' => 'COMPLETED',
				'outcome' => 'COMPLETED',
				'summary' =>
					'Rodasi distributes auto parts with warehouse stock.',
				'description' =>
					'Auto parts distributor.',
				'verified_name' => 'Rodasi, S.R.L.',
				'country' => 'Dominican Republic',
				'country_code' => 'DO',
				'city' => 'Santo Domingo',
				'industry' => 'Auto parts distribution',
				'business_activity' =>
					'Wholesale auto parts distribution',
				'language' => 'es',
				'inventory_context' =>
					'Stocks parts across warehouse locations.',
				'sources' => [
					'https://rodasi.example.com/about'
				],
				'claims' => [
					[
						'field' => 'verified_name',
						'text' => 'Rodasi, S.R.L.',
						'status' => 'verified',
						'source_url' =>
							'https://rodasi.example.com/about'
					],
					[
						'field' => 'warehouse_count',
						'text' => 'Multiple warehouses',
						'status' => 'inferred',
						'source_url' => null
					]
				],
				'unknowns' => [
					'Exact branch count'
				],
				'evidence' => [
					[
						'field' => 'verified_name',
						'text' => 'Rodasi, S.R.L.',
						'source_url' =>
							'https://rodasi.example.com/about',
						'domain' => 'rodasi.example.com'
					]
				],
				'model' => 'research-model-1'
			]
		);

		$this->assertSame(
			'Rodasi, S.R.L.',
			$captured['verified_name']
		);

		$this->assertSame(
			'Dominican Republic',
			$captured['country']
		);

		$this->assertSame(
			'DO',
			$captured['country_code']
		);

		$this->assertSame(
			'Wholesale auto parts distribution',
			$captured['business_activity']
		);

		$this->assertSame(
			'VERIFIED',
			$captured['identity_source']
		);

		$this->assertSame(
			'research-model-1',
			$captured['research_model']
		);

		$this->assertSame(
			'COMPLETED',
			$captured['research_status']
		);

		$evidence =
			json_decode(
				$captured['research_evidence'],
				true
			);

		$this->assertSame(
			'verified',
			$evidence['claims'][0]['status']
		);

		$this->assertSame(
			'inferred',
			$evidence['claims'][1]['status']
		);

		$this->assertSame(
			[
				'Exact branch count'
			],
			$evidence['unknowns']
		);

		$this->assertSame(
			'rodasi.example.com',
			$evidence['evidence'][0]['domain']
		);
	}


	public function testCompleteResearchPreservesVerifiedIdentityAgainstWeakerExternalProAmerican(): void
	{
		$captured = null;

		$service =
			$this->captureResearchUpdate(
				$captured
			);

		$service->completeResearch(
			78,
			[
				'company_name' => 'ProAmerican',
				'verified_name' => 'ProAmerican, S.R.L.',
				'country' => 'Dominican Republic',
				'country_code' => 'DO',
				'city' => 'Santiago',
				'industry' => 'Industrial supplies',
				'business_activity' =>
					'Industrial supply distribution',
				'language' => 'es',
				'description' => 'Verified description.',
				'identity_source' => 'VERIFIED',
				'manually_verified_fields' => '[]',
				'research_inventory_context' =>
					'Verified inventory context.'
			],
			[
				'outcome' => 'COMPLETED',
				'summary' =>
					'External summary without a verified name.',
				'verified_name' => null,
				'country' => 'United States',
				'country_code' => 'US',
				'city' => 'Miami',
				'industry' => 'Unknown industry',
				'business_activity' => null,
				'language' => 'en',
				'description' => 'Weaker external description.',
				'inventory_context' => null,
				'sources' => [
					'https://example.com/proamerican'
				],
				'claims' => [],
				'unknowns' => [
					'Legal name not confirmed'
				],
				'evidence' => [],
				'model' => 'research-model-1'
			]
		);

		// Identity stays with the verified record...
		$this->assertSame(
			'ProAmerican, S.R.L.',
			$captured['verified_name']
		);

		$this->assertSame(
			'Dominican Republic',
			$captured['country']
		);

		$this->assertSame(
			'Santiago',
			$captured['city']
		);

		$this->assertSame(
			'Industrial supplies',
			$captured['industry']
		);

		$this->assertSame(
			'VERIFIED',
			$captured['identity_source']
		);

		// ...while the new summary is still stored and a
		// null inventory context does not erase the old one.
		$this->assertSame(
			'External summary without a verified name.',
			$captured['research_summary']
		);

		$this->assertSame(
			'Verified inventory context.',
			$captured['research_inventory_context']
		);
	}


	public function testCompleteResearchPreservesManuallyVerifiedFields(): void
	{
		$captured = null;

		$service =
			$this->captureResearchUpdate(
				$captured
			);

		$service->completeResearch(
			79,
			[
				'company_name' => 'Manual Co',
				'verified_name' => 'Manual Co, S.R.L.',
				'country' => 'Dominican Republic',
				'country_code' => 'DO',
				'city' => 'La Vega',
				'industry' => null,
				'business_activity' => null,
				'language' => 'es',
				'description' => null,
				'identity_source' => 'MANUAL',
				'manually_verified_fields' =>
					'["verified_name", "country", "city"]'
			],
			[
				'outcome' => 'COMPLETED',
				'summary' => 'Research summary.',
				'verified_name' => 'Different Name, Inc.',
				'country' => 'Panama',
				'country_code' => 'PA',
				'city' => 'Panama City',
				'industry' => 'Building materials',
				'business_activity' =>
					'Building material distribution',
				'language' => 'es',
				'description' => 'Distributor.',
				'inventory_context' => null,
				'sources' => [],
				'claims' => [],
				'unknowns' => [],
				'evidence' => [],
				'model' => 'research-model-1'
			]
		);

		$this->assertSame(
			'Manual Co, S.R.L.',
			$captured['verified_name']
		);

		$this->assertSame(
			'Dominican Republic',
			$captured['country']
		);

		$this->assertSame(
			'La Vega',
			$captured['city']
		);

		$this->assertSame(
			'MANUAL',
			$captured['identity_source']
		);

		// Fields outside the manual set still update.
		$this->assertSame(
			'PA',
			$captured['country_code']
		);

		$this->assertSame(
			'Building materials',
			$captured['industry']
		);

		$this->assertSame(
			'Building material distribution',
			$captured['business_activity']
		);
	}


	public function testCompleteResearchInsufficientEvidencePreservesPriorDataOnelux(): void
	{
		$captured = null;

		$service =
			$this->captureResearchUpdate(
				$captured
			);

		$service->completeResearch(
			80,
			[
				'company_name' => 'Onelux',
				'verified_name' => null,
				'research_summary' =>
					'Prior summary that must survive.',
				'qualification_score' => 64,
				'qualification_level' => 'MEDIUM',
				'qualification_status' => 'COMPLETED',
				'contact_search_status' => 'COMPLETED',
				'ai_researched' => true,
				'research_model' => 'previous-model'
			],
			[
				'status' => 'INSUFFICIENT_EVIDENCE',
				'outcome' => 'INSUFFICIENT_EVIDENCE',
				'summary' => null,
				'description' => null,
				'verified_name' => null,
				'country' => null,
				'country_code' => null,
				'city' => null,
				'industry' => null,
				'business_activity' => null,
				'language' => null,
				'inventory_context' => null,
				'sources' => [
					'https://example.com/onelux'
				],
				'claims' => [
					[
						'field' => 'verified_name',
						'text' => 'Onelux',
						'status' => 'unknown',
						'source_url' => null
					]
				],
				'unknowns' => [
					'Legal identity',
					'Country of operation'
				],
				'evidence' => [],
				'model' => 'research-model-1'
			]
		);

		// Only the outcome, evidence, model and timestamp
		// are written: summary, identity, scores and
		// contact state are not part of the update at all.
		$this->assertSame(
			[
				'research_status',
				'research_evidence',
				'research_model',
				'updated_at'
			],
			array_keys(
				$captured
			)
		);

		$this->assertSame(
			'INSUFFICIENT_EVIDENCE',
			$captured['research_status']
		);

		$this->assertSame(
			'research-model-1',
			$captured['research_model']
		);

		$evidence =
			json_decode(
				$captured['research_evidence'],
				true
			);

		$this->assertSame(
			'unknown',
			$evidence['claims'][0]['status']
		);

		$this->assertSame(
			[
				'Legal identity',
				'Country of operation'
			],
			$evidence['unknowns']
		);
	}


	public function testCompleteResearchRejectsInvalidOutcome(): void
	{
		$repository =
			$this->createMock(
				SalesCompanyRepository::class
			);

		$repository
			->expects($this->never())
			->method('updateResearch');

		$service =
			new SalesCompanyService(
				$repository
			);

		$this->expectException(
			InvalidArgumentException::class
		);

		$this->expectExceptionMessage(
			'Invalid research outcome.'
		);

		$service->completeResearch(
			77,
			[],
			[
				'outcome' => 'MAYBE',
				'summary' => 'Summary.'
			]
		);
	}


	public function testClientValidatesInsufficientEvidenceResponse(): void
	{
		$client =
			new AiSalesAgentClient(
				'https://agent.example.com',
				'test-token'
			);

		$method =
			new ReflectionMethod(
				$client,
				'validateResearchResponse'
			);

		$method->setAccessible(
			true
		);

		$result =
			$method->invoke(
				$client,
				[
					'status' => 'insufficient_evidence',
					'summary' => null,
					'verified_name' => null,
					'country_code' => 'not-a-code',
					'language' => 'ES',
					'sources' => [
						'https://onelux.example.com/',
						'javascript:alert(1)',
						[
							'url' =>
								'https://directory.example.com/onelux'
						]
					],
					'claims' => [
						[
							'field' => 'verified_name',
							'value' => 'Onelux',
							'confidence' => 'unknown'
						]
					],
					'unknowns' => [
						'Legal identity',
						'Legal identity'
					],
					'evidence' => [
						[
							'quote' => 'Onelux lighting',
							'url' =>
								'https://onelux.example.com/about'
						]
					],
					'model' => 'research-model-1'
				]
			);

		$this->assertSame(
			'INSUFFICIENT_EVIDENCE',
			$result['outcome']
		);

		$this->assertSame(
			'INSUFFICIENT_EVIDENCE',
			$result['status']
		);

		$this->assertNull(
			$result['summary']
		);

		$this->assertNull(
			$result['country_code']
		);

		$this->assertSame(
			'es',
			$result['language']
		);

		$this->assertSame(
			[
				'https://onelux.example.com/',
				'https://directory.example.com/onelux'
			],
			$result['sources']
		);

		$this->assertSame(
			'unknown',
			$result['claims'][0]['status']
		);

		$this->assertSame(
			[
				'Legal identity'
			],
			$result['unknowns']
		);

		$this->assertSame(
			'onelux.example.com',
			$result['evidence'][0]['domain']
		);
	}


	public function testClientRejectsCompletedResponseWithoutSummary(): void
	{
		$client =
			new AiSalesAgentClient(
				'https://agent.example.com',
				'test-token'
			);

		$method =
			new ReflectionMethod(
				$client,
				'validateResearchResponse'
			);

		$method->setAccessible(
			true
		);

		$this->expectException(
			RuntimeException::class
		);

		$method->invoke(
			$client,
			[
				'outcome' => 'COMPLETED',
				'summary' => null
			]
		);
	}


	public function testClientRejectsInvalidOutcome(): void
	{
		$client =
			new AiSalesAgentClient(
				'https://agent.example.com',
				'test-token'
			);

		$method =
			new ReflectionMethod(
				$client,
				'validateResearchResponse'
			);

		$method->setAccessible(
			true
		);

		$this->expectException(
			RuntimeException::class
		);

		$method->invoke(
			$client,
			[
				'outcome' => 'PARTIAL',
				'summary' => 'Summary.'
			]
		);
	}
}
