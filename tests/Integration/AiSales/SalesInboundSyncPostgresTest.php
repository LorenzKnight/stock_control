<?php

use App\AiSales\SalesContactRepository;
use App\AiSales\SalesConversationRepository;
use App\AiSales\SalesInboundEventRepository;
use App\AiSales\SalesInboundMailbox;
use App\AiSales\SalesLeadRepository;
use App\AiSales\SalesMailboxProcessor;
use App\AiSales\SalesMessageRepository;
use App\AiSales\SalesMessageService;
use PHPUnit\Framework\TestCase;

/**
 * Phase 5A-1 reliable inbound synchronization against
 * real PostgreSQL with a mocked IMAP mailbox. No real
 * mailbox, SMTP or AI provider is touched.
 *
 * Same safety guard as the main integration suite:
 * AI_SALES_PG_TESTS=1 and database exactly
 * allstockcontrol_test on a local/isolated host.
 */
final class SalesInboundSyncPostgresTest extends TestCase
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
			pg_fetch_result(
				pg_query(
					self::$connection,
					'SELECT current_database()'
				),
				0,
				0
			)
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
			'TRUNCATE sales_inbound_events, '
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

	/**
	 * Seed company/contact/lead/conversation plus one
	 * SENT outbound anchor. Returns ids.
	 */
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
		$anchorMessageId = (int)$this->scalar(
			"INSERT INTO sales_messages
				(conversation_id, direction, sender_type,
				 subject, message, provider_message_id,
				 status, sent_at)
			 VALUES ($1, 'OUTBOUND', 'USER', 'Hola',
				 'Outreach', $2, 'SENT', NOW())
			 RETURNING sales_message_id",
			[$conversationId, '<' . $anchorId . '>']
		);

		return [
			'company' => $companyId,
			'contact' => $contactId,
			'lead' => $leadId,
			'conversation' => $conversationId,
			'anchor_message' => $anchorMessageId,
			'anchor_id' => $anchorId,
			'email' => $email
		];
	}

	private function processor(
		FakeInboundMailbox $mailbox
	): SalesMailboxProcessor {
		$messages = new SalesMessageRepository();
		$conversations = new SalesConversationRepository();
		$leads = new SalesLeadRepository();

		return new SalesMailboxProcessor(
			$mailbox,
			$messages,
			$conversations,
			new SalesContactRepository(),
			new SalesMessageService(
				$messages,
				$conversations,
				$leads
			)
		);
	}

	private function reply(
		int $uid,
		string $messageId,
		string $anchorId,
		string $from = 'buyer@example.com',
		string $body = 'Gracias, me interesa.'
	): array {
		return [
			'uid' => $uid,
			'message_id' => '<' . $messageId . '>',
			'in_reply_to' => '<' . $anchorId . '>',
			'references' => '<' . $anchorId . '>',
			'from_email' => $from,
			'to_email' => 'sales@allstockcontrol.com',
			'subject' => 'Re: Hola',
			'email_date_at' => '2027-01-01 10:00:00+00',
			'headers' => [
				'message_id' => '<' . $messageId . '>',
				'in_reply_to' => '<' . $anchorId . '>',
				'references' => '<' . $anchorId . '>',
				'from' => $from
			],
			'body_text' => $body,
			'body_html' => ''
		];
	}

	private function unmatched(int $uid): array
	{
		return [
			'uid' => $uid,
			'message_id' => "<noise-{$uid}@example.com>",
			'in_reply_to' => null,
			'references' => null,
			'from_email' => 'noise@example.com',
			'to_email' => 'sales@allstockcontrol.com',
			'subject' => 'Newsletter',
			'email_date_at' => '2027-01-01 10:00:00+00',
			'headers' => [
				'message_id' =>
					"<noise-{$uid}@example.com>"
			],
			'body_text' => 'Contenido sin relacion.',
			'body_html' => ''
		];
	}

	public function testBootstrapHistoricalNeverReplays(): void
	{
		$seed = $this->seedConversation();

		// Previously processed historical reply.
		$this->query(
			"INSERT INTO sales_messages
				(conversation_id, direction, sender_type,
				 subject, message, provider_message_id,
				 status, received_at)
			 VALUES ($1, 'INBOUND', 'CONTACT', 'Re: Hola',
				 'Ya procesado', '<old-reply@example.com>',
				 'RECEIVED', NOW())",
			[$seed['conversation']]
		);

		$mailbox = new FakeInboundMailbox(
			uidvalidity: 111,
			uidnext: 101,
			messages: [
				$this->reply(
					10,
					'historical-reply@example.com',
					$seed['anchor_id']
				),
				$this->unmatched(50),
				$this->reply(
					100,
					'old-reply@example.com',
					$seed['anchor_id']
				)
			]
		);

		$stats = $this->processor($mailbox)
			->process(50, false);

		$this->assertSame([], $stats['errors']);
		$this->assertSame(3, $stats['historical']);
		$this->assertSame(0, $stats['processed']);
		$this->assertTrue($stats['bootstrap_completed']);
		// No replay: only anchor + pre-existing inbound.
		$this->assertSame(
			'2',
			$this->scalar(
				'SELECT COUNT(*) FROM sales_messages'
			)
		);
		$this->assertSame(
			'0',
			$this->scalar(
				'SELECT COUNT(*) FROM sales_ai_draft_jobs'
			)
		);
		$this->assertSame(
			'CONTACTED',
			$this->scalar(
				'SELECT stage FROM sales_leads
				 WHERE sales_lead_id = $1',
				[$seed['lead']]
			)
		);
		$this->assertSame(
			'1',
			$this->scalar(
				"SELECT COUNT(*) FROM sales_inbound_events
				 WHERE processing_status = 'HISTORICAL'
				   AND match_status = 'DUPLICATE'"
			)
		);

		// New mail after the boundary processes normally.
		$mailbox->messages[] = $this->reply(
			101,
			'new-reply@example.com',
			$seed['anchor_id']
		);
		$mailbox->uidnext = 102;

		$stats = $this->processor($mailbox)
			->process(50, false);

		$this->assertSame(1, $stats['processed']);
		$this->assertSame(101, $stats['cursor']);
		$this->assertSame(
			'1',
			$this->scalar(
				'SELECT COUNT(*) FROM sales_ai_draft_jobs'
			)
		);
		$this->assertSame(
			'REPLIED',
			$this->scalar(
				'SELECT stage FROM sales_leads
				 WHERE sales_lead_id = $1',
				[$seed['lead']]
			)
		);
	}

	public function testBacklogOverFiftyAcrossBatchesWithGaps(): void
	{
		$mailbox = new FakeInboundMailbox(
			uidvalidity: 222,
			uidnext: 1,
			messages: []
		);
		$processor = $this->processor($mailbox);
		$processor->process(50, false);

		for ($i = 1; $i <= 120; $i++) {
			// Non-contiguous UIDs.
			$mailbox->messages[] =
				$this->unmatched($i * 2);
		}
		$mailbox->uidnext = 241;

		$first = $processor->process(50, false);
		$second = $processor->process(50, false);
		$third = $processor->process(50, false);
		$fourth = $processor->process(50, false);

		$this->assertSame(50, $first['ingested']);
		$this->assertSame(50, $second['ingested']);
		$this->assertSame(20, $third['ingested']);
		$this->assertSame(0, $fourth['ingested']);
		$this->assertSame(240, $third['cursor']);
		$this->assertSame(
			'120',
			$this->scalar(
				"SELECT COUNT(*) FROM sales_inbound_events
				 WHERE processing_status = 'QUARANTINED'
				   AND status_reason =
						'no_threading_headers'"
			)
		);
	}

	public function testDuplicateMessageIdAndUid(): void
	{
		$seed = $this->seedConversation();
		$mailbox = new FakeInboundMailbox(
			uidvalidity: 333,
			uidnext: 1,
			messages: []
		);
		$processor = $this->processor($mailbox);
		$processor->process(50, false);

		$mailbox->messages = [
			$this->reply(
				1,
				'same@example.com',
				$seed['anchor_id']
			),
			$this->reply(
				2,
				'same@example.com',
				$seed['anchor_id']
			)
		];
		$mailbox->uidnext = 3;

		$stats = $processor->process(50, false);
		$this->assertSame(1, $stats['processed']);
		$this->assertSame(1, $stats['duplicates']);
		$this->assertSame(
			'1',
			$this->scalar(
				"SELECT COUNT(*) FROM sales_messages
				 WHERE direction = 'INBOUND'"
			)
		);
		$this->assertSame(
			'1',
			$this->scalar(
				'SELECT COUNT(*) FROM sales_ai_draft_jobs'
			)
		);

		// Re-running never re-ingests the same UIDs.
		$again = $processor->process(50, false);
		$this->assertSame(0, $again['scanned']);
		$this->assertSame(
			'2',
			$this->scalar(
				'SELECT COUNT(*) FROM sales_inbound_events'
			)
		);

		// Repository-level duplicate UID is idempotent.
		$events = new SalesInboundEventRepository();
		$event = [
			'mailbox_key' => $mailbox->mailboxKey(),
			'folder' => 'INBOX',
			'uidvalidity' => 333,
			'uid' => 1,
			'provider_message_id_normalized' =>
				'same@example.com',
			'headers' => []
		];
		$duplicate = $events
			->persistEventAndAdvanceCursor(
				$event,
				'last_uid'
			);
		$this->assertFalse($duplicate['created']);
	}

	public function testMissingAndMalformedMessageIdQuarantined(): void
	{
		$seed = $this->seedConversation();
		$mailbox = new FakeInboundMailbox(
			uidvalidity: 444,
			uidnext: 1,
			messages: []
		);
		$processor = $this->processor($mailbox);
		$processor->process(50, false);

		$missing = $this->reply(
			1,
			'x@example.com',
			$seed['anchor_id']
		);
		$missing['message_id'] = null;

		$malformed = $this->reply(
			2,
			'x@example.com',
			$seed['anchor_id']
		);
		$malformed['message_id'] = '<not a valid id>';

		$mailbox->messages = [$missing, $malformed];
		$mailbox->uidnext = 3;

		$stats = $processor->process(50, false);

		$this->assertSame(2, $stats['quarantined']);
		$this->assertSame(0, $stats['processed']);
		$this->assertSame(
			'2',
			$this->scalar(
				"SELECT COUNT(*) FROM sales_inbound_events
				 WHERE status_reason =
						'malformed_message_id'
				   AND provider_message_id_normalized
						IS NULL"
			)
		);
	}

	public function testUidvalidityResetWithoutDuplication(): void
	{
		$seed = $this->seedConversation();
		$mailbox = new FakeInboundMailbox(
			uidvalidity: 555,
			uidnext: 1,
			messages: []
		);
		$processor = $this->processor($mailbox);
		$processor->process(50, false);

		$mailbox->messages = [
			$this->reply(
				1,
				'before-reset@example.com',
				$seed['anchor_id']
			)
		];
		$mailbox->uidnext = 2;
		$this->assertSame(
			1,
			$processor->process(50, false)['processed']
		);

		// UIDVALIDITY reset: UIDs restart. The same
		// message reappears below the new boundary and
		// a genuinely new reply arrives above it.
		$mailbox->uidvalidity = 999;
		$mailbox->uidnext = 5;
		$mailbox->messages = [
			$this->reply(
				1,
				'before-reset@example.com',
				$seed['anchor_id']
			),
			$this->reply(
				5,
				'after-reset@example.com',
				$seed['anchor_id']
			)
		];

		$stats = $processor->process(50, false);

		$this->assertSame([], $stats['errors']);
		$this->assertSame(1, $stats['historical']);
		$this->assertSame(1, $stats['processed']);
		$this->assertSame(
			'2',
			$this->scalar(
				"SELECT COUNT(*) FROM sales_messages
				 WHERE direction = 'INBOUND'"
			)
		);
		$this->assertSame(
			'999',
			$this->scalar(
				'SELECT uidvalidity
				 FROM sales_mailbox_sync_state'
			)
		);
	}

	public function testAmbiguousAndSenderMismatchQuarantined(): void
	{
		$first = $this->seedConversation(
			'buyer@example.com',
			'outbound-1@allstockcontrol.com'
		);
		$second = $this->seedConversation(
			'other@example.com',
			'outbound-2@allstockcontrol.com'
		);

		$mailbox = new FakeInboundMailbox(
			uidvalidity: 666,
			uidnext: 1,
			messages: []
		);
		$processor = $this->processor($mailbox);
		$processor->process(50, false);

		$ambiguous = $this->reply(
			1,
			'ambiguous@example.com',
			$first['anchor_id']
		);
		$ambiguous['references'] =
			'<' . $first['anchor_id'] . '> <'
			. $second['anchor_id'] . '>';
		$ambiguous['headers']['references'] =
			$ambiguous['references'];

		$mismatch = $this->reply(
			2,
			'mismatch@example.com',
			$first['anchor_id'],
			'stranger@example.com'
		);

		$empty = $this->reply(
			3,
			'empty@example.com',
			$first['anchor_id'],
			'buyer@example.com',
			'   '
		);

		$mailbox->messages = [$ambiguous, $mismatch, $empty];
		$mailbox->uidnext = 4;

		$stats = $processor->process(50, false);

		$this->assertSame(3, $stats['quarantined']);
		$this->assertSame(0, $stats['processed']);
		$this->assertSame(
			'AMBIGUOUS',
			$this->scalar(
				"SELECT match_status
				 FROM sales_inbound_events WHERE uid = 1"
			)
		);
		$this->assertSame(
			'sender_mismatch',
			$this->scalar(
				"SELECT status_reason
				 FROM sales_inbound_events WHERE uid = 2"
			)
		);
		$this->assertSame(
			'empty_body',
			$this->scalar(
				"SELECT status_reason
				 FROM sales_inbound_events WHERE uid = 3"
			)
		);
	}

	public function testCrashRecoveryFromPersistedEvent(): void
	{
		$seed = $this->seedConversation();
		$mailbox = new FakeInboundMailbox(
			uidvalidity: 777,
			uidnext: 1,
			messages: []
		);
		$processor = $this->processor($mailbox);
		$processor->process(50, false);

		// Simulate a worker that persisted the event and
		// advanced the cursor, then died before matching.
		$events = new SalesInboundEventRepository();
		$events->persistEventAndAdvanceCursor([
			'mailbox_key' => $mailbox->mailboxKey(),
			'folder' => 'INBOX',
			'uidvalidity' => 777,
			'uid' => 1,
			'provider_message_id_normalized' =>
				'crashed@example.com',
			'from_email' => 'buyer@example.com',
			'subject' => 'Re: Hola',
			'body_text' => 'Respuesta tras reinicio.',
			'headers' => [
				'in_reply_to' =>
					'<' . $seed['anchor_id'] . '>',
				'references' =>
					'<' . $seed['anchor_id'] . '>'
			],
			'processing_status' => 'PENDING'
		], 'last_uid');

		$stats = $processor->process(50, false);

		$this->assertSame(1, $stats['retried']);
		$this->assertSame(1, $stats['processed']);
		$this->assertSame(
			'PROCESSED',
			$this->scalar(
				'SELECT processing_status
				 FROM sales_inbound_events WHERE uid = 1'
			)
		);
		$this->assertSame(
			'1',
			$this->scalar(
				"SELECT COUNT(*) FROM sales_messages
				 WHERE direction = 'INBOUND'"
			)
		);
	}

	public function testDatabaseFailureDoesNotAdvanceCursor(): void
	{
		$seed = $this->seedConversation();
		$mailbox = new FakeInboundMailbox(
			uidvalidity: 888,
			uidnext: 1,
			messages: []
		);
		$processor = $this->processor($mailbox);
		$processor->process(50, false);

		$broken = $this->reply(
			1,
			'broken@example.com',
			$seed['anchor_id']
		);
		$broken['email_date_at'] = 'not-a-date';

		$mailbox->messages = [
			$broken,
			$this->reply(
				2,
				'after-broken@example.com',
				$seed['anchor_id']
			)
		];
		$mailbox->uidnext = 3;

		$stats = $processor->process(50, false);

		$this->assertNotSame([], $stats['errors']);
		$this->assertSame(0, $stats['cursor']);
		$this->assertSame(
			'0',
			$this->scalar(
				'SELECT COUNT(*) FROM sales_inbound_events'
			)
		);

		// Fixing the payload lets the same UIDs ingest;
		// nothing was skipped.
		$mailbox->messages[0]['email_date_at'] =
			'2027-01-01 10:00:00+00';
		$stats = $processor->process(50, false);
		$this->assertSame(2, $stats['processed']);
		$this->assertSame(2, $stats['cursor']);
	}

	public function testConcurrentSyncSkips(): void
	{
		$mailbox = new FakeInboundMailbox(
			uidvalidity: 999,
			uidnext: 1,
			messages: []
		);

		// Hold the sync lock from an independent
		// connection, as a concurrent worker would.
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
		$other = pg_connect(
			"host={$config['host']} "
			. "port={$config['port']} "
			. "dbname={$config['dbname']} "
			. "user={$config['user']} "
			. "password={$config['password']}",
			PGSQL_CONNECT_FORCE_NEW
		);
		$this->assertNotFalse($other);

		$locked = pg_query_params(
			$other,
			'SELECT pg_try_advisory_lock($1, hashtext($2))',
			[
				SalesInboundEventRepository::
					SYNC_LOCK_NAMESPACE,
				$mailbox->mailboxKey() . '|INBOX'
			]
		);
		$this->assertSame(
			't',
			pg_fetch_result($locked, 0, 0)
		);

		try {
			$stats = $this->processor($mailbox)
				->process(50, false);
			$this->assertTrue($stats['concurrent_skip']);
			$this->assertSame(0, $stats['scanned']);
		} finally {
			pg_query_params(
				$other,
				'SELECT pg_advisory_unlock($1, hashtext($2))',
				[
					SalesInboundEventRepository::
						SYNC_LOCK_NAMESPACE,
					$mailbox->mailboxKey() . '|INBOX'
				]
			);
			pg_close($other);
		}

		$stats = $this->processor($mailbox)
			->process(50, false);
		$this->assertFalse($stats['concurrent_skip']);
	}

	public function testMigration008OnExistingDatabase(): void
	{
		$this->query(
			'DROP TABLE sales_inbound_events, '
			. 'sales_mailbox_sync_state'
		);

		$migration = file_get_contents(
			dirname(__DIR__, 3)
			. '/.conf/postgresql/migrations/'
			. '008_ai_sales_reliable_inbound_sync.sql'
		);
		$this->assertNotFalse($migration);

		// Applies on a pre-008 database and is safe to
		// re-run (IF NOT EXISTS throughout).
		$this->assertNotFalse(
			pg_query(self::$connection, $migration),
			pg_last_error(self::$connection)
		);
		$this->assertNotFalse(
			pg_query(self::$connection, $migration),
			pg_last_error(self::$connection)
		);
		$this->assertSame(
			'sales_inbound_events',
			$this->scalar(
				"SELECT to_regclass(
					'public.sales_inbound_events')"
			)
		);
	}
}

final class FakeInboundMailbox
	implements SalesInboundMailbox
{
	/** @param array<int,array> $messages */
	public function __construct(
		public int $uidvalidity,
		public ?int $uidnext,
		public array $messages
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
		int $limit
	): array {
		$messages = array_values(array_filter(
			$this->messages,
			static fn (array $m): bool =>
				(int)$m['uid'] > $afterUid
		));
		usort(
			$messages,
			static fn (array $a, array $b): int =>
				$a['uid'] <=> $b['uid']
		);

		return array_slice($messages, 0, $limit);
	}

	public function disconnect(): void
	{
	}
}
