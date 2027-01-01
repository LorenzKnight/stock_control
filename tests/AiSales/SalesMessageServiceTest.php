<?php

use App\AiSales\SalesMessageRepository;
use App\AiSales\SalesConversationRepository;
use App\AiSales\SalesLeadRepository;
use App\AiSales\SalesCompanyRepository;
use App\AiSales\SalesContactRepository;
use App\AiSales\AiSalesAgentClient;
use App\AiSales\SalesMessageService;
use PHPUnit\Framework\TestCase;
use App\AiSales\SalesEmailSender;
use App\AiSales\SalesOutreachPolicy;

final class SalesMessageServiceTest extends TestCase
{
	private function validMessage(
		array $overrides = []
	): array {
		return array_replace(
			[
				"sales_message_id" => 10,
				"conversation_id" => 20,
				"direction" => "OUTBOUND",
				"sender_type" => "AI",
				"subject" => "Test subject",
				"message" => "Test message",
				"status" => "APPROVED",
				"ai_generated" => true,
				"approved" => true,
				"approved_by_user_id" => 1,
				"approved_at" =>
					"2026-10-01 10:00:00",
				"sent_at" => null,
				"received_at" => null,
				"created_at" =>
					"2026-10-01 09:00:00",
				"updated_at" =>
					"2026-10-01 10:00:00",
				"source_inbound_message_id" => 9,
				"reply_recipient_contact_id" => 40,
				"reply_recipient_email" =>
					"anna@example.com"
			],
			$overrides
		);
	}


	private function validConversation(
		array $overrides = []
	): array {
		return array_replace(
			[
				"conversation_id" => 20,
				"sales_lead_id" => 30,
				"sales_contact_id" => 40,
				"channel" => "EMAIL",
				"subject" =>
					"Inventory management solution for Demo Logistics AB",
				"status" => "OPEN",
				"last_message_at" => null
			],
			$overrides
		);
	}


	private function validLead(
		array $overrides = []
	): array {
		return array_replace(
			[
				"sales_lead_id" => 30,
				"sales_company_id" => 50,
				"primary_contact_id" => 40,
				"market" => "SWEDEN",
				"country" => "Sweden",
				"language" => "en",
				"stage" => "NEW",
				"last_contact_at" => null,
				"next_action" => null,
				"next_action_at" => null
			],
			$overrides
		);
	}


	private function validCompany(
		array $overrides = []
	): array {
		return array_replace(
			[
				"sales_company_id" => 50,
				"company_name" => "Demo Logistics AB",
				"website" => null,
				"domain" => null,
				"market" => "SWEDEN",
				"country" => "Sweden",
				"country_code" => "SE",
				"city" => "Göteborg",
				"industry" => "Logistics",
				"language" => "en",
				"description" => null,
				"qualification_status" => "COMPLETED",
				"qualification_level" => "HIGH",
				"qualification_score" => 82,
				"qualification_reason" =>
					"Strong inventory relevance.",
				"contact_search_status" => "COMPLETED"
			],
			$overrides
		);
	}


	private function validContact(
		array $overrides = []
	): array {
		return array_replace(
			[
				"sales_contact_id" => 40,
				"sales_company_id" => 50,
				"first_name" => "Anna",
				"last_name" => "Svensson",
				"job_title" => "Operations Manager",
				"email" => "anna@example.com",
				"linkedin_url" => null,
				"language" => "en",
				"is_primary" => true,
				"do_not_contact" => false,
				"verification_status" => "OFFICIAL_PUBLISHED",
				"channel_provenance" => json_encode([
					"email" => [
						"status" => "OFFICIAL_PUBLISHED"
					]
				])
			],
			$overrides
		);
	}


	public function testGetMessagesRejectsInvalidConversationId(): void
	{
		$messageRepository =
			$this->createMock(
				SalesMessageRepository::class
			);

		$conversationRepository =
			$this->createMock(
				SalesConversationRepository::class
			);

		$leadRepository =
			$this->createMock(
				SalesLeadRepository::class
			);

		$messageRepository
			->expects($this->never())
			->method(
				'findByConversationId'
			);

		$service =
			new SalesMessageService(
				$messageRepository,
				$conversationRepository,
				$leadRepository
			);
		$service->setSuppressionProvider(
			static fn () => []
		);

		$this->expectException(
			InvalidArgumentException::class
		);

		$this->expectExceptionMessage(
			"Invalid conversation ID."
		);

		$service->getMessagesByConversation(
			0
		);
	}


	public function testGetMessagesReturnsEmptyArrayWhenNoMessagesExist(): void
	{
		$messageRepository =
			$this->createMock(
				SalesMessageRepository::class
			);

		$conversationRepository =
			$this->createMock(
				SalesConversationRepository::class
			);

		$leadRepository =
			$this->createMock(
				SalesLeadRepository::class
			);

		$messageRepository
			->expects($this->once())
			->method(
				'findByConversationId'
			)
			->with(20)
			->willReturn([
				"success" => true,
				"data" => []
			]);

		$service =
			new SalesMessageService(
				$messageRepository,
				$conversationRepository,
				$leadRepository
			);
		$service->setSuppressionProvider(
			static fn () => []
		);

		$result =
			$service->getMessagesByConversation(
				20
			);

		$this->assertSame(
			[],
			$result
		);
	}


	public function testGetMessagesReturnsEmptyArrayWhenRepositoryFails(): void
	{
		$messageRepository =
			$this->createMock(
				SalesMessageRepository::class
			);

		$conversationRepository =
			$this->createMock(
				SalesConversationRepository::class
			);

		$leadRepository =
			$this->createMock(
				SalesLeadRepository::class
			);

		$messageRepository
			->expects($this->once())
			->method(
				'findByConversationId'
			)
			->with(20)
			->willReturn([
				"success" => false,
				"data" => []
			]);

		$service =
			new SalesMessageService(
				$messageRepository,
				$conversationRepository,
				$leadRepository
			);
		$service->setSuppressionProvider(
			static fn () => []
		);

		$result =
			$service->getMessagesByConversation(
				20
			);

		$this->assertSame(
			[],
			$result
		);
	}


	public function testGetMessagesNormalizesValues(): void
	{
		$messageRepository =
			$this->createMock(
				SalesMessageRepository::class
			);

		$conversationRepository =
			$this->createMock(
				SalesConversationRepository::class
			);

		$leadRepository =
			$this->createMock(
				SalesLeadRepository::class
			);

		$messageRepository
			->expects($this->once())
			->method(
				'findByConversationId'
			)
			->with(20)
			->willReturn([
				"success" => true,
				"data" => [
					[
						"sales_message_id" => "10",
						"conversation_id" => "20",
						"direction" => "OUTBOUND",
						"sender_type" => "AI",
						"status" => "SENT",
						"ai_generated" => "t",
						"approved" => "1",
						"approved_by_user_id" => "7"
					]
				]
			]);

		$service =
			new SalesMessageService(
				$messageRepository,
				$conversationRepository,
				$leadRepository
			);
		$service->setSuppressionProvider(
			static fn () => []
		);

		$result =
			$service->getMessagesByConversation(
				20
			);

		$this->assertCount(
			1,
			$result
		);

		$this->assertSame(
			10,
			$result[0]["sales_message_id"]
		);

		$this->assertSame(
			20,
			$result[0]["conversation_id"]
		);

		$this->assertSame(
			7,
			$result[0]["approved_by_user_id"]
		);

		$this->assertSame(
			"OUTBOUND",
			$result[0]["direction"]
		);

		$this->assertSame(
			"AI",
			$result[0]["sender_type"]
		);

		$this->assertSame(
			"SENT",
			$result[0]["status"]
		);

		$this->assertTrue(
			$result[0]["ai_generated"]
		);

		$this->assertTrue(
			$result[0]["approved"]
		);
	}


	public function testGetMessagesNormalizesFalseBooleans(): void
	{
		$messageRepository =
			$this->createMock(
				SalesMessageRepository::class
			);

		$conversationRepository =
			$this->createMock(
				SalesConversationRepository::class
			);

		$leadRepository =
			$this->createMock(
				SalesLeadRepository::class
			);

		$messageRepository
			->method(
				'findByConversationId'
			)
			->willReturn([
				"success" => true,
				"data" => [
					[
						"sales_message_id" => "10",
						"conversation_id" => "20",
						"direction" => "OUTBOUND",
						"sender_type" => "AI",
						"status" => "DRAFT",
						"ai_generated" => "f",
						"approved" => "f",
						"approved_by_user_id" => null
					]
				]
			]);

		$service =
			new SalesMessageService(
				$messageRepository,
				$conversationRepository,
				$leadRepository
			);
		$service->setSuppressionProvider(
			static fn () => []
		);

		$result =
			$service->getMessagesByConversation(
				20
			);

		$this->assertFalse(
			$result[0]["ai_generated"]
		);

		$this->assertFalse(
			$result[0]["approved"]
		);

		$this->assertNull(
			$result[0]["approved_by_user_id"]
		);
	}


	public function testApproveRejectsInvalidMessageId(): void
	{
		$messageRepository =
			$this->createMock(
				SalesMessageRepository::class
			);

		$conversationRepository =
			$this->createMock(
				SalesConversationRepository::class
			);

		$leadRepository =
			$this->createMock(
				SalesLeadRepository::class
			);

		$messageRepository
			->expects($this->never())
			->method('findById');

		$service =
			new SalesMessageService(
				$messageRepository,
				$conversationRepository,
				$leadRepository
			);
		$service->setSuppressionProvider(
			static fn () => []
		);

		$this->expectException(
			InvalidArgumentException::class
		);

		$this->expectExceptionMessage(
			"Invalid sales message ID."
		);

		$service->approveMessage(
			0,
			1, '2026-01-01 00:00:00');
	}


	public function testApproveRejectsInvalidUserId(): void
	{
		$messageRepository =
			$this->createMock(
				SalesMessageRepository::class
			);

		$conversationRepository =
			$this->createMock(
				SalesConversationRepository::class
			);

		$leadRepository =
			$this->createMock(
				SalesLeadRepository::class
			);

		$messageRepository
			->expects($this->never())
			->method('findById');

		$service =
			new SalesMessageService(
				$messageRepository,
				$conversationRepository,
				$leadRepository
			);
		$service->setSuppressionProvider(
			static fn () => []
		);

		$this->expectException(
			InvalidArgumentException::class
		);

		$this->expectExceptionMessage(
			"Invalid approving user ID."
		);

		$service->approveMessage(
			10,
			0, '2026-01-01 00:00:00');
	}


	public function testApproveRejectsMissingMessage(): void
	{
		$messageRepository =
			$this->createMock(
				SalesMessageRepository::class
			);

		$conversationRepository =
			$this->createMock(
				SalesConversationRepository::class
			);

		$leadRepository =
			$this->createMock(
				SalesLeadRepository::class
			);

		$messageRepository
			->expects($this->once())
			->method('findById')
			->with(10)
			->willReturn(null);

		$messageRepository
			->expects($this->never())
			->method('approve');

		$service =
			new SalesMessageService(
				$messageRepository,
				$conversationRepository,
				$leadRepository
			);
		$service->setSuppressionProvider(
			static fn () => []
		);

		$this->expectException(
			Exception::class
		);

		$this->expectExceptionMessage(
			"Sales message not found."
		);

		$service->approveMessage(
			10,
			1, '2026-01-01 00:00:00');
	}


	public function testApproveRejectsMessageNotPendingApproval(): void
	{
		$messageRepository =
			$this->createMock(
				SalesMessageRepository::class
			);

		$conversationRepository =
			$this->createMock(
				SalesConversationRepository::class
			);

		$leadRepository =
			$this->createMock(
				SalesLeadRepository::class
			);

		$messageRepository
			->method('findById')
			->willReturn(
				$this->validMessage([
					"status" => "DRAFT"
				])
			);

		$messageRepository
			->expects($this->never())
			->method('approve');

		$service =
			new SalesMessageService(
				$messageRepository,
				$conversationRepository,
				$leadRepository
			);
		$service->setSuppressionProvider(
			static fn () => []
		);

		$this->expectException(
			Exception::class
		);

		$this->expectExceptionMessage(
			"Only messages pending approval can be approved."
		);

		$service->approveMessage(
			10,
			1, '2026-01-01 00:00:00');
	}


	public function testApproveRejectsInboundMessage(): void
	{
		$messageRepository =
			$this->createMock(
				SalesMessageRepository::class
			);

		$conversationRepository =
			$this->createMock(
				SalesConversationRepository::class
			);

		$leadRepository =
			$this->createMock(
				SalesLeadRepository::class
			);

		$messageRepository
			->method('findById')
			->willReturn(
				$this->validMessage([
					"status" =>
						"PENDING_APPROVAL",
					"direction" =>
						"INBOUND"
				])
			);

		$messageRepository
			->expects($this->never())
			->method('approve');

		$service =
			new SalesMessageService(
				$messageRepository,
				$conversationRepository,
				$leadRepository
			);
		$service->setSuppressionProvider(
			static fn () => []
		);

		$this->expectException(
			Exception::class
		);

		$this->expectExceptionMessage(
			"Only outbound messages can be approved."
		);

		$service->approveMessage(
			10,
			1, '2026-01-01 00:00:00');
	}


	public function testApproveApprovesValidOutboundMessage(): void
	{
		$messageRepository =
			$this->createMock(
				SalesMessageRepository::class
			);

		$conversationRepository =
			$this->createMock(
				SalesConversationRepository::class
			);

		$leadRepository =
			$this->createMock(
				SalesLeadRepository::class
			);

		$contactRepository =
			$this->createMock(
				SalesContactRepository::class
			);

		$contactRepository
			->method('findById')
			->willReturn($this->validContact());

		$messageRepository
			->method('findById')
			->willReturnMap([
				[10, $this->validMessage([
					"status" => "PENDING_APPROVAL",
					"direction" => "OUTBOUND",
					"approved" => false,
				])],
				[9, [
					"sales_message_id" => 9,
					"conversation_id" => 20,
					"direction" => "INBOUND",
					"status" => "RECEIVED",
					"subject" => "Re: Hola",
					"message" => "Me interesa, gracias.",
				]],
			]);

		$conversationRepository
			->method('findById')
			->willReturn($this->validConversation());

		$leadRepository
			->method('findById')
			->willReturn($this->validLead());

		$messageRepository
			->expects($this->once())
			->method('approve')
			->with(
				10,
				7
			);

		$service =
			new SalesMessageService(
				$messageRepository,
				$conversationRepository,
				$leadRepository,
				null,
				$contactRepository
			);
		$service->setSuppressionProvider(
			static fn () => []
		);

		$service->approveMessage(
			10,
			7, '2026-01-01 00:00:00');
	}


	public function testSendRejectsInvalidMessageId(): void
	{
		$messageRepository =
			$this->createMock(
				SalesMessageRepository::class
			);

		$conversationRepository =
			$this->createMock(
				SalesConversationRepository::class
			);

		$leadRepository =
			$this->createMock(
				SalesLeadRepository::class
			);

		$messageRepository
			->expects($this->never())
			->method('findById');

		$service =
			new SalesMessageService(
				$messageRepository,
				$conversationRepository,
				$leadRepository
			);
		$service->setSuppressionProvider(
			static fn () => []
		);

		$this->expectException(
			InvalidArgumentException::class
		);

		$this->expectExceptionMessage(
			"Invalid sales message ID."
		);

		$service->sendMessage(
			0, '2026-01-01 00:00:00');
	}


	public function testSendRejectsMissingMessage(): void
	{
		$messageRepository =
			$this->createMock(
				SalesMessageRepository::class
			);

		$conversationRepository =
			$this->createMock(
				SalesConversationRepository::class
			);

		$leadRepository =
			$this->createMock(
				SalesLeadRepository::class
			);

		$messageRepository
			->expects($this->once())
			->method('findById')
			->with(10)
			->willReturn(null);

		$messageRepository
			->expects($this->never())
			->method('markAsSent');

		$service =
			new SalesMessageService(
				$messageRepository,
				$conversationRepository,
				$leadRepository
			);
		$service->setSuppressionProvider(
			static fn () => []
		);

		$this->expectException(
			Exception::class
		);

		$this->expectExceptionMessage(
			"Sales message not found."
		);

		$service->sendMessage(
			10, '2026-01-01 00:00:00');
	}


	public function testSendRejectsMessageThatIsNotApproved(): void
	{
		$messageRepository =
			$this->createMock(
				SalesMessageRepository::class
			);

		$conversationRepository =
			$this->createMock(
				SalesConversationRepository::class
			);

		$leadRepository =
			$this->createMock(
				SalesLeadRepository::class
			);

		$messageRepository
			->method('findById')
			->willReturn(
				$this->validMessage([
					"status" =>
						"PENDING_APPROVAL"
				])
			);

		$messageRepository
			->expects($this->never())
			->method('markAsSent');

		$service =
			new SalesMessageService(
				$messageRepository,
				$conversationRepository,
				$leadRepository
			);
		$service->setSuppressionProvider(
			static fn () => []
		);

		$this->expectException(
			Exception::class
		);

		$this->expectExceptionMessage(
			"Only approved messages can be sent."
		);

		$service->sendMessage(
			10, '2026-01-01 00:00:00');
	}


	public function testSendRejectsInboundMessage(): void
	{
		$messageRepository =
			$this->createMock(
				SalesMessageRepository::class
			);

		$conversationRepository =
			$this->createMock(
				SalesConversationRepository::class
			);

		$leadRepository =
			$this->createMock(
				SalesLeadRepository::class
			);

		$messageRepository
			->method('findById')
			->willReturn(
				$this->validMessage([
					"direction" =>
						"INBOUND"
				])
			);

		$messageRepository
			->expects($this->never())
			->method('markAsSent');

		$service =
			new SalesMessageService(
				$messageRepository,
				$conversationRepository,
				$leadRepository
			);
		$service->setSuppressionProvider(
			static fn () => []
		);

		$this->expectException(
			Exception::class
		);

		$this->expectExceptionMessage(
			"Only outbound messages can be sent."
		);

		$service->sendMessage(
			10, '2026-01-01 00:00:00');
	}


	public function testSendRejectsMessageWithoutApprovalFlag(): void
	{
		$messageRepository =
			$this->createMock(
				SalesMessageRepository::class
			);

		$conversationRepository =
			$this->createMock(
				SalesConversationRepository::class
			);

		$leadRepository =
			$this->createMock(
				SalesLeadRepository::class
			);

		$messageRepository
			->method('findById')
			->willReturn(
				$this->validMessage([
					"approved" =>
						false
				])
			);

		$messageRepository
			->expects($this->never())
			->method('markAsSent');

		$service =
			new SalesMessageService(
				$messageRepository,
				$conversationRepository,
				$leadRepository
			);
		$service->setSuppressionProvider(
			static fn () => []
		);

		$this->expectException(
			Exception::class
		);

		$this->expectExceptionMessage(
			"Message must be approved before sending."
		);

		$service->sendMessage(
			10, '2026-01-01 00:00:00');
	}


	public function testSendRejectsInvalidConversationId(): void
	{
		$messageRepository =
			$this->createMock(
				SalesMessageRepository::class
			);

		$conversationRepository =
			$this->createMock(
				SalesConversationRepository::class
			);

		$leadRepository =
			$this->createMock(
				SalesLeadRepository::class
			);

		$messageRepository
			->method('findById')
			->willReturn(
				$this->validMessage([
					"conversation_id" => 0
				])
			);

		$conversationRepository
			->expects($this->never())
			->method('findById');

		$messageRepository
			->expects($this->never())
			->method('markAsSent');

		$service =
			new SalesMessageService(
				$messageRepository,
				$conversationRepository,
				$leadRepository
			);
		$service->setSuppressionProvider(
			static fn () => []
		);

		$this->expectException(
			Exception::class
		);

		$this->expectExceptionMessage(
			"Conversation not found for sales message."
		);

		$service->sendMessage(
			10, '2026-01-01 00:00:00');
	}


	public function testSendRejectsMissingConversation(): void
	{
		$messageRepository =
			$this->createMock(
				SalesMessageRepository::class
			);

		$conversationRepository =
			$this->createMock(
				SalesConversationRepository::class
			);

		$leadRepository =
			$this->createMock(
				SalesLeadRepository::class
			);

		$messageRepository
			->method('findById')
			->willReturn(
				$this->validMessage()
			);

		$conversationRepository
			->expects($this->once())
			->method('findById')
			->with(20)
			->willReturn(null);

		$messageRepository
			->expects($this->never())
			->method('markAsSent');

		$service =
			new SalesMessageService(
				$messageRepository,
				$conversationRepository,
				$leadRepository
			);
		$service->setSuppressionProvider(
			static fn () => []
		);

		$this->expectException(
			Exception::class
		);

		$this->expectExceptionMessage(
			"Sales conversation not found."
		);

		$service->sendMessage(
			10, '2026-01-01 00:00:00');
	}


	public function testSendRejectsInvalidLeadId(): void
	{
		$messageRepository =
			$this->createMock(
				SalesMessageRepository::class
			);

		$conversationRepository =
			$this->createMock(
				SalesConversationRepository::class
			);

		$leadRepository =
			$this->createMock(
				SalesLeadRepository::class
			);

		$messageRepository
			->method('findById')
			->willReturn(
				$this->validMessage()
			);

		$conversationRepository
			->method('findById')
			->willReturn(
				$this->validConversation([
					"sales_lead_id" => 0
				])
			);

		$leadRepository
			->expects($this->never())
			->method('findById');

		$messageRepository
			->expects($this->never())
			->method('markAsSent');

		$service =
			new SalesMessageService(
				$messageRepository,
				$conversationRepository,
				$leadRepository
			);
		$service->setSuppressionProvider(
			static fn () => []
		);

		$this->expectException(
			Exception::class
		);

		$this->expectExceptionMessage(
			"Sales lead not found for conversation."
		);

		$service->sendMessage(
			10, '2026-01-01 00:00:00');
	}


	public function testSendRejectsMissingLead(): void
	{
		$messageRepository =
			$this->createMock(
				SalesMessageRepository::class
			);

		$conversationRepository =
			$this->createMock(
				SalesConversationRepository::class
			);

		$leadRepository =
			$this->createMock(
				SalesLeadRepository::class
			);

		$messageRepository
			->method('findById')
			->willReturn(
				$this->validMessage()
			);

		$conversationRepository
			->method('findById')
			->willReturn(
				$this->validConversation()
			);

		$leadRepository
			->expects($this->once())
			->method('findById')
			->with(30)
			->willReturn(null);

		$messageRepository
			->expects($this->never())
			->method('markAsSent');

		$service =
			new SalesMessageService(
				$messageRepository,
				$conversationRepository,
				$leadRepository
			);
		$service->setSuppressionProvider(
			static fn () => []
		);

		$this->expectException(
			Exception::class
		);

		$this->expectExceptionMessage(
			"Sales lead not found."
		);

		$service->sendMessage(
			10, '2026-01-01 00:00:00');
	}


	public function testSendEmailRejectsMissingEmailSender(): void
	{
		$messageRepository =
			$this->createMock(
				SalesMessageRepository::class
			);

		$conversationRepository =
			$this->createMock(
				SalesConversationRepository::class
			);

		$leadRepository =
			$this->createMock(
				SalesLeadRepository::class
			);


		$messageRepository
			->method('findById')
			->willReturn(
				$this->validMessage()
			);

		$conversationRepository
			->method('findById')
			->willReturn(
				$this->validConversation([
					"channel" => "EMAIL"
				])
			);

		$leadRepository
			->method('findById')
			->willReturn(
				$this->validLead()
			);


		$messageRepository
			->expects($this->never())
			->method('markAsSent');

		$conversationRepository
			->expects($this->never())
			->method('markWaitingReply');

		$leadRepository
			->expects($this->never())
			->method('updateAfterContact');


		$service =
			new SalesMessageService(
				$messageRepository,
				$conversationRepository,
				$leadRepository
			);
		$service->setSuppressionProvider(
			static fn () => []
		);


		$this->expectException(
			RuntimeException::class
		);

		$this->expectExceptionMessage(
			"Sales email sender is required for EMAIL conversations."
		);


		$service->sendMessage(
			10, '2026-01-01 00:00:00');
	}


	public function testSendEmailDeliversMessageBeforeMarkingItAsSent(): void
	{
		$messageRepository =
			$this->createMock(
				SalesMessageRepository::class
			);

		$conversationRepository =
			$this->createMock(
				SalesConversationRepository::class
			);

		$leadRepository =
			$this->createMock(
				SalesLeadRepository::class
			);

		$contactRepository =
			$this->createMock(
				SalesContactRepository::class
			);

		$emailSender =
			$this->createMock(
				SalesEmailSender::class
			);


		$messageRepository
			->method('findById')
			->willReturnMap([
				[10, $this->validMessage()],
				[9, [
					'sales_message_id' => 9,
					'conversation_id' => 20,
					'direction' => 'INBOUND',
					'status' => 'RECEIVED',
					'provider_message_id' => '<in@example.com>',
					'subject' => 'Re: Hola',
					'message' => 'Me interesa, gracias.',
				]],
			]);

		$conversationRepository
			->method('findById')
			->with(20)
			->willReturn(
				$this->validConversation()
			);

		$leadRepository
			->method('findById')
			->with(30)
			->willReturn(
				$this->validLead()
			);

		$contactRepository
			->expects($this->atLeastOnce())
			->method('findById')
			->with(40)
			->willReturn(
				$this->validContact()
			);


		$claimedMessageId = null;

		$messageRepository
			->expects($this->once())
			->method('claimForSend')
			->willReturnCallback(
				function (
					$id,
					$token,
					$version,
					$messageId,
					$inReplyTo,
					$references
				) use (&$claimedMessageId): bool {
					$claimedMessageId = $messageId;
					return true;
				}
			);

		$emailSender
			->expects($this->once())
			->method('send')
			->willReturnCallback(
				function (
					$to,
					$subject,
					$body,
					$inReplyTo,
					$references,
					$messageId
				) use (&$claimedMessageId): array {
					$this->assertSame(
						"anna@example.com",
						$to
					);
					$this->assertSame(
						$claimedMessageId,
						$messageId
					);
					return [
						"provider_message_id" =>
							$messageId
					];
				}
			);


		$messageRepository
			->expects($this->once())
			->method('completeSend')
			->willReturnCallback(
				function (
					$id,
					$token,
					$messageId,
					$inReplyTo,
					$references,
					$sentAt
				) use (&$claimedMessageId): bool {
					$this->assertSame(
						$claimedMessageId,
						$messageId
					);
					return true;
				}
			);

		$conversationRepository
			->expects($this->once())
			->method('markWaitingReplyIfNotNewer')
			->willReturn(true);

		$leadRepository
			->expects($this->once())
			->method('updateAfterContactIfNotAdvanced')
			->willReturn(true);


		$service =
			new SalesMessageService(
				$messageRepository,
				$conversationRepository,
				$leadRepository,
				null,
				$contactRepository,
				null,
				$emailSender
			);
		$service->setSuppressionProvider(
			static fn () => []
		);


		$result =
			$service->sendMessage(
				10, '2026-10-01 10:00:00');


		$this->assertNotNull($claimedMessageId);
		$this->assertSame(
			$claimedMessageId,
			$result["provider_message_id"]
		);
	}


	public function testSendEmailFailureDoesNotMarkMessageAsSent(): void
	{
		$messageRepository =
			$this->createMock(
				SalesMessageRepository::class
			);

		$conversationRepository =
			$this->createMock(
				SalesConversationRepository::class
			);

		$leadRepository =
			$this->createMock(
				SalesLeadRepository::class
			);

		$contactRepository =
			$this->createMock(
				SalesContactRepository::class
			);

		$emailSender =
			$this->createMock(
				SalesEmailSender::class
			);


		$messageRepository
			->method('findById')
			->willReturnCallback(
				fn ($id) => $id === 9 ? [
					'sales_message_id' => 9,
					'conversation_id' => 20,
					'direction' => 'INBOUND',
					'status' => 'RECEIVED',
					'provider_message_id' => '<in@example.com>',
					'subject' => 'Re: Hola',
					'message' => 'Me interesa, gracias.',
				] : $this->validMessage()
			);

		$conversationRepository
			->method('findById')
			->willReturn(
				$this->validConversation()
			);

		$leadRepository
			->method('findById')
			->willReturn(
				$this->validLead()
			);

		$contactRepository
			->method('findById')
			->willReturn(
				$this->validContact()
			);


		$messageRepository
			->method('claimForSend')
			->willReturn(true);

		$emailSender
			->expects($this->once())
			->method('send')
			->willThrowException(
				new \App\AiSales\EmailSendConfirmedFailureException(
					"SMTP delivery failed."
				)
			);

		$messageRepository
			->expects($this->once())
			->method('failSend')
			->with(
				10,
				$this->isType('string'),
				$this->isType('string'),
				false
			)
			->willReturn(true);


		$messageRepository
			->expects($this->never())
			->method('markAsSent');

		$conversationRepository
			->expects($this->never())
			->method('markWaitingReply');

		$leadRepository
			->expects($this->never())
			->method('updateAfterContact');


		$service =
			new SalesMessageService(
				$messageRepository,
				$conversationRepository,
				$leadRepository,
				null,
				$contactRepository,
				null,
				$emailSender
			);
		$service->setSuppressionProvider(
			static fn () => []
		);


		$this->expectException(
			RuntimeException::class
		);

		$this->expectExceptionMessage(
			"SMTP delivery failed."
		);


		$service->sendMessage(
			10, '2026-10-01 10:00:00');
	}


	public function testSendChangesNewLeadToContacted(): void
	{
		$messageRepository =
			$this->createMock(
				SalesMessageRepository::class
			);

		$conversationRepository =
			$this->createMock(
				SalesConversationRepository::class
			);

		$leadRepository =
			$this->createMock(
				SalesLeadRepository::class
			);

		$messageRepository
			->method('findById')
			->willReturn(
				$this->validMessage()
			);

		$conversationRepository
			->method('findById')
			->willReturn(
				$this->validConversation([
					"channel" => "LINKEDIN"
				])
			);

		$leadRepository
			->method('findById')
			->willReturn(
				$this->validLead([
					"stage" => "NEW"
				])
			);

		$sentAt = null;

		$messageRepository
			->expects($this->once())
			->method('markAsSent')
			->with(
				10,
				$this->callback(
					function (
						string $value
					) use (&$sentAt): bool {
						$sentAt = $value;

						return preg_match(
							'/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/',
							$value
						) === 1;
					}
				)
			);

		$conversationRepository
			->expects($this->once())
			->method('markWaitingReply')
			->with(
				20,
				$this->callback(
					function (
						string $value
					) use (&$sentAt): bool {
						return
							$sentAt !== null &&
							$value === $sentAt;
					}
				)
			);

		$leadRepository
			->expects($this->once())
			->method('updateAfterContact')
			->with(
				30,
				$this->callback(
					function (
						string $value
					) use (&$sentAt): bool {
						return
							$sentAt !== null &&
							$value === $sentAt;
					}
				),
				"CONTACTED"
			);

		$service =
			new SalesMessageService(
				$messageRepository,
				$conversationRepository,
				$leadRepository
			);
		$service->setSuppressionProvider(
			static fn () => []
		);

		$result =
			$service->sendMessage(
				10, '2026-01-01 00:00:00');

		$this->assertSame(
			10,
			$result["sales_message_id"]
		);

		$this->assertSame(
			20,
			$result["conversation_id"]
		);

		$this->assertSame(
			30,
			$result["sales_lead_id"]
		);

		$this->assertSame(
			"NEW",
			$result["previous_stage"]
		);

		$this->assertSame(
			"CONTACTED",
			$result["current_stage"]
		);

		$this->assertSame(
			$sentAt,
			$result["sent_at"]
		);
	}


	public function testSendChangesResearchingLeadToContacted(): void
	{
		$messageRepository =
			$this->createMock(
				SalesMessageRepository::class
			);

		$conversationRepository =
			$this->createMock(
				SalesConversationRepository::class
			);

		$leadRepository =
			$this->createMock(
				SalesLeadRepository::class
			);

		$messageRepository
			->method('findById')
			->willReturn(
				$this->validMessage()
			);

		$conversationRepository
			->method('findById')
			->willReturn(
				$this->validConversation([
					"channel" => "LINKEDIN"
				])
			);

		$leadRepository
			->method('findById')
			->willReturn(
				$this->validLead([
					"stage" =>
						"RESEARCHING"
				])
			);

		$messageRepository
			->expects($this->once())
			->method('markAsSent');

		$conversationRepository
			->expects($this->once())
			->method('markWaitingReply');

		$leadRepository
			->expects($this->once())
			->method('updateAfterContact')
			->with(
				30,
				$this->isType('string'),
				"CONTACTED",
				"Wait for reply"
			);

		$service =
			new SalesMessageService(
				$messageRepository,
				$conversationRepository,
				$leadRepository
			);
		$service->setSuppressionProvider(
			static fn () => []
		);

		$result =
			$service->sendMessage(
				10, '2026-01-01 00:00:00');

		$this->assertSame(
			"RESEARCHING",
			$result["previous_stage"]
		);

		$this->assertSame(
			"CONTACTED",
			$result["current_stage"]
		);
	}


	public function testSendDoesNotMoveInterestedLeadBackToContacted(): void
	{
		$messageRepository =
			$this->createMock(
				SalesMessageRepository::class
			);

		$conversationRepository =
			$this->createMock(
				SalesConversationRepository::class
			);

		$leadRepository =
			$this->createMock(
				SalesLeadRepository::class
			);

		$messageRepository
			->method('findById')
			->willReturn(
				$this->validMessage()
			);

		$conversationRepository
			->method('findById')
			->willReturn(
				$this->validConversation([
					"channel" => "LINKEDIN"
				])
			);

		$leadRepository
			->method('findById')
			->willReturn(
				$this->validLead([
					"stage" =>
						"INTERESTED"
				])
			);

		$messageRepository
			->expects($this->once())
			->method('markAsSent');

		$conversationRepository
			->expects($this->once())
			->method('markWaitingReply');

		$leadRepository
			->expects($this->once())
			->method('updateAfterContact')
			->with(
				30,
				$this->isType('string'),
				null,
				"Wait for reply"
			);

		$service =
			new SalesMessageService(
				$messageRepository,
				$conversationRepository,
				$leadRepository
			);
		$service->setSuppressionProvider(
			static fn () => []
		);

		$result =
			$service->sendMessage(
				10, '2026-01-01 00:00:00');

		$this->assertSame(
			"INTERESTED",
			$result["previous_stage"]
		);

		$this->assertSame(
			"INTERESTED",
			$result["current_stage"]
		);
	}


	public function testSendAcceptsPostgresTrueValue(): void
	{
		$messageRepository =
			$this->createMock(
				SalesMessageRepository::class
			);

		$conversationRepository =
			$this->createMock(
				SalesConversationRepository::class
			);

		$leadRepository =
			$this->createMock(
				SalesLeadRepository::class
			);

		$messageRepository
			->method('findById')
			->willReturn(
				$this->validMessage([
					"approved" => "t"
				])
			);

		$conversationRepository
			->method('findById')
			->willReturn(
				$this->validConversation([
					"channel" => "LINKEDIN"
				])
			);

		$leadRepository
			->method('findById')
			->willReturn(
				$this->validLead()
			);

		$messageRepository
			->expects($this->once())
			->method('markAsSent');

		$conversationRepository
			->expects($this->once())
			->method('markWaitingReply');

		$leadRepository
			->expects($this->once())
			->method('updateAfterContact');

		$service =
			new SalesMessageService(
				$messageRepository,
				$conversationRepository,
				$leadRepository
			);
		$service->setSuppressionProvider(
			static fn () => []
		);

		$result =
			$service->sendMessage(
				10, '2026-01-01 00:00:00');

		$this->assertSame(
			"CONTACTED",
			$result["current_stage"]
		);
	}


	public function testSendUpdatesMessageConversationAndLeadWithSameTimestamp(): void
	{
		$messageRepository =
			$this->createMock(
				SalesMessageRepository::class
			);

		$conversationRepository =
			$this->createMock(
				SalesConversationRepository::class
			);

		$leadRepository =
			$this->createMock(
				SalesLeadRepository::class
			);

		$messageRepository
			->method('findById')
			->willReturn(
				$this->validMessage()
			);

		$conversationRepository
			->method('findById')
			->willReturn(
				$this->validConversation([
					"channel" => "LINKEDIN"
				])
			);

		$leadRepository
			->method('findById')
			->willReturn(
				$this->validLead()
			);

		$messageTimestamp = null;
		$conversationTimestamp = null;
		$leadTimestamp = null;

		$messageRepository
			->expects($this->once())
			->method('markAsSent')
			->willReturnCallback(
				function (
					int $salesMessageId,
					string $timestamp
				) use (
					&$messageTimestamp
				): void {
					$this->assertSame(
						10,
						$salesMessageId
					);

					$messageTimestamp =
						$timestamp;
				}
			);

		$conversationRepository
			->expects($this->once())
			->method('markWaitingReply')
			->willReturnCallback(
				function (
					int $conversationId,
					string $timestamp
				) use (
					&$conversationTimestamp
				): void {
					$this->assertSame(
						20,
						$conversationId
					);

					$conversationTimestamp =
						$timestamp;
				}
			);

		$leadRepository
			->expects($this->once())
			->method('updateAfterContact')
			->willReturnCallback(
				function (
					int $salesLeadId,
					string $timestamp,
					?string $stage,
					?string $nextAction
				) use (
					&$leadTimestamp
				): void {
					$this->assertSame(
						30,
						$salesLeadId
					);

					$this->assertSame(
						"CONTACTED",
						$stage
					);

					$this->assertSame(
						"Wait for reply",
						$nextAction
					);

					$leadTimestamp =
						$timestamp;
				}
			);

		$service =
			new SalesMessageService(
				$messageRepository,
				$conversationRepository,
				$leadRepository
			);
		$service->setSuppressionProvider(
			static fn () => []
		);

		$result =
			$service->sendMessage(
				10, '2026-01-01 00:00:00');

		$this->assertNotNull(
			$messageTimestamp
		);

		$this->assertSame(
			$messageTimestamp,
			$conversationTimestamp
		);

		$this->assertSame(
			$messageTimestamp,
			$leadTimestamp
		);

		$this->assertSame(
			$messageTimestamp,
			$result["sent_at"]
		);
	}

	public function testReceiveRejectsInvalidConversationId(): void
	{
		$messageRepository =
			$this->createMock(SalesMessageRepository::class);

		$conversationRepository =
			$this->createMock(SalesConversationRepository::class);

		$leadRepository =
			$this->createMock(SalesLeadRepository::class);

		$conversationRepository
			->expects($this->never())
			->method('findById');

		$messageRepository
			->expects($this->never())
			->method('createInbound');

		$service = new SalesMessageService(
			$messageRepository,
			$conversationRepository,
			$leadRepository
		);
		$service->setSuppressionProvider(
			static fn () => []
		);

		$this->expectException(
			InvalidArgumentException::class
		);

		$this->expectExceptionMessage(
			"Invalid conversation ID."
		);

		$service->receiveMessage(
			0,
			"Hello from Anna."
		);
	}


	public function testReceiveRejectsEmptyMessage(): void
	{
		$messageRepository =
			$this->createMock(SalesMessageRepository::class);

		$conversationRepository =
			$this->createMock(SalesConversationRepository::class);

		$leadRepository =
			$this->createMock(SalesLeadRepository::class);

		$conversationRepository
			->expects($this->never())
			->method('findById');

		$messageRepository
			->expects($this->never())
			->method('createInbound');

		$service = new SalesMessageService(
			$messageRepository,
			$conversationRepository,
			$leadRepository
		);
		$service->setSuppressionProvider(
			static fn () => []
		);

		$this->expectException(
			InvalidArgumentException::class
		);

		$this->expectExceptionMessage(
			"Message cannot be empty."
		);

		$service->receiveMessage(
			20,
			"   "
		);
	}


	public function testReceiveRejectsMissingConversation(): void
	{
		$messageRepository =
			$this->createMock(SalesMessageRepository::class);

		$conversationRepository =
			$this->createMock(SalesConversationRepository::class);

		$leadRepository =
			$this->createMock(SalesLeadRepository::class);

		$conversationRepository
			->expects($this->once())
			->method('findById')
			->with(20)
			->willReturn(null);

		$messageRepository
			->expects($this->never())
			->method('createInbound');

		$service = new SalesMessageService(
			$messageRepository,
			$conversationRepository,
			$leadRepository
		);
		$service->setSuppressionProvider(
			static fn () => []
		);

		$this->expectException(
			Exception::class
		);

		$this->expectExceptionMessage(
			"Sales conversation not found."
		);

		$service->receiveMessage(
			20,
			"Hello from Anna."
		);
	}


	public function testReceiveRejectsInvalidLeadId(): void
	{
		$messageRepository =
			$this->createMock(SalesMessageRepository::class);

		$conversationRepository =
			$this->createMock(SalesConversationRepository::class);

		$leadRepository =
			$this->createMock(SalesLeadRepository::class);

		$conversationRepository
			->method('findById')
			->willReturn(
				$this->validConversation([
					"sales_lead_id" => 0
				])
			);

		$leadRepository
			->expects($this->never())
			->method('findById');

		$messageRepository
			->expects($this->never())
			->method('createInbound');

		$service = new SalesMessageService(
			$messageRepository,
			$conversationRepository,
			$leadRepository
		);
		$service->setSuppressionProvider(
			static fn () => []
		);

		$this->expectException(
			Exception::class
		);

		$this->expectExceptionMessage(
			"Sales lead not found for conversation."
		);

		$service->receiveMessage(
			20,
			"Hello from Anna."
		);
	}


	public function testReceiveRejectsMissingLead(): void
	{
		$messageRepository =
			$this->createMock(SalesMessageRepository::class);

		$conversationRepository =
			$this->createMock(SalesConversationRepository::class);

		$leadRepository =
			$this->createMock(SalesLeadRepository::class);

		$conversationRepository
			->method('findById')
			->willReturn(
				$this->validConversation()
			);

		$leadRepository
			->expects($this->once())
			->method('findById')
			->with(30)
			->willReturn(null);

		$messageRepository
			->expects($this->never())
			->method('createInbound');

		$service = new SalesMessageService(
			$messageRepository,
			$conversationRepository,
			$leadRepository
		);
		$service->setSuppressionProvider(
			static fn () => []
		);

		$this->expectException(
			Exception::class
		);

		$this->expectExceptionMessage(
			"Sales lead not found."
		);

		$service->receiveMessage(
			20,
			"Hello from Anna."
		);
	}


	public function testReceiveCreatesInboundMessageAndMarksLeadReplied(): void
	{
		$messageRepository =
			$this->createMock(SalesMessageRepository::class);

		$conversationRepository =
			$this->createMock(SalesConversationRepository::class);

		$leadRepository =
			$this->createMock(SalesLeadRepository::class);

		$conversationRepository
			->method('findById')
			->willReturn(
				$this->validConversation([
					"status" => "WAITING_REPLY"
				])
			);

		$leadRepository
			->method('findById')
			->willReturn(
				$this->validLead([
					"stage" => "CONTACTED"
				])
			);

		$receivedAt = null;

		$messageRepository
			->expects($this->once())
			->method('createInbound')
			->with(
				$this->callback(
					function (array $data) use (&$receivedAt): bool {
						$this->assertSame(
							20,
							$data["conversation_id"]
						);

						$this->assertSame(
							"INBOUND",
							$data["direction"]
						);

						$this->assertSame(
							"CONTACT",
							$data["sender_type"]
						);

						$this->assertSame(
							"RECEIVED",
							$data["status"]
						);

						$this->assertSame(
							"Re: Inventory management",
							$data["subject"]
						);

						$this->assertSame(
							"Hi, please send pricing.",
							$data["message"]
						);

						$this->assertSame(
							"email-123",
							$data["provider_message_id"]
						);

						$this->assertFalse(
							$data["ai_generated"]
						);

						$this->assertFalse(
							$data["approved"]
						);

						$receivedAt =
							$data["received_at"];

						$this->assertMatchesRegularExpression(
							'/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/',
							$receivedAt
						);

						$this->assertSame(
							$receivedAt,
							$data["updated_at"]
						);

						return true;
					}
				)
			)
			->willReturn(77);

		$conversationRepository
			->expects($this->once())
			->method('markOpenAfterReply')
			->with(
				20,
				$this->callback(
					function (string $timestamp) use (&$receivedAt): bool {
						return
							$receivedAt !== null &&
							$timestamp === $receivedAt;
					}
				)
			);

		$leadRepository
			->expects($this->once())
			->method('markReplied')
			->with(
				30,
				$this->callback(
					function (string $timestamp) use (&$receivedAt): bool {
						return
							$receivedAt !== null &&
							$timestamp === $receivedAt;
					}
				)
			);

		$leadRepository
			->expects($this->never())
			->method('updateAfterContact');

		$service = new SalesMessageService(
			$messageRepository,
			$conversationRepository,
			$leadRepository
		);
		$service->setSuppressionProvider(
			static fn () => []
		);

		$result = $service->receiveMessage(
			20,
			"  Hi, please send pricing.  ",
			"  Re: Inventory management  ",
			"  email-123  "
		);

		$this->assertSame(
			77,
			$result["sales_message_id"]
		);

		$this->assertSame(
			20,
			$result["conversation_id"]
		);

		$this->assertSame(
			30,
			$result["sales_lead_id"]
		);

		$this->assertSame(
			"CONTACTED",
			$result["previous_stage"]
		);

		$this->assertSame(
			"REPLIED",
			$result["current_stage"]
		);

		$this->assertSame(
			$receivedAt,
			$result["received_at"]
		);
	}


	public function testReceiveChangesEarlyLeadStagesToReplied(): void
	{
		foreach (["NEW", "RESEARCHING"] as $stage) {

			$messageRepository =
				$this->createMock(SalesMessageRepository::class);

			$conversationRepository =
				$this->createMock(SalesConversationRepository::class);

			$leadRepository =
				$this->createMock(SalesLeadRepository::class);

			$conversationRepository
				->method('findById')
				->willReturn(
					$this->validConversation()
				);

			$leadRepository
				->method('findById')
				->willReturn(
					$this->validLead([
						"stage" => $stage
					])
				);

			$messageRepository
				->expects($this->once())
				->method('createInbound')
				->willReturn(77);

			$conversationRepository
				->expects($this->once())
				->method('markOpenAfterReply');

			$leadRepository
				->expects($this->once())
				->method('markReplied')
				->with(
					30,
					$this->isType('string')
				);

			$service = new SalesMessageService(
				$messageRepository,
				$conversationRepository,
				$leadRepository
			);
			$service->setSuppressionProvider(
				static fn () => []
			);

			$result = $service->receiveMessage(
				20,
				"Hello from Anna."
			);

			$this->assertSame(
				$stage,
				$result["previous_stage"]
			);

			$this->assertSame(
				"REPLIED",
				$result["current_stage"]
			);
		}
	}


	public function testReceivePreservesAdvancedLeadStages(): void
	{
		$stages = [
			"REPLIED",
			"INTERESTED",
			"DEMO",
			"NEGOTIATION",
			"WON",
			"LOST"
		];

		foreach ($stages as $stage) {

			$messageRepository =
				$this->createMock(SalesMessageRepository::class);

			$conversationRepository =
				$this->createMock(SalesConversationRepository::class);

			$leadRepository =
				$this->createMock(SalesLeadRepository::class);

			$conversationRepository
				->method('findById')
				->willReturn(
					$this->validConversation()
				);

			$leadRepository
				->method('findById')
				->willReturn(
					$this->validLead([
						"stage" => $stage
					])
				);

			$messageRepository
				->expects($this->once())
				->method('createInbound')
				->willReturn(77);

			$conversationRepository
				->expects($this->once())
				->method('markOpenAfterReply');

			$leadRepository
				->expects($this->never())
				->method('markReplied');

			$leadRepository
				->expects($this->once())
				->method('updateAfterContact')
				->with(
					30,
					$this->isType('string')
				);

			$service = new SalesMessageService(
				$messageRepository,
				$conversationRepository,
				$leadRepository
			);
			$service->setSuppressionProvider(
				static fn () => []
			);

			$result = $service->receiveMessage(
				20,
				"Hello from Anna."
			);

			$this->assertSame(
				$stage,
				$result["previous_stage"]
			);

			$this->assertSame(
				$stage,
				$result["current_stage"]
			);
		}
	}


	public function testReceiveNormalizesEmptyOptionalFields(): void
	{
		$messageRepository =
			$this->createMock(SalesMessageRepository::class);

		$conversationRepository =
			$this->createMock(SalesConversationRepository::class);

		$leadRepository =
			$this->createMock(SalesLeadRepository::class);

		$conversationRepository
			->method('findById')
			->willReturn(
				$this->validConversation()
			);

		$leadRepository
			->method('findById')
			->willReturn(
				$this->validLead([
					"stage" => "CONTACTED"
				])
			);

		$messageRepository
			->expects($this->once())
			->method('createInbound')
			->with(
				$this->callback(
					function (array $data): bool {
						$this->assertNull(
							$data["subject"]
						);

						$this->assertNull(
							$data["provider_message_id"]
						);

						return true;
					}
				)
			)
			->willReturn(77);

		$service = new SalesMessageService(
			$messageRepository,
			$conversationRepository,
			$leadRepository
		);
		$service->setSuppressionProvider(
			static fn () => []
		);

		$result = $service->receiveMessage(
			20,
			"Hello from Anna.",
			"   ",
			"   "
		);

		$this->assertSame(
			77,
			$result["sales_message_id"]
		);
	}


	public function testReceiveStopsWhenInboundCreationFails(): void
	{
		$messageRepository =
			$this->createMock(SalesMessageRepository::class);

		$conversationRepository =
			$this->createMock(SalesConversationRepository::class);

		$leadRepository =
			$this->createMock(SalesLeadRepository::class);

		$conversationRepository
			->method('findById')
			->willReturn(
				$this->validConversation()
			);

		$leadRepository
			->method('findById')
			->willReturn(
				$this->validLead([
					"stage" => "CONTACTED"
				])
			);

		$messageRepository
			->expects($this->once())
			->method('createInbound')
			->willThrowException(
				new RuntimeException(
					"Database insert failed."
				)
			);

		$conversationRepository
			->expects($this->never())
			->method('markOpenAfterReply');

		$leadRepository
			->expects($this->never())
			->method('markReplied');

		$service = new SalesMessageService(
			$messageRepository,
			$conversationRepository,
			$leadRepository
		);
		$service->setSuppressionProvider(
			static fn () => []
		);

		$this->expectException(
			RuntimeException::class
		);

		$this->expectExceptionMessage(
			"Database insert failed."
		);

		$service->receiveMessage(
			20,
			"Hello from Anna."
		);
	}


	public function testGenerateAiDraftRejectsInvalidConversationId(): void
	{
		$messageRepository =
			$this->createMock(
				SalesMessageRepository::class
			);

		$conversationRepository =
			$this->createMock(
				SalesConversationRepository::class
			);

		$leadRepository =
			$this->createMock(
				SalesLeadRepository::class
			);

		$conversationRepository
			->expects($this->never())
			->method('findById');

		$messageRepository
			->expects($this->never())
			->method('createAiDraft');

		$service =
			new SalesMessageService(
				$messageRepository,
				$conversationRepository,
				$leadRepository
			);
		$service->setSuppressionProvider(
			static fn () => []
		);

		$this->expectException(
			InvalidArgumentException::class
		);

		$this->expectExceptionMessage(
			"Invalid conversation ID."
		);

		$service->generateAiDraft(
			0
		);
	}


	public function testGenerateAiDraftRejectsWhenLatestMessageIsNotInbound(): void
	{
		$messageRepository =
			$this->createMock(
				SalesMessageRepository::class
			);

		$conversationRepository =
			$this->createMock(
				SalesConversationRepository::class
			);

		$leadRepository =
			$this->createMock(
				SalesLeadRepository::class
			);

		$companyRepository =
			$this->createMock(
				SalesCompanyRepository::class
			);

		$contactRepository =
			$this->createMock(
				SalesContactRepository::class
			);

		$aiSalesAgentClient =
			$this->createMock(
				AiSalesAgentClient::class
			);


		$messageRepository
			->expects($this->never())->method('acquireAiDraftLock')
			->willReturn(true);

		$messageRepository
			->expects($this->never())
			->method('releaseAiDraftLock')
			->with(20);

		$conversationRepository
			->method('findById')
			->willReturn(
				$this->validConversation()
			);

		$leadRepository
			->method('findById')
			->willReturn(
				$this->validLead()
			);

		$companyRepository
			->method('findById')
			->willReturn(
				$this->validCompany()
			);

		$contactRepository
			->method('findById')
			->willReturn(
				$this->validContact()
			);


		$messageRepository
			->method('findByConversationId')
			->willReturn([
				"success" => true,
				"data" => [
					[
						"sales_message_id" => 1,
						"conversation_id" => 20,
						"direction" => "INBOUND",
						"sender_type" => "CONTACT",
						"subject" => null,
						"message" => "Hello.",
						"status" => "RECEIVED"
					],
					[
						"sales_message_id" => 2,
						"conversation_id" => 20,
						"direction" => "OUTBOUND",
						"sender_type" => "AI",
						"subject" => null,
						"message" => "Draft reply.",
						"status" => "PENDING_APPROVAL"
					]
				]
			]);


		$aiSalesAgentClient
			->expects($this->never())
			->method('generateReply');

		$messageRepository
			->expects($this->never())
			->method('createAiDraft');


		$service =
			new SalesMessageService(
				$messageRepository,
				$conversationRepository,
				$leadRepository,
				$companyRepository,
				$contactRepository,
				$aiSalesAgentClient
			);
		$service->setSuppressionProvider(
			static fn () => []
		);


		$this->expectException(
			Exception::class
		);

		$this->expectExceptionMessage(
			"AI draft can only be generated after an inbound message."
		);


		$service->generateAiDraft(
			20
		);
	}


	public function testGenerateAiDraftRejectsContactFromDifferentCompany(): void
	{
		$messageRepository =
			$this->createMock(
				SalesMessageRepository::class
			);

		$conversationRepository =
			$this->createMock(
				SalesConversationRepository::class
			);

		$leadRepository =
			$this->createMock(
				SalesLeadRepository::class
			);

		$companyRepository =
			$this->createMock(
				SalesCompanyRepository::class
			);

		$contactRepository =
			$this->createMock(
				SalesContactRepository::class
			);

		$aiSalesAgentClient =
			$this->createMock(
				AiSalesAgentClient::class
			);


		$messageRepository
			->expects($this->never())->method('acquireAiDraftLock')
			->willReturn(true);

		$messageRepository
			->expects($this->never())
			->method('releaseAiDraftLock')
			->with(20);

		$conversationRepository
			->method('findById')
			->willReturn(
				$this->validConversation()
			);

		$leadRepository
			->method('findById')
			->willReturn(
				$this->validLead()
			);

		$companyRepository
			->method('findById')
			->willReturn(
				$this->validCompany()
			);

		$contactRepository
			->method('findById')
			->willReturn(
				$this->validContact([
					"sales_company_id" => 999
				])
			);


		$aiSalesAgentClient
			->expects($this->never())
			->method('generateReply');

		$messageRepository
			->expects($this->never())
			->method('createAiDraft');


		$service =
			new SalesMessageService(
				$messageRepository,
				$conversationRepository,
				$leadRepository,
				$companyRepository,
				$contactRepository,
				$aiSalesAgentClient
			);
		$service->setSuppressionProvider(
			static fn () => []
		);


		$this->expectException(
			Exception::class
		);

		$this->expectExceptionMessage(
			"Sales contact does not belong to sales company."
		);


		$service->generateAiDraft(
			20
		);
	}


	public function testGenerateAiDraftBuildsContextAndCreatesPendingApproval(): void
	{
		$messageRepository =
			$this->createMock(
				SalesMessageRepository::class
			);

		$conversationRepository =
			$this->createMock(
				SalesConversationRepository::class
			);

		$leadRepository =
			$this->createMock(
				SalesLeadRepository::class
			);

		$companyRepository =
			$this->createMock(
				SalesCompanyRepository::class
			);

		$contactRepository =
			$this->createMock(
				SalesContactRepository::class
			);

		$aiSalesAgentClient =
			$this->createMock(
				AiSalesAgentClient::class
			);


		$messageRepository
			->method('acquireAiDraftLock')
			->willReturn(true);

		$messageRepository
			->expects($this->once())
			->method('releaseAiDraftLock')
			->with(20);

		$conversationRepository
			->expects($this->atLeastOnce())
			->method('findById')
			->with(20)
			->willReturn(
				$this->validConversation()
			);

		$leadRepository
			->expects($this->atLeastOnce())
			->method('findById')
			->with(30)
			->willReturn(
				$this->validLead([
					"stage" => "REPLIED"
				])
			);

		$companyRepository
			->expects($this->atLeastOnce())
			->method('findById')
			->with(50)
			->willReturn(
				$this->validCompany()
			);

		$contactRepository
			->expects($this->atLeastOnce())
			->method('findById')
			->with(40)
			->willReturn(
				$this->validContact()
			);


		$messageRepository
			->expects($this->once())
			->method('findByConversationId')
			->with(20)
			->willReturn([
				"success" => true,
				"data" => [
					[
						"sales_message_id" => 1,
						"conversation_id" => 20,
						"direction" => "OUTBOUND",
						"sender_type" => "AI",
						"subject" =>
							"Inventory management solution for Demo Logistics AB",
						"message" =>
							"Hello,\n\nAllStockControl tracks inventory inputs, outputs and adjustments in real time.\n\nWould you be open to a brief chat if this is relevant?\n\nRegards, the AllStockControl team\n\nIf you prefer to opt out, reply and we will unsubscribe you.",
						"status" => "SENT"
					],
					[
						"sales_message_id" => 2,
						"conversation_id" => 20,
						"direction" => "OUTBOUND",
						"sender_type" => "AI",
						"subject" => null,
						"message" =>
							"This unsent draft must not reach the AI.",
						"status" => "PENDING_APPROVAL"
					],
					[
						"sales_message_id" => 3,
						"conversation_id" => 20,
						"direction" => "INBOUND",
						"sender_type" => "CONTACT",
						"subject" =>
							"Re: Inventory management solution for Demo Logistics AB",
						"message" =>
							"Could you send information about pricing and available plans?",
						"status" => "RECEIVED"
					]
				]
			]);


		$aiSalesAgentClient
			->expects($this->once())
			->method('generateReply')
			->with(
				$this->callback(
					function (array $context): bool {

						$this->assertSame(
							"AllStockControl",
							$context["product"]["name"]
						);

						$this->assertSame(
							[
								"AllStockControl helps companies manage inventory and stock operations from one system."
							],
							$context["product"]["verified_facts"]
						);


						$this->assertSame(
							"Demo Logistics AB",
							$context["company"]["name"]
						);

						$this->assertSame(
							"Logistics",
							$context["company"]["industry"]
						);

						$this->assertSame(
							"Sweden",
							$context["company"]["country"]
						);

						$this->assertSame(
							"Göteborg",
							$context["company"]["city"]
						);


						$this->assertSame(
							"Anna Svensson",
							$context["contact"]["name"]
						);

						$this->assertSame(
							"Operations Manager",
							$context["contact"]["job_title"]
						);


						$this->assertSame(
							"REPLIED",
							$context["lead"]["stage"]
						);

						$this->assertSame(
							"SWEDEN",
							$context["lead"]["market"]
						);


						$this->assertSame(
							"EMAIL",
							$context["conversation"]["channel"]
						);

						$this->assertSame(
							"Inventory management solution for Demo Logistics AB",
							$context["conversation"]["subject"]
						);


						$this->assertCount(
							2,
							$context["messages"]
						);

						$this->assertSame(
							"OUTBOUND",
							$context["messages"][0]["direction"]
						);

						$this->assertSame(
							"INBOUND",
							$context["messages"][1]["direction"]
						);

						$this->assertStringNotContainsString(
							"unsent draft",
							strtolower(
								json_encode(
									$context["messages"]
								)
							)
						);


						return true;
					}
				)
			)
			->willReturn([
				"subject" =>
					"Re: Inventory management solution for Demo Logistics AB",

				"message" =>
					"Hi Anna, I don't currently have verified pricing information in the provided context.",

				"model" =>
					"test-model"
			]);


		$createdAt = null;

		$messageRepository
			->expects($this->once())
			->method('createAiDraft')
			->with(
				$this->callback(
					function (array $data) use (&$createdAt): bool {

						$this->assertSame(
							20,
							$data["conversation_id"]
						);

						$this->assertSame(
							"OUTBOUND",
							$data["direction"]
						);

						$this->assertSame(
							"AI",
							$data["sender_type"]
						);

						$this->assertSame(
							"Re: Inventory management solution for Demo Logistics AB",
							$data["subject"]
						);

						$this->assertSame(
							"Hi Anna, I don't currently have verified pricing information in the provided context.",
							$data["message"]
						);

						$this->assertSame(
							"PENDING_APPROVAL",
							$data["status"]
						);

						$this->assertTrue(
							$data["ai_generated"]
						);

						$this->assertSame(
							"test-model",
							$data["ai_model"]
						);

						$this->assertFalse(
							$data["approved"]
						);

						$createdAt =
							$data["updated_at"];

						$this->assertMatchesRegularExpression(
							'/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/',
							$createdAt
						);


						return true;
					}
				)
			)
			->willReturn(
				77
			);


		$service =
			new SalesMessageService(
				$messageRepository,
				$conversationRepository,
				$leadRepository,
				$companyRepository,
				$contactRepository,
				$aiSalesAgentClient
			);
		$service->setSuppressionProvider(
			static fn () => []
		);


		$result =
			$service->generateAiDraft(
				20
			);


		$this->assertSame(
			77,
			$result["sales_message_id"]
		);

		$this->assertSame(
			20,
			$result["conversation_id"]
		);

		$this->assertSame(
			30,
			$result["sales_lead_id"]
		);

		$this->assertSame(
			"PENDING_APPROVAL",
			$result["status"]
		);

		$this->assertSame(
			"test-model",
			$result["ai_model"]
		);

		$this->assertSame(
			$createdAt,
			$result["created_at"]
		);
	}


	public function testGenerateAiDraftStopsWhenAgentFails(): void
	{
		$messageRepository =
			$this->createMock(
				SalesMessageRepository::class
			);

		$conversationRepository =
			$this->createMock(
				SalesConversationRepository::class
			);

		$leadRepository =
			$this->createMock(
				SalesLeadRepository::class
			);

		$companyRepository =
			$this->createMock(
				SalesCompanyRepository::class
			);

		$contactRepository =
			$this->createMock(
				SalesContactRepository::class
			);

		$aiSalesAgentClient =
			$this->createMock(
				AiSalesAgentClient::class
			);


		$messageRepository
			->expects($this->never())->method('acquireAiDraftLock')
			->willReturn(true);

		$messageRepository
			->expects($this->never())
			->method('releaseAiDraftLock')
			->with(20);

		$conversationRepository
			->method('findById')
			->willReturn(
				$this->validConversation()
			);

		$leadRepository
			->method('findById')
			->willReturn(
				$this->validLead()
			);

		$companyRepository
			->method('findById')
			->willReturn(
				$this->validCompany()
			);

		$contactRepository
			->method('findById')
			->willReturn(
				$this->validContact()
			);

		$messageRepository
			->method('findByConversationId')
			->willReturn([
				"success" => true,
				"data" => [
					[
						"sales_message_id" => 1,
						"conversation_id" => 20,
						"direction" => "INBOUND",
						"sender_type" => "CONTACT",
						"subject" => null,
						"message" => "Hello from Anna.",
						"status" => "RECEIVED"
					]
				]
			]);


		$aiSalesAgentClient
			->expects($this->once())
			->method('generateReply')
			->willThrowException(
				new RuntimeException(
					"AI Sales Agent request failed."
				)
			);

		$messageRepository
			->expects($this->never())
			->method('createAiDraft');


		$service =
			new SalesMessageService(
				$messageRepository,
				$conversationRepository,
				$leadRepository,
				$companyRepository,
				$contactRepository,
				$aiSalesAgentClient
			);
		$service->setSuppressionProvider(
			static fn () => []
		);


		$this->expectException(
			RuntimeException::class
		);

		$this->expectExceptionMessage(
			"AI Sales Agent request failed."
		);


		$service->generateAiDraft(
			20
		);
	}


	public function testGenerateAiDraftReleaseFailureAfterSuccessKeepsDraftAndReturnsIt(): void
	{
		$messageRepository =
			$this->createMock(
				SalesMessageRepository::class
			);

		$conversationRepository =
			$this->createMock(
				SalesConversationRepository::class
			);

		$leadRepository =
			$this->createMock(
				SalesLeadRepository::class
			);

		$companyRepository =
			$this->createMock(
				SalesCompanyRepository::class
			);

		$contactRepository =
			$this->createMock(
				SalesContactRepository::class
			);

		$aiSalesAgentClient =
			$this->createMock(
				AiSalesAgentClient::class
			);


		$messageRepository
			->method('acquireAiDraftLock')
			->willReturn(true);

		$messageRepository
			->expects($this->once())
			->method('releaseAiDraftLock')
			->with(20)
			->willThrowException(
				new RuntimeException(
					"Could not release AI draft lock."
				)
			);

		$conversationRepository
			->expects($this->atLeastOnce())
			->method('findById')
			->with(20)
			->willReturn(
				$this->validConversation()
			);

		$leadRepository
			->expects($this->atLeastOnce())
			->method('findById')
			->with(30)
			->willReturn(
				$this->validLead([
					"stage" => "REPLIED"
				])
			);

		$companyRepository
			->expects($this->atLeastOnce())
			->method('findById')
			->with(50)
			->willReturn(
				$this->validCompany()
			);

		$contactRepository
			->expects($this->atLeastOnce())
			->method('findById')
			->with(40)
			->willReturn(
				$this->validContact()
			);


		$messageRepository
			->expects($this->once())
			->method('findByConversationId')
			->with(20)
			->willReturn([
				"success" => true,
				"data" => [
					[
						"sales_message_id" => 1,
						"conversation_id" => 20,
						"direction" => "OUTBOUND",
						"sender_type" => "AI",
						"subject" =>
							"Inventory management solution for Demo Logistics AB",
						"message" =>
							"Hello,\n\nAllStockControl tracks inventory inputs, outputs and adjustments in real time.\n\nWould you be open to a brief chat if this is relevant?\n\nRegards, the AllStockControl team\n\nIf you prefer to opt out, reply and we will unsubscribe you.",
						"status" => "SENT"
					],
					[
						"sales_message_id" => 2,
						"conversation_id" => 20,
						"direction" => "OUTBOUND",
						"sender_type" => "AI",
						"subject" => null,
						"message" =>
							"This unsent draft must not reach the AI.",
						"status" => "PENDING_APPROVAL"
					],
					[
						"sales_message_id" => 3,
						"conversation_id" => 20,
						"direction" => "INBOUND",
						"sender_type" => "CONTACT",
						"subject" =>
							"Re: Inventory management solution for Demo Logistics AB",
						"message" =>
							"Could you send information about pricing and available plans?",
						"status" => "RECEIVED"
					]
				]
			]);


		$aiSalesAgentClient
			->expects($this->once())
			->method('generateReply')
			->with(
				$this->callback(
					function (array $context): bool {

						$this->assertSame(
							"AllStockControl",
							$context["product"]["name"]
						);

						$this->assertSame(
							[
								"AllStockControl helps companies manage inventory and stock operations from one system."
							],
							$context["product"]["verified_facts"]
						);


						$this->assertSame(
							"Demo Logistics AB",
							$context["company"]["name"]
						);

						$this->assertSame(
							"Logistics",
							$context["company"]["industry"]
						);

						$this->assertSame(
							"Sweden",
							$context["company"]["country"]
						);

						$this->assertSame(
							"Göteborg",
							$context["company"]["city"]
						);


						$this->assertSame(
							"Anna Svensson",
							$context["contact"]["name"]
						);

						$this->assertSame(
							"Operations Manager",
							$context["contact"]["job_title"]
						);


						$this->assertSame(
							"REPLIED",
							$context["lead"]["stage"]
						);

						$this->assertSame(
							"SWEDEN",
							$context["lead"]["market"]
						);


						$this->assertSame(
							"EMAIL",
							$context["conversation"]["channel"]
						);

						$this->assertSame(
							"Inventory management solution for Demo Logistics AB",
							$context["conversation"]["subject"]
						);


						$this->assertCount(
							2,
							$context["messages"]
						);

						$this->assertSame(
							"OUTBOUND",
							$context["messages"][0]["direction"]
						);

						$this->assertSame(
							"INBOUND",
							$context["messages"][1]["direction"]
						);

						$this->assertStringNotContainsString(
							"unsent draft",
							strtolower(
								json_encode(
									$context["messages"]
								)
							)
						);


						return true;
					}
				)
			)
			->willReturn([
				"subject" =>
					"Re: Inventory management solution for Demo Logistics AB",

				"message" =>
					"Hi Anna, I don't currently have verified pricing information in the provided context.",

				"model" =>
					"test-model"
			]);


		$createdAt = null;

		$messageRepository
			->expects($this->once())
			->method('createAiDraft')
			->with(
				$this->callback(
					function (array $data) use (&$createdAt): bool {

						$this->assertSame(
							20,
							$data["conversation_id"]
						);

						$this->assertSame(
							"OUTBOUND",
							$data["direction"]
						);

						$this->assertSame(
							"AI",
							$data["sender_type"]
						);

						$this->assertSame(
							"Re: Inventory management solution for Demo Logistics AB",
							$data["subject"]
						);

						$this->assertSame(
							"Hi Anna, I don't currently have verified pricing information in the provided context.",
							$data["message"]
						);

						$this->assertSame(
							"PENDING_APPROVAL",
							$data["status"]
						);

						$this->assertTrue(
							$data["ai_generated"]
						);

						$this->assertSame(
							"test-model",
							$data["ai_model"]
						);

						$this->assertFalse(
							$data["approved"]
						);


						$createdAt =
							$data["updated_at"];

						$this->assertMatchesRegularExpression(
							'/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/',
							$createdAt
						);


						return true;
					}
				)
			)
			->willReturn(
				77
			);


		$service =
			new SalesMessageService(
				$messageRepository,
				$conversationRepository,
				$leadRepository,
				$companyRepository,
				$contactRepository,
				$aiSalesAgentClient
			);
		$service->setSuppressionProvider(
			static fn () => []
		);


		// The draft is persisted before the lock release
		// fails; success is returned and the release
		// failure is only logged.
		$result = $service->generateAiDraft(20);
		$this->assertTrue($result["created"]);
	}


	public function testGenerateAiDraftFinalizationLockConflictIsRetryable(): void
	{
		[$service, $messageRepository, $aiSalesAgentClient]
			= $this->aiDraftMocks();

		$messageRepository
			->method('findByConversationId')
			->willReturn([
				"success" => true,
				"data" => [
					$this->inboundMessage(
						1,
						"Could you send pricing information?"
					),
				],
			]);

		$aiSalesAgentClient
			->expects($this->once())
			->method('generateReply')
			->willReturn([
				"subject" => "Re: Pricing",
				"message" => "Draft answer.",
				"model" => "test-model",
			]);

		// The provider call runs without the draft lock; only
		// the short finalization section can conflict.
		$messageRepository
			->expects($this->once())
			->method('acquireAiDraftLock')
			->with(20)
			->willReturn(false);

		$messageRepository
			->expects($this->never())
			->method('releaseAiDraftLock');

		$messageRepository
			->expects($this->never())
			->method('createAiDraft');

		try {
			$service->generateAiDraft(20);
			$this->fail("Expected lock conflict.");
		} catch (\App\AiSales\DraftGenerationLockConflictException $e) {
			$this->assertStringContainsString(
				"retry in a few seconds",
				$e->getMessage()
			);
		}
	}

	public function testGenerateAiDraftAgentFailureAcquiresNoDraftLock(): void
	{
		$messageRepository =
			$this->createMock(
				SalesMessageRepository::class
			);

		$conversationRepository =
			$this->createMock(
				SalesConversationRepository::class
			);

		$leadRepository =
			$this->createMock(
				SalesLeadRepository::class
			);

		$companyRepository =
			$this->createMock(
				SalesCompanyRepository::class
			);

		$contactRepository =
			$this->createMock(
				SalesContactRepository::class
			);

		$aiSalesAgentClient =
			$this->createMock(
				AiSalesAgentClient::class
			);


		$messageRepository
			->expects($this->never())
			->method('acquireAiDraftLock');

		$messageRepository
			->expects($this->never())
			->method('releaseAiDraftLock');

		$conversationRepository
			->method('findById')
			->willReturn(
				$this->validConversation()
			);

		$leadRepository
			->method('findById')
			->willReturn(
				$this->validLead()
			);

		$companyRepository
			->method('findById')
			->willReturn(
				$this->validCompany()
			);

		$contactRepository
			->method('findById')
			->willReturn(
				$this->validContact()
			);

		$messageRepository
			->method('findByConversationId')
			->willReturn([
				"success" => true,
				"data" => [
					[
						"sales_message_id" => 1,
						"conversation_id" => 20,
						"direction" => "INBOUND",
						"sender_type" => "CONTACT",
						"subject" => null,
						"message" => "Hello from Anna.",
						"status" => "RECEIVED"
					]
				]
			]);


		$aiSalesAgentClient
			->expects($this->once())
			->method('generateReply')
			->willThrowException(
				new RuntimeException(
					"AI Sales Agent request failed."
				)
			);

		$messageRepository
			->expects($this->never())
			->method('createAiDraft');


		$service =
			new SalesMessageService(
				$messageRepository,
				$conversationRepository,
				$leadRepository,
				$companyRepository,
				$contactRepository,
				$aiSalesAgentClient
			);
		$service->setSuppressionProvider(
			static fn () => []
		);


		$this->expectException(
			RuntimeException::class
		);

		$this->expectExceptionMessage(
			"AI Sales Agent request failed."
		);


		$service->generateAiDraft(
			20
		);
	}


	private function aiDraftMocks(): array
	{
		$messageRepository =
			$this->createMock(
				SalesMessageRepository::class
			);

		$conversationRepository =
			$this->createMock(
				SalesConversationRepository::class
			);

		$leadRepository =
			$this->createMock(
				SalesLeadRepository::class
			);

		$companyRepository =
			$this->createMock(
				SalesCompanyRepository::class
			);

		$contactRepository =
			$this->createMock(
				SalesContactRepository::class
			);

		$aiSalesAgentClient =
			$this->createMock(
				AiSalesAgentClient::class
			);

		$conversationRepository
			->method('findById')
			->willReturn(
				$this->validConversation()
			);

		$leadRepository
			->method('findById')
			->willReturn(
				$this->validLead()
			);

		$companyRepository
			->method('findById')
			->willReturn(
				$this->validCompany()
			);

		$contactRepository
			->method('findById')
			->willReturn(
				$this->validContact()
			);

		$service =
			new SalesMessageService(
				$messageRepository,
				$conversationRepository,
				$leadRepository,
				$companyRepository,
				$contactRepository,
				$aiSalesAgentClient
			);
		$service->setSuppressionProvider(
			static fn () => []
		);

		return [
			$service,
			$messageRepository,
			$aiSalesAgentClient
		];
	}


	private function inboundMessage(
		int $id,
		string $message,
		string $status = "RECEIVED"
	): array {
		return [
			"sales_message_id" => $id,
			"conversation_id" => 20,
			"direction" => "INBOUND",
			"sender_type" => "CONTACT",
			"subject" => null,
			"message" => $message,
			"status" => $status
		];
	}


	public function testGenerateAiDraftForSpecificOlderInboundExcludesLaterMessages(): void
	{
		[
			$service,
			$messageRepository,
			$aiSalesAgentClient
		] = $this->aiDraftMocks();

		$messageRepository
			->method('acquireAiDraftLock')
			->willReturn(true);

		$messageRepository
			->expects($this->once())
			->method('releaseAiDraftLock')
			->with(20);

		$messageRepository
			->method('findByConversationId')
			->willReturn([
				"success" => true,
				"data" => [
					$this->inboundMessage(
						1,
						"First question."
					),
					$this->inboundMessage(
						2,
						"Second question, later."
					)
				]
			]);

		$messageRepository
			->method('findBySourceInboundMessageId')
			->with(1)
			->willReturn(null);

		$aiSalesAgentClient
			->expects($this->once())
			->method('generateReply')
			->with(
				$this->callback(
					function (array $context): bool {
						$messages =
							$context["messages"];

						$this->assertCount(
							1,
							$messages
						);

						$this->assertSame(
							"First question.",
							$messages[0]["message"]
						);

						return true;
					}
				)
			)
			->willReturn([
				"subject" => "Re: First question",
				"message" => "Draft answer.",
				"model" => "test-model"
			]);

		$messageRepository
			->expects($this->once())
			->method('createAiDraft')
			->with(
				$this->callback(
					function (array $data): bool {
						$this->assertSame(
							1,
							$data["source_inbound_message_id"]
						);

						return true;
					}
				)
			)
			->willReturn(88);

		$result = $service->generateAiDraft(
			20,
			1
		);

		$this->assertSame(
			88,
			$result["sales_message_id"]
		);

		$this->assertSame(
			1,
			$result["source_inbound_message_id"]
		);

		$this->assertTrue(
			$result["created"]
		);
	}


	public function testGenerateAiDraftRejectsSourceFromAnotherConversation(): void
	{
		[
			$service,
			$messageRepository,
			$aiSalesAgentClient
		] = $this->aiDraftMocks();

		$messageRepository
			->expects($this->never())->method('acquireAiDraftLock')
			->willReturn(true);

		$messageRepository
			->expects($this->never())
			->method('releaseAiDraftLock')
			->with(20);

		$messageRepository
			->method('findByConversationId')
			->willReturn([
				"success" => true,
				"data" => [
					$this->inboundMessage(
						1,
						"Hello."
					)
				]
			]);

		$aiSalesAgentClient
			->expects($this->never())
			->method('generateReply');

		$messageRepository
			->expects($this->never())
			->method('createAiDraft');

		$this->expectException(
			Exception::class
		);

		$this->expectExceptionMessage(
			"Source inbound message not found in conversation."
		);

		$service->generateAiDraft(
			20,
			999
		);
	}


	public function testGenerateAiDraftRejectsOutboundSourceMessage(): void
	{
		[
			$service,
			$messageRepository,
			$aiSalesAgentClient
		] = $this->aiDraftMocks();

		$messageRepository
			->expects($this->never())->method('acquireAiDraftLock')
			->willReturn(true);

		$messageRepository
			->expects($this->never())
			->method('releaseAiDraftLock')
			->with(20);

		$messageRepository
			->method('findByConversationId')
			->willReturn([
				"success" => true,
				"data" => [
					$this->inboundMessage(
						1,
						"Hello."
					),
					[
						"sales_message_id" => 2,
						"conversation_id" => 20,
						"direction" => "OUTBOUND",
						"sender_type" => "AI",
						"subject" => null,
						"message" => "Draft.",
						"status" => "PENDING_APPROVAL"
					]
				]
			]);

		$aiSalesAgentClient
			->expects($this->never())
			->method('generateReply');

		$messageRepository
			->expects($this->never())
			->method('createAiDraft');

		$this->expectException(
			Exception::class
		);

		$this->expectExceptionMessage(
			"Source message must be an inbound message with RECEIVED status."
		);

		$service->generateAiDraft(
			20,
			2
		);
	}


	public function testGenerateAiDraftRejectsInboundSourceWithoutReceivedStatus(): void
	{
		[
			$service,
			$messageRepository,
			$aiSalesAgentClient
		] = $this->aiDraftMocks();

		$messageRepository
			->expects($this->never())->method('acquireAiDraftLock')
			->willReturn(true);

		$messageRepository
			->expects($this->never())
			->method('releaseAiDraftLock')
			->with(20);

		$messageRepository
			->method('findByConversationId')
			->willReturn([
				"success" => true,
				"data" => [
					$this->inboundMessage(
						1,
						"Hello.",
						"FAILED"
					)
				]
			]);

		$aiSalesAgentClient
			->expects($this->never())
			->method('generateReply');

		$messageRepository
			->expects($this->never())
			->method('createAiDraft');

		$this->expectException(
			Exception::class
		);

		$this->expectExceptionMessage(
			"Source message must be an inbound message with RECEIVED status."
		);

		$service->generateAiDraft(
			20,
			1
		);
	}


	public function testGenerateAiDraftRejectsInvalidSourceIdBeforeLocking(): void
	{
		[
			$service,
			$messageRepository,
			$aiSalesAgentClient
		] = $this->aiDraftMocks();

		$messageRepository
			->expects($this->never())
			->method('acquireAiDraftLock');

		$aiSalesAgentClient
			->expects($this->never())
			->method('generateReply');

		$this->expectException(
			InvalidArgumentException::class
		);

		$this->expectExceptionMessage(
			"Invalid source inbound message ID."
		);

		$service->generateAiDraft(
			20,
			0
		);
	}


	public function testGenerateAiDraftReturnsExistingDraftIdempotently(): void
	{
		[
			$service,
			$messageRepository,
			$aiSalesAgentClient
		] = $this->aiDraftMocks();

		$messageRepository
			->expects($this->never())->method('acquireAiDraftLock')
			->willReturn(true);

		$messageRepository
			->expects($this->never())
			->method('releaseAiDraftLock')
			->with(20);

		$messageRepository
			->method('findByConversationId')
			->willReturn([
				"success" => true,
				"data" => [
					$this->inboundMessage(
						1,
						"Hello."
					)
				]
			]);

		$messageRepository
			->method('findBySourceInboundMessageId')
			->with(1)
			->willReturn([
				"sales_message_id" => 55,
				"conversation_id" => 20,
				"direction" => "OUTBOUND",
				"status" => "PENDING_APPROVAL",
				"source_inbound_message_id" => 1,
				"ai_model" => "test-model",
				"created_at" => "2026-12-12 00:00:00"
			]);

		$aiSalesAgentClient
			->expects($this->never())
			->method('generateReply');

		$messageRepository
			->expects($this->never())
			->method('createAiDraft');

		$result = $service->generateAiDraft(
			20,
			1
		);

		$this->assertSame(
			55,
			$result["sales_message_id"]
		);

		$this->assertSame(
			1,
			$result["source_inbound_message_id"]
		);

		$this->assertFalse(
			$result["created"]
		);

		$this->assertSame(
			"PENDING_APPROVAL",
			$result["status"]
		);
	}


	public function testGenerateAiDraftForNewInboundWhileEarlierDraftPending(): void
	{
		[
			$service,
			$messageRepository,
			$aiSalesAgentClient
		] = $this->aiDraftMocks();

		$messageRepository
			->method('acquireAiDraftLock')
			->willReturn(true);

		$messageRepository
			->expects($this->once())
			->method('releaseAiDraftLock')
			->with(20);

		$messageRepository
			->method('findByConversationId')
			->willReturn([
				"success" => true,
				"data" => [
					$this->inboundMessage(
						1,
						"First question."
					),
					[
						"sales_message_id" => 2,
						"conversation_id" => 20,
						"direction" => "OUTBOUND",
						"sender_type" => "AI",
						"subject" => null,
						"message" => "Pending draft.",
						"status" => "PENDING_APPROVAL"
					],
					$this->inboundMessage(
						3,
						"New question."
					)
				]
			]);

		$messageRepository
			->method('findBySourceInboundMessageId')
			->with(3)
			->willReturn(null);

		$aiSalesAgentClient
			->expects($this->once())
			->method('generateReply')
			->with(
				$this->callback(
					function (array $context): bool {
						$texts = array_column(
							$context["messages"],
							"message"
						);

						$this->assertSame(
							[
								"First question.",
								"New question."
							],
							$texts
						);

						return true;
					}
				)
			)
			->willReturn([
				"subject" => "Re: New question",
				"message" => "Draft answer.",
				"model" => "test-model"
			]);

		$messageRepository
			->expects($this->once())
			->method('createAiDraft')
			->with(
				$this->callback(
					function (array $data): bool {
						$this->assertSame(
							3,
							$data["source_inbound_message_id"]
						);

						return true;
					}
				)
			)
			->willReturn(89);

		$result = $service->generateAiDraft(
			20,
			3
		);

		$this->assertSame(
			89,
			$result["sales_message_id"]
		);

		$this->assertTrue(
			$result["created"]
		);
	}


	public function testGenerateAiDraftContextExcludesOutboundSentAfterSource(): void
	{
		[
			$service,
			$messageRepository,
			$aiSalesAgentClient
		] = $this->aiDraftMocks();

		$messageRepository
			->method('acquireAiDraftLock')
			->willReturn(true);

		$messageRepository
			->expects($this->once())
			->method('releaseAiDraftLock')
			->with(20);

		$source = $this->inboundMessage(
			2,
			"Question."
		);
		$source["created_at"] =
			"2026-12-12 10:00:00";

		$messageRepository
			->method('findByConversationId')
			->willReturn([
				"success" => true,
				"data" => [
					[
						"sales_message_id" => 1,
						"conversation_id" => 20,
						"direction" => "OUTBOUND",
						"sender_type" => "AI",
						"subject" => null,
						"message" => "Created before, sent after.",
						"status" => "SENT",
						"created_at" => "2026-12-12 09:00:00",
						"sent_at" => "2026-12-12 11:00:00"
					],
					$source
				]
			]);

		$messageRepository
			->method('findBySourceInboundMessageId')
			->with(2)
			->willReturn(null);

		$aiSalesAgentClient
			->expects($this->once())
			->method('generateReply')
			->with(
				$this->callback(
					function (array $context): bool {
						$texts = array_column(
							$context["messages"],
							"message"
						);

						$this->assertSame(
							["Question."],
							$texts
						);

						return true;
					}
				)
			)
			->willReturn([
				"subject" => "Re: Question",
				"message" => "Draft answer.",
				"model" => "test-model"
			]);

		$messageRepository
			->expects($this->once())
			->method('createAiDraft')
			->willReturn(90);

		$result = $service->generateAiDraft(
			20,
			2
		);

		$this->assertTrue(
			$result["created"]
		);
	}


	public function testGenerateAiDraftWithoutSourceReturnsExistingDraftWhenItIsLatest(): void
	{
		[
			$service,
			$messageRepository,
			$aiSalesAgentClient
		] = $this->aiDraftMocks();

		$messageRepository
			->expects($this->never())->method('acquireAiDraftLock')
			->willReturn(true);

		$messageRepository
			->expects($this->never())
			->method('releaseAiDraftLock')
			->with(20);

		$messageRepository
			->method('findByConversationId')
			->willReturn([
				"success" => true,
				"data" => [
					$this->inboundMessage(
						1,
						"Hello."
					),
					[
						"sales_message_id" => 55,
						"conversation_id" => 20,
						"direction" => "OUTBOUND",
						"sender_type" => "AI",
						"subject" => null,
						"message" => "Pending draft.",
						"status" => "PENDING_APPROVAL",
						"source_inbound_message_id" => 1
					]
				]
			]);

		$messageRepository
			->method('findBySourceInboundMessageId')
			->with(1)
			->willReturn([
				"sales_message_id" => 55,
				"conversation_id" => 20,
				"direction" => "OUTBOUND",
				"status" => "PENDING_APPROVAL",
				"source_inbound_message_id" => 1,
				"ai_model" => "test-model",
				"created_at" => "2026-12-12 00:00:00"
			]);

		$aiSalesAgentClient
			->expects($this->never())
			->method('generateReply');

		$messageRepository
			->expects($this->never())
			->method('createAiDraft');

		$result = $service->generateAiDraft(
			20
		);

		$this->assertSame(
			55,
			$result["sales_message_id"]
		);

		$this->assertFalse(
			$result["created"]
		);
	}


	public function testGenerateAiDraftContextKeepsDeterministicOrderForSameTimestamp(): void
	{
		[
			$service,
			$messageRepository,
			$aiSalesAgentClient
		] = $this->aiDraftMocks();

		$messageRepository
			->method('acquireAiDraftLock')
			->willReturn(true);

		$messageRepository
			->expects($this->once())
			->method('releaseAiDraftLock')
			->with(20);

		// Repository orders by created_at, sales_message_id;
		// same-timestamp messages arrive in ID order and the
		// context must preserve it.
		$first = $this->inboundMessage(
			1,
			"First at same time."
		);
		$first["created_at"] =
			"2026-12-12 10:00:00";

		$second = $this->inboundMessage(
			2,
			"Second at same time."
		);
		$second["created_at"] =
			"2026-12-12 10:00:00";

		$messageRepository
			->method('findByConversationId')
			->willReturn([
				"success" => true,
				"data" => [
					$first,
					$second
				]
			]);

		$messageRepository
			->method('findBySourceInboundMessageId')
			->with(2)
			->willReturn(null);

		$aiSalesAgentClient
			->expects($this->once())
			->method('generateReply')
			->with(
				$this->callback(
					function (array $context): bool {
						$texts = array_column(
							$context["messages"],
							"message"
						);

						$this->assertSame(
							[
								"First at same time.",
								"Second at same time."
							],
							$texts
						);

						return true;
					}
				)
			)
			->willReturn([
				"subject" => "Re: Second",
				"message" => "Draft answer.",
				"model" => "test-model"
			]);

		$messageRepository
			->expects($this->once())
			->method('createAiDraft')
			->willReturn(91);

		$result = $service->generateAiDraft(
			20,
			2
		);

		$this->assertTrue(
			$result["created"]
		);
	}


	public function testGenerateFirstOutreachCreatesPendingApprovalMessage(): void
	{
		$messageRepository =
			$this->createMock(
				SalesMessageRepository::class
			);

		$conversationRepository =
			$this->createMock(
				SalesConversationRepository::class
			);

		$leadRepository =
			$this->createMock(
				SalesLeadRepository::class
			);

		$companyRepository =
			$this->createMock(
				SalesCompanyRepository::class
			);

		$contactRepository =
			$this->createMock(
				SalesContactRepository::class
			);

		$aiSalesAgentClient =
			$this->createMock(
				AiSalesAgentClient::class
			);


		$conversationRepository
			->expects($this->once())
			->method('findById')
			->with(20)
			->willReturn(
				$this->validConversation([
					"subject" => null
				])
			);


		$leadRepository
			->expects($this->once())
			->method('findById')
			->with(30)
			->willReturn(
				$this->validLead([
					"stage" => "NEW"
				])
			);


		$companyRepository
			->expects($this->once())
			->method('findById')
			->with(50)
			->willReturn(
				$this->validCompany([
					"language" => "en",
					"research_summary" =>
						"Demo Logistics AB provides logistics services.",
					"research_inventory_context" =>
						"The company operates warehousing activities.",
					"qualification_score" =>
						82,
					"qualification_reason" =>
						"Strong inventory relevance."
				])
			);


		$contactRepository
			->expects($this->atLeastOnce())
			->method('findById')
			->with(40)
			->willReturn(
				$this->validContact([
					"language" => "en"
				])
			);


		$messageRepository
			->expects($this->once())
			->method('findByConversationId')
			->with(20)
			->willReturn([
				"success" => true,
				"data" => []
			]);


		$aiSalesAgentClient
			->expects($this->once())
			->method('generateFirstOutreach')
			->with(
				$this->callback(
					function (array $context): bool {

						$this->assertSame(
							"AllStockControl",
							$context["product"]["name"]
						);

						$this->assertSame(
							"Demo Logistics AB",
							$context["company"]["name"]
						);

						$this->assertSame(
							null,
							$context["company"]["industry"]
						);

						$this->assertSame(
							null,
							$context["contact"]["name"]
						);

						$this->assertSame(
							null,
							$context["contact"]["job_title"]
						);

						// Phase 4: no internal scores/stage
						// leak into the AI context.
						$this->assertArrayNotHasKey(
							"lead", $context
						);
						$this->assertSame(
							"EMAIL", $context["channel"]
						);
						$this->assertSame(
							"en", $context["language"]
						);


						return true;
					}
				)
			)
			->willReturn([
				"subject" =>
					"AllStockControl for Demo Logistics AB",

				"message" =>
					"Hello,\n\nAllStockControl tracks inventory inputs, outputs and adjustments in real time.\n\nWould you be open to a brief chat if this is relevant?\n\nRegards, the AllStockControl team\n\nIf you prefer to opt out, reply and we will unsubscribe you.",

				"model" =>
					"test-model",

				"claim_refs" => [
					"product:real_time_movements"
				],
				"assertions" => [[
					"text" => "AllStockControl tracks "
						. "inventory inputs, outputs and "
						. "adjustments in real time.",
					"kind" => "product_capability",
					"refs" => ["product:real_time_movements"],
				]],
			]);


		$createdAt =
			null;


		$messageRepository
			->expects($this->once())
			->method('createAiDraft')
			->with(
				$this->callback(
					function (array $data) use (&$createdAt): bool {

						$this->assertSame(
							20,
							$data["conversation_id"]
						);

						$this->assertSame(
							"OUTBOUND",
							$data["direction"]
						);

						$this->assertSame(
							"AI",
							$data["sender_type"]
						);

						$this->assertSame(
							"AllStockControl for Demo Logistics AB",
							$data["subject"]
						);

						$this->assertSame(
							"Hello,\n\nAllStockControl tracks inventory inputs, outputs and adjustments in real time.\n\nWould you be open to a brief chat if this is relevant?\n\nRegards, the AllStockControl team\n\nIf you prefer to opt out, reply and we will unsubscribe you.",
							$data["message"]
						);

						$this->assertSame(
							"PENDING_APPROVAL",
							$data["status"]
						);

						$this->assertTrue(
							$data["ai_generated"]
						);

						$this->assertSame(
							"test-model",
							$data["ai_model"]
						);

						$this->assertFalse(
							$data["approved"]
						);


						$snapshot = json_decode(
							$data["outreach_snapshot"],
							true
						);
						$this->assertEmpty(
							$snapshot["operator_confirmation"]
						);

						$createdAt =
							$data["updated_at"];


						$this->assertMatchesRegularExpression(
							'/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/',
							$createdAt
						);


						return true;
					}
				)
			)
			->willReturn(
				77
			);


		$conversationRepository
			->expects($this->once())
			->method('updateSubject')
			->with(
				20,
				"AllStockControl for Demo Logistics AB"
			);


		$service =
			new SalesMessageService(
				$messageRepository,
				$conversationRepository,
				$leadRepository,
				$companyRepository,
				$contactRepository,
				$aiSalesAgentClient
			);
		$service->setSuppressionProvider(
			static fn () => []
		);


		// Generation needs no communication confirmation.
		$result =
			$service->generateFirstOutreach(
				20,
				null,
				null,
				[],
				null
			);


		$this->assertSame(
			77,
			$result["sales_message_id"]
		);

		$this->assertSame(
			20,
			$result["conversation_id"]
		);

		$this->assertSame(
			30,
			$result["sales_lead_id"]
		);

		$this->assertSame(
			"PENDING_APPROVAL",
			$result["status"]
		);

		$this->assertSame(
			"test-model",
			$result["ai_model"]
		);

		$this->assertTrue(
			$result["created"]
		);

		$this->assertSame(
			$createdAt,
			$result["created_at"]
		);
	}


	public function testGenerateFirstOutreachReusesExistingAiOutreach(): void
	{
		$messageRepository =
			$this->createMock(
				SalesMessageRepository::class
			);

		$conversationRepository =
			$this->createMock(
				SalesConversationRepository::class
			);

		$leadRepository =
			$this->createMock(
				SalesLeadRepository::class
			);

		$companyRepository =
			$this->createMock(
				SalesCompanyRepository::class
			);

		$contactRepository =
			$this->createMock(
				SalesContactRepository::class
			);

		$aiSalesAgentClient =
			$this->createMock(
				AiSalesAgentClient::class
			);


		$conversationRepository
			->method('findById')
			->willReturn(
				$this->validConversation()
			);

		$leadRepository
			->method('findById')
			->willReturn(
				$this->validLead()
			);

		$companyRepository
			->method('findById')
			->willReturn(
				$this->validCompany()
			);

		$contactRepository
			->method('findById')
			->willReturn(
				$this->validContact()
			);


		$messageRepository
			->expects($this->once())
			->method('findByConversationId')
			->with(20)
			->willReturn([
				"success" => true,
				"data" => [
					[
						"sales_message_id" =>
							77,

						"conversation_id" =>
							20,

						"direction" =>
							"OUTBOUND",

						"sender_type" =>
							"AI",

						"status" =>
							"PENDING_APPROVAL",

						"ai_model" =>
							"test-model"
					]
				]
			]);


		$aiSalesAgentClient
			->expects($this->never())
			->method('generateFirstOutreach');

		$messageRepository
			->expects($this->never())
			->method('createAiDraft');

		$conversationRepository
			->expects($this->never())
			->method('updateSubject');


		$service =
			new SalesMessageService(
				$messageRepository,
				$conversationRepository,
				$leadRepository,
				$companyRepository,
				$contactRepository,
				$aiSalesAgentClient
			);
		$service->setSuppressionProvider(
			static fn () => []
		);


		$result =
			$service->generateFirstOutreach(
				20
			);


		$this->assertSame(
			77,
			$result["sales_message_id"]
		);

		$this->assertSame(
			20,
			$result["conversation_id"]
		);

		$this->assertSame(
			30,
			$result["sales_lead_id"]
		);

		$this->assertSame(
			"PENDING_APPROVAL",
			$result["status"]
		);

		$this->assertSame(
			"test-model",
			$result["ai_model"]
		);

		$this->assertFalse(
			$result["created"]
		);
	}


	public function testGenerateFirstOutreachRejectsConversationWithExistingNonAiMessage(): void
	{
		$messageRepository =
			$this->createMock(
				SalesMessageRepository::class
			);

		$conversationRepository =
			$this->createMock(
				SalesConversationRepository::class
			);

		$leadRepository =
			$this->createMock(
				SalesLeadRepository::class
			);

		$companyRepository =
			$this->createMock(
				SalesCompanyRepository::class
			);

		$contactRepository =
			$this->createMock(
				SalesContactRepository::class
			);

		$aiSalesAgentClient =
			$this->createMock(
				AiSalesAgentClient::class
			);


		$conversationRepository
			->method('findById')
			->willReturn(
				$this->validConversation()
			);

		$leadRepository
			->method('findById')
			->willReturn(
				$this->validLead()
			);

		$companyRepository
			->method('findById')
			->willReturn(
				$this->validCompany()
			);

		$contactRepository
			->method('findById')
			->willReturn(
				$this->validContact()
			);


		$messageRepository
			->method('findByConversationId')
			->willReturn([
				"success" => true,
				"data" => [
					[
						"sales_message_id" =>
							55,

						"direction" =>
							"INBOUND",

						"sender_type" =>
							"CONTACT",

						"status" =>
							"RECEIVED"
					]
				]
			]);


		$aiSalesAgentClient
			->expects($this->never())
			->method('generateFirstOutreach');

		$messageRepository
			->expects($this->never())
			->method('createAiDraft');


		$service =
			new SalesMessageService(
				$messageRepository,
				$conversationRepository,
				$leadRepository,
				$companyRepository,
				$contactRepository,
				$aiSalesAgentClient
			);
		$service->setSuppressionProvider(
			static fn () => []
		);


		$this->expectException(
			Exception::class
		);

		$this->expectExceptionMessage(
			"Initial outreach can only be generated for a new conversation."
		);


		$service->generateFirstOutreach(
			20
		);
	}
}