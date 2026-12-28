<?php

use App\AiSales\DraftGenerationDefinitiveException;
use App\AiSales\SalesCompanyRepository;
use App\AiSales\SalesContactRepository;
use App\AiSales\SalesConversationRepository;
use App\AiSales\SalesConversationService;
use App\AiSales\SalesInitialOutreachService;
use App\AiSales\SalesLeadService;
use App\AiSales\SalesOutreachJobRepository;
use PHPUnit\Framework\TestCase;

final class SalesInitialOutreachServiceTest extends TestCase
{
	private function company(array $overrides = []): array
	{
		return array_merge([
			'sales_company_id' => 7,
			'company_name' => 'Rodasi-like',
			'language' => 'es',
			'qualification_status' => 'COMPLETED',
			'qualification_level' => 'MEDIUM',
			'qualification_score' => 62,
			'qualification_reason' => 'Inventory relevance.',
			'contact_search_status' => 'COMPLETED',
		], $overrides);
	}

	private function primary(): array
	{
		return [
			'sales_contact_id' => 101,
			'sales_company_id' => 7,
			'is_primary' => true,
			'whatsapp' => '+18095550101',
			'phone' => '+18095550101',
			'email' => null,
		];
	}

	private function recipient(array $overrides = []): array
	{
		return array_merge([
			'sales_contact_id' => 202,
			'sales_company_id' => 7,
			'is_primary' => false,
			'email' => 'ventas@example.com',
			'language' => 'es',
			'do_not_contact' => false,
			'verification_status' => 'OFFICIAL_PUBLISHED',
			'channel_provenance' => json_encode([
				'email' => ['status' => 'OFFICIAL_PUBLISHED'],
			]),
		], $overrides);
	}

	/**
	 * @return array{0:SalesInitialOutreachService,1:array}
	 */
	private function service(array $mocks = []): array
	{
		$companies = $mocks['companies']
			?? $this->createMock(SalesCompanyRepository::class);
		$contacts = $mocks['contacts']
			?? $this->createMock(SalesContactRepository::class);
		$leads = $mocks['leads']
			?? $this->createMock(SalesLeadService::class);
		$conversations = $mocks['conversations']
			?? $this->createMock(SalesConversationService::class);
		$conversationRepository = $mocks['conversationRepository']
			?? $this->createMock(
				SalesConversationRepository::class
			);
		$jobs = $mocks['jobs']
			?? $this->createMock(SalesOutreachJobRepository::class);
		if (!isset($mocks['jobs'])) {
			$jobs->method('suppressedEmails')->willReturn([]);
			$jobs->method('withCompanyRecipientLock')
				->willReturnCallback(
					static fn (int $companyId, callable $work) =>
						$work()
				);
		}
		return [
			new SalesInitialOutreachService(
				$companies,
				$contacts,
				$leads,
				$conversations,
				$conversationRepository,
				$jobs
			),
			[
				'companies' => $companies,
				'contacts' => $contacts,
				'leads' => $leads,
				'conversations' => $conversations,
				'conversationRepository' =>
					$conversationRepository,
				'jobs' => $jobs,
			],
		];
	}

	public function testNonPrimaryRecipientQueuesWithPrimaryPreserved(): void
	{
		[$service, $m] = $this->service();
		$m['companies']->method('findById')
			->willReturn($this->company());
		$m['contacts']->method('findById')
			->willReturn($this->recipient());
		$m['contacts']->method('findByCompanyId')
			->willReturn([
				'success' => true,
				'data' => [$this->primary(), $this->recipient()],
			]);
		$m['conversationRepository']
			->method('findByCompanyContactChannel')
			->willReturn(null);
		$m['leads']->expects($this->once())
			->method('ensureLeadForOutreach')
			->with(
				$this->anything(),
				$this->callback(
					fn (array $c): bool =>
						$c['sales_contact_id'] === 202
				),
				$this->callback(
					fn (?array $c): bool =>
						($c['sales_contact_id'] ?? 0) === 101
				),
				1
			)
			->willReturn([
				'sales_lead_id' => 500,
				'primary_contact_id' => 101,
				'created' => true,
			]);
		$m['conversations']->expects($this->once())
			->method('getOrCreateEmailConversation')
			->willReturn([
				'conversation_id' => 900,
				'channel' => 'EMAIL',
				'created' => true,
			]);
		$m['jobs']->expects($this->once())
			->method('enqueue')
			->with(
				1, 7, 900, 202, 'req-1',
				$this->callback(
					function (array $payload): bool {
						$this->assertSame(
							'es', $payload['language']
						);
						$this->assertNull(
							$payload['operator_confirmation']
						);
						return true;
					}
				)
			)
			->willReturn([
				'sales_outreach_job_id' => 42,
				'status' => 'PENDING',
				'created' => true,
			]);
		$result = $service->queueInitialOutreach(
			1, 7, 202, 'req-1', null
		);
		$this->assertSame(42, $result['job']['sales_outreach_job_id']);
		$this->assertSame(500, $result['sales_lead_id']);
		$this->assertSame(900, $result['conversation_id']);
		$this->assertSame(202, $result['sales_contact_id']);
	}

	public function testDefaultRecipientSkipsIneligiblePrimary(): void
	{
		[$service, $m] = $this->service();
		$m['companies']->method('findById')
			->willReturn($this->company());
		$primaryWithEmail = $this->primary();
		$primaryWithEmail['email'] = 'primary@example.com';
		$primaryWithEmail['channel_provenance'] = null;
		$m['contacts']->method('findByCompanyId')
			->willReturn([
				'success' => true,
				'data' => [$primaryWithEmail, $this->recipient()],
			]);
		$m['contacts']->method('findById')
			->willReturn($this->recipient());
		$m['conversationRepository']
			->method('findByCompanyContactChannel')
			->willReturn([
				'conversation_id' => 900,
				'sales_lead_id' => 500,
				'sales_contact_id' => 202,
				'channel' => 'EMAIL',
			]);
		$m['leads']->expects($this->never())
			->method('ensureLeadForOutreach');
		$m['jobs']->method('enqueue')->willReturn([
			'sales_outreach_job_id' => 42,
			'status' => 'PENDING',
			'created' => false,
		]);
		$result = $service->queueInitialOutreach(
			1, 7, 0, 'req-2', null
		);
		$this->assertSame(202, $result['sales_contact_id']);
		$this->assertFalse($result['conversation_created']);
	}

	public function testIneligibleRecipientsNeverReachLeadOrJob(): void
	{
		$cases = [
			[['do_not_contact' => true], 'do_not_contact'],
			[['verification_status' => 'REJECTED'],
				'rejected_contact'],
			[['channel_provenance' => null],
				'unverified_email_channel'],
			[['email' => 'not-an-email'],
				'missing_or_invalid_email'],
		];
		foreach ($cases as [$overrides, $reason]) {
			[$service, $m] = $this->service();
			$m['companies']->method('findById')
				->willReturn($this->company());
			$m['contacts']->method('findById')
				->willReturn($this->recipient($overrides));
			$m['leads']->expects($this->never())
				->method('ensureLeadForOutreach');
			$m['jobs']->expects($this->never())
				->method('enqueue');
			try {
				$service->queueInitialOutreach(
					1, 7, 202, 'req-x', null
				);
				$this->fail('Ineligible recipient queued: ' . $reason);
			} catch (DraftGenerationDefinitiveException $e) {
				$this->assertStringContainsString(
					$reason, $e->getMessage()
				);
			}
		}
	}

	public function testSuppressedAndOtherCompanyRecipientsAreBlocked(): void
	{
		$jobs = $this->createMock(
			SalesOutreachJobRepository::class
		);
		$jobs->method('suppressedEmails')
			->willReturn(['ventas@example.com']);
		$jobs->expects($this->never())->method('enqueue');
		[$service, $m] = $this->service(['jobs' => $jobs]);
		$m['companies']->method('findById')
			->willReturn($this->company());
		$m['contacts']->method('findById')
			->willReturn($this->recipient());
		try {
			$service->queueInitialOutreach(1, 7, 202, 'req-s', null);
			$this->fail('Suppressed recipient queued');
		} catch (DraftGenerationDefinitiveException $e) {
			$this->assertStringContainsString(
				'suppressed_opt_out', $e->getMessage()
			);
		}

		[$service2, $m2] = $this->service();
		$m2['companies']->method('findById')
			->willReturn($this->company());
		$m2['contacts']->method('findById')->willReturn(
			$this->recipient(['sales_company_id' => 8])
		);
		$m2['jobs']->expects($this->never())->method('enqueue');
		$this->expectException(RuntimeException::class);
		$service2->queueInitialOutreach(1, 7, 202, 'req-o', null);
	}

	public function testConversationFailureDoesNotEnqueue(): void
	{
		[$service, $m] = $this->service();
		$m['companies']->method('findById')
			->willReturn($this->company());
		$m['contacts']->method('findById')
			->willReturn($this->recipient());
		$m['contacts']->method('findByCompanyId')
			->willReturn([
				'success' => true,
				'data' => [$this->primary(), $this->recipient()],
			]);
		$m['conversationRepository']
			->method('findByCompanyContactChannel')
			->willReturn(null);
		$m['leads']->method('ensureLeadForOutreach')
			->willReturn([
				'sales_lead_id' => 500,
				'primary_contact_id' => 101,
				'created' => true,
			]);
		$m['conversations']
			->method('getOrCreateEmailConversation')
			->willThrowException(
				new RuntimeException('conversation failed')
			);
		$m['jobs']->expects($this->never())->method('enqueue');
		$this->expectException(RuntimeException::class);
		$service->queueInitialOutreach(1, 7, 202, 'req-f', null);
	}

	public function testLeadFailureDoesNotCreateConversationOrJob(): void
	{
		[$service, $m] = $this->service();
		$m['companies']->method('findById')
			->willReturn($this->company());
		$m['contacts']->method('findById')
			->willReturn($this->recipient());
		$m['contacts']->method('findByCompanyId')
			->willReturn([
				'success' => true,
				'data' => [$this->primary(), $this->recipient()],
			]);
		$m['conversationRepository']
			->method('findByCompanyContactChannel')
			->willReturn(null);
		$m['leads']->method('ensureLeadForOutreach')
			->willThrowException(
				new RuntimeException('lead failed')
			);
		$m['conversations']->expects($this->never())
			->method('getOrCreateEmailConversation');
		$m['jobs']->expects($this->never())->method('enqueue');
		$this->expectException(RuntimeException::class);
		$service->queueInitialOutreach(1, 7, 202, 'req-l', null);
	}
}
