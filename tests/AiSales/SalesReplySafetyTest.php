<?php

use App\AiSales\AiSalesAgentClient;
use App\AiSales\DraftGenerationDefinitiveException;
use App\AiSales\SalesCompanyRepository;
use App\AiSales\SalesContactRepository;
use App\AiSales\SalesConversationRepository;
use App\AiSales\SalesLeadRepository;
use App\AiSales\SalesMessageRepository;
use App\AiSales\SalesMessageService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * PR #41 safety/independence regressions: legacy
 * classification from real content (body_text contract),
 * exact recipient snapshot binding, consistent
 * eligibility gates and manual independence from AI.
 * AI/SMTP are mocked; no provider is contacted.
 */
final class SalesReplySafetyTest extends TestCase
{
	/** Mutable fixture state shared with mock callbacks. */
	private stdClass $state;

	private SalesMessageRepository $messages;
	private AiSalesAgentClient $ai;

	private function service(
		bool $withAi = false
	): SalesMessageService {
		$s = new stdClass();
		$s->conversation = [
			'conversation_id' => 20,
			'sales_lead_id' => 30,
			'sales_contact_id' => 40,
			'channel' => 'EMAIL',
			'status' => 'OPEN',
		];
		$s->lead = [
			'sales_lead_id' => 30,
			'sales_company_id' => 50,
			'primary_contact_id' => 40,
			'stage' => 'REPLIED',
		];
		$s->company = [
			'sales_company_id' => 50,
			'company_name' => 'Acme',
			'name' => 'Acme',
		];
		$s->contact = [
			'sales_contact_id' => 40,
			'sales_company_id' => 50,
			'first_name' => 'Ana',
			'last_name' => 'Svensson',
			'email' => 'anna@example.com',
			'do_not_contact' => false,
		];
		$s->source = [
			'sales_message_id' => 9,
			'conversation_id' => 20,
			'direction' => 'INBOUND',
			'status' => 'RECEIVED',
			'subject' => 'Re: Hola',
			'message' => 'Me interesa, ¿pueden '
				. 'darme información?',
		];
		$s->draft = [
			'sales_message_id' => 10,
			'conversation_id' => 20,
			'direction' => 'OUTBOUND',
			'sender_type' => 'USER',
			'subject' => 'Re: Hola',
			'message' => 'Borrador del operador',
			'status' => 'PENDING_APPROVAL',
			'approved' => false,
			'source_inbound_message_id' => 9,
			'reply_generation_method' => 'MANUAL',
			'reply_recipient_contact_id' => 40,
			'reply_recipient_email' => 'anna@example.com',
			'updated_at' => '2026-01-01 00:00:00',
		];
		$s->event = null;
		$s->existing = null;
		$s->newer = false;
		$s->maxDraftId = 0;
		$s->created = [];
		$s->suppressionError = false;
		$this->state = $s;

		$messages = $this->createMock(
			SalesMessageRepository::class
		);
		$messages->method('acquireAiDraftLock')
			->willReturn(true);
		$messages->method('releaseAiDraftLock');
		$messages->method('findById')
			->willReturnCallback(
				static fn (int $id): ?array => match ($id) {
					9 => $s->source,
					10 => $s->draft,
					default => null,
				}
			);
		$messages->method('findByConversationId')
			->willReturnCallback(
				static fn (): array => [
					'success' => true,
					'data' => [$s->source],
				]
			);
		$messages->method('findBySourceInboundMessageId')
			->willReturnCallback(
				static fn (): ?array => $s->existing
			);
		$messages->method('inboundClassificationForMessage')
			->willReturnCallback(
				static fn (): ?array => $s->event
			);
		$messages->method('hasNewerInbound')
			->willReturnCallback(
				static fn (): bool => $s->newer
			);
		$messages->method('maxDraftIdForSource')
			->willReturnCallback(
				static fn (): int => $s->maxDraftId
			);
		$messages->method('createAiDraft')
			->willReturnCallback(
				static function (array $data) use ($s): int {
					$s->created[] = $data;
					return 99;
				}
			);
		$this->messages = $messages;

		$conversations = $this->createMock(
			SalesConversationRepository::class
		);
		$conversations->method('findById')
			->willReturnCallback(
				static fn (): array => $s->conversation
			);
		$leads = $this->createMock(
			SalesLeadRepository::class
		);
		$leads->method('findById')
			->willReturnCallback(
				static fn (): array => $s->lead
			);
		$companies = $this->createMock(
			SalesCompanyRepository::class
		);
		$companies->method('findById')
			->willReturnCallback(
				static fn (): array => $s->company
			);
		$contacts = $this->createMock(
			SalesContactRepository::class
		);
		$contacts->method('findById')
			->willReturnCallback(
				static fn (): ?array => $s->contact
			);

		$this->ai = $this->createMock(
			AiSalesAgentClient::class
		);

		$service = new SalesMessageService(
			$messages,
			$conversations,
			$leads,
			$companies,
			$contacts,
			$withAi ? $this->ai : null
		);
		$service->setSuppressionProvider(
			static function () use ($s): array {
				if ($s->suppressionError) {
					throw new RuntimeException(
						'Suppression lookup failed.'
					);
				}
				return [];
			}
		);
		return $service;
	}

	/**
	 * Legacy inbound (no persisted event) must be
	 * classified from its real subject/body. Regression
	 * for the body vs body_text contract bug: with the
	 * bug every case below bypassed classification.
	 *
	 */
	#[DataProvider('legacyNonCommercialProvider')]
	public function testLegacyNonCommercialBlocked(
		string $subject,
		string $body,
		string $expected
	): void {
		$service = $this->service();
		$this->state->source['subject'] = $subject;
		$this->state->source['message'] = $body;
		$this->state->event = null;
		try {
			$service->createManualReplyDraft(
				20,
				9,
				'Re: Hola',
				'No debe crearse'
			);
			$this->fail(
				"Legacy {$expected} must be blocked"
			);
		} catch (DraftGenerationDefinitiveException $e) {
			$this->assertStringContainsString(
				$expected,
				$e->getMessage()
			);
		}
		$this->assertSame([], $this->state->created);
	}

	/** @return array<string,array{string,string,string}> */
	public static function legacyNonCommercialProvider(): array
	{
		$dsn = "Final-Recipient: rfc822; "
			. "anna@example.com\nAction: failed\n"
			. "Status: 5.1.1\nDiagnostic-Code: smtp; "
			. '550 mailbox unavailable';
		return [
			'opt-out es' => [
				'Re: Hola',
				'No quiero recibir más correos, '
					. 'quiero darme de baja.',
				'OPT_OUT',
			],
			'opt-out en' => [
				'Re: Hello',
				'Please unsubscribe me and stop '
					. 'emailing me.',
				'OPT_OUT',
			],
			'opt-out sv' => [
				'Re: Hej',
				'Avregistrera mig, sluta skicka mejl.',
				'OPT_OUT',
			],
			'auto es' => [
				'Respuesta automática',
				'Respuesta automática: gracias por '
					. 'su correo.',
				'AUTO_REPLY',
			],
			'auto en' => [
				'Automatic reply',
				'This is an automated message. '
					. 'Do not reply to this email.',
				'AUTO_REPLY',
			],
			'auto sv' => [
				'Automatiskt svar',
				'Detta är ett automatiskt meddelande.',
				'AUTO_REPLY',
			],
			'ooo es' => [
				'Fuera de la oficina',
				'Estoy fuera de la oficina hasta '
					. 'el lunes.',
				'OUT_OF_OFFICE',
			],
			'ooo en' => [
				'Out of office',
				'I am out of the office on leave.',
				'OUT_OF_OFFICE',
			],
			'ooo sv' => [
				'Frånvarande',
				'Jag är på semester till måndag.',
				'OUT_OF_OFFICE',
			],
			'bounce es' => [
				'Notificación de estado de entrega',
				$dsn,
				'HARD_BOUNCE',
			],
			'bounce en' => [
				'Delivery Status Notification',
				$dsn,
				'HARD_BOUNCE',
			],
			'bounce sv' => [
				'Leveransstatus',
				$dsn,
				'HARD_BOUNCE',
			],
			'ambiguous es' => [
				'Fuera de la oficina',
				'Estoy fuera de la oficina. '
					. 'No quiero recibir más correos.',
				'AMBIGUOUS',
			],
			'ambiguous en' => [
				'Out of office',
				'I am out of the office. '
					. 'Please unsubscribe me.',
				'AMBIGUOUS',
			],
			'ambiguous sv' => [
				'Frånvarande',
				'Jag är på semester. '
					. 'Avregistrera mig.',
				'AMBIGUOUS',
			],
			'unclassified empty' => [
				'Re: Hola',
				'',
				'UNCLASSIFIED',
			],
		];
	}

	public function testLegacyCommercialProceedsAndBindsSnapshot(): void
	{
		$service = $this->service();
		$result = $service->createManualReplyDraft(
			20,
			9,
			'Re: Hola',
			'Gracias por su interés.'
		);
		$this->assertSame(99, $result['sales_message_id']);
		$this->assertCount(1, $this->state->created);
		$this->assertSame(
			40,
			$this->state->created[0]
				['reply_recipient_contact_id']
		);
		$this->assertSame(
			'anna@example.com',
			$this->state->created[0]
				['reply_recipient_email']
		);
	}

	/**
	 * Persisted NULL classification is classified from
	 * content; persisted non-commercial/ambiguous and
	 * pending review block even if content looks fine.
	 *
	 */
	#[DataProvider('persistedEventProvider')]
	public function testPersistedEventGate(
		?array $event,
		string $body,
		bool $blocked
	): void {
		$service = $this->service();
		$this->state->event = $event;
		$this->state->source['message'] = $body;
		if (!$blocked) {
			$service->createManualReplyDraft(
				20,
				9,
				'Re: Hola',
				'Borrador válido'
			);
			$this->assertCount(1, $this->state->created);
			return;
		}
		$this->expectException(
			DraftGenerationDefinitiveException::class
		);
		$service->createManualReplyDraft(
			20,
			9,
			'Re: Hola',
			'No debe crearse'
		);
	}

	/** @return array<string,array{mixed,string,bool}> */
	public static function persistedEventProvider(): array
	{
		$commercial = 'Me interesa, gracias.';
		$optOut = 'Please unsubscribe me.';
		return [
			'null classification, commercial content' => [
				[
					'classification' => null,
					'review_status' => 'NONE',
				],
				$commercial,
				false,
			],
			'null classification, opt-out content' => [
				[
					'classification' => null,
					'review_status' => 'NONE',
				],
				$optOut,
				true,
			],
			'empty classification, opt-out content' => [
				[
					'classification' => '',
					'review_status' => 'NONE',
				],
				$optOut,
				true,
			],
			'persisted ambiguous' => [
				[
					'classification' => 'AMBIGUOUS',
					'review_status' => 'NONE',
				],
				$commercial,
				true,
			],
			'persisted unclassified' => [
				[
					'classification' => 'UNCLASSIFIED',
					'review_status' => 'NONE',
				],
				$commercial,
				true,
			],
			'persisted opt-out' => [
				[
					'classification' => 'OPT_OUT',
					'review_status' => 'NONE',
				],
				$commercial,
				true,
			],
			'pending review' => [
				[
					'classification' => 'COMMERCIAL_REPLY',
					'review_status' => 'PENDING_REVIEW',
				],
				$commercial,
				true,
			],
		];
	}

	public function testMissingConversationContactFailsClosedDespiteLeadPrimary(): void
	{
		$service = $this->service();
		$this->state->conversation['sales_contact_id']
			= null;
		// Lead primary (40) exists but must never be
		// substituted for the exact conversation contact.
		$this->assertSame(
			40,
			$this->state->lead['primary_contact_id']
		);
		$this->expectException(
			DraftGenerationDefinitiveException::class
		);
		$this->expectExceptionMessage(
			'Sales contact not found for conversation.'
		);
		$service->createManualReplyDraft(
			20,
			9,
			'Re: Hola',
			'No debe crearse'
		);
	}

	public function testRecipientEmailChangeBlocksApproveAndEdit(): void
	{
		$service = $this->service();
		$this->state->contact['email']
			= 'changed@example.com';
		try {
			$service->approveMessage(
				10,
				1,
				'2026-01-01 00:00:00'
			);
			$this->fail('Approve must block on change');
		} catch (DraftGenerationDefinitiveException $e) {
			$this->assertStringContainsString(
				'recipient changed',
				$e->getMessage()
			);
		}
		$this->expectException(
			DraftGenerationDefinitiveException::class
		);
		$service->assertReplyDraftEditable(10);
	}

	public function testLegacyDraftWithoutSnapshotBlocked(): void
	{
		$service = $this->service();
		$this->state->draft['reply_recipient_contact_id']
			= null;
		$this->state->draft['reply_recipient_email'] = null;
		$this->expectException(
			DraftGenerationDefinitiveException::class
		);
		$this->expectExceptionMessage(
			'no exact recipient snapshot'
		);
		$service->approveMessage(
			10,
			1,
			'2026-01-01 00:00:00'
		);
	}

	public function testClassificationChangeAfterDraftBlocksApprove(): void
	{
		$service = $this->service();
		$this->state->event = [
			'classification' => 'OPT_OUT',
			'review_status' => 'NONE',
		];
		$this->expectException(
			DraftGenerationDefinitiveException::class
		);
		$service->approveMessage(
			10,
			1,
			'2026-01-01 00:00:00'
		);
	}

	public function testClosedConversationAndDoNotContactBlock(): void
	{
		$service = $this->service();
		$this->state->conversation['status'] = 'CLOSED';
		try {
			$service->createManualReplyDraft(
				20,
				9,
				'Re: Hola',
				'No debe crearse'
			);
			$this->fail('Closed must block');
		} catch (DraftGenerationDefinitiveException $e) {
			$this->assertStringContainsString(
				'open conversation',
				$e->getMessage()
			);
		}
		$this->state->conversation['status'] = 'OPEN';
		$this->state->contact['do_not_contact'] = true;
		$this->expectException(
			DraftGenerationDefinitiveException::class
		);
		$this->expectExceptionMessage('do not contact');
		$service->createManualReplyDraft(
			20,
			9,
			'Re: Hola',
			'No debe crearse'
		);
	}

	public function testSuppressionLookupFailureFailsClosed(): void
	{
		$service = $this->service();
		$this->state->suppressionError = true;
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage(
			'suppression_unverifiable'
		);
		$service->createManualReplyDraft(
			20,
			9,
			'Re: Hola',
			'No debe crearse'
		);
	}

	/**
	 * Manual creation during a slow AI generation wins;
	 * the AI result must not overwrite it. The AI mock
	 * simulates the operator creating a manual draft
	 * while the provider call is in flight.
	 */
	public function testManualCreatedDuringSlowAiWins(): void
	{
		$service = $this->service(true);
		$state = $this->state;
		$this->ai->method('generateReply')
			->willReturnCallback(
				static function () use ($state): array {
					$state->existing = [
						'sales_message_id' => 77,
						'conversation_id' => 20,
						'status' => 'PENDING_APPROVAL',
						'source_inbound_message_id' => 9,
						'reply_generation_method'
							=> 'MANUAL',
						'subject' => 'Re: Hola',
						'message' => 'Manual del operador',
					];
					$state->maxDraftId = 77;
					return [
						'subject' => 'Re: Hola',
						'message' => 'Respuesta IA',
						'model' => 'test-model',
					];
				}
			);
		$result = $service->generateAiDraft(20, 9);
		$this->assertSame(77, $result['sales_message_id']);
		$this->assertFalse($result['created']);
		$this->assertSame([], $state->created);
	}

	public function testManualDiscardedDuringAiIsNotRecreated(): void
	{
		$service = $this->service(true);
		$state = $this->state;
		$this->ai->method('generateReply')
			->willReturnCallback(
				static function () use ($state): array {
					$state->existing = [
						'sales_message_id' => 77,
						'conversation_id' => 20,
						'status' => 'DISCARDED',
						'source_inbound_message_id' => 9,
					];
					$state->maxDraftId = 77;
					return [
						'subject' => 'Re: Hola',
						'message' => 'Respuesta IA',
						'model' => 'test-model',
					];
				}
			);
		try {
			$service->generateAiDraft(20, 9);
			$this->fail('Discarded must not be recreated');
		} catch (DraftGenerationDefinitiveException $e) {
			$this->assertStringContainsString(
				'draft_discarded',
				$e->getMessage()
			);
		}
		$this->assertSame([], $state->created);
	}

	public function testAiFailureLeavesManualPathAvailable(): void
	{
		$service = $this->service(true);
		$this->ai->method('generateReply')
			->willThrowException(
				new RuntimeException('provider timeout')
			);
		try {
			$service->generateAiDraft(20, 9);
			$this->fail('AI failure expected');
		} catch (RuntimeException $e) {
			$this->assertSame(
				'provider timeout',
				$e->getMessage()
			);
		}
		// No lock is held after failure: manual succeeds.
		$result = $service->createManualReplyDraft(
			20,
			9,
			'Re: Hola',
			'Manual tras fallo IA'
		);
		$this->assertSame(99, $result['sales_message_id']);
	}

	public function testNewerInboundDuringAiMakesResultStale(): void
	{
		$service = $this->service(true);
		$state = $this->state;
		$this->ai->method('generateReply')
			->willReturnCallback(
				static function () use ($state): array {
					$state->newer = true;
					return [
						'subject' => 'Re: Hola',
						'message' => 'Respuesta IA',
						'model' => 'test-model',
					];
				}
			);
		$this->expectException(
			DraftGenerationDefinitiveException::class
		);
		$service->generateAiDraft(20, 9);
	}

	public function testRegenerateOperatorDraftNeedsConfirmationAndAiFailurePreserves(): void
	{
		$service = $this->service(true);
		$this->ai->expects($this->never())
			->method('generateReply');
		$this->expectException(
			DraftGenerationDefinitiveException::class
		);
		$this->expectExceptionMessage(
			'explicit confirmation'
		);
		$service->regenerateDraft(
			10,
			'2026-01-01 00:00:00',
			false
		);
	}

	public function testRegenerateRecipientChangeBlockedBeforeAi(): void
	{
		$service = $this->service(true);
		$this->state->contact['email']
			= 'changed@example.com';
		$this->ai->expects($this->never())
			->method('generateReply');
		$this->expectException(
			DraftGenerationDefinitiveException::class
		);
		$service->regenerateDraft(
			10,
			'2026-01-01 00:00:00',
			true
		);
	}
}
