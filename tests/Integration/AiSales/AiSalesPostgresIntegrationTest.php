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
 * Integration tests against a real, ephemeral PostgreSQL.
 *
 * These tests only run through phpunit.integration.xml, which CI
 * executes with AI_SALES_PG_TESTS=1 and a throwaway database
 * service. Missing configuration is a failure, never a skip, so
 * the suite cannot be silently omitted in CI.
 */
final class AiSalesPostgresIntegrationTest extends TestCase
{
	private static $connection;

	public static function setUpBeforeClass(): void
	{
		// connect() validates the safety guard before any
		// connection, schema initialization or destructive
		// operation.
		self::$connection = self::connect();

		$dump = file_get_contents(
			dirname(__DIR__, 3) .
			'/.conf/postgresql/postgresql-dump.sql'
		);

		self::assertNotFalse(
			$dump,
			'Could not read postgresql-dump.sql'
		);

		$result = pg_query(
			self::$connection,
			$dump
		);

		self::assertNotFalse(
			$result,
			'Schema dump failed: ' .
			pg_last_error(self::$connection)
		);
	}

	protected function setUp(): void
	{
		$result = pg_query(
			self::$connection,
			'TRUNCATE sales_ai_draft_jobs, ' .
			'sales_message_reads, sales_messages, ' .
			'sales_activities, sales_conversations, ' .
			'sales_leads, sales_contacts, ' .
			'sales_companies, users ' .
			'RESTART IDENTITY CASCADE'
		);

		$this->assertNotFalse(
			$result,
			pg_last_error(self::$connection)
		);

		$GLOBALS['sql'] = self::$connection;
	}

	/**
	 * Safety guard executed before connecting, initializing
	 * the schema or running any destructive operation
	 * (the suite TRUNCATEs tables including users).
	 *
	 * Requirements, with no fallback to production-like
	 * configuration or credentials:
	 * - AI_SALES_PG_TESTS must be exactly "1".
	 * - The database name must be exactly
	 *   "allstockcontrol_test".
	 * - Host, port, user and password must be provided
	 *   explicitly through the environment.
	 * - The host must be local or an explicitly authorized
	 *   isolated service name.
	 */
	public static function validateTestDatabaseConfig(
		array $env
	): array {
		if (($env['AI_SALES_PG_TESTS'] ?? null) !== '1') {
			throw new InvalidArgumentException(
				'AI_SALES_PG_TESTS=1 is required for the ' .
				'PostgreSQL integration suite.'
			);
		}

		foreach (
			[
				'AI_SALES_PG_HOST',
				'AI_SALES_PG_PORT',
				'AI_SALES_PG_DB',
				'AI_SALES_PG_USER',
				'AI_SALES_PG_PASSWORD'
			] as $name
		) {
			if (
				!isset($env[$name]) ||
				$env[$name] === false ||
				$env[$name] === ''
			) {
				throw new InvalidArgumentException(
					"{$name} must be set explicitly for " .
					'the PostgreSQL integration suite; ' .
					'no fallback configuration is allowed.'
				);
			}
		}

		if ($env['AI_SALES_PG_DB'] !== 'allstockcontrol_test') {
			throw new InvalidArgumentException(
				'Refusing to run destructive integration ' .
				'tests against database "' .
				$env['AI_SALES_PG_DB'] .
				'". Only the dedicated test database ' .
				'"allstockcontrol_test" is allowed.'
			);
		}

		$allowedHosts = [
			'127.0.0.1',
			'localhost',
			'::1',
			'postgres'
		];

		if (
			!in_array(
				$env['AI_SALES_PG_HOST'],
				$allowedHosts,
				true
			)
		) {
			throw new InvalidArgumentException(
				'Refusing to connect to non-local host "' .
				$env['AI_SALES_PG_HOST'] .
				'" for destructive integration tests.'
			);
		}

		$port = filter_var(
			$env['AI_SALES_PG_PORT'],
			FILTER_VALIDATE_INT,
			[
				'options' => [
					'min_range' => 1,
					'max_range' => 65535
				]
			]
		);

		if ($port === false) {
			throw new InvalidArgumentException(
				'AI_SALES_PG_PORT must be an integer ' .
				'between 1 and 65535.'
			);
		}

		return [
			'host' => $env['AI_SALES_PG_HOST'],
			'port' => $env['AI_SALES_PG_PORT'],
			'dbname' => $env['AI_SALES_PG_DB'],
			'user' => $env['AI_SALES_PG_USER'],
			'password' => $env['AI_SALES_PG_PASSWORD']
		];
	}

	private static function connect()
	{
		$config = self::validateTestDatabaseConfig([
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

		$host = $config['host'];
		$port = $config['port'];
		$dbname = $config['dbname'];
		$user = $config['user'];
		$password = $config['password'];

		// PGSQL_CONNECT_FORCE_NEW is essential: without it
		// pg_connect() returns the existing connection for
		// identical parameters, so "independent" connections
		// would share one session and advisory locks would
		// be re-entrant instead of contended.
		$connection = pg_connect(
			'host=' . self::escapeConnectionValue($host) .
			' port=' . self::escapeConnectionValue($port) .
			' dbname=' . self::escapeConnectionValue($dbname) .
			' user=' . self::escapeConnectionValue($user) .
			' password=' .
			self::escapeConnectionValue($password),
			PGSQL_CONNECT_FORCE_NEW
		);

		self::assertNotFalse(
			$connection,
			'Could not connect to the test PostgreSQL.'
		);

		// Verify the effective database before initializing
		// the schema or running any destructive operation.
		$result = pg_query(
			$connection,
			'SELECT current_database()'
		);

		self::assertNotFalse(
			$result,
			'Could not verify current_database().'
		);

		self::assertSame(
			'allstockcontrol_test',
			pg_fetch_result($result, 0, 0),
			'Refusing to run destructive integration ' .
			'tests: effective database is not ' .
			'allstockcontrol_test.'
		);

		return $connection;
	}


	/**
	 * Escape a value for a libpq connection string:
	 * wrap in single quotes, escaping backslashes and
	 * single quotes.
	 */
	public static function escapeConnectionValue(
		string $value
	): string {
		return "'" . str_replace(
			['\\', "'"],
			['\\\\', "\\'"],
			$value
		) . "'";
	}

	private function insertConversation(): int
	{
		$companyId = $this->insertReturningId(
			"INSERT INTO sales_companies (company_name) " .
			"VALUES ('Integration AB') " .
			'RETURNING sales_company_id'
		);

		$leadId = $this->insertReturningId(
			'INSERT INTO sales_leads (sales_company_id) ' .
			"VALUES ({$companyId}) " .
			'RETURNING sales_lead_id'
		);

		return $this->insertReturningId(
			'INSERT INTO sales_conversations ' .
			'(sales_lead_id) ' .
			"VALUES ({$leadId}) " .
			'RETURNING conversation_id'
		);
	}

	private function insertReturningId(string $sql): int
	{
		$result = pg_query(
			self::$connection,
			$sql
		);

		$this->assertNotFalse(
			$result,
			pg_last_error(self::$connection)
		);

		return (int)pg_fetch_result($result, 0, 0);
	}

	private function insertInbound(
		int $conversationId,
		string $message = 'Hello.'
	): int {
		$escaped = pg_escape_string(
			self::$connection,
			$message
		);

		return $this->insertReturningId(
			'INSERT INTO sales_messages ' .
			'(conversation_id, direction, sender_type, ' .
			'message, status) VALUES ' .
			"({$conversationId}, 'INBOUND', 'CONTACT', " .
			"'{$escaped}', 'RECEIVED') " .
			'RETURNING sales_message_id'
		);
	}

	private function validGuardEnv(): array
	{
		return [
			'AI_SALES_PG_TESTS' => '1',
			'AI_SALES_PG_HOST' => '127.0.0.1',
			'AI_SALES_PG_PORT' => '5432',
			'AI_SALES_PG_DB' => 'allstockcontrol_test',
			'AI_SALES_PG_USER' => 'postgres',
			'AI_SALES_PG_PASSWORD' => 'postgres'
		];
	}

	public function testGuardAcceptsDedicatedLocalTestDatabase(): void
	{
		$config = self::validateTestDatabaseConfig(
			$this->validGuardEnv()
		);

		$this->assertSame(
			'allstockcontrol_test',
			$config['dbname']
		);
	}

	public function testGuardRejectsMissingOptInFlag(): void
	{
		$env = $this->validGuardEnv();
		$env['AI_SALES_PG_TESTS'] = '0';

		$this->expectException(
			InvalidArgumentException::class
		);

		self::validateTestDatabaseConfig($env);
	}

	public function testGuardRejectsNonTestDatabaseName(): void
	{
		$env = $this->validGuardEnv();
		$env['AI_SALES_PG_DB'] = 'allstockcontrol';

		$this->expectException(
			InvalidArgumentException::class
		);

		self::validateTestDatabaseConfig($env);
	}

	public function testGuardRejectsNonLocalHost(): void
	{
		$env = $this->validGuardEnv();
		$env['AI_SALES_PG_HOST'] = 'db.example.com';

		$this->expectException(
			InvalidArgumentException::class
		);

		self::validateTestDatabaseConfig($env);
	}

	public function testGuardRejectsMissingExplicitConfiguration(): void
	{
		$env = $this->validGuardEnv();
		unset($env['AI_SALES_PG_PASSWORD']);

		$this->expectException(
			InvalidArgumentException::class
		);

		self::validateTestDatabaseConfig($env);
	}


	public function testGuardRejectsInvalidPort(): void
	{
		$env = $this->validGuardEnv();
		$env['AI_SALES_PG_PORT'] = 'not-a-port';

		$this->expectException(
			InvalidArgumentException::class
		);

		self::validateTestDatabaseConfig($env);
	}

	public function testGuardRejectsOutOfRangePort(): void
	{
		$env = $this->validGuardEnv();
		$env['AI_SALES_PG_PORT'] = '70000';

		$this->expectException(
			InvalidArgumentException::class
		);

		self::validateTestDatabaseConfig($env);
	}

	public function testConnectionValuesAreEscaped(): void
	{
		$this->assertSame(
			"'simple'",
			self::escapeConnectionValue('simple')
		);

		$this->assertSame(
			"'a\\'b\\\\c d'",
			self::escapeConnectionValue("a'b\\c d")
		);
	}

	public function testSchemaInitializesFromDump(): void
	{
		$result = pg_query(
			self::$connection,
			"SELECT indexname FROM pg_indexes WHERE " .
			"indexname = " .
			"'idx_sales_messages_source_inbound_unique'"
		);

		$this->assertSame(
			1,
			pg_num_rows($result)
		);
	}

	public function testUniquePartialIndexRejectsSecondDraftForSameSource(): void
	{
		$conversationId = $this->insertConversation();
		$sourceId = $this->insertInbound($conversationId);

		$insertDraft = function () use (
			$conversationId,
			$sourceId
		) {
			return pg_query(
				self::$connection,
				'INSERT INTO sales_messages ' .
				'(conversation_id, direction, sender_type, ' .
				'message, status, source_inbound_message_id) ' .
				'VALUES (' .
				"{$conversationId}, 'OUTBOUND', 'AI', " .
				"'Draft.', 'PENDING_APPROVAL', {$sourceId})"
			);
		};

		$this->assertNotFalse($insertDraft());

		// Suppress the expected PostgreSQL warning.
		$second = @$insertDraft();

		$this->assertFalse(
			$second,
			'Second draft for the same source must fail.'
		);
	}

	public function testAdvisoryLockAcrossIndependentConnections(): void
	{
		$other = self::connect();
		$conversationId = 4242;

		$lock = function ($connection) use (
			$conversationId
		): bool {
			$result = pg_query_params(
				$connection,
				'SELECT pg_try_advisory_lock(6953, $1)',
				[$conversationId]
			);

			return pg_fetch_result($result, 0, 0) === 't';
		};

		$unlock = function ($connection) use (
			$conversationId
		): bool {
			$result = pg_query_params(
				$connection,
				'SELECT pg_advisory_unlock(6953, $1)',
				[$conversationId]
			);

			return pg_fetch_result($result, 0, 0) === 't';
		};

		$this->assertTrue(
			$lock(self::$connection)
		);

		$this->assertFalse(
			$lock($other),
			'Second connection must not acquire a held lock.'
		);

		$this->assertTrue(
			$unlock(self::$connection)
		);

		$this->assertTrue(
			$lock($other),
			'Lock must be available after explicit release.'
		);

		$this->assertTrue($unlock($other));
		pg_close($other);
	}

	public function testAdvisoryLockReleasedWhenConnectionCloses(): void
	{
		$holder = self::connect();
		$conversationId = 4343;

		$result = pg_query_params(
			$holder,
			'SELECT pg_try_advisory_lock(6953, $1)',
			[$conversationId]
		);

		$this->assertSame(
			't',
			pg_fetch_result($result, 0, 0)
		);

		pg_close($holder);

		$result = pg_query_params(
			self::$connection,
			'SELECT pg_try_advisory_lock(6953, $1)',
			[$conversationId]
		);

		$this->assertSame(
			't',
			pg_fetch_result($result, 0, 0),
			'Closing the connection must release the lock.'
		);

		pg_query_params(
			self::$connection,
			'SELECT pg_advisory_unlock(6953, $1)',
			[$conversationId]
		);
	}

	public function testMessageOrderIsDeterministicForSameTimestamp(): void
	{
		$conversationId = $this->insertConversation();

		foreach ([30, 10, 20] as $messageId) {
			$result = pg_query(
				self::$connection,
				'INSERT INTO sales_messages ' .
				'(sales_message_id, conversation_id, ' .
				'direction, sender_type, message, status, ' .
				'created_at) VALUES (' .
				"{$messageId}, {$conversationId}, " .
				"'INBOUND', 'CONTACT', " .
				"'Message {$messageId}.', 'RECEIVED', " .
				"'2026-12-12 10:00:00')"
			);

			$this->assertNotFalse(
				$result,
				pg_last_error(self::$connection)
			);
		}

		$repository = new SalesMessageRepository();
		$result = $repository->findByConversationId(
			$conversationId
		);

		$ids = array_map(
			fn (array $row): int =>
				(int)$row['sales_message_id'],
			$result['data']
		);

		$this->assertSame(
			[10, 20, 30],
			$ids
		);
	}

	public function testDraftGenerationIsIdempotentInDatabase(): void
	{
		$conversationId = $this->insertConversation();
		$sourceId = $this->insertInbound($conversationId);

		$conversationRepository = $this->createMock(
			SalesConversationRepository::class
		);
		$conversationRepository
			->method('findById')
			->willReturn([
				'conversation_id' => $conversationId,
				'sales_lead_id' => 1,
				'sales_contact_id' => 1,
				'channel' => 'EMAIL',
				'subject' => 'Integration',
				'status' => 'OPEN'
			]);

		$leadRepository = $this->createMock(
			SalesLeadRepository::class
		);
		$leadRepository
			->method('findById')
			->willReturn([
				'sales_lead_id' => 1,
				'sales_company_id' => 1,
				'primary_contact_id' => 1,
				'market' => 'LATAM',
				'country' => 'Mexico',
				'language' => 'es',
				'stage' => 'NEW'
			]);

		$companyRepository = $this->createMock(
			SalesCompanyRepository::class
		);
		$companyRepository
			->method('findById')
			->willReturn([
				'sales_company_id' => 1,
				'company_name' => 'Integration AB',
				'language' => 'es'
			]);

		$contactRepository = $this->createMock(
			SalesContactRepository::class
		);
		$contactRepository
			->method('findById')
			->willReturn([
				'sales_contact_id' => 1,
				'sales_company_id' => 1,
				'first_name' => 'Integration',
				'last_name' => 'Contact',
				'email' => 'contact@example.com',
				'language' => 'es',
				'do_not_contact' => false
			]);

		$agent = $this->createMock(
			AiSalesAgentClient::class
		);
		$agent
			->expects($this->once())
			->method('generateReply')
			->willReturn([
				'subject' => 'Re: Hello',
				'message' => 'Draft answer.',
				'model' => 'integration-test'
			]);

		$service = new SalesMessageService(
			new SalesMessageRepository(),
			$conversationRepository,
			$leadRepository,
			$companyRepository,
			$contactRepository,
			$agent
		);

		$first = $service->generateAiDraft(
			$conversationId,
			$sourceId
		);

		$second = $service->generateAiDraft(
			$conversationId,
			$sourceId
		);

		$this->assertTrue($first['created']);
		$this->assertFalse($second['created']);
		$this->assertSame(
			$first['sales_message_id'],
			$second['sales_message_id']
		);

		$count = pg_query_params(
			self::$connection,
			'SELECT COUNT(*) FROM sales_messages ' .
			'WHERE source_inbound_message_id = $1',
			[$sourceId]
		);

		$this->assertSame(
			'1',
			pg_fetch_result($count, 0, 0)
		);
	}
}
