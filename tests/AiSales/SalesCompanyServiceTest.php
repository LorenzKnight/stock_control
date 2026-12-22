<?php

use App\AiSales\AiSalesAgentClient;
use App\AiSales\AiSalesWorkflowBudget;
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


	public function testClaimResearchRunDelegatesAtomicClaim(): void
	{
		$repository =
			$this->createMock(
				SalesCompanyRepository::class
			);

		$repository
			->expects($this->exactly(2))
			->method('claimResearch')
			->with(77)
			->willReturnOnConsecutiveCalls(
				true,
				false
			);

		$service =
			new SalesCompanyService(
				$repository
			);

		// First run claims the existing prospect;
		// a concurrent second run is rejected
		// without changing anything.
		$this->assertTrue(
			$service->claimResearchRun(77)
		);

		$this->assertFalse(
			$service->claimResearchRun(77)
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
				'research_evidence' => json_encode([
					'identity_fields' => array_map(
						static fn (array $entry): array => $entry + [
							'state' => 'verified',
							'strength' => 'official',
							'source_indexes' => [0],
							'source_urls' => [
								'https://official.example.com/proamerican'
							]
						],
						[
							['field' => 'verified_name', 'value' => 'ProAmerican, S.R.L.'],
							['field' => 'country', 'value' => 'Dominican Republic'],
							['field' => 'country_code', 'value' => 'DO'],
							['field' => 'city', 'value' => 'Santiago'],
							['field' => 'industry', 'value' => 'Industrial supplies'],
							['field' => 'business_activity', 'value' => 'Industrial supply distribution'],
							['field' => 'language', 'value' => 'es'],
							['field' => 'description', 'value' => 'Verified description.']
						]
					),
					'claims' => [],
					'unknowns' => [],
					'evidence' => [[
						'index' => 0,
						'url' => 'https://official.example.com/proamerican'
					]]
				]),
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
	public function testWorkflowBudgetAllocatesGlobalDeadline(): void
	{
		// Research is coherent with the Python <= 28s
		// budget; the whole workflow answers inside 52s.
		$this->assertSame(
			32,
			AiSalesWorkflowBudget::allocation(
				0.0,
				'research'
			)
		);

		$this->assertSame(
			10,
			AiSalesWorkflowBudget::allocation(
				0.0,
				'qualification'
			)
		);

		// Worst case: 32 + 10 + 8 + 2s reserve = 52s, and
		// outreach defers instead of starting doomed.
		$this->assertSame(
			10,
			AiSalesWorkflowBudget::allocation(
				32.0,
				'qualification'
			)
		);

		$this->assertSame(
			8,
			AiSalesWorkflowBudget::allocation(
				42.0,
				'contacts'
			)
		);

		$this->assertSame(
			10,
			AiSalesWorkflowBudget::allocation(
				40.0,
				'contacts'
			)
		);

		$this->assertNull(
			AiSalesWorkflowBudget::allocation(
				50.0,
				'outreach'
			)
		);

		// Below the minimum useful slice a stage defers.
		$this->assertSame(
			5,
			AiSalesWorkflowBudget::allocation(
				45.0,
				'qualification'
			)
		);

		$this->assertNull(
			AiSalesWorkflowBudget::allocation(
				46.0,
				'qualification'
			)
		);

		$this->assertNull(
			AiSalesWorkflowBudget::allocation(
				52.0,
				'research'
			)
		);
	}


	public function testClientPreservesEvidenceContractAndAliases(): void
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
					'status' => 'COMPLETED',
					'summary' => 'Rodasi summary.',
					'verified_name' => 'Rodasi, S.R.L.',
					'verified_country' =>
						'Dominican Republic',
					'verified_country_code' => 'do',
					'verified_activity' =>
						'Wholesale auto parts',
					'identity_fields' => [
						[
							'field' => 'verified_name',
							'value' => 'Rodasi, S.R.L.',
							'state' => 'verified',
							'strength' => 'official',
							'source_indexes' => [0, 1],
							'source_urls' => [
								'https://rodasi.example.com/about',
								'https://registry.example.com/rodasi'
							]
						],
						[
							'field' => 'country',
							'value' =>
								'Dominican Republic',
							'state' => 'verified',
							// External data cannot mint
							// manual evidence.
							'strength' => 'manual',
							'source_indexes' => [0],
							'source_urls' => []
						],
						[
							'field' => 'industry',
							'value' => null,
							'state' => 'unknown',
							'strength' => 'unknown',
							'source_indexes' => [],
							'source_urls' => []
						]
					],
					'claims' => [
						[
							'field' => 'verified_name',
							'text' => 'Rodasi, S.R.L.',
							'status' => 'verified',
							'source_indexes' => [0, 1],
							'source_urls' => [
								'https://rodasi.example.com/about',
								'https://registry.example.com/rodasi',
								'javascript:alert(1)'
							]
						]
					],
					'unknowns' => [
						'Exact branch count'
					],
					'evidence' => [
						[
							'index' => 0,
							'url' =>
								'https://rodasi.example.com/about',
							'source_type' => 'official',
							'title' => 'About Rodasi',
							'page_kind' => 'about',
							'retrieved' => true,
							'corroborated' => true
						],
						[
							'index' => 1,
							'url' =>
								'https://registry.example.com/rodasi',
							'source_type' => 'registry',
							'title' => 'Registry entry',
							'page_kind' => 'profile',
							'retrieved' =>
								'2026-12-21T10:00:00Z',
							'corroborated' => false
						]
					],
					'sources' => [
						'https://rodasi.example.com/about',
						'https://registry.example.com/rodasi'
					],
					'model' => 'research-model-1'
				]
			);

		// verified_* aliases fill canonical fields before
		// normalization (country_code was dropped before).
		$this->assertSame(
			'Dominican Republic',
			$result['country']
		);

		$this->assertSame(
			'DO',
			$result['country_code']
		);

		$this->assertSame(
			'DO',
			$result['verified_country_code']
		);

		$this->assertSame(
			'Wholesale auto parts',
			$result['business_activity']
		);

		// Every claim source survives, unsafe URLs dropped.
		$this->assertSame(
			[0, 1],
			$result['claims'][0]['source_indexes']
		);

		$this->assertSame(
			[
				'https://rodasi.example.com/about',
				'https://registry.example.com/rodasi'
			],
			$result['claims'][0]['source_urls']
		);

		// Evidence metadata survives.
		$this->assertSame(
			1,
			$result['evidence'][1]['index']
		);

		$this->assertSame(
			'registry',
			$result['evidence'][1]['source_type']
		);

		$this->assertSame(
			'2026-12-21T10:00:00Z',
			$result['evidence'][1]['retrieved']
		);

		$this->assertFalse(
			$result['evidence'][1]['corroborated']
		);

		$byField = [];

		foreach ($result['identity_fields'] as $entry) {
			$byField[$entry['field']] = $entry;
		}

		$this->assertSame(
			'official',
			$byField['verified_name']['strength']
		);

		$this->assertSame(
			'official',
			$byField['country']['strength']
		);

		$this->assertSame(
			'unknown',
			$byField['industry']['state']
		);

		// Unreported fields are synthesized as unknown.
		$this->assertSame(
			'unknown',
			$byField['language']['state']
		);
	}


	public function testCompleteResearchProtectsStrongerFieldIndividually(): void
	{
		$captured = null;

		$service =
			$this->captureResearchUpdate(
				$captured
			);

		$service->completeResearch(
			78,
			[
				'company_name' => 'X',
				'verified_name' => 'Old Name',
				'country' => 'Dominican Republic',
				'country_code' => 'DO',
				'city' => 'Santiago',
				'identity_source' => 'VERIFIED',
				'manually_verified_fields' => '[]',
				'research_evidence' => json_encode(
					[
						'claims' => [],
						'unknowns' => [],
						'evidence' => [],
						'identity_fields' => [
							[
								'field' => 'verified_name',
								'value' => 'Old Name',
								'state' => 'verified',
								'strength' => 'external',
								'source_indexes' => [],
								'source_urls' => []
							],
							[
								'field' => 'country',
								'value' =>
									'Dominican Republic',
								'state' => 'verified',
								'strength' => 'official',
								'source_indexes' => [0],
								'source_urls' => [
									'https://official.example.com/x'
								]
							],
							[
								'field' => 'city',
								'value' => 'Santiago',
								'state' => 'verified',
								'strength' => 'external',
								'source_indexes' => [],
								'source_urls' => []
							]
						]
					]
				)
			],
			[
				'outcome' => 'COMPLETED',
				'summary' => 'New summary.',
				// A verified name in the new research no
				// longer unprotects every other field.
				'verified_name' => 'New Name',
				'country' => 'Panama',
				'country_code' => 'PA',
				'city' => 'Santo Domingo',
				'sources' => [],
				'claims' => [],
				'unknowns' => [],
				'evidence' => [],
				'model' => 'new-model',
				'identity_fields' => [
					[
						'field' => 'verified_name',
						'value' => 'New Name',
						'state' => 'verified',
						'strength' => 'external',
						'source_indexes' => [0],
						'source_urls' => ['https://new.example.com/']
					],
					[
						'field' => 'country',
						'value' => 'Panama',
						'state' => 'inferred',
						'strength' => 'inferred',
						'source_indexes' => [],
						'source_urls' => []
					],
					[
						'field' => 'city',
						'value' => 'Santo Domingo',
						'state' => 'verified',
						'strength' => 'official',
						'source_indexes' => [0],
						'source_urls' => ['https://new.example.com/']
					]
				]
			]
		);

		$this->assertSame(
			'New Name',
			$captured['verified_name']
		);

		$this->assertSame(
			'Dominican Republic',
			$captured['country']
		);

		$this->assertSame(
			'Santo Domingo',
			$captured['city']
		);

		$evidence =
			json_decode(
				$captured['research_evidence'],
				true
			);

		$byField = [];

		foreach ($evidence['identity_fields'] as $entry) {
			$byField[$entry['field']] = $entry;
		}

		$this->assertSame(
			'official',
			$byField['country']['strength']
		);

		$this->assertSame(
			'official',
			$byField['city']['strength']
		);
	}


	public function testSecondResearchPreservesStrongerHistoricalEvidenceRemapped(): void
	{
		$captured = [];

		$repository =
			$this->createMock(
				SalesCompanyRepository::class
			);

		$repository
			->expects($this->exactly(2))
			->method('updateResearch')
			->willReturnCallback(
				function (
					int $salesCompanyId,
					array $data
				) use (&$captured): void {
					$captured[] = $data;
				}
			);

		$service =
			new SalesCompanyService(
				$repository
			);

		$officialUrl =
			'https://official.example.com/about';

		// First successful research: official evidence
		// (index 0) verifies country and city.
		$service->completeResearch(
			78,
			[
				'company_name' => 'X',
				'manually_verified_fields' => '[]'
			],
			[
				'outcome' => 'COMPLETED',
				'summary' => 'First summary.',
				'verified_name' => 'X, S.R.L.',
				'country' => 'Dominican Republic',
				'country_code' => 'DO',
				'city' => 'Santiago',
				'sources' => [$officialUrl],
				'claims' => [
					[
						'field' => 'country',
						'text' =>
							'Country: Dominican Republic',
						'status' => 'verified',
						'strength' => 'official',
						'source_indexes' => [0],
						'source_urls' => [$officialUrl],
						'source_url' => $officialUrl
					]
				],
				'unknowns' => [],
				'evidence' => [
					[
						'index' => 0,
						'url' => $officialUrl,
						'source_url' => $officialUrl,
						'domain' => 'official.example.com',
						'source_type' =>
							'official_website',
						'strength' => 'official',
						'title' => 'About X',
						'page_kind' => 'about',
						'retrieved' => true,
						'corroborated' => true
					]
				],
				'model' => 'first-model',
				'identity_fields' => [
					[
						'field' => 'country',
						'value' => 'Dominican Republic',
						'state' => 'verified',
						'strength' => 'official',
						'source_indexes' => [0],
						'source_urls' => [$officialUrl]
					],
					[
						'field' => 'city',
						'value' => 'Santiago',
						'state' => 'verified',
						'strength' => 'official',
						'source_indexes' => [0],
						'source_urls' => [$officialUrl]
					]
				]
			]
		);

		$first = $captured[0];

		// Second successful research: weaker inferred
		// country/city, and its own evidence reuses
		// indexes 0 and 1 for different URLs (collision
		// with the historical index 0).
		$service->completeResearch(
			78,
			array_merge(
				$first,
				[
					'company_name' => 'X',
					'manually_verified_fields' => '[]'
				]
			),
			[
				'outcome' => 'COMPLETED',
				'summary' => 'Second summary.',
				'verified_name' => 'X, S.R.L.',
				'country' => 'Panama',
				'country_code' => 'PA',
				'city' => 'Panama City',
				'sources' => [
					'https://directory.example.com/x',
					'https://registry.example.com/x'
				],
				'claims' => [
					[
						'field' => 'verified_name',
						'text' => 'X, S.R.L.',
						'status' => 'verified',
						'strength' => 'external',
						'source_indexes' => [1],
						'source_urls' => [
							'https://registry.example.com/x'
						],
						'source_url' =>
							'https://registry.example.com/x'
					]
				],
				'unknowns' => [],
				'evidence' => [
					[
						'index' => 0,
						'url' =>
							'https://directory.example.com/x',
						'source_url' =>
							'https://directory.example.com/x',
						'source_type' =>
							'external_search_result',
						'strength' => 'external',
						'title' => 'Directory X',
						'page_kind' => 'search_result',
						'retrieved' => false,
						'corroborated' => false
					],
					[
						'index' => 1,
						'url' =>
							'https://registry.example.com/x',
						'source_url' =>
							'https://registry.example.com/x',
						'source_type' =>
							'external_search_result',
						'strength' => 'external',
						'title' => 'Registry X',
						'page_kind' => 'search_result',
						'retrieved' => false,
						'corroborated' => true
					]
				],
				'model' => 'second-model',
				'identity_fields' => [
					[
						'field' => 'country',
						'value' => 'Panama',
						'state' => 'inferred',
						'strength' => 'inferred',
						'source_indexes' => [0],
						'source_urls' => [
							'https://directory.example.com/x'
						]
					],
					[
						'field' => 'city',
						'value' => 'Panama City',
						'state' => 'inferred',
						'strength' => 'inferred',
						'source_indexes' => [0],
						'source_urls' => [
							'https://directory.example.com/x'
						]
					]
				]
			]
		);

		$second = $captured[1];

		$this->assertSame(
			'Dominican Republic',
			$second['country']
		);

		$this->assertSame(
			'Santiago',
			$second['city']
		);

		$evidence =
			json_decode(
				$second['research_evidence'],
				true
			);

		$byIndex = [];
		$urls = [];

		foreach ($evidence['evidence'] as $entry) {
			$this->assertArrayNotHasKey(
				$entry['index'],
				$byIndex,
				'duplicate evidence index'
			);

			$byIndex[$entry['index']] = $entry;
			$urls[] = $entry['url'];
		}

		$this->assertSame(
			$urls,
			array_values(array_unique($urls)),
			'duplicate evidence URL'
		);

		// Historical official entry merged at a fresh
		// index with provenance intact.
		$this->assertArrayHasKey(2, $byIndex);
		$this->assertSame(
			$officialUrl,
			$byIndex[2]['url']
		);
		$this->assertSame(
			0,
			$byIndex[2]['historical_index']
		);
		$this->assertSame(
			'official_website',
			$byIndex[2]['source_type']
		);
		$this->assertSame(
			'About X',
			$byIndex[2]['title']
		);
		$this->assertTrue(
			$byIndex[2]['retrieved']
		);

		$byField = [];

		foreach ($evidence['identity_fields'] as $entry) {
			$byField[$entry['field']] = $entry;
		}

		foreach (['country', 'city'] as $field) {
			$this->assertSame(
				[2],
				$byField[$field]['source_indexes']
			);

			$this->assertSame(
				[$officialUrl],
				$byField[$field]['source_urls']
			);

			// The remapped index resolves to the
			// official URL, not the incoming index 0.
			$this->assertSame(
				$byField[$field]['source_urls'][0],
				$byIndex[
					$byField[$field]['source_indexes'][0]
				]['url']
			);
		}

		// Historical claim carried over remapped;
		// incoming claim untouched.
		$claimFields =
			array_column(
				$evidence['claims'],
				'field'
			);

		$this->assertContains(
			'verified_name',
			$claimFields
		);

		$this->assertContains(
			'country',
			$claimFields
		);

		foreach ($evidence['claims'] as $claim) {
			foreach (
				$claim['source_indexes']
				as $position => $index
			) {
				$this->assertSame(
					$claim['source_urls'][$position],
					$byIndex[$index]['url']
				);
			}
		}

		// research_sources consistent with merged
		// evidence: incoming plus retained official URL.
		$sources =
			json_decode(
				$second['research_sources'],
				true
			);

		$this->assertSame(
			[
				'https://directory.example.com/x',
				'https://registry.example.com/x',
				$officialUrl
			],
			$sources
		);
	}

	public function testCompleteResearchManualFieldBeatsOfficial(): void
	{
		$captured = null;

		$service =
			$this->captureResearchUpdate(
				$captured
			);

		$service->completeResearch(
			78,
			[
				'company_name' => 'X',
				'verified_name' => 'X, S.R.L.',
				'city' => 'Santiago',
				'identity_source' => 'MANUAL',
				'manually_verified_fields' => '["city"]'
			],
			[
				'outcome' => 'COMPLETED',
				'summary' => 'Summary.',
				'verified_name' => 'X, S.R.L.',
				'city' => 'Santo Domingo',
				'sources' => [],
				'claims' => [],
				'unknowns' => [],
				'evidence' => [],
				'identity_fields' => [
					[
						'field' => 'city',
						'value' => 'Santo Domingo',
						'state' => 'verified',
						'strength' => 'official',
						'source_indexes' => [0],
						'source_urls' => ['https://new.example.com/']
					]
				]
			]
		);

		$this->assertSame(
			'Santiago',
			$captured['city']
		);

		$this->assertSame(
			'MANUAL',
			$captured['identity_source']
		);
	}


	public function testInsufficientAttemptKeepsPreviousVerifiedEvidence(): void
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
				'research_summary' =>
					'Previous verified summary.',
				'research_model' => 'previous-model',
				'research_evidence' => json_encode(
					[
						'claims' => [
							[
								'field' => 'verified_name',
								'text' =>
									'ProAmerican, S.R.L.',
								'status' => 'verified',
								'source_indexes' => [0],
								'source_urls' => [
									'https://official.example.com/x'
								]
							]
						],
						'unknowns' => [],
						'evidence' => [
							[
								'index' => 0,
								'url' =>
									'https://official.example.com/x'
							]
						],
						'identity_fields' => [
							[
								'field' => 'verified_name',
								'value' =>
									'ProAmerican, S.R.L.',
								'state' => 'verified',
								'strength' => 'official',
								'source_indexes' => [0],
								'source_urls' => [
									'https://official.example.com/x'
								]
							]
						]
					]
				)
			],
			[
				'outcome' => 'INSUFFICIENT_EVIDENCE',
				'summary' => null,
				'sources' => [
					'https://directory.example.com/x'
				],
				'claims' => [
					[
						'field' => 'verified_name',
						'text' => 'ProAmerican',
						'status' => 'unknown',
						'source_indexes' => [],
						'source_urls' => []
					]
				],
				'unknowns' => [
					'Legal identity not reconfirmed'
				],
				'evidence' => [],
				'model' => 'attempt-model'
			]
		);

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

		// Previous model/evidence stay; the attempt is
		// stored separately with its unknowns and sources.
		$this->assertSame(
			'previous-model',
			$captured['research_model']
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
			'ProAmerican, S.R.L.',
			$evidence['identity_fields'][0]['value']
		);

		$this->assertSame(
			[
				'Legal identity not reconfirmed'
			],
			$evidence['latest_attempt']['unknowns']
		);

		$this->assertSame(
			[
				'https://directory.example.com/x'
			],
			$evidence['latest_attempt']['sources']
		);

		$this->assertSame(
			'attempt-model',
			$evidence['latest_attempt']['model']
		);
	}


	public function testManualIdentityCorrectionPersists(): void
	{
		$captured = null;

		$service =
			$this->captureResearchUpdate(
				$captured
			);

		$result =
			$service->correctIdentityManually(
				78,
				[
					'company_name' => 'X',
					'verified_name' => 'X',
					'city' => 'Santiago',
					'manually_verified_fields' =>
						'["verified_name"]',
					'research_evidence' => json_encode(
						[
							'claims' => [
								[
									'field' =>
										'verified_name',
									'text' => 'X',
									'status' => 'verified'
								]
							],
							'unknowns' => [],
							'evidence' => [],
							'latest_attempt' => [
								'unknowns' => [
									'City'
								]
							]
						]
					)
				],
				[
					'city' => 'La Vega',
					'country_code' => 'do'
				]
			);

		$this->assertSame(
			'La Vega',
			$captured['city']
		);

		$this->assertSame(
			'DO',
			$captured['country_code']
		);

		$this->assertSame(
			'MANUAL',
			$captured['identity_source']
		);

		$this->assertSame(
			[
				'verified_name',
				'country_code',
				'city'
			],
			$result['manually_verified_fields']
		);

		$evidence =
			json_decode(
				$captured['research_evidence'],
				true
			);

		$byField = [];

		foreach ($evidence['identity_fields'] as $entry) {
			$byField[$entry['field']] = $entry;
		}

		$this->assertSame(
			'manual',
			$byField['city']['strength']
		);

		$this->assertSame(
			'verified',
			$byField['city']['state']
		);

		// Prior claims and latest attempt are preserved.
		$this->assertSame(
			'verified',
			$evidence['claims'][0]['status']
		);

		$this->assertSame(
			[
				'City'
			],
			$evidence['latest_attempt']['unknowns']
		);
	}


	public function testManualIdentityCorrectionRejectsInvalidInput(): void
	{
		$invalid = [
			[],
			[
				'unknown_field' => 'x'
			],
			[
				'city' => '   '
			],
			[
				'city' => str_repeat(
					'a',
					151
				)
			],
			[
				'country_code' => 'D1'
			],
			[
				'country_code' => 'DOMINICAN'
			],
			[
				'language' => 'spanish!'
			]
		];

		foreach ($invalid as $fields) {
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

			try {
				$service->correctIdentityManually(
					78,
					[
						'company_name' => 'X'
					],
					$fields
				);

				$this->fail(
					'Invalid correction was accepted: ' .
					json_encode(
						array_keys(
							$fields
						)
					)
				);

			} catch (InvalidArgumentException $e) {
				$this->addToAssertionCount(
					1
				);
			}
		}
	}


	public function testDeferredStagesRestorePreviousStatus(): void
	{
		$repository =
			$this->createMock(
				SalesCompanyRepository::class
			);

		$qualification = null;
		$contact = null;

		$repository
			->method('updateQualification')
			->willReturnCallback(
				function (
					int $id,
					array $data
				) use (&$qualification): void {
					$qualification = $data;
				}
			);

		$repository
			->method('updateContactSearch')
			->willReturnCallback(
				function (
					int $id,
					array $data
				) use (&$contact): void {
					$contact = $data;
				}
			);

		$service =
			new SalesCompanyService(
				$repository
			);

		$service->deferQualification(
			78,
			'COMPLETED'
		);

		$this->assertSame(
			'COMPLETED',
			$qualification['qualification_status']
		);

		$service->deferQualification(
			78,
			'QUALIFYING'
		);

		$this->assertSame(
			'PENDING',
			$qualification['qualification_status']
		);

		$service->deferContactSearch(
			78,
			'NOT_FOUND'
		);

		$this->assertSame(
			'NOT_FOUND',
			$contact['contact_search_status']
		);
	}


	public function testClientNormalizationFeedsCompleteResearch(): void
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

		$research =
			$method->invoke(
				$client,
				[
					'status' => 'COMPLETED',
					'summary' => 'Rodasi summary.',
					'verified_name' => 'Rodasi, S.R.L.',
					'verified_country_code' => 'do',
					'identity_fields' => [
						[
							'field' => 'city',
							'value' => 'Santo Domingo',
							'state' => 'inferred',
							'strength' => 'inferred',
							'source_indexes' => [],
							'source_urls' => []
						]
					],
					'claims' => [
						[
							'field' => 'verified_name',
							'text' => 'Rodasi, S.R.L.',
							'status' => 'verified',
							'source_indexes' => [0, 1],
							'source_urls' => [
								'https://rodasi.example.com/about',
								'https://registry.example.com/rodasi'
							]
						]
					],
					'unknowns' => [],
					'evidence' => [
						[
							'index' => 0,
							'url' =>
								'https://rodasi.example.com/about',
							'source_type' => 'official',
							'title' => 'About',
							'page_kind' => 'about',
							'retrieved' => true,
							'corroborated' => true
						]
					],
					'sources' => [
						'https://rodasi.example.com/about'
					],
					'model' => 'research-model-1'
				]
			);

		$captured = null;

		$service =
			$this->captureResearchUpdate(
				$captured
			);

		$service->completeResearch(
			77,
			[
				'company_name' => 'Rodasi',
				'manually_verified_fields' => '[]'
			],
			$research
		);

		$this->assertSame(
			'DO',
			$captured['country_code']
		);

		$this->assertSame(
			'Santo Domingo',
			$captured['city']
		);

		$evidence =
			json_decode(
				$captured['research_evidence'],
				true
			);

		$this->assertSame(
			[0, 1],
			$evidence['claims'][0]['source_indexes']
		);

		$this->assertTrue(
			$evidence['evidence'][0]['corroborated']
		);

		$byField = [];

		foreach ($evidence['identity_fields'] as $entry) {
			$byField[$entry['field']] = $entry;
		}

		$this->assertSame(
			'inferred',
			$byField['city']['state']
		);

		$this->assertSame(
			'verified',
			$byField['verified_name']['state']
		);
	}

}
