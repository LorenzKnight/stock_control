<?php

use App\AiSales\AiSalesAgentClient;
use App\AiSales\SalesCompanyRepository;
use App\AiSales\SalesContactRepository;
use App\AiSales\SalesConversationRepository;
use App\AiSales\SalesLeadRepository;
use App\AiSales\SalesMessageRepository;
use App\AiSales\SalesMessageService;
use PHPUnit\Framework\TestCase;

/**
 * Phase 5B manual/template replies against real
 * PostgreSQL. AI and SMTP are mocked; manual creation
 * must work with no AI client at all.
 */
final class SalesManualRepliesPostgresTest
	extends TestCase
{
	private static $connection;

	public static function setUpBeforeClass(): void
	{
		$config = AiSalesPostgresIntegrationTest::
			validateTestDatabaseConfig([
				'AI_SALES_PG_TESTS' =>
					getenv('AI_SALES_PG_TESTS'),
				'AI_SALES_PG_HOST' =>
					getenv('AI_SALES_PG_HOST'),
				'AI_SALES_PG_PORT' =>
					getenv('AI_SALES_PG_PORT'),
				'AI_SALES_PG_DB' =>
					getenv('AI_SALES_PG_DB'),
				'AI_SALES_PG_USER' =>
					getenv('AI_SALES_PG_USER'),
				'AI_SALES_PG_PASSWORD' =>
					getenv('AI_SALES_PG_PASSWORD')
			]);
		$escape = static fn (string $v): string =>
			"'" . str_replace(
				['\\', "'"],
				['\\\\', "\\'"],
				$v
			) . "'";
		self::$connection = pg_connect(
			'host=' . $escape($config['host'])
			. ' port=' . $escape($config['port'])
			. ' dbname=' . $escape($config['dbname'])
			. ' user=' . $escape($config['user'])
			. ' password=' . $escape($config['password']),
			PGSQL_CONNECT_FORCE_NEW
		);
		self::assertNotFalse(self::$connection);
		self::assertSame(
			'allstockcontrol_test',
			pg_fetch_result(pg_query(
				self::$connection,
				'SELECT current_database()'
			), 0, 0)
		);
		$dump = file_get_contents(
			dirname(__DIR__, 3)
			. '/.conf/postgresql/postgresql-dump.sql'
		);
		self::assertNotFalse($dump);
		self::assertNotFalse(
			pg_query(self::$connection, $dump),
			pg_last_error(self::$connection)
		);
	}

	protected function setUp(): void
	{
		$result = pg_query(
			self::$connection,
			'TRUNCATE sales_communication_hold_events, '
			. 'sales_communication_holds, '
			. 'sales_contact_suppressions, '
			. 'sales_inbound_events, '
			. 'sales_mailbox_sync_state, '
			. 'sales_ai_draft_jobs, sales_messages, '
			. 'sales_activities, sales_conversations, '
			. 'sales_leads, sales_contacts, '
			. 'sales_companies, users '
			. 'RESTART IDENTITY CASCADE'
		);
		$this->assertNotFalse(
			$result,
			pg_last_error(self::$connection)
		);
		$GLOBALS['sql'] = self::$connection;
		// Isolation: advisory locks held by a previous
		// test class on this connection must not leak
		// into restarted-identity fixtures.
		pg_query(
			self::$connection,
			'SELECT pg_advisory_unlock_all()'
		);
		// Avoid message-id collisions with advisory
		// locks still held by earlier test classes.
		pg_query(
			self::$connection,
			"SELECT setval('sales_messages_"
			. "sales_message_id_seq', 100000)"
		);
		foreach (
			['heldSendLocks', 'heldRecipientLocks']
			as $property
		) {
			$ref = new ReflectionProperty(
				SalesMessageRepository::class,
				$property
			);
			$ref->setAccessible(true);
			$ref->setValue(null, []);
		}
		$this->query(
			"INSERT INTO users (user_id, email, password)"
			. " VALUES (1, 'op@example.com', 'x')"
			. " ON CONFLICT DO NOTHING"
		);
	}

	private function query(string $sql, array $params = [])
	{
		$result = $params === []
			? pg_query(self::$connection, $sql)
			: pg_query_params(
				self::$connection,
				$sql,
				$params
			);
		$this->assertNotFalse(
			$result,
			pg_last_error(self::$connection)
		);
		return $result;
	}

	private function scalar(string $sql, array $params = [])
	{
		return pg_fetch_result(
			$this->query($sql, $params),
			0,
			0
		);
	}

	/** @return array<string,int|string> */
	private function seed(
		string $email = 'buyer@example.com'
	): array {
		$companyId = (int)$this->scalar(
			"INSERT INTO sales_companies (company_name)
			 VALUES ('Acme') RETURNING sales_company_id"
		);
		$contactId = (int)$this->scalar(
			'INSERT INTO sales_contacts
				(sales_company_id, email, first_name,
				 is_primary)
			 VALUES ($1, $2, \'Ana\', TRUE)
			 RETURNING sales_contact_id',
			[$companyId, $email]
		);
		$leadId = (int)$this->scalar(
			"INSERT INTO sales_leads
				(sales_company_id, primary_contact_id,
				 stage)
			 VALUES ($1, $2, 'REPLIED')
			 RETURNING sales_lead_id",
			[$companyId, $contactId]
		);
		$conversationId = (int)$this->scalar(
			"INSERT INTO sales_conversations
				(sales_lead_id, sales_contact_id,
				 channel, status)
			 VALUES ($1, $2, 'EMAIL', 'OPEN')
			 RETURNING conversation_id",
			[$leadId, $contactId]
		);
		$sourceId = (int)$this->scalar(
			"INSERT INTO sales_messages
				(conversation_id, direction, sender_type,
				 subject, message, provider_message_id,
				 status, received_at)
			 VALUES ($1, 'INBOUND', 'CONTACT',
				 'Re: Hola',
				 'Me interesa, ¿pueden darme información?',
				 '<inbound-1@example.com>',
				 'RECEIVED', NOW())
			 RETURNING sales_message_id",
			[$conversationId]
		);
		return [
			'company' => $companyId,
			'contact' => $contactId,
			'lead' => $leadId,
			'conversation' => $conversationId,
			'source' => $sourceId,
			'email' => $email,
		];
	}

	private function service(
		?AiSalesAgentClient $ai = null
	): SalesMessageService {
		return new SalesMessageService(
			new SalesMessageRepository(),
			new SalesConversationRepository(),
			new SalesLeadRepository(),
			new SalesCompanyRepository(),
			new SalesContactRepository(),
			$ai
		);
	}

	public function testManualReplyWithoutAiProvider(): void
	{
		$seed = $this->seed();
		$result = $this->service()->createManualReplyDraft(
			(int)$seed['conversation'],
			(int)$seed['source'],
			'Re: Hola',
			"Gracias por su interés.\n\nSaludos"
		);
		$this->assertSame(
			'PENDING_APPROVAL',
			$result['status']
		);
		$this->assertSame(
			'MANUAL',
			$result['reply_generation_method']
		);
		$row = pg_fetch_assoc($this->query(
			'SELECT * FROM sales_messages
			 WHERE sales_message_id = $1',
			[$result['sales_message_id']]
		));
		$this->assertSame('USER', $row['sender_type']);
		$this->assertSame('f', $row['ai_generated']);
		$this->assertSame(
			(int)$seed['source'],
			(int)$row['source_inbound_message_id']
		);
		// Duplicate active draft is rejected.
		$this->expectException(
			\App\AiSales\DraftGenerationDefinitiveException::class
		);
		$this->service()->createManualReplyDraft(
			(int)$seed['conversation'],
			(int)$seed['source'],
			'Re: Hola',
			'Otro borrador'
		);
	}

	public function testTemplateReplyAllLanguages(): void
	{
		foreach (['es', 'en', 'sv'] as $language) {
			$this->setUp();
			$seed = $this->seed();
			$result = $this->service()
				->createTemplateReplyDraft(
					(int)$seed['conversation'],
					(int)$seed['source'],
					'product_information',
					$language,
					'catalog'
				);
			$this->assertSame(
				'TEMPLATE',
				$result['reply_generation_method']
			);
			$body = (string)$this->scalar(
				'SELECT message FROM sales_messages
				 WHERE sales_message_id = $1',
				[$result['sales_message_id']]
			);
			$this->assertStringNotContainsString(
				'{{',
				$body
			);
			$this->assertStringContainsString(
				'Ana',
				$body
			);
			$this->assertStringContainsString(
				'AllStockControl',
				$body
			);
		}
	}

	public function testNewDraftAfterDiscardKeepsHistory(): void
	{
		$seed = $this->seed();
		$first = $this->service()->createManualReplyDraft(
			(int)$seed['conversation'],
			(int)$seed['source'],
			'Re: Hola',
			'Primer borrador'
		);
		$repo = new SalesMessageRepository();
		$draft = $repo->findById(
			(int)$first['sales_message_id']
		);
		$this->assertTrue($repo->discardDraft(
			(int)$first['sales_message_id'],
			(string)$draft['updated_at']
		));
		$second = $this->service()->createManualReplyDraft(
			(int)$seed['conversation'],
			(int)$seed['source'],
			'Re: Hola',
			'Segundo borrador'
		);
		$this->assertNotSame(
			$first['sales_message_id'],
			$second['sales_message_id']
		);
		$this->assertSame(
			2,
			(int)$this->scalar(
				'SELECT COUNT(*) FROM sales_messages
				 WHERE source_inbound_message_id = $1',
				[$seed['source']]
			)
		);
		$this->assertSame(
			1,
			(int)$this->scalar(
				"SELECT COUNT(*) FROM sales_messages
				 WHERE source_inbound_message_id = $1
				   AND status <> 'DISCARDED'",
				[$seed['source']]
			)
		);
	}

	public function testHoldAndSuppressionBlockManualAndApprove(): void
	{
		$seed = $this->seed();
		$this->query(
			"INSERT INTO sales_communication_holds
				(email, reason, status)
			 VALUES ($1, 'OPT_OUT_PENDING_REVIEW', 'ACTIVE')",
			[$seed['email']]
		);
		try {
			$this->service()->createManualReplyDraft(
				(int)$seed['conversation'],
				(int)$seed['source'],
				'Re: Hola',
				'No debe crearse'
			);
			$this->fail('Hold must block manual reply');
		} catch (\Throwable $e) {
			$this->assertStringContainsString(
				'communication hold',
				$e->getMessage()
			);
		}
		// Draft created before a hold cannot be approved.
		$this->query(
			'DELETE FROM sales_communication_holds'
		);
		$draft = $this->service()->createManualReplyDraft(
			(int)$seed['conversation'],
			(int)$seed['source'],
			'Re: Hola',
			'Borrador válido'
		);
		$this->query(
			"INSERT INTO sales_contact_suppressions
				(email, reason)
			 VALUES ($1, 'OPT_OUT')",
			[$seed['email']]
		);
		$row = (new SalesMessageRepository())->findById(
			(int)$draft['sales_message_id']
		);
		$this->expectException(
			\App\AiSales\DraftGenerationDefinitiveException::class
		);
		$this->service()->approveMessage(
			(int)$draft['sales_message_id'],
			1,
			(string)$row['updated_at']
		);
	}

	public function testNonCommercialInboundRejected(): void
	{
		$seed = $this->seed();
		$this->query(
			"INSERT INTO sales_inbound_events
				(mailbox_key, folder, uidvalidity, uid,
				 processing_status, match_status,
				 classification, review_status,
				 conversation_id, sales_message_id)
			 VALUES ('mb', 'INBOX', 1, 1,
				 'PROCESSED', 'MATCHED', 'OPT_OUT',
				 'PENDING_REVIEW', $1, $2)",
			[$seed['conversation'], $seed['source']]
		);
		$this->expectException(
			\App\AiSales\DraftGenerationDefinitiveException::class
		);
		$this->service()->createManualReplyDraft(
			(int)$seed['conversation'],
			(int)$seed['source'],
			'Re: Hola',
			'No debe crearse'
		);
	}

	public function testAiTimeoutPreservesManualAndManualContinues(): void
	{
		$seed = $this->seed();
		$manual = $this->service()->createManualReplyDraft(
			(int)$seed['conversation'],
			(int)$seed['source'],
			'Re: Hola',
			'Contenido del operador'
		);
		$ai = $this->createMock(AiSalesAgentClient::class);
		$ai->expects($this->never())
			->method('generateReply');
		// Active manual draft is returned, never overwritten
		// or regenerated by the AI path.
		$result = $this->service($ai)->generateAiDraft(
			(int)$seed['conversation'],
			(int)$seed['source']
		);
		$this->assertSame(
			$manual['sales_message_id'],
			$result['sales_message_id']
		);
		$this->assertFalse($result['created']);
		$this->assertSame(
			'Contenido del operador',
			(string)$this->scalar(
				'SELECT message FROM sales_messages
				 WHERE sales_message_id = $1',
				[$manual['sales_message_id']]
			)
		);
	}

	public function testEditInvalidatesApprovalAndMarksManual(): void
	{
		$seed = $this->seed();
		$draft = $this->service()->createTemplateReplyDraft(
			(int)$seed['conversation'],
			(int)$seed['source'],
			'acknowledge_interest',
			'es'
		);
		$repo = new SalesMessageRepository();
		$row = $repo->findById(
			(int)$draft['sales_message_id']
		);
		$this->service()->approveMessage(
			(int)$draft['sales_message_id'],
			1,
			(string)$row['updated_at']
		);
		$row = $repo->findById(
			(int)$draft['sales_message_id']
		);
		$this->assertSame('APPROVED', $row['status']);
		$this->assertTrue($repo->editDraft(
			(int)$draft['sales_message_id'],
			'Texto editado por el operador',
			(string)$row['updated_at'],
			'Re: Hola'
		));
		$row = $repo->findById(
			(int)$draft['sales_message_id']
		);
		$this->assertSame(
			'PENDING_APPROVAL',
			$row['status']
		);
		$this->assertSame(
			'MANUAL',
			$row['reply_generation_method']
		);
		$this->assertSame('f', $row['approved']);
	}

	public function testNewerInboundMakesSourceStale(): void
	{
		$seed = $this->seed();
		$this->query(
			"INSERT INTO sales_messages
				(conversation_id, direction, sender_type,
				 subject, message, status, received_at)
			 VALUES ($1, 'INBOUND', 'CONTACT',
				 'Re: Hola', 'Otro mensaje',
				 'RECEIVED', NOW())",
			[$seed['conversation']]
		);
		$this->expectException(
			\App\AiSales\DraftGenerationDefinitiveException::class
		);
		$this->service()->createManualReplyDraft(
			(int)$seed['conversation'],
			(int)$seed['source'],
			'Re: Hola',
			'Obsoleto'
		);
	}

	private function insertEvent(
		array $seed,
		int $uid,
		string $classification,
		string $processing = 'PROCESSED',
		string $review = 'NOT_REQUIRED'
	): void {
		$this->query(
			"INSERT INTO sales_inbound_events
				(mailbox_key, folder, uidvalidity, uid,
				 processing_status, match_status,
				 classification, review_status,
				 conversation_id, sales_message_id)
			 VALUES ('mb', 'INBOX', 1, $1,
				 $2, 'MATCHED', $3, $4, $5, $6)",
			[
				$uid,
				$processing,
				$classification,
				$review,
				$seed['conversation'],
				$seed['source'],
			]
		);
	}

	public function testLegacyOptOutWithoutThreadingOrEventBlocked(): void
	{
		$seed = $this->seed();
		// Legacy row: no classification event and no
		// threading metadata; content alone must block.
		$this->query(
			"UPDATE sales_messages
			 SET message = 'No quiero recibir más '
				|| 'correos, quiero darme de baja.',
				 provider_message_id = NULL
			 WHERE sales_message_id = $1",
			[$seed['source']]
		);
		$this->expectException(
			\App\AiSales\DraftGenerationDefinitiveException::class
		);
		$this->expectExceptionMessage('OPT_OUT');
		$this->service()->createManualReplyDraft(
			(int)$seed['conversation'],
			(int)$seed['source'],
			'Re: Hola',
			'No debe crearse'
		);
	}

	public function testSnapshotPersistedAndDuplicateEventCannotOverride(): void
	{
		$seed = $this->seed();
		$this->insertEvent($seed, 1, 'COMMERCIAL_REPLY');
		// Later duplicate claiming opt-out + pending
		// review must not override the canonical event.
		$this->insertEvent(
			$seed,
			2,
			'OPT_OUT',
			'DUPLICATE',
			'PENDING_REVIEW'
		);
		$draft = $this->service()->createManualReplyDraft(
			(int)$seed['conversation'],
			(int)$seed['source'],
			'Re: Hola',
			'Borrador válido'
		);
		$row = pg_fetch_assoc($this->query(
			'SELECT reply_recipient_contact_id,
					reply_recipient_email
			 FROM sales_messages
			 WHERE sales_message_id = $1',
			[$draft['sales_message_id']]
		));
		$this->assertSame(
			(int)$seed['contact'],
			(int)$row['reply_recipient_contact_id']
		);
		$this->assertSame(
			$seed['email'],
			$row['reply_recipient_email']
		);
	}

	public function testCanonicalOptOutNotOverriddenByDuplicateCommercial(): void
	{
		$seed = $this->seed();
		$this->insertEvent($seed, 1, 'OPT_OUT');
		$this->insertEvent(
			$seed,
			2,
			'COMMERCIAL_REPLY',
			'DUPLICATE'
		);
		$this->expectException(
			\App\AiSales\DraftGenerationDefinitiveException::class
		);
		$this->service()->createManualReplyDraft(
			(int)$seed['conversation'],
			(int)$seed['source'],
			'Re: Hola',
			'No debe crearse'
		);
	}

	public function testMissingConversationContactBlockedDespiteLeadPrimary(): void
	{
		$seed = $this->seed();
		$this->query(
			'UPDATE sales_conversations
			 SET sales_contact_id = NULL
			 WHERE conversation_id = $1',
			[$seed['conversation']]
		);
		$this->expectException(
			\App\AiSales\DraftGenerationDefinitiveException::class
		);
		$this->expectExceptionMessage(
			'Sales contact not found for conversation.'
		);
		$this->service()->createManualReplyDraft(
			(int)$seed['conversation'],
			(int)$seed['source'],
			'Re: Hola',
			'No debe crearse'
		);
	}

	public function testEmailChangeAfterDraftAndApprovalBlocks(): void
	{
		$seed = $this->seed();
		$draft = $this->service()->createManualReplyDraft(
			(int)$seed['conversation'],
			(int)$seed['source'],
			'Re: Hola',
			'Borrador válido'
		);
		$repo = new SalesMessageRepository();
		$row = $repo->findById(
			(int)$draft['sales_message_id']
		);
		$this->query(
			"UPDATE sales_contacts
			 SET email = 'changed@example.com'
			 WHERE sales_contact_id = $1",
			[$seed['contact']]
		);
		try {
			$this->service()->approveMessage(
				(int)$draft['sales_message_id'],
				1,
				(string)$row['updated_at']
			);
			$this->fail('Approve must block after change');
		} catch (\Throwable $e) {
			$this->assertStringContainsString(
				'recipient changed',
				$e->getMessage()
			);
		}
		// Restore, approve, then change again: the final
		// send claim must refuse the redirected draft.
		$this->query(
			'UPDATE sales_contacts SET email = $1
			 WHERE sales_contact_id = $2',
			[$seed['email'], $seed['contact']]
		);
		$this->service()->approveMessage(
			(int)$draft['sales_message_id'],
			1,
			(string)$row['updated_at']
		);
		$row = $repo->findById(
			(int)$draft['sales_message_id']
		);
		$this->query(
			"UPDATE sales_contacts
			 SET email = 'changed@example.com'
			 WHERE sales_contact_id = $1",
			[$seed['contact']]
		);
		$this->assertFalse($repo->claimForSend(
			(int)$draft['sales_message_id'],
			'token-change',
			(string)$row['updated_at'],
			null,
			null,
			null,
			null,
			(string)$seed['email']
		));
	}

	public function testClaimExactRecipientValidation(): void
	{
		$seed = $this->seed();
		$draft = $this->service()->createManualReplyDraft(
			(int)$seed['conversation'],
			(int)$seed['source'],
			'Re: Hola',
			'Borrador válido'
		);
		$repo = new SalesMessageRepository();
		$row = $repo->findById(
			(int)$draft['sales_message_id']
		);
		$this->service()->approveMessage(
			(int)$draft['sales_message_id'],
			1,
			(string)$row['updated_at']
		);
		$row = $repo->findById(
			(int)$draft['sales_message_id']
		);
		// Caller-supplied different recipient: refused.
		$this->assertFalse($repo->claimForSend(
			(int)$draft['sales_message_id'],
			'token-mismatch',
			(string)$row['updated_at'],
			null,
			null,
			null,
			null,
			'other@example.com'
		));
		// Unknown message lookup: fail closed.
		$this->assertFalse($repo->claimForSend(
			999999,
			'token-missing',
			(string)$row['updated_at']
		));
		// Omitted recipient uses the persisted snapshot.
		$this->assertTrue($repo->claimForSend(
			(int)$draft['sales_message_id'],
			'token-ok',
			(string)$row['updated_at']
		));
		$repo->releaseSendLock(
			(int)$draft['sales_message_id']
		);
	}

	public function testLegacyDraftWithoutSnapshotBlockedEverywhere(): void
	{
		$seed = $this->seed();
		$draftId = (int)$this->scalar(
			"INSERT INTO sales_messages
				(conversation_id, direction, sender_type,
				 subject, message, status,
				 source_inbound_message_id,
				 reply_generation_method)
			 VALUES ($1, 'OUTBOUND', 'USER', 'Re: Hola',
				 'Borrador legacy', 'PENDING_APPROVAL',
				 $2, 'MANUAL')
			 RETURNING sales_message_id",
			[$seed['conversation'], $seed['source']]
		);
		$repo = new SalesMessageRepository();
		$this->assertNull(
			$repo->recipientEmailForMessage($draftId)
		);
		$row = $repo->findById($draftId);
		try {
			$this->service()->approveMessage(
				$draftId,
				1,
				(string)$row['updated_at']
			);
			$this->fail('Legacy draft must not approve');
		} catch (\Throwable $e) {
			$this->assertStringContainsString(
				'no exact recipient snapshot',
				$e->getMessage()
			);
		}
		$this->assertFalse($repo->claimForSend(
			$draftId,
			'token-legacy',
			(string)$row['updated_at'],
			null,
			null,
			null,
			null,
			(string)$seed['email']
		));
	}

	public function testClassificationChangeAfterDraftBlocksApproveAndClaim(): void
	{
		$seed = $this->seed();
		$this->insertEvent($seed, 1, 'COMMERCIAL_REPLY');
		$draft = $this->service()->createManualReplyDraft(
			(int)$seed['conversation'],
			(int)$seed['source'],
			'Re: Hola',
			'Borrador válido'
		);
		$repo = new SalesMessageRepository();
		$row = $repo->findById(
			(int)$draft['sales_message_id']
		);
		$this->query(
			"UPDATE sales_inbound_events
			 SET classification = 'OPT_OUT'
			 WHERE sales_message_id = $1",
			[$seed['source']]
		);
		try {
			$this->service()->approveMessage(
				(int)$draft['sales_message_id'],
				1,
				(string)$row['updated_at']
			);
			$this->fail('Approve must block');
		} catch (\Throwable $e) {
			$this->assertStringContainsString(
				'OPT_OUT',
				$e->getMessage()
			);
		}
		$this->assertFalse($repo->claimForSend(
			(int)$draft['sales_message_id'],
			'token-class',
			(string)$row['updated_at'],
			null,
			null,
			null,
			null,
			(string)$seed['email']
		));
	}

	public function testManualDuringSlowAiWinsAndDiscardedNotRecreated(): void
	{
		$seed = $this->seed();
		$service = $this->service();
		$manualId = null;
		$ai = $this->createMock(AiSalesAgentClient::class);
		$ai->method('generateReply')
			->willReturnCallback(
				function () use (
					$service,
					$seed,
					&$manualId
				): array {
					// Operator creates a manual draft
					// while the provider call runs.
					$manual = $service
						->createManualReplyDraft(
							(int)$seed['conversation'],
							(int)$seed['source'],
							'Re: Hola',
							'Manual concurrente'
						);
					$manualId = (int)$manual
						['sales_message_id'];
					return [
						'subject' => 'Re: Hola',
						'message' => 'Respuesta IA',
						'model' => 'test-model',
					];
				}
			);
		$result = $this->service($ai)->generateAiDraft(
			(int)$seed['conversation'],
			(int)$seed['source']
		);
		$this->assertSame($manualId, $result['sales_message_id']);
		$this->assertFalse($result['created']);
		$this->assertSame(
			'Manual concurrente',
			(string)$this->scalar(
				'SELECT message FROM sales_messages
				 WHERE sales_message_id = $1',
				[$manualId]
			)
		);
		$this->assertSame(
			1,
			(int)$this->scalar(
				'SELECT COUNT(*) FROM sales_messages
				 WHERE source_inbound_message_id = $1
				   AND status <> \'DISCARDED\'',
				[$seed['source']]
			)
		);

		// Created and discarded during AI: the stale AI
		// job must not recreate operator-discarded work.
		$this->setUp();
		$seed = $this->seed();
		$service = $this->service();
		$repo = new SalesMessageRepository();
		$ai = $this->createMock(AiSalesAgentClient::class);
		$ai->method('generateReply')
			->willReturnCallback(
				function () use (
					$service,
					$seed,
					$repo
				): array {
					$manual = $service
						->createManualReplyDraft(
							(int)$seed['conversation'],
							(int)$seed['source'],
							'Re: Hola',
							'Manual descartado'
						);
					$row = $repo->findById(
						(int)$manual['sales_message_id']
					);
					$repo->discardDraft(
						(int)$manual['sales_message_id'],
						(string)$row['updated_at']
					);
					return [
						'subject' => 'Re: Hola',
						'message' => 'Respuesta IA',
						'model' => 'test-model',
					];
				}
			);
		try {
			$this->service($ai)->generateAiDraft(
				(int)$seed['conversation'],
				(int)$seed['source']
			);
			$this->fail('Discarded must not be recreated');
		} catch (\Throwable $e) {
			$this->assertStringContainsString(
				'draft_discarded',
				$e->getMessage()
			);
		}
		$this->assertSame(
			0,
			(int)$this->scalar(
				'SELECT COUNT(*) FROM sales_messages
				 WHERE source_inbound_message_id = $1
				   AND status <> \'DISCARDED\'',
				[$seed['source']]
			)
		);
	}

	public function testClosedAndDoNotContactBlockClaim(): void
	{
		$seed = $this->seed();
		$draft = $this->service()->createManualReplyDraft(
			(int)$seed['conversation'],
			(int)$seed['source'],
			'Re: Hola',
			'Borrador válido'
		);
		$repo = new SalesMessageRepository();
		$row = $repo->findById(
			(int)$draft['sales_message_id']
		);
		$this->service()->approveMessage(
			(int)$draft['sales_message_id'],
			1,
			(string)$row['updated_at']
		);
		$row = $repo->findById(
			(int)$draft['sales_message_id']
		);
		$this->query(
			"UPDATE sales_conversations
			 SET status = 'CLOSED'
			 WHERE conversation_id = $1",
			[$seed['conversation']]
		);
		$this->assertFalse($repo->claimForSend(
			(int)$draft['sales_message_id'],
			'token-closed',
			(string)$row['updated_at'],
			null,
			null,
			null,
			null,
			(string)$seed['email']
		));
		$this->query(
			"UPDATE sales_conversations
			 SET status = 'OPEN'
			 WHERE conversation_id = $1",
			[$seed['conversation']]
		);
		$this->query(
			'UPDATE sales_contacts
			 SET do_not_contact = TRUE
			 WHERE sales_contact_id = $1',
			[$seed['contact']]
		);
		$this->assertFalse($repo->claimForSend(
			(int)$draft['sales_message_id'],
			'token-dnc',
			(string)$row['updated_at'],
			null,
			null,
			null,
			null,
			(string)$seed['email']
		));
	}

	public function testDirectClaimLegacyOptOutBlocked(): void
	{
		$seed = $this->seed();
		$this->query(
			"UPDATE sales_messages
			 SET message = 'Please unsubscribe me.'
			 WHERE sales_message_id = $1",
			[$seed['source']]
		);
		$draftId = (int)$this->scalar(
			"INSERT INTO sales_messages
				(conversation_id, direction, sender_type,
				 subject, message, status, approved,
				 source_inbound_message_id,
				 reply_generation_method,
				 reply_recipient_contact_id,
				 reply_recipient_email)
			 VALUES ($1, 'OUTBOUND', 'USER', 'Re: Hola',
				 'Borrador', 'APPROVED', TRUE, $2,
				 'MANUAL', $3, $4)
			 RETURNING sales_message_id",
			[
				$seed['conversation'],
				$seed['source'],
				$seed['contact'],
				$seed['email'],
			]
		);
		$repo = new SalesMessageRepository();
		$row = $repo->findById($draftId);
		$this->assertFalse($repo->claimForSend(
			$draftId,
			'token-legacy-optout',
			(string)$row['updated_at'],
			null,
			null,
			null,
			null,
			(string)$seed['email']
		));
	}

	public function testMigration010Shape(): void
	{
		$sql = file_get_contents(
			dirname(__DIR__, 3)
			. '/.conf/postgresql/migrations/'
			. '010_ai_sales_manual_replies.sql'
		);
		$this->assertNotFalse($sql);
		$this->assertStringContainsString(
			'reply_generation_method',
			$sql
		);
		$this->assertStringContainsString(
			'reply_recipient_contact_id',
			$sql
		);
		$this->assertStringContainsString(
			'reply_recipient_email',
			$sql
		);
		$this->assertStringContainsString(
			"status <> 'DISCARDED'",
			$sql
		);
		$this->assertStringNotContainsString(
			'DROP TABLE',
			$sql
		);
	}
}
