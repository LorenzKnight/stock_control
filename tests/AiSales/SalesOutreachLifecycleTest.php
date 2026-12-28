<?php

use App\AiSales\AiSalesAgentClient;
use App\AiSales\AiSalesAgentRequestException;
use App\AiSales\AiSalesAgentTimeoutException;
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
			'qualification_status' => 'COMPLETED',
			'qualification_level' => 'MEDIUM',
			'qualification_score' => 62,
			'qualification_reason' => 'Inventory relevance.',
			'contact_search_status' => 'COMPLETED',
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
		// Generated drafts carry no communication
		// confirmation; it is bound only at approval, so
		// only APPROVED fixtures include it in the snapshot.
		$withConfirmation =
			($overrides['status'] ?? 'PENDING_APPROVAL')
				=== 'APPROVED';
		$snapshot = SalesOutreachPolicy::snapshot($this->company(), $this->contact(), 'en', 'test-model', $withConfirmation ? $this->confirmation() : null);
		$template = SalesOutreachPolicy::templateDraft(SalesOutreachPolicy::context($this->company(), $this->contact(), 'en'));
		$message = array_merge([
			'sales_message_id'=>10,'conversation_id'=>20,'direction'=>'OUTBOUND','sender_type'=>'AI',
			'subject'=>$template['subject'],'message'=>$template['message'],'status'=>'PENDING_APPROVAL','approved'=>false,
			'updated_at'=>'2026-12-27 10:00:00','outreach_kind'=>'INITIAL','outreach_snapshot'=>json_encode($snapshot),
			'outreach_assertions'=>json_encode($template['assertions']),'outreach_claim_refs'=>json_encode($template['claim_refs']),
			'outreach_language'=>'en','outreach_recipient_contact_id'=>40,'outreach_company_id'=>50,'outreach_channel'=>'EMAIL',
		], $overrides);
		if (($message['status'] ?? '') === 'APPROVED') { $message['approved']=true; $message['outreach_approved_hash']=SalesOutreachPolicy::approvalHash($message,$snapshot); }
		return $message;
	}

	private function service(
		$messageRepository,
		?callable $suppressed = null,
		$emailSender = null,
		$agent = null,
		array $companyOverrides = [],
		array $contactOverrides = []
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
		$company->method('findById')->willReturn(
			array_merge($this->company(), $companyOverrides)
		);
		$contact = $this->createMock(
			SalesContactRepository::class
		);
		$contact->method('findById')->willReturn(
			array_merge($this->contact(), $contactOverrides)
		);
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
		$captured = [];
		$repo->expects($this->once())->method('approve')
			->willReturnCallback(
				function (
					$id, $user, $expected, $hash, $snap
				) use (&$captured): void {
					$captured = [$hash, $snap];
				}
			);
		$this->service($repo)->approveMessage(
			10, 2, '2026-12-27 10:00:00',
			$this->confirmation()
		);
		[$hash, $snap] = $captured;
		// Confirmation and updated snapshot persist in the
		// same approve() transition as the approval hash.
		$this->assertSame(
			$this->confirmation(),
			$snap['operator_confirmation']
		);
		$generated = json_decode(
			$draft['outreach_snapshot'], true
		);
		$this->assertEmpty(
			$generated['operator_confirmation']
		);
		$this->assertSame($generated['hash'], $snap['hash']);
		$this->assertSame(
			SalesOutreachPolicy::approvalHash($draft, $snap),
			$hash
		);
	}

	public function testApproveWithoutConfirmationFails(): void
	{
		$repo = $this->createMock(SalesMessageRepository::class);
		$repo->method('findById')->willReturn($this->draft());
		$repo->expects($this->never())->method('approve');
		try {
			$this->service($repo)->approveMessage(
				10, 2, '2026-12-27 10:00:00'
			);
			$this->fail('Approval without confirmation passed');
		} catch (RuntimeException $e) {
			$this->assertStringContainsString(
				'OUTREACH_CONFIRMATION_REQUIRED',
				$e->getMessage()
			);
		}
	}

	public function testStoredGenerationConfirmationDoesNotApprove(): void
	{
		// A confirmation stored by the old generation flow
		// never substitutes the explicit approval action.
		$legacy = $this->draft();
		$snapshot = SalesOutreachPolicy::snapshot(
			$this->company(), $this->contact(), 'en',
			'test-model', $this->confirmation()
		);
		$legacy['outreach_snapshot'] = json_encode($snapshot);
		$repo = $this->createMock(SalesMessageRepository::class);
		$repo->method('findById')->willReturn($legacy);
		$repo->expects($this->never())->method('approve');
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage(
			'OUTREACH_CONFIRMATION_REQUIRED'
		);
		$this->service($repo)->approveMessage(
			10, 2, '2026-12-27 10:00:00'
		);
	}

	public function testConfirmationDoesNotHideMaterialChange(): void
	{
		$repo = $this->createMock(SalesMessageRepository::class);
		$repo->method('findById')->willReturn($this->draft());
		$repo->expects($this->never())->method('approve');
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('material_context_changed');
		$this->service(
			$repo, null, null, null,
			['business_fit_score' => 99]
		)->approveMessage(
			10, 2, '2026-12-27 10:00:00',
			$this->confirmation()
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
		)->approveMessage(
			10, 2, '2026-12-27 10:00:00',
			$this->confirmation()
		);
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
		$this->expectExceptionMessage('legacy_regeneration_required');
		$this->service($repo)->approveMessage(10, 2, '2026-12-27 10:00:00', $this->confirmation());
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
	private function templateAgent()
	{
		$agent = $this->createMock(AiSalesAgentClient::class);
		$template = SalesOutreachPolicy::templateDraft(
			SalesOutreachPolicy::context(
				$this->company(), $this->contact(), 'en'
			)
		);
		$agent->method('generateFirstOutreach')
			->willReturn($template + ['model' => 'test-model']);
		return $agent;
	}

	public function testGenerateWithoutConfirmationPendingDraft(): void
	{
		$repo = $this->createMock(SalesMessageRepository::class);
		$repo->method('findInitialOutreachScope')
			->willReturn(null);
		$repo->method('findByConversationId')->willReturn([
			'success' => true, 'data' => [],
		]);
		$captured = null;
		$repo->expects($this->once())->method('createAiDraft')
			->willReturnCallback(
				function (array $data) use (&$captured): int {
					$captured = $data;
					return 77;
				}
			);
		$result = $this->service(
			$repo, null, null, $this->templateAgent()
		)->generateFirstOutreach(20, 60, 'en', [], null);
		$this->assertSame('PENDING_APPROVAL', $result['status']);
		$this->assertTrue($result['created']);
		$this->assertSame(
			'PENDING_APPROVAL', $captured['status']
		);
		$this->assertFalse($captured['approved']);
		$snapshot = json_decode(
			$captured['outreach_snapshot'], true
		);
		// No confirmation is fabricated or stored.
		$this->assertEmpty($snapshot['operator_confirmation']);
		$this->assertSame(
			[],
			SalesOutreachPolicy::staleReasons(
				$snapshot, $this->company(), $this->contact()
			)
		);
	}

	public function testGenerateBlockedRecipientsNeverCallAgent(): void
	{
		$cases = [
			// [contact overrides, suppressed provider, reason]
			[
				['do_not_contact' => true],
				static fn () => [], 'do_not_contact',
			],
			[
				['verification_status' => 'REJECTED'],
				static fn () => [], 'rejected_contact',
			],
			[
				[],
				static fn () => ['anna@example.com'],
				'suppressed_opt_out',
			],
			[
				[],
				static function () {
					throw new RuntimeException('lookup failed');
				},
				'suppression_unverifiable',
			],
		];
		foreach ($cases as [$overrides, $provider, $reason]) {
			$repo = $this->createMock(
				SalesMessageRepository::class
			);
			$repo->method('findInitialOutreachScope')
				->willReturn(null);
			$repo->method('findByConversationId')
				->willReturn(['success' => true, 'data' => []]);
			$repo->expects($this->never())
				->method('createAiDraft');
			$agent = $this->createMock(
				AiSalesAgentClient::class
			);
			$agent->expects($this->never())
				->method('generateFirstOutreach');
			try {
				$this->service(
					$repo, $provider, null, $agent,
					[], $overrides
				)->generateFirstOutreach(
					20, 60, 'en', null, null
				);
				$this->fail('Blocked generation passed: '
					. $reason);
			} catch (Throwable $e) {
				$this->assertStringContainsString(
					$reason, $e->getMessage()
				);
			}
		}
	}

	public function testRegenerateWithoutConfirmationDropsStoredOne(): void
	{
		// Even an approved draft with a bound confirmation
		// regenerates into an unconfirmed pending draft.
		$approved = $this->draft(['status' => 'APPROVED']);
		$repo = $this->createMock(SalesMessageRepository::class);
		$repo->method('findById')->willReturn($approved);
		$captured = null;
		$repo->expects($this->once())
			->method('replaceOutreachDraft')
			->willReturnCallback(
				function (
					$id, $subject, $message, $expected,
					$snapshot
				) use (&$captured): bool {
					$captured = $snapshot;
					return true;
				}
			);
		$this->assertTrue(
			$this->service(
				$repo, null, null, $this->templateAgent()
			)->regenerateInitialOutreach(
				10, '2026-12-27 10:00:00', [], null
			)
		);
		$this->assertEmpty($captured['operator_confirmation']);
	}

	public function testSendWithoutStoredConfirmationNoSmtp(): void
	{
		$approved = $this->draft(['status' => 'APPROVED']);
		$snapshot = SalesOutreachPolicy::snapshot(
			$this->company(), $this->contact(), 'en',
			'test-model', null
		);
		$approved['outreach_snapshot'] =
			json_encode($snapshot);
		$approved['outreach_approved_hash'] =
			SalesOutreachPolicy::approvalHash(
				$approved, $snapshot
			);
		$repo = $this->createMock(SalesMessageRepository::class);
		$repo->method('findById')->willReturn($approved);
		$repo->expects($this->never())->method('claimForSend');
		$sender = $this->createMock(SalesEmailSender::class);
		$sender->expects($this->never())->method('send');
		try {
			// A caller-supplied confirmation at send time
			// must not substitute the approved binding.
			$this->service($repo, null, $sender)->sendMessage(
				10, '2026-12-27 10:00:00',
				$this->confirmation()
			);
			$this->fail('Send without confirmation passed');
		} catch (RuntimeException $e) {
			$this->assertStringContainsString(
				'OUTREACH_CONFIRMATION_REQUIRED',
				$e->getMessage()
			);
		}
	}

	public function testAgentHttpFailureFallsBackToTemplate(): void
	{
		// Production regression: agent HTTP 500 threw before
		// the deterministic fallback, so no draft existed.
		$cases = [
			[new AiSalesAgentRequestException(
				'AI Sales Agent returned HTTP 500.', 500, null,
				'provider_service_failure', 'abc123abc123'
			), 'provider_service_failure'],
			[new AiSalesAgentRequestException(
				'AI Sales Agent returned HTTP 500.', 500, null,
				'provider_rate_limited', 'abc123abc123'
			), 'provider_rate_limited'],
			[new AiSalesAgentRequestException(
				'AI Sales Agent returned HTTP 500.', 500, null,
				'invalid_structured_response', null
			), 'invalid_structured_response'],
			[new AiSalesAgentRequestException(
				'AI Sales Agent returned HTTP 500.', 500, null,
				'provider_auth_config', null
			), 'provider_auth_config'],
			[new AiSalesAgentTimeoutException('timed out'),
				'provider_timeout'],
			[new RuntimeException(
				'AI Sales Agent returned an outreach '
				. 'without an email subject.'
			), 'missing_subject'],
		];
		foreach (['es', 'en', 'sv'] as $language) {
			foreach ($cases as [$error, $category]) {
				$repo = $this->createMock(
					SalesMessageRepository::class
				);
				$repo->method('findInitialOutreachScope')
					->willReturn(null);
				$repo->method('findByConversationId')
					->willReturn(['success' => true, 'data' => []]);
				$captured = null;
				$repo->expects($this->once())
					->method('createAiDraft')
					->willReturnCallback(
						function (array $data) use (&$captured): int {
							$captured = $data;
							return 88;
						}
					);
				$agent = $this->createMock(
					AiSalesAgentClient::class
				);
				$agent->method('generateFirstOutreach')
					->willThrowException($error);
				$sender = $this->createMock(
					SalesEmailSender::class
				);
				$sender->expects($this->never())->method('send');
				$result = $this->service(
					$repo, null, $sender, $agent
				)->generateFirstOutreach(
					20, 60, $language, [], null
				);
				$this->assertSame(
					'PENDING_APPROVAL', $result['status']
				);
				$this->assertSame(
					'template-fallback-v2', $captured['ai_model']
				);
				$this->assertFalse($captured['approved']);
				$snapshot = json_decode(
					$captured['outreach_snapshot'], true
				);
				$this->assertSame(
					'template_fallback',
					$snapshot['generation']['method']
				);
				$this->assertSame(
					$category,
					$snapshot['generation']['failure_category']
				);
				$this->assertEmpty(
					$snapshot['operator_confirmation']
				);
				$this->assertSame(
					$language, $captured['outreach_language']
				);
			}
		}
	}

	public function testRegenerateAgentFailureFallsBack(): void
	{
		$draft = $this->draft();
		$repo = $this->createMock(SalesMessageRepository::class);
		$repo->method('findById')->willReturn($draft);
		$captured = null;
		$repo->expects($this->once())
			->method('replaceOutreachDraft')
			->willReturnCallback(
				function (
					$id, $subject, $message, $expected,
					$snapshot
				) use (&$captured): bool {
					$captured = $snapshot;
					return true;
				}
			);
		$agent = $this->createMock(AiSalesAgentClient::class);
		$agent->method('generateFirstOutreach')
			->willThrowException(
				new AiSalesAgentRequestException(
					'AI Sales Agent returned HTTP 500.', 500,
					null, 'content_validation', 'def456def456'
				)
			);
		$this->assertTrue(
			$this->service($repo, null, null, $agent)
				->regenerateInitialOutreach(
					10, '2026-12-27 10:00:00', [], null
				)
		);
		$this->assertSame(
			'template_fallback', $captured['generation']['method']
		);
		$this->assertSame(
			'content_validation',
			$captured['generation']['failure_category']
		);
		$this->assertEmpty($captured['operator_confirmation']);
	}
}
