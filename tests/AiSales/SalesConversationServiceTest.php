<?php

use App\AiSales\SalesConversationRepository;
use App\AiSales\SalesConversationService;
use PHPUnit\Framework\TestCase;


final class SalesConversationServiceTest extends TestCase
{
	public function testCreatesInitialEmailConversation(): void
	{
		$repository =
			$this->createMock(
				SalesConversationRepository::class
			);


		$repository
			->expects($this->once())
			->method('findByLeadId')
			->with(30)
			->willReturn([
				"success" => true,
				"data" => []
			]);


		$repository
			->expects($this->once())
			->method('create')
			->with(
				$this->callback(
					function (array $data): bool {

						$this->assertSame(
							30,
							$data["sales_lead_id"]
						);

						$this->assertSame(
							40,
							$data["sales_contact_id"]
						);

						$this->assertSame(
							"EMAIL",
							$data["channel"]
						);

						$this->assertNull(
							$data["subject"]
						);

						$this->assertSame(
							"OPEN",
							$data["status"]
						);


						return true;
					}
				)
			)
			->willReturn(
				20
			);


		$service =
			new SalesConversationService(
				$repository
			);


		$result =
			$service->getOrCreateInitialConversation(
				[
					"sales_lead_id" =>
						30,

					"primary_contact_id" =>
						40
				],
				[
					"sales_contact_id" =>
						40,

					"email" =>
						"anna@example.com"
				]
			);


		$this->assertSame(
			20,
			$result["conversation_id"]
		);

		$this->assertSame(
			"EMAIL",
			$result["channel"]
		);

		$this->assertTrue(
			$result["created"]
		);
	}


	public function testUsesLinkedInWhenEmailIsMissing(): void
	{
		$repository =
			$this->createMock(
				SalesConversationRepository::class
			);


		$repository
			->method('findByLeadId')
			->willReturn([
				"success" => true,
				"data" => []
			]);


		$repository
			->expects($this->once())
			->method('create')
			->with(
				$this->callback(
					function (array $data): bool {
						$this->assertSame(
							"LINKEDIN",
							$data["channel"]
						);

						return true;
					}
				)
			)
			->willReturn(
				21
			);


		$service =
			new SalesConversationService(
				$repository
			);


		$result =
			$service->getOrCreateInitialConversation(
				[
					"sales_lead_id" =>
						30,

					"primary_contact_id" =>
						40
				],
				[
					"sales_contact_id" =>
						40,

					"email" =>
						null,

					"linkedin_url" =>
						"https://linkedin.com/in/anna"
				]
			);


		$this->assertSame(
			"LINKEDIN",
			$result["channel"]
		);
	}


	public function testReturnsExistingConversation(): void
	{
		$repository =
			$this->createMock(
				SalesConversationRepository::class
			);


		$repository
			->expects($this->once())
			->method('findByLeadId')
			->with(30)
			->willReturn([
				"success" => true,
				"data" => [
					[
						"conversation_id" =>
							20,

						"sales_contact_id" =>
							40,

						"channel" =>
							"EMAIL"
					]
				]
			]);


		$repository
			->expects($this->never())
			->method('create');


		$service =
			new SalesConversationService(
				$repository
			);


		$result =
			$service->getOrCreateInitialConversation(
				[
					"sales_lead_id" =>
						30,

					"primary_contact_id" =>
						40
				],
				[
					"sales_contact_id" =>
						40,

					"email" =>
						"anna@example.com"
				]
			);


		$this->assertSame(
			20,
			$result["conversation_id"]
		);

		$this->assertFalse(
			$result["created"]
		);
	}


	public function testRejectsContactWithoutSupportedChannel(): void
	{
		$repository =
			$this->createMock(
				SalesConversationRepository::class
			);


		$repository
			->method('findByLeadId')
			->willReturn([
				"success" => true,
				"data" => []
			]);


		$repository
			->expects($this->never())
			->method('create');


		$service =
			new SalesConversationService(
				$repository
			);


		$this->expectException(
			RuntimeException::class
		);

		$this->expectExceptionMessage(
			"Sales contact has no supported outreach channel."
		);


		$service->getOrCreateInitialConversation(
			[
				"sales_lead_id" =>
					30,

				"primary_contact_id" =>
					40
			],
			[
				"sales_contact_id" =>
					40
			]
		);
	}


	public function testRecipientDifferentFromLeadPrimaryCreatesEmailConversation(): void
	{
		// Regression (Rodasi/Pro American): lead primary is
		// a WhatsApp/phone contact; the selected verified
		// email recipient is a different contact and must
		// get its own EMAIL conversation, never a rejection
		// and never promotion to primary.
		$repository = $this->createMock(
			SalesConversationRepository::class
		);
		$repository->method('findByLeadId')->willReturn([
			'success' => true,
			'data' => [[
				'conversation_id' => 20,
				'sales_contact_id' => 40,
				'channel' => 'WHATSAPP',
			]],
		]);
		$repository->expects($this->once())
			->method('create')
			->with($this->callback(
				function (array $data): bool {
					$this->assertSame(30, $data['sales_lead_id']);
					$this->assertSame(99, $data['sales_contact_id']);
					$this->assertSame('EMAIL', $data['channel']);
					return true;
				}
			))
			->willReturn(21);
		$service = new SalesConversationService($repository);
		$result = $service->getOrCreateEmailConversation(
			[
				'sales_lead_id' => 30,
				'sales_company_id' => 7,
				'primary_contact_id' => 40,
			],
			[
				'sales_contact_id' => 99,
				'sales_company_id' => 7,
				'is_primary' => false,
				'email' => 'ventas@example.com',
			]
		);
		$this->assertSame(21, $result['conversation_id']);
		$this->assertSame(99, $result['sales_contact_id']);
		$this->assertSame('EMAIL', $result['channel']);
		$this->assertTrue($result['created']);
	}

	public function testOtherChannelConversationIsNotReusedForEmail(): void
	{
		$repository = $this->createMock(
			SalesConversationRepository::class
		);
		$repository->method('findByLeadId')->willReturn([
			'success' => true,
			'data' => [
				[
					'conversation_id' => 20,
					'sales_contact_id' => 99,
					'channel' => 'WHATSAPP',
				],
				[
					'conversation_id' => 22,
					'sales_contact_id' => 99,
					'channel' => 'EMAIL',
				],
			],
		]);
		$repository->expects($this->never())->method('create');
		$service = new SalesConversationService($repository);
		$result = $service->getOrCreateEmailConversation(
			['sales_lead_id' => 30, 'sales_company_id' => 7,
				'primary_contact_id' => 40],
			['sales_contact_id' => 99, 'sales_company_id' => 7,
				'email' => 'ventas@example.com']
		);
		$this->assertSame(22, $result['conversation_id']);
		$this->assertFalse($result['created']);
	}

	public function testRecipientFromAnotherCompanyIsRejected(): void
	{
		$repository = $this->createMock(
			SalesConversationRepository::class
		);
		$repository->expects($this->never())->method('create');
		$service = new SalesConversationService($repository);
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage(
			'Sales contact does not belong to lead company.'
		);
		$service->getOrCreateEmailConversation(
			['sales_lead_id' => 30, 'sales_company_id' => 7,
				'primary_contact_id' => 40],
			['sales_contact_id' => 99, 'sales_company_id' => 8,
				'email' => 'ventas@example.com']
		);
	}
}