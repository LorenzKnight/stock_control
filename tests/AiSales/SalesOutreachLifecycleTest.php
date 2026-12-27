<?php

use App\AiSales\AiSalesAgentClient;
use App\AiSales\SalesCompanyRepository;
use App\AiSales\SalesContactRepository;
use App\AiSales\SalesConversationRepository;
use App\AiSales\SalesEmailSender;
use App\AiSales\SalesLeadRepository;
use App\AiSales\SalesMessageRepository;
use App\AiSales\SalesMessageService;
use App\AiSales\SalesOutreachPolicy;
use PHPUnit\Framework\TestCase;

/**
 * Full generate/edit/approve/send lifecycle with mocked
 * sender, plus fail-closed legacy/suppression paths.
 * No real email is sent.
 */
final class SalesOutreachLifecycleTest extends TestCase
{
	private function company(): array
	{
		return [
			'sales_company_id' => 50,
			'company_name' => 'Demo Logistics AB',
			'language' => 'en',
			'research_status' => 'COMPLETED',
			'business_activity' =>
				'Distributes automotive parts from a warehouse',
			'research_evidence' => json_encode([
				'identity_fields' => [[
					'field' => 'business_activity',
					'value' => 'Distributes automotive '
						. 'parts from a warehouse',
					'state' => 'verified',
					'strength' => 'official',
					'source_urls' => ['https://example.com/'],
				]],
				'claims' => [],
				'unknowns' => [],
				'evidence' => [['url' => 'https://example.com/']],
			]),
			'qualification_model_version' => 'evidence-v1',
			'business_fit_score' => 62,
		];
	}

	private function contact(): array
	{
		return [
			'sales_contact_id' => 40,
			'sales_company_id' => 50,
			'first_name' => null,
			'last_name' => null,
			'email' => 'anna@example.com',
			'language' => 'en',
			'do_not_contact' => false,
			'verification_status' => 'OFFICIAL_PUBLISHED',
			'channel_provenance' => json_encode([
				'email' => ['status' => 'OFFICIAL_PUBLISHED'],
			]),
		];
	}

	private function confirmation(): array
	{
		return SalesOutreachPolicy::operatorConfirmation(
			2, $this->company(), $this->contact(), true,
			'2026-12-27 00:00:00'
		);
	}

	private function draft(array $overrides = []): array
	{
		$snapshot = SalesOutreachPolicy::snapshot(
			$this->company(), $this->contact(), 'en',
			'test-model', $this->confirmation()
		);
		$message = array_merge([
			'sales_message_id' => 10,
			'conversation_id' => 20,
			'direction' => 'OUTBOUND',
			'sender_type' => 'AI',
			'subject' => 'AllStockControl for Demo Logistics AB',
			'message' => "Hello,\n\n"
				. "At Demo Logistics AB: Distributes automotive "
				. "parts from a warehouse.\n\n"
				. "AllStockControl: Track inventory inputs, "
				. "outputs and adjustments in real time.\n\n"
				. "Would you be open to a brief chat if this "
				. "is relevant?\n\n"
				. "Regards, the AllStockControl team\n\n"
				. "If you prefer to opt out, reply and we "
				. "will unsubscribe you.",
			'status' => 'PENDING_APPROVAL',
			'approved' => false,
			'updated_at' => '2026-12-27 10:00:00',
			'outreach_kind' => 'INITIAL',
			'outreach_snapshot' => json_encode($snapshot),
			'outreach_language' => 'en',
			'outreach_recipient_contact_id' => 40,
			'outreach_company_id' => 50,
			'outreach_channel' => 'EMAIL',
		], $overrides);
		if (($message['status'] ?? '') === 'APPROVED') {
			$message['approved'] = true;
			$message['outreach_approved_hash'] =
				SalesOutreachPolicy::approvalHash(
					$message, $snapshot
				);
		}
		return $message;
	}

	private function service(
		$messageRepository,
		?callable $suppressed = null,
		$emailSender = null,
		$agent = null
	): SalesMessageService {
		$conversation = $this->createMock(
			SalesConversationRepository::class
		);
		$conversation->method('findById')->willReturn([
			'conversation_id' => 20,
			'sales_lead_id' => 30,
			'sales_contact_id' => 40,
			'channel' => 'EMAIL',
			'status' => 'OPEN',
		]);
		$conversation->method('markWaitingReplyIfNotNewer')
			->willReturn(true);
		$lead = $this->createMock(SalesLeadRepository::class);
		$lead->method('findById')->willReturn([
			'sales_lead_id' => 30,
			'sales_company_id' => 50,
			'primary_contact_id' => 40,
			'stage' => 'NEW',
		]);
		$lead->method('updateAfterContactIfNotAdvanced')
			->willReturn(true);
		$company = $this->createMock(
			SalesCompanyRepository::class
		);
		$company->method('findById')
			->willReturn($this->company());
		$contact = $this->createMock(
			SalesContactRepository::class
		);
		$contact->method('findById')
			->willReturn($this->contact());
		$service = new SalesMessageService(
			$messageRepository,
			$conversation,
			$lead,
			$company,
			$contact,
			$agent,
			$emailSender
		);
		$service->setSuppressionProvider(
			$suppressed ?? static fn () => []
		);
		return $service;
	}

	public function testApproveBindsExactHash(): void
	{
		$repo = $this->createMock(SalesMessageRepository::class);
		$draft = $this->draft();
		$repo->method('findById')->willReturn($draft);
		$repo->expects($this->once())->method('approve')
			->with(
				10, 2, '2026-12-27 10:00:00',
				$this->callback(
					static fn ($hash) => is_string($hash)
						&& strlen($hash) === 64
				)
			);
		$this->service($repo)->approveMessage(
			10, 2, '2026-12-27 10:00:00'
		);
	}

	public function testApproveBlockedWhenSuppressionUnverifiable(): void
	{
		$repo = $this->createMock(SalesMessageRepository::class);
		$repo->method('findById')->willReturn($this->draft());
		$repo->expects($this->never())->method('approve');
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage(
			'suppression_unverifiable'
		);
		$this->service(
			$repo,
			static function () {
				throw new RuntimeException('lookup failed');
			}
		)->approveMessage(10, 2, '2026-12-27 10:00:00');
	}

	public function testLegacyInitialWithoutSnapshotBlocked(): void
	{
		$repo = $this->createMock(SalesMessageRepository::class);
		$legacy = $this->draft([
			'outreach_kind' => null,
			'outreach_snapshot' => null,
			'source_inbound_message_id' => null,
		]);
		$repo->method('findById')->willReturn($legacy);
		$repo->expects($this->never())->method('approve');
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('missing_snapshot');
		$this->service($repo)->approveMessage(
			10, 2, '2026-12-27 10:00:00'
		);
	}

	public function testSendExactRecipientWithMockedSender(): void
	{
		$repo = $this->createMock(SalesMessageRepository::class);
		$approved = $this->draft(['status' => 'APPROVED']);
		$repo->method('findById')->willReturn($approved);
		$repo->method('claimForSend')->willReturn(true);
		$repo->method('completeSend')->willReturn(true);
		$sender = $this->createMock(SalesEmailSender::class);
		$sender->expects($this->once())->method('send')
			->with(
				'anna@example.com',
				$approved['subject'],
				$approved['message'],
				$this->anything(),
				$this->anything(),
				$this->anything()
			)
			->willReturn([
				'provider_message_id' => '<mock@example.com>',
			]);
		$result = $this->service($repo, null, $sender)
			->sendMessage(10, '2026-12-27 10:00:00');
		$this->assertSame(
			'<mock@example.com>',
			$result['provider_message_id']
		);
	}

	public function testSendBlockedWhenNewlySuppressed(): void
	{
		$repo = $this->createMock(SalesMessageRepository::class);
		$repo->method('findById')->willReturn(
			$this->draft(['status' => 'APPROVED'])
		);
		$sender = $this->createMock(SalesEmailSender::class);
		$sender->expects($this->never())->method('send');
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('suppressed_opt_out');
		$this->service(
			$repo,
			static fn () => ['anna@example.com'],
			$sender
		)->sendMessage(10, '2026-12-27 10:00:00');
	}

	public function testSendBlockedAfterManualEditPostApproval(): void
	{
		$repo = $this->createMock(SalesMessageRepository::class);
		$approved = $this->draft(['status' => 'APPROVED']);
		$approved['message'] .= "\n\nEdited after approval.";
		$repo->method('findById')->willReturn($approved);
		$sender = $this->createMock(SalesEmailSender::class);
		$sender->expects($this->never())->method('send');
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage(
			'approval_binding_mismatch'
		);
		$this->service($repo, null, $sender)
			->sendMessage(10, '2026-12-27 10:00:00');
	}

	public function testRegenerationPreservesManualEditOnFence(): void
	{
		$repo = $this->createMock(SalesMessageRepository::class);
		// Draft changed after enqueue: expected version differs.
		$repo->method('findById')->willReturn($this->draft([
			'updated_at' => '2026-12-27 11:00:00',
			'message' => 'Manual edit preserved. '
				. 'Reply to opt out.',
		]));
		$repo->expects($this->never())
			->method('replaceOutreachDraftFenced');
		$agent = $this->createMock(AiSalesAgentClient::class);
		$agent->expects($this->never())
			->method('generateFirstOutreach');
		$this->assertFalse(
			$this->service($repo, null, null, $agent)
				->regenerateInitialOutreach(
					10,
					'2026-12-27 10:00:00',
					[],
					$this->confirmation(),
					[
						'job_id' => 5,
						'claim_token' => 'token',
						'company_id' => 50,
						'conversation_id' => 20,
						'contact_id' => 40,
						'target_message_id' => 10,
					]
				)
		);
	}
}
