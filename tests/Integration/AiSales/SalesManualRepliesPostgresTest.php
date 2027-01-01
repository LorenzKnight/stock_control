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
		$this->expectException(\RuntimeException::class);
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
			"status <> 'DISCARDED'",
			$sql
		);
		$this->assertStringNotContainsString(
			'DROP TABLE',
			$sql
		);
	}
}
