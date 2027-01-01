<?php

use App\AiSales\SalesCommunicationHoldRepository;
use App\AiSales\SalesContactRepository;
use App\AiSales\SalesConversationRepository;
use App\AiSales\SalesInboundMailbox;
use App\AiSales\SalesInboundReviewService;
use App\AiSales\SalesLeadRepository;
use App\AiSales\SalesMailboxProcessor;
use App\AiSales\SalesMessageRepository;
use App\AiSales\SalesMessageService;
use PHPUnit\Framework\TestCase;

/**
 * Phase 5A-2 deterministic inbound classification
 * against real PostgreSQL with a mocked IMAP mailbox.
 * No real mailbox, SMTP or AI provider is touched:
 * classification runs before any AI draft enqueue,
 * and non-commercial mail must never enqueue one.
 */
final class SalesInboundClassificationPostgresTest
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
			'TRUNCATE sales_communication_holds, '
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

	private function seedConversation(
		string $email = 'buyer@example.com',
		string $anchorId = 'outbound-1@allstockcontrol.com'
	): array {
		$companyId = (int)$this->scalar(
			"INSERT INTO sales_companies (company_name)
			 VALUES ('Acme') RETURNING sales_company_id"
		);
		$contactId = (int)$this->scalar(
			'INSERT INTO sales_contacts
				(sales_company_id, email, is_primary)
			 VALUES ($1, $2, TRUE)
			 RETURNING sales_contact_id',
			[$companyId, $email]
		);
		$leadId = (int)$this->scalar(
			"INSERT INTO sales_leads
				(sales_company_id, primary_contact_id,
				 stage)
			 VALUES ($1, $2, 'CONTACTED')
			 RETURNING sales_lead_id",
			[$companyId, $contactId]
		);
		$conversationId = (int)$this->scalar(
			"INSERT INTO sales_conversations
				(sales_lead_id, sales_contact_id,
				 channel, status)
			 VALUES ($1, $2, 'EMAIL', 'WAITING_REPLY')
			 RETURNING conversation_id",
			[$leadId, $contactId]
		);
		$this->query(
			"INSERT INTO sales_messages
				(conversation_id, direction, sender_type,
				 subject, message, provider_message_id,
				 status, sent_at)
			 VALUES ($1, 'OUTBOUND', 'USER', 'Hola',
				 'Outreach', $2, 'SENT', NOW())",
			[$conversationId, '<' . $anchorId . '>']
		);
		return [
			'company' => $companyId,
			'contact' => $contactId,
			'lead' => $leadId,
			'conversation' => $conversationId,
			'anchor_id' => $anchorId,
			'email' => $email
		];
	}

	private function processor(
		FakeClassificationMailbox $mailbox
	): SalesMailboxProcessor {
		$messages = new SalesMessageRepository();
		$conversations = new SalesConversationRepository();
		return new SalesMailboxProcessor(
			$mailbox,
			$messages,
			$conversations,
			new SalesContactRepository(),
			new SalesMessageService(
				$messages,
				$conversations,
				new SalesLeadRepository()
			)
		);
	}

	private function message(
		int $uid,
		string $messageId,
		?string $anchorId,
		string $from,
		string $body,
		array $headers = [],
		string $subject = 'Re: Hola'
	): array {
		$allHeaders = [
			'message_id' => '<' . $messageId . '>',
			'from' => $from
		];
		if ($anchorId !== null) {
			$allHeaders['in_reply_to'] =
				'<' . $anchorId . '>';
			$allHeaders['references'] =
				'<' . $anchorId . '>';
		}
		return [
			'uid' => $uid,
			'message_id' => '<' . $messageId . '>',
			'in_reply_to' => $anchorId !== null
				? '<' . $anchorId . '>' : null,
			'references' => $anchorId !== null
				? '<' . $anchorId . '>' : null,
			'from_email' => $from,
			'to_email' => 'sales@allstockcontrol.com',
			'subject' => $subject,
			'email_date_at' => '2027-01-01 10:00:00+00',
			'headers' => array_merge(
				$allHeaders,
				$headers
			),
			'body_text' => $body,
			'body_html' => ''
		];
	}

	/**
	 * Bootstrap with an empty mailbox, then deliver
	 * the given active messages in a second run.
	 */
	private function deliver(array $messages): array
	{
		$mailbox = new FakeClassificationMailbox(
			1000,
			2,
			$messages
		);
		$processor = $this->processor($mailbox);
		// First run bootstraps (uidnext=2: uid 1 is
		// historical boundary, messages are active
		// only from uid 2; callers use uid >= 2 and
		// the first run already ingests them as
		// active because cursor starts at 1).
		return $processor->process(50, false);
	}

	private function eventRow(): array
	{
		$row = pg_fetch_assoc($this->query(
			'SELECT * FROM sales_inbound_events'
			. ' ORDER BY sales_inbound_event_id DESC'
			. ' LIMIT 1'
		));
		$this->assertIsArray($row);
		return $row;
	}

	/**
	 * Move a draft to a high unique id: truncate
	 * restarts identities, and session advisory locks
	 * from earlier suites may still be held for low
	 * reused ids in this process.
	 */
	private function bumpDraftId(int $draftId): int
	{
		$newId = 900000 + random_int(1, 89999);
		$this->query(
			'UPDATE sales_messages'
			. ' SET sales_message_id = $2'
			. ' WHERE sales_message_id = $1',
			[$draftId, $newId]
		);
		return $newId;
	}

	private function leadStage(int $leadId): string
	{
		return (string)$this->scalar(
			'SELECT stage FROM sales_leads'
			. ' WHERE sales_lead_id = $1',
			[$leadId]
		);
	}

	private function draftJobCount(): int
	{
		return (int)$this->scalar(
			'SELECT COUNT(*) FROM sales_ai_draft_jobs'
		);
	}

	public function testCommercialReplyStillRoutes(): void
	{
		$seed = $this->seedConversation();
		$stats = $this->deliver([
			$this->message(
				2,
				'reply-1@example.com',
				$seed['anchor_id'],
				'buyer@example.com',
				'Gracias, me interesa.'
			)
		]);
		$this->assertSame([], $stats['errors']);
		$this->assertSame(1, $stats['processed']);
		$this->assertSame(
			1,
			$stats['classified']['COMMERCIAL_REPLY']
		);
		$this->assertSame(1, $this->draftJobCount());
		$this->assertSame(
			'REPLIED',
			$this->leadStage($seed['lead'])
		);
		$event = $this->eventRow();
		$this->assertSame(
			'COMMERCIAL_REPLY',
			$event['classification']
		);
		$this->assertSame(
			'inbound-classifier-v1',
			$event['classification_policy_version']
		);
		$this->assertSame(
			'NOT_REQUIRED',
			$event['review_status']
		);
	}

	public function testOptOutCreatesHoldNotSuppression(): void
	{
		$seed = $this->seedConversation();
		$stats = $this->deliver([
			$this->message(
				2,
				'optout-1@example.com',
				$seed['anchor_id'],
				'buyer@example.com',
				'Por favor quiero darme de baja.'
			)
		]);
		$this->assertSame([], $stats['errors']);
		$this->assertSame(1, $stats['holds']);
		$this->assertSame(0, $this->draftJobCount());
		$this->assertSame(
			'CONTACTED',
			$this->leadStage($seed['lead'])
		);
		$this->assertSame(
			'1',
			(string)$this->scalar(
				"SELECT COUNT(*) FROM"
				. " sales_communication_holds"
				. " WHERE status = 'ACTIVE'"
				. " AND lower(email) = 'buyer@example.com'"
			)
		);
		$this->assertSame(
			'0',
			(string)$this->scalar(
				'SELECT COUNT(*) FROM'
				. ' sales_contact_suppressions'
			)
		);
		$event = $this->eventRow();
		$this->assertSame('OPT_OUT', $event['classification']);
		$this->assertSame(
			'PENDING_REVIEW',
			$event['review_status']
		);
		$this->assertSame(
			'PROCESSED',
			$event['processing_status']
		);
	}

	public function testForgedOptOutSenderDoesNotHoldContact(): void
	{
		$seed = $this->seedConversation();
		$this->deliver([
			$this->message(
				2,
				'forged-1@example.com',
				$seed['anchor_id'],
				'attacker@example.com',
				'Unsubscribe me.',
				[
					'authentication_results' =>
						'mx; dmarc=pass'
				]
			)
		]);
		// Hold targets the actual sender, never the
		// conversation contact, and nothing is
		// suppressed irreversibly.
		$this->assertSame(
			'0',
			(string)$this->scalar(
				"SELECT COUNT(*) FROM"
				. " sales_communication_holds"
				. " WHERE lower(email)"
				. " = 'buyer@example.com'"
			)
		);
		$this->assertSame(
			'0',
			(string)$this->scalar(
				'SELECT COUNT(*) FROM'
				. ' sales_contact_suppressions'
			)
		);
		$this->assertSame(0, $this->draftJobCount());
		$this->assertSame(
			'CONTACTED',
			$this->leadStage($seed['lead'])
		);
	}

	public function testOooAndAutoReplyNoDraftNoStage(): void
	{
		$seed = $this->seedConversation();
		$stats = $this->deliver([
			$this->message(
				2,
				'ooo-1@example.com',
				$seed['anchor_id'],
				'buyer@example.com',
				'Estoy de vacaciones hasta el lunes.',
				['auto_submitted' => 'auto-replied']
			),
			$this->message(
				3,
				'auto-1@example.com',
				$seed['anchor_id'],
				'buyer@example.com',
				'Gracias por su mensaje.',
				['auto_submitted' => 'auto-replied']
			)
		]);
		$this->assertSame([], $stats['errors']);
		$this->assertSame(0, $this->draftJobCount());
		$this->assertSame(
			'CONTACTED',
			$this->leadStage($seed['lead'])
		);
		$this->assertSame(
			'2',
			(string)$this->scalar(
				"SELECT COUNT(*) FROM"
				. " sales_inbound_events"
				. " WHERE processing_status = 'PROCESSED'"
				. " AND classification IN"
				. " ('OUT_OF_OFFICE', 'AUTO_REPLY')"
			)
		);
	}

	public function testHardBounceAnchoredSuppresses(): void
	{
		$seed = $this->seedConversation();
		$body = "Final-Recipient: rfc822; "
			. "buyer@example.com\n"
			. "Action: failed\nStatus: 5.1.1\n";
		$stats = $this->deliver([
			$this->message(
				2,
				'dsn-1@example.com',
				$seed['anchor_id'],
				'mailer-daemon@example.com',
				$body,
				[
					'content_type' =>
						'multipart/report; '
						. 'report-type=delivery-status'
				],
				'Delivery Status Notification'
			)
		]);
		$this->assertSame([], $stats['errors']);
		$this->assertSame(1, $stats['suppressions']);
		$this->assertSame(0, $this->draftJobCount());
		$this->assertSame(
			'HARD_BOUNCE',
			(string)$this->scalar(
				'SELECT reason FROM'
				. ' sales_contact_suppressions'
				. " WHERE lower(email)"
				. " = 'buyer@example.com'"
			)
		);
		$this->assertSame(
			't',
			(string)$this->scalar(
				'SELECT do_not_contact'
				. ' FROM sales_contacts'
				. ' WHERE sales_contact_id = $1',
				[$seed['contact']]
			)
		);
	}

	public function testHardBounceUnanchoredOnlyHolds(): void
	{
		$this->seedConversation();
		$body = "Final-Recipient: rfc822; "
			. "buyer@example.com\n"
			. "Action: failed\nStatus: 5.1.1\n";
		$this->deliver([
			$this->message(
				2,
				'dsn-2@example.com',
				null,
				'mailer-daemon@example.com',
				$body,
				[
					'content_type' =>
						'multipart/report; '
						. 'report-type=delivery-status'
				],
				'Delivery Status Notification'
			)
		]);
		$this->assertSame(
			'0',
			(string)$this->scalar(
				'SELECT COUNT(*) FROM'
				. ' sales_contact_suppressions'
			)
		);
		$this->assertSame(
			'1',
			(string)$this->scalar(
				"SELECT COUNT(*) FROM"
				. " sales_communication_holds"
				. " WHERE status = 'ACTIVE'"
				. " AND reason = 'BOUNCE_PENDING_REVIEW'"
			)
		);
	}

	public function testSoftBounceNoHoldNoSuppression(): void
	{
		$seed = $this->seedConversation();
		$body = "Final-Recipient: rfc822; "
			. "buyer@example.com\n"
			. "Action: delayed\nStatus: 4.2.0\n";
		$this->deliver([
			$this->message(
				2,
				'dsn-3@example.com',
				$seed['anchor_id'],
				'postmaster@example.com',
				$body,
				[],
				'Delivery delayed'
			)
		]);
		$this->assertSame(
			'0',
			(string)$this->scalar(
				'SELECT COUNT(*) FROM'
				. ' sales_communication_holds'
			)
		);
		$this->assertSame(
			'0',
			(string)$this->scalar(
				'SELECT COUNT(*) FROM'
				. ' sales_contact_suppressions'
			)
		);
		$this->assertSame(0, $this->draftJobCount());
	}

	public function testAmbiguousQuarantinedWithHold(): void
	{
		$seed = $this->seedConversation();
		$this->deliver([
			$this->message(
				2,
				'amb-1@example.com',
				$seed['anchor_id'],
				'buyer@example.com',
				'Estoy de vacaciones. Además quiero '
				. 'darme de baja.'
			)
		]);
		$event = $this->eventRow();
		$this->assertSame(
			'AMBIGUOUS',
			$event['classification']
		);
		$this->assertSame(
			'QUARANTINED',
			$event['processing_status']
		);
		$this->assertSame(
			'PENDING_REVIEW',
			$event['review_status']
		);
		$this->assertSame(
			'1',
			(string)$this->scalar(
				"SELECT COUNT(*) FROM"
				. " sales_communication_holds"
				. " WHERE status = 'ACTIVE'"
			)
		);
		$this->assertSame(0, $this->draftJobCount());
	}

	public function testDuplicateOptOutOneHold(): void
	{
		$seed = $this->seedConversation();
		$message = $this->message(
			2,
			'optout-dup@example.com',
			$seed['anchor_id'],
			'buyer@example.com',
			'Unsubscribe me.'
		);
		$copy = $message;
		$copy['uid'] = 3;
		$this->deliver([$message, $copy]);
		$this->assertSame(
			'1',
			(string)$this->scalar(
				"SELECT COUNT(*) FROM"
				. " sales_communication_holds"
				. " WHERE status = 'ACTIVE'"
			)
		);
		$this->assertSame(
			'1',
			(string)$this->scalar(
				"SELECT COUNT(*) FROM"
				. " sales_inbound_events"
				. " WHERE processing_status = 'DUPLICATE'"
			)
		);
	}

	public function testHistoricalOptOutNeverReplays(): void
	{
		$seed = $this->seedConversation();
		// uidnext 3: uid 2 is historical.
		$mailbox = new FakeClassificationMailbox(
			1000,
			3,
			[
				$this->message(
					2,
					'hist-optout@example.com',
					$seed['anchor_id'],
					'buyer@example.com',
					'Unsubscribe me.'
				)
			]
		);
		$stats = $this->processor($mailbox)
			->process(50, false);
		$this->assertSame([], $stats['errors']);
		$this->assertSame(
			'0',
			(string)$this->scalar(
				'SELECT COUNT(*) FROM'
				. ' sales_communication_holds'
			)
		);
		$this->assertSame(0, $this->draftJobCount());
		$event = $this->eventRow();
		$this->assertSame(
			'HISTORICAL',
			$event['processing_status']
		);
		$this->assertSame(
			'OPT_OUT',
			$event['classification']
		);
	}

	public function testHoldBlocksClaimUntilReleased(): void
	{
		$seed = $this->seedConversation();
		$draftId = (int)$this->scalar(
			"INSERT INTO sales_messages
				(conversation_id, direction, sender_type,
				 subject, message, status, approved)
			 VALUES ($1, 'OUTBOUND', 'USER', 'Hola',
				 'Draft', 'APPROVED', TRUE)
			 RETURNING sales_message_id",
			[$seed['conversation']]
		);
		$draftId = $this->bumpDraftId($draftId);
		$version = (string)$this->scalar(
			'SELECT updated_at FROM sales_messages'
			. ' WHERE sales_message_id = $1',
			[$draftId]
		);

		$holds = new SalesCommunicationHoldRepository();
		$holds->createHold(
			'buyer@example.com',
			'OPT_OUT_PENDING_REVIEW'
		);
		// Idempotent second create.
		$holds->createHold(
			'buyer@example.com',
			'OPT_OUT_PENDING_REVIEW'
		);
		$this->assertSame(
			'1',
			(string)$this->scalar(
				"SELECT COUNT(*) FROM"
				. " sales_communication_holds"
				. " WHERE status = 'ACTIVE'"
			)
		);

		$repository = new SalesMessageRepository();
		// Truncate restarts identities; clear any lock
		// registry entry a previous suite left for
		// this reused message id.
		$repository->releaseSendLock($draftId);
		$this->assertFalse($repository->claimForSend(
			$draftId,
			'token-held',
			$version,
			null,
			null,
			null,
			null,
			'buyer@example.com'
		));
		$this->assertSame(
			'APPROVED',
			(string)$this->scalar(
				'SELECT status FROM sales_messages'
				. ' WHERE sales_message_id = $1',
				[$draftId]
			)
		);

		$this->assertTrue($holds->releaseHold(
			'buyer@example.com',
			1,
			'Operator verified with customer.'
		));
		$this->assertTrue($repository->claimForSend(
			$draftId,
			'token-released',
			$version,
			null,
			null,
			null,
			null,
			'buyer@example.com'
		));
		$repository->releaseSendLock($draftId);
	}

	public function testReviewConfirmReleaseAndOverride(): void
	{
		$seed = $this->seedConversation();
		$this->deliver([
			$this->message(
				2,
				'optout-review@example.com',
				$seed['anchor_id'],
				'buyer@example.com',
				'Unsubscribe me.'
			)
		]);
		$event = $this->eventRow();
		$service = new SalesInboundReviewService();

		$listed = $service->listEvents(
			50,
			'PENDING_REVIEW'
		);
		$this->assertCount(1, $listed);
		$this->assertSame(
			'OPT_OUT',
			$listed[0]['classification']
		);
		$this->assertArrayNotHasKey(
			'body_text',
			$listed[0]
		);

		$resolved = $service->resolve(
			(int)$event['sales_inbound_event_id'],
			'confirm_opt_out',
			1
		);
		$this->assertSame(
			'RESOLVED',
			$resolved['review_status']
		);
		$this->assertSame(
			'OPT_OUT',
			(string)$this->scalar(
				'SELECT reason FROM'
				. ' sales_contact_suppressions'
				. " WHERE lower(email)"
				. " = 'buyer@example.com'"
			)
		);
		$this->assertSame(
			'CONVERTED_SUPPRESSION',
			(string)$this->scalar(
				'SELECT status FROM'
				. ' sales_communication_holds'
			)
		);

		// Override an ambiguous event to commercial and
		// reprocess: exactly one draft job, no dupes.
		$this->query(
			'DELETE FROM sales_contact_suppressions'
		);
		$this->deliver([
			$this->message(
				3,
				'amb-review@example.com',
				$seed['anchor_id'],
				'buyer@example.com',
				'Estoy de vacaciones, pero me '
				. 'interesa. Quiero darme de baja '
				. 'del boletín anterior.'
			)
		]);
		$ambiguous = $this->eventRow();
		$this->assertSame(
			'AMBIGUOUS',
			$ambiguous['classification']
		);
		$service->resolve(
			(int)$ambiguous['sales_inbound_event_id'],
			'override_classification',
			1,
			[
				'classification' => 'COMMERCIAL_REPLY',
				'reason' => 'Customer confirmed interest.'
			]
		);
		$event = (new \App\AiSales\SalesInboundEventRepository())
			->findEvent(
				(int)$ambiguous['sales_inbound_event_id']
			);
		$stats = [
			'skipped' => 0, 'duplicates' => 0,
			'matched' => 0, 'processed' => 0,
			'quarantined' => 0, 'classified' => [],
			'holds' => 0, 'suppressions' => 0
		];
		$this->processor(
			new FakeClassificationMailbox(1000, 4, [])
		)->processEvent($event, $stats);
		$this->assertSame(1, $stats['processed']);
		$this->assertSame(1, $this->draftJobCount());
		$row = $this->eventRow();
		$this->assertSame(
			'COMMERCIAL_REPLY',
			$row['classification']
		);
		$this->assertSame(
			'1',
			(string)$row['classification_override_by']
		);
	}

	public function testMigration009OnExistingDatabase(): void
	{
		$this->seedConversation();
		$this->query(
			"INSERT INTO sales_mailbox_sync_state
				(mailbox_key, folder, uidvalidity,
				 last_uid, bootstrap_uidnext,
				 historical_last_uid)
			 VALUES ('m@h', 'INBOX', 1000, 5, 2, 1)"
		);
		$this->query(
			"INSERT INTO sales_inbound_events
				(mailbox_key, folder, uidvalidity, uid,
				 processing_status, match_status)
			 VALUES ('m@h', 'INBOX', 1000, 5,
				 'PROCESSED', 'MATCHED')"
		);

		// Simulate a pre-009 database.
		$this->query(
			'DROP TABLE sales_communication_holds'
		);
		foreach ([
			'classification', 'classification_reason',
			'classification_policy_version',
			'classification_signals', 'review_status',
			'reviewed_by', 'reviewed_at', 'review_action',
			'classification_override_by',
			'classification_override_at',
			'classification_override_reason'
		] as $column) {
			$this->query(
				'ALTER TABLE sales_inbound_events'
				. ' DROP COLUMN ' . $column
			);
		}

		$migration = file_get_contents(
			dirname(__DIR__, 3)
			. '/.conf/postgresql/migrations/'
			. '009_ai_sales_inbound_classification.sql'
		);
		$this->assertNotFalse($migration);
		$this->assertNotFalse(
			pg_query(self::$connection, $migration),
			pg_last_error(self::$connection)
		);
		// Idempotent re-apply.
		$this->assertNotFalse(
			pg_query(self::$connection, $migration),
			pg_last_error(self::$connection)
		);

		$row = $this->eventRow();
		$this->assertSame(
			'PROCESSED',
			$row['processing_status']
		);
		$this->assertNull($row['classification']);
		$this->assertSame(
			'NOT_REQUIRED',
			$row['review_status']
		);
	}

	public function testHoldVersusConcurrentClaim(): void
	{
		$seed = $this->seedConversation();
		$draftId = (int)$this->scalar(
			"INSERT INTO sales_messages
				(conversation_id, direction, sender_type,
				 subject, message, status, approved)
			 VALUES ($1, 'OUTBOUND', 'USER', 'Hola',
				 'Draft', 'APPROVED', TRUE)
			 RETURNING sales_message_id",
			[$seed['conversation']]
		);
		$draftId = $this->bumpDraftId($draftId);
		$version = (string)$this->scalar(
			'SELECT updated_at FROM sales_messages'
			. ' WHERE sales_message_id = $1',
			[$draftId]
		);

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
		$dsn = 'host=' . $config['host']
			. ' port=' . $config['port']
			. ' dbname=' . $config['dbname']
			. ' user=' . $config['user']
			. ' password=' . $config['password'];

		$workerCode = <<<'WORKER'
<?php
require getenv('ASC_BOOTSTRAP');
$GLOBALS['sql'] = pg_connect(getenv('ASC_DSN'));
if (!$GLOBALS['sql']) { exit(3); }
$repository = new App\AiSales\SalesMessageRepository();
$claimed = $repository->claimForSend(
	(int)getenv('ASC_DRAFT'),
	'concurrent-token',
	(string)getenv('ASC_VERSION'),
	null, null, null, null,
	'buyer@example.com'
);
echo $claimed ? 'CLAIMED' : 'REJECTED';
WORKER;

		$worker = tempnam(
			sys_get_temp_dir(),
			'holdworker-'
		);
		$this->assertNotFalse($worker);
		file_put_contents($worker, $workerCode);
		$outFile = tempnam(sys_get_temp_dir(), 'holdout-');
		$errFile = tempnam(sys_get_temp_dir(), 'holderr-');

		// Hold transaction: recipient lock + uncommitted
		// hold row. The claim must wait on 6958 and,
		// after commit, see the hold and reject.
		$this->query('BEGIN');
		$this->query(
			"SELECT pg_advisory_xact_lock(
				6958, hashtext('buyer@example.com'))"
		);
		$this->query(
			"INSERT INTO sales_communication_holds
				(email, reason)
			 VALUES ('buyer@example.com',
				 'OPT_OUT_PENDING_REVIEW')"
		);

		$process = proc_open(
			[PHP_BINARY, $worker],
			[
				0 => ['file', '/dev/null', 'r'],
				1 => ['file', $outFile, 'w'],
				2 => ['file', $errFile, 'w']
			],
			$pipes,
			null,
			array_merge(getenv() ?: [], [
				'ASC_DSN' => $dsn,
				'ASC_DRAFT' => (string)$draftId,
				'ASC_VERSION' => $version,
				'ASC_BOOTSTRAP' => dirname(__DIR__, 3)
					. '/tests/bootstrap.php'
			])
		);
		$this->assertIsResource($process);

		try {
			$deadline = microtime(true) + 10;
			$waiting = 0;
			while (microtime(true) < $deadline) {
				$waiting = (int)$this->scalar(
					"SELECT COUNT(*) FROM pg_locks"
					. " WHERE locktype = 'advisory'"
					. " AND classid = 6958"
					. " AND NOT granted"
				);
				if ($waiting > 0) {
					break;
				}
				usleep(50_000);
			}
			$status = proc_get_status($process);
			$this->assertGreaterThan(
				0,
				$waiting,
				'Claim never waited on recipient lock. '
				. 'running='
				. ($status['running'] ? 'yes' : 'no')
				. ' out='
				. (string)file_get_contents($outFile)
				. ' err='
				. (string)file_get_contents($errFile)
			);
		} finally {
			$this->query('COMMIT');
		}

		$exit = proc_close($process);
		$output = (string)file_get_contents($outFile);
		$errors = (string)file_get_contents($errFile);
		@unlink($worker);
		@unlink($outFile);
		@unlink($errFile);

		$this->assertSame(0, $exit, $errors);
		$this->assertSame('REJECTED', trim($output));
		$this->assertSame(
			'APPROVED',
			(string)$this->scalar(
				'SELECT status FROM sales_messages'
				. ' WHERE sales_message_id = $1',
				[$draftId]
			)
		);
	}
}

final class FakeClassificationMailbox
	implements SalesInboundMailbox
{
	public function __construct(
		private int $uidvalidity,
		private ?int $uidnext,
		private array $messages
	) {
	}

	public function mailboxKey(): string
	{
		return 'sales@imap.example.com';
	}

	public function folder(): string
	{
		return 'INBOX';
	}

	public function status(): array
	{
		return [
			'uidvalidity' => $this->uidvalidity,
			'uidnext' => $this->uidnext,
			'exists' => count($this->messages)
		];
	}

	public function fetchAfterUid(
		int $afterUid,
		int $limit,
		int $expectedUidvalidity
	): array {
		$selected = array_values(array_filter(
			$this->messages,
			static fn (array $m): bool =>
				(int)$m['uid'] > $afterUid
		));
		usort(
			$selected,
			static fn (array $a, array $b): int =>
				(int)$a['uid'] <=> (int)$b['uid']
		);
		return array_slice($selected, 0, $limit);
	}

	public function disconnect(): void
	{
	}
}
