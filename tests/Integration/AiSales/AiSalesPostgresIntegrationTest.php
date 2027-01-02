<?php

use App\AiSales\AiSalesAgentClient;
use App\AiSales\SalesCompanyRepository;
use App\AiSales\SalesContactRepository;
use App\AiSales\SalesConversationRepository;
use App\AiSales\SalesLeadRepository;
use App\AiSales\SalesMessageRepository;
use App\AiSales\SalesMessageService;
use App\AiSales\SalesEmailSender;
use App\AiSales\SalesOutreachPolicy;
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
			'TRUNCATE sales_communication_hold_events, ' .
			'sales_communication_holds, ' .
			'sales_inbound_events, ' .
			'sales_mailbox_sync_state, activity_history, ' .
			'sales_outreach_jobs, sales_contact_suppressions, ' .
			'sales_qualification_history, ' .
			'sales_contact_discovery_jobs, ' .
			'sales_research_jobs, ' .
			'sales_discovery_jobs, ' .
			'sales_ai_draft_jobs, ' .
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
			'postgres',
			'postgres-db'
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

		$unique = bin2hex(random_bytes(6));
		$contactId = $this->insertReturningId(
			'INSERT INTO sales_contacts ' .
			'(sales_company_id, email, is_primary) ' .
			"VALUES ({$companyId}, " .
			"'buyer-{$unique}@example.com', TRUE) " .
			'RETURNING sales_contact_id'
		);

		$leadId = $this->insertReturningId(
			'INSERT INTO sales_leads ' .
			'(sales_company_id, primary_contact_id) ' .
			"VALUES ({$companyId}, {$contactId}) " .
			'RETURNING sales_lead_id'
		);

		return $this->insertReturningId(
			'INSERT INTO sales_conversations ' .
			'(sales_lead_id, sales_contact_id, channel) ' .
			"VALUES ({$leadId}, {$contactId}, 'EMAIL') " .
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
			"'idx_sales_messages_source_inbound_active_unique'"
		);

		$this->assertSame(
			1,
			pg_num_rows($result)
		);
	}


	public function testContactDiscoveryJobPersistsVerifiedContactsAndIsAccountScoped(): void
	{
		// Migration 005 is a no-op over the dump schema
		// (convergent) and idempotent.
		$migration = file_get_contents(
			dirname(__DIR__, 3) .
			'/.conf/postgresql/migrations/' .
			'005_ai_sales_contact_discovery.sql'
		);
		$this->assertNotFalse($migration);
		$this->assertNotFalse(
			pg_query(self::$connection, $migration),
			pg_last_error(self::$connection)
		);
		$this->assertNotFalse(
			pg_query(self::$connection, $migration),
			pg_last_error(self::$connection)
		);

		$seed = $this->seedResearchProspect();
		$userId = $seed['user_id'];
		$companyId = $seed['company_id'];

		$jobs = new \App\AiSales\SalesContactDiscoveryJobRepository(
			self::$connection
		);
		$job = $jobs->enqueue(
			$userId,
			$companyId,
			'contact-discovery-test-1'
		);
		$this->assertTrue($job['created']);

		// Idempotent replay returns the same job; another
		// account cannot see it.
		$replay = $jobs->enqueue(
			$userId,
			$companyId,
			'contact-discovery-test-1'
		);
		$this->assertFalse($replay['created']);
		$this->assertSame(
			$job['sales_contact_discovery_job_id'],
			$replay['sales_contact_discovery_job_id']
		);
		$this->assertNull(
			$jobs->findForUser(
				$job['sales_contact_discovery_job_id'],
				$seed['other_id']
			)
		);

		$client = new class extends AiSalesAgentClient {
			public array $calls = [];

			public function findCompanyContacts(
				array $company,
				?int $timeout = null,
				array $evidenceUrls = [],
				?string $executionProfile = null
			): array {
				$this->calls[] = [
					'timeout' => $timeout,
					'evidence_urls' => $evidenceUrls,
					'profile' => $executionProfile,
				];
				return [
					'contacts' => [
						[
							// Existing primary contact:
							// merged, never duplicated or
							// unset as primary.
							'first_name' => 'Ana',
							'email' =>
								'ana@onelux.example.com',
							'whatsapp' =>
								'+18095550100',
							'contact_type' =>
								'named_person',
							'department' => 'purchasing',
							'verification_status' =>
								'OFFICIAL_PUBLISHED',
							'confidence_score' => 90,
							'relevance_score' => 85,
							'evidence' => [
								'Official contact page',
							],
						],
						[
							'first_name' => '',
							'contact_form_url' =>
								'https://onelux.example.com/contacto',
							'contact_type' =>
								'contact_form',
							'department' => 'generic',
							'verification_status' =>
								'OFFICIAL_PUBLISHED',
							'confidence_score' => 80,
							'relevance_score' => 40,
						],
					],
					'outcome' => 'COMPLETED',
					'diagnostics' => [
						'pages_retrieved' => 2,
					],
					'model' => 'test-model',
				];
			}
		};

		$processor =
			new \App\AiSales\SalesContactDiscoveryJobProcessor(
				$jobs,
				new SalesCompanyRepository(),
				new \App\AiSales\SalesContactService(
					new SalesContactRepository()
				),
				$client,
				function (...$args): void {
				}
			);
		$stats = $processor->process(1);

		$this->assertSame(1, $stats['claimed']);
		$this->assertSame(1, $stats['completed']);
		$this->assertSame([], $stats['errors']);
		$this->assertSame(
			100,
			$client->calls[0]['timeout']
		);
		$this->assertContains(
			'https://onelux.example.com/about',
			$client->calls[0]['evidence_urls']
		);

		$finished = $jobs->findForUser(
			$job['sales_contact_discovery_job_id'],
			$userId
		);
		$this->assertSame('COMPLETED', $finished['status']);
		$this->assertSame(
			'COMPLETED',
			$finished['outcome']
		);
		$this->assertSame(
			1,
			$finished['result_payload']['contacts_created']
		);
		$this->assertSame(
			1,
			$finished['result_payload']['contacts_updated']
		);

		$contacts = pg_fetch_all(pg_query_params(
			self::$connection,
			'SELECT email, whatsapp, is_primary, ' .
			'verification_status, relevance_score, ' .
			'contact_form_url FROM sales_contacts ' .
			'WHERE sales_company_id = $1 ' .
			'ORDER BY sales_contact_id',
			[$companyId]
		));
		$this->assertCount(2, $contacts);
		$this->assertSame(
			'18095550100',
			$contacts[0]['whatsapp']
		);
		$this->assertSame('t', $contacts[0]['is_primary']);
		$this->assertSame(
			'OFFICIAL_PUBLISHED',
			$contacts[0]['verification_status']
		);
		$this->assertSame(
			'https://onelux.example.com/contacto',
			$contacts[1]['contact_form_url']
		);

		$company = pg_fetch_assoc(pg_query_params(
			self::$connection,
			'SELECT contact_search_status, ' .
			'contact_discovery_claim_token ' .
			'FROM sales_companies ' .
			'WHERE sales_company_id = $1',
			[$companyId]
		));
		$this->assertSame(
			'COMPLETED',
			$company['contact_search_status']
		);
		$this->assertNull(
			$company['contact_discovery_claim_token']
		);
	}


	public function testContactPrimaryFirstOrderingAndWhatsappCorrectionPersist(): void
	{
		$seed = $this->seedResearchProspect();
		$companyId = $seed['company_id'];
		$primaryId = (int)pg_fetch_result(
			pg_query_params(
				self::$connection,
				'SELECT sales_contact_id ' .
				'FROM sales_contacts ' .
				'WHERE sales_company_id = $1 ' .
				'AND is_primary',
				[$companyId]
			),
			0,
			0
		);
		$this->assertGreaterThan(0, $primaryId);

		// Primary is the oldest contact; two newer
		// non-primary contacts share a created_at.
		pg_query_params(
			self::$connection,
			'UPDATE sales_contacts ' .
			"SET created_at = '2026-12-20 10:00:00' " .
			'WHERE sales_contact_id = $1',
			[$primaryId]
		);
		$insert = function (
			string $firstName,
			?string $whatsapp,
			string $createdAt
		) use ($companyId, $seed): int {
			return $this->insertReturningId(
				'INSERT INTO sales_contacts (' .
				'sales_company_id, first_name, ' .
				'whatsapp, contact_type, ' .
				'verification_status, ' .
				'confidence_score, relevance_score, ' .
				'evidence, source_url, source_type, ' .
				'channel_provenance, is_primary, ' .
				'created_by, created_at) VALUES (' .
				"{$companyId}, '{$firstName}', " .
				($whatsapp === null
					? 'NULL'
					: "'{$whatsapp}'") .
				", 'whatsapp', " .
				"'OFFICIAL_PUBLISHED', 95, 60, " .
				"'WhatsApp published on official " .
				"contact page', " .
				"'https://onelux.example.com/contacto', " .
				"'COMPANY_WEBSITE', " .
				'\'{"whatsapp":{"verification_status":' .
				'"OFFICIAL_PUBLISHED","source_url":' .
				'"https://onelux.example.com/contacto",' .
				'"source_type":"COMPANY_WEBSITE",' .
				'"confidence_score":95}}\'::jsonb, ' .
				"FALSE, {$seed['user_id']}, " .
				"'{$createdAt}') " .
				'RETURNING sales_contact_id'
			);
		};
		$misclassifiedId = $insert(
			'',
			'+18095550100',
			'2026-12-22 10:00:00'
		);
		$sameTimeId = $insert(
			'Bob',
			null,
			'2026-12-22 10:00:00'
		);

		$repository = new SalesContactRepository();
		$result = $repository->findByCompanyId(
			$companyId
		);
		$this->assertTrue($result['success']);
		$this->assertSame(
			[$primaryId, $sameTimeId, $misclassifiedId],
			array_map(
				fn (array $row): int =>
					(int)$row['sales_contact_id'],
				$result['data']
			)
		);

		// Fresh official phone-only evidence corrects
		// the misclassified WhatsApp in PostgreSQL:
		// whatsapp becomes NULL, phone is retained,
		// the contact row and primary survive.
		$service = new \App\AiSales\SalesContactService(
			$repository
		);
		$counts = $service->persistDiscoveredContacts(
			$companyId,
			[[
				'phone' => '+1 809 555 0100',
				'contact_type' => 'phone',
				'department' => 'generic',
				'source_url' =>
					'https://onelux.example.com/contacto',
				'source_type' => 'COMPANY_WEBSITE',
				'verification_status' =>
					'OFFICIAL_PUBLISHED',
				'confidence_score' => 90,
				'relevance_score' => 60,
				'evidence' => [
					'Phone published on official ' .
					'contact page',
				],
				'channel_provenance' => [
					'phone' => [
						'verification_status' =>
							'OFFICIAL_PUBLISHED',
						'source_url' =>
							'https://onelux.example.com/contacto',
						'source_type' =>
							'COMPANY_WEBSITE',
						'confidence_score' => 90,
					],
				],
			]],
			$seed['user_id'],
			[
				'official_pages_retrieved' => 2,
				'official_retrieval_failures' => [],
				'transient_failure' => false,
			]
		);
		$this->assertSame(0, $counts['created']);
		$this->assertSame(
			$primaryId,
			$counts['primary_contact_id']
		);

		$row = pg_fetch_assoc(pg_query_params(
			self::$connection,
			'SELECT phone, whatsapp, contact_type, ' .
			'verification_status, confidence_score, ' .
			'evidence, channel_provenance ' .
			'FROM sales_contacts ' .
			'WHERE sales_contact_id = $1',
			[$misclassifiedId]
		));
		$this->assertNotFalse($row);
		$this->assertNull($row['whatsapp']);
		$this->assertSame(
			'+1 809 555 0100',
			$row['phone']
		);
		$this->assertSame('phone', $row['contact_type']);
		$this->assertSame(
			'OFFICIAL_PUBLISHED',
			$row['verification_status']
		);
		$this->assertSame('90', $row['confidence_score']);
		$this->assertStringContainsString(
			'[correction',
			$row['evidence']
		);
		$this->assertStringContainsString(
			'WhatsApp published on official',
			$row['evidence']
		);
		$provenance = json_decode(
			$row['channel_provenance'],
			true
		);
		$this->assertSame(
			'phone_only_confirmed',
			$provenance['whatsapp']['correction']
		);
		$this->assertSame(
			'UNVERIFIED_SUGGESTION',
			$provenance['whatsapp']
				['verification_status']
		);
	}

	public function testMigration003UpgradesExistingCompaniesAndConvergesWithDump(): void
	{
		$migration = file_get_contents(
			dirname(__DIR__, 3) .
			'/.conf/postgresql/migrations/003_ai_sales_verified_research.sql'
		);
		$this->assertNotFalse(
			$migration,
			'Could not read 003_ai_sales_verified_research.sql'
		);

		$dropAiTables = 'DROP TABLE IF EXISTS ' .
			'sales_outreach_jobs, sales_contact_suppressions, ' .
			'sales_qualification_history, ' .
			'sales_research_jobs, sales_discovery_jobs, ' .
			'sales_ai_draft_jobs, ' .
			'sales_message_reads, ' .
			'sales_messages, sales_activities, ' .
			'sales_conversations, sales_leads, ' .
			'sales_contacts, sales_companies CASCADE';

		try {
			// Simulate an existing pre-003 database: a
			// sales_companies table without the verified
			// research columns and research_status still
			// VARCHAR(20), holding a live row.
			$this->assertNotFalse(
				pg_query(self::$connection, $dropAiTables)
			);
			$this->assertNotFalse(pg_query(
				self::$connection,
				'CREATE TABLE sales_companies (' .
				'sales_company_id SERIAL PRIMARY KEY, ' .
				'company_name VARCHAR(255) NOT NULL, ' .
				'research_status VARCHAR(20) ' .
				'DEFAULT \'PENDING\')'
			));
			$this->assertNotFalse(pg_query(
				self::$connection,
				'INSERT INTO sales_companies ' .
				'(company_name, research_status) VALUES ' .
				'(\'Rodasi\', \'COMPLETED\')'
			));

			$this->assertNotFalse(
				pg_query(self::$connection, $migration),
				pg_last_error(self::$connection)
			);

			// Idempotent: a second run is a no-op success,
			// as is running it over the fresh dump schema
			// (restored in finally below).
			$this->assertNotFalse(
				pg_query(self::$connection, $migration),
				pg_last_error(self::$connection)
			);

			// Columns converge with postgresql-dump.sql:
			// same names, types and defaults.
			$columns = pg_fetch_all(pg_query(
				self::$connection,
				'SELECT column_name, data_type, ' .
				'character_maximum_length, is_nullable, ' .
				'column_default ' .
				'FROM information_schema.columns ' .
				'WHERE table_schema = \'public\' ' .
				'AND table_name = \'sales_companies\' ' .
				'AND column_name IN (' .
				'\'verified_name\', \'business_activity\', ' .
				'\'research_evidence\', \'research_model\', ' .
				'\'identity_source\', ' .
				'\'manually_verified_fields\', ' .
				'\'research_status\')'
			));
			$byName = [];
			foreach ($columns as $column) {
				$byName[$column['column_name']] = $column;
			}
			$this->assertSame(
				'character varying',
				$byName['verified_name']['data_type']
			);
			$this->assertSame(
				'255',
				$byName['verified_name']
					['character_maximum_length']
			);
			$this->assertSame(
				'text',
				$byName['business_activity']['data_type']
			);
			$this->assertSame(
				'jsonb',
				$byName['research_evidence']['data_type']
			);
			$this->assertSame(
				'jsonb',
				$byName['manually_verified_fields']
					['data_type']
			);
			$this->assertSame(
				'NO',
				$byName['manually_verified_fields']
					['is_nullable']
			);
			$this->assertStringContainsString(
				'[]',
				(string)$byName['manually_verified_fields']
					['column_default']
			);
			// Widened so INSUFFICIENT_EVIDENCE (21) fits.
			$this->assertSame(
				'30',
				$byName['research_status']
					['character_maximum_length']
			);

			$constraints = pg_query(
				self::$connection,
				'SELECT count(*) AS total FROM pg_constraint ' .
				'WHERE conname IN (' .
				'\'chk_sales_companies_identity_source\', ' .
				'\'chk_sales_companies_manually_verified_fields\')'
			);
			$this->assertSame(
				'2',
				pg_fetch_result($constraints, 0, 'total')
			);

			// The existing row survives untouched, with the
			// new manual-fields default.
			$row = pg_fetch_assoc(pg_query(
				self::$connection,
				'SELECT company_name, research_status, ' .
				'manually_verified_fields::text AS manual ' .
				'FROM sales_companies'
			));
			$this->assertSame('Rodasi', $row['company_name']);
			$this->assertSame(
				'COMPLETED',
				$row['research_status']
			);
			$this->assertSame('[]', $row['manual']);

			// identity_fields/latest_attempt live inside
			// the JSONB evidence; no extra columns needed.
			$this->assertNotFalse(pg_query(
				self::$connection,
				'UPDATE sales_companies SET ' .
				'research_status = ' .
				'\'INSUFFICIENT_EVIDENCE\', ' .
				'identity_source = \'MANUAL\', ' .
				'manually_verified_fields = ' .
				'\'["city"]\'::jsonb, ' .
				'research_evidence = ' .
				'\'{"identity_fields":[{"field":"city",' .
				'"value":"La Vega","state":"verified",' .
				'"strength":"manual"}],' .
				'"latest_attempt":{"unknowns":["City"]}}\'::jsonb'
			));

			// Check constraints reject invalid values.
			$this->assertFalse(@pg_query(
				self::$connection,
				'UPDATE sales_companies SET ' .
				'identity_source = \'GUessed\''
			));
			$this->assertFalse(@pg_query(
				self::$connection,
				'UPDATE sales_companies SET ' .
				'manually_verified_fields = ' .
				'\'{"city":true}\'::jsonb'
			));
		} finally {
			// Restore the dump schema for the remaining
			// tests, whatever happened above.
			pg_query(self::$connection, $dropAiTables);
			$dump = file_get_contents(
				dirname(__DIR__, 3) .
				'/.conf/postgresql/postgresql-dump.sql'
			);
			if ($dump !== false) {
				pg_query(self::$connection, $dump);
			}
		}
	}

	public function testSecondResearchKeepsHistoricalEvidenceInPostgres(): void
	{
		$insert = pg_query(
			self::$connection,
			"INSERT INTO sales_companies (company_name) " .
			"VALUES ('X') RETURNING sales_company_id"
		);
		$this->assertNotFalse($insert);
		$companyId =
			(int)pg_fetch_result($insert, 0, 0);

		$service =
			new \App\AiSales\SalesCompanyService(
				new SalesCompanyRepository()
			);

		$officialUrl =
			'https://official.example.com/about';

		$service->completeResearch(
			$companyId,
			[
				'company_name' => 'X',
				'manually_verified_fields' => '[]'
			],
			[
				'outcome' => 'COMPLETED',
				'summary' => 'First summary.',
				'verified_name' => 'X, S.R.L.',
				'country' => 'Dominican Republic',
				'country_code' => 'DO',
				'city' => 'Santiago',
				'sources' => [$officialUrl],
				'claims' => [],
				'unknowns' => [],
				'evidence' => [
					[
						'index' => 0,
						'url' => $officialUrl,
						'source_url' => $officialUrl,
						'source_type' =>
							'official_website',
						'strength' => 'official',
						'title' => 'About X',
						'page_kind' => 'about',
						'retrieved' => true,
						'corroborated' => true
					]
				],
				'identity_fields' => [
					[
						'field' => 'country',
						'value' => 'Dominican Republic',
						'state' => 'verified',
						'strength' => 'official',
						'source_indexes' => [0],
						'source_urls' => [$officialUrl]
					]
				]
			]
		);

		$row = pg_fetch_assoc(pg_query_params(
			self::$connection,
			'SELECT * FROM sales_companies ' .
			'WHERE sales_company_id = $1',
			[$companyId]
		));
		$this->assertIsArray($row);

		// Weaker second research reusing index 0 for a
		// different URL must not orphan the retained
		// official country evidence in PostgreSQL.
		$service->completeResearch(
			$companyId,
			$row,
			[
				'outcome' => 'COMPLETED',
				'summary' => 'Second summary.',
				'verified_name' => 'X, S.R.L.',
				'country' => 'Panama',
				'country_code' => 'PA',
				'sources' => [
					'https://directory.example.com/x'
				],
				'claims' => [],
				'unknowns' => [],
				'evidence' => [
					[
						'index' => 0,
						'url' =>
							'https://directory.example.com/x',
						'source_url' =>
							'https://directory.example.com/x',
						'source_type' =>
							'external_search_result',
						'strength' => 'external',
						'title' => 'Directory X',
						'page_kind' => 'search_result',
						'retrieved' => false,
						'corroborated' => false
					]
				],
				'identity_fields' => [
					[
						'field' => 'country',
						'value' => 'Panama',
						'state' => 'inferred',
						'strength' => 'inferred',
						'source_indexes' => [0],
						'source_urls' => [
							'https://directory.example.com/x'
						]
					]
				]
			]
		);

		$row = pg_fetch_assoc(pg_query_params(
			self::$connection,
			'SELECT country, research_sources, ' .
			'research_evidence::text AS evidence ' .
			'FROM sales_companies ' .
			'WHERE sales_company_id = $1',
			[$companyId]
		));

		$this->assertSame(
			'Dominican Republic',
			$row['country']
		);

		$evidence =
			json_decode($row['evidence'], true);

		$byIndex = [];
		foreach ($evidence['evidence'] as $entry) {
			$byIndex[$entry['index']] = $entry;
		}

		$country = null;
		foreach ($evidence['identity_fields'] as $entry) {
			if ($entry['field'] === 'country') {
				$country = $entry;
			}
		}

		$this->assertNotNull($country);
		$this->assertSame(
			[$officialUrl],
			$country['source_urls']
		);
		$this->assertSame(
			$officialUrl,
			$byIndex[$country['source_indexes'][0]]['url']
		);
		$this->assertSame(
			[
				'https://directory.example.com/x',
				$officialUrl
			],
			json_decode($row['research_sources'], true)
		);
	}

	public function testResearchRerunClaimIsExclusiveAndPreservesExistingRecords(): void
	{
		$evidence = json_encode([
			'claims' => [],
			'unknowns' => [],
			'evidence' => [],
			'identity_fields' => [
				[
					'field' => 'city',
					'value' => 'Santo Domingo',
					'state' => 'verified',
					'strength' => 'manual',
					'source_indexes' => [],
					'source_urls' => []
				]
			]
		]);

		$insert = pg_query_params(
			self::$connection,
			"INSERT INTO sales_companies (
				company_name, domain, city,
				verified_name, ai_researched,
				research_status, research_summary,
				research_evidence,
				manually_verified_fields,
				qualification_status,
				qualification_score,
				qualification_level,
				contact_search_status
			) VALUES (
				'Rodasi', 'rodasi.net',
				'Santo Domingo', 'Rodasi, S.R.L.',
				TRUE, 'COMPLETED', 'Old summary.',
				$1::jsonb, '[\"city\"]'::jsonb,
				'COMPLETED', 73, 'HIGH', 'COMPLETED'
			) RETURNING sales_company_id",
			[$evidence]
		);
		$this->assertNotFalse($insert);
		$companyId =
			(int)pg_fetch_result($insert, 0, 0);

		$contactId = $this->insertReturningId(
			'INSERT INTO sales_contacts ' .
			'(sales_company_id, email) VALUES (' .
			$companyId .
			", 'info@rodasi.net') " .
			'RETURNING sales_contact_id'
		);

		$leadId = $this->insertReturningId(
			'INSERT INTO sales_leads ' .
			'(sales_company_id, primary_contact_id, ' .
			'score) VALUES (' .
			$companyId . ', ' . $contactId .
			', 73) RETURNING sales_lead_id'
		);

		$conversationId = $this->insertReturningId(
			'INSERT INTO sales_conversations ' .
			'(sales_lead_id, sales_contact_id) ' .
			'VALUES (' . $leadId . ', ' .
			$contactId .
			') RETURNING conversation_id'
		);

		$this->insertReturningId(
			'INSERT INTO sales_messages ' .
			'(conversation_id, direction, ' .
			'sender_type, message, status) VALUES (' .
			$conversationId .
			", 'OUTBOUND', 'USER', " .
			"'Existing message.', 'SENT') " .
			'RETURNING sales_message_id'
		);

		$service =
			new \App\AiSales\SalesCompanyService(
				new SalesCompanyRepository()
			);

		// The existing COMPLETED prospect claims for
		// a re-run on the same row.
		$this->assertTrue(
			$service->claimResearchRun($companyId)
		);

		$row = pg_fetch_assoc(pg_query_params(
			self::$connection,
			'SELECT research_status ' .
			'FROM sales_companies ' .
			'WHERE sales_company_id = $1',
			[$companyId]
		));
		$this->assertSame(
			'RESEARCHING',
			$row['research_status']
		);

		// A concurrent run for the same company,
		// through an independent connection, is
		// rejected and changes nothing.
		$second = self::connect();

		try {
			$GLOBALS['sql'] = $second;

			$this->assertFalse(
				$service->claimResearchRun(
					$companyId
				)
			);
		} finally {
			$GLOBALS['sql'] = self::$connection;
			pg_close($second);
		}

		// A different company is not blocked, unless
		// its downstream qualification stage is
		// freshly in progress.
		$otherId = $this->insertReturningId(
			"INSERT INTO sales_companies " .
			"(company_name, research_status, " .
			"qualification_status, updated_at) " .
			"VALUES ('Other', 'COMPLETED', " .
			"'QUALIFYING', CURRENT_TIMESTAMP) " .
			'RETURNING sales_company_id'
		);

		$this->assertFalse(
			$service->claimResearchRun($otherId)
		);

		pg_query_params(
			self::$connection,
			'UPDATE sales_companies SET ' .
			'updated_at = CURRENT_TIMESTAMP - ' .
			"INTERVAL '6 minutes' " .
			'WHERE sales_company_id = $1',
			[$otherId]
		);

		$this->assertTrue(
			$service->claimResearchRun($otherId)
		);

		// An abandoned RESEARCHING run (older than
		// the five-minute recovery window, far above
		// the 52-second workflow budget) can be
		// claimed again instead of being stuck.
		pg_query_params(
			self::$connection,
			'UPDATE sales_companies SET ' .
			'updated_at = CURRENT_TIMESTAMP - ' .
			"INTERVAL '6 minutes' " .
			'WHERE sales_company_id = $1',
			[$companyId]
		);

		$this->assertTrue(
			$service->claimResearchRun($companyId)
		);

		// Research-only completion updates the
		// research result while the manually
		// verified city, score and every related
		// record stay exactly as they were.
		$company = pg_fetch_assoc(pg_query_params(
			self::$connection,
			'SELECT * FROM sales_companies ' .
			'WHERE sales_company_id = $1',
			[$companyId]
		));

		$service->completeResearch(
			$companyId,
			$company,
			[
				'outcome' => 'COMPLETED',
				'summary' => 'New verified summary.',
				'verified_name' => 'Rodasi, S.R.L.',
				'country' => 'Dominican Republic',
				'country_code' => 'DO',
				'city' => 'Panama City',
				'sources' => [
					'https://rodasi.net/'
				],
				'claims' => [],
				'unknowns' => [],
				'evidence' => [],
				'identity_fields' => [
					[
						'field' => 'city',
						'value' => 'Panama City',
						'state' => 'inferred',
						'strength' => 'inferred',
						'source_indexes' => [],
						'source_urls' => []
					]
				]
			]
		);

		$row = pg_fetch_assoc(pg_query_params(
			self::$connection,
			'SELECT research_status, ' .
			'research_summary, city, ' .
			'qualification_status, ' .
			'qualification_score, ' .
			'qualification_level, ' .
			'contact_search_status ' .
			'FROM sales_companies ' .
			'WHERE sales_company_id = $1',
			[$companyId]
		));

		$this->assertSame(
			'COMPLETED',
			$row['research_status']
		);
		$this->assertSame(
			'New verified summary.',
			$row['research_summary']
		);
		$this->assertSame(
			'Santo Domingo',
			$row['city']
		);
		$this->assertSame(
			'COMPLETED',
			$row['qualification_status']
		);
		$this->assertSame(
			'73',
			(string)$row['qualification_score']
		);
		$this->assertSame(
			'HIGH',
			$row['qualification_level']
		);
		$this->assertSame(
			'COMPLETED',
			$row['contact_search_status']
		);

		foreach (
			[
				'sales_contacts',
				'sales_leads',
				'sales_conversations',
				'sales_messages'
			] as $table
		) {
			$count = pg_fetch_result(
				pg_query(
					self::$connection,
					'SELECT COUNT(*) FROM ' . $table
				),
				0,
				0
			);

			$this->assertSame(
				'1',
				(string)$count,
				$table . ' must not be duplicated'
			);
		}

		$message = pg_fetch_result(
			pg_query(
				self::$connection,
				'SELECT message FROM sales_messages'
			),
			0,
			0
		);
		$this->assertSame(
			'Existing message.',
			$message
		);

		$companies = pg_fetch_result(
			pg_query(
				self::$connection,
				"SELECT COUNT(*) FROM sales_companies " .
				"WHERE domain = 'rodasi.net'"
			),
			0,
			0
		);
		$this->assertSame(
			'1',
			(string)$companies
		);
	}


	public function testMigration001UpgradesPreP1SchemaAndIsIdempotent(): void
	{
		$migration = file_get_contents(
			dirname(__DIR__, 3) .
			'/.conf/postgresql/migrations/001_ai_sales_p1.sql'
		);
		$this->assertNotFalse(
			$migration,
			'Could not read 001_ai_sales_p1.sql'
		);

		$dropAiTables = 'DROP TABLE IF EXISTS ' .
			'sales_outreach_jobs, sales_contact_suppressions, ' .
			'sales_qualification_history, ' .
			'sales_research_jobs, sales_discovery_jobs, ' .
			'sales_ai_draft_jobs, ' .
			'sales_message_reads, ' .
			'sales_messages, sales_activities, ' .
			'sales_conversations, sales_leads, ' .
			'sales_contacts, sales_companies CASCADE';

		try {
			// Simulate a pre-P1 production schema: only an
			// old sales_messages table, without the P1
			// columns, jobs or reads tables.
			$this->assertNotFalse(
				pg_query(self::$connection, $dropAiTables)
			);
			$this->assertNotFalse(pg_query(
				self::$connection,
				'CREATE TABLE sales_messages (' .
				'sales_message_id SERIAL PRIMARY KEY, ' .
				'conversation_id INTEGER NOT NULL, ' .
				'direction VARCHAR(20) NOT NULL, ' .
				'sender_type VARCHAR(20) NOT NULL, ' .
				'subject VARCHAR(500), ' .
				'message TEXT NOT NULL, ' .
				'provider_message_id VARCHAR(500), ' .
				'status VARCHAR(30) DEFAULT \'RECEIVED\')'
			));
			$this->assertNotFalse(pg_query(
				self::$connection,
				'INSERT INTO sales_messages ' .
				'(conversation_id, direction, sender_type, ' .
				'message, provider_message_id) VALUES ' .
				'(1, \'INBOUND\', \'CONTACT\', \'One\', ' .
				'\'<dup@example>\'), ' .
				'(1, \'INBOUND\', \'CONTACT\', \'Two\', ' .
				'\'dup@example\')'
			));

			// Duplicate normalized provider ids abort the
			// migration in preflight and roll everything
			// back: no jobs table is left behind.
			$failed = @pg_query(
				self::$connection,
				$migration
			);
			$this->assertFalse(
				$failed,
				'Migration must reject duplicate provider ids.'
			);
			$this->assertStringContainsString(
				'duplicated provider_message_id',
				pg_last_error(self::$connection)
			);
			$jobs = pg_query(
				self::$connection,
				"SELECT to_regclass(" .
				"'public.sales_ai_draft_jobs') IS NULL AS absent"
			);
			$this->assertSame(
				't',
				pg_fetch_result($jobs, 0, 'absent'),
				'Failed migration must roll back completely.'
			);

			// Resolve the duplicate manually, as production
			// operators are instructed to do, and rerun.
			$this->assertNotFalse(pg_query(
				self::$connection,
				'DELETE FROM sales_messages ' .
				'WHERE provider_message_id = \'dup@example\''
			));
			$this->assertNotFalse(
				pg_query(self::$connection, $migration),
				pg_last_error(self::$connection)
			);

			// Existing data survives and the final schema
			// is present.
			$count = pg_query(
				self::$connection,
				'SELECT count(*) AS total FROM sales_messages'
			);
			$this->assertSame(
				'1',
				pg_fetch_result($count, 0, 'total')
			);
			foreach (
				[
					'sales_companies',
					'sales_contacts',
					'sales_leads',
					'sales_conversations',
					'sales_ai_draft_jobs',
					'sales_activities',
					'sales_message_reads'
				] as $table
			) {
				$exists = pg_query_params(
					self::$connection,
					'SELECT to_regclass($1) IS NOT NULL AS present',
					['public.' . $table]
				);
				$this->assertSame(
					't',
					pg_fetch_result($exists, 0, 'present'),
					"Missing table {$table} after migration."
				);
			}
			$columns = pg_query(
				self::$connection,
				'SELECT count(*) AS total ' .
				'FROM information_schema.columns ' .
				"WHERE table_schema = 'public' " .
				"AND table_name = 'sales_messages' " .
				'AND column_name IN (' .
				"'source_inbound_message_id', " .
				"'send_claim_token', 'send_attempt_history', " .
				"'post_send_pending', 'smtp_accepted_at')"
			);
			$this->assertSame(
				'5',
				pg_fetch_result($columns, 0, 'total')
			);

			// Idempotent: a second run is a no-op success,
			// as is running it over a fresh database with
			// no AI Sales tables at all.
			$this->assertNotFalse(
				pg_query(self::$connection, $migration),
				pg_last_error(self::$connection)
			);
			$this->assertNotFalse(
				pg_query(self::$connection, $dropAiTables)
			);
			$this->assertNotFalse(
				pg_query(self::$connection, $migration),
				pg_last_error(self::$connection)
			);
		} finally {
			// Restore the dump schema for the remaining
			// tests, whatever happened above.
			pg_query(self::$connection, $dropAiTables);
			$dump = file_get_contents(
				dirname(__DIR__, 3) .
				'/.conf/postgresql/postgresql-dump.sql'
			);
			if ($dump !== false) {
				pg_query(self::$connection, $dump);
			}
		}
	}

	public function testMigrationRunnerStatusApplyChecksumAndRollback(): void
	{
		// Exercises the actual bin/migrate-database.sh
		// runner (native mode, psql) against the guarded
		// test database: --status with absent
		// schema_migrations, --status connection failure,
		// fresh apply, idempotent re-run, checksum
		// mismatch abort and per-migration rollback.
		$root = dirname(__DIR__, 3);
		$runner = $root . '/bin/migrate-database.sh';
		$this->assertFileExists($runner);

		$envNames = [
			'DB_HOST', 'DB_PORT', 'DB_USER', 'DB_NAME',
			'PGPASSWORD',
		];
		$savedEnv = [];
		foreach ($envNames as $name) {
			$savedEnv[$name] = getenv($name);
		}
		putenv('DB_HOST=' . getenv('AI_SALES_PG_HOST'));
		putenv('DB_PORT=' . getenv('AI_SALES_PG_PORT'));
		putenv('DB_USER=' . getenv('AI_SALES_PG_USER'));
		putenv('DB_NAME=' . getenv('AI_SALES_PG_DB'));
		putenv(
			'PGPASSWORD=' .
			getenv('AI_SALES_PG_PASSWORD')
		);

		$run = function (
			string $script,
			bool $status = false
		): array {
			$command = 'bash ' . escapeshellarg($script) .
				' native' . ($status ? ' --status' : '') .
				' 2>&1; echo __EXIT__:$?';
			$output = (string)shell_exec($command);
			$exit = -1;
			if (preg_match(
				'/__EXIT__:(\d+)\s*$/',
				$output,
				$matches
			)) {
				$exit = (int)$matches[1];
				$output = preg_replace(
					'/__EXIT__:\d+\s*$/',
					'',
					$output
				);
			}
			return [$exit, $output];
		};

		$tempTrees = [];
		$makeTree = function (
			bool $tamperMigration,
			bool $failingThird
		) use ($root, $runner, &$tempTrees): string {
			$tree = sys_get_temp_dir() .
				'/ai-sales-runner-test-' .
				bin2hex(random_bytes(6));
			mkdir($tree . '/bin', 0777, true);
			mkdir(
				$tree . '/.conf/postgresql/migrations',
				0777,
				true
			);
			copy($runner, $tree . '/bin/migrate-database.sh');
			$migration = file_get_contents(
				$root .
				'/.conf/postgresql/migrations/' .
				'001_ai_sales_p1.sql'
			);
			if ($tamperMigration) {
				$migration .= "\n-- tampered after apply\n";
			}
			file_put_contents(
				$tree .
				'/.conf/postgresql/migrations/' .
				'001_ai_sales_p1.sql',
				$migration
			);
			copy(
				$root .
				'/.conf/postgresql/migrations/' .
				'002_ai_sales_discovery_jobs.sql',
				$tree .
				'/.conf/postgresql/migrations/' .
				'002_ai_sales_discovery_jobs.sql'
			);
			if ($failingThird) {
				file_put_contents(
					$tree .
					'/.conf/postgresql/migrations/' .
					'099_runner_rollback_probe.sql',
					"CREATE TABLE runner_rollback_probe " .
					"(id INTEGER);\nSELECT 1 / 0;\n"
				);
			}
			$tempTrees[] = $tree;
			return $tree .
				'/bin/migrate-database.sh';
		};

		$dropAiTables = 'DROP TABLE IF EXISTS ' .
			'sales_outreach_jobs, sales_contact_suppressions, ' .
			'sales_qualification_history, ' .
			'sales_research_jobs, sales_discovery_jobs, ' .
			'sales_ai_draft_jobs, ' .
			'sales_message_reads, ' .
			'sales_messages, sales_activities, ' .
			'sales_conversations, sales_leads, ' .
			'sales_contacts, sales_companies CASCADE';

		try {
			// Fresh state: no AI Sales tables and no
			// schema_migrations (core users stays).
			pg_query(
				self::$connection,
				'DROP TABLE IF EXISTS schema_migrations, ' .
				'runner_rollback_probe CASCADE'
			);
			pg_query(self::$connection, $dropAiTables);

			// --status, absent table: PENDING + note,
			// exit 0, and still read-only.
			[$exit, $output] = $run($runner, true);
			$this->assertSame(0, $exit, $output);
			$this->assertStringContainsString(
				'PENDING  001_ai_sales_p1.sql',
				$output
			);
			$this->assertStringContainsString(
				'PENDING  002_ai_sales_discovery_jobs.sql',
				$output
			);
			$this->assertStringContainsString(
				'schema_migrations table does not exist',
				$output
			);
			$exists = pg_query(
				self::$connection,
				"SELECT to_regclass(" .
				"'public.schema_migrations') IS NULL"
			);
			$this->assertSame(
				't',
				pg_fetch_result($exists, 0, 0),
				'--status must not create schema_migrations.'
			);

			// --status, connection failure: nonzero,
			// error shown, never reported as PENDING.
			putenv('DB_HOST=127.0.0.1');
			putenv('DB_PORT=55999');
			[$exit, $output] = $run($runner, true);
			putenv('DB_HOST=' . getenv('AI_SALES_PG_HOST'));
			putenv('DB_PORT=' . getenv('AI_SALES_PG_PORT'));
			$this->assertNotSame(0, $exit, $output);
			$this->assertStringContainsString(
				'ERROR: could not query database',
				$output
			);
			$this->assertStringNotContainsString(
				'PENDING',
				$output
			);

			// Fresh apply through the runner.
			[$exit, $output] = $run($runner);
			$this->assertSame(0, $exit, $output);
			$this->assertStringContainsString(
				'Applying migration: 001_ai_sales_p1.sql',
				$output
			);
			$this->assertStringContainsString(
				'Applying migration: ' .
				'002_ai_sales_discovery_jobs.sql',
				$output
			);
			$rows = pg_fetch_all(pg_query(
				self::$connection,
				'SELECT version, checksum ' .
				'FROM schema_migrations ORDER BY version'
			));
			$this->assertSame(
				[
					'001_ai_sales_p1.sql',
					'002_ai_sales_discovery_jobs.sql',
					'003_ai_sales_verified_research.sql',
					'004_ai_sales_research_jobs.sql',
					'005_ai_sales_contact_discovery.sql',
					'006_ai_sales_evidence_qualification.sql',
					'007_ai_sales_personalized_outreach.sql',
					'008_ai_sales_reliable_inbound_sync.sql',
					'009_ai_sales_inbound_classification.sql',
				'010_ai_sales_manual_replies.sql',
				'011_ai_sales_follow_up_scheduling.sql',
				],
				array_column($rows, 'version')
			);
			foreach ($rows as $row) {
				$this->assertSame(
					64,
					strlen($row['checksum'])
				);
			}
			$discovery = pg_query(
				self::$connection,
				'SELECT to_regclass(' .
				"'public.sales_discovery_jobs') IS NOT NULL"
			);
			$this->assertSame(
				't',
				pg_fetch_result($discovery, 0, 0)
			);
			$jobs = pg_query(
				self::$connection,
				"SELECT to_regclass(" .
				"'public.sales_ai_draft_jobs') IS NOT NULL"
			);
			$this->assertSame(
				't',
				pg_fetch_result($jobs, 0, 0)
			);

			// Idempotent re-run and APPLIED status.
			[$exit, $output] = $run($runner);
			$this->assertSame(0, $exit, $output);
			$this->assertStringContainsString(
				'Already applied: 001_ai_sales_p1.sql',
				$output
			);
			$this->assertStringContainsString(
				'Already applied: ' .
				'002_ai_sales_discovery_jobs.sql',
				$output
			);
			$count = pg_query(
				self::$connection,
				'SELECT count(*) FROM schema_migrations'
			);
			$this->assertSame(
				'11',
				pg_fetch_result($count, 0, 0)
			);
			[$exit, $output] = $run($runner, true);
			$this->assertSame(0, $exit, $output);
			$this->assertStringContainsString(
				'APPLIED  001_ai_sales_p1.sql',
				$output
			);
			$this->assertStringContainsString(
				'APPLIED  002_ai_sales_discovery_jobs.sql',
				$output
			);

			// Checksum mismatch: changed file for an
			// applied migration aborts, nonzero.
			[$exit, $output] = $run($makeTree(true, false));
			$this->assertNotSame(0, $exit, $output);
			$this->assertStringContainsString(
				'different checksum',
				$output
			);

			// Rollback: a failing migration leaves
			// neither its table nor its
			// schema_migrations row behind.
			[$exit, $output] = $run($makeTree(false, true));
			$this->assertNotSame(0, $exit, $output);
			$probe = pg_query(
				self::$connection,
				"SELECT to_regclass(" .
				"'public.runner_rollback_probe') IS NULL"
			);
			$this->assertSame(
				't',
				pg_fetch_result($probe, 0, 0),
				'Failed migration must roll back completely.'
			);
			$count = pg_query(
				self::$connection,
				'SELECT count(*) FROM schema_migrations ' .
				"WHERE version LIKE '099_%'"
			);
			$this->assertSame(
				'0',
				pg_fetch_result($count, 0, 0)
			);
		} finally {
			foreach ($tempTrees as $tree) {
				foreach ([
					'/bin/migrate-database.sh',
					'/.conf/postgresql/migrations/' .
						'001_ai_sales_p1.sql',
					'/.conf/postgresql/migrations/' .
						'099_runner_rollback_probe.sql',
				] as $file) {
					if (file_exists($tree . $file)) {
						unlink($tree . $file);
					}
				}
				@rmdir($tree . '/.conf/postgresql/migrations');
				@rmdir($tree . '/.conf/postgresql');
				@rmdir($tree . '/.conf');
				@rmdir($tree . '/bin');
				@rmdir($tree);
			}
			foreach ($savedEnv as $name => $value) {
				putenv($value === false
					? $name
					: $name . '=' . $value);
			}
			// Restore the dump schema for the
			// remaining tests, whatever happened.
			pg_query(
				self::$connection,
				'DROP TABLE IF EXISTS schema_migrations, ' .
				'runner_rollback_probe CASCADE'
			);
			pg_query(self::$connection, $dropAiTables);
			$dump = file_get_contents(
				$root . '/.conf/postgresql/postgresql-dump.sql'
			);
			if ($dump !== false) {
				pg_query(self::$connection, $dump);
			}
		}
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

		$acquired = 'f';
		try {
			$deadline = microtime(true) + 5.0;
			while (microtime(true) < $deadline) {
				$result = pg_query_params(
					self::$connection,
					'SELECT pg_try_advisory_lock(6953, $1)',
					[$conversationId]
				);
				$acquired = pg_fetch_result($result, 0, 0);
				if ($acquired === 't') {
					break;
				}
				usleep(50000);
			}
			$this->assertSame(
				't',
				$acquired,
				'Closing the connection must release the lock.'
			);
		} finally {
			if ($acquired === 't') {
				pg_query_params(
					self::$connection,
					'SELECT pg_advisory_unlock(6953, $1)',
					[$conversationId]
				);
			}
		}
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
	private function jobRow(int $sourceId): ?array
	{
		$result = pg_query_params(
			self::$connection,
			'SELECT * FROM sales_ai_draft_jobs ' .
			'WHERE source_inbound_message_id = $1',
			[$sourceId]
		);
		$row = pg_fetch_assoc($result);
		return $row === false ? null : $row;
	}

	private function makeJobDue(int $sourceId): void
	{
		pg_query_params(
			self::$connection,
			'UPDATE sales_ai_draft_jobs ' .
			'SET next_attempt_at = ' .
			'CURRENT_TIMESTAMP - INTERVAL \'1 second\' ' .
			'WHERE source_inbound_message_id = $1',
			[$sourceId]
		);
	}

	public function testEnqueueIsIdempotent(): void
	{
		$conversationId = $this->insertConversation();
		$sourceId = $this->insertInbound($conversationId);
		$jobs = new \App\AiSales\SalesAiDraftJobRepository();

		$this->assertTrue($jobs->enqueue($sourceId));
		$this->assertFalse($jobs->enqueue($sourceId));
		$this->assertSame(
			'PENDING',
			$this->jobRow($sourceId)['status']
		);
	}

	public function testMessageAndJobRegistrationIsAtomic(): void
	{
		$conversationId = $this->insertConversation();
		$jobs = new \App\AiSales\SalesAiDraftJobRepository();

		pg_query(self::$connection, 'BEGIN');
		$sourceId = $this->insertInbound($conversationId);
		$jobs->enqueue($sourceId);
		pg_query(self::$connection, 'ROLLBACK');

		$this->assertNull($this->jobRow($sourceId));

		$count = pg_query_params(
			self::$connection,
			'SELECT COUNT(*) FROM sales_messages ' .
			'WHERE sales_message_id = $1',
			[$sourceId]
		);
		$this->assertSame(
			'0',
			pg_fetch_result($count, 0, 0)
		);

		pg_query(self::$connection, 'BEGIN');
		$sourceId = $this->insertInbound($conversationId);
		$jobs->enqueue($sourceId);
		pg_query(self::$connection, 'COMMIT');

		$this->assertNotNull($this->jobRow($sourceId));
	}

	public function testClaimIsExclusiveAcrossWorkers(): void
	{
		$conversationId = $this->insertConversation();
		$sourceId = $this->insertInbound($conversationId);
		$jobs = new \App\AiSales\SalesAiDraftJobRepository();
		$jobs->enqueue($sourceId);

		$claimed = $jobs->claimNext('worker-a');
		$this->assertSame(
			$sourceId,
			(int)$claimed['source_inbound_message_id']
		);
		$this->assertSame(
			'PROCESSING',
			$claimed['status']
		);

		$this->assertNull($jobs->claimNext('worker-b'));
	}

	public function testBackoffAndDefinitiveFailureTransitions(): void
	{
		$conversationId = $this->insertConversation();
		$sourceId = $this->insertInbound($conversationId);
		$jobs = new \App\AiSales\SalesAiDraftJobRepository();
		$jobs->enqueue($sourceId);

		$jobs->claimNext('w1');
		$afterFirst = $jobs->recordFailure(
			$sourceId,
			'w1',
			'AI provider timeout'
		);
		$this->assertSame('1', $afterFirst['attempts']);
		$this->assertSame('PENDING', $afterFirst['status']);
		$delay = strtotime($afterFirst['next_attempt_at'])
			- time();
		$this->assertGreaterThanOrEqual(50, $delay);
		$this->assertLessThanOrEqual(70, $delay);

		$this->makeJobDue($sourceId);
		$jobs->claimNext('w2');
		$afterSecond = $jobs->recordFailure(
			$sourceId,
			'w2',
			'AI provider timeout'
		);
		$this->assertSame('2', $afterSecond['attempts']);
		$delay = strtotime($afterSecond['next_attempt_at'])
			- time();
		$this->assertGreaterThanOrEqual(110, $delay);
		$this->assertLessThanOrEqual(130, $delay);

		$this->makeJobDue($sourceId);
		$jobs->claimNext('w3');
		$afterThird = $jobs->recordFailure(
			$sourceId,
			'w3',
			'AI provider timeout'
		);
		$this->assertSame('3', $afterThird['attempts']);
		$this->assertSame('FAILED', $afterThird['status']);
	}

	public function testDefinitiveErrorFailsImmediately(): void
	{
		$conversationId = $this->insertConversation();
		$sourceId = $this->insertInbound($conversationId);
		$jobs = new \App\AiSales\SalesAiDraftJobRepository();
		$jobs->enqueue($sourceId);
		$jobs->claimNext('w1');

		$updated = $jobs->recordFailure(
			$sourceId,
			'w1',
			'Sales contact not found',
			true
		);

		$this->assertSame('FAILED', $updated['status']);
		$this->assertSame('1', $updated['attempts']);
	}

	public function testAbandonedJobRecoveryAndOldWorkerProtection(): void
	{
		$conversationId = $this->insertConversation();
		$sourceId = $this->insertInbound($conversationId);
		$jobs = new \App\AiSales\SalesAiDraftJobRepository();
		$jobs->enqueue($sourceId);
		$jobs->claimNext('old-worker');

		pg_query_params(
			self::$connection,
			'UPDATE sales_ai_draft_jobs ' .
			'SET claimed_at = CURRENT_TIMESTAMP ' .
			'- INTERVAL \'1000 seconds\' ' .
			'WHERE source_inbound_message_id = $1',
			[$sourceId]
		);

		$this->assertSame(1, $jobs->recoverAbandoned());
		$recovered = $jobs->claimNext('new-worker');
		$this->assertSame(
			$sourceId,
			(int)$recovered['source_inbound_message_id']
		);

		$this->assertFalse(
			$jobs->markCompleted($sourceId, 'old-worker')
		);
		$this->assertNull(
			$jobs->recordFailure(
				$sourceId,
				'old-worker',
				'late failure'
			)
		);
		$this->assertTrue(
			$jobs->markCompleted($sourceId, 'new-worker')
		);
		$this->assertSame(
			'COMPLETED',
			$this->jobRow($sourceId)['status']
		);
	}

	public function testReleaseWithoutAttemptKeepsAttempts(): void
	{
		$conversationId = $this->insertConversation();
		$sourceId = $this->insertInbound($conversationId);
		$jobs = new \App\AiSales\SalesAiDraftJobRepository();
		$jobs->enqueue($sourceId);
		$jobs->claimNext('w1');

		$this->assertTrue(
			$jobs->releaseWithoutAttempt($sourceId, 'w1')
		);

		$row = $this->jobRow($sourceId);
		$this->assertSame('PENDING', $row['status']);
		$this->assertSame('0', $row['attempts']);
	}

	public function testProcessorReconcilesExistingDraft(): void
	{
		$conversationId = $this->insertConversation();
		$sourceId = $this->insertInbound($conversationId);

		pg_query(
			self::$connection,
			'INSERT INTO sales_messages ' .
			'(conversation_id, direction, sender_type, ' .
			'message, status, source_inbound_message_id) ' .
			"VALUES ({$conversationId}, 'OUTBOUND', 'AI', " .
			"'Existing draft.', 'PENDING_APPROVAL', " .
			"{$sourceId})"
		);

		$jobs = new \App\AiSales\SalesAiDraftJobRepository();
		$jobs->enqueue($sourceId);

		$service = $this->createMock(
			\App\AiSales\SalesMessageService::class
		);
		$service->expects($this->never())
			->method('generateAiDraft');

		$processor = new \App\AiSales\SalesAiDraftJobProcessor(
			$jobs,
			new \App\AiSales\SalesMessageRepository(),
			$service
		);

		$stats = $processor->process(10);
		$this->assertSame(1, $stats['completed']);
		$this->assertSame(
			'COMPLETED',
			$this->jobRow($sourceId)['status']
		);
	}

	public function testProcessorRecordsAiProviderFailure(): void
	{
		$conversationId = $this->insertConversation();
		$sourceId = $this->insertInbound($conversationId);
		$jobs = new \App\AiSales\SalesAiDraftJobRepository();
		$jobs->enqueue($sourceId);

		$service = $this->createMock(
			\App\AiSales\SalesMessageService::class
		);
		$service->method('generateAiDraft')
			->willThrowException(
				new RuntimeException(
					'AI provider unavailable token=secret123'
				)
			);

		$processor = new \App\AiSales\SalesAiDraftJobProcessor(
			$jobs,
			new \App\AiSales\SalesMessageRepository(),
			$service
		);

		$stats = $processor->process(10);
		$this->assertSame(1, $stats['failed']);

		$row = $this->jobRow($sourceId);
		$this->assertSame('PENDING', $row['status']);
		$this->assertSame('1', $row['attempts']);
		$this->assertStringNotContainsString(
			'secret123',
			$row['last_error']
		);
	}

	public function testProcessorHandlesMultipleInboundMessages(): void
	{
		$conversationId = $this->insertConversation();
		$first = $this->insertInbound(
			$conversationId,
			'First.'
		);
		$second = $this->insertInbound(
			$conversationId,
			'Second.'
		);
		$jobs = new \App\AiSales\SalesAiDraftJobRepository();
		$jobs->enqueue($first);
		$jobs->enqueue($second);

		$seen = [];
		$service = $this->createMock(
			\App\AiSales\SalesMessageService::class
		);
		$service->method('generateAiDraft')
			->willReturnCallback(
				function (
					int $conversationId,
					?int $sourceId
				) use (&$seen): array {
					$seen[] = $sourceId;
					return [
						'sales_message_id' => 900 + $sourceId,
						'source_inbound_message_id' =>
							$sourceId,
						'created' => true
					];
				}
			);

		$processor = new \App\AiSales\SalesAiDraftJobProcessor(
			$jobs,
			new \App\AiSales\SalesMessageRepository(),
			$service
		);

		$stats = $processor->process(10);
		$this->assertSame(2, $stats['completed']);
		sort($seen);
		$expected = [$first, $second];
		sort($expected);
		$this->assertSame($expected, $seen);
	}

	public function testSchedulerRunsDraftJobProcessor(): void
	{
		$bin = file_get_contents(
			dirname(__DIR__, 3) .
			'/bin/process-sales-inbox.php'
		);

		$this->assertStringContainsString(
			'SalesAiDraftJobProcessor',
			$bin
		);
		$this->assertStringContainsString(
			'SalesSchedulerRunner',
			$bin
		);
	}

	private function realDraftService(
		int $conversationId,
		$agent
	): \App\AiSales\SalesMessageService {
		$conversationRepository = $this->createMock(
			\App\AiSales\SalesConversationRepository::class
		);
		$conversationRepository->method('findById')
			->willReturn([
				'conversation_id' => $conversationId,
				'sales_lead_id' => 1,
				'sales_contact_id' => 1,
				'channel' => 'EMAIL',
				'subject' => 'Integration',
				'status' => 'OPEN'
			]);

		$leadRepository = $this->createMock(
			\App\AiSales\SalesLeadRepository::class
		);
		$leadRepository->method('findById')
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
			\App\AiSales\SalesCompanyRepository::class
		);
		$companyRepository->method('findById')
			->willReturn([
				'sales_company_id' => 1,
				'company_name' => 'Integration AB',
				'language' => 'es'
			]);

		$contactRepository = $this->createMock(
			\App\AiSales\SalesContactRepository::class
		);
		$contactRepository->method('findById')
			->willReturn([
				'sales_contact_id' => 1,
				'sales_company_id' => 1,
				'first_name' => 'Integration',
				'last_name' => 'Contact',
				'email' => 'contact@example.com',
				'language' => 'es',
				'do_not_contact' => false
			]);

		return new \App\AiSales\SalesMessageService(
			new \App\AiSales\SalesMessageRepository(),
			$conversationRepository,
			$leadRepository,
			$companyRepository,
			$contactRepository,
			$agent
		);
	}

	public function testConcurrentClaimWithIndependentConnections(): void
	{
		$conversationId = $this->insertConversation();
		$sourceId = $this->insertInbound($conversationId);
		$jobs = new \App\AiSales\SalesAiDraftJobRepository();
		$jobs->enqueue($sourceId);

		$other = self::connect();

		pg_query(self::$connection, 'BEGIN');
		$claimed = $jobs->claimNext('worker-a');
		$this->assertNotNull($claimed);

		// Overlapping transaction on a second connection:
		// SKIP LOCKED means it cannot claim the same job.
		$GLOBALS['sql'] = $other;
		$this->assertNull($jobs->claimNext('worker-b'));
		$GLOBALS['sql'] = self::$connection;

		pg_query(self::$connection, 'COMMIT');
		pg_close($other);

		$this->assertNull($jobs->claimNext('worker-b'));
	}

	public function testConcurrentEnqueueIsIdempotent(): void
	{
		$conversationId = $this->insertConversation();
		$sourceId = $this->insertInbound($conversationId);
		$jobs = new \App\AiSales\SalesAiDraftJobRepository();
		$other = self::connect();

		try {
			pg_query(self::$connection, 'BEGIN');
			$this->assertTrue($jobs->enqueue($sourceId));

			$GLOBALS['sql'] = $other;
			pg_query(
				$other,
				"SET statement_timeout = '300ms'"
			);

			$blocked = false;
			try {
				@$jobs->enqueue($sourceId);
			} catch (RuntimeException $e) {
				$blocked = true;
				$this->assertSame(
					'Could not enqueue AI draft ' .
					'generation.',
					$e->getMessage()
				);
			}
			$this->assertTrue(
				$blocked,
				'Concurrent enqueue must block on the ' .
				'uncommitted insert and time out.'
			);
		} finally {
			$GLOBALS['sql'] = self::$connection;
			pg_query($other, 'ROLLBACK');
			pg_close($other);
		}

		$this->assertFalse($jobs->enqueue($sourceId));
	}

	public function testRealDraftPersistenceForMultipleInbound(): void
	{
		$conversationId = $this->insertConversation();
		$first = $this->insertInbound(
			$conversationId,
			'First question.'
		);
		$second = $this->insertInbound(
			$conversationId,
			'Second question.'
		);
		$jobs = new \App\AiSales\SalesAiDraftJobRepository();
		$jobs->enqueue($first);
		$jobs->enqueue($second);

		$agent = $this->createMock(
			\App\AiSales\AiSalesAgentClient::class
		);
		$agent->expects($this->exactly(2))
			->method('generateReply')
			->willReturn([
				'subject' => 'Re: Question',
				'message' => 'Draft answer.',
				'model' => 'integration-test'
			]);

		$processor = new \App\AiSales\SalesAiDraftJobProcessor(
			$jobs,
			new \App\AiSales\SalesMessageRepository(),
			$this->realDraftService($conversationId, $agent)
		);

		$stats = $processor->process(10);
		$this->assertSame(2, $stats['completed']);

		foreach ([$first, $second] as $sourceId) {
			$this->assertSame(
				'COMPLETED',
				$this->jobRow($sourceId)['status']
			);

			$result = pg_query_params(
				self::$connection,
				'SELECT * FROM sales_messages WHERE ' .
				'source_inbound_message_id = $1',
				[$sourceId]
			);
			$this->assertSame(1, pg_num_rows($result));
			$draft = pg_fetch_assoc($result);
			$this->assertSame(
				'PENDING_APPROVAL',
				$draft['status']
			);
			$this->assertSame(
				$conversationId,
				(int)$draft['conversation_id']
			);
			$this->assertNull($draft['sent_at']);
		}
	}

	public function testInvalidExistingDraftIsNotReconciled(): void
	{
		$conversationId = $this->insertConversation();
		$sourceId = $this->insertInbound($conversationId);

		pg_query(
			self::$connection,
			'INSERT INTO sales_messages ' .
			'(conversation_id, direction, sender_type, ' .
			'message, status, source_inbound_message_id) ' .
			"VALUES ({$conversationId}, 'OUTBOUND', 'AI', " .
			"'Broken draft.', 'FAILED', {$sourceId})"
		);

		$jobs = new \App\AiSales\SalesAiDraftJobRepository();
		$jobs->enqueue($sourceId);

		$service = $this->createMock(
			\App\AiSales\SalesMessageService::class
		);
		$service->expects($this->never())
			->method('generateAiDraft');

		$processor = new \App\AiSales\SalesAiDraftJobProcessor(
			$jobs,
			new \App\AiSales\SalesMessageRepository(),
			$service
		);

		$stats = $processor->process(10);
		$this->assertSame(1, $stats['failed']);
		$this->assertSame(
			'FAILED',
			$this->jobRow($sourceId)['status']
		);
	}

	public function testMailboxEnqueueFailureRollsBackMessage(): void
	{
		$conversationId = $this->insertConversation();

		$service = new \App\AiSales\SalesMessageService(
			new \App\AiSales\SalesMessageRepository(),
			new \App\AiSales\SalesConversationRepository(),
			new \App\AiSales\SalesLeadRepository()
		);

		$jobs = $this->createMock(
			\App\AiSales\SalesAiDraftJobRepository::class
		);
		$jobs->method('enqueue')
			->willThrowException(
				new RuntimeException('enqueue failed')
			);

		$processor = new \App\AiSales\SalesMailboxProcessor(
			$this->createMock(
				\App\AiSales\SalesMailboxClient::class
			),
			new \App\AiSales\SalesMessageRepository(),
			new \App\AiSales\SalesConversationRepository(),
			new \App\AiSales\SalesContactRepository(),
			$service,
			$jobs
		);

		try {
			$processor->registerInboundMessage(
				$conversationId,
				'Hello from email.',
				'Subject',
				'rollback-test@example.com'
			);
			$this->fail('Enqueue failure must propagate.');
		} catch (RuntimeException $e) {
			$this->assertSame(
				'enqueue failed',
				$e->getMessage()
			);
		}

		$count = pg_query(
			self::$connection,
			'SELECT COUNT(*) FROM sales_messages WHERE ' .
			"provider_message_id = " .
			"'<rollback-test@example.com>'"
		);
		$this->assertSame(
			'0',
			pg_fetch_result($count, 0, 0)
		);

		$lead = pg_query(
			self::$connection,
			'SELECT stage FROM sales_leads ' .
			'WHERE sales_lead_id = 1'
		);
		$this->assertSame(
			'NEW',
			pg_fetch_result($lead, 0, 0)
		);

		$conversation = pg_query_params(
			self::$connection,
			'SELECT status, last_message_at FROM ' .
			'sales_conversations WHERE ' .
			'conversation_id = $1',
			[$conversationId]
		);
		$row = pg_fetch_assoc($conversation);
		$this->assertSame('OPEN', $row['status']);
		$this->assertNull($row['last_message_at']);
	}

	public function testAdvisoryLockConflictReleasesWithoutAttempt(): void
	{
		$conversationId = $this->insertConversation();
		$sourceId = $this->insertInbound($conversationId);
		$jobs = new \App\AiSales\SalesAiDraftJobRepository();
		$jobs->enqueue($sourceId);

		// Another operation holds the short draft lock:
		// the provider call runs lock-free (manual
		// independence), but fenced finalization
		// conflicts, so nothing is persisted and the
		// job is released without consuming an attempt.
		$other = self::connect();
		pg_query_params(
			$other,
			'SELECT pg_try_advisory_lock(6953, $1)',
			[$conversationId]
		);

		$agent = $this->createMock(
			\App\AiSales\AiSalesAgentClient::class
		);
		$agent->expects($this->once())
			->method('generateReply')
			->willReturn([
				'subject' => 'Re: Hello',
				'message' => 'Draft answer.',
				'model' => 'test',
			]);

		$processor = new \App\AiSales\SalesAiDraftJobProcessor(
			$jobs,
			new \App\AiSales\SalesMessageRepository(),
			$this->realDraftService($conversationId, $agent)
		);

		$stats = $processor->process(10);

		pg_query_params(
			$other,
			'SELECT pg_advisory_unlock(6953, $1)',
			[$conversationId]
		);
		pg_close($other);

		$this->assertSame(1, $stats['released']);
		$row = $this->jobRow($sourceId);
		$this->assertSame('PENDING', $row['status']);
		$this->assertSame('0', $row['attempts']);
	}

	public function testRepeatedAbandonmentEndsInFailed(): void
	{
		$conversationId = $this->insertConversation();
		$sourceId = $this->insertInbound($conversationId);
		$jobs = new \App\AiSales\SalesAiDraftJobRepository();
		$jobs->enqueue($sourceId);

		for ($i = 0; $i < 3; $i++) {
			$this->makeJobDue($sourceId);
			$jobs->claimNext('crashed-worker');
			pg_query_params(
				self::$connection,
				'UPDATE sales_ai_draft_jobs SET ' .
				'claimed_at = CURRENT_TIMESTAMP ' .
				'- INTERVAL \'1000 seconds\' WHERE ' .
				'source_inbound_message_id = $1',
				[$sourceId]
			);
			$jobs->recoverAbandoned();
		}

		$row = $this->jobRow($sourceId);
		$this->assertSame('FAILED', $row['status']);
		$this->assertSame('3', $row['attempts']);
	}


	public function testAbandonedJobWithDraftCompletesOnLastAttempt(): void
	{
		$conversationId = $this->insertConversation();
		$sourceId = $this->insertInbound($conversationId);
		$jobs = new \App\AiSales\SalesAiDraftJobRepository();
		$jobs->enqueue($sourceId);

		// Draft persisted, worker interrupted before
		// marking COMPLETED, on the last attempt.
		pg_query(
			self::$connection,
			'INSERT INTO sales_messages ' .
			'(conversation_id, direction, sender_type, ' .
			'message, status, source_inbound_message_id) ' .
			"VALUES ({$conversationId}, 'OUTBOUND', 'AI', " .
			"'Persisted draft.', 'PENDING_APPROVAL', " .
			"{$sourceId})"
		);
		$jobs->claimNext('interrupted-worker');
		pg_query_params(
			self::$connection,
			'UPDATE sales_ai_draft_jobs SET attempts = 2, ' .
			'claimed_at = CURRENT_TIMESTAMP ' .
			'- INTERVAL \'1000 seconds\' WHERE ' .
			'source_inbound_message_id = $1',
			[$sourceId]
		);

		$agent = $this->createMock(
			\App\AiSales\AiSalesAgentClient::class
		);
		$agent->expects($this->never())
			->method('generateReply');

		$processor = new \App\AiSales\SalesAiDraftJobProcessor(
			$jobs,
			new \App\AiSales\SalesMessageRepository(),
			$this->realDraftService($conversationId, $agent)
		);

		$processor->process(10);

		$row = $this->jobRow($sourceId);
		$this->assertSame('COMPLETED', $row['status']);
		$this->assertSame('2', $row['attempts']);
	}

	private function insertApprovedDraft(
		int $conversationId,
		?int $sourceId = null
	): int {
		if ($sourceId === null) {
			// Approved reply fixture: legacy no-source
			// initial drafts are now fail-closed at send.
			$source = pg_query_params(
				self::$connection,
				'INSERT INTO sales_messages ' .
				'(conversation_id, direction, sender_type, ' .
				'subject, message, status, ' .
				'provider_message_id) VALUES ' .
				'($1, \'INBOUND\', \'CONTACT\', ' .
				'\'Hello\', \'Inbound body.\', ' .
				'\'RECEIVED\', $2) ' .
				'RETURNING sales_message_id',
				[
					$conversationId,
					'<inbound-' . bin2hex(random_bytes(6))
						. '@example.com>',
				]
			);
			$sourceId = (int)pg_fetch_result($source, 0, 0);
		}
		$result = pg_query_params(
			self::$connection,
			'INSERT INTO sales_messages ' .
			'(conversation_id, direction, sender_type, ' .
			'subject, message, status, approved, ' .
			'source_inbound_message_id, ' .
			'reply_recipient_contact_id, ' .
			'reply_recipient_email) ' .
			'SELECT $1, \'OUTBOUND\', \'AI\', ' .
			'\'Re: Hello\', ' .
			'\'Draft body. Reply to opt out.\', ' .
			'\'APPROVED\', TRUE, $2, ' .
			'conv.sales_contact_id, ' .
			'lower(trim(c.email)) ' .
			'FROM sales_conversations conv ' .
			'JOIN sales_contacts c ' .
			'ON c.sales_contact_id = ' .
			'conv.sales_contact_id ' .
			'WHERE conv.conversation_id = $1 ' .
			'RETURNING sales_message_id',
			[$conversationId, $sourceId]
		);
		return (int)pg_fetch_result($result, 0, 0);
	}

	private function sendService(
		int $conversationId,
		$sender
	): \App\AiSales\SalesMessageService {
		$convRow = pg_fetch_assoc(pg_query_params(
			self::$connection,
			'SELECT conv.sales_lead_id, ' .
			'conv.sales_contact_id, c.email, ' .
			'l.sales_company_id ' .
			'FROM sales_conversations conv ' .
			'JOIN sales_contacts c ' .
			'ON c.sales_contact_id = ' .
			'conv.sales_contact_id ' .
			'JOIN sales_leads l ' .
			'ON l.sales_lead_id = conv.sales_lead_id ' .
			'WHERE conv.conversation_id = $1',
			[$conversationId]
		));
		$conversationRepository = $this->createMock(
			\App\AiSales\SalesConversationRepository::class
		);
		$conversationRepository->method('findById')
			->willReturn([
				'conversation_id' => $conversationId,
				'sales_lead_id' =>
					(int)$convRow['sales_lead_id'],
				'sales_contact_id' =>
					(int)$convRow['sales_contact_id'],
				'channel' => 'EMAIL',
				'status' => 'OPEN'
			]);
		$conversationRepository
			->method('markWaitingReplyIfNotNewer')
			->willReturn(true);

		$leadRepository = $this->createMock(
			\App\AiSales\SalesLeadRepository::class
		);
		$leadRepository->method('findById')
			->willReturn([
				'sales_lead_id' =>
					(int)$convRow['sales_lead_id'],
				'sales_company_id' =>
					(int)$convRow['sales_company_id'],
				'primary_contact_id' =>
					(int)$convRow['sales_contact_id'],
				'stage' => 'NEW'
			]);
		$leadRepository
			->method('updateAfterContactIfNotAdvanced')
			->willReturn(true);

		$contactRepository = $this->createMock(
			\App\AiSales\SalesContactRepository::class
		);
		$contactRepository->method('findById')
			->willReturn([
				'sales_contact_id' =>
					(int)$convRow['sales_contact_id'],
				'sales_company_id' =>
					(int)$convRow['sales_company_id'],
				'email' => $convRow['email'],
				'do_not_contact' => false,
				'verification_status' => 'OFFICIAL_PUBLISHED',
				'channel_provenance' => json_encode([
					'email' => [
						'status' => 'OFFICIAL_PUBLISHED',
					],
				]),
			]);

		return new \App\AiSales\SalesMessageService(
			new \App\AiSales\SalesMessageRepository(),
			$conversationRepository,
			$leadRepository,
			null,
			$contactRepository,
			null,
			$sender,
			static fn (int $userId): bool => $userId === 1
		);
	}

	public function testSendClaimIsExclusiveAndRequiresApproval(): void
	{
		$conversationId = $this->insertConversation();
		$draftId = $this->insertApprovedDraft(
			$conversationId
		);
		$repository =
			new \App\AiSales\SalesMessageRepository();
		$other = self::connect();

		try {
			$this->assertTrue(
				$repository->claimForSend($draftId, 'worker-a', $this->versionOf($draftId))
			);

			$GLOBALS['sql'] = $other;
			$this->assertFalse(
				$repository->claimForSend($draftId, 'worker-b', $this->versionOf($draftId))
			);
		} finally {
			$GLOBALS['sql'] = self::$connection;
			pg_close($other);
		}

		$this->assertFalse(
			$repository->claimForSend($draftId, 'worker-b', $this->versionOf($draftId))
		);

		$unapproved = $this->insertInbound(
			$conversationId
		);
		$this->assertFalse(
			$repository->claimForSend($unapproved, 'worker-a', $this->versionOf($unapproved))
		);

		$repository->releaseSendLock($draftId);
	}

	public function testSendThreadsToExactSourceMessage(): void
	{
		$conversationId = $this->insertConversation();
		$oldSource = $this->insertInbound(
			$conversationId,
			'Old question.'
		);
		pg_query_params(
			self::$connection,
			'UPDATE sales_messages SET ' .
			'provider_message_id = $2, ' .
			'email_references = $3 WHERE ' .
			'sales_message_id = $1',
			[
				$oldSource,
				'<old@example.com>',
				'<root@example.com>'
			]
		);
		$this->insertInbound(
			$this->insertConversation(),
			'Newer question.'
		);
		$draftId = $this->insertApprovedDraft(
			$conversationId,
			$oldSource
		);

		$captured = [];
		$sender = $this->createMock(
			\App\AiSales\SalesEmailSender::class
		);
		$sender->method('send')
			->willReturnCallback(
				function (
					$to,
					$subject,
					$body,
					$inReplyTo,
					$references,
					$messageId
				) use (&$captured): array {
					$captured = [
						'in_reply_to' => $inReplyTo,
						'references' => $references,
						'message_id' => $messageId
					];
					return [
						'provider_message_id' =>
							$messageId
					];
				}
			);

		$result = $this->sendService(
			$conversationId,
			$sender
		)->sendMessage($draftId, $this->versionOf($draftId));

		$this->assertSame(
			'<old@example.com>',
			$captured['in_reply_to']
		);
		$this->assertSame(
			'<root@example.com> <old@example.com>',
			$captured['references']
		);
		$this->assertSame(
			$captured['message_id'],
			$result['provider_message_id']
		);

		$row = pg_fetch_assoc(pg_query_params(
			self::$connection,
			'SELECT * FROM sales_messages WHERE ' .
			'sales_message_id = $1',
			[$draftId]
		));
		$this->assertSame('SENT', $row['status']);
		$this->assertSame(
			'<old@example.com>',
			$row['in_reply_to_provider_message_id']
		);
		$this->assertSame(
			'<root@example.com> <old@example.com>',
			$row['email_references']
		);
		$this->assertNotNull($row['sent_at']);
	}

	public function testConfirmedFailureReturnsToApproved(): void
	{
		$conversationId = $this->insertConversation();
		$draftId = $this->insertApprovedDraft(
			$conversationId
		);

		$sender = $this->createMock(
			\App\AiSales\SalesEmailSender::class
		);
		$sender->method('send')
			->willThrowException(
				new \App\AiSales\EmailSendConfirmedFailureException(
					'failed before acceptance'
				)
			);

		try {
			$this->sendService(
				$conversationId,
				$sender
			)->sendMessage($draftId, $this->versionOf($draftId));
			$this->fail('Confirmed failure must propagate.');
		} catch (
			\App\AiSales\EmailSendConfirmedFailureException $e
		) {
			$this->assertTrue(true);
		}

		$status = pg_fetch_result(pg_query_params(
			self::$connection,
			'SELECT status FROM sales_messages WHERE ' .
			'sales_message_id = $1',
			[$draftId]
		), 0, 0);
		$this->assertSame('APPROVED', $status);
	}

	public function testUncertainSendIsParkedAndResolvedManually(): void
	{
		pg_query(
			self::$connection,
			"INSERT INTO users (name) VALUES ('Admin')"
		);
		$conversationId = $this->insertConversation();
		$draftId = $this->insertApprovedDraft(
			$conversationId
		);

		$sender = $this->createMock(
			\App\AiSales\SalesEmailSender::class
		);
		$sender->method('send')
			->willThrowException(
				new \App\AiSales\EmailSendUncertainException(
					'outcome uncertain'
				)
			);

		$service = $this->sendService(
			$conversationId,
			$sender
		);

		try {
			$service->sendMessage($draftId, $this->versionOf($draftId));
			$this->fail('Uncertain failure must propagate.');
		} catch (
			\App\AiSales\EmailSendUncertainException $e
		) {
			$this->assertTrue(true);
		}

		$repository =
			new \App\AiSales\SalesMessageRepository();
		$this->assertFalse(
			$repository->claimForSend($draftId, 'retry', $this->versionOf($draftId))
		);

		$this->assertTrue(
			$service->resolveUncertainSend(
				$draftId,
				true,
				'<found@allstockcontrol.com>',
				1,
				'Verified in provider Sent folder.'
			)
		);

		$row = pg_fetch_assoc(pg_query_params(
			self::$connection,
			'SELECT status, provider_message_id FROM ' .
			'sales_messages WHERE sales_message_id = $1',
			[$draftId]
		));
		$this->assertSame('SENT', $row['status']);
		$this->assertSame(
			'<found@allstockcontrol.com>',
			$row['provider_message_id']
		);
	}

	public function testStaleSendingRecoversToUncertain(): void
	{
		$conversationId = $this->insertConversation();
		$draftId = $this->insertApprovedDraft(
			$conversationId
		);
		$repository =
			new \App\AiSales\SalesMessageRepository();
		// Simulate crashed worker: claim on another
		// session, then close it (lock released).
		$crashed = self::connect();
		$GLOBALS['sql'] = $crashed;
		$repository->claimForSend($draftId, 'crashed', $this->versionOf($draftId));
		$GLOBALS['sql'] = self::$connection;
		pg_close($crashed);

		pg_query_params(
			self::$connection,
			'UPDATE sales_messages SET ' .
			'send_claimed_at = CURRENT_TIMESTAMP ' .
			'- INTERVAL \'1000 seconds\' WHERE ' .
			'sales_message_id = $1',
			[$draftId]
		);

		$this->assertSame(
			1,
			$repository->recoverStaleSending()
		);

		$status = pg_fetch_result(pg_query_params(
			self::$connection,
			'SELECT status FROM sales_messages WHERE ' .
			'sales_message_id = $1',
			[$draftId]
		), 0, 0);
		$this->assertSame('SEND_UNCERTAIN', $status);
	}

	public function testProviderMessageIdIsUnique(): void
	{
		$conversationId = $this->insertConversation();
		$first = $this->insertInbound($conversationId);
		$second = $this->insertInbound($conversationId);

		pg_query_params(
			self::$connection,
			'UPDATE sales_messages SET ' .
			'provider_message_id = $2 WHERE ' .
			'sales_message_id = $1',
			[$first, '<dup@example.com>']
		);

		$rejected = false;
		try {
			@pg_query_params(
				self::$connection,
				'UPDATE sales_messages SET ' .
				'provider_message_id = $2 WHERE ' .
				'sales_message_id = $1',
				[$second, '<dup@example.com>']
			);
			$rejected = pg_last_error(
				self::$connection
			) !== '';
		} catch (Throwable $e) {
			$rejected = true;
		}

		$this->assertTrue($rejected);
	}

	public function testClaimPersistedBeforeSmtpWithoutOpenTransaction(): void
	{
		$conversationId = $this->insertConversation();
		$draftId = $this->insertApprovedDraft(
			$conversationId
		);
		$other = self::connect();
		$observed = [];

		$sender = $this->createMock(
			\App\AiSales\SalesEmailSender::class
		);
		$sender->method('send')
			->willReturnCallback(
				function (
					$to,
					$subject,
					$body,
					$inReplyTo,
					$references,
					$messageId
				) use ($other, $draftId, &$observed): array {
					// Claim must be visible, committed,
					// from an independent connection
					// while SMTP runs.
					$row = pg_fetch_assoc(
						pg_query_params(
							$other,
							'SELECT status, ' .
							'provider_message_id FROM ' .
							'sales_messages WHERE ' .
							'sales_message_id = $1',
							[$draftId]
						)
					);
					$observed = $row;
					$observed['message_id'] = $messageId;

					$tx = pg_query(
						self::$connection,
						'SELECT ' .
						'pg_current_xact_id_if_assigned()'
					);
					$observed['open_transaction'] =
						pg_fetch_result($tx, 0, 0);

					return [
						'provider_message_id' =>
							$messageId
					];
				}
			);

		try {
			$this->sendService(
				$conversationId,
				$sender
			)->sendMessage($draftId, $this->versionOf($draftId));
		} finally {
			pg_close($other);
		}

		$this->assertSame(
			'SENDING',
			$observed['status']
		);
		$this->assertSame(
			$observed['message_id'],
			$observed['provider_message_id']
		);
		$this->assertNull(
			$observed['open_transaction']
		);
	}

	public function testInvalidExplicitSourceIsNotSentStandalone(): void
	{
		$conversationId = $this->insertConversation();
		$otherConversation = $this->insertConversation();
		$foreignSource = $this->insertInbound(
			$otherConversation
		);
		$draftId = $this->insertApprovedDraft(
			$conversationId,
			$foreignSource
		);

		$sender = $this->createMock(
			\App\AiSales\SalesEmailSender::class
		);
		$sender->expects($this->never())->method('send');

		$this->expectException(
			\App\AiSales\DraftGenerationDefinitiveException::class
		);

		$this->sendService(
			$conversationId,
			$sender
		)->sendMessage($draftId, $this->versionOf($draftId));
	}

	public function testNormalizedDuplicateProviderIdRejected(): void
	{
		$conversationId = $this->insertConversation();
		$first = $this->insertInbound($conversationId);
		$second = $this->insertInbound($conversationId);

		pg_query_params(
			self::$connection,
			'UPDATE sales_messages SET ' .
			'provider_message_id = $2 WHERE ' .
			'sales_message_id = $1',
			[$first, '<same@example.com>']
		);

		$rejected = false;
		try {
			@pg_query_params(
				self::$connection,
				'UPDATE sales_messages SET ' .
				'provider_message_id = $2 WHERE ' .
				'sales_message_id = $1',
				[$second, 'same@example.com']
			);
			$rejected = pg_last_error(
				self::$connection
			) !== '';
		} catch (Throwable $e) {
			$rejected = true;
		}

		$this->assertTrue($rejected);
	}

	public function testConcurrentResolutionOnlyOneWins(): void
	{
		pg_query(
			self::$connection,
			"INSERT INTO users (name) VALUES ('Admin')"
		);
		$conversationId = $this->insertConversation();
		$draftId = $this->insertApprovedDraft(
			$conversationId
		);
		$repository =
			new \App\AiSales\SalesMessageRepository();
		$repository->claimForSend($draftId, 'token', $this->versionOf($draftId));
		$repository->failSend(
			$draftId,
			'token',
			'uncertain',
			true
		);

		$this->assertTrue(
			$repository->resolveUncertainSend(
				$draftId,
				true,
				null,
				1,
				'Provider log confirms acceptance.'
			)
		);
		$this->assertFalse(
			$repository->resolveUncertainSend(
				$draftId,
				false,
				null,
				1,
				'Second resolution attempt.'
			)
		);

		$row = pg_fetch_assoc(pg_query_params(
			self::$connection,
			'SELECT status, send_resolved_by_user_id, ' .
			'send_resolution_evidence FROM ' .
			'sales_messages WHERE sales_message_id = $1',
			[$draftId]
		));
		$this->assertSame('SENT', $row['status']);
		$this->assertSame(
			'Provider log confirms acceptance.',
			$row['send_resolution_evidence']
		);
	}

	public function testApproveCannotResurrectUncertainSend(): void
	{
		$conversationId = $this->insertConversation();
		$draftId = $this->insertApprovedDraft(
			$conversationId
		);
		$repository =
			new \App\AiSales\SalesMessageRepository();
		$repository->claimForSend($draftId, 'token', $this->versionOf($draftId));
		$repository->failSend(
			$draftId,
			'token',
			'uncertain',
			true
		);

		$this->expectException(RuntimeException::class);
		$repository->approve($draftId, 1, $this->versionOf($draftId));
	}

	public function testAnchorResolutionRejectsAmbiguity(): void
	{
		$firstConversation = $this->insertConversation();
		$secondConversation = $this->insertConversation();

		$makeSent = function (
			int $conversationId,
			string $providerId
		): int {
			$id = $this->insertApprovedDraft(
				$conversationId
			);
			pg_query_params(
				self::$connection,
				'UPDATE sales_messages SET ' .
				'status = \'SENT\', ' .
				'provider_message_id = $2 WHERE ' .
				'sales_message_id = $1',
				[$id, $providerId]
			);
			return $id;
		};

		$makeSent(
			$firstConversation,
			'<one@example.com>'
		);
		$makeSent(
			$secondConversation,
			'<two@example.com>'
		);
		$inbound = $this->insertInbound(
			$firstConversation
		);
		pg_query_params(
			self::$connection,
			'UPDATE sales_messages SET ' .
			'provider_message_id = $2 WHERE ' .
			'sales_message_id = $1',
			[$inbound, '<inbound@example.com>']
		);

		$processor = new \App\AiSales\SalesMailboxProcessor(
			$this->createMock(
				\App\AiSales\SalesMailboxClient::class
			),
			new \App\AiSales\SalesMessageRepository(),
			new \App\AiSales\SalesConversationRepository(),
			new \App\AiSales\SalesContactRepository(),
			$this->createMock(
				\App\AiSales\SalesMessageService::class
			)
		);

		// Two conversations: ambiguous, no association.
		$this->assertNull($processor->resolveAnchor(
			'<two@example.com>',
			'<one@example.com> <two@example.com>'
		));

		// Invalid inbound reference does not block a
		// valid earlier sent anchor.
		$anchor = $processor->resolveAnchor(
			'<inbound@example.com>',
			'<one@example.com> <inbound@example.com>'
		);
		$this->assertNotNull($anchor);
		$this->assertSame(
			$firstConversation,
			(int)$anchor['conversation_id']
		);
	}

	public function testActiveWorkerLockBlocksRecoveryAndResolution(): void
	{
		pg_query(
			self::$connection,
			"INSERT INTO users (name) VALUES ('Admin')"
		);
		$conversationId = $this->insertConversation();
		$draftId = $this->insertApprovedDraft(
			$conversationId
		);
		$repository =
			new \App\AiSales\SalesMessageRepository();
		$repository->claimForSend($draftId, 'active', $this->versionOf($draftId));

		pg_query_params(
			self::$connection,
			'UPDATE sales_messages SET ' .
			'send_claimed_at = CURRENT_TIMESTAMP ' .
			'- INTERVAL \'1000 seconds\' WHERE ' .
			'sales_message_id = $1',
			[$draftId]
		);

		// Worker still active (lock held on this
		// connection): recovery from another
		// connection must not preempt it.
		$other = self::connect();
		$GLOBALS['sql'] = $other;
		try {
			$this->assertSame(
				0,
				$repository->recoverStaleSending()
			);
		} finally {
			$GLOBALS['sql'] = self::$connection;
			pg_close($other);
		}

		$status = pg_fetch_result(pg_query_params(
			self::$connection,
			'SELECT status FROM sales_messages WHERE ' .
			'sales_message_id = $1',
			[$draftId]
		), 0, 0);
		$this->assertSame('SENDING', $status);

		$repository->failSend(
			$draftId,
			'active',
			'uncertain',
			true
		);
	}

	public function testResolutionRequiresAdminAndEvidence(): void
	{
		$conversationId = $this->insertConversation();
		$draftId = $this->insertApprovedDraft(
			$conversationId
		);
		$repository =
			new \App\AiSales\SalesMessageRepository();
		$repository->claimForSend($draftId, 'token', $this->versionOf($draftId));
		$repository->failSend(
			$draftId,
			'token',
			'uncertain',
			true
		);

		$sender = $this->createMock(
			\App\AiSales\SalesEmailSender::class
		);
		$service = $this->sendService(
			$conversationId,
			$sender
		);

		$this->expectException(
			InvalidArgumentException::class
		);
		$service->resolveUncertainSend(
			$draftId,
			true
		);
	}

	public function testPostSendPendingReconcilesWithoutSmtp(): void
	{
		$conversationId = $this->insertConversation();
		$draftId = $this->insertApprovedDraft(
			$conversationId
		);
		pg_query_params(
			self::$connection,
			'UPDATE sales_messages SET ' .
			'status = \'SENT\', sent_at = NOW(), ' .
			'post_send_pending = TRUE WHERE ' .
			'sales_message_id = $1',
			[$draftId]
		);

		$sender = $this->createMock(
			\App\AiSales\SalesEmailSender::class
		);
		$sender->expects($this->never())->method('send');

		$service = $this->sendService(
			$conversationId,
			$sender
		);

		$this->assertSame(
			1,
			$service->reconcilePostSendPending()
		);

		$pending = pg_fetch_result(pg_query_params(
			self::$connection,
			'SELECT post_send_pending FROM ' .
			'sales_messages WHERE ' .
			'sales_message_id = $1',
			[$draftId]
		), 0, 0);
		$this->assertSame('f', $pending);
	}


	public function testReconciliationProducesCoherentStates(): void
	{
		$conversationId = $this->insertConversation();
		$draftId = $this->insertApprovedDraft(
			$conversationId
		);
		pg_query_params(
			self::$connection,
			'UPDATE sales_messages SET ' .
			'status = \'SENT\', sent_at = NOW(), ' .
			'post_send_pending = TRUE WHERE ' .
			'sales_message_id = $1',
			[$draftId]
		);

		$sender = $this->createMock(
			\App\AiSales\SalesEmailSender::class
		);
		$sender->expects($this->never())->method('send');

		$service = new \App\AiSales\SalesMessageService(
			new \App\AiSales\SalesMessageRepository(),
			new \App\AiSales\SalesConversationRepository(),
			new \App\AiSales\SalesLeadRepository(),
			null,
			null,
			null,
			$sender
		);

		$this->assertSame(
			1,
			$service->reconcilePostSendPending()
		);

		$message = pg_fetch_assoc(pg_query_params(
			self::$connection,
			'SELECT status, post_send_pending FROM ' .
			'sales_messages WHERE sales_message_id = $1',
			[$draftId]
		));
		$this->assertSame('SENT', $message['status']);
		$this->assertSame('f', $message['post_send_pending']);

		$conversation = pg_fetch_assoc(pg_query_params(
			self::$connection,
			'SELECT status, last_message_at FROM ' .
			'sales_conversations WHERE ' .
			'conversation_id = $1',
			[$conversationId]
		));
		$this->assertSame(
			'WAITING_REPLY',
			$conversation['status']
		);
		$this->assertNotNull(
			$conversation['last_message_at']
		);

		$lead = pg_fetch_assoc(pg_query(
			self::$connection,
			'SELECT stage, next_action, ' .
			'last_contact_at FROM sales_leads'
		));
		$this->assertSame('CONTACTED', $lead['stage']);
		$this->assertSame(
			'Wait for reply',
			$lead['next_action']
		);
		$this->assertNotNull($lead['last_contact_at']);
	}

	public function testResolutionRejectsUnauthorizedAdmin(): void
	{
		$conversationId = $this->insertConversation();
		$draftId = $this->insertApprovedDraft(
			$conversationId
		);
		$repository =
			new \App\AiSales\SalesMessageRepository();
		$repository->claimForSend($draftId, 'token', $this->versionOf($draftId));
		$repository->failSend(
			$draftId,
			'token',
			'uncertain',
			true
		);

		$sender = $this->createMock(
			\App\AiSales\SalesEmailSender::class
		);
		$service = $this->sendService(
			$conversationId,
			$sender
		);

		$this->expectException(RuntimeException::class);
		$service->resolveUncertainSend(
			$draftId,
			true,
			null,
			999,
			'evidence'
		);
	}
	public function testLockReleasedAfterFailedClaimAndRecovery(): void
	{
		$conversationId = $this->insertConversation();
		$draftId = $this->insertApprovedDraft(
			$conversationId
		);
		$repository =
			new \App\AiSales\SalesMessageRepository();

		// Failed claim (already claimed state change):
		$this->assertTrue(
			$repository->claimForSend($draftId, 'a', $this->versionOf($draftId))
		);
		$repository->failSend($draftId, 'a', 'x', false);
		pg_query_params(
			self::$connection,
			'UPDATE sales_messages SET ' .
			'status = \'DRAFT\' WHERE ' .
			'sales_message_id = $1',
			[$draftId]
		);
		$this->assertFalse(
			$repository->claimForSend($draftId, 'b', $this->versionOf($draftId))
		);

		$other = self::connect();
		$lock = pg_query_params(
			$other,
			'SELECT pg_try_advisory_lock(6954, $1)',
			[$draftId]
		);
		$this->assertSame(
			't',
			pg_fetch_result($lock, 0, 0)
		);
		pg_query_params(
			$other,
			'SELECT pg_advisory_unlock(6954, $1)',
			[$draftId]
		);
		pg_close($other);

		// Recovery of abandoned SENDING must not
		// leave locks retained.
		pg_query_params(
			self::$connection,
			'UPDATE sales_messages SET ' .
			'status = \'SENDING\', ' .
			'send_claimed_at = CURRENT_TIMESTAMP ' .
			'- INTERVAL \'1000 seconds\' WHERE ' .
			'sales_message_id = $1',
			[$draftId]
		);
		$this->assertSame(
			1,
			$repository->recoverStaleSending()
		);
		$other = self::connect();
		$lock = pg_query_params(
			$other,
			'SELECT pg_try_advisory_lock(6954, $1)',
			[$draftId]
		);
		$this->assertSame(
			't',
			pg_fetch_result($lock, 0, 0)
		);
		pg_query_params(
			$other,
			'SELECT pg_advisory_unlock(6954, $1)',
			[$draftId]
		);
		pg_close($other);
	}

	public function testResolutionUsesKnownAcceptanceDate(): void
	{
		pg_query(
			self::$connection,
			"INSERT INTO users (name) VALUES ('Admin')"
		);
		$conversationId = $this->insertConversation();
		$draftId = $this->insertApprovedDraft(
			$conversationId
		);
		$repository =
			new \App\AiSales\SalesMessageRepository();
		$repository->claimForSend($draftId, 'token', $this->versionOf($draftId));
		$repository->failSend(
			$draftId,
			'token',
			'uncertain',
			true,
			'<id@example.com>',
			'2026-12-01 10:00:00'
		);

		$sender = $this->createMock(
			\App\AiSales\SalesEmailSender::class
		);
		// Resolution must never invoke SMTP.
		$sender->expects($this->never())
			->method('send');
		$service = new \App\AiSales\SalesMessageService(
			$repository,
			new \App\AiSales\SalesConversationRepository(),
			new \App\AiSales\SalesLeadRepository(),
			null,
			null,
			null,
			$sender,
			static fn (int $id): bool => $id === 1
		);
		$this->assertTrue($service->resolveUncertainSend(
			$draftId,
			true,
			'<id@example.com>',
			1,
			'Verified in Sent folder.'
		));

		$row = pg_fetch_assoc(pg_query_params(
			self::$connection,
			'SELECT status, sent_at, ' .
			'smtp_accepted_at, ' .
			'send_resolved_by_user_id, ' .
			'send_resolved_at, ' .
			'send_resolution_evidence, send_error ' .
			'FROM sales_messages ' .
			'WHERE sales_message_id = $1',
			[$draftId]
		));
		$this->assertSame('SENT', $row['status']);
		$this->assertSame(
			'2026-12-01 10:00:00',
			$row['sent_at']
		);
		$this->assertSame(
			'1',
			(string)$row['send_resolved_by_user_id']
		);
		$this->assertNotNull($row['send_resolved_at']);
		$this->assertSame(
			'Verified in Sent folder.',
			$row['send_resolution_evidence']
		);
		$this->assertNull($row['send_error']);
	}
	private function versionOf(int $id): string
	{
		return (string)pg_fetch_result(pg_query_params(
			self::$connection,
			'SELECT updated_at FROM sales_messages ' .
			'WHERE sales_message_id = $1',
			[$id]
		), 0, 0);
	}

	public function testEditDraftInvalidatesApprovalAndDiscard(): void
	{
		$conversationId = $this->insertConversation();
		$draftId = $this->insertApprovedDraft(
			$conversationId
		);
		$repository =
			new \App\AiSales\SalesMessageRepository();

		$version = pg_fetch_result(pg_query_params(
			self::$connection,
			'SELECT updated_at FROM sales_messages ' .
			'WHERE sales_message_id = $1',
			[$draftId]
		), 0, 0);
		$this->assertTrue($repository->editDraft(
			$draftId,
			'Edited text',
			$version
		));
		// Stale version rejected.
		$this->assertFalse($repository->editDraft(
			$draftId,
			'Stale edit',
			$version
		));
		$row = pg_fetch_assoc(pg_query_params(
			self::$connection,
			'SELECT status, approved, message FROM ' .
			'sales_messages WHERE sales_message_id = $1',
			[$draftId]
		));
		$this->assertSame(
			'PENDING_APPROVAL',
			$row['status']
		);
		$this->assertSame('f', $row['approved']);
		$this->assertSame('Edited text', $row['message']);

		$this->assertTrue(
			$repository->discardDraft($draftId, $this->versionOf($draftId))
		);
		$this->assertFalse(
			$repository->editDraft($draftId, 'x', $version)
		);
	}

	public function testRetryFailedJobDoesNotDuplicate(): void
	{
		$conversationId = $this->insertConversation();
		$sourceId = $this->insertInbound($conversationId);
		$jobs = new \App\AiSales\SalesAiDraftJobRepository();
		$jobs->enqueue($sourceId);
		pg_query_params(
			self::$connection,
			'UPDATE sales_ai_draft_jobs SET ' .
			'status = \'FAILED\', attempts = 3 WHERE ' .
			'source_inbound_message_id = $1',
			[$sourceId]
		);

		$this->assertTrue($jobs->retryFailed($sourceId));
		$this->assertFalse($jobs->retryFailed($sourceId));
		$count = pg_fetch_result(pg_query_params(
			self::$connection,
			'SELECT COUNT(*) FROM sales_ai_draft_jobs ' .
			'WHERE source_inbound_message_id = $1',
			[$sourceId]
		), 0, 0);
		$this->assertSame('1', $count);
	}
	public function testApproveAndClaimRejectStaleVersion(): void
	{
		$conversationId = $this->insertConversation();
		$draftId = $this->insertApprovedDraft(
			$conversationId
		);
		$repository =
			new \App\AiSales\SalesMessageRepository();
		$stale = '2000-01-01 00:00:00';

		// Claim with stale version rejected (no SMTP).
		$this->assertFalse($repository->claimForSend($draftId, 'tok', $stale));

		// Edit during SENDING rejected.
		$this->assertTrue($repository->claimForSend($draftId, 'tok', $this->versionOf($draftId)));
		$this->assertFalse($repository->editDraft(
			$draftId, 'x', $this->versionOf($draftId)
		));
		$repository->releaseSendLock($draftId);
	}
	public function testApproveRejectsStaleVersion(): void
	{
		$conversationId = $this->insertConversation();
		$draftId = $this->insertApprovedDraft(
			$conversationId
		);
		pg_query_params(
			self::$connection,
			'UPDATE sales_messages SET ' .
			'status = \'PENDING_APPROVAL\', ' .
			'approved = FALSE WHERE ' .
			'sales_message_id = $1',
			[$draftId]
		);
		$repository =
			new \App\AiSales\SalesMessageRepository();
		$adminId = (int)pg_fetch_result(pg_query(
			self::$connection,
			"INSERT INTO users (name) VALUES ('Admin') " .
			'RETURNING user_id'
		), 0, 0);
		$oldVersion = $this->versionOf($draftId);
		$this->assertTrue($repository->editDraft(
			$draftId, 'Edited', $oldVersion
		));
		$threw = false;
		try {
			$repository->approve($draftId, $adminId, $oldVersion);
		} catch (\RuntimeException $e) {
			$threw = true;
		}
		$this->assertTrue($threw);
		$status = pg_fetch_result(pg_query_params(
			self::$connection,
			'SELECT status FROM sales_messages WHERE ' .
			'sales_message_id = $1',
			[$draftId]
		), 0, 0);
		$this->assertSame('PENDING_APPROVAL', $status);
		$repository->approve(
			$draftId, $adminId, $this->versionOf($draftId)
		);
	}
	public function testRegenerateDraftPreservesSource(): void
	{
		$conversationId = $this->insertConversation();
		$sourceId = $this->insertInbound($conversationId);
		$draftId = $this->insertApprovedDraft(
			$conversationId
		);
		pg_query_params(
			self::$connection,
			'UPDATE sales_messages SET ' .
			'source_inbound_message_id = $2 WHERE ' .
			'sales_message_id = $1',
			[$draftId, $sourceId]
		);
		$agent = $this->createMock(
			\App\AiSales\AiSalesAgentClient::class
		);
		$agent->expects($this->once())
			->method('generateReply')
			->willReturn([
				'message' => 'Regenerated text',
				'subject' => 'Re',
				'model' => 'test'
			]);
		$service = new \App\AiSales\SalesMessageService(
			new \App\AiSales\SalesMessageRepository(),
			new \App\AiSales\SalesConversationRepository(),
			new \App\AiSales\SalesLeadRepository(),
			null,
			null,
			$agent
		);
		// Stale version rejected before AI.
		$this->assertFalse($service->regenerateDraft(
			$draftId, '2000-01-01 00:00:00'
		));
		$this->assertTrue($service->regenerateDraft(
			$draftId, $this->versionOf($draftId)
		));
		$row = pg_fetch_assoc(pg_query_params(
			self::$connection,
			'SELECT message, status, approved, ' .
			'source_inbound_message_id FROM ' .
			'sales_messages WHERE sales_message_id = $1',
			[$draftId]
		));
		$this->assertSame('Regenerated text', $row['message']);
		$this->assertSame('PENDING_APPROVAL', $row['status']);
		$this->assertSame('f', $row['approved']);
		$this->assertSame(
			(string)$sourceId,
			$row['source_inbound_message_id']
		);
	}
	public function testDiscardDraftRejectsStaleVersion(): void
	{
		$conversationId = $this->insertConversation();
		$draftId = $this->insertApprovedDraft(
			$conversationId
		);
		$repository =
			new \App\AiSales\SalesMessageRepository();
		$this->assertFalse($repository->discardDraft(
			$draftId, '2000-01-01 00:00:00'
		));
		$this->assertTrue($repository->discardDraft(
			$draftId, $this->versionOf($draftId)
		));
	}

	public function testRegenerateDraftPreservesOriginalOnAiFailure(): void
	{
		$conversationId = $this->insertConversation();
		$sourceId = $this->insertInbound($conversationId);
		$draftId = $this->insertApprovedDraft(
			$conversationId
		);
		pg_query_params(
			self::$connection,
			'UPDATE sales_messages SET ' .
			'source_inbound_message_id = $2 WHERE ' .
			'sales_message_id = $1',
			[$draftId, $sourceId]
		);
		$before = pg_fetch_assoc(pg_query_params(
			self::$connection,
			'SELECT message, status, approved FROM ' .
			'sales_messages WHERE sales_message_id = $1',
			[$draftId]
		));
		$agent = $this->createMock(
			\App\AiSales\AiSalesAgentClient::class
		);
		$agent->expects($this->once())
			->method('generateReply')
			->willThrowException(
				new \RuntimeException('AI down')
			);
		$service = new \App\AiSales\SalesMessageService(
			new \App\AiSales\SalesMessageRepository(),
			new \App\AiSales\SalesConversationRepository(),
			new \App\AiSales\SalesLeadRepository(),
			null, null, $agent
		);
		try {
			$service->regenerateDraft(
				$draftId, $this->versionOf($draftId)
			);
			$this->fail('Expected AI failure');
		} catch (\RuntimeException $e) {
		}
		$after = pg_fetch_assoc(pg_query_params(
			self::$connection,
			'SELECT message, status, approved FROM ' .
			'sales_messages WHERE sales_message_id = $1',
			[$draftId]
		));
		$this->assertSame($before, $after);
		$count = pg_fetch_result(pg_query_params(
			self::$connection,
			'SELECT COUNT(*) FROM sales_messages WHERE ' .
			'source_inbound_message_id = $1',
			[$sourceId]
		), 0, 0);
		$this->assertSame('1', $count);
	}

	public function testRegenerateRejectsTruncatedGeneratedDraft(): void
	{
		$conversationId = $this->insertConversation();
		$sourceId = $this->insertInbound($conversationId);
		$draftId = $this->insertApprovedDraft($conversationId);
		pg_query_params(self::$connection,
			'UPDATE sales_messages SET source_inbound_message_id = $2 WHERE sales_message_id = $1',
			[$draftId, $sourceId]);
		$before = pg_fetch_assoc(pg_query_params(self::$connection,
			'SELECT message, status, approved FROM sales_messages WHERE sales_message_id = $1', [$draftId]));
		$agent = $this->createMock(\App\AiSales\AiSalesAgentClient::class);
		$agent->expects($this->once())->method('generateReply')
			->willReturn(['message' => 'Hola Anna, much ...', 'subject' => 'Re', 'model' => 'test']);
		$service = new \App\AiSales\SalesMessageService(
			new \App\AiSales\SalesMessageRepository(),
			new \App\AiSales\SalesConversationRepository(),
			new \App\AiSales\SalesLeadRepository(), null, null, $agent);
		try {
			$service->regenerateDraft($draftId, $this->versionOf($draftId));
			$this->fail('Expected incomplete draft rejection');
		} catch (\Exception $e) {
			$this->assertStringContainsString('incomplete', $e->getMessage());
		}
		$after = pg_fetch_assoc(pg_query_params(self::$connection,
			'SELECT message, status, approved FROM sales_messages WHERE sales_message_id = $1', [$draftId]));
		$this->assertSame($before, $after);
	}
	public function testRegenerateAcceptsShortAndLegitEllipsisDraft(): void
	{
		foreach (['Ok.', 'Quedo atento...'] as $generated) {
			$conversationId = $this->insertConversation();
			$sourceId = $this->insertInbound($conversationId);
			$draftId = $this->insertApprovedDraft($conversationId);
			pg_query_params(self::$connection,
				'UPDATE sales_messages SET source_inbound_message_id = $2 WHERE sales_message_id = $1',
				[$draftId, $sourceId]);
			$agent = $this->createMock(\App\AiSales\AiSalesAgentClient::class);
			$agent->expects($this->once())->method('generateReply')
				->willReturn(['message' => $generated, 'subject' => 'Re', 'model' => 'test']);
			$service = new \App\AiSales\SalesMessageService(
				new \App\AiSales\SalesMessageRepository(),
				new \App\AiSales\SalesConversationRepository(),
				new \App\AiSales\SalesLeadRepository(), null, null, $agent);
			$service->regenerateDraft($draftId, $this->versionOf($draftId));
			$row = pg_fetch_assoc(pg_query_params(self::$connection,
				'SELECT message FROM sales_messages WHERE sales_message_id = $1', [$draftId]));
			$this->assertSame($generated, $row['message']);
		}
	}
	public function testRegenerateDraftUsesExactSourceContext(): void
	{
		$conversationId = $this->insertConversation();
		$sourceId = $this->insertInbound(
			$conversationId, 'Source question'
		);
		$draftId = $this->insertApprovedDraft(
			$conversationId
		);
		pg_query_params(
			self::$connection,
			'UPDATE sales_messages SET ' .
			'source_inbound_message_id = $2 WHERE ' .
			'sales_message_id = $1',
			[$draftId, $sourceId]
		);
		$this->insertInbound(
			$conversationId, 'Later inbound'
		);
		$captured = [];
		$agent = $this->createMock(
			\App\AiSales\AiSalesAgentClient::class
		);
		$agent->expects($this->once())
			->method('generateReply')
			->willReturnCallback(
				function (array $context) use (&$captured): array {
					$captured = $context;
					return [
						'message' => 'Regenerated',
						'subject' => 'Re',
						'model' => 'test'
					];
				}
			);
		$service = new \App\AiSales\SalesMessageService(
			new \App\AiSales\SalesMessageRepository(),
			new \App\AiSales\SalesConversationRepository(),
			new \App\AiSales\SalesLeadRepository(),
			null, null, $agent
		);
		$this->assertTrue($service->regenerateDraft(
			$draftId, $this->versionOf($draftId)
		));
		$this->assertNotEmpty($captured);

		$this->assertArrayHasKey('company', $captured);
		$this->assertArrayHasKey('contact', $captured);
		$this->assertArrayHasKey('lead', $captured);
		$this->assertArrayHasKey('messages', $captured);
		$this->assertIsArray($captured['messages']);

		$texts = array_column(
			$captured['messages'],
			'message'
		);

		$this->assertContains('Source question', $texts);
		$this->assertNotContains('Later inbound', $texts);
	}

	public function testRegenerateDraftRejectsConcurrentModification(): void
	{
		$conversationId = $this->insertConversation();
		$sourceId = $this->insertInbound($conversationId);
		$draftId = $this->insertApprovedDraft(
			$conversationId
		);
		pg_query_params(
			self::$connection,
			'UPDATE sales_messages SET ' .
			'source_inbound_message_id = $2 WHERE ' .
			'sales_message_id = $1',
			[$draftId, $sourceId]
		);
		$agent = $this->createMock(
			\App\AiSales\AiSalesAgentClient::class
		);
		$agent->expects($this->once())
			->method('generateReply')
			->willReturnCallback(
				function () use ($draftId) {
					$other = self::connect();
					pg_query_params(
						$other,
						'UPDATE sales_messages SET ' .
						'message = $2, ' .
						'updated_at = ' .
						'CURRENT_TIMESTAMP + ' .
						'INTERVAL \'1 second\' WHERE ' .
						'sales_message_id = $1',
						[$draftId, 'Concurrent edit']
					);
					pg_close($other);
					return [
						'message' => 'Regenerated',
						'subject' => 'Re',
						'model' => 'test'
					];
				}
			);
		$service = new \App\AiSales\SalesMessageService(
			new \App\AiSales\SalesMessageRepository(),
			new \App\AiSales\SalesConversationRepository(),
			new \App\AiSales\SalesLeadRepository(),
			null, null, $agent
		);
		$this->assertFalse($service->regenerateDraft(
			$draftId, $this->versionOf($draftId)
		));
		$message = pg_fetch_result(pg_query_params(
			self::$connection,
			'SELECT message FROM sales_messages WHERE ' .
			'sales_message_id = $1',
			[$draftId]
		), 0, 0);
		$this->assertSame('Concurrent edit', $message);
	}
	public function testStaleDraftCannotApproveOrSend(): void
	{
		$conversationId = $this->insertConversation();
		$sourceId = $this->insertInbound($conversationId);
		$draftId = $this->insertApprovedDraft(
			$conversationId
		);
		pg_query_params(
			self::$connection,
			'UPDATE sales_messages SET ' .
			'source_inbound_message_id = $2, ' .
			'status = \'PENDING_APPROVAL\', ' .
			'approved = FALSE WHERE ' .
			'sales_message_id = $1',
			[$draftId, $sourceId]
		);
		$this->insertInbound(
			$conversationId, 'Newer inbound'
		);
		$repository =
			new \App\AiSales\SalesMessageRepository();
		$threw = false;
		try {
			$repository->approve(
				$draftId, 1, $this->versionOf($draftId)
			);
		} catch (\RuntimeException $e) {
			$threw = true;
		}
		$this->assertTrue($threw);
		pg_query_params(
			self::$connection,
			'UPDATE sales_messages SET ' .
			'status = \'APPROVED\', approved = TRUE ' .
			'WHERE sales_message_id = $1',
			[$draftId]
		);
		$this->assertFalse($repository->claimForSend(
			$draftId, 'tok', $this->versionOf($draftId)
		));
	}
	public function testConcurrentInboundBlocksSendClaim(): void
	{
		$conversationId = $this->insertConversation();
		$sourceId = $this->insertInbound($conversationId);
		$draftId = $this->insertApprovedDraft(
			$conversationId, $sourceId
		);
		$other = self::connect();
		pg_query($other, 'BEGIN');
		pg_query_params(
			$other,
			'INSERT INTO sales_messages ' .
			'(conversation_id, direction, sender_type, ' .
			'message, status) VALUES ' .
			'($1, \'INBOUND\', \'CONTACT\', ' .
			'\'Concurrent\', \'RECEIVED\')',
			[$conversationId]
		);
		$repository =
			new \App\AiSales\SalesMessageRepository();
		// Uncommitted inbound not visible: claim succeeds
		// only before commit; after commit it must fail.
		pg_query($other, 'COMMIT');
		pg_close($other);
		$this->assertFalse($repository->claimForSend(
			$draftId, 'tok', $this->versionOf($draftId)
		));
	}

	public function testFreshDraftCanApproveAndClaim(): void
	{
		$conversationId = $this->insertConversation();
		$sourceId = $this->insertInbound($conversationId);
		$draftId = $this->insertApprovedDraft(
			$conversationId, $sourceId
		);
		pg_query_params(
			self::$connection,
			'UPDATE sales_messages SET ' .
			'status = \'PENDING_APPROVAL\', ' .
			'approved = FALSE WHERE ' .
			'sales_message_id = $1',
			[$draftId]
		);
		$adminId = (int)pg_fetch_result(pg_query(
			self::$connection,
			"INSERT INTO users (name) VALUES ('Admin') " .
			'RETURNING user_id'
		), 0, 0);
		$repository =
			new \App\AiSales\SalesMessageRepository();
		$repository->approve(
			$draftId, $adminId, $this->versionOf($draftId)
		);
		try {
			$this->assertTrue($repository->claimForSend(
				$draftId, 'tok', $this->versionOf($draftId)
			));
		} finally {
			$repository->releaseSendLock($draftId);
		}
	}
	public function testStaleDraftDoesNotInvokeSmtp(): void
	{
		$conversationId = $this->insertConversation();
		$sourceId = $this->insertInbound($conversationId);
		$draftId = $this->insertApprovedDraft(
			$conversationId, $sourceId
		);
		$this->insertInbound(
			$conversationId, 'Newer inbound'
		);
		pg_query_params(
			self::$connection,
			'UPDATE sales_messages SET ' .
			'provider_message_id = $2 WHERE ' .
			'sales_message_id = $1',
			[$sourceId, '<source@example.com>']
		);
		$sender = $this->createMock(
			\App\AiSales\SalesEmailSender::class
		);
		$repo = new \App\AiSales\SalesMessageRepository();
		$this->assertTrue(
			$repo->hasNewerInbound($conversationId, $sourceId),
			'Rejection cause must be staleness.'
		);
		$sender->expects($this->never())->method('send');
		$threw = false;
		try {
			$this->sendService($conversationId, $sender)
				->sendMessage(
					$draftId, $this->versionOf($draftId)
				);
		} catch (\Throwable $e) {
			$threw = true;
			$this->assertStringContainsString(
				'STALE_DRAFT',
				$e->getMessage()
			);
		}
		$this->assertTrue($threw);
	}
	public function testNewDraftForNewerInboundNoDuplicates(): void
	{
		$conversationId = $this->insertConversation();
		$sourceId = $this->insertInbound($conversationId);
		$oldDraftId = $this->insertApprovedDraft(
			$conversationId, $sourceId
		);
		$oldBefore = pg_fetch_assoc(pg_query_params(
			self::$connection,
			'SELECT message, status, ' .
			'source_inbound_message_id FROM ' .
			'sales_messages WHERE sales_message_id = $1',
			[$oldDraftId]
		));
		$newSourceId = $this->insertInbound(
			$conversationId, 'Newer question'
		);
		$agent = $this->createMock(
			\App\AiSales\AiSalesAgentClient::class
		);
		$agent->expects($this->once())
			->method('generateReply')->willReturn([
				'message' => 'New draft',
				'subject' => 'Re',
				'model' => 'test'
			]);
		$service = $this->realDraftService(
			$conversationId, $agent
		);
		$first = $service->generateAiDraft(
			$conversationId, $newSourceId
		);
		$second = $service->generateAiDraft(
			$conversationId, $newSourceId
		);
		$this->assertSame(
			$first['sales_message_id'],
			$second['sales_message_id']
		);
		$count = pg_fetch_result(pg_query_params(
			self::$connection,
			'SELECT COUNT(*) FROM sales_messages WHERE ' .
			'source_inbound_message_id = $1',
			[$newSourceId]
		), 0, 0);
		$this->assertSame('1', $count);
		$oldAfter = pg_fetch_assoc(pg_query_params(
			self::$connection,
			'SELECT message, status, ' .
			'source_inbound_message_id FROM ' .
			'sales_messages WHERE sales_message_id = $1',
			[$oldDraftId]
		));
		$this->assertSame($oldBefore, $oldAfter);
	}
	public function testBarrierReceptionFirstBlocksClaim(): void
	{
		$conversationId = $this->insertConversation();
		$sourceId = $this->insertInbound($conversationId);
		$draftId = $this->insertApprovedDraft(
			$conversationId, $sourceId
		);
		$other = self::connect();
		try {
			pg_query($other, 'BEGIN');
			pg_query_params($other,
				'SELECT pg_advisory_xact_lock(6955, $1)',
				[$conversationId]);
			pg_query_params($other,
				'INSERT INTO sales_messages ' .
				'(conversation_id, direction, ' .
				'sender_type, message, status) VALUES ' .
				'($1, \'INBOUND\', \'CONTACT\', ' .
				'\'Barrier\', \'RECEIVED\')',
				[$conversationId]);
			pg_query($other, 'COMMIT');
		} finally {
			pg_close($other);
		}
		$repository =
			new \App\AiSales\SalesMessageRepository();
		$this->assertFalse($repository->claimForSend(
			$draftId, 'tok', $this->versionOf($draftId)
		));
	}
	public function testBarrierClaimFirstThenNewDraft(): void
	{
		$conversationId = $this->insertConversation();
		$sourceId = $this->insertInbound($conversationId);
		$draftId = $this->insertApprovedDraft(
			$conversationId, $sourceId
		);
		$repository =
			new \App\AiSales\SalesMessageRepository();
		try {
			$this->assertTrue($repository->claimForSend(
				$draftId, 'tok', $this->versionOf($draftId)
			));
		} finally {
			$repository->releaseSendLock($draftId);
		}
		$newSourceId = $this->insertInbound(
			$conversationId, 'After claim'
		);
		$agent = $this->createMock(
			\App\AiSales\AiSalesAgentClient::class
		);
		$agent->expects($this->once())
			->method('generateReply')->willReturn([
				'message' => 'New', 'subject' => 'Re',
				'model' => 'test'
			]);
		$draft = $this->realDraftService(
			$conversationId, $agent
		)->generateAiDraft($conversationId, $newSourceId);
		$this->assertSame(
			$newSourceId,
			(int)$draft['source_inbound_message_id']
		);
	}
	public function testLock6955ContentionBarrier(): void
	{
		$conversationId = $this->insertConversation();
		$sourceId = $this->insertInbound($conversationId);
		$draftId = $this->insertApprovedDraft(
			$conversationId, $sourceId
		);
		$other = self::connect();
		try {
			pg_query($other, 'BEGIN');
			pg_query_params($other,
				'SELECT pg_advisory_xact_lock(6955, $1)',
				[$conversationId]);
			// Barrier: claim connection cannot acquire
			// 6955 while reception holds it.
			$try = pg_query_params(self::$connection,
				'SELECT pg_try_advisory_xact_lock' .
				'(6955, $1)', [$conversationId]);
			$this->assertSame(
				'f', pg_fetch_result($try, 0, 0),
				'Lock 6955 must be contended.'
			);
			pg_query_params($other,
				'INSERT INTO sales_messages ' .
				'(conversation_id, direction, ' .
				'sender_type, message, status) VALUES ' .
				'($1, \'INBOUND\', \'CONTACT\', ' .
				'\'Barrier\', \'RECEIVED\')',
				[$conversationId]);
			pg_query($other, 'COMMIT');
		} finally {
			pg_close($other);
		}
		$repository =
			new \App\AiSales\SalesMessageRepository();
		$this->assertFalse($repository->claimForSend(
			$draftId, 'tok', $this->versionOf($draftId)
		));
	}
	public function testRealTwoProcessConcurrencyBothOrders(): void
	{
		$config = self::validateTestDatabaseConfig([
			'AI_SALES_PG_TESTS' => getenv('AI_SALES_PG_TESTS'),
			'AI_SALES_PG_HOST' => getenv('AI_SALES_PG_HOST'),
			'AI_SALES_PG_PORT' => getenv('AI_SALES_PG_PORT'),
			'AI_SALES_PG_DB' => getenv('AI_SALES_PG_DB'),
			'AI_SALES_PG_USER' => getenv('AI_SALES_PG_USER'),
			'AI_SALES_PG_PASSWORD' =>
				getenv('AI_SALES_PG_PASSWORD'),
		]);
		$quote = static function ($value): string {
			return "'" . str_replace(
				['\\', "'"],
				['\\\\', "\\'"],
				(string)$value
			) . "'";
		};
		$dsn = 'host=' . self::escapeConnectionValue($config['host']) . ' port=' . self::escapeConnectionValue($config['port']) . ' dbname=' . self::escapeConnectionValue($config['dbname']) . ' user=' . self::escapeConnectionValue($config['user']) . ' password=' . self::escapeConnectionValue($config['password']) . ' connect_timeout=5';
		$root = dirname(__DIR__, 3);
		$workerCode = str_replace(
			'__ROOT__',
			var_export($root, true),
			<<<'WORKER'
<?php
require __ROOT__ . '/vendor/autoload.php';
require __ROOT__ . '/public/logic/global_arrays.php';
require __ROOT__ . '/public/inc/functions.php';
$GLOBALS['sql'] = pg_connect(
	getenv('E3_DSN'),
	PGSQL_CONNECT_FORCE_NEW
);
if (!$GLOBALS['sql']) {
	fwrite(STDERR, "Worker could not connect.\n");
	exit(2);
}
$db = pg_fetch_result(pg_query($GLOBALS['sql'], 'SELECT current_database()'), 0, 0);
if ($db !== 'allstockcontrol_test') { fwrite(STDERR, "Wrong database.\n"); exit(2); }
pg_query($GLOBALS['sql'], "SET statement_timeout = '30s'");
pg_query($GLOBALS['sql'], "SET lock_timeout = '25s'");
file_put_contents(getenv('E3_PID_FILE'), (string)pg_fetch_result(pg_query($GLOBALS['sql'], 'SELECT pg_backend_pid()'), 0, 0));
try {
	if (getenv('E3_MODE') === 'claim') {
		$repository =
			new App\AiSales\SalesMessageRepository();
		echo $repository->claimForSend(
			(int)getenv('E3_DRAFT'),
			'e3-token',
			(string)getenv('E3_VERSION')
		) ? 'CLAIMED' : 'REJECTED';
	} else {
		$service = new App\AiSales\SalesMessageService(
			new App\AiSales\SalesMessageRepository(),
			new App\AiSales\SalesConversationRepository(),
			new App\AiSales\SalesLeadRepository()
		);
		$processor =
			new App\AiSales\SalesMailboxProcessor(
				new App\AiSales\SalesMailboxClient(),
				new App\AiSales\SalesMessageRepository(),
				new App\AiSales\SalesConversationRepository(),
				new App\AiSales\SalesContactRepository(),
				$service,
				new App\AiSales\SalesAiDraftJobRepository()
			);
		$received = $processor->registerInboundMessage(
			(int)getenv('E3_CONV'),
			'New inbound during claim.',
			'E3 concurrency',
			(string)getenv('E3_MESSAGE_ID')
		);
		echo $received === null ? 'DUPLICATE' : 'RECEIVED';
	}
} catch (Throwable $e) {
	fwrite(
		STDERR,
		get_class($e) . ': ' . $e->getMessage() . "\n"
	);
	exit(3);
}
WORKER
		);

		foreach (['reception-first', 'claim-first'] as $order) {
			$conversationId = $this->insertConversation();
			$sourceId = $this->insertInbound($conversationId);
			$draftId = $this->insertApprovedDraft(
				$conversationId,
				$sourceId
			);
			$version = $this->versionOf($draftId);
			$messageId = 'e3-' . $order . '-'
				. bin2hex(random_bytes(4)) . '@example.com';
			$firstMode = $order === 'reception-first'
				? 'receive' : 'claim';
			$secondMode = $order === 'reception-first'
				? 'claim' : 'receive';

			$worker = tempnam(sys_get_temp_dir(), 'e3worker-');
			$this->assertNotFalse($worker);
			$this->assertNotFalse(
				file_put_contents($worker, $workerCode)
			);
			$holder = self::connect();
			$processes = [];
			try {
				// Barrier only: both workers still execute
				// the real claim/reception methods. The
				// table lock pauses the first worker inside
				// its transaction, after it has taken the
				// 6955 conversation lock, until the second
				// worker is seen waiting on that lock.
				$this->assertNotFalse(pg_query($holder, 'BEGIN'));
				$this->assertNotFalse(pg_query(
					$holder,
					'LOCK TABLE sales_messages '
					. 'IN SHARE ROW EXCLUSIVE MODE'
				));

				$spawn = function (string $mode) use (
					$worker,
					$dsn,
					$draftId,
					$version,
					$conversationId,
					$messageId,
					&$processes
				): void {
					$outFile = tempnam(
						sys_get_temp_dir(),
						'e3out-'
					);
					$errFile = tempnam(
						sys_get_temp_dir(),
						'e3err-'
					);
					$this->assertNotFalse($outFile);
					$this->assertNotFalse($errFile);
					$env = array_merge(getenv() ?: [], [
						'E3_DSN' => $dsn,
						'E3_MODE' => $mode,
						'E3_DRAFT' => (string)$draftId,
						'E3_VERSION' => $version,
						'E3_CONV' => (string)$conversationId,
						'E3_MESSAGE_ID' => $messageId, 'E3_PID_FILE' => $worker . '-' . $mode . '.pid',
					]);
					$process = proc_open(
						[PHP_BINARY, $worker],
						[
							0 => ['file', '/dev/null', 'r'],
							1 => ['file', $outFile, 'w'],
							2 => ['file', $errFile, 'w'],
						],
						$pipes,
						null,
						$env
					);
					$this->assertIsResource(
						$process,
						'Could not spawn ' . $mode . ' worker.'
					);
					$processes[$mode] = [
						'process' => $process,
						'out' => $outFile,
						'err' => $errFile,
						'exit' => null,
					];
				};

				$lockCount = function (
					string $sql,
					array $params
				): int {
					$result = pg_query_params(
						self::$connection,
						$sql,
						$params
					);
					$this->assertNotFalse(
						$result,
						pg_last_error(self::$connection)
					);
					return (int)pg_fetch_result($result, 0, 0);
				};

				$waitFor = function (
					callable $condition,
					string $description
				) use (&$processes): void {
					$deadline = microtime(true) + 10;
					while (microtime(true) < $deadline) {
						if ($condition()) {
							return;
						}
						foreach ($processes as $mode => $info) {
							$status = proc_get_status(
								$info['process']
							);
							if (!$status['running']
								&& $info['exit'] === null
							) {
								$processes[$mode]['exit'] =
									$status['exitcode'];
								$this->fail(
									$mode . ' worker exited ('
									. $status['exitcode']
									. ') before ' . $description
									. '. stderr: '
									. (string)file_get_contents(
										$info['err']
									)
								);
							}
						}
						usleep(50_000);
					}
					$this->fail(
						'Timed out waiting for ' . $description
					);
				};

				$spawn($firstMode);
				$readPid = static function (string $mode) use ($worker): int {
					for ($i = 0; $i < 100; $i++) {
						$f = $worker . '-' . $mode . '.pid';
						if (is_file($f) && filesize($f) > 0) return (int)file_get_contents($f);
						usleep(50000);
					}
					return 0;
				};
				$firstPid = $readPid($firstMode);
				$this->assertGreaterThan(0, $firstPid);
				// First worker: real method in progress,
				// holding 6955 and blocked writing
				// sales_messages by the barrier.
				$waitFor(
					fn(): bool => $lockCount(
						'SELECT COUNT(*) FROM pg_locks '
						. 'WHERE locktype = $1 '
						. 'AND classid = 6955 AND objid = $2 AND objsubid = 2 AND database = (SELECT oid FROM pg_database WHERE datname = current_database()) AND pid = $3 '
						. 'AND granted',
						['advisory', $conversationId, $firstPid]
					) === 1 && $lockCount(
						'SELECT COUNT(*) FROM pg_locks '
						. 'WHERE locktype = $1 '
						. 'AND relation = '
						. "'sales_messages'::regclass "
						. 'AND mode = $2 AND NOT granted AND pid = $3',
						['relation', 'RowExclusiveLock', $firstPid]
					) >= 1,
					'first worker to hold 6955 inside '
					. 'the real method'
				);

				$spawn($secondMode);
				$secondPid = $readPid($secondMode);
				$this->assertGreaterThan(0, $secondPid);
				$this->assertNotSame($firstPid, $secondPid);
				// Second worker: real method waiting on
				// the 6955 conversation lock.
				$waitFor(
					fn(): bool => $lockCount(
						'SELECT COUNT(*) FROM pg_locks '
						. 'WHERE locktype = $1 '
						. 'AND classid = 6955 AND objid = $2 AND objsubid = 2 AND database = (SELECT oid FROM pg_database WHERE datname = current_database()) AND pid = $3 '
						. 'AND NOT granted',
						['advisory', $conversationId, $secondPid]
					) >= 1,
					'second worker to wait on 6955 '
					. 'in pg_locks'
				);

				// Release the barrier; the first worker
				// commits, then the second proceeds.
				$this->assertNotFalse(
					pg_query($holder, 'COMMIT')
				);

				$deadline = microtime(true) + 15;
				foreach (array_keys($processes) as $mode) {
					while ($processes[$mode]['exit'] === null) {
						$status = proc_get_status(
							$processes[$mode]['process']
						);
						if (!$status['running']) {
							$processes[$mode]['exit'] =
								$status['exitcode'];
							break;
						}
						if (microtime(true) >= $deadline) {
							$this->fail(
								$mode . ' worker did not '
								. 'finish within 15 seconds.'
							);
						}
						usleep(50_000);
					}
				}

				$outputs = [];
				foreach ($processes as $mode => $info) {
					$outputs[$mode] = trim(
						(string)file_get_contents($info['out'])
					);
					$this->assertSame(
						0,
						$info['exit'],
						$mode . ' worker failed. stderr: '
						. (string)file_get_contents($info['err'])
					);
				}
				if ($order === 'reception-first') {
					$this->assertSame(
						'RECEIVED',
						$outputs['receive']
					);
					$this->assertSame(
						'REJECTED',
						$outputs['claim']
					);
				} else {
					$this->assertSame(
						'CLAIMED',
						$outputs['claim']
					);
					$this->assertSame(
						'RECEIVED',
						$outputs['receive']
					);
				}

				$draftStatus = pg_fetch_result(
					pg_query_params(
						self::$connection,
						'SELECT status FROM sales_messages '
						. 'WHERE sales_message_id = $1',
						[$draftId]
					),
					0,
					0
				);
				$this->assertSame(
					$order === 'reception-first'
						? 'APPROVED' : 'SENDING',
					$draftStatus
				);
				$newInbound = $lockCount(
					'SELECT COUNT(*) FROM sales_messages '
					. 'WHERE conversation_id = $1 '
					. "AND direction = 'INBOUND' "
					. "AND status = 'RECEIVED' "
					. 'AND sales_message_id > $2',
					[$conversationId, $sourceId]
				);
				$this->assertSame(1, $newInbound);
				$jobs = $lockCount(
					'SELECT COUNT(*) FROM '
					. 'sales_ai_draft_jobs j '
					. 'JOIN sales_messages m ON '
					. 'm.sales_message_id = '
					. 'j.source_inbound_message_id '
					. 'WHERE m.conversation_id = $1 '
					. 'AND m.sales_message_id > $2',
					[$conversationId, $sourceId]
				);
				$this->assertSame(1, $jobs);
				$jobStatus = pg_fetch_result(pg_query_params(self::$connection, 'SELECT j.status FROM sales_ai_draft_jobs j JOIN sales_messages m ON m.sales_message_id = j.source_inbound_message_id WHERE m.conversation_id = $1 AND m.sales_message_id > $2', [$conversationId, $sourceId]), 0, 0);
				$this->assertSame('PENDING', $jobStatus);
				$pidReceive = (int)file_get_contents($worker . '-receive.pid');
				$pidClaim = (int)file_get_contents($worker . '-claim.pid');
				$this->assertGreaterThan(0, $pidReceive);
				$this->assertGreaterThan(0, $pidClaim);
				$this->assertNotSame($pidReceive, $pidClaim);
				@unlink($worker . '-receive.pid'); @unlink($worker . '-claim.pid');
				if ($order === 'claim-first') {
					$newSourceId = (int)pg_fetch_result(pg_query_params(self::$connection, 'SELECT MAX(sales_message_id) FROM sales_messages WHERE conversation_id = $1 AND direction = \'INBOUND\'', [$conversationId]), 0, 0);
					$agent = $this->createMock(\App\AiSales\AiSalesAgentClient::class);
					$agent->expects($this->once())->method('generateReply')->willReturn(['message' => 'New draft', 'subject' => 'Re', 'model' => 'test']);
					$service = $this->realDraftService($conversationId, $agent);
					$first = $service->generateAiDraft($conversationId, $newSourceId);
					$second = $service->generateAiDraft($conversationId, $newSourceId);
					$this->assertSame($first['sales_message_id'], $second['sales_message_id']);
				}
			} finally {
				@pg_query($holder, 'ROLLBACK');
				pg_close($holder);
				foreach ($processes as $info) {
					$status = proc_get_status($info['process']);
					if ($status['running']) {
						proc_terminate($info['process']);
						$deadline = microtime(true) + 5;
						while (microtime(true) < $deadline && proc_get_status($info['process'])['running']) usleep(50000);
						if (proc_get_status($info['process'])['running']) proc_terminate($info['process'], 9);
					}
					proc_close($info['process']);
					@unlink($info['out']);
					@unlink($info['err']);
				}
				@unlink($worker);
				@unlink($worker . '-receive.pid');
				@unlink($worker . '-claim.pid');
			}
		}
	}

	public function testSendLockReentranceAndRelease(): void
	{
		$conversationId = $this->insertConversation();
		$sourceId = $this->insertInbound($conversationId);
		$draftId = $this->insertApprovedDraft($conversationId, $sourceId);
		$repository = new \App\AiSales\SalesMessageRepository();
		$this->assertTrue($repository->tryAcquireSendLock($draftId));
		$this->assertFalse($repository->tryAcquireSendLock($draftId), 'Reentrant acquisition must be rejected.');
		$repository->releaseSendLock($draftId);
		$this->assertTrue($repository->tryAcquireSendLock($draftId), 'Lock must be reacquirable after confirmed unlock.');
		$repository->releaseSendLock($draftId);
		$this->assertTrue($repository->tryAcquireSendLock($draftId));
		$otherInstance = new \App\AiSales\SalesMessageRepository();
		$this->assertFalse($otherInstance->tryAcquireSendLock($draftId), 'Same-connection instance must not reenter.');
		$repository->releaseSendLock($draftId);
		// Independent connection exclusivity + aborted tx
		$this->assertTrue($repository->tryAcquireSendLock($draftId));
		$other = self::connect();
		try {
			$GLOBALS['sql'] = $other;
			$otherRepo = new \App\AiSales\SalesMessageRepository();
			$this->assertFalse($otherRepo->tryAcquireSendLock($draftId));
		} finally { $GLOBALS['sql'] = self::$connection; }
		pg_query(self::$connection, 'BEGIN');
		@pg_query(self::$connection, 'SELECT * FROM nonexistent_table_e3');
		$repository->releaseSendLock($draftId);
		$this->assertSame(PGSQL_TRANSACTION_INERROR, pg_transaction_status(self::$connection), 'release must not rollback foreign aborted tx');
		pg_query(self::$connection, 'ROLLBACK');
		$repository->releaseSendLock($draftId);
		$this->assertTrue($repository->tryAcquireSendLock($draftId));
		$repository->releaseSendLock($draftId);
		pg_close($other);
	}

	public function testRetryFailedDraftJob(): void
	{
		$conversationId = $this->insertConversation();
		$sourceId = $this->insertInbound($conversationId);
		pg_query_params(self::$connection, "INSERT INTO sales_ai_draft_jobs (source_inbound_message_id, status, attempts, last_error) VALUES ($1, 'FAILED', 3, 'AI unavailable')", [$sourceId]);
		$jobs = new \App\AiSales\SalesAiDraftJobRepository();
		$failed = $jobs->listFailedByConversation($conversationId);
		$this->assertCount(1, $failed);
		$this->assertCount(0, $jobs->listFailedByConversation($conversationId + 999));
		$this->assertSame('FAILED', $failed[0]['status']);
		$this->assertTrue($jobs->retryFailed($sourceId));
		$other = self::connect();
		try {
			$GLOBALS['sql'] = $other;
			$this->assertFalse((new \App\AiSales\SalesAiDraftJobRepository())->retryFailed($sourceId), 'Concurrent retry must be rejected.');
		} finally { $GLOBALS['sql'] = self::$connection; pg_close($other); }
		$this->assertFalse($jobs->retryFailed(999999), 'Nonexistent job must be rejected.');
		$status = pg_fetch_result(pg_query_params(self::$connection, 'SELECT status FROM sales_ai_draft_jobs WHERE source_inbound_message_id = $1', [$sourceId]), 0, 0);
		$this->assertSame('PENDING', $status);
		$count = pg_fetch_result(pg_query_params(self::$connection, 'SELECT COUNT(*) FROM sales_messages WHERE source_inbound_message_id = $1', [$sourceId]), 0, 0);
		$this->assertSame('0', $count, 'Retry must not create duplicate drafts.');
		$agent = $this->createMock(\App\AiSales\AiSalesAgentClient::class);
		$agent->expects($this->once())->method('generateReply')->willReturn(['message' => 'Draft', 'subject' => 'Re', 'model' => 'test']);
		$processor = new \App\AiSales\SalesAiDraftJobProcessor($jobs, new \App\AiSales\SalesMessageRepository(), $this->realDraftService($conversationId, $agent));
		$stats = $processor->process(10);
		$this->assertSame(1, $stats['completed']);
		$count = pg_fetch_result(pg_query_params(self::$connection, 'SELECT COUNT(*) FROM sales_messages WHERE source_inbound_message_id = $1', [$sourceId]), 0, 0);
		$this->assertSame('1', $count);
	}

	public function testFailedJobRetryIneligibleWhenDraftDiscarded(): void
	{
		$conversationId = $this->insertConversation();
		$sourceId = $this->insertInbound($conversationId);
		pg_query_params(self::$connection, "INSERT INTO sales_messages (conversation_id, direction, sender_type, message, status, source_inbound_message_id) VALUES ($1, 'OUTBOUND', 'AI', 'old', 'DISCARDED', $2)", [$conversationId, $sourceId]);
		pg_query_params(self::$connection, "INSERT INTO sales_ai_draft_jobs (source_inbound_message_id, status, attempts, last_error) VALUES ($1, 'FAILED', 3, 'x')", [$sourceId]);
		$failed = (new \App\AiSales\SalesAiDraftJobRepository())->listFailedByConversation($conversationId);
		$this->assertCount(1, $failed);
		$this->assertTrue($failed[0]['draft_discarded']);
		$this->assertFalse($failed[0]['retry_eligible']);
		$this->assertSame('draft_discarded', $failed[0]['retry_blocked_reason']);
		$this->assertFalse((new \App\AiSales\SalesAiDraftJobRepository())->retryFailed($sourceId), 'R12: backend must reject discarded-draft retry.');
		$this->assertFalse((new \App\AiSales\SalesAiDraftJobRepository())->retryFailedWithAudit($sourceId, 1));
		$this->assertSame('FAILED', pg_fetch_result(pg_query_params(self::$connection, 'SELECT status FROM sales_ai_draft_jobs WHERE source_inbound_message_id = $1', [$sourceId]), 0, 0));
		$this->assertSame('DISCARDED', pg_fetch_result(pg_query_params(self::$connection, 'SELECT status FROM sales_messages WHERE source_inbound_message_id = $1', [$sourceId]), 0, 0));
	}

	public function testManuallyResolvedSentOrderingInContext(): void
	{
		// R13: sent_at stays NULL; send_resolved_at is only an
		// ordering reference. Resolved after the source => the
		// outbound was not known when the source arrived and
		// must not enter historical AI context.
		$conversationId = $this->insertConversation();
		pg_query_params(self::$connection, "INSERT INTO sales_messages (conversation_id, direction, sender_type, message, status, sent_at, send_resolved_at, created_at) VALUES ($1, 'OUTBOUND', 'AI', 'Resolved after source', 'SENT', NULL, '2026-01-01 11:00:00', '2026-01-01 09:00:00')", [$conversationId]);
		pg_query_params(self::$connection, "INSERT INTO sales_messages (conversation_id, direction, sender_type, message, status, sent_at, send_resolved_at, created_at) VALUES ($1, 'OUTBOUND', 'AI', 'Resolved before source', 'SENT', NULL, '2026-01-01 09:30:00', '2026-01-01 09:00:00')", [$conversationId]);
		$sourceId = $this->insertInbound($conversationId, 'Source question');
		pg_query_params(self::$connection, "UPDATE sales_messages SET created_at = '2026-01-01 10:00:00' WHERE sales_message_id = $1", [$sourceId]);
		$draftId = $this->insertApprovedDraft($conversationId, $sourceId);
		$captured = [];
		$agent = $this->createMock(\App\AiSales\AiSalesAgentClient::class);
		$agent->expects($this->once())->method('generateReply')->willReturnCallback(function (array $context) use (&$captured): array { $captured = $context; return ['message' => 'Regenerated', 'subject' => 'Re', 'model' => 'test']; });
		$service = new \App\AiSales\SalesMessageService(new \App\AiSales\SalesMessageRepository(), new \App\AiSales\SalesConversationRepository(), new \App\AiSales\SalesLeadRepository(), null, null, $agent);
		$this->assertTrue($service->regenerateDraft($draftId, $this->versionOf($draftId)));
		$texts = array_column($captured['messages'] ?? [], 'message');
		$this->assertContains('Resolved before source', $texts);
		$this->assertNotContains('Resolved after source', $texts);
		$this->assertEmpty(pg_fetch_result(pg_query_params(self::$connection, "SELECT sent_at FROM sales_messages WHERE message = 'Resolved after source'", []), 0, 0));
	}

	public function testRetryFailedWithAuditTransactional(): void
	{
		$conversationId = $this->insertConversation();
		$sourceId = $this->insertInbound($conversationId);
		pg_query_params(self::$connection, "INSERT INTO sales_ai_draft_jobs (source_inbound_message_id, status, attempts) VALUES ($1, 'FAILED', 3)", [$sourceId]);
		$jobs = new \App\AiSales\SalesAiDraftJobRepository();
		$auditBefore = (int)pg_fetch_result(pg_query_params(self::$connection, "SELECT COUNT(*) FROM activity_history WHERE related_table = 'sales_ai_draft_jobs' AND related_id = $1", [$sourceId]), 0, 0);
		// The intentional audit-insert failure emits exactly
		// one PHP warning naming activity_history. Capture
		// only that expected warning; any other warning
		// still reaches PHPUnit.
		$warnings = [];
		set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
			if (str_contains($message, 'activity_history')) {
				$warnings[] = $message;
				return true;
			}
			return false;
		});
		try {
			pg_query(self::$connection, 'ALTER TABLE activity_history RENAME TO activity_history_bak');
			try { $this->assertFalse($jobs->retryFailedWithAudit($sourceId, 1)); }
			finally { pg_query(self::$connection, 'ALTER TABLE activity_history_bak RENAME TO activity_history'); }
		} finally {
			restore_error_handler();
		}
		$this->assertCount(1, $warnings, 'Expected exactly one warning from the intentional activity_history failure.');
		$this->assertSame('FAILED', pg_fetch_result(pg_query_params(self::$connection, 'SELECT status FROM sales_ai_draft_jobs WHERE source_inbound_message_id = $1', [$sourceId]), 0, 0));
		$this->assertTrue($jobs->retryFailedWithAudit($sourceId, 1));
		$this->assertSame('PENDING', pg_fetch_result(pg_query_params(self::$connection, 'SELECT status FROM sales_ai_draft_jobs WHERE source_inbound_message_id = $1', [$sourceId]), 0, 0));
		$this->assertSame($auditBefore + 1, (int)pg_fetch_result(pg_query_params(self::$connection, "SELECT COUNT(*) FROM activity_history WHERE related_table = 'sales_ai_draft_jobs' AND related_id = $1", [$sourceId]), 0, 0));
	}

	public function testSimultaneousRetryOnlyOneSucceeds(): void
	{
		$conversationId = $this->insertConversation();
		$sourceId = $this->insertInbound($conversationId);
		pg_query_params(self::$connection, "INSERT INTO sales_ai_draft_jobs (source_inbound_message_id, status, attempts) VALUES ($1, 'FAILED', 3)", [$sourceId]);
		$auditBefore = (int)pg_fetch_result(pg_query_params(self::$connection, "SELECT COUNT(*) FROM activity_history WHERE related_table = 'sales_ai_draft_jobs' AND related_id = $1", [$sourceId]), 0, 0);
		$config = self::validateTestDatabaseConfig([
			'AI_SALES_PG_TESTS' => getenv('AI_SALES_PG_TESTS'),
			'AI_SALES_PG_HOST' => getenv('AI_SALES_PG_HOST'),
			'AI_SALES_PG_PORT' => getenv('AI_SALES_PG_PORT'),
			'AI_SALES_PG_DB' => getenv('AI_SALES_PG_DB'),
			'AI_SALES_PG_USER' => getenv('AI_SALES_PG_USER'),
			'AI_SALES_PG_PASSWORD' => getenv('AI_SALES_PG_PASSWORD'),
		]);
		$dsn = 'host=' . self::escapeConnectionValue($config['host']) . ' port=' . self::escapeConnectionValue($config['port']) . ' dbname=' . self::escapeConnectionValue($config['dbname']) . ' user=' . self::escapeConnectionValue($config['user']) . ' password=' . self::escapeConnectionValue($config['password']) . ' connect_timeout=5';
		$root = dirname(__DIR__, 3);
		$workerCode = str_replace(
			'__ROOT__',
			var_export($root, true),
			<<<'WORKER'
<?php
require __ROOT__ . '/vendor/autoload.php';
require __ROOT__ . '/public/logic/global_arrays.php';
require __ROOT__ . '/public/inc/functions.php';
$GLOBALS['sql'] = pg_connect(
	getenv('E4_DSN'),
	PGSQL_CONNECT_FORCE_NEW
);
if (!$GLOBALS['sql']) {
	fwrite(STDERR, "Worker could not connect.\n");
	exit(2);
}
$db = pg_fetch_result(pg_query($GLOBALS['sql'], 'SELECT current_database()'), 0, 0);
if ($db !== 'allstockcontrol_test') { fwrite(STDERR, "Wrong database.\n"); exit(2); }
pg_query($GLOBALS['sql'], "SET statement_timeout = '30s'");
pg_query($GLOBALS['sql'], "SET lock_timeout = '25s'");
file_put_contents(getenv('E4_PID_FILE'), (string)pg_fetch_result(pg_query($GLOBALS['sql'], 'SELECT pg_backend_pid()'), 0, 0));
try {
	$jobs = new App\AiSales\SalesAiDraftJobRepository();
	echo $jobs->retryFailedWithAudit((int)getenv('E4_SOURCE'), 1) ? 'OK' : 'NO';
} catch (Throwable $e) {
	fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n");
	exit(3);
}
WORKER
		);
		$worker = tempnam(sys_get_temp_dir(), 'e4worker-');
		$this->assertNotFalse($worker);
		$this->assertNotFalse(file_put_contents($worker, $workerCode));
		$holder = self::connect();
		$processes = [];
		try {
			// Barrier: hold the job row lock so both real
			// retryFailedWithAudit() calls are in flight and
			// waiting in pg_locks before either can proceed.
			// Releasing the barrier lets exactly one win.
			$this->assertNotFalse(pg_query($holder, 'BEGIN'));
			$this->assertNotFalse(pg_query_params(
				$holder,
				'SELECT source_inbound_message_id FROM sales_ai_draft_jobs WHERE source_inbound_message_id = $1 FOR UPDATE',
				[$sourceId]
			));

			$spawn = function (int $index) use ($worker, $dsn, $sourceId, &$processes): void {
				$outFile = tempnam(sys_get_temp_dir(), 'e4out-');
				$errFile = tempnam(sys_get_temp_dir(), 'e4err-');
				$this->assertNotFalse($outFile);
				$this->assertNotFalse($errFile);
				$env = array_merge(getenv() ?: [], [
					'E4_DSN' => $dsn,
					'E4_SOURCE' => (string)$sourceId,
					'E4_PID_FILE' => $worker . '-' . $index . '.pid',
				]);
				$process = proc_open(
					[PHP_BINARY, $worker],
					[
						0 => ['file', '/dev/null', 'r'],
						1 => ['file', $outFile, 'w'],
						2 => ['file', $errFile, 'w'],
					],
					$pipes,
					null,
					$env
				);
				$this->assertIsResource($process, 'Could not spawn retry worker ' . $index . '.');
				$processes[$index] = [
					'process' => $process,
					'out' => $outFile,
					'err' => $errFile,
					'pid_file' => $worker . '-' . $index . '.pid',
					'exit' => null,
				];
			};

			$waitFor = function (callable $condition, string $description) use (&$processes): void {
				$deadline = microtime(true) + 10;
				while (microtime(true) < $deadline) {
					if ($condition()) {
						return;
					}
					foreach ($processes as $index => $info) {
						$status = proc_get_status($info['process']);
						if (!$status['running'] && $info['exit'] === null) {
							$processes[$index]['exit'] = $status['exitcode'];
							$this->fail(
								'Retry worker ' . $index . ' exited (' . $status['exitcode'] . ') before ' . $description . '. stderr: ' . (string)file_get_contents($info['err'])
							);
						}
					}
					usleep(50_000);
				}
				$this->fail('Timed out waiting for ' . $description);
			};

			$readPid = static function (int $index) use ($worker): int {
				for ($i = 0; $i < 100; $i++) {
					$file = $worker . '-' . $index . '.pid';
					if (is_file($file) && filesize($file) > 0) {
						return (int)file_get_contents($file);
					}
					usleep(50_000);
				}
				return 0;
			};

			$waitingLocks = function (int $pid): int {
				$result = pg_query_params(
					self::$connection,
					'SELECT COUNT(*) FROM pg_locks WHERE pid = $1 AND NOT granted',
					[$pid]
				);
				$this->assertNotFalse($result, pg_last_error(self::$connection));
				return (int)pg_fetch_result($result, 0, 0);
			};

			$spawn(0);
			$firstPid = $readPid(0);
			$this->assertGreaterThan(0, $firstPid);
			$waitFor(
				fn(): bool => $waitingLocks($firstPid) >= 1,
				'first retry worker to wait on the job row lock in pg_locks'
			);

			$spawn(1);
			$secondPid = $readPid(1);
			$this->assertGreaterThan(0, $secondPid);
			$this->assertNotSame($firstPid, $secondPid, 'Retry workers must use independent PostgreSQL connections.');
			$waitFor(
				fn(): bool => $waitingLocks($secondPid) >= 1,
				'second retry worker to wait on the job row lock in pg_locks'
			);

			// Both retries are now genuinely simultaneous:
			// two processes, two connections, both blocked
			// inside the real method. Release the barrier.
			$this->assertTrue(proc_get_status($processes[0]['process'])['running']);
			$this->assertTrue(proc_get_status($processes[1]['process'])['running']);
			$this->assertNotFalse(pg_query($holder, 'COMMIT'));

			$deadline = microtime(true) + 15;
			foreach (array_keys($processes) as $index) {
				while ($processes[$index]['exit'] === null) {
					$status = proc_get_status($processes[$index]['process']);
					if (!$status['running']) {
						$processes[$index]['exit'] = $status['exitcode'];
						break;
					}
					if (microtime(true) >= $deadline) {
						$this->fail('Retry worker ' . $index . ' did not finish within 15 seconds.');
					}
					usleep(50_000);
				}
			}

			$results = [];
			foreach ($processes as $index => $info) {
				$this->assertSame(
					0,
					$info['exit'],
					'Retry worker ' . $index . ' failed. stderr: ' . (string)file_get_contents($info['err'])
				);
				$results[] = trim((string)file_get_contents($info['out']));
			}
			sort($results);
			$this->assertSame(['NO', 'OK'], $results, 'Exactly one simultaneous retry must succeed.');
			$this->assertSame('PENDING', pg_fetch_result(pg_query_params(self::$connection, 'SELECT status FROM sales_ai_draft_jobs WHERE source_inbound_message_id = $1', [$sourceId]), 0, 0));
			$this->assertSame(
				$auditBefore + 1,
				(int)pg_fetch_result(pg_query_params(self::$connection, "SELECT COUNT(*) FROM activity_history WHERE related_table = 'sales_ai_draft_jobs' AND related_id = $1", [$sourceId]), 0, 0),
				'Exactly one audit record must be generated.'
			);
		} finally {
			if (pg_transaction_status($holder) !== PGSQL_TRANSACTION_IDLE) {
				@pg_query($holder, 'ROLLBACK');
			}
			pg_close($holder);
			foreach ($processes as $info) {
				$status = proc_get_status($info['process']);
				if ($status['running']) {
					proc_terminate($info['process']);
					$deadline = microtime(true) + 5;
					while (microtime(true) < $deadline && proc_get_status($info['process'])['running']) {
						usleep(50_000);
					}
					if (proc_get_status($info['process'])['running']) {
						proc_terminate($info['process'], 9);
					}
				}
				proc_close($info['process']);
				@unlink($info['out']);
				@unlink($info['err']);
				@unlink($info['pid_file']);
			}
			@unlink($worker);
		}
	}

	public function testFailedJobEndpointPermissions(): void
	{
		$conversationId = $this->insertConversation();
		$sourceId = $this->insertInbound($conversationId);
		pg_query_params(self::$connection, "INSERT INTO sales_ai_draft_jobs (source_inbound_message_id, status, attempts, last_error) VALUES ($1, 'FAILED', 3, 'AI unavailable')", [$sourceId]);

		// Permission fixtures: admin role holds root_access,
		// viewer role only read_only (higher permission id,
		// so check_user_permission rejects root/system_admin).
		$this->assertNotFalse(pg_query(self::$connection, "INSERT INTO permissions (permission_id, permission_name) VALUES (1, 'root_access'), (2, 'system_admin'), (10, 'read_only') ON CONFLICT (permission_id) DO UPDATE SET permission_name = EXCLUDED.permission_name"), pg_last_error(self::$connection));
		$this->assertNotFalse(pg_query(self::$connection, "INSERT INTO roles (role_id, role_name) VALUES (1, 'Creator'), (8, 'Viewer') ON CONFLICT (role_id) DO UPDATE SET role_name = EXCLUDED.role_name"), pg_last_error(self::$connection));
		$this->assertNotFalse(pg_query(self::$connection, 'INSERT INTO role_permissions (role_id, permission_id) SELECT 1, 1 WHERE NOT EXISTS (SELECT 1 FROM role_permissions WHERE role_id = 1 AND permission_id = 1)'), pg_last_error(self::$connection));
		$this->assertNotFalse(pg_query(self::$connection, 'INSERT INTO role_permissions (role_id, permission_id) SELECT 8, 10 WHERE NOT EXISTS (SELECT 1 FROM role_permissions WHERE role_id = 8 AND permission_id = 10)'), pg_last_error(self::$connection));
		$adminId = $this->insertReturningId("INSERT INTO users (name, rank) VALUES ('E4 Admin', 1) RETURNING user_id");
		$viewerId = $this->insertReturningId("INSERT INTO users (name, rank) VALUES ('E4 Viewer', 8) RETURNING user_id");

		$config = self::validateTestDatabaseConfig([
			'AI_SALES_PG_TESTS' => getenv('AI_SALES_PG_TESTS'),
			'AI_SALES_PG_HOST' => getenv('AI_SALES_PG_HOST'),
			'AI_SALES_PG_PORT' => getenv('AI_SALES_PG_PORT'),
			'AI_SALES_PG_DB' => getenv('AI_SALES_PG_DB'),
			'AI_SALES_PG_USER' => getenv('AI_SALES_PG_USER'),
			'AI_SALES_PG_PASSWORD' => getenv('AI_SALES_PG_PASSWORD'),
		]);
		$dsn = 'host=' . self::escapeConnectionValue($config['host']) . ' port=' . self::escapeConnectionValue($config['port']) . ' dbname=' . self::escapeConnectionValue($config['dbname']) . ' user=' . self::escapeConnectionValue($config['user']) . ' password=' . self::escapeConnectionValue($config['password']) . ' connect_timeout=5';
		$root = dirname(__DIR__, 3);
		$workerCode = str_replace(
			'__ROOT__',
			var_export($root, true),
			<<<'WORKER'
<?php
define('DISABLE_SESSION', true);
define('SKIP_SESSION', true);
$_ENV['DB_HOST_LOCAL'] = getenv('E4_DB_HOST');
$_ENV['DB_PORT_LOCAL'] = getenv('E4_DB_PORT');
$_ENV['DB_NAME_LOCAL'] = getenv('E4_DB_NAME');
$_ENV['DB_USER_LOCAL'] = getenv('E4_DB_USER');
$_ENV['DB_PASSWORD_LOCAL'] = getenv('E4_DB_PASSWORD');
$_SERVER['REQUEST_METHOD'] = getenv('E4_METHOD');
$_SERVER['REQUEST_URI'] = '/api/' . getenv('E4_ENDPOINT');
$_SERVER['HTTP_HOST'] = '127.0.0.1';
$userId = (int)getenv('E4_USER_ID');
$_SESSION = $userId > 0 ? ['sc_UserId' => $userId] : [];
$_GET = ['conversation_id' => getenv('E4_CONVERSATION'), 'lang' => 'en'];
$_POST = ['action' => 'retry_job', 'source_inbound_message_id' => getenv('E4_SOURCE')];
$GLOBALS['sql'] = pg_connect(getenv('E4_DSN'), PGSQL_CONNECT_FORCE_NEW);
if (!$GLOBALS['sql']) { fwrite(STDERR, "Worker could not connect.\n"); exit(2); }
$db = pg_fetch_result(pg_query($GLOBALS['sql'], 'SELECT current_database()'), 0, 0);
if ($db !== 'allstockcontrol_test') { fwrite(STDERR, "Wrong database.\n"); exit(2); }
chdir(__ROOT__ . '/public/api');
require __ROOT__ . '/public/api/' . getenv('E4_ENDPOINT');
WORKER
		);
		$worker = tempnam(sys_get_temp_dir(), 'e4endpoint-');
		$this->assertNotFalse($worker);
		$this->assertNotFalse(file_put_contents($worker, $workerCode));

		// public/inc/env.php throws without a .env (CI).
		// Create a dummy one only when missing, like
		// HttpTestCase; the worker presets $_ENV DB_*_LOCAL
		// to the test database, so env.php cannot redirect
		// the endpoint to another database.
		$envPath = $root . '/.env';
		$createdEnv = false;
		if (!is_file($envPath)) {
			$lines = [
				'DB_HOST_LOCAL=127.0.0.1',
				'DB_PORT_LOCAL=5432',
				'DB_NAME_LOCAL=allstockcontrol_test',
				'DB_USER_LOCAL=test',
				'DB_PASSWORD_LOCAL=test',
				'DB_HOST_PROD=127.0.0.1',
				'DB_PORT_PROD=5432',
				'DB_NAME_PROD=allstockcontrol_test',
				'DB_USER_PROD=test',
				'DB_PASSWORD_PROD=test',
			];
			$this->assertNotFalse(file_put_contents($envPath, implode("\n", $lines) . "\n"));
			$createdEnv = true;
		}

		$auditCount = function () use ($sourceId): int {
			return (int)pg_fetch_result(pg_query_params(self::$connection, "SELECT COUNT(*) FROM activity_history WHERE related_table = 'sales_ai_draft_jobs' AND related_id = $1", [$sourceId]), 0, 0);
		};
		$jobStatus = function () use ($sourceId): string {
			return (string)pg_fetch_result(pg_query_params(self::$connection, 'SELECT status FROM sales_ai_draft_jobs WHERE source_inbound_message_id = $1', [$sourceId]), 0, 0);
		};

		$runEndpoint = function (string $endpoint, string $method, int $userId) use ($worker, $dsn, $config, $conversationId, $sourceId): array {
			$outFile = tempnam(sys_get_temp_dir(), 'e4epout-');
			$errFile = tempnam(sys_get_temp_dir(), 'e4eperr-');
			$this->assertNotFalse($outFile);
			$this->assertNotFalse($errFile);
			$env = array_merge(getenv() ?: [], [
				'APP_ENV' => 'local',
				'E4_DSN' => $dsn,
				'E4_DB_HOST' => $config['host'],
				'E4_DB_PORT' => $config['port'],
				'E4_DB_NAME' => $config['dbname'],
				'E4_DB_USER' => $config['user'],
				'E4_DB_PASSWORD' => $config['password'],
				'E4_ENDPOINT' => $endpoint,
				'E4_METHOD' => $method,
				'E4_USER_ID' => (string)$userId,
				'E4_CONVERSATION' => (string)$conversationId,
				'E4_SOURCE' => (string)$sourceId,
			]);
			$process = proc_open(
				[PHP_BINARY, $worker],
				[
					0 => ['file', '/dev/null', 'r'],
					1 => ['file', $outFile, 'w'],
					2 => ['file', $errFile, 'w'],
				],
				$pipes,
				null,
				$env
			);
			$this->assertIsResource($process, 'Could not spawn endpoint worker.');
			$exit = null;
			$deadline = microtime(true) + 15;
			while ($exit === null) {
				$status = proc_get_status($process);
				if (!$status['running']) {
					$exit = $status['exitcode'];
					break;
				}
				if (microtime(true) >= $deadline) {
					proc_terminate($process, 9);
					$this->fail('Endpoint worker did not finish within 15 seconds.');
				}
				usleep(50_000);
			}
			proc_close($process);
			$out = trim((string)file_get_contents($outFile));
			$err = trim((string)file_get_contents($errFile));
			@unlink($outFile);
			@unlink($errFile);
			$this->assertSame(0, $exit, 'Endpoint worker failed. stderr: ' . $err . ' stdout: ' . $out);
			$decoded = json_decode($out, true);
			$this->assertIsArray($decoded, 'Endpoint did not return JSON. stdout: ' . $out . ' stderr: ' . $err);
			return $decoded;
		};

		try {
			$auditBefore = $auditCount();

			$unauthGet = $runEndpoint('get_sales_messages.php', 'GET', 0);
			$this->assertFalse($unauthGet['success'] ?? true);
			$this->assertSame('NO_TOKEN', $unauthGet['reason'] ?? null);
			$this->assertArrayNotHasKey('failed_jobs', $unauthGet);

			$unauthManage = $runEndpoint('manage_sales_draft.php', 'POST', 0);
			$this->assertFalse($unauthManage['success'] ?? true);
			$this->assertSame('FAILED', $jobStatus(), 'Unauthenticated retry must not modify the job.');
			$this->assertSame($auditBefore, $auditCount(), 'Unauthenticated retry must not generate audit records.');

			$viewerGet = $runEndpoint('get_sales_messages.php', 'GET', $viewerId);
			$this->assertFalse($viewerGet['success'] ?? true);
			$this->assertSame('Permission denied.', $viewerGet['message'] ?? null);
			$this->assertArrayNotHasKey('failed_jobs', $viewerGet);

			$viewerManage = $runEndpoint('manage_sales_draft.php', 'POST', $viewerId);
			$this->assertFalse($viewerManage['success'] ?? true);
			$this->assertSame('FAILED', $jobStatus(), 'Non-admin retry must not modify the job.');
			$this->assertSame($auditBefore, $auditCount(), 'Non-admin retry must not generate audit records.');

			$adminGet = $runEndpoint('get_sales_messages.php', 'GET', $adminId);
			$this->assertTrue($adminGet['success'] ?? false, 'Admin get_sales_messages failed: ' . json_encode($adminGet));
			$this->assertCount(1, $adminGet['failed_jobs'] ?? []);
			$this->assertSame($sourceId, (int)$adminGet['failed_jobs'][0]['source_inbound_message_id']);
			$this->assertSame('Retry', $adminGet['translations']['retry'] ?? null);

			$adminManage = $runEndpoint('manage_sales_draft.php', 'POST', $adminId);
			$this->assertTrue($adminManage['success'] ?? false, 'Admin retry_job failed: ' . json_encode($adminManage));
			$this->assertSame('PENDING', $jobStatus());
			$this->assertSame($auditBefore + 1, $auditCount(), 'Admin retry must generate exactly one audit record.');
			$this->assertSame(
				$adminId,
				(int)pg_fetch_result(pg_query_params(self::$connection, "SELECT user_id FROM activity_history WHERE related_table = 'sales_ai_draft_jobs' AND related_id = $1 ORDER BY history_id DESC LIMIT 1", [$sourceId]), 0, 0)
			);
		} finally {
			@unlink($worker);
			if ($createdEnv) {
				@unlink($envPath);
			}
		}
	}

	private function insertUncertainDraft(
		int $conversationId
	): int {
		$draftId = $this->insertApprovedDraft(
			$conversationId
		);
		$repository =
			new \App\AiSales\SalesMessageRepository();
		$this->assertTrue(
			$repository->claimForSend(
				$draftId,
				'e5-token',
				$this->versionOf($draftId),
				'<uncertain@example.com>'
			)
		);
		$this->assertTrue(
			$repository->failSend(
				$draftId,
				'e5-token',
				'Email delivery outcome is ' .
				'uncertain; manual resolution ' .
				'required.',
				true
			)
		);
		return $draftId;
	}

	private function uncertainRow(int $draftId): array
	{
		$row = pg_fetch_assoc(pg_query_params(
			self::$connection,
			'SELECT status, provider_message_id, ' .
			'send_attempt_started_at, send_error, ' .
			'send_resolved_by_user_id, ' .
			'send_resolved_at, ' .
			'send_resolution_evidence, sent_at ' .
			'FROM sales_messages ' .
			'WHERE sales_message_id = $1',
			[$draftId]
		));
		$this->assertIsArray($row);
		return $row;
	}

	public function testResolveUncertainNotSentPersistsAuditWithoutSmtp(): void
	{
		pg_query(
			self::$connection,
			"INSERT INTO users (name) VALUES ('Admin')"
		);
		$conversationId = $this->insertConversation();
		$draftId = $this->insertUncertainDraft(
			$conversationId
		);

		$sender = $this->createMock(
			\App\AiSales\SalesEmailSender::class
		);
		// Confirming "not sent" must never resend.
		$sender->expects($this->never())
			->method('send');
		$service = $this->sendService(
			$conversationId,
			$sender
		);

		$this->assertTrue(
			$service->resolveUncertainSend(
				$draftId,
				false,
				null,
				1,
				'Not found in provider Sent folder ' .
				'or logs.'
			)
		);

		$row = $this->uncertainRow($draftId);
		$this->assertSame('APPROVED', $row['status']);
		$this->assertSame(
			'<uncertain@example.com>',
			$row['provider_message_id']
		);
		$this->assertNotNull(
			$row['send_attempt_started_at']
		);
		$this->assertNull($row['send_error']);
		$this->assertNull($row['sent_at']);
		$this->assertSame(
			'1',
			(string)$row['send_resolved_by_user_id']
		);
		$this->assertNotNull($row['send_resolved_at']);
		$this->assertSame(
			'Not found in provider Sent folder ' .
			'or logs.',
			$row['send_resolution_evidence']
		);
	}

	public function testResolveUncertainRejectsEmptyEvidenceAndIncompatibleStates(): void
	{
		pg_query(
			self::$connection,
			"INSERT INTO users (name) VALUES ('Admin')"
		);
		$conversationId = $this->insertConversation();
		$draftId = $this->insertUncertainDraft(
			$conversationId
		);

		$sender = $this->createMock(
			\App\AiSales\SalesEmailSender::class
		);
		$sender->expects($this->never())
			->method('send');
		$service = $this->sendService(
			$conversationId,
			$sender
		);

		// Evidence is mandatory even for an
		// authorized administrator: empty, blank and
		// missing evidence are all rejected without
		// modifying the message or its audit fields.
		foreach ([null, '', "  \t "] as $evidence) {
			try {
				$service->resolveUncertainSend(
					$draftId,
					true,
					null,
					1,
					$evidence
				);
				$this->fail(
					'Empty evidence must be rejected.'
				);
			} catch (InvalidArgumentException $e) {
				$this->assertStringContainsString(
					'evidence',
					$e->getMessage()
				);
			}
			$row = $this->uncertainRow($draftId);
			$this->assertSame(
				'SEND_UNCERTAIN',
				$row['status']
			);
			$this->assertNull(
				$row['send_resolved_by_user_id']
			);
			$this->assertNull(
				$row['send_resolved_at']
			);
			$this->assertNull(
				$row['send_resolution_evidence']
			);
		}

		// Incompatible states cannot be resolved:
		// an APPROVED draft and a SENT message both
		// reject the transition without changes.
		$approvedId = $this->insertApprovedDraft(
			$conversationId
		);
		$this->assertFalse(
			$service->resolveUncertainSend(
				$approvedId,
				true,
				null,
				1,
				'Provider log checked.'
			)
		);
		$this->assertSame(
			'APPROVED',
			$this->uncertainRow($approvedId)['status']
		);

		$sentId = $this->insertApprovedDraft(
			$conversationId
		);
		pg_query_params(
			self::$connection,
			"UPDATE sales_messages SET status = 'SENT', " .
			'sent_at = CURRENT_TIMESTAMP ' .
			'WHERE sales_message_id = $1',
			[$sentId]
		);
		$this->assertFalse(
			$service->resolveUncertainSend(
				$sentId,
				false,
				null,
				1,
				'Provider log checked.'
			)
		);
		$row = $this->uncertainRow($sentId);
		$this->assertSame('SENT', $row['status']);
		$this->assertNull(
			$row['send_resolution_evidence']
		);

		// A second resolution after a successful one
		// is rejected and keeps the first audit.
		$this->assertTrue(
			$service->resolveUncertainSend(
				$draftId,
				false,
				null,
				1,
				'First resolution evidence.'
			)
		);
		$this->assertFalse(
			$service->resolveUncertainSend(
				$draftId,
				true,
				null,
				1,
				'Second resolution attempt.'
			)
		);
		$row = $this->uncertainRow($draftId);
		$this->assertSame('APPROVED', $row['status']);
		$this->assertSame(
			'First resolution evidence.',
			$row['send_resolution_evidence']
		);
	}

	public function testResolveUncertainDoesNotTouchForeignTransaction(): void
	{
		pg_query(
			self::$connection,
			"INSERT INTO users (name) VALUES ('Admin')"
		);
		$conversationId = $this->insertConversation();
		$draftId = $this->insertUncertainDraft(
			$conversationId
		);

		$sender = $this->createMock(
			\App\AiSales\SalesEmailSender::class
		);
		$sender->expects($this->never())
			->method('send');
		$service = $this->sendService(
			$conversationId,
			$sender
		);

		// Foreign transaction owned by the caller,
		// with an uncommitted marker row.
		$this->assertNotFalse(
			pg_query(self::$connection, 'BEGIN')
		);
		try {
			pg_query(
				self::$connection,
				"INSERT INTO users (name) " .
				"VALUES ('Foreign Tx Marker')"
			);

			try {
				$service->resolveUncertainSend(
					$draftId,
					true,
					null,
					1,
					'Verified in provider logs.'
				);
				$this->fail(
					'Resolution inside a foreign ' .
					'transaction must be rejected.'
				);
			} catch (RuntimeException $e) {
				$this->assertStringContainsString(
					'foreign transaction',
					$e->getMessage()
				);
			}

			// The foreign transaction is still open
			// (not committed or rolled back by the
			// resolution) and the message is
			// untouched inside it.
			$this->assertSame(
				PGSQL_TRANSACTION_INTRANS,
				pg_transaction_status(self::$connection)
			);
			$this->assertSame(
				'SEND_UNCERTAIN',
				$this->uncertainRow($draftId)['status']
			);
		} finally {
			if (
				pg_transaction_status(self::$connection)
				!== PGSQL_TRANSACTION_IDLE
			) {
				pg_query(self::$connection, 'ROLLBACK');
			}
		}

		// Rolling back the foreign transaction also
		// removes its marker: the resolution never
		// committed it.
		$this->assertSame(
			'0',
			(string)pg_fetch_result(pg_query(
				self::$connection,
				'SELECT COUNT(*) FROM users ' .
				"WHERE name = 'Foreign Tx Marker'"
			), 0, 0)
		);
		$row = $this->uncertainRow($draftId);
		$this->assertSame('SEND_UNCERTAIN', $row['status']);
		$this->assertNull($row['send_resolved_at']);

		// The send lock was not leaked either.
		$other = self::connect();
		try {
			$lock = pg_query_params(
				$other,
				'SELECT pg_try_advisory_lock(6954, $1)',
				[$draftId]
			);
			$this->assertSame(
				't',
				pg_fetch_result($lock, 0, 0)
			);
			pg_query_params(
				$other,
				'SELECT pg_advisory_unlock(6954, $1)',
				[$draftId]
			);
		} finally {
			pg_close($other);
		}
	}

	public function testUncertainEndpointFieldsAndResolvePermissions(): void
	{
		$conversationId = $this->insertConversation();
		$draftId = $this->insertUncertainDraft(
			$conversationId
		);
		pg_query_params(
			self::$connection,
			'UPDATE sales_messages SET ' .
			"send_attempt_started_at = '2026-12-16 09:00:00' " .
			'WHERE sales_message_id = $1',
			[$draftId]
		);

		// Permission fixtures, same pattern as the
		// E.4 endpoint test: admin holds root_access,
		// viewer only read_only.
		$this->assertNotFalse(pg_query(self::$connection, "INSERT INTO permissions (permission_id, permission_name) VALUES (1, 'root_access'), (2, 'system_admin'), (10, 'read_only') ON CONFLICT (permission_id) DO UPDATE SET permission_name = EXCLUDED.permission_name"), pg_last_error(self::$connection));
		$this->assertNotFalse(pg_query(self::$connection, "INSERT INTO roles (role_id, role_name) VALUES (1, 'Creator'), (8, 'Viewer') ON CONFLICT (role_id) DO UPDATE SET role_name = EXCLUDED.role_name"), pg_last_error(self::$connection));
		$this->assertNotFalse(pg_query(self::$connection, 'INSERT INTO role_permissions (role_id, permission_id) SELECT 1, 1 WHERE NOT EXISTS (SELECT 1 FROM role_permissions WHERE role_id = 1 AND permission_id = 1)'), pg_last_error(self::$connection));
		$this->assertNotFalse(pg_query(self::$connection, 'INSERT INTO role_permissions (role_id, permission_id) SELECT 8, 10 WHERE NOT EXISTS (SELECT 1 FROM role_permissions WHERE role_id = 8 AND permission_id = 10)'), pg_last_error(self::$connection));
		$adminId = $this->insertReturningId("INSERT INTO users (name, rank) VALUES ('E5 Admin', 1) RETURNING user_id");
		$viewerId = $this->insertReturningId("INSERT INTO users (name, rank) VALUES ('E5 Viewer', 8) RETURNING user_id");

		$config = self::validateTestDatabaseConfig([
			'AI_SALES_PG_TESTS' => getenv('AI_SALES_PG_TESTS'),
			'AI_SALES_PG_HOST' => getenv('AI_SALES_PG_HOST'),
			'AI_SALES_PG_PORT' => getenv('AI_SALES_PG_PORT'),
			'AI_SALES_PG_DB' => getenv('AI_SALES_PG_DB'),
			'AI_SALES_PG_USER' => getenv('AI_SALES_PG_USER'),
			'AI_SALES_PG_PASSWORD' => getenv('AI_SALES_PG_PASSWORD'),
		]);
		$dsn = 'host=' . self::escapeConnectionValue($config['host']) . ' port=' . self::escapeConnectionValue($config['port']) . ' dbname=' . self::escapeConnectionValue($config['dbname']) . ' user=' . self::escapeConnectionValue($config['user']) . ' password=' . self::escapeConnectionValue($config['password']) . ' connect_timeout=5';
		$root = dirname(__DIR__, 3);
		$workerCode = str_replace(
			'__ROOT__',
			var_export($root, true),
			<<<'WORKER'
<?php
define('DISABLE_SESSION', true);
define('SKIP_SESSION', true);
$_ENV['DB_HOST_LOCAL'] = getenv('E5_DB_HOST');
$_ENV['DB_PORT_LOCAL'] = getenv('E5_DB_PORT');
$_ENV['DB_NAME_LOCAL'] = getenv('E5_DB_NAME');
$_ENV['DB_USER_LOCAL'] = getenv('E5_DB_USER');
$_ENV['DB_PASSWORD_LOCAL'] = getenv('E5_DB_PASSWORD');
$_SERVER['REQUEST_METHOD'] = getenv('E5_METHOD');
$_SERVER['REQUEST_URI'] = '/api/' . getenv('E5_ENDPOINT');
$_SERVER['HTTP_HOST'] = '127.0.0.1';
$userId = (int)getenv('E5_USER_ID');
$_SESSION = $userId > 0 ? ['sc_UserId' => $userId] : [];
$_GET = ['conversation_id' => getenv('E5_CONVERSATION'), 'lang' => 'en'];
$_POST = [
	'action' => 'resolve_uncertain',
	'sales_message_id' => getenv('E5_MESSAGE'),
	'was_sent' => getenv('E5_WAS_SENT'),
	'evidence' => getenv('E5_EVIDENCE'),
];
$GLOBALS['sql'] = pg_connect(getenv('E5_DSN'), PGSQL_CONNECT_FORCE_NEW);
if (!$GLOBALS['sql']) { fwrite(STDERR, "Worker could not connect.\n"); exit(2); }
$db = pg_fetch_result(pg_query($GLOBALS['sql'], 'SELECT current_database()'), 0, 0);
if ($db !== 'allstockcontrol_test') { fwrite(STDERR, "Wrong database.\n"); exit(2); }
chdir(__ROOT__ . '/public/api');
require __ROOT__ . '/public/api/' . getenv('E5_ENDPOINT');
WORKER
		);
		$worker = tempnam(sys_get_temp_dir(), 'e5endpoint-');
		$this->assertNotFalse($worker);
		$this->assertNotFalse(file_put_contents($worker, $workerCode));

		$envPath = $root . '/.env';
		$createdEnv = false;
		if (!is_file($envPath)) {
			$lines = [
				'DB_HOST_LOCAL=127.0.0.1',
				'DB_PORT_LOCAL=5432',
				'DB_NAME_LOCAL=allstockcontrol_test',
				'DB_USER_LOCAL=test',
				'DB_PASSWORD_LOCAL=test',
				'DB_HOST_PROD=127.0.0.1',
				'DB_PORT_PROD=5432',
				'DB_NAME_PROD=allstockcontrol_test',
				'DB_USER_PROD=test',
				'DB_PASSWORD_PROD=test',
			];
			$this->assertNotFalse(file_put_contents($envPath, implode("\n", $lines) . "\n"));
			$createdEnv = true;
		}

		$auditCount = function () use ($draftId): int {
			return (int)pg_fetch_result(pg_query_params(self::$connection, "SELECT COUNT(*) FROM activity_history WHERE related_table = 'sales_messages' AND related_id = $1", [$draftId]), 0, 0);
		};

		$runEndpoint = function (string $endpoint, string $method, int $userId) use ($worker, $dsn, $config, $conversationId, $draftId): array {
			$outFile = tempnam(sys_get_temp_dir(), 'e5epout-');
			$errFile = tempnam(sys_get_temp_dir(), 'e5eperr-');
			$this->assertNotFalse($outFile);
			$this->assertNotFalse($errFile);
			$env = array_merge(getenv() ?: [], [
				'APP_ENV' => 'local',
				'E5_DSN' => $dsn,
				'E5_DB_HOST' => $config['host'],
				'E5_DB_PORT' => $config['port'],
				'E5_DB_NAME' => $config['dbname'],
				'E5_DB_USER' => $config['user'],
				'E5_DB_PASSWORD' => $config['password'],
				'E5_ENDPOINT' => $endpoint,
				'E5_METHOD' => $method,
				'E5_USER_ID' => (string)$userId,
				'E5_CONVERSATION' => (string)$conversationId,
				'E5_MESSAGE' => (string)$draftId,
				'E5_WAS_SENT' => '0',
				'E5_EVIDENCE' => 'Checked provider Sent folder and logs: not sent.',
			]);
			$process = proc_open(
				[PHP_BINARY, $worker],
				[
					0 => ['file', '/dev/null', 'r'],
					1 => ['file', $outFile, 'w'],
					2 => ['file', $errFile, 'w'],
				],
				$pipes,
				null,
				$env
			);
			$this->assertIsResource($process, 'Could not spawn endpoint worker.');
			$exit = null;
			$deadline = microtime(true) + 15;
			while ($exit === null) {
				$status = proc_get_status($process);
				if (!$status['running']) {
					$exit = $status['exitcode'];
					break;
				}
				if (microtime(true) >= $deadline) {
					proc_terminate($process, 9);
					$this->fail('Endpoint worker did not finish within 15 seconds.');
				}
				usleep(50_000);
			}
			proc_close($process);
			$out = trim((string)file_get_contents($outFile));
			$err = trim((string)file_get_contents($errFile));
			@unlink($outFile);
			@unlink($errFile);
			$this->assertSame(0, $exit, 'Endpoint worker failed. stderr: ' . $err . ' stdout: ' . $out);
			$decoded = json_decode($out, true);
			$this->assertIsArray($decoded, 'Endpoint did not return JSON. stdout: ' . $out . ' stderr: ' . $err);
			return $decoded;
		};

		try {
			$auditBefore = $auditCount();

			// Unauthenticated: neither the uncertain
			// fields nor the resolution are available.
			$unauthGet = $runEndpoint('get_sales_messages.php', 'GET', 0);
			$this->assertFalse($unauthGet['success'] ?? true);
			$this->assertStringNotContainsString(
				'uncertain@example.com',
				(string)json_encode($unauthGet)
			);
			$unauthManage = $runEndpoint('manage_sales_draft.php', 'POST', 0);
			$this->assertFalse($unauthManage['success'] ?? true);
			$this->assertSame(
				'SEND_UNCERTAIN',
				$this->uncertainRow($draftId)['status'],
				'Unauthenticated resolution must not modify the message.'
			);
			$this->assertSame($auditBefore, $auditCount(), 'Unauthenticated resolution must not generate audit records.');

			// Authenticated without permission.
			$viewerGet = $runEndpoint('get_sales_messages.php', 'GET', $viewerId);
			$this->assertFalse($viewerGet['success'] ?? true);
			$this->assertSame('Permission denied.', $viewerGet['message'] ?? null);
			$this->assertStringNotContainsString(
				'uncertain@example.com',
				(string)json_encode($viewerGet)
			);
			$viewerManage = $runEndpoint('manage_sales_draft.php', 'POST', $viewerId);
			$this->assertFalse($viewerManage['success'] ?? true);
			$row = $this->uncertainRow($draftId);
			$this->assertSame('SEND_UNCERTAIN', $row['status'], 'Non-admin resolution must not modify the message.');
			$this->assertNull($row['send_resolution_evidence']);
			$this->assertSame($auditBefore, $auditCount(), 'Non-admin resolution must not generate audit records.');

			// Admin: get_sales_messages.php really
			// returns Message-ID, attempt date and
			// the sanitized error for SEND_UNCERTAIN.
			$adminGet = $runEndpoint('get_sales_messages.php', 'GET', $adminId);
			$this->assertTrue($adminGet['success'] ?? false, 'Admin get_sales_messages failed: ' . json_encode($adminGet));
			$uncertain = null;
			foreach ($adminGet['data'] ?? [] as $message) {
				if ((int)($message['sales_message_id'] ?? 0) === $draftId) {
					$uncertain = $message;
				}
			}
			$this->assertIsArray($uncertain, 'SEND_UNCERTAIN message missing from endpoint response.');
			$this->assertSame('SEND_UNCERTAIN', $uncertain['status'] ?? null);
			$this->assertSame(
				'<uncertain@example.com>',
				$uncertain['provider_message_id'] ?? null
			);
			$this->assertSame(
				'2026-12-16 09:00:00',
				$uncertain['send_attempt_started_at'] ?? null
			);
			$this->assertSame(
				'Email delivery outcome is uncertain; ' .
				'manual resolution required.',
				$uncertain['send_error'] ?? null
			);

			// Admin resolution through the real
			// endpoint persists decision and audit.
			$adminManage = $runEndpoint('manage_sales_draft.php', 'POST', $adminId);
			$this->assertTrue($adminManage['success'] ?? false, 'Admin resolve_uncertain failed: ' . json_encode($adminManage));
			$row = $this->uncertainRow($draftId);
			$this->assertSame('APPROVED', $row['status']);
			$this->assertSame(
				(string)$adminId,
				(string)$row['send_resolved_by_user_id']
			);
			$this->assertNotNull($row['send_resolved_at']);
			$this->assertSame(
				'Checked provider Sent folder and logs: not sent.',
				$row['send_resolution_evidence']
			);
			$this->assertSame($auditBefore + 1, $auditCount(), 'Admin resolution must generate exactly one audit record.');
			$this->assertSame(
				$adminId,
				(int)pg_fetch_result(pg_query_params(self::$connection, "SELECT user_id FROM activity_history WHERE related_table = 'sales_messages' AND related_id = $1 ORDER BY history_id DESC LIMIT 1", [$draftId]), 0, 0)
			);
		} finally {
			@unlink($worker);
			if ($createdEnv) {
				@unlink($envPath);
			}
		}
	}

	public function testSimultaneousResolveUncertainOnlyOneSucceeds(): void
	{
		pg_query(
			self::$connection,
			"INSERT INTO users (name) VALUES ('Admin A'), ('Admin B')"
		);
		$conversationId = $this->insertConversation();
		$draftId = $this->insertUncertainDraft(
			$conversationId
		);

		$config = self::validateTestDatabaseConfig([
			'AI_SALES_PG_TESTS' => getenv('AI_SALES_PG_TESTS'),
			'AI_SALES_PG_HOST' => getenv('AI_SALES_PG_HOST'),
			'AI_SALES_PG_PORT' => getenv('AI_SALES_PG_PORT'),
			'AI_SALES_PG_DB' => getenv('AI_SALES_PG_DB'),
			'AI_SALES_PG_USER' => getenv('AI_SALES_PG_USER'),
			'AI_SALES_PG_PASSWORD' => getenv('AI_SALES_PG_PASSWORD'),
		]);
		$dsn = 'host=' . self::escapeConnectionValue($config['host']) . ' port=' . self::escapeConnectionValue($config['port']) . ' dbname=' . self::escapeConnectionValue($config['dbname']) . ' user=' . self::escapeConnectionValue($config['user']) . ' password=' . self::escapeConnectionValue($config['password']) . ' connect_timeout=5';
		$root = dirname(__DIR__, 3);
		$workerCode = str_replace(
			'__ROOT__',
			var_export($root, true),
			<<<'WORKER'
<?php
require __ROOT__ . '/vendor/autoload.php';
require __ROOT__ . '/public/logic/global_arrays.php';
require __ROOT__ . '/public/inc/functions.php';
$GLOBALS['sql'] = pg_connect(
	getenv('E5C_DSN'),
	PGSQL_CONNECT_FORCE_NEW
);
if (!$GLOBALS['sql']) {
	fwrite(STDERR, "Worker could not connect.\n");
	exit(2);
}
$db = pg_fetch_result(pg_query($GLOBALS['sql'], 'SELECT current_database()'), 0, 0);
if ($db !== 'allstockcontrol_test') { fwrite(STDERR, "Wrong database.\n"); exit(2); }
pg_query($GLOBALS['sql'], "SET statement_timeout = '30s'");
pg_query($GLOBALS['sql'], "SET lock_timeout = '25s'");
file_put_contents(getenv('E5C_PID_FILE'), (string)pg_fetch_result(pg_query($GLOBALS['sql'], 'SELECT pg_backend_pid()'), 0, 0));
try {
	$service = new App\AiSales\SalesMessageService(
		new App\AiSales\SalesMessageRepository(),
		new App\AiSales\SalesConversationRepository(),
		new App\AiSales\SalesLeadRepository(),
		null,
		null,
		null,
		null,
		static fn (int $id): bool => in_array($id, [1, 2], true)
	);
	echo $service->resolveUncertainSend(
		(int)getenv('E5C_MESSAGE'),
		getenv('E5C_WAS_SENT') === '1',
		null,
		(int)getenv('E5C_USER'),
		(string)getenv('E5C_EVIDENCE')
	) ? 'OK' : 'NO';
} catch (Throwable $e) {
	echo 'REJECTED: ' . $e->getMessage();
}
WORKER
		);
		$worker = tempnam(sys_get_temp_dir(), 'e5cworker-');
		$this->assertNotFalse($worker);
		$this->assertNotFalse(file_put_contents($worker, $workerCode));
		$holder = self::connect();
		$processes = [];
		try {
			// Barrier: hold the message row lock so
			// the first real resolution is in flight,
			// holding the 6954 send lock and waiting
			// in pg_locks, when the second resolution
			// is attempted from another process and
			// connection.
			$this->assertNotFalse(pg_query($holder, 'BEGIN'));
			$this->assertNotFalse(pg_query_params(
				$holder,
				'SELECT sales_message_id FROM sales_messages WHERE sales_message_id = $1 FOR UPDATE',
				[$draftId]
			));

			$spawn = function (int $index, string $wasSent, int $userId, string $evidence) use ($worker, $dsn, $draftId, &$processes): void {
				$outFile = tempnam(sys_get_temp_dir(), 'e5cout-');
				$errFile = tempnam(sys_get_temp_dir(), 'e5cerr-');
				$this->assertNotFalse($outFile);
				$this->assertNotFalse($errFile);
				$env = array_merge(getenv() ?: [], [
					'E5C_DSN' => $dsn,
					'E5C_MESSAGE' => (string)$draftId,
					'E5C_WAS_SENT' => $wasSent,
					'E5C_USER' => (string)$userId,
					'E5C_EVIDENCE' => $evidence,
					'E5C_PID_FILE' => $worker . '-' . $index . '.pid',
				]);
				$process = proc_open(
					[PHP_BINARY, $worker],
					[
						0 => ['file', '/dev/null', 'r'],
						1 => ['file', $outFile, 'w'],
						2 => ['file', $errFile, 'w'],
					],
					$pipes,
					null,
					$env
				);
				$this->assertIsResource($process, 'Could not spawn resolution worker ' . $index . '.');
				$processes[$index] = [
					'process' => $process,
					'out' => $outFile,
					'err' => $errFile,
					'pid_file' => $worker . '-' . $index . '.pid',
					'exit' => null,
				];
			};

			$readPid = static function (int $index) use ($worker): int {
				for ($i = 0; $i < 100; $i++) {
					$file = $worker . '-' . $index . '.pid';
					if (is_file($file) && filesize($file) > 0) {
						return (int)file_get_contents($file);
					}
					usleep(50_000);
				}
				return 0;
			};

			$lockCount = function (string $sql, array $params): int {
				$result = pg_query_params(
					self::$connection,
					$sql,
					$params
				);
				$this->assertNotFalse(
					$result,
					pg_last_error(self::$connection)
				);
				return (int)pg_fetch_result($result, 0, 0);
			};

			$waitExit = function (int $index) use (&$processes): void {
				$deadline = microtime(true) + 15;
				while ($processes[$index]['exit'] === null) {
					$status = proc_get_status($processes[$index]['process']);
					if (!$status['running']) {
						$processes[$index]['exit'] = $status['exitcode'];
						break;
					}
					if (microtime(true) >= $deadline) {
						$this->fail('Resolution worker ' . $index . ' did not finish within 15 seconds.');
					}
					usleep(50_000);
				}
			};

			$spawn(0, '1', 1, 'Winner evidence A.');
			$firstPid = $readPid(0);
			$this->assertGreaterThan(0, $firstPid);

			// First worker: inside the real method,
			// holding advisory lock 6954 for this
			// message and blocked on the row lock.
			$deadline = microtime(true) + 10;
			$contended = false;
			while (microtime(true) < $deadline) {
				$holdsSendLock = $lockCount(
					'SELECT COUNT(*) FROM pg_locks ' .
					'WHERE locktype = $1 ' .
					'AND classid = 6954 AND objid = $2 AND objsubid = 2 ' .
					'AND database = (SELECT oid FROM pg_database WHERE datname = current_database()) ' .
					'AND pid = $3 AND granted',
					['advisory', $draftId, $firstPid]
				) === 1;
				$waiting = $lockCount(
					'SELECT COUNT(*) FROM pg_locks WHERE pid = $1 AND NOT granted',
					[$firstPid]
				) >= 1;
				if ($holdsSendLock && $waiting) {
					$contended = true;
					break;
				}
				if (!proc_get_status($processes[0]['process'])['running']) {
					$this->fail(
						'First resolution worker exited before contention. stderr: ' .
						(string)file_get_contents($processes[0]['err']) .
						' stdout: ' .
						(string)file_get_contents($processes[0]['out'])
					);
				}
				usleep(50_000);
			}
			$this->assertTrue(
				$contended,
				'First resolution must hold 6954 and wait in pg_locks.'
			);

			// Second, simultaneous resolution from an
			// independent process/connection with the
			// opposite decision: it must be rejected
			// while the first is still in flight.
			$spawn(1, '0', 2, 'Loser evidence B.');
			$secondPid = $readPid(1);
			$this->assertGreaterThan(0, $secondPid);
			$this->assertNotSame(
				$firstPid,
				$secondPid,
				'Resolution workers must use independent PostgreSQL connections.'
			);
			$waitExit(1);
			$this->assertSame(
				0,
				$processes[1]['exit'],
				'Second worker failed. stderr: ' . (string)file_get_contents($processes[1]['err'])
			);
			$this->assertStringStartsWith(
				'REJECTED: Send is still in progress',
				trim((string)file_get_contents($processes[1]['out']))
			);
			$this->assertTrue(
				proc_get_status($processes[0]['process'])['running'],
				'First resolution must still be in flight during the second attempt.'
			);

			// Release the barrier: exactly the first
			// resolution succeeds, with its own audit.
			$this->assertNotFalse(pg_query($holder, 'COMMIT'));
			$waitExit(0);
			$this->assertSame(
				0,
				$processes[0]['exit'],
				'First worker failed. stderr: ' . (string)file_get_contents($processes[0]['err'])
			);
			$this->assertSame(
				'OK',
				trim((string)file_get_contents($processes[0]['out']))
			);

			$row = $this->uncertainRow($draftId);
			$this->assertSame('SENT', $row['status']);
			$this->assertSame(
				'1',
				(string)$row['send_resolved_by_user_id']
			);
			$this->assertNotNull($row['send_resolved_at']);
			$this->assertSame(
				'Winner evidence A.',
				$row['send_resolution_evidence'],
				'Exactly one resolution audit must persist.'
			);
		} finally {
			if (pg_transaction_status($holder) !== PGSQL_TRANSACTION_IDLE) {
				@pg_query($holder, 'ROLLBACK');
			}
			pg_close($holder);
			foreach ($processes as $info) {
				$status = proc_get_status($info['process']);
				if ($status['running']) {
					proc_terminate($info['process']);
					$deadline = microtime(true) + 5;
					while (microtime(true) < $deadline && proc_get_status($info['process'])['running']) {
						usleep(50_000);
					}
					if (proc_get_status($info['process'])['running']) {
						proc_terminate($info['process'], 9);
					}
				}
				proc_close($info['process']);
				@unlink($info['out']);
				@unlink($info['err']);
				@unlink($info['pid_file']);
			}
			@unlink($worker);
		}
	}


	// --------------------------------------------------
	// E.6 — Operational status and notifications
	// --------------------------------------------------

	/**
	 * Recording notifier whose sender also reads the
	 * persisted state through an independent
	 * connection at notification time. If a
	 * notification were sent before COMMIT, the
	 * independent connection would still see the old
	 * state, so the recorded snapshot proves
	 * post-commit delivery.
	 */
	private function recordingNotifier(
		array &$events,
		?callable $snapshot = null
	): \App\AiSales\SalesOperationalNotifier {
		$other = self::connect();

		return new \App\AiSales\SalesOperationalNotifier(
			static function (array $payload) use (
				&$events,
				$snapshot,
				$other
			): void {
				$events[] = [
					'payload' => $payload,
					'seen' => $snapshot !== null
						? $snapshot($other, $payload)
						: null
				];
			}
		);
	}

	private function operationalSendService(
		int $conversationId,
		$sender,
		\App\AiSales\SalesOperationalNotifier $notifier
	): \App\AiSales\SalesMessageService {
		$convRow = pg_fetch_assoc(pg_query_params(
			self::$connection,
			'SELECT conv.sales_lead_id, ' .
			'conv.sales_contact_id, c.email, ' .
			'l.sales_company_id ' .
			'FROM sales_conversations conv ' .
			'JOIN sales_contacts c ' .
			'ON c.sales_contact_id = ' .
			'conv.sales_contact_id ' .
			'JOIN sales_leads l ' .
			'ON l.sales_lead_id = conv.sales_lead_id ' .
			'WHERE conv.conversation_id = $1',
			[$conversationId]
		));
		$conversationRepository = $this->createMock(
			\App\AiSales\SalesConversationRepository::class
		);
		$conversationRepository->method('findById')
			->willReturn([
				'conversation_id' => $conversationId,
				'sales_lead_id' =>
					(int)$convRow['sales_lead_id'],
				'sales_contact_id' =>
					(int)$convRow['sales_contact_id'],
				'channel' => 'EMAIL',
				'status' => 'OPEN'
			]);
		$conversationRepository
			->method('markWaitingReplyIfNotNewer')
			->willReturn(true);

		$leadRepository = $this->createMock(
			\App\AiSales\SalesLeadRepository::class
		);
		$leadRepository->method('findById')
			->willReturn([
				'sales_lead_id' =>
					(int)$convRow['sales_lead_id'],
				'sales_company_id' =>
					(int)$convRow['sales_company_id'],
				'primary_contact_id' =>
					(int)$convRow['sales_contact_id'],
				'stage' => 'NEW'
			]);
		$leadRepository
			->method('updateAfterContactIfNotAdvanced')
			->willReturn(true);

		$contactRepository = $this->createMock(
			\App\AiSales\SalesContactRepository::class
		);
		$contactRepository->method('findById')
			->willReturn([
				'sales_contact_id' =>
					(int)$convRow['sales_contact_id'],
				'sales_company_id' =>
					(int)$convRow['sales_company_id'],
				'email' => $convRow['email'],
				'do_not_contact' => false
			]);

		return new \App\AiSales\SalesMessageService(
			new \App\AiSales\SalesMessageRepository(),
			$conversationRepository,
			$leadRepository,
			null,
			$contactRepository,
			null,
			$sender,
			static fn (int $userId): bool => $userId === 1,
			$notifier
		);
	}

	public function testOperationalJobsEndpointStatesIsolationAndSanitization(): void
	{
		$conversationId = $this->insertConversation();
		$otherConversationId = $this->insertConversation();

		$pendingSource = $this->insertInbound($conversationId, 'Pending.');
		$processingSource = $this->insertInbound($conversationId, 'Processing.');
		$completedSource = $this->insertInbound($conversationId, 'Completed.');
		$failedSource = $this->insertInbound($conversationId, 'Failed.');
		$otherSource = $this->insertInbound($otherConversationId, 'Other.');

		$insertJob = function (
			int $sourceId,
			string $status,
			int $attempts,
			?string $lastError
		): void {
			$result = pg_query_params(
				self::$connection,
				'INSERT INTO sales_ai_draft_jobs ' .
				'(source_inbound_message_id, status, ' .
				'attempts, last_error, claimed_at, ' .
				'next_attempt_at) VALUES ' .
				'($1, $2, $3, $4, ' .
				"CASE WHEN $2::varchar = 'PROCESSING' " .
				'THEN CURRENT_TIMESTAMP END, ' .
				"CASE WHEN $2::varchar = 'PENDING' " .
				'THEN CURRENT_TIMESTAMP + ' .
				"INTERVAL '60 seconds' " .
				'ELSE CURRENT_TIMESTAMP END)',
				[$sourceId, $status, $attempts, $lastError]
			);
			$this->assertNotFalse(
				$result,
				pg_last_error(self::$connection)
			);
		};

		$insertJob($pendingSource, 'PENDING', 1, 'AI unavailable token=secret123');
		$insertJob($processingSource, 'PROCESSING', 0, null);
		$insertJob($completedSource, 'COMPLETED', 1, null);
		$insertJob($failedSource, 'FAILED', 3, 'Definitive password=hunter2');
		$insertJob($otherSource, 'PENDING', 0, null);

		// Send states in the same conversation.
		$sendingId = $this->insertApprovedDraft($conversationId);
		pg_query_params(
			self::$connection,
			"UPDATE sales_messages SET status = 'SENDING', " .
			'send_attempt_started_at = CURRENT_TIMESTAMP ' .
			'WHERE sales_message_id = $1',
			[$sendingId]
		);
		$postSendId = $this->insertApprovedDraft($conversationId);
		pg_query_params(
			self::$connection,
			"UPDATE sales_messages SET status = 'SENT', " .
			'sent_at = CURRENT_TIMESTAMP, ' .
			'post_send_pending = TRUE ' .
			'WHERE sales_message_id = $1',
			[$postSendId]
		);
		$uncertainId = $this->insertApprovedDraft($conversationId);
		pg_query_params(
			self::$connection,
			'UPDATE sales_messages SET ' .
			"status = 'SEND_UNCERTAIN', " .
			'send_attempt_started_at = CURRENT_TIMESTAMP, ' .
			'send_error = $2 ' .
			'WHERE sales_message_id = $1',
			[$uncertainId, 'Outcome unknown token=secret123']
		);

		// Repository-level isolation and sanitization.
		$jobs = new \App\AiSales\SalesAiDraftJobRepository();
		$operational = $jobs->listOperationalByConversation($conversationId);
		$this->assertCount(4, $operational);
		$bySource = [];
		foreach ($operational as $row) {
			$bySource[$row['source_inbound_message_id']] = $row;
			$this->assertSame(
				$conversationId,
				$row['conversation_id']
			);
			$this->assertArrayNotHasKey('claim_token', $row);
			$this->assertStringNotContainsString(
				'secret123',
				(string)($row['last_error'] ?? '')
			);
			$this->assertStringNotContainsString(
				'hunter2',
				(string)($row['last_error'] ?? '')
			);
		}
		$this->assertSame('PENDING', $bySource[$pendingSource]['status']);
		$this->assertSame(1, $bySource[$pendingSource]['attempts']);
		$this->assertNotNull($bySource[$pendingSource]['next_attempt_at']);
		$this->assertSame('PROCESSING', $bySource[$processingSource]['status']);
		$this->assertNotNull($bySource[$processingSource]['claimed_at']);
		$this->assertSame('COMPLETED', $bySource[$completedSource]['status']);
		$this->assertSame('FAILED', $bySource[$failedSource]['status']);
		$this->assertSame(3, $bySource[$failedSource]['attempts']);

		$otherOperational = $jobs->listOperationalByConversation($otherConversationId);
		$this->assertCount(1, $otherOperational);
		$this->assertSame(
			$otherSource,
			$otherOperational[0]['source_inbound_message_id']
		);
		$this->assertSame(
			[],
			$jobs->listOperationalByConversation(0)
		);

		// Endpoint-level permissions: operational data
		// is admin-only, exactly like failed_jobs.
		$this->assertNotFalse(pg_query(self::$connection, "INSERT INTO permissions (permission_id, permission_name) VALUES (1, 'root_access'), (2, 'system_admin'), (10, 'read_only') ON CONFLICT (permission_id) DO UPDATE SET permission_name = EXCLUDED.permission_name"), pg_last_error(self::$connection));
		$this->assertNotFalse(pg_query(self::$connection, "INSERT INTO roles (role_id, role_name) VALUES (1, 'Creator'), (8, 'Viewer') ON CONFLICT (role_id) DO UPDATE SET role_name = EXCLUDED.role_name"), pg_last_error(self::$connection));
		$this->assertNotFalse(pg_query(self::$connection, 'INSERT INTO role_permissions (role_id, permission_id) SELECT 1, 1 WHERE NOT EXISTS (SELECT 1 FROM role_permissions WHERE role_id = 1 AND permission_id = 1)'), pg_last_error(self::$connection));
		$this->assertNotFalse(pg_query(self::$connection, 'INSERT INTO role_permissions (role_id, permission_id) SELECT 8, 10 WHERE NOT EXISTS (SELECT 1 FROM role_permissions WHERE role_id = 8 AND permission_id = 10)'), pg_last_error(self::$connection));
		$adminId = $this->insertReturningId("INSERT INTO users (name, rank) VALUES ('E6 Admin', 1) RETURNING user_id");
		$viewerId = $this->insertReturningId("INSERT INTO users (name, rank) VALUES ('E6 Viewer', 8) RETURNING user_id");

		$unauth = $this->runGetSalesMessagesEndpoint(0, $conversationId);
		$this->assertFalse($unauth['success'] ?? true);
		$this->assertArrayNotHasKey('operational_jobs', $unauth);

		$viewer = $this->runGetSalesMessagesEndpoint($viewerId, $conversationId);
		$this->assertFalse($viewer['success'] ?? true);
		$this->assertSame('Permission denied.', $viewer['message'] ?? null);
		$this->assertArrayNotHasKey('operational_jobs', $viewer);

		$admin = $this->runGetSalesMessagesEndpoint($adminId, $conversationId);
		$this->assertTrue(
			$admin['success'] ?? false,
			'Admin get_sales_messages failed: ' . json_encode($admin)
		);
		$this->assertCount(4, $admin['operational_jobs'] ?? []);
		$statuses = array_column($admin['operational_jobs'], 'status');
		sort($statuses);
		$this->assertSame(
			['COMPLETED', 'FAILED', 'PENDING', 'PROCESSING'],
			$statuses
		);
		$this->assertStringNotContainsString(
			'secret123',
			json_encode($admin)
		);
		$this->assertStringNotContainsString(
			'hunter2',
			json_encode($admin)
		);

		$messagesById = [];
		foreach ($admin['data'] as $message) {
			$messagesById[(int)$message['sales_message_id']] = $message;
		}
		$this->assertSame('SENDING', $messagesById[$sendingId]['status']);
		$this->assertTrue($messagesById[$postSendId]['post_send_pending']);
		$this->assertSame('SENT', $messagesById[$postSendId]['status']);
		$this->assertSame(
			'SEND_UNCERTAIN',
			$messagesById[$uncertainId]['status']
		);
		$this->assertNotNull(
			$messagesById[$uncertainId]['send_attempt_started_at']
		);

		foreach (
			[
				'operational',
				'job_pending',
				'job_processing',
				'job_completed',
				'next_retry',
				'started_at',
				'sending',
				'post_send_pending'
			] as $key
		) {
			$this->assertArrayHasKey(
				$key,
				$admin['translations'] ?? [],
				"Missing translation {$key}"
			);
			$this->assertNotSame(
				'',
				trim((string)$admin['translations'][$key])
			);
		}
	}

	private function runGetSalesMessagesEndpoint(
		int $userId,
		int $conversationId
	): array {
		$config = self::validateTestDatabaseConfig([
			'AI_SALES_PG_TESTS' => getenv('AI_SALES_PG_TESTS'),
			'AI_SALES_PG_HOST' => getenv('AI_SALES_PG_HOST'),
			'AI_SALES_PG_PORT' => getenv('AI_SALES_PG_PORT'),
			'AI_SALES_PG_DB' => getenv('AI_SALES_PG_DB'),
			'AI_SALES_PG_USER' => getenv('AI_SALES_PG_USER'),
			'AI_SALES_PG_PASSWORD' => getenv('AI_SALES_PG_PASSWORD'),
		]);
		$dsn = 'host=' . self::escapeConnectionValue($config['host']) . ' port=' . self::escapeConnectionValue($config['port']) . ' dbname=' . self::escapeConnectionValue($config['dbname']) . ' user=' . self::escapeConnectionValue($config['user']) . ' password=' . self::escapeConnectionValue($config['password']) . ' connect_timeout=5';
		$root = dirname(__DIR__, 3);
		$workerCode = str_replace(
			'__ROOT__',
			var_export($root, true),
			<<<'WORKER'
<?php
define('DISABLE_SESSION', true);
define('SKIP_SESSION', true);
$_ENV['DB_HOST_LOCAL'] = getenv('E6_DB_HOST');
$_ENV['DB_PORT_LOCAL'] = getenv('E6_DB_PORT');
$_ENV['DB_NAME_LOCAL'] = getenv('E6_DB_NAME');
$_ENV['DB_USER_LOCAL'] = getenv('E6_DB_USER');
$_ENV['DB_PASSWORD_LOCAL'] = getenv('E6_DB_PASSWORD');
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/api/get_sales_messages.php';
$_SERVER['HTTP_HOST'] = '127.0.0.1';
$userId = (int)getenv('E6_USER_ID');
$_SESSION = $userId > 0 ? ['sc_UserId' => $userId] : [];
$_GET = ['conversation_id' => getenv('E6_CONVERSATION'), 'lang' => 'en'];
$GLOBALS['sql'] = pg_connect(getenv('E6_DSN'), PGSQL_CONNECT_FORCE_NEW);
if (!$GLOBALS['sql']) { fwrite(STDERR, "Worker could not connect.\n"); exit(2); }
$db = pg_fetch_result(pg_query($GLOBALS['sql'], 'SELECT current_database()'), 0, 0);
if ($db !== 'allstockcontrol_test') { fwrite(STDERR, "Wrong database.\n"); exit(2); }
chdir(__ROOT__ . '/public/api');
require __ROOT__ . '/public/api/get_sales_messages.php';
WORKER
		);
		$worker = tempnam(sys_get_temp_dir(), 'e6endpoint-');
		$this->assertNotFalse($worker);
		$this->assertNotFalse(file_put_contents($worker, $workerCode));

		$envPath = $root . '/.env';
		$createdEnv = false;
		if (!is_file($envPath)) {
			$lines = [
				'DB_HOST_LOCAL=127.0.0.1',
				'DB_PORT_LOCAL=5432',
				'DB_NAME_LOCAL=allstockcontrol_test',
				'DB_USER_LOCAL=test',
				'DB_PASSWORD_LOCAL=test',
				'DB_HOST_PROD=127.0.0.1',
				'DB_PORT_PROD=5432',
				'DB_NAME_PROD=allstockcontrol_test',
				'DB_USER_PROD=test',
				'DB_PASSWORD_PROD=test',
			];
			$this->assertNotFalse(file_put_contents($envPath, implode("\n", $lines) . "\n"));
			$createdEnv = true;
		}

		$outFile = tempnam(sys_get_temp_dir(), 'e6epout-');
		$errFile = tempnam(sys_get_temp_dir(), 'e6eperr-');
		$this->assertNotFalse($outFile);
		$this->assertNotFalse($errFile);

		try {
			$env = array_merge(getenv() ?: [], [
				'APP_ENV' => 'local',
				'E6_DSN' => $dsn,
				'E6_DB_HOST' => $config['host'],
				'E6_DB_PORT' => $config['port'],
				'E6_DB_NAME' => $config['dbname'],
				'E6_DB_USER' => $config['user'],
				'E6_DB_PASSWORD' => $config['password'],
				'E6_USER_ID' => (string)$userId,
				'E6_CONVERSATION' => (string)$conversationId,
			]);
			$process = proc_open(
				[PHP_BINARY, $worker],
				[
					0 => ['file', '/dev/null', 'r'],
					1 => ['file', $outFile, 'w'],
					2 => ['file', $errFile, 'w'],
				],
				$pipes,
				null,
				$env
			);
			$this->assertIsResource($process, 'Could not spawn endpoint worker.');
			$exit = null;
			$deadline = microtime(true) + 15;
			while ($exit === null) {
				$status = proc_get_status($process);
				if (!$status['running']) {
					$exit = $status['exitcode'];
					break;
				}
				if (microtime(true) >= $deadline) {
					proc_terminate($process, 9);
					$this->fail('Endpoint worker did not finish within 15 seconds.');
				}
				usleep(50_000);
			}
			proc_close($process);
			$out = trim((string)file_get_contents($outFile));
			$err = trim((string)file_get_contents($errFile));
			$this->assertSame(0, $exit, 'Endpoint worker failed. stderr: ' . $err . ' stdout: ' . $out);
			$decoded = json_decode($out, true);
			$this->assertIsArray($decoded, 'Endpoint did not return JSON. stdout: ' . $out . ' stderr: ' . $err);
			return $decoded;
		} finally {
			@unlink($worker);
			@unlink($outFile);
			@unlink($errFile);
			if ($createdEnv) {
				@unlink($envPath);
			}
		}
	}

	public function testDraftJobProcessorNotificationsPostCommit(): void
	{
		$conversationId = $this->insertConversation();
		$sourceId = $this->insertInbound($conversationId);
		$jobs = new \App\AiSales\SalesAiDraftJobRepository();
		$jobs->enqueue($sourceId);

		$events = [];
		$notifier = $this->recordingNotifier(
			$events,
			static function ($other, array $payload) {
				$result = pg_query_params(
					$other,
					'SELECT status FROM ' .
					'sales_ai_draft_jobs WHERE ' .
					'source_inbound_message_id = $1',
					[$payload['message_id']]
				);
				return $result === false ||
					pg_num_rows($result) !== 1
					? null
					: pg_fetch_result($result, 0, 0);
			}
		);

		$service = $this->createMock(
			\App\AiSales\SalesMessageService::class
		);
		$service->expects($this->once())
			->method('generateAiDraft')
			->willReturn([
				'sales_message_id' => 900,
				'source_inbound_message_id' => $sourceId,
				'created' => true
			]);

		$processor = new \App\AiSales\SalesAiDraftJobProcessor(
			$jobs,
			new \App\AiSales\SalesMessageRepository(),
			$service,
			$notifier
		);

		$stats = $processor->process(10);
		$this->assertSame(1, $stats['completed']);
		$this->assertSame(
			'COMPLETED',
			$this->jobRow($sourceId)['status']
		);

		// PROCESSING then COMPLETED, each already
		// visible from an independent connection
		// when announced (post-commit), scoped to
		// this conversation, minimal payload.
		$this->assertCount(2, $events);
		$this->assertSame('PROCESSING', $events[0]['payload']['status']);
		$this->assertSame('PROCESSING', $events[0]['seen']);
		$this->assertSame('COMPLETED', $events[1]['payload']['status']);
		$this->assertSame('COMPLETED', $events[1]['seen']);
		foreach ($events as $event) {
			$this->assertSame(
				'ai_sales.operational_status',
				$event['payload']['type']
			);
			$this->assertSame(
				$conversationId,
				$event['payload']['conversation_id']
			);
			$this->assertSame(
				'draft_job',
				$event['payload']['kind']
			);
			$this->assertSame(
				$sourceId,
				$event['payload']['message_id']
			);
			$this->assertSame(
				[
					'type',
					'conversation_id',
					'kind',
					'status',
					'message_id'
				],
				array_keys($event['payload'])
			);
		}
	}

	public function testDraftJobRetryAndFailedNotifications(): void
	{
		// Automatic retry scheduled: PENDING.
		$conversationId = $this->insertConversation();
		$sourceId = $this->insertInbound($conversationId);
		$jobs = new \App\AiSales\SalesAiDraftJobRepository();
		$jobs->enqueue($sourceId);

		$events = [];
		$notifier = $this->recordingNotifier($events);
		$service = $this->createMock(
			\App\AiSales\SalesMessageService::class
		);
		$service->method('generateAiDraft')
			->willThrowException(
				new RuntimeException(
					'AI provider unavailable token=secret123'
				)
			);

		$processor = new \App\AiSales\SalesAiDraftJobProcessor(
			$jobs,
			new \App\AiSales\SalesMessageRepository(),
			$service,
			$notifier
		);
		$stats = $processor->process(10);
		$this->assertSame(1, $stats['failed']);

		$row = $this->jobRow($sourceId);
		$this->assertSame('PENDING', $row['status']);
		$this->assertSame('1', $row['attempts']);
		$this->assertNotNull($row['next_attempt_at']);
		$this->assertSame(
			['PROCESSING', 'PENDING'],
			array_map(
				static fn ($e) => $e['payload']['status'],
				$events
			)
		);
		$this->assertStringNotContainsString(
			'secret123',
			json_encode($events)
		);

		// Definitive failure: FAILED.
		$conversation2 = $this->insertConversation();
		$source2 = $this->insertInbound($conversation2);
		$jobs->enqueue($source2);
		$events2 = [];
		$service2 = $this->createMock(
			\App\AiSales\SalesMessageService::class
		);
		$service2->method('generateAiDraft')
			->willThrowException(
				new \App\AiSales\DraftGenerationDefinitiveException(
					'Invalid source inbound message.'
				)
			);
		$processor2 = new \App\AiSales\SalesAiDraftJobProcessor(
			$jobs,
			new \App\AiSales\SalesMessageRepository(),
			$service2,
			$this->recordingNotifier($events2)
		);
		$processor2->process(10);
		$this->assertSame(
			'FAILED',
			$this->jobRow($source2)['status']
		);
		$this->assertSame(
			['PROCESSING', 'FAILED'],
			array_map(
				static fn ($e) => $e['payload']['status'],
				$events2
			)
		);
		$this->assertSame(
			$conversation2,
			$events2[1]['payload']['conversation_id']
		);
	}

	public function testNotificationFailureDoesNotDuplicateGenerationOrSend(): void
	{
		$throwing = new \App\AiSales\SalesOperationalNotifier(
			static function (array $payload): void {
				throw new RuntimeException(
					'bridge down token=secret123'
				);
			}
		);

		// Generation completes exactly once even
		// though every notification fails.
		$conversationId = $this->insertConversation();
		$sourceId = $this->insertInbound($conversationId);
		$jobs = new \App\AiSales\SalesAiDraftJobRepository();
		$jobs->enqueue($sourceId);
		$service = $this->createMock(
			\App\AiSales\SalesMessageService::class
		);
		$service->expects($this->once())
			->method('generateAiDraft')
			->willReturn([
				'sales_message_id' => 901,
				'source_inbound_message_id' => $sourceId,
				'created' => true
			]);
		$processor = new \App\AiSales\SalesAiDraftJobProcessor(
			$jobs,
			new \App\AiSales\SalesMessageRepository(),
			$service,
			$throwing
		);
		$stats = $processor->process(10);
		$this->assertSame(1, $stats['completed']);
		$this->assertSame(
			'COMPLETED',
			$this->jobRow($sourceId)['status']
		);
		// Second cycle: nothing reclaimed or
		// regenerated.
		$stats = $processor->process(10);
		$this->assertSame(0, $stats['processed']);

		// Send completes exactly once (SMTP once)
		// even though SENDING / POST_SEND_PENDING /
		// SENT notifications all fail.
		$draftId = $this->insertApprovedDraft($conversationId);
		$smtp = $this->createMock(
			\App\AiSales\SalesEmailSender::class
		);
		$smtp->expects($this->once())
			->method('send')
			->willReturnCallback(
				static fn (
					$to,
					$subject,
					$body,
					$inReplyTo,
					$references,
					$messageId
				): array => [
					'provider_message_id' => $messageId
				]
			);
		$result = $this->operationalSendService(
			$conversationId,
			$smtp,
			$throwing
		)->sendMessage($draftId, $this->versionOf($draftId));
		$this->assertSame($draftId, $result['sales_message_id']);
		$row = pg_fetch_assoc(pg_query_params(
			self::$connection,
			'SELECT status, post_send_pending FROM ' .
			'sales_messages WHERE sales_message_id = $1',
			[$draftId]
		));
		$this->assertSame('SENT', $row['status']);
		$this->assertSame('f', $row['post_send_pending']);
	}

	public function testSendNotificationsPostCommitSequence(): void
	{
		$conversationId = $this->insertConversation();
		$draftId = $this->insertApprovedDraft($conversationId);

		$events = [];
		$notifier = $this->recordingNotifier(
			$events,
			static function ($other, array $payload) {
				$result = pg_query_params(
					$other,
					'SELECT status, post_send_pending ' .
					'FROM sales_messages WHERE ' .
					'sales_message_id = $1',
					[$payload['message_id']]
				);
				$row = $result === false
					? false
					: pg_fetch_assoc($result);
				return $row === false
					? null
					: $row['status'] . '/' .
						$row['post_send_pending'];
			}
		);

		$smtp = $this->createMock(
			\App\AiSales\SalesEmailSender::class
		);
		$smtp->expects($this->once())
			->method('send')
			->willReturnCallback(
				static fn (
					$to,
					$subject,
					$body,
					$inReplyTo,
					$references,
					$messageId
				): array => [
					'provider_message_id' => $messageId
				]
			);

		$this->operationalSendService(
			$conversationId,
			$smtp,
			$notifier
		)->sendMessage($draftId, $this->versionOf($draftId));

		$this->assertSame(
			['SENDING', 'POST_SEND_PENDING', 'SENT'],
			array_map(
				static fn ($e) => $e['payload']['status'],
				$events
			)
		);
		// Each state was already committed and
		// visible independently when announced.
		$this->assertSame('SENDING/f', $events[0]['seen']);
		$this->assertSame('SENT/t', $events[1]['seen']);
		$this->assertSame('SENT/f', $events[2]['seen']);
		foreach ($events as $event) {
			$this->assertSame('send', $event['payload']['kind']);
			$this->assertSame(
				$conversationId,
				$event['payload']['conversation_id']
			);
			$this->assertSame(
				$draftId,
				$event['payload']['message_id']
			);
		}
	}

	public function testRetryNotificationOnlyAfterCommitAndRollbackSilent(): void
	{
		$conversationId = $this->insertConversation();
		$sourceId = $this->insertInbound($conversationId);
		pg_query_params(self::$connection, "INSERT INTO sales_ai_draft_jobs (source_inbound_message_id, status, attempts) VALUES ($1, 'FAILED', 3)", [$sourceId]);

		$events = [];
		$notifier = $this->recordingNotifier(
			$events,
			static function ($other, array $payload) {
				$result = pg_query_params(
					$other,
					'SELECT status FROM ' .
					'sales_ai_draft_jobs WHERE ' .
					'source_inbound_message_id = $1',
					[$payload['message_id']]
				);
				return $result === false ||
					pg_num_rows($result) !== 1
					? null
					: pg_fetch_result($result, 0, 0);
			}
		);
		$jobs = new \App\AiSales\SalesAiDraftJobRepository($notifier);
		$auditBefore = (int)pg_fetch_result(pg_query_params(self::$connection, "SELECT COUNT(*) FROM activity_history WHERE related_table = 'sales_ai_draft_jobs' AND related_id = $1", [$sourceId]), 0, 0);

		// Rolled-back retry (audit insert fails after
		// the job update): no notification at all.
		$warnings = [];
		set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
			if (str_contains($message, 'activity_history')) {
				$warnings[] = $message;
				return true;
			}
			return false;
		});
		try {
			pg_query(self::$connection, 'ALTER TABLE activity_history RENAME TO activity_history_bak');
			try { $this->assertFalse($jobs->retryFailedWithAudit($sourceId, 1)); }
			finally { pg_query(self::$connection, 'ALTER TABLE activity_history_bak RENAME TO activity_history'); }
		} finally {
			restore_error_handler();
		}
		$this->assertCount(1, $warnings);
		$this->assertSame([], $events, 'Rolled-back retry must not notify.');
		$this->assertSame('FAILED', $this->jobRow($sourceId)['status']);
		$this->assertSame($auditBefore, (int)pg_fetch_result(pg_query_params(self::$connection, "SELECT COUNT(*) FROM activity_history WHERE related_table = 'sales_ai_draft_jobs' AND related_id = $1", [$sourceId]), 0, 0));

		// Committed retry: exactly one PENDING
		// notification, already visible independently.
		$this->assertTrue($jobs->retryFailedWithAudit($sourceId, 1));
		$this->assertCount(1, $events);
		$this->assertSame('PENDING', $events[0]['payload']['status']);
		$this->assertSame('PENDING', $events[0]['seen']);
		$this->assertSame($conversationId, $events[0]['payload']['conversation_id']);
		$this->assertSame($auditBefore + 1, (int)pg_fetch_result(pg_query_params(self::$connection, "SELECT COUNT(*) FROM activity_history WHERE related_table = 'sales_ai_draft_jobs' AND related_id = $1", [$sourceId]), 0, 0));

		// Notification failure does not undo or
		// duplicate the retry/audit.
		pg_query_params(self::$connection, "UPDATE sales_ai_draft_jobs SET status = 'FAILED', attempts = 3 WHERE source_inbound_message_id = $1", [$sourceId]);
		$throwingJobs = new \App\AiSales\SalesAiDraftJobRepository(
			new \App\AiSales\SalesOperationalNotifier(
				static function (array $payload): void {
					throw new RuntimeException('bridge down');
				}
			)
		);
		$this->assertTrue($throwingJobs->retryFailedWithAudit($sourceId, 1));
		$this->assertSame('PENDING', $this->jobRow($sourceId)['status']);
		$this->assertFalse($throwingJobs->retryFailedWithAudit($sourceId, 1));
		$this->assertSame($auditBefore + 2, (int)pg_fetch_result(pg_query_params(self::$connection, "SELECT COUNT(*) FROM activity_history WHERE related_table = 'sales_ai_draft_jobs' AND related_id = $1", [$sourceId]), 0, 0));
	}

	public function testResolveUncertainNotificationPostCommit(): void
	{
		pg_query(
			self::$connection,
			"INSERT INTO users (name) VALUES ('Admin')"
		);
		$conversationId = $this->insertConversation();
		$draftId = $this->insertUncertainDraft($conversationId);

		$events = [];
		$notifier = $this->recordingNotifier(
			$events,
			static function ($other, array $payload) {
				$result = pg_query_params(
					$other,
					'SELECT status FROM sales_messages ' .
					'WHERE sales_message_id = $1',
					[$payload['message_id']]
				);
				return $result === false ||
					pg_num_rows($result) !== 1
					? null
					: pg_fetch_result($result, 0, 0);
			}
		);

		$smtp = $this->createMock(
			\App\AiSales\SalesEmailSender::class
		);
		$smtp->expects($this->never())->method('send');

		$this->assertTrue(
			$this->operationalSendService(
				$conversationId,
				$smtp,
				$notifier
			)->resolveUncertainSend(
				$draftId,
				false,
				null,
				1,
				'Not found in provider Sent folder.'
			)
		);

		$this->assertCount(1, $events);
		$this->assertSame('APPROVED', $events[0]['payload']['status']);
		$this->assertSame('APPROVED', $events[0]['seen']);
		$this->assertSame('send', $events[0]['payload']['kind']);
		$this->assertSame(
			$conversationId,
			$events[0]['payload']['conversation_id']
		);

		// Incompatible state: no transition, no
		// notification.
		$this->assertFalse(
			$this->operationalSendService(
				$conversationId,
				$smtp,
				$notifier
			)->resolveUncertainSend(
				$draftId,
				false,
				null,
				1,
				'Second resolution attempt.'
			)
		);
		$this->assertCount(1, $events);
	}

	public function testRecoveredStatesNotifyOnce(): void
	{
		// Abandoned draft job recovered to PENDING.
		$conversationId = $this->insertConversation();
		$sourceId = $this->insertInbound($conversationId);
		$events = [];
		$jobs = new \App\AiSales\SalesAiDraftJobRepository(
			$this->recordingNotifier($events)
		);
		$jobs->enqueue($sourceId);
		$jobs->claimNext('abandoned-worker');
		pg_query_params(
			self::$connection,
			'UPDATE sales_ai_draft_jobs SET ' .
			'claimed_at = CURRENT_TIMESTAMP - ' .
			"INTERVAL '2 hours' WHERE " .
			'source_inbound_message_id = $1',
			[$sourceId]
		);
		$this->assertSame(1, $jobs->recoverAbandoned());
		$this->assertSame('PENDING', $this->jobRow($sourceId)['status']);
		$this->assertCount(1, $events);
		$this->assertSame('PENDING', $events[0]['payload']['status']);
		$this->assertSame(
			$conversationId,
			$events[0]['payload']['conversation_id']
		);
		// Second recovery: nothing to recover, no
		// duplicate notification.
		$this->assertSame(0, $jobs->recoverAbandoned());
		$this->assertCount(1, $events);

		// Interrupted send recovered to SEND_UNCERTAIN.
		$draftId = $this->insertApprovedDraft($conversationId);
		$sendEvents = [];
		$messages = new \App\AiSales\SalesMessageRepository(
			$this->recordingNotifier($sendEvents)
		);
		$this->assertTrue(
			$messages->claimForSend(
				$draftId,
				'e6-token',
				$this->versionOf($draftId),
				'<interrupted@example.com>'
			)
		);
		$messages->releaseSendLock($draftId);
		pg_query_params(
			self::$connection,
			'UPDATE sales_messages SET ' .
			'send_claimed_at = CURRENT_TIMESTAMP - ' .
			"INTERVAL '2 hours' WHERE " .
			'sales_message_id = $1',
			[$draftId]
		);
		$this->assertSame(1, $messages->recoverStaleSending());
		$this->assertCount(1, $sendEvents);
		$this->assertSame(
			'SEND_UNCERTAIN',
			$sendEvents[0]['payload']['status']
		);
		$this->assertSame(
			$conversationId,
			$sendEvents[0]['payload']['conversation_id']
		);
		$this->assertSame(0, $messages->recoverStaleSending());
		$this->assertCount(1, $sendEvents);
	}

	public function testNotifierSkipsInsideOpenTransaction(): void
	{
		$events = [];
		$notifier = $this->recordingNotifier($events);

		pg_query(self::$connection, 'BEGIN');
		try {
			$notifier->notifyOperationalStatus(
				1,
				'draft_job',
				'PENDING',
				1
			);
			$this->assertSame(
				[],
				$events,
				'Pre-commit notification must be skipped.'
			);
		} finally {
			pg_query(self::$connection, 'ROLLBACK');
		}

		$notifier->notifyOperationalStatus(
			1,
			'draft_job',
			'PENDING',
			1
		);
		$this->assertCount(1, $events);
	}

	public function testDiscardRetryRaceSerializedBothOrders(): void
	{
		$messages = new \App\AiSales\SalesMessageRepository();
		$jobs = new \App\AiSales\SalesAiDraftJobRepository();
		$make = function (): array {
			$conversationId = $this->insertConversation();
			$sourceId = $this->insertInbound($conversationId);
			$draftId = $this->insertApprovedDraft($conversationId, $sourceId);
			pg_query_params(self::$connection, "INSERT INTO sales_ai_draft_jobs (source_inbound_message_id, status, attempts) VALUES ($1, 'FAILED', 3)", [$sourceId]);
			return [$sourceId, $draftId];
		};
		$expectLockTimeout = function (callable $fn): void {
			$warnings = [];
			set_error_handler(static function (int $s, string $m) use (&$warnings): bool {
				if (str_contains($m, 'lock timeout') || str_contains($m, 'canceling statement')) { $warnings[] = $m; return true; }
				return false;
			});
			try {
				$fn();
				$this->fail('Concurrent discard/retry must block on the shared advisory lock.');
			} catch (\RuntimeException $e) {
				$this->assertStringContainsString('lock', $e->getMessage());
			} finally {
				restore_error_handler();
			}
			$this->assertNotSame([], $warnings, 'Expected a real PostgreSQL lock timeout.');
		};

		// Discard first (uncommitted): retry must wait, then reject.
		[$sourceId, $draftId] = $make();
		$version = $this->versionOf($draftId);
		$other = self::connect();
		try {
			pg_query($other, 'BEGIN');
			$GLOBALS['sql'] = $other;
			$this->assertTrue($messages->discardDraft($draftId, $version));
			$GLOBALS['sql'] = self::$connection;
			pg_query(self::$connection, "SET lock_timeout = '300ms'");
			$expectLockTimeout(static fn() => $jobs->retryFailed($sourceId));
			pg_query(self::$connection, 'ROLLBACK');
			pg_query(self::$connection, "SET lock_timeout = '0'");
			pg_query($other, 'COMMIT');
			$this->assertFalse($jobs->retryFailed($sourceId), 'Retry after discard must reject.');
			$this->assertSame('FAILED', pg_fetch_result(pg_query_params(self::$connection, 'SELECT status FROM sales_ai_draft_jobs WHERE source_inbound_message_id = $1', [$sourceId]), 0, 0));
		} finally {
			$GLOBALS['sql'] = self::$connection;
			@pg_query(self::$connection, 'ROLLBACK');
			@pg_query(self::$connection, "SET lock_timeout = '0'");
			@pg_query($other, 'ROLLBACK');
			pg_close($other);
		}

		// Retry first (uncommitted): discard must wait; after it
		// commits, discard stops the PENDING job instead of
		// leaving it runnable for a discarded draft.
		[$sourceId, $draftId] = $make();
		$version = $this->versionOf($draftId);
		$other = self::connect();
		try {
			pg_query($other, 'BEGIN');
			$GLOBALS['sql'] = $other;
			$this->assertTrue($jobs->retryFailed($sourceId));
			$GLOBALS['sql'] = self::$connection;
			pg_query(self::$connection, "SET lock_timeout = '300ms'");
			$expectLockTimeout(static fn() => $messages->discardDraft($draftId, $version));
			pg_query(self::$connection, 'ROLLBACK');
			pg_query(self::$connection, "SET lock_timeout = '0'");
			pg_query($other, 'COMMIT');
			$this->assertTrue($messages->discardDraft($draftId, $version));
			$row = pg_fetch_assoc(pg_query_params(self::$connection, 'SELECT status, last_error FROM sales_ai_draft_jobs WHERE source_inbound_message_id = $1', [$sourceId]));
			$this->assertSame('FAILED', $row['status'], 'Discard must not leave a PENDING job.');
			$this->assertSame('draft_discarded', $row['last_error']);
		} finally {
			$GLOBALS['sql'] = self::$connection;
			@pg_query(self::$connection, 'ROLLBACK');
			@pg_query(self::$connection, "SET lock_timeout = '0'");
			@pg_query($other, 'ROLLBACK');
			pg_close($other);
		}
	}

	public function testClosedSendLockReferenceIsPruned(): void
	{
		$conversationId = $this->insertConversation();
		// Explicit high ID: identity restart reuses small IDs
		// across tests and earlier tests may still hold the
		// advisory lock for a reused ID on another session.
		$draftId = 900001;
		pg_query_params(self::$connection, "INSERT INTO sales_messages (sales_message_id, conversation_id, direction, sender_type, message, status, approved) VALUES ($1, $2, 'OUTBOUND', 'AI', 'Draft body.', 'APPROVED', TRUE)", [$draftId, $conversationId]);
		$repository = new \App\AiSales\SalesMessageRepository();
		$repository->releaseSendLock($draftId);
		$other = self::connect();
		$GLOBALS['sql'] = $other;
		$this->assertTrue($repository->tryAcquireSendLock($draftId));
		pg_close($other);
		$GLOBALS['sql'] = self::$connection;
		// The closed session released the lock server-side;
		// the stale registry reference must not block forever.
		$acquired = false;
		for ($i = 0; $i < 40 && !$acquired; $i++) {
			$acquired = $repository->tryAcquireSendLock($draftId);
			if (!$acquired) {
				usleep(50000);
			}
		}
		$this->assertTrue($acquired, 'Closed-connection lock reference must be pruned.');
		$repository->releaseSendLock($draftId);
	}


	public function testDiscardedDraftStopsProcessingAndAbandonedRecovery(): void
	{
		$messages = new \App\AiSales\SalesMessageRepository();
		$jobs = new \App\AiSales\SalesAiDraftJobRepository();

		// Claim first, then discard: the PROCESSING job
		// must end FAILED/draft_discarded and the old
		// worker must not complete or fail it afterwards.
		$conversationId = $this->insertConversation();
		$sourceId = $this->insertInbound($conversationId);
		$draftId = $this->insertApprovedDraft(
			$conversationId,
			$sourceId
		);
		$jobs->enqueue($sourceId);
		$claimed = $jobs->claimNext('worker-a');
		$this->assertSame('PROCESSING', $claimed['status']);

		$this->assertTrue($messages->discardDraft(
			$draftId,
			$this->versionOf($draftId)
		));
		$row = $this->jobRow($sourceId);
		$this->assertSame('FAILED', $row['status']);
		$this->assertSame(
			'draft_discarded',
			$row['last_error']
		);
		$this->assertNull($row['claim_token']);
		$this->assertFalse(
			$jobs->markCompleted($sourceId, 'worker-a')
		);
		$this->assertNull($jobs->recordFailure(
			$sourceId,
			'worker-a',
			'late failure'
		));
		$this->assertNull($jobs->claimNext('worker-b'));

		// Abandoned PROCESSING with an already discarded
		// draft (e.g. discarded before this guard
		// existed): recovery must not resurrect it to
		// PENDING, consume an attempt, allow manual
		// retry, or let the processor generate.
		$sourceId = $this->insertInbound($conversationId);
		$draftId = $this->insertApprovedDraft(
			$conversationId,
			$sourceId
		);
		$jobs->enqueue($sourceId);
		$jobs->claimNext('abandoned-worker');
		pg_query_params(
			self::$connection,
			"UPDATE sales_messages SET status = 'DISCARDED' " .
			'WHERE sales_message_id = $1',
			[$draftId]
		);
		pg_query_params(
			self::$connection,
			'UPDATE sales_ai_draft_jobs SET ' .
			'claimed_at = CURRENT_TIMESTAMP - ' .
			"INTERVAL '2 hours' WHERE " .
			'source_inbound_message_id = $1',
			[$sourceId]
		);

		$this->assertSame(1, $jobs->recoverAbandoned());
		$row = $this->jobRow($sourceId);
		$this->assertSame(
			'FAILED',
			$row['status'],
			'Recovery must not resurrect a discarded draft.'
		);
		$this->assertSame(
			'draft_discarded',
			$row['last_error']
		);
		$this->assertSame('0', $row['attempts']);
		$this->assertFalse($jobs->retryFailed($sourceId));

		$service = $this->createMock(
			\App\AiSales\SalesMessageService::class
		);
		$service->expects($this->never())
			->method('generateAiDraft');
		$processor = new \App\AiSales\SalesAiDraftJobProcessor(
			$jobs,
			$messages,
			$service
		);
		$stats = $processor->process(10);
		$this->assertSame(0, $stats['processed']);
		$this->assertSame(
			'FAILED',
			$this->jobRow($sourceId)['status']
		);
	}

	public function testDiscoveryJobLifecycleIdempotencyIsolationAndClaimOwnership(): void
	{
		$userId = $this->insertReturningId(
			"INSERT INTO users (name) " .
			"VALUES ('Discovery Owner') RETURNING user_id"
		);
		$otherId = $this->insertReturningId(
			"INSERT INTO users (name) " .
			"VALUES ('Discovery Other') RETURNING user_id"
		);
		$repo = new \App\AiSales\SalesDiscoveryJobRepository();
		$payload = [
			'searches' => [[
				'country' => 'Mexico',
				'city' => 'Guadalajara',
				'industry' => 'Logistics',
				'limit' => 5,
			]],
			'suggestions' => [],
		];
		$job = $repo->enqueue($userId, 'request-key-1', $payload);
		$again = $repo->enqueue($userId, 'request-key-1', $payload);
		$this->assertTrue($job['created']);
		$this->assertFalse($again['created']);
		$this->assertSame(
			$job['sales_discovery_job_id'],
			$again['sales_discovery_job_id']
		);
		$this->assertNull(
			$repo->findForUser(
				$job['sales_discovery_job_id'],
				$otherId
			)
		);
		$claimed = $repo->claimNext('claim-token-a');
		$this->assertSame(
			$job['sales_discovery_job_id'],
			$claimed['sales_discovery_job_id']
		);
		$this->assertNull(
			$repo->claimNext('claim-token-b'),
			'Second worker must not claim same job.'
		);
		$this->assertFalse(
			$repo->markCompleted(
				$job['sales_discovery_job_id'],
				'wrong-token',
				[]
			)
		);
		$this->assertTrue(
			$repo->markCompleted(
				$job['sales_discovery_job_id'],
				'claim-token-a',
				[['name' => 'Acme']]
			)
		);
		$done = $repo->findForUser(
			$job['sales_discovery_job_id'],
			$userId
		);
		$this->assertSame('COMPLETED', $done['status']);
		$this->assertSame(
			'Acme',
			$done['result_payload']['companies'][0]['name']
		);
		$view =
			\App\AiSales\SalesDiscoveryJobRepository::publicView(
				$done
			);
		$this->assertArrayNotHasKey('claim_token', $view);
		$this->assertArrayNotHasKey('request_payload', $view);
	}

	public function testDiscoveryIdempotencyKeyRejectsDifferentPayload(): void
	{
		$userId = $this->insertReturningId(
			"INSERT INTO users (name) " .
			"VALUES ('Discovery Mismatch') RETURNING user_id"
		);
		$repo = new \App\AiSales\SalesDiscoveryJobRepository();
		$repo->enqueue(
			$userId,
			'request-key-mismatch',
			['searches' => [['country' => 'Mexico']]]
		);
		try {
			$repo->enqueue(
				$userId,
				'request-key-mismatch',
				['searches' => [['country' => 'Colombia']]]
			);
			$this->fail('Different payload must be rejected.');
		} catch (DomainException $error) {
			$this->assertSame(409, $error->getCode());
		}
		$count = pg_fetch_result(
			pg_query(
				self::$connection,
				'SELECT count(*) FROM sales_discovery_jobs'
			),
			0,
			0
		);
		$this->assertSame('1', $count);
	}

	public function testDiscoveryJobRetriesTerminalFailureAndAbandonedRecovery(): void
	{
		$userId = $this->insertReturningId(
			"INSERT INTO users (name) " .
			"VALUES ('Discovery Retry') RETURNING user_id"
		);
		$repo = new \App\AiSales\SalesDiscoveryJobRepository();
		$job = $repo->enqueue(
			$userId,
			'request-key-2',
			[
				'searches' => [['country' => 'Mexico']],
				'suggestions' => [],
			]
		);
		$repo->claimNext('token-1');
		$retry = $repo->recordFailure(
			$job['sales_discovery_job_id'],
			'token-1',
			'Bearer secret-token failed'
		);
		$this->assertSame('PENDING', $retry['status']);
		$this->assertSame(1, $retry['attempts']);
		$this->assertStringNotContainsString(
			'secret-token',
			(string)$retry['last_error']
		);
		pg_query_params(
			self::$connection,
			'UPDATE sales_discovery_jobs ' .
			'SET next_attempt_at = CURRENT_TIMESTAMP ' .
			'WHERE sales_discovery_job_id = $1',
			[$job['sales_discovery_job_id']]
		);
		$repo->claimNext('token-2');
		pg_query_params(
			self::$connection,
			'UPDATE sales_discovery_jobs SET claimed_at = ' .
			"CURRENT_TIMESTAMP - INTERVAL '2 hours' " .
			'WHERE sales_discovery_job_id = $1',
			[$job['sales_discovery_job_id']]
		);
		$this->assertSame(1, $repo->recoverAbandoned(900));
		$recovered = $repo->findForUser(
			$job['sales_discovery_job_id'],
			$userId
		);
		$this->assertSame('PENDING', $recovered['status']);
		$this->assertSame(2, $recovered['attempts']);
		$repo->claimNext('token-3');
		$failed = $repo->recordFailure(
			$job['sales_discovery_job_id'],
			'token-3',
			'provider failed'
		);
		$this->assertSame('FAILED', $failed['status']);
		$this->assertSame(3, $failed['attempts']);
	}

	public function testDiscoveryConcurrentClaimWithIndependentConnections(): void
	{
		$userId = $this->insertReturningId(
			"INSERT INTO users (name) " .
			"VALUES ('Discovery Concurrent') RETURNING user_id"
		);
		$repo = new \App\AiSales\SalesDiscoveryJobRepository();
		$job = $repo->enqueue(
			$userId,
			'request-key-concurrent',
			['searches' => [['country' => 'Mexico']]]
		);
		$first = self::connect();
		$second = self::connect();
		try {
			$firstPid = pg_fetch_result(
				pg_query($first, 'SELECT pg_backend_pid()'),
				0,
				0
			);
			$secondPid = pg_fetch_result(
				pg_query($second, 'SELECT pg_backend_pid()'),
				0,
				0
			);
			$this->assertNotSame($firstPid, $secondPid);
			// Hold the row lock in a real transaction on the
			// first connection; SKIP LOCKED on the second
			// independent connection must not claim it.
			pg_query($first, 'BEGIN');
			pg_query_params(
				$first,
				'SELECT sales_discovery_job_id ' .
				'FROM sales_discovery_jobs ' .
				'WHERE sales_discovery_job_id = $1 FOR UPDATE',
				[$job['sales_discovery_job_id']]
			);
			$secondRepo =
				new \App\AiSales\SalesDiscoveryJobRepository(
					$second
				);
			$this->assertNull(
				$secondRepo->claimNext('token-second'),
				'Locked job must be skipped, not claimed twice.'
			);
			pg_query($first, 'ROLLBACK');
			$claimed = $secondRepo->claimNext('token-second');
			$this->assertSame(
				$job['sales_discovery_job_id'],
				$claimed['sales_discovery_job_id']
			);
			$firstRepo =
				new \App\AiSales\SalesDiscoveryJobRepository(
					$first
				);
			$this->assertNull(
				$firstRepo->claimNext('token-first')
			);
		} finally {
			@pg_query($first, 'ROLLBACK');
			pg_close($first);
			pg_close($second);
		}
	}

	public function testDiscoveryProcessorPersistsResultsAndAuditsOnce(): void
	{
		$userId = $this->insertReturningId(
			"INSERT INTO users (name) " .
			"VALUES ('Discovery Processor') RETURNING user_id"
		);
		$repo = new \App\AiSales\SalesDiscoveryJobRepository();
		$repo->enqueue(
			$userId,
			'request-key-3',
			[
				'searches' => [['country' => 'Mexico']],
				'suggestions' => [],
			]
		);
		$client = new class extends AiSalesAgentClient {
			public function discoverCompanies(
				array $request,
				?int $timeout = null
			): array {
				return [['name' => 'Slow Co']];
			}
		};
		$audit = [];
		$processor =
			new \App\AiSales\SalesDiscoveryJobProcessor(
				$repo,
				$client,
				function (...$args) use (&$audit) {
					$audit[] = $args;
				}
			);
		$stats = $processor->process(5);
		$this->assertSame(1, $stats['completed']);
		// A second worker run finds no job and must not
		// write a second audit entry.
		$processor->process(5);
		$this->assertCount(1, $audit);
		$this->assertSame($userId, $audit[0][0]);
		$this->assertSame(
			'discover_sales_companies',
			$audit[0][1]
		);
		$this->assertStringContainsString(
			'Discovered 1',
			$audit[0][2]
		);
		$row = pg_fetch_assoc(pg_query(
			self::$connection,
			'SELECT status, result_payload ' .
			'FROM sales_discovery_jobs'
		));
		$this->assertSame('COMPLETED', $row['status']);
		$this->assertStringContainsString(
			'Slow Co',
			$row['result_payload']
		);
	}

	// ---- Asynchronous research-only re-run jobs ----

	private function seedResearchProspect(): array
	{
		$userId = $this->insertReturningId(
			"INSERT INTO users (name) " .
			"VALUES ('Research Owner') RETURNING user_id"
		);
		$otherId = $this->insertReturningId(
			"INSERT INTO users (name) " .
			"VALUES ('Research Other') RETURNING user_id"
		);
		$evidence = json_encode([
			'claims' => [
				[
					'field' => 'verified_name',
					'text' => 'Onelux, S.R.L.',
					'status' => 'verified',
					'source_indexes' => [0],
					'source_urls' => [
						'https://onelux.example.com/about',
					],
					'source_url' =>
						'https://onelux.example.com/about',
				],
			],
			'unknowns' => [],
			'evidence' => [
				[
					'index' => 0,
					'url' =>
						'https://onelux.example.com/about',
					'source_type' => 'official',
					'title' => 'About',
					'page_kind' => 'about',
					'retrieved' => true,
					'corroborated' => true,
					'field' => 'verified_name',
					'text' => 'Onelux, S.R.L.',
					'source_url' =>
						'https://onelux.example.com/about',
					'domain' => 'onelux.example.com',
				],
			],
			'identity_fields' => [
				[
					'field' => 'verified_name',
					'value' => 'Onelux, S.R.L.',
					'state' => 'verified',
					'strength' => 'official',
					'source_indexes' => [0],
					'source_urls' => [
						'https://onelux.example.com/about',
					],
				],
				[
					'field' => 'city',
					'value' => 'Santiago',
					'state' => 'verified',
					'strength' => 'manual',
					'source_indexes' => [],
					'source_urls' => [],
				],
			],
		]);
		$result = pg_query_params(
			self::$connection,
			'INSERT INTO sales_companies (' .
			'company_name, website, domain, country, ' .
			'country_code, city, industry, ' .
			'research_status, research_summary, ' .
			'verified_name, identity_source, ' .
			'manually_verified_fields, research_evidence, ' .
			'research_model, qualification_status, ' .
			'qualification_score, qualification_level, ' .
			'qualification_reason, contact_search_status, ' .
			'created_by) VALUES (' .
			"'Onelux', 'https://onelux.example.com', " .
			"'onelux.example.com', 'Dominican Republic', " .
			"'DO', 'Santiago', 'Lighting', 'COMPLETED', " .
			"'Previous verified summary.', " .
			"'Onelux, S.R.L.', 'MANUAL', " .
			"'[\"city\"]'::jsonb, $1::jsonb, 'research-model-1', " .
			"'COMPLETED', 88, 'HIGH', 'Strong fit.', " .
			"'COMPLETED', $2) " .
			'RETURNING sales_company_id',
			[$evidence, $userId]
		);
		$this->assertNotFalse(
			$result,
			pg_last_error(self::$connection)
		);
		$companyId = (int)pg_fetch_result($result, 0, 0);

		$contactId = $this->insertReturningId(
			'INSERT INTO sales_contacts (' .
			'sales_company_id, first_name, email, ' .
			'is_primary, created_by) VALUES (' .
			"{$companyId}, 'Ana', 'ana@onelux.example.com', " .
			"TRUE, {$userId}) " .
			'RETURNING sales_contact_id'
		);
		$leadId = $this->insertReturningId(
			'INSERT INTO sales_leads (' .
			'sales_company_id, primary_contact_id, stage, ' .
			"score, created_by) VALUES ({$companyId}, " .
			"{$contactId}, 'CONTACTED', 88, {$userId}) " .
			'RETURNING sales_lead_id'
		);
		$conversationId = $this->insertReturningId(
			'INSERT INTO sales_conversations (' .
			"sales_lead_id, channel, status) VALUES " .
			"({$leadId}, 'EMAIL', 'OPEN') " .
			'RETURNING conversation_id'
		);
		$this->insertReturningId(
			'INSERT INTO sales_messages (' .
			'conversation_id, direction, sender_type, ' .
			"message, status) VALUES ({$conversationId}, " .
			"'OUTBOUND', 'AI', 'Hello Ana.', 'SENT') " .
			'RETURNING sales_message_id'
		);

		return [
			'user_id' => $userId,
			'other_id' => $otherId,
			'company_id' => $companyId,
		];
	}

	private function fakeResearchClient(
		callable $handler
	): AiSalesAgentClient {
		return new class($handler) extends AiSalesAgentClient {
			public array $calls = [];

			public function __construct(
				private $handler
			) {
			}

			public function researchCompany(
				array $company,
				?int $timeout = null,
				?string $executionProfile = null
			): array {
				$this->calls[] = [
					$timeout,
					$executionProfile,
				];
				return ($this->handler)($company);
			}

			public function findCompanyContacts(
				array $company,
				?int $timeout = null,
				array $evidenceUrls = [],
				?string $executionProfile = null
			): array {
				throw new LogicException(
					'Research-only job must not search contacts.'
				);
			}
		};
	}

	private function researchProcessor(
		AiSalesAgentClient $client,
		?array &$audit = null
	): \App\AiSales\SalesResearchJobProcessor {
		$companies = new SalesCompanyRepository();
		return new \App\AiSales\SalesResearchJobProcessor(
			new \App\AiSales\SalesResearchJobRepository(),
			$companies,
			new \App\AiSales\SalesCompanyService(
				$companies
			),
			$client,
			function (...$args) use (&$audit) {
				$audit[] = $args;
			}
		);
	}

	private function researchCompanyRow(int $companyId): array
	{
		$result = pg_query_params(
			self::$connection,
			'SELECT * FROM sales_companies ' .
			'WHERE sales_company_id = $1',
			[$companyId]
		);
		$row = pg_fetch_assoc($result);
		$this->assertNotFalse($row);
		return $row;
	}

	private function downstreamCounts(): array
	{
		$counts = [];
		foreach (
			[
				'sales_contacts',
				'sales_leads',
				'sales_conversations',
				'sales_messages',
			] as $table
		) {
			$counts[$table] = (int)pg_fetch_result(
				pg_query(
					self::$connection,
					"SELECT count(*) FROM {$table}"
				),
				0,
				0
			);
		}
		return $counts;
	}

	public function testResearchJobIdempotencyIsolationAndActiveDedupe(): void
	{
		$seed = $this->seedResearchProspect();
		$repo =
			new \App\AiSales\SalesResearchJobRepository();

		$job = $repo->enqueue(
			$seed['user_id'],
			$seed['company_id'],
			'research-key-1'
		);
		$this->assertTrue($job['created']);
		$this->assertSame('PENDING', $job['status']);
		$this->assertSame(
			'async_research',
			$job['request_payload']['execution_profile']
		);
		$this->assertTrue(
			$job['request_payload']['research_only']
		);

		// Idempotent replay returns the same job.
		$again = $repo->enqueue(
			$seed['user_id'],
			$seed['company_id'],
			'research-key-1'
		);
		$this->assertFalse($again['created']);
		$this->assertSame(
			$job['sales_research_job_id'],
			$again['sales_research_job_id']
		);

		// Duplicate click with a fresh key returns the
		// active job instead of queueing a second run.
		$duplicate = $repo->enqueue(
			$seed['user_id'],
			$seed['company_id'],
			'research-key-2'
		);
		$this->assertFalse($duplicate['created']);
		$this->assertSame(
			$job['sales_research_job_id'],
			$duplicate['sales_research_job_id']
		);

		// Same key, different company: 409 mismatch.
		$otherCompanyId = $this->insertReturningId(
			"INSERT INTO sales_companies (company_name, " .
			"research_status) VALUES ('Other Co', " .
			"'COMPLETED') RETURNING sales_company_id"
		);
		try {
			$repo->enqueue(
				$seed['user_id'],
				$otherCompanyId,
				'research-key-1'
			);
			$this->fail('Payload mismatch must be rejected.');
		} catch (DomainException $error) {
			$this->assertSame(409, $error->getCode());
		}

		// Cross-account: the active job blocks another
		// user with a generic 409, and reads are invisible.
		try {
			$repo->enqueue(
				$seed['other_id'],
				$seed['company_id'],
				'research-key-other'
			);
			$this->fail('Active job must block other users.');
		} catch (DomainException $error) {
			$this->assertSame(409, $error->getCode());
			$this->assertStringNotContainsString(
				(string)$job['sales_research_job_id'],
				$error->getMessage()
			);
		}
		$this->assertNull(
			$repo->findForUser(
				$job['sales_research_job_id'],
				$seed['other_id']
			)
		);
		$this->assertNull(
			$repo->findLatestForUserCompany(
				$seed['other_id'],
				$seed['company_id']
			)
		);
		$this->assertSame(
			$job['sales_research_job_id'],
			$repo->findLatestForUserCompany(
				$seed['user_id'],
				$seed['company_id']
			)['sales_research_job_id']
		);

		$count = (int)pg_fetch_result(
			pg_query(
				self::$connection,
				'SELECT count(*) FROM sales_research_jobs'
			),
			0,
			0
		);
		$this->assertSame(1, $count);
	}

	public function testResearchProcessorInsufficientPreservesEverything(): void
	{
		$seed = $this->seedResearchProspect();
		$before = $this->downstreamCounts();
		$repo =
			new \App\AiSales\SalesResearchJobRepository();
		$job = $repo->enqueue(
			$seed['user_id'],
			$seed['company_id'],
			'research-insufficient-1'
		);

		$client = $this->fakeResearchClient(
			fn(array $company) => [
				'outcome' => 'INSUFFICIENT_EVIDENCE',
				'summary' => null,
				'claims' => [],
				'unknowns' => ['Legal identity'],
				'evidence' => [],
				'sources' => [],
				'model' => 'research-model-2',
				'diagnostics' => [
					'execution_profile' =>
						'async_research',
					'total_budget_seconds' => 90.0,
					'retrieved_count' => 9,
					'accepted_evidence_count' => 0,
					'rejected_count' => 9,
					'events' => [
						[
							'stage' =>
								'evidence_validation',
							'status' => 'rejected',
							'code' =>
								'no_accepted_evidence',
							'count' => 9,
						],
					],
				],
			]
		);
		$audit = [];
		$stats = $this->researchProcessor(
			$client,
			$audit
		)->process(5);

		$this->assertSame(
			[[100, 'async_research']],
			$client->calls,
			'Worker timeout is 100s with async profile.'
		);
		$this->assertSame(1, $stats['completed']);
		$this->assertSame(
			1,
			$stats['insufficient_evidence']
		);
		$this->assertSame(0, $stats['failed']);
		$this->assertCount(1, $audit);

		$done = $repo->findForUser(
			$job['sales_research_job_id'],
			$seed['user_id']
		);
		$this->assertSame('COMPLETED', $done['status']);
		$this->assertSame(
			'INSUFFICIENT_EVIDENCE',
			$done['outcome']
		);
		$this->assertSame(
			9,
			$done['diagnostics']['retrieved_count']
		);
		$this->assertContains(
			'no_accepted_evidence',
			array_column(
				$done['diagnostics']['reasons'],
				'code'
			)
		);
		$this->assertNull($done['claim_token']);

		$company = $this->researchCompanyRow(
			$seed['company_id']
		);
		$this->assertSame(
			'INSUFFICIENT_EVIDENCE',
			$company['research_status']
		);
		// Historical/manual/scores preserved.
		$this->assertSame(
			'Previous verified summary.',
			$company['research_summary']
		);
		$this->assertSame(
			'Onelux, S.R.L.',
			$company['verified_name']
		);
		$this->assertSame('Santiago', $company['city']);
		$this->assertSame(
			'88',
			(string)$company['qualification_score']
		);
		$this->assertSame(
			'HIGH',
			$company['qualification_level']
		);
		$this->assertNull(
			$company['research_claim_token']
		);
		$evidence = json_decode(
			$company['research_evidence'],
			true
		);
		$this->assertSame(
			'Onelux, S.R.L.',
			$evidence['claims'][0]['text'],
			'Previous verified evidence stays on top.'
		);
		$this->assertSame(
			['Legal identity'],
			$evidence['latest_attempt']['unknowns']
		);
		$this->assertSame(
			9,
			$evidence['latest_attempt']['diagnostics']
				['retrieved_count']
		);
		$this->assertSame(
			$before,
			$this->downstreamCounts(),
			'No downstream records created or removed.'
		);

		// A second worker run is a no-op (no duplicate
		// audit, no re-research).
		$this->researchProcessor($client, $audit)
			->process(5);
		$this->assertCount(1, $audit);
		$this->assertCount(1, $client->calls);
	}

	public function testResearchProcessorCompletedPreservesManualFields(): void
	{
		$seed = $this->seedResearchProspect();
		$before = $this->downstreamCounts();
		$repo =
			new \App\AiSales\SalesResearchJobRepository();
		$repo->enqueue(
			$seed['user_id'],
			$seed['company_id'],
			'research-completed-1'
		);

		$client = $this->fakeResearchClient(
			fn(array $company) => [
				'outcome' => 'COMPLETED',
				'summary' => 'Fresh verified summary.',
				'verified_name' => 'Onelux, S.R.L.',
				'country' => 'Dominican Republic',
				'country_code' => 'DO',
				// Manual city must win over this.
				'city' => 'Santo Domingo',
				'industry' => 'Lighting',
				'claims' => [],
				'unknowns' => [],
				'evidence' => [],
				'sources' => [
					'https://onelux.example.com/about',
				],
				'model' => 'research-model-2',
				'diagnostics' => [
					'execution_profile' =>
						'async_research',
					'retrieved_count' => 4,
					'accepted_evidence_count' => 3,
				],
			]
		);
		$stats = $this->researchProcessor($client)
			->process(5);
		$this->assertSame(1, $stats['completed']);
		$this->assertSame(
			0,
			$stats['insufficient_evidence']
		);

		$company = $this->researchCompanyRow(
			$seed['company_id']
		);
		$this->assertSame(
			'COMPLETED',
			$company['research_status']
		);
		$this->assertSame(
			'Fresh verified summary.',
			$company['research_summary']
		);
		$this->assertSame(
			'Santiago',
			$company['city'],
			'Manually verified city is never overwritten.'
		);
		$this->assertSame(
			'88',
			(string)$company['qualification_score'],
			'Scores are not recomputed by a re-run.'
		);
		$evidence = json_decode(
			$company['research_evidence'],
			true
		);
		$this->assertSame(
			4,
			$evidence['diagnostics']['retrieved_count']
		);
		$this->assertSame(
			$before,
			$this->downstreamCounts()
		);
	}

	public function testResearchJobRetriesRestoreStatusThenFailTerminally(): void
	{
		$seed = $this->seedResearchProspect();
		$repo =
			new \App\AiSales\SalesResearchJobRepository();
		$job = $repo->enqueue(
			$seed['user_id'],
			$seed['company_id'],
			'research-timeout-1'
		);
		$client = $this->fakeResearchClient(
			function (array $company) {
				throw new \App\AiSales\AiSalesAgentTimeoutException(
					'timed out after 100s'
				);
			}
		);
		$processor = $this->researchProcessor($client);

		$stats = $processor->process(5);
		$this->assertSame(1, $stats['retried']);
		$row = $repo->findForUser(
			$job['sales_research_job_id'],
			$seed['user_id']
		);
		$this->assertSame('PENDING', $row['status']);
		$this->assertSame(1, $row['attempts']);
		$this->assertSame(
			'research_timeout',
			$row['diagnostics']['reasons'][0]['code']
		);
		$company = $this->researchCompanyRow(
			$seed['company_id']
		);
		$this->assertSame(
			'COMPLETED',
			$company['research_status'],
			'Pre-run status restored between attempts.'
		);
		$this->assertSame(
			'Previous verified summary.',
			$company['research_summary']
		);
		$this->assertNull(
			$company['research_claim_token']
		);

		// Backoff gate: not due yet, worker finds nothing.
		$stats = $processor->process(5);
		$this->assertSame(0, $stats['claimed']);

		for ($attempt = 2; $attempt <= 3; $attempt++) {
			pg_query_params(
				self::$connection,
				'UPDATE sales_research_jobs SET ' .
				'next_attempt_at = CURRENT_TIMESTAMP ' .
				'WHERE sales_research_job_id = $1',
				[$job['sales_research_job_id']]
			);
			$processor->process(5);
		}
		$row = $repo->findForUser(
			$job['sales_research_job_id'],
			$seed['user_id']
		);
		$this->assertSame('FAILED', $row['status']);
		$this->assertSame(3, $row['attempts']);
		$this->assertNull($row['outcome']);
		$view =
			\App\AiSales\SalesResearchJobRepository::publicView(
				$row
			);
		$this->assertStringContainsString(
			'timed out',
			$view['error']
		);
		$company = $this->researchCompanyRow(
			$seed['company_id']
		);
		$this->assertSame(
			'COMPLETED',
			$company['research_status'],
			'Terminal failure keeps previous outcome visible.'
		);
	}

	public function testResearchJobBusyCompanyDefersWithoutAttempt(): void
	{
		$seed = $this->seedResearchProspect();
		pg_query_params(
			self::$connection,
			'UPDATE sales_companies SET ' .
			"qualification_status = 'QUALIFYING', " .
			'updated_at = CURRENT_TIMESTAMP ' .
			'WHERE sales_company_id = $1',
			[$seed['company_id']]
		);
		$repo =
			new \App\AiSales\SalesResearchJobRepository();
		$job = $repo->enqueue(
			$seed['user_id'],
			$seed['company_id'],
			'research-busy-1'
		);
		$client = $this->fakeResearchClient(
			fn(array $company) => [
				'outcome' => 'COMPLETED',
				'summary' => 'Summary.',
				'claims' => [],
				'unknowns' => [],
				'evidence' => [],
				'sources' => [],
			]
		);
		$processor = $this->researchProcessor($client);

		$stats = $processor->process(5);
		$this->assertSame(1, $stats['deferred']);
		$this->assertCount(0, $client->calls);
		$row = $repo->findForUser(
			$job['sales_research_job_id'],
			$seed['user_id']
		);
		$this->assertSame('PENDING', $row['status']);
		$this->assertSame(
			0,
			$row['attempts'],
			'Busy deferral consumes no attempt.'
		);
		$this->assertSame(
			'company_busy',
			$row['diagnostics']['reasons'][0]['code']
		);

		pg_query_params(
			self::$connection,
			'UPDATE sales_companies SET ' .
			"qualification_status = 'COMPLETED' " .
			'WHERE sales_company_id = $1',
			[$seed['company_id']]
		);
		pg_query_params(
			self::$connection,
			'UPDATE sales_research_jobs SET ' .
			'next_attempt_at = CURRENT_TIMESTAMP ' .
			'WHERE sales_research_job_id = $1',
			[$job['sales_research_job_id']]
		);
		$stats = $processor->process(5);
		$this->assertSame(1, $stats['completed']);
	}

	public function testResearchJobStaleRecoveryAndFencing(): void
	{
		$seed = $this->seedResearchProspect();
		$repo =
			new \App\AiSales\SalesResearchJobRepository();
		$job = $repo->enqueue(
			$seed['user_id'],
			$seed['company_id'],
			'research-stale-1'
		);
		$jobId = $job['sales_research_job_id'];

		$claimed = $repo->claimNext('token-a');
		$this->assertSame(
			$jobId,
			$claimed['sales_research_job_id']
		);
		$this->assertNull(
			$repo->claimNext('token-b'),
			'Second worker must not claim the same job.'
		);
		$company = $repo->claimCompany($jobId, 'token-a');
		$this->assertNotNull($company);
		$this->assertSame(
			'COMPLETED',
			$company['previous_research_status']
		);
		$row = $this->researchCompanyRow(
			$seed['company_id']
		);
		$this->assertSame(
			'RESEARCHING',
			$row['research_status']
		);
		$this->assertSame(
			'token-a',
			$row['research_claim_token']
		);

		// Simulate a crashed worker: claim and company
		// both look abandoned.
		pg_query_params(
			self::$connection,
			'UPDATE sales_research_jobs SET claimed_at = ' .
			"CURRENT_TIMESTAMP - INTERVAL '2 hours' " .
			'WHERE sales_research_job_id = $1',
			[$jobId]
		);
		pg_query_params(
			self::$connection,
			'UPDATE sales_companies SET updated_at = ' .
			"CURRENT_TIMESTAMP - INTERVAL '2 hours' " .
			'WHERE sales_company_id = $1',
			[$seed['company_id']]
		);
		$this->assertSame(1, $repo->recoverAbandoned());
		$recovered = $repo->findForUser(
			$jobId,
			$seed['user_id']
		);
		$this->assertSame('PENDING', $recovered['status']);
		$this->assertSame(1, $recovered['attempts']);
		$this->assertSame(
			'worker_interrupted',
			$recovered['diagnostics']['reasons'][0]['code']
		);
		$row = $this->researchCompanyRow(
			$seed['company_id']
		);
		$this->assertSame(
			'COMPLETED',
			$row['research_status'],
			'Recovery restores the pre-run status.'
		);
		$this->assertNull($row['research_claim_token']);

		// The crashed worker is fenced out of every
		// transition.
		$persisted = false;
		$this->assertFalse(
			$repo->finalize(
				$jobId,
				'token-a',
				'COMPLETED',
				null,
				function () use (&$persisted) {
					$persisted = true;
				}
			)
		);
		$this->assertFalse($persisted);
		$this->assertNull(
			$repo->recordFailure(
				$jobId,
				'token-a',
				'late failure'
			)
		);
		$this->assertNull(
			$repo->claimCompany($jobId, 'token-a')
		);

		// A new worker claims and finalizes; the old
		// token stays fenced afterwards.
		$repo->claimNext('token-b');
		$this->assertNotNull(
			$repo->claimCompany($jobId, 'token-b')
		);
		$this->assertTrue(
			$repo->finalize(
				$jobId,
				'token-b',
				'INSUFFICIENT_EVIDENCE',
				\App\AiSales\SalesResearchDiagnostics::forReason(
					'insufficient_evidence'
				),
				function (array $locked) use ($seed) {
					$companies =
						new SalesCompanyRepository();
					(new \App\AiSales\SalesCompanyService(
						$companies
					))->completeResearch(
						$seed['company_id'],
						$locked,
						[
							'outcome' =>
								'INSUFFICIENT_EVIDENCE',
							'summary' => null,
							'claims' => [],
							'unknowns' => ['Identity'],
							'evidence' => [],
							'sources' => [],
						]
					);
				}
			)
		);
		$done = $repo->findForUser(
			$jobId,
			$seed['user_id']
		);
		$this->assertSame('COMPLETED', $done['status']);
		$this->assertSame(
			'INSUFFICIENT_EVIDENCE',
			$done['outcome']
		);
		$this->assertFalse(
			$repo->finalize(
				$jobId,
				'token-a',
				'COMPLETED',
				null,
				function () use (&$persisted) {
					$persisted = true;
				}
			)
		);
		$this->assertFalse($persisted);
	}

	public function testResearchConcurrentClaimIndependentConnections(): void
	{
		$seed = $this->seedResearchProspect();
		$repo =
			new \App\AiSales\SalesResearchJobRepository();
		$job = $repo->enqueue(
			$seed['user_id'],
			$seed['company_id'],
			'research-concurrent-1'
		);
		$first = self::connect();
		$second = self::connect();
		try {
			$firstPid = pg_fetch_result(
				pg_query($first, 'SELECT pg_backend_pid()'),
				0,
				0
			);
			$secondPid = pg_fetch_result(
				pg_query($second, 'SELECT pg_backend_pid()'),
				0,
				0
			);
			$this->assertNotSame($firstPid, $secondPid);
			pg_query($first, 'BEGIN');
			pg_query_params(
				$first,
				'SELECT sales_research_job_id ' .
				'FROM sales_research_jobs ' .
				'WHERE sales_research_job_id = $1 ' .
				'FOR UPDATE',
				[$job['sales_research_job_id']]
			);
			$secondRepo =
				new \App\AiSales\SalesResearchJobRepository(
					$second
				);
			$this->assertNull(
				$secondRepo->claimNext('token-second'),
				'Locked job must be skipped, not claimed twice.'
			);
			pg_query($first, 'ROLLBACK');
			$claimed =
				$secondRepo->claimNext('token-second');
			$this->assertSame(
				$job['sales_research_job_id'],
				$claimed['sales_research_job_id']
			);
			$firstRepo =
				new \App\AiSales\SalesResearchJobRepository(
					$first
				);
			$this->assertNull(
				$firstRepo->claimNext('token-first')
			);
		} finally {
			@pg_query($first, 'ROLLBACK');
			pg_close($first);
			pg_close($second);
		}
	}

	public function testResearchDefinitiveFailureKeepsDiagnostics(): void
	{
		$seed = $this->seedResearchProspect();
		$repo =
			new \App\AiSales\SalesResearchJobRepository();
		$job = $repo->enqueue(
			$seed['user_id'],
			$seed['company_id'],
			'research-definitive-1'
		);
		$client = $this->fakeResearchClient(
			function (array $company) {
				throw new \App\AiSales\AiSalesAgentRequestException(
					'AI Sales Agent returned HTTP 422.',
					422,
					[
						'reasons' => [
							[
								'code' =>
									'invalid_company',
								'message' =>
									'Company data invalid.',
							],
						],
					]
				);
			}
		);
		$stats = $this->researchProcessor($client)
			->process(5);
		$this->assertSame(1, $stats['failed']);
		$row = $repo->findForUser(
			$job['sales_research_job_id'],
			$seed['user_id']
		);
		$this->assertSame('FAILED', $row['status']);
		$this->assertSame(1, $row['attempts']);
		$this->assertSame(
			422,
			$row['diagnostics']['http_status']
		);
		$this->assertContains(
			'invalid_company',
			array_column(
				$row['diagnostics']['reasons'],
				'code'
			)
		);
		$company = $this->researchCompanyRow(
			$seed['company_id']
		);
		$this->assertSame(
			'COMPLETED',
			$company['research_status']
		);
	}

	public function testMigration004UpgradesAndConvergesWithDump(): void
	{
		$migration = file_get_contents(
			dirname(__DIR__, 3) .
			'/.conf/postgresql/migrations/' .
			'004_ai_sales_research_jobs.sql'
		);
		$this->assertNotFalse($migration);

		try {
			// Simulate a pre-004 database.
			$this->assertNotFalse(pg_query(
				self::$connection,
				'DROP TABLE IF EXISTS ' .
				'sales_research_jobs CASCADE'
			));
			$this->assertNotFalse(pg_query(
				self::$connection,
				'ALTER TABLE sales_companies ' .
				'DROP COLUMN IF EXISTS ' .
				'research_claim_token'
			));

			$this->assertNotFalse(
				pg_query(self::$connection, $migration),
				pg_last_error(self::$connection)
			);
			// Idempotent re-run.
			$this->assertNotFalse(
				pg_query(self::$connection, $migration),
				pg_last_error(self::$connection)
			);

			$exists = pg_query(
				self::$connection,
				"SELECT to_regclass(" .
				"'public.sales_research_jobs') IS NOT NULL"
			);
			$this->assertSame(
				't',
				pg_fetch_result($exists, 0, 0)
			);
			$column = pg_query(
				self::$connection,
				'SELECT data_type, character_maximum_length ' .
				'FROM information_schema.columns WHERE ' .
				"table_name = 'sales_companies' AND " .
				"column_name = 'research_claim_token'"
			);
			$columnRow = pg_fetch_assoc($column);
			$this->assertSame(
				'character varying',
				$columnRow['data_type']
			);
			$this->assertSame(
				'64',
				(string)$columnRow[
					'character_maximum_length'
				]
			);
			$index = pg_query(
				self::$connection,
				'SELECT indexname FROM pg_indexes WHERE ' .
				"indexname = " .
				"'uq_sales_research_jobs_active_company'"
			);
			$this->assertSame(1, pg_num_rows($index));

			// Invariants: outcome only on COMPLETED,
			// claim_token only while PROCESSING.
			$userId = $this->insertReturningId(
				"INSERT INTO users (name) VALUES " .
				"('Migration 004') RETURNING user_id"
			);
			$companyId = $this->insertReturningId(
				'INSERT INTO sales_companies ' .
				"(company_name) VALUES ('Migration Co') " .
				'RETURNING sales_company_id'
			);
			$badOutcome = @pg_query_params(
				self::$connection,
				'INSERT INTO sales_research_jobs (' .
				'user_id, sales_company_id, request_key, ' .
				'request_payload, status, outcome) ' .
				"VALUES ($1, $2, 'bad-outcome-1', " .
				"'{}'::jsonb, 'PENDING', 'COMPLETED')",
				[$userId, $companyId]
			);
			$this->assertFalse($badOutcome);
			$badClaim = @pg_query_params(
				self::$connection,
				'INSERT INTO sales_research_jobs (' .
				'user_id, sales_company_id, request_key, ' .
				'request_payload, status, claim_token) ' .
				"VALUES ($1, $2, 'bad-claim-1', " .
				"'{}'::jsonb, 'PENDING', 'token')",
				[$userId, $companyId]
			);
			$this->assertFalse($badClaim);
		} finally {
			// Restore the dump schema for remaining tests.
			$dump = file_get_contents(
				dirname(__DIR__, 3) .
				'/.conf/postgresql/postgresql-dump.sql'
			);
			if ($dump !== false) {
				pg_query(self::$connection, $dump);
			}
		}
	}


	public function testQualificationConcurrentTwoProcessesRealPostgres(): void
	{
		$config = self::validateTestDatabaseConfig([
			'AI_SALES_PG_TESTS' => getenv('AI_SALES_PG_TESTS'),
			'AI_SALES_PG_HOST' => getenv('AI_SALES_PG_HOST'),
			'AI_SALES_PG_PORT' => getenv('AI_SALES_PG_PORT'),
			'AI_SALES_PG_DB' => getenv('AI_SALES_PG_DB'),
			'AI_SALES_PG_USER' => getenv('AI_SALES_PG_USER'),
			'AI_SALES_PG_PASSWORD' => getenv('AI_SALES_PG_PASSWORD'),
		]);
		$dsn = 'host=' . self::escapeConnectionValue($config['host'])
			. ' port=' . self::escapeConnectionValue($config['port'])
			. ' dbname=' . self::escapeConnectionValue($config['dbname'])
			. ' user=' . self::escapeConnectionValue($config['user'])
			. ' password=' . self::escapeConnectionValue($config['password'])
			. ' connect_timeout=5';
		$userId = $this->insertReturningId(
			"INSERT INTO users (name) VALUES ('Qualifier') RETURNING user_id"
		);
		$evidence = json_encode([
			'identity_fields' => [[
				'field' => 'business_activity',
				'value' => 'Distribuidora mayorista de repuestos con inventario propio y almacén central, amplio catálogo',
				'state' => 'verified', 'strength' => 'official',
				'source_urls' => ['https://qual.example.com/'],
				'source_indexes' => [0],
			]],
			'claims' => [],
			'evidence' => [[
				'url' => 'https://qual.example.com/',
				'source_type' => 'official_website',
			]],
		]);
		$insert = pg_query_params(
			self::$connection,
			"INSERT INTO sales_companies (company_name, website, "
			. "industry, business_activity, description, "
			. "research_status, research_summary, "
			. "research_inventory_context, research_evidence, "
			. "researched_at) VALUES ('Qual Co', "
			. "'https://qual.example.com', 'Automotive Parts Wholesale', "
			. "'distribution of auto parts', 'Desc', 'COMPLETED', "
			. "'Summary', 'Context', $1::jsonb, CURRENT_TIMESTAMP) "
			. "RETURNING sales_company_id",
			[$evidence]
		);
		$this->assertNotFalse($insert, pg_last_error(self::$connection));
		$companyId = (int)pg_fetch_result($insert, 0, 0);
		$provenance = json_encode([
			'email' => ['status' => 'OFFICIAL_PUBLISHED', 'source_url' => 'https://qual.example.com/contacto'],
			'phone' => ['status' => 'OFFICIAL_PUBLISHED', 'source_url' => 'https://qual.example.com/contacto'],
		]);
		$contact = pg_query_params(
			self::$connection,
			"INSERT INTO sales_contacts (sales_company_id, first_name, "
			. "last_name, email, phone, is_primary, verification_status, "
			. "source_type, source_url, channel_provenance) VALUES "
			. "($1, 'Ana', 'Pérez', 'ventas@qual.example.com', "
			. "'+18095550100', TRUE, 'OFFICIAL_PUBLISHED', 'OFFICIAL', "
			. "'https://qual.example.com/contacto', $2::jsonb)",
			[$companyId, $provenance]
		);
		$this->assertNotFalse($contact, pg_last_error(self::$connection));

		$root = dirname(__DIR__, 3);
		$workerCode = str_replace('__ROOT__', var_export($root, true), <<<'WORKER'
<?php
require __ROOT__ . '/vendor/autoload.php';
require __ROOT__ . '/public/logic/global_arrays.php';
require __ROOT__ . '/public/inc/functions.php';
$GLOBALS['sql'] = pg_connect(getenv('QUAL_DSN'), PGSQL_CONNECT_FORCE_NEW);
if (!$GLOBALS['sql']) { fwrite(STDERR, "connect failed\n"); exit(2); }
$db = pg_fetch_result(pg_query($GLOBALS['sql'], 'SELECT current_database()'), 0, 0);
if ($db !== 'allstockcontrol_test') { fwrite(STDERR, "wrong db\n"); exit(2); }
pg_query($GLOBALS['sql'], "SET statement_timeout = '30s'");
pg_query($GLOBALS['sql'], "SET lock_timeout = '25s'");
file_put_contents(getenv('QUAL_PID_FILE'), (string)pg_fetch_result(pg_query($GLOBALS['sql'], 'SELECT pg_backend_pid()'), 0, 0));
try {
	$service = new App\AiSales\SalesQualificationService(
		new App\AiSales\SalesCompanyRepository(),
		new App\AiSales\SalesContactRepository()
	);
	$result = $service->qualify((int)getenv('QUAL_COMPANY'), (int)getenv('QUAL_USER'));
	echo json_encode([
		'score' => $result['score'], 'level' => $result['level'],
		'business_fit' => $result['business_fit'],
		'history_id' => $result['history_id'],
	]);
} catch (Throwable $e) {
	fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n");
	exit(3);
}
WORKER
		);
		$worker = tempnam(sys_get_temp_dir(), 'qualworker-');
		$this->assertNotFalse($worker);
		$this->assertNotFalse(file_put_contents($worker, $workerCode));
		$holder = self::connect();
		$processes = [];
		try {
			// Barrier: history insert pauses first worker
			// inside its transaction holding advisory 6957;
			// second worker then genuinely waits on 6957.
			$this->assertNotFalse(pg_query($holder, 'BEGIN'));
			$this->assertNotFalse(pg_query(
				$holder,
				'LOCK TABLE sales_qualification_history IN SHARE ROW EXCLUSIVE MODE'
			));
			$spawn = function (string $mode) use ($worker, $dsn, $companyId, $userId, &$processes): void {
				$out = tempnam(sys_get_temp_dir(), 'qualout-');
				$err = tempnam(sys_get_temp_dir(), 'qualerr-');
				$this->assertNotFalse($out);
				$this->assertNotFalse($err);
				$env = array_merge(getenv() ?: [], [
					'QUAL_DSN' => $dsn,
					'QUAL_COMPANY' => (string)$companyId,
					'QUAL_USER' => (string)$userId,
					'QUAL_PID_FILE' => $worker . '-' . $mode . '.pid',
				]);
				$process = proc_open(
					[PHP_BINARY, $worker],
					[0 => ['file', '/dev/null', 'r'], 1 => ['file', $out, 'w'], 2 => ['file', $err, 'w']],
					$pipes, null, $env
				);
				$this->assertIsResource($process);
				$processes[$mode] = ['process' => $process, 'out' => $out, 'err' => $err, 'exit' => null];
			};
			$readPid = static function (string $mode) use ($worker): int {
				for ($i = 0; $i < 100; $i++) {
					$f = $worker . '-' . $mode . '.pid';
					if (is_file($f) && filesize($f) > 0) {
						return (int)file_get_contents($f);
					}
					usleep(50000);
				}
				return 0;
			};
			$lockCount = function (string $sql, array $params): int {
				$result = pg_query_params(self::$connection, $sql, $params);
				$this->assertNotFalse($result, pg_last_error(self::$connection));
				return (int)pg_fetch_result($result, 0, 0);
			};
			$waitFor = function (callable $condition, string $description) use (&$processes): void {
				$deadline = microtime(true) + 15;
				while (microtime(true) < $deadline) {
					if ($condition()) {
						return;
					}
					foreach ($processes as $mode => $info) {
						$status = proc_get_status($info['process']);
						if (!$status['running'] && $info['exit'] === null) {
							$processes[$mode]['exit'] = $status['exitcode'];
							$this->fail($mode . ' exited before ' . $description . ': ' . (string)file_get_contents($info['err']));
						}
					}
					usleep(50000);
				}
				$this->fail('Timed out waiting for ' . $description);
			};
			$advisory = 'SELECT COUNT(*) FROM pg_locks WHERE locktype = $1 '
				. 'AND classid = 6957 AND objid = $2 AND objsubid = 2 '
				. 'AND database = (SELECT oid FROM pg_database WHERE datname = current_database()) '
				. 'AND pid = $3 AND granted = $4';
			$spawn('first');
			$firstPid = $readPid('first');
			$this->assertGreaterThan(0, $firstPid);
			$waitFor(
				fn(): bool => $lockCount($advisory, ['advisory', $companyId, $firstPid, 't']) === 1,
				'first worker to hold 6957'
			);
			$spawn('second');
			$secondPid = $readPid('second');
			$this->assertGreaterThan(0, $secondPid);
			$this->assertNotSame($firstPid, $secondPid);
			$waitFor(
				fn(): bool => $lockCount($advisory, ['advisory', $companyId, $secondPid, 'f']) >= 1,
				'second worker to wait on 6957'
			);
			$this->assertNotFalse(pg_query($holder, 'COMMIT'));
			$deadline = microtime(true) + 20;
			foreach (array_keys($processes) as $mode) {
				while ($processes[$mode]['exit'] === null) {
					$status = proc_get_status($processes[$mode]['process']);
					if (!$status['running']) {
						$processes[$mode]['exit'] = $status['exitcode'];
						break;
					}
					if (microtime(true) >= $deadline) {
						$this->fail($mode . ' did not finish');
					}
					usleep(50000);
				}
				$this->assertSame(0, $processes[$mode]['exit'], (string)file_get_contents($processes[$mode]['err']));
			}
		} finally {
			@pg_query($holder, 'ROLLBACK');
			pg_close($holder);
			foreach ($processes as $info) {
				if (is_resource($info['process'])) {
					$status = proc_get_status($info['process']);
					if ($status['running']) {
						proc_terminate($info['process']);
					}
					proc_close($info['process']);
				}
				@unlink($info['out']);
				@unlink($info['err']);
			}
			@unlink($worker);
			@unlink($worker . '-first.pid');
			@unlink($worker . '-second.pid');
		}
		$row = pg_fetch_assoc(pg_query_params(
			self::$connection,
			'SELECT qualification_score, qualification_level, '
			. 'business_fit_score, evidence_confidence_score, '
			. 'contact_readiness_score, qualification_model_version, '
			. 'qualification_breakdown, qualification_snapshot, '
			. 'qualified_at FROM sales_companies WHERE sales_company_id = $1',
			[$companyId]
		));
		$this->assertSame('evidence-v1', $row['qualification_model_version']);
		$this->assertSame((int)$row['business_fit_score'], (int)$row['qualification_score']);
		$breakdown = json_decode($row['qualification_breakdown'], true);
		$this->assertSame('evidence-v1', $breakdown['model_version']);
		$this->assertSame((int)$row['business_fit_score'], $breakdown['dimensions']['business_fit']);
		$history = pg_fetch_all(pg_query_params(
			self::$connection,
			'SELECT business_fit, model_version, snapshot FROM '
			. 'sales_qualification_history WHERE sales_company_id = $1 '
			. 'ORDER BY sales_qualification_history_id',
			[$companyId]
		)) ?: [];
		// Serialized by 6957: second reloads/rescores and
		// appends its own history; none lost or duplicated.
		$this->assertCount(2, $history);
		foreach ($history as $entry) {
			$this->assertSame((int)$row['business_fit_score'], (int)$entry['business_fit']);
			$this->assertSame('evidence-v1', $entry['model_version']);
		}
		// Stored snapshot matches final inputs (not stale).
		$company = (new SalesCompanyRepository())->findById($companyId);
		$contacts = (new SalesContactRepository())->findByCompanyId($companyId)['data'] ?? [];
		$verdict = \App\AiSales\SalesQualificationService::staleness($company, $contacts);
		$this->assertFalse($verdict['stale'], json_encode($verdict));
		// No leads/conversations/outreach created.
		foreach (['sales_leads', 'sales_conversations', 'sales_messages'] as $table) {
			$this->assertSame('0', (string)pg_fetch_result(pg_query(self::$connection, 'SELECT COUNT(*) FROM ' . $table), 0, 0), $table);
		}
	}

	public function testLegacyQualificationArchivedAndHistoryReadable(): void
	{
		$userId = $this->insertReturningId(
			"INSERT INTO users (name) VALUES ('Historian') RETURNING user_id"
		);
		$evidence = json_encode([
			'identity_fields' => [[
				'field' => 'business_activity',
				'value' => 'Distribuidora mayorista de repuestos con inventario propio y almacén central, amplio catálogo',
				'state' => 'verified', 'strength' => 'official',
				'source_urls' => ['https://hist.example.com/'],
			]],
			'claims' => [],
			'evidence' => [[
				'url' => 'https://hist.example.com/',
				'source_type' => 'official_website',
			]],
		]);
		$insert = pg_query_params(
			self::$connection,
			"INSERT INTO sales_companies (company_name, website, "
			. "industry, business_activity, research_status, "
			. "research_evidence, researched_at, "
			. "qualification_status, qualification_score, "
			. "qualification_level, qualification_reason, "
			. "qualified_at) VALUES ('Hist Co', "
			. "'https://hist.example.com', "
			. "'Automotive Parts Wholesale', "
			. "'distribution of auto parts', 'COMPLETED', "
			. "$1::jsonb, CURRENT_TIMESTAMP, 'COMPLETED', 73, "
			. "'HIGH', 'Legacy AI reason.', "
			. "'2026-12-21 12:04:26') "
			. "RETURNING sales_company_id",
			[$evidence]
		);
		$this->assertNotFalse($insert, pg_last_error(self::$connection));
		$companyId = (int)pg_fetch_result($insert, 0, 0);

		$service = new \App\AiSales\SalesQualificationService(
			new SalesCompanyRepository(),
			new SalesContactRepository()
		);
		$service->qualify($companyId, $userId);
		// Re-qualifying must not duplicate the archived
		// legacy score or the current evidence-v1 score.
		$service->qualify($companyId, $userId);

		$history = $service->history($companyId, 20);
		$legacy = array_values(array_filter(
			$history,
			static fn (array $entry): bool => $entry['legacy']
		));
		$this->assertCount(1, $legacy);
		$this->assertSame(73, $legacy[0]['business_fit']);
		$this->assertSame('HIGH', $legacy[0]['level']);
		$this->assertSame('Legacy AI reason.', $legacy[0]['reason']);
		$this->assertNull($legacy[0]['model_version']);
		$this->assertFalse($legacy[0]['is_current']);
		$current = array_values(array_filter(
			$history,
			static fn (array $entry): bool => $entry['is_current']
		));
		$this->assertCount(1, $current);
		$this->assertSame('evidence-v1', $current[0]['model_version']);
		// Isolation: another company has no history here.
		$otherId = $this->insertReturningId(
			"INSERT INTO sales_companies (company_name) "
			. "VALUES ('Other Co') RETURNING sales_company_id"
		);
		$this->assertSame([], $service->history($otherId, 20));
	}

	public function testOutreachJobQueueSuppressionAndUniqueInitial(): void
	{
		$userId = $this->insertReturningId(
			"INSERT INTO users (name) VALUES ('Admin') "
			. "RETURNING user_id"
		);
		$companyId = $this->insertReturningId(
			"INSERT INTO sales_companies (company_name) "
			. "VALUES ('Outreach Co') RETURNING sales_company_id"
		);
		$contactId = $this->insertReturningId(
			"INSERT INTO sales_contacts "
			. "(sales_company_id, email, is_primary) VALUES ("
			. $companyId . ", 'ventas@example.com', TRUE) "
			. "RETURNING sales_contact_id"
		);
		$leadId = $this->insertReturningId(
			"INSERT INTO sales_leads "
			. "(sales_company_id, primary_contact_id) VALUES ("
			. $companyId . ", " . $contactId . ") "
			. "RETURNING sales_lead_id"
		);
		$conversationId = $this->insertReturningId(
			"INSERT INTO sales_conversations "
			. "(sales_lead_id, sales_contact_id, channel) VALUES ("
			. $leadId . ", " . $contactId . ", 'EMAIL') "
			. "RETURNING conversation_id"
		);
		$jobs = new \App\AiSales\SalesOutreachJobRepository(
			self::$connection
		);
		$job = $jobs->enqueue(
			$userId, $companyId, $conversationId, $contactId,
			'req-1', ['language' => 'es']
		);
		$this->assertTrue($job['created']);
		$replay = $jobs->enqueue(
			$userId, $companyId, $conversationId, $contactId,
			'req-1', ['language' => 'es']
		);
		$this->assertFalse($replay['created']);
		$this->assertSame(
			$job['sales_outreach_job_id'],
			$replay['sales_outreach_job_id']
		);
		$claimed = $jobs->claimNext();
		$this->assertNotNull($claimed);
		$this->assertSame('PROCESSING', $claimed['status']);
		$this->assertNull($jobs->claimNext());
		$this->assertTrue($jobs->recordFailure(
			(int)$claimed['sales_outreach_job_id'],
			(string)$claimed['claim_token'],
			'transient provider error',
			false
		));
		$this->assertTrue($jobs->suppressEmail(
			'VENTAS@example.com', 'OPT_OUT',
			$companyId, $contactId, $userId
		));
		$this->assertSame(
			['ventas@example.com'], $jobs->suppressedEmails()
		);
		// Unique initial outreach per conversation.
		pg_query_params(
			self::$connection,
			"INSERT INTO sales_messages (conversation_id, "
			. "direction, sender_type, message, status, "
			. "outreach_kind) VALUES ($1,'OUTBOUND','AI',"
			. "'Hola','PENDING_APPROVAL','INITIAL')",
			[$conversationId]
		);
		$duplicate = @pg_query_params(
			self::$connection,
			"INSERT INTO sales_messages (conversation_id, "
			. "direction, sender_type, message, status, "
			. "outreach_kind) VALUES ($1,'OUTBOUND','AI',"
			. "'Hola 2','PENDING_APPROVAL','INITIAL')",
			[$conversationId]
		);
		$this->assertFalse($duplicate);
	}

	public function testOutreachScopeFencingAndRegeneration(): void
	{
		$userId = $this->insertReturningId(
			"INSERT INTO users (name) VALUES ('Admin') "
			. "RETURNING user_id"
		);
		$companyId = $this->insertReturningId(
			"INSERT INTO sales_companies (company_name) "
			. "VALUES ('Scope Co') RETURNING sales_company_id"
		);
		$contactId = $this->insertReturningId(
			"INSERT INTO sales_contacts "
			. "(sales_company_id, email, is_primary) VALUES ("
			. $companyId . ", 'scope@example.com', TRUE) "
			. "RETURNING sales_contact_id"
		);
		$leadId = $this->insertReturningId(
			"INSERT INTO sales_leads "
			. "(sales_company_id, primary_contact_id) VALUES ("
			. $companyId . ", " . $contactId . ") "
			. "RETURNING sales_lead_id"
		);
		$conversationId = $this->insertReturningId(
			"INSERT INTO sales_conversations "
			. "(sales_lead_id, sales_contact_id, channel) VALUES ("
			. $leadId . ", " . $contactId . ", 'EMAIL') "
			. "RETURNING conversation_id"
		);
		$conversation2Id = $this->insertReturningId(
			"INSERT INTO sales_conversations "
			. "(sales_lead_id, sales_contact_id, channel) VALUES ("
			. $leadId . ", " . $contactId . ", 'EMAIL') "
			. "RETURNING conversation_id"
		);
		$jobs = new \App\AiSales\SalesOutreachJobRepository(
			self::$connection
		);
		$messages = new SalesMessageRepository();
		// Initial job + fenced persistence.
		$job = $jobs->enqueue(
			$userId, $companyId, $conversationId, $contactId,
			'scope-1', ['language' => 'en']
		);
		$claimed = $jobs->claimNext();
		$this->assertNotNull($claimed);
		$data = [
			'conversation_id' => $conversationId,
			'direction' => 'OUTBOUND',
			'sender_type' => 'AI',
			'subject' => 'Hello',
			'message' => 'Hello. Reply to opt out.',
			'status' => 'PENDING_APPROVAL',
			'ai_generated' => true,
			'approved' => false,
			'outreach_kind' => 'INITIAL',
			'outreach_company_id' => $companyId,
			'outreach_recipient_contact_id' => $contactId,
			'outreach_channel' => 'EMAIL',
			'outreach_assertions' => '[]',
			'updated_at' => '2026-12-27 10:00:00',
		];
		// Late/wrong token persists nothing.
		$this->assertNull($messages->createOutreachDraftFenced(
			$data,
			(int)$claimed['sales_outreach_job_id'],
			'wrong-token'
		));
		$messageId = $messages->createOutreachDraftFenced(
			$data,
			(int)$claimed['sales_outreach_job_id'],
			(string)$claimed['claim_token']
		);
		$this->assertNotNull($messageId);
		$done = $jobs->findForUser(
			(int)$claimed['sales_outreach_job_id'], $userId
		);
		$this->assertSame('COMPLETED', $done['status']);
		// Duplicate scope across conversations is rejected
		// by the partial unique index.
		$duplicate = @pg_query_params(
			self::$connection,
			"INSERT INTO sales_messages (conversation_id, "
			. "direction, sender_type, message, status, "
			. "outreach_kind, outreach_company_id, "
			. "outreach_recipient_contact_id, "
			. "outreach_channel) VALUES "
			. "($1,'OUTBOUND','AI','Dup','PENDING_APPROVAL',"
			. "'INITIAL',$2,$3,'EMAIL')",
			[$conversation2Id, $companyId, $contactId]
		);
		$this->assertFalse($duplicate);
		// Regeneration job: manual edit after enqueue wins.
		$draft = $messages->findById($messageId);
		$expected = (string)$draft['updated_at'];
		$regen = $jobs->enqueue(
			$userId, $companyId, $conversationId, $contactId,
			'regen-1', ['language' => 'en'],
			'REGENERATE', $messageId, $expected
		);
		$this->assertSame('REGENERATE', $regen['kind']);
		$this->assertTrue($messages->editDraft(
			$messageId,
			'Manual edit. Reply to opt out.',
			$expected,
			'Manual subject'
		));
		$claimedRegen = $jobs->claimNext();
		$this->assertNotNull($claimedRegen);
		$this->assertFalse(
			$messages->replaceOutreachDraftFenced(
				$messageId,
				'Regenerated',
				'Regenerated. Reply to opt out.',
				$expected,
				['hash' => 'abc'],
				[],
				'test-model',
				[],
				(int)$claimedRegen['sales_outreach_job_id'],
				(string)$claimedRegen['claim_token']
			)
		);
		$preserved = $messages->findById($messageId);
		$this->assertSame(
			'Manual edit. Reply to opt out.',
			$preserved['message']
		);
		// Migration 007 is idempotent on the dump schema.
		$migration = file_get_contents(
			dirname(__DIR__, 3)
			. '/.conf/postgresql/migrations/'
			. '007_ai_sales_personalized_outreach.sql'
		);
		$this->assertNotFalse($migration);
		$this->assertNotFalse(
			pg_query(self::$connection, $migration)
		);
	}
	/**
	 * Decoupled flow on real PostgreSQL: generation and
	 * regeneration need no communication confirmation and
	 * store none; the unconfirmed draft is not stale after
	 * reload; approval without explicit confirmation fails
	 * and changes nothing; approval with confirmation
	 * persists snapshot + confirmation + approval hash in
	 * the same transition; a manual edit invalidates the
	 * approval; sending uses the bound confirmation with
	 * SMTP mocked; a suppressed recipient cannot generate.
	 */
	public function testOutreachDraftWithoutConfirmationFlow(): void
	{
		$userId = $this->insertReturningId(
			"INSERT INTO users (name) VALUES ('Admin') "
			. "RETURNING user_id"
		);
		$evidence = pg_escape_literal(
			self::$connection,
			json_encode([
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
				'evidence' => [
					['url' => 'https://example.com/'],
				],
			])
		);
		$companyId = $this->insertReturningId(
			"INSERT INTO sales_companies (company_name, "
			. "language, research_status, business_activity, "
			. "research_evidence, "
			. "qualification_model_version, "
			. "business_fit_score, qualification_status, "
			. "qualification_level, qualification_score, "
			. "qualification_reason, "
			. "contact_search_status) VALUES "
			. "('Decoupled Co', 'en', 'COMPLETED', "
			. "'Distributes automotive parts from a warehouse', "
			. $evidence . ", 'evidence-v1', 62, 'COMPLETED', "
			. "'MEDIUM', 62, 'Inventory relevance.', "
			. "'COMPLETED') "
			. "RETURNING sales_company_id"
		);
		$provenance = pg_escape_literal(
			self::$connection,
			json_encode(['email' => [
				'status' => 'OFFICIAL_PUBLISHED',
				'source_url' => 'https://example.com/contact',
			]])
		);
		$contactId = $this->insertReturningId(
			"INSERT INTO sales_contacts (sales_company_id, "
			. "email, language, is_primary, "
			. "verification_status, channel_provenance) "
			. "VALUES (" . $companyId
			. ", 'anna@decoupled.example', 'en', TRUE, "
			. "'OFFICIAL_PUBLISHED', " . $provenance . ") "
			. "RETURNING sales_contact_id"
		);
		$leadId = $this->insertReturningId(
			"INSERT INTO sales_leads "
			. "(sales_company_id, primary_contact_id) VALUES ("
			. $companyId . ", " . $contactId . ") "
			. "RETURNING sales_lead_id"
		);
		$conversationId = $this->insertReturningId(
			"INSERT INTO sales_conversations "
			. "(sales_lead_id, sales_contact_id, channel) "
			. "VALUES (" . $leadId . ", " . $contactId
			. ", 'EMAIL') RETURNING conversation_id"
		);
		$companies = new SalesCompanyRepository();
		$contacts = new SalesContactRepository();
		$company = $companies->findById($companyId);
		$contact = $contacts->findById($contactId);
		$template = SalesOutreachPolicy::templateDraft(
			SalesOutreachPolicy::context(
				$company, $contact, 'en'
			)
		);
		$agentCalls = 0;
		$agent = $this->createMock(AiSalesAgentClient::class);
		$agent->method('generateFirstOutreach')
			->willReturnCallback(
				function () use ($template, &$agentCalls) {
					$agentCalls++;
					return $template
						+ ['model' => 'test-model'];
				}
			);
		$sender = $this->createMock(SalesEmailSender::class);
		$sender->expects($this->once())->method('send')
			->with(
				'anna@decoupled.example',
				$this->anything(),
				$this->anything(),
				$this->anything(),
				$this->anything(),
				$this->anything()
			)
			->willReturn([
				'provider_message_id' => '<mock@example.com>',
			]);
		$messages = new SalesMessageRepository();
		$service = new SalesMessageService(
			$messages,
			new SalesConversationRepository(),
			new SalesLeadRepository(),
			$companies,
			$contacts,
			$agent,
			$sender
		);
		$service->setSuppressionProvider(
			fn () => (new \App\AiSales\SalesOutreachJobRepository(
				self::$connection
			))->suppressedEmails()
		);
		// Generation without confirmation.
		$result = $service->generateFirstOutreach(
			$conversationId, 60, 'en', [], null
		);
		$this->assertSame(
			'PENDING_APPROVAL', $result['status']
		);
		$messageId = (int)$result['sales_message_id'];
		$draft = $messages->findById($messageId);
		$this->assertSame(
			'PENDING_APPROVAL', $draft['status']
		);
		$snapshot = json_decode(
			(string)$draft['outreach_snapshot'], true
		);
		$this->assertEmpty($snapshot['operator_confirmation']);
		// Reload/refresh does not mark it stale.
		$review = SalesOutreachPolicy::reviewState(
			$snapshot, $company, $contact, [],
			(string)$draft['status']
		);
		$this->assertSame([], $review['stale_reasons']);
		$this->assertSame(
			'confirmation_required', $review['state']
		);
		// Regeneration without confirmation.
		$this->assertTrue($service->regenerateInitialOutreach(
			$messageId,
			(string)$draft['updated_at'],
			[],
			null
		));
		$draft = $messages->findById($messageId);
		$this->assertSame(
			'PENDING_APPROVAL', $draft['status']
		);
		$snapshot = json_decode(
			(string)$draft['outreach_snapshot'], true
		);
		$this->assertEmpty($snapshot['operator_confirmation']);
		// Approval without confirmation fails, no change.
		try {
			$service->approveMessage(
				$messageId, $userId,
				(string)$draft['updated_at']
			);
			$this->fail('Approval without confirmation passed');
		} catch (RuntimeException $e) {
			$this->assertStringContainsString(
				'OUTREACH_CONFIRMATION_REQUIRED',
				$e->getMessage()
			);
		}
		$draft = $messages->findById($messageId);
		$this->assertSame(
			'PENDING_APPROVAL', $draft['status']
		);
		// Approval with explicit confirmation persists
		// snapshot + confirmation + approval hash together.
		$confirmation = SalesOutreachPolicy::operatorConfirmation(
			$userId, $company, $contact, true
		);
		$service->approveMessage(
			$messageId, $userId,
			(string)$draft['updated_at'],
			$confirmation
		);
		$approved = $messages->findById($messageId);
		$this->assertSame('APPROVED', $approved['status']);
		$approvedSnapshot = json_decode(
			(string)$approved['outreach_snapshot'], true
		);
		// JSONB does not preserve key order.
		$this->assertEquals(
			$confirmation,
			$approvedSnapshot['operator_confirmation']
		);
		$this->assertSame(
			$approvedSnapshot['hash'],
			$approved['outreach_snapshot_hash']
		);
		$this->assertSame(
			SalesOutreachPolicy::approvalHash(
				$approved, $approvedSnapshot
			),
			$approved['outreach_approved_hash']
		);
		// Manual edit invalidates the approval.
		$this->assertTrue($messages->editDraft(
			$messageId,
			(string)$approved['message'] . "\n\nThank you.",
			(string)$approved['updated_at'],
			(string)$approved['subject']
		));
		$edited = $messages->findById($messageId);
		$this->assertSame(
			'PENDING_APPROVAL', $edited['status']
		);
		$this->assertEmpty($edited['outreach_approved_hash']);
		// Re-approve with a fresh confirmation, then send
		// with SMTP mocked exactly once.
		$service->approveMessage(
			$messageId, $userId,
			(string)$edited['updated_at'],
			SalesOutreachPolicy::operatorConfirmation(
				$userId, $company, $contact, true
			)
		);
		$approved = $messages->findById($messageId);
		$sent = $service->sendMessage(
			$messageId, (string)$approved['updated_at']
		);
		$this->assertSame(
			'<mock@example.com>', $sent['provider_message_id']
		);
		$this->assertSame(
			'SENT', $messages->findById($messageId)['status']
		);
		// Suppressed recipient cannot generate a draft and
		// the agent is not called for it.
		$jobs = new \App\AiSales\SalesOutreachJobRepository(
			self::$connection
		);
		$this->assertTrue($jobs->suppressEmail(
			'blocked@decoupled.example', 'OPT_OUT',
			$companyId, null, $userId
		));
		$blockedContactId = $this->insertReturningId(
			"INSERT INTO sales_contacts (sales_company_id, "
			. "email, language, verification_status, "
			. "channel_provenance) VALUES (" . $companyId
			. ", 'blocked@decoupled.example', 'en', "
			. "'OFFICIAL_PUBLISHED', " . $provenance . ") "
			. "RETURNING sales_contact_id"
		);
		$blockedLeadId = $this->insertReturningId(
			"INSERT INTO sales_leads "
			. "(sales_company_id, primary_contact_id) VALUES ("
			. $companyId . ", " . $blockedContactId . ") "
			. "RETURNING sales_lead_id"
		);
		$blockedConversationId = $this->insertReturningId(
			"INSERT INTO sales_conversations "
			. "(sales_lead_id, sales_contact_id, channel) "
			. "VALUES (" . $blockedLeadId . ", "
			. $blockedContactId
			. ", 'EMAIL') RETURNING conversation_id"
		);
		$callsBefore = $agentCalls;
		try {
			$service->generateFirstOutreach(
				$blockedConversationId, 60, 'en', null, null
			);
			$this->fail('Suppressed generation passed');
		} catch (Throwable $e) {
			$this->assertStringContainsString(
				'suppressed_opt_out', $e->getMessage()
			);
		}
		$this->assertSame($callsBefore, $agentCalls);
	}

	public function testAtomicApprovalSnapshotAndSuppressionClaim(): void
	{
		$userId = $this->insertReturningId("INSERT INTO users (name) VALUES ('Admin') RETURNING user_id");
		$companyId = $this->insertReturningId("INSERT INTO sales_companies (company_name) VALUES ('Atomic Co') RETURNING sales_company_id");
		$contactId = $this->insertReturningId("INSERT INTO sales_contacts (sales_company_id,email,is_primary) VALUES (".$companyId.",'atomic@example.com',TRUE) RETURNING sales_contact_id");
		$leadId = $this->insertReturningId("INSERT INTO sales_leads (sales_company_id,primary_contact_id) VALUES (".$companyId.",".$contactId.") RETURNING sales_lead_id");
		$conversationId = $this->insertReturningId("INSERT INTO sales_conversations (sales_lead_id,sales_contact_id,channel) VALUES (".$leadId.",".$contactId.",'EMAIL') RETURNING conversation_id");
		$messageId = $this->insertReturningId("INSERT INTO sales_messages (conversation_id,direction,sender_type,subject,message,status,outreach_kind,updated_at) VALUES (".$conversationId.",'OUTBOUND','AI','AllStockControl for Atomic Co','Hello. Reply to opt out.','PENDING_APPROVAL','INITIAL','2026-12-27 10:00:00') RETURNING sales_message_id");
		$snapshot=['company_id'=>$companyId,'contact_id'=>$contactId,'recipient_email'=>'atomic@example.com','channel'=>'EMAIL','language'=>'en','product_knowledge_version'=>'product-v1','hash'=>str_repeat('a',64),'operator_confirmation'=>['version'=>'eligibility-v1','confirmed'=>true],'material'=>['x'=>1]];
		$messages=new SalesMessageRepository();
		$messages->approve($messageId,$userId,'2026-12-27 10:00:00',str_repeat('b',64),$snapshot);
		$reloaded=$messages->findById($messageId);
		$this->assertSame('APPROVED',$reloaded['status']);
		$this->assertSame(str_repeat('a',64),$reloaded['outreach_snapshot_hash']);
		$this->assertSame(str_repeat('b',64),$reloaded['outreach_approved_hash']);
		$this->assertSame($companyId,(int)$reloaded['outreach_company_id']);
		$this->assertSame($contactId,(int)$reloaded['outreach_recipient_contact_id']);
		$snap=json_decode((string)$reloaded['outreach_snapshot'],true);
		$this->assertSame('atomic@example.com',$snap['recipient_email']);
		$jobs=new \App\AiSales\SalesOutreachJobRepository(self::$connection);
		$this->assertTrue($jobs->suppressEmail('atomic@example.com','OPT_OUT',$companyId,$contactId,$userId));
		$this->assertFalse($messages->claimForSend($messageId,'tok',(string)$reloaded['updated_at'],null,null,null,str_repeat('b',64),'atomic@example.com'));
	}

	/**
	 * Regression: approve() used to take the conversation
	 * lock (6955) before the recipient lock (6958), while
	 * claimForSend() takes 6954 -> 6958 -> 6955. With the
	 * recipient lock held by a third session, a claim
	 * queued first on 6958 and an approval queued second
	 * deadlocked under the old order (approval held 6955
	 * while waiting for 6958; the claim then held 6958
	 * while waiting for 6955). The global order is now
	 * 6954 -> 6958 -> 6955 everywhere, so an approval
	 * waiting on 6958 must not yet hold 6955, and both
	 * orders plus suppression-first must complete.
	 */
	public function testApproveClaimSuppressionLockOrdering(): void
	{
		$config = self::validateTestDatabaseConfig([
			'AI_SALES_PG_TESTS' => getenv('AI_SALES_PG_TESTS'),
			'AI_SALES_PG_HOST' => getenv('AI_SALES_PG_HOST'),
			'AI_SALES_PG_PORT' => getenv('AI_SALES_PG_PORT'),
			'AI_SALES_PG_DB' => getenv('AI_SALES_PG_DB'),
			'AI_SALES_PG_USER' => getenv('AI_SALES_PG_USER'),
			'AI_SALES_PG_PASSWORD' =>
				getenv('AI_SALES_PG_PASSWORD'),
		]);
		$dsn = 'host=' . self::escapeConnectionValue($config['host'])
			. ' port=' . self::escapeConnectionValue($config['port'])
			. ' dbname=' . self::escapeConnectionValue($config['dbname'])
			. ' user=' . self::escapeConnectionValue($config['user'])
			. ' password=' . self::escapeConnectionValue($config['password'])
			. ' connect_timeout=5';
		$root = dirname(__DIR__, 3);
		$workerCode = str_replace(
			'__ROOT__',
			var_export($root, true),
			<<<'WORKER'
<?php
require __ROOT__ . '/vendor/autoload.php';
require __ROOT__ . '/public/logic/global_arrays.php';
require __ROOT__ . '/public/inc/functions.php';
$GLOBALS['sql'] = pg_connect(getenv('LOCK_DSN'), PGSQL_CONNECT_FORCE_NEW);
if (!$GLOBALS['sql']) { fwrite(STDERR, "connect failed\n"); exit(2); }
$db = pg_fetch_result(pg_query($GLOBALS['sql'], 'SELECT current_database()'), 0, 0);
if ($db !== 'allstockcontrol_test') { fwrite(STDERR, "wrong db\n"); exit(2); }
pg_query($GLOBALS['sql'], "SET statement_timeout = '25s'");
pg_query($GLOBALS['sql'], "SET lock_timeout = '20s'");
file_put_contents(getenv('LOCK_PID_FILE'), (string)pg_fetch_result(pg_query($GLOBALS['sql'], 'SELECT pg_backend_pid()'), 0, 0));
try {
	$mode = getenv('LOCK_MODE');
	if ($mode === 'approve') {
		$snapshot = json_decode((string)getenv('LOCK_SNAPSHOT'), true);
		try {
			(new App\AiSales\SalesMessageRepository())->approve(
				(int)getenv('LOCK_APPROVE_ID'),
				(int)getenv('LOCK_USER_ID'),
				'2026-12-27 10:00:00',
				str_repeat('b', 64),
				$snapshot
			);
			echo 'APPROVED';
		} catch (RuntimeException $e) {
			if (str_contains($e->getMessage(), 'suppressed_opt_out')) {
				echo 'SUPPRESSED';
			} else {
				throw $e;
			}
		}
	} elseif ($mode === 'claim') {
		$repository = new App\AiSales\SalesMessageRepository();
		try {
			echo $repository->claimForSend(
				(int)getenv('LOCK_CLAIM_ID'),
				'lock-order-token',
				'2026-12-27 10:00:00',
				null, null, null,
				str_repeat('b', 64),
				(string)getenv('LOCK_EMAIL')
			) ? 'CLAIMED' : 'REJECTED';
		} finally {
			$repository->releaseSendLock((int)getenv('LOCK_CLAIM_ID'));
		}
	} else {
		$jobs = new App\AiSales\SalesOutreachJobRepository($GLOBALS['sql']);
		echo $jobs->suppressEmail(
			(string)getenv('LOCK_EMAIL'), 'OPT_OUT',
			(int)getenv('LOCK_COMPANY_ID'),
			(int)getenv('LOCK_CONTACT_ID'),
			(int)getenv('LOCK_USER_ID')
		) ? 'SUPPRESSED_OK' : 'SUPPRESS_FAILED';
	}
} catch (Throwable $e) {
	fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n");
	exit(3);
}
WORKER
		);
		$worker = tempnam(sys_get_temp_dir(), 'lockworker-');
		$this->assertNotFalse($worker);
		$this->assertNotFalse(file_put_contents($worker, $workerCode));

		$lockCount = function (string $sql, array $params): int {
			$result = pg_query_params(self::$connection, $sql, $params);
			$this->assertNotFalse($result, pg_last_error(self::$connection));
			return (int)pg_fetch_result($result, 0, 0);
		};
		// Advisory locks with a two-integer key appear in
		// pg_locks as classid=namespace, objid=key (oid),
		// objsubid=2.
		$advisory = static fn (bool $granted): string =>
			'SELECT COUNT(*) FROM pg_locks WHERE locktype = \'advisory\' '
			. 'AND classid = $1 AND objid = $2 AND objsubid = 2 '
			. 'AND database = (SELECT oid FROM pg_database '
			. 'WHERE datname = current_database()) AND pid = $3 '
			. 'AND granted = ' . ($granted ? 'TRUE' : 'FALSE');

		foreach (['claim-first', 'approve-first', 'suppress-first'] as $scenarioIndex => $scenario) {
			// Explicit high ids: identities restart every
			// test, and an earlier test may still hold a
			// session advisory lock on a low message id.
			$idBase = 910000 + $scenarioIndex * 100;
			$email = 'lockorder-' . $scenario . '@example.com';
			$userId = $this->insertReturningId(
				"INSERT INTO users (name) VALUES ('Admin') RETURNING user_id"
			);
			$companyId = $this->insertReturningId(
				"INSERT INTO sales_companies (company_name) VALUES ('Lock Co') RETURNING sales_company_id"
			);
			$contactId = $this->insertReturningId(
				'INSERT INTO sales_contacts (sales_company_id,email,is_primary) VALUES ('
				. $companyId . ",'" . $email . "',TRUE) RETURNING sales_contact_id"
			);
			$leadId = $this->insertReturningId(
				'INSERT INTO sales_leads (sales_company_id,primary_contact_id) VALUES ('
				. $companyId . ',' . $contactId . ') RETURNING sales_lead_id'
			);
			$conversationId = $this->insertReturningId(
				'INSERT INTO sales_conversations (conversation_id,sales_lead_id,sales_contact_id,channel) VALUES ('
				. $idBase . ',' . $leadId . ',' . $contactId . ",'EMAIL') RETURNING conversation_id"
			);
			$approveId = $this->insertReturningId(
				'INSERT INTO sales_messages (sales_message_id,conversation_id,direction,sender_type,subject,message,status,outreach_kind,updated_at) VALUES ('
				. ($idBase + 1) . ',' . $conversationId . ",'OUTBOUND','AI','Subject','Hello. Reply to opt out.','PENDING_APPROVAL','INITIAL','2026-12-27 10:00:00') RETURNING sales_message_id"
			);
			$claimId = $this->insertReturningId(
				'INSERT INTO sales_messages (sales_message_id,conversation_id,direction,sender_type,subject,message,status,approved,outreach_approved_hash,updated_at) VALUES ('
				. ($idBase + 2) . ',' . $conversationId . ",'OUTBOUND','AI','Subject','Hello. Reply to opt out.','APPROVED',TRUE,'"
				. str_repeat('b', 64) . "','2026-12-27 10:00:00') RETURNING sales_message_id"
			);
			$snapshot = [
				'company_id' => $companyId,
				'contact_id' => $contactId,
				'recipient_email' => $email,
				'channel' => 'EMAIL',
				'language' => 'en',
				'product_knowledge_version' => 'product-v1',
				'hash' => str_repeat('a', 64),
				'operator_confirmation' => [
					'version' => 'eligibility-v1', 'confirmed' => true,
				],
				'material' => ['x' => 1],
			];
			$recipientObjid = (int)pg_fetch_result(pg_query_params(
				self::$connection,
				'SELECT (hashtext($1)::bigint + 4294967296) % 4294967296',
				[$email]
			), 0, 0);

			$holder = self::connect();
			$processes = [];
			$holderLocked = false;
			try {
				// Third session holds the recipient lock so
				// both real methods queue on 6958 in a
				// controlled order.
				$held = pg_query_params(
					$holder,
					'SELECT pg_advisory_lock(6958, hashtext($1))',
					[$email]
				);
				$this->assertNotFalse($held);
				$holderLocked = true;

				$spawn = function (string $mode) use (
					$worker, $dsn, $approveId, $claimId, $userId,
					$companyId, $contactId, $email, $snapshot,
					&$processes
				): void {
					// A pid file from a previous scenario
					// would identify the wrong backend.
					@unlink($worker . '-' . $mode . '.pid');
					$outFile = tempnam(sys_get_temp_dir(), 'lockout-');
					$errFile = tempnam(sys_get_temp_dir(), 'lockerr-');
					$this->assertNotFalse($outFile);
					$this->assertNotFalse($errFile);
					$env = array_merge(getenv() ?: [], [
						'LOCK_DSN' => $dsn,
						'LOCK_MODE' => $mode,
						'LOCK_PID_FILE' => $worker . '-' . $mode . '.pid',
						'LOCK_APPROVE_ID' => (string)$approveId,
						'LOCK_CLAIM_ID' => (string)$claimId,
						'LOCK_USER_ID' => (string)$userId,
						'LOCK_COMPANY_ID' => (string)$companyId,
						'LOCK_CONTACT_ID' => (string)$contactId,
						'LOCK_EMAIL' => $email,
						'LOCK_SNAPSHOT' => json_encode($snapshot),
					]);
					$process = proc_open(
						[PHP_BINARY, $worker],
						[
							0 => ['file', '/dev/null', 'r'],
							1 => ['file', $outFile, 'w'],
							2 => ['file', $errFile, 'w'],
						],
						$pipes, null, $env
					);
					$this->assertIsResource($process, 'spawn ' . $mode);
					$processes[$mode] = [
						'process' => $process, 'out' => $outFile,
						'err' => $errFile, 'exit' => null, 'pid' => 0,
					];
				};
				$readPid = function (string $mode) use ($worker, &$processes): int {
					$deadline = microtime(true) + 10;
					while (microtime(true) < $deadline) {
						$file = $worker . '-' . $mode . '.pid';
						if (is_file($file) && filesize($file) > 0) {
							$pid = (int)file_get_contents($file);
							if ($pid > 0) {
								$processes[$mode]['pid'] = $pid;
								return $pid;
							}
						}
						usleep(50_000);
					}
					$this->fail('No backend pid for ' . $mode . ' worker.');
				};
				$waitFor = function (callable $condition, string $what) use (&$processes): void {
					$deadline = microtime(true) + 10;
					while (microtime(true) < $deadline) {
						if ($condition()) {
							return;
						}
						foreach ($processes as $mode => $info) {
							$status = proc_get_status($info['process']);
							if (!$status['running'] && $info['exit'] === null) {
								$processes[$mode]['exit'] = $status['exitcode'];
								$this->fail(
									$mode . ' worker exited ('
									. $status['exitcode'] . ') before '
									. $what . '. stdout: '
									. (string)file_get_contents($info['out'])
									. ' stderr: '
									. (string)file_get_contents($info['err'])
								);
							}
						}
						usleep(50_000);
					}
					$this->fail('Timed out waiting for ' . $what);
				};
				$waitWaitingOnRecipient = function (string $mode) use (
					$spawn, $readPid, $waitFor, $lockCount,
					$advisory, $recipientObjid
				): int {
					$spawn($mode);
					$pid = $readPid($mode);
					$waitFor(
						fn(): bool => $lockCount(
							$advisory(false), [6958, $recipientObjid, $pid]
						) >= 1,
						$mode . ' worker to wait on 6958 in pg_locks'
					);
					return $pid;
				};

				if ($scenario === 'claim-first') {
					$claimPid = $waitWaitingOnRecipient('claim');
					// Claim holds only the send lock while
					// queued on the recipient lock.
					$this->assertSame(1, $lockCount(
						$advisory(true), [6954, $claimId, $claimPid]
					));
					$this->assertSame(0, $lockCount(
						$advisory(true), [6955, $conversationId, $claimPid]
					));
					$approvePid = $waitWaitingOnRecipient('approve');
				} elseif ($scenario === 'approve-first') {
					$approvePid = $waitWaitingOnRecipient('approve');
					$claimPid = $waitWaitingOnRecipient('claim');
				} else {
					$suppressPid = $waitWaitingOnRecipient('suppress');
					$approvePid = $waitWaitingOnRecipient('approve');
					$claimPid = 0;
				}
				// Core regression assertion: an approval
				// queued on the recipient lock must not
				// already hold the conversation lock. The
				// old 6955 -> 6958 order fails here (and
				// deadlocks in the claim-first order).
				$this->assertSame(
					0,
					$lockCount($advisory(true), [6955, $conversationId, $approvePid]),
					'approve() must take 6958 before 6955'
				);
				if ($claimPid > 0) {
					$this->assertNotSame($claimPid, $approvePid);
				}

				$released = pg_query_params(
					$holder,
					'SELECT pg_advisory_unlock(6958, hashtext($1))',
					[$email]
				);
				$this->assertNotFalse($released);
				$this->assertSame('t', pg_fetch_result($released, 0, 0));
				$holderLocked = false;

				$deadline = microtime(true) + 15;
				foreach (array_keys($processes) as $mode) {
					while ($processes[$mode]['exit'] === null) {
						$status = proc_get_status($processes[$mode]['process']);
						if (!$status['running']) {
							$processes[$mode]['exit'] = $status['exitcode'];
							break;
						}
						if (microtime(true) >= $deadline) {
							$this->fail($mode . ' worker did not finish in 15s (deadlock?).');
						}
						usleep(50_000);
					}
				}
				$outputs = [];
				foreach ($processes as $mode => $info) {
					$outputs[$mode] = trim((string)file_get_contents($info['out']));
					$this->assertSame(
						0, $info['exit'],
						$mode . ' worker failed. stderr: '
						. (string)file_get_contents($info['err'])
					);
				}
				$statusOf = fn (int $id): string => (string)pg_fetch_result(
					pg_query_params(
						self::$connection,
						'SELECT status FROM sales_messages WHERE sales_message_id = $1',
						[$id]
					), 0, 0
				);
				if ($scenario === 'suppress-first') {
					$this->assertSame('SUPPRESSED_OK', $outputs['suppress']);
					$this->assertSame('SUPPRESSED', $outputs['approve']);
					$this->assertSame('PENDING_APPROVAL', $statusOf($approveId));
					// The approved draft can no longer be
					// claimed for this suppressed recipient,
					// and the failed claim releases its locks.
					$repository = new SalesMessageRepository();
					$this->assertFalse($repository->claimForSend(
						$claimId, 'lock-order-token',
						'2026-12-27 10:00:00', null, null, null,
						str_repeat('b', 64), $email
					));
					$this->assertSame('APPROVED', $statusOf($claimId));
				} else {
					$this->assertSame('APPROVED', $outputs['approve']);
					$this->assertSame('CLAIMED', $outputs['claim']);
					$this->assertSame('APPROVED', $statusOf($approveId));
					$this->assertSame('SENDING', $statusOf($claimId));
				}
				// Every advisory lock is free afterwards.
				foreach ([6954, 6955] as $namespace) {
					$key = $namespace === 6954 ? $claimId : $conversationId;
					$try = pg_query_params(
						self::$connection,
						'SELECT pg_try_advisory_lock($1, $2)',
						[$namespace, $key]
					);
					$this->assertSame('t', pg_fetch_result($try, 0, 0),
						'lock ' . $namespace . ' leaked');
					$unlock = pg_query_params(
						self::$connection,
						'SELECT pg_advisory_unlock($1, $2)',
						[$namespace, $key]
					);
					$this->assertSame('t', pg_fetch_result($unlock, 0, 0));
				}
				$tryRecipient = pg_query_params(
					self::$connection,
					'SELECT pg_try_advisory_lock(6958, hashtext($1))',
					[$email]
				);
				$this->assertSame('t', pg_fetch_result($tryRecipient, 0, 0),
					'recipient lock leaked');
				$unlockRecipient = pg_query_params(
					self::$connection,
					'SELECT pg_advisory_unlock(6958, hashtext($1))',
					[$email]
				);
				$this->assertSame('t', pg_fetch_result($unlockRecipient, 0, 0));
			} finally {
				if ($holderLocked) {
					@pg_query_params(
						$holder,
						'SELECT pg_advisory_unlock(6958, hashtext($1))',
						[$email]
					);
				}
				pg_close($holder);
				foreach ($processes as $mode => $info) {
					$status = proc_get_status($info['process']);
					if ($status['running']) {
						proc_terminate($info['process']);
						$deadline = microtime(true) + 5;
						while (microtime(true) < $deadline
							&& proc_get_status($info['process'])['running']) {
							usleep(50_000);
						}
						if (proc_get_status($info['process'])['running']) {
							proc_terminate($info['process'], 9);
						}
					}
					proc_close($info['process']);
					@unlink($info['out']);
					@unlink($info['err']);
					@unlink($worker . '-' . $mode . '.pid');
				}
			}
		}
		@unlink($worker);
	}
	/**
	 * Sanitized Rodasi-like / Pro American-like fixture:
	 * qualified company whose primary contact is a
	 * WhatsApp/phone contact, plus a general official
	 * email recipient that is not primary.
	 *
	 * @return array{company_id:int,primary_id:int,
	 *   recipient_id:int}
	 */
	private function outreachRecipientFixture(
		string $name,
		string $primaryChannel,
		string $email,
		int $score = 62,
		array $companyOverrides = []
	): array {
		$evidence = json_encode([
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
			'evidence' => [[
				'url' => 'https://example.com/',
			]],
		]);
		$company = array_merge([
			'qualification_status' => 'COMPLETED',
			'qualification_level' => 'MEDIUM',
			'qualification_score' => $score,
			'qualification_reason' => 'Inventory relevance.',
			'contact_search_status' => 'COMPLETED',
		], $companyOverrides);
		$insert = pg_query_params(
			self::$connection,
			"INSERT INTO sales_companies (company_name, "
			. "language, research_status, business_activity, "
			. "research_evidence, qualification_status, "
			. "qualification_level, qualification_score, "
			. "qualification_reason, contact_search_status, "
			. "qualification_model_version, business_fit_score) "
			. "VALUES ($1, 'es', 'COMPLETED', "
			. "'Distributes automotive parts from a warehouse', "
			. "$2::jsonb, $3, $4, $5, $6, $7, "
			. "'evidence-v1', $5) "
			. "RETURNING sales_company_id",
			[
				$name, $evidence,
				$company['qualification_status'],
				$company['qualification_level'],
				$company['qualification_score'],
				$company['qualification_reason'],
				$company['contact_search_status'],
			]
		);
		$this->assertNotFalse(
			$insert, pg_last_error(self::$connection)
		);
		$companyId = (int)pg_fetch_result($insert, 0, 0);
		$primaryId = $this->insertReturningId(
			"INSERT INTO sales_contacts (sales_company_id, "
			. "phone, whatsapp, is_primary, "
			. "verification_status) VALUES ("
			. $companyId . ", '+18095550101', "
			. ($primaryChannel === 'WHATSAPP'
				? "'+18095550101'" : "NULL")
			. ", TRUE, 'OFFICIAL_PUBLISHED') "
			. "RETURNING sales_contact_id"
		);
		$provenance = pg_escape_literal(
			self::$connection,
			json_encode(['email' => [
				'status' => 'OFFICIAL_PUBLISHED',
				'source_url' => 'https://example.com/contacto',
			]])
		);
		$recipientId = $this->insertReturningId(
			"INSERT INTO sales_contacts (sales_company_id, "
			. "email, language, is_primary, contact_type, "
			. "verification_status, channel_provenance) "
			. "VALUES (" . $companyId . ", "
			. pg_escape_literal(self::$connection, $email)
			. ", 'es', FALSE, 'GENERAL', "
			. "'OFFICIAL_PUBLISHED', " . $provenance . ") "
			. "RETURNING sales_contact_id"
		);
		return [
			'company_id' => $companyId,
			'primary_id' => $primaryId,
			'recipient_id' => $recipientId,
		];
	}

	private function outreachCount(
		string $table,
		string $where,
		array $params
	): int {
		$result = pg_query_params(
			self::$connection,
			'SELECT COUNT(*) FROM ' . $table
				. ' WHERE ' . $where,
			$params
		);
		$this->assertNotFalse(
			$result, pg_last_error(self::$connection)
		);
		return (int)pg_fetch_result($result, 0, 0);
	}

	/**
	 * Production regression, real PostgreSQL + mocked AI,
	 * no SMTP: Rodasi-like (WhatsApp primary) and
	 * Pro American-like (phone primary) general email
	 * recipients are generation-eligible and must queue
	 * (API service path, HTTP 202 in the endpoint), then
	 * the worker produces exactly one PENDING_APPROVAL
	 * draft per recipient with no confirmation recorded
	 * and primaries untouched. Before the fix this failed
	 * with "Primary sales contact is required."
	 */
	public function testInitialOutreachNonPrimaryRecipientFlow(): void
	{
		$userId = $this->insertReturningId(
			"INSERT INTO users (name) VALUES ('Admin') "
			. "RETURNING user_id"
		);
		$fixtures = [
			$this->outreachRecipientFixture(
				'Rodasi-like', 'WHATSAPP',
				'ventas@rodasi-like.example', 62
			),
			$this->outreachRecipientFixture(
				'Pro American-like', 'PHONE',
				'contacto@proamerican-like.example', 45
			),
		];
		$service = \App\AiSales\SalesInitialOutreachService
			::makeDefault();
		$queued = [];
		foreach ($fixtures as $i => $fixture) {
			$result = $service->queueInitialOutreach(
				$userId,
				$fixture['company_id'],
				$fixture['recipient_id'],
				'recipient-req-' . $i,
				null
			);
			$queued[] = $result;
			$this->assertSame(
				'PENDING', $result['job']['status']
			);
			$this->assertSame(
				$fixture['recipient_id'],
				$result['sales_contact_id']
			);
			$lead = pg_fetch_assoc(pg_query_params(
				self::$connection,
				'SELECT primary_contact_id FROM sales_leads '
				. 'WHERE sales_lead_id = $1',
				[$result['sales_lead_id']]
			));
			$this->assertSame(
				$fixture['primary_id'],
				(int)$lead['primary_contact_id']
			);
			$conversation = pg_fetch_assoc(pg_query_params(
				self::$connection,
				'SELECT sales_contact_id, channel '
				. 'FROM sales_conversations '
				. 'WHERE conversation_id = $1',
				[$result['conversation_id']]
			));
			$this->assertSame(
				$fixture['recipient_id'],
				(int)$conversation['sales_contact_id']
			);
			$this->assertSame(
				'EMAIL', $conversation['channel']
			);
			// Idempotent replay: same job, no duplicates.
			$replay = $service->queueInitialOutreach(
				$userId,
				$fixture['company_id'],
				$fixture['recipient_id'],
				'recipient-req-' . $i,
				null
			);
			$this->assertSame(
				$result['job']['sales_outreach_job_id'],
				$replay['job']['sales_outreach_job_id']
			);
			$this->assertSame(1, $this->outreachCount(
				'sales_leads', 'sales_company_id = $1',
				[$fixture['company_id']]
			));
			$this->assertSame(1, $this->outreachCount(
				'sales_conversations',
				'sales_contact_id = $1',
				[$fixture['recipient_id']]
			));
		}

		$agentCalls = 0;
		$agent = $this->createMock(AiSalesAgentClient::class);
		$agent->method('generateFirstOutreach')
			->willReturnCallback(
				function (array $context) use (&$agentCalls) {
					$agentCalls++;
					// The claimed job is PROCESSING while
					// the (mocked) AI runs.
					$processing = $this->outreachCount(
						'sales_outreach_jobs',
						"status = 'PROCESSING'",
						[]
					);
					$this->assertGreaterThanOrEqual(
						1, $processing
					);
					return SalesOutreachPolicy::templateDraft(
						$context
					) + ['model' => 'test-model'];
				}
			);
		$sender = $this->createMock(SalesEmailSender::class);
		$sender->expects($this->never())->method('send');
		$jobs = new \App\AiSales\SalesOutreachJobRepository(
			self::$connection
		);
		$messages = new SalesMessageService(
			new SalesMessageRepository(),
			new SalesConversationRepository(),
			new SalesLeadRepository(),
			new SalesCompanyRepository(),
			new SalesContactRepository(),
			$agent,
			$sender
		);
		$messages->setSuppressionProvider(
			static fn () => $jobs->suppressedEmails()
		);
		$processor = new \App\AiSales\SalesOutreachJobProcessor(
			$jobs, $messages
		);
		$stats = $processor->process(10);
		$this->assertSame(
			2, $stats['completed'], json_encode($stats)
		);
		$this->assertSame(
			0, $stats['failed'], json_encode($stats)
		);
		$this->assertSame(2, $agentCalls);

		foreach ($fixtures as $i => $fixture) {
			$job = $jobs->findForUser(
				(int)$queued[$i]['job']['sales_outreach_job_id'],
				$userId
			);
			$this->assertSame('COMPLETED', $job['status']);
			$this->assertSame(
				$fixture['company_id'],
				(int)$job['sales_company_id']
			);
			$this->assertSame(
				$fixture['recipient_id'],
				(int)$job['sales_contact_id']
			);
			$this->assertSame(
				$queued[$i]['conversation_id'],
				(int)$job['conversation_id']
			);
			$drafts = pg_fetch_all(pg_query_params(
				self::$connection,
				'SELECT * FROM sales_messages '
				. 'WHERE outreach_company_id = $1 '
				. "AND outreach_kind = 'INITIAL'",
				[$fixture['company_id']]
			)) ?: [];
			$this->assertCount(1, $drafts);
			$draft = $drafts[0];
			$this->assertSame(
				'PENDING_APPROVAL', $draft['status']
			);
			$this->assertSame(
				$fixture['recipient_id'],
				(int)$draft['outreach_recipient_contact_id']
			);
			$this->assertSame(
				(int)$job['sales_message_id'],
				(int)$draft['sales_message_id']
			);
			$snapshot = json_decode(
				(string)$draft['outreach_snapshot'], true
			);
			$this->assertEmpty(
				$snapshot['operator_confirmation']
			);
			$this->assertSame(
				$fixture['recipient_id'],
				(int)$snapshot['contact_id']
			);
			// Primaries untouched, recipient not promoted.
			$primaries = pg_fetch_all(pg_query_params(
				self::$connection,
				'SELECT sales_contact_id, is_primary '
				. 'FROM sales_contacts '
				. 'WHERE sales_company_id = $1 '
				. 'ORDER BY sales_contact_id',
				[$fixture['company_id']]
			)) ?: [];
			$this->assertSame(
				$fixture['primary_id'],
				(int)$primaries[0]['sales_contact_id']
			);
			$this->assertSame(
				't', $primaries[0]['is_primary']
			);
			$this->assertSame(
				'f', $primaries[1]['is_primary']
			);
		}
	}

	public function testInitialOutreachAtomicityAndPrerequisites(): void
	{
		$userId = $this->insertReturningId(
			"INSERT INTO users (name) VALUES ('Admin') "
			. "RETURNING user_id"
		);
		$service = \App\AiSales\SalesInitialOutreachService
			::makeDefault();

		// Missing qualification / incomplete contact search
		// block with canonical reasons and create nothing.
		foreach ([
			[['qualification_status' => null],
				'qualification_not_completed'],
			[['qualification_level' => 'LOW'],
				'qualification_level_insufficient'],
			[['contact_search_status' => 'SEARCHING'],
				'contact_search_not_completed'],
			[['qualification_reason' => null],
				'qualification_reason_missing'],
		] as $index => [$overrides, $reason]) {
			$fixture = $this->outreachRecipientFixture(
				'Blocked ' . $index, 'PHONE',
				'blocked' . $index . '@example.com',
				62, $overrides
			);
			try {
				$service->queueInitialOutreach(
					$userId, $fixture['company_id'],
					$fixture['recipient_id'],
					'blocked-' . $index, null
				);
				$this->fail('Blocked company queued: ' . $reason);
			} catch (Throwable $e) {
				$this->assertStringContainsString(
					$reason, $e->getMessage()
				);
			}
			$this->assertSame(0, $this->outreachCount(
				'sales_leads', 'sales_company_id = $1',
				[$fixture['company_id']]
			));
			$this->assertSame(0, $this->outreachCount(
				'sales_outreach_jobs',
				'sales_company_id = $1',
				[$fixture['company_id']]
			));
		}

		// Enqueue conflict rolls back lead + conversation.
		$first = $this->outreachRecipientFixture(
			'First Co', 'WHATSAPP', 'first@example.com'
		);
		$service->queueInitialOutreach(
			$userId, $first['company_id'],
			$first['recipient_id'], 'shared-key', null
		);
		$second = $this->outreachRecipientFixture(
			'Second Co', 'PHONE', 'second@example.com'
		);
		try {
			$service->queueInitialOutreach(
				$userId, $second['company_id'],
				$second['recipient_id'], 'shared-key', null
			);
			$this->fail('Request-key conflict was queued');
		} catch (Throwable $e) {
			$this->assertStringContainsString(
				'OUTREACH_REQUEST_CONFLICT', $e->getMessage()
			);
		}
		$this->assertSame(0, $this->outreachCount(
			'sales_leads', 'sales_company_id = $1',
			[$second['company_id']]
		));
		$this->assertSame(0, $this->outreachCount(
			'sales_conversations', 'sales_contact_id = $1',
			[$second['recipient_id']]
		));
		$this->assertSame(0, $this->outreachCount(
			'sales_outreach_jobs', 'sales_company_id = $1',
			[$second['company_id']]
		));

		// Enqueue failure (unknown user FK on the job)
		// rolls back the lead and conversation created in
		// the same transaction: no partial rows.
		$third = $this->outreachRecipientFixture(
			'Third Co', 'PHONE', 'third@example.com'
		);
		try {
			$service->queueInitialOutreach(
				999999, $third['company_id'],
				$third['recipient_id'], 'third-key', null
			);
			$this->fail('Enqueue failure was queued');
		} catch (Throwable $e) {
			$this->assertNotSame('', $e->getMessage());
		}
		$this->assertSame(0, $this->outreachCount(
			'sales_leads', 'sales_company_id = $1',
			[$third['company_id']]
		));
		$this->assertSame(0, $this->outreachCount(
			'sales_conversations', 'sales_contact_id = $1',
			[$third['recipient_id']]
		));
		$this->assertSame(0, $this->outreachCount(
			'sales_outreach_jobs', 'sales_company_id = $1',
			[$third['company_id']]
		));

		// Existing lead with a different primary and an
		// existing other-channel conversation for the
		// recipient: lead reused, EMAIL conversation
		// created beside the preserved WhatsApp history.
		$fourth = $this->outreachRecipientFixture(
			'Fourth Co', 'WHATSAPP', 'fourth@example.com'
		);
		$leadId = $this->insertReturningId(
			"INSERT INTO sales_leads (sales_company_id, "
			. "primary_contact_id) VALUES ("
			. $fourth['company_id'] . ", "
			. $fourth['primary_id'] . ") "
			. "RETURNING sales_lead_id"
		);
		$whatsappConversationId = $this->insertReturningId(
			"INSERT INTO sales_conversations (sales_lead_id, "
			. "sales_contact_id, channel) VALUES ("
			. $leadId . ", " . $fourth['recipient_id']
			. ", 'WHATSAPP') RETURNING conversation_id"
		);
		$result = $service->queueInitialOutreach(
			$userId, $fourth['company_id'],
			$fourth['recipient_id'], 'fourth-key', null
		);
		$this->assertSame($leadId, $result['sales_lead_id']);
		$this->assertFalse($result['lead_created']);
		$this->assertNotSame(
			$whatsappConversationId, $result['conversation_id']
		);
		$this->assertSame(2, $this->outreachCount(
			'sales_conversations', 'sales_lead_id = $1',
			[$leadId]
		));

		// Suppressed recipient: nothing created.
		$fifth = $this->outreachRecipientFixture(
			'Fifth Co', 'PHONE', 'fifth@example.com'
		);
		$jobs = new \App\AiSales\SalesOutreachJobRepository(
			self::$connection
		);
		$this->assertTrue($jobs->suppressEmail(
			'fifth@example.com', 'OPT_OUT',
			$fifth['company_id'], null, $userId
		));
		try {
			$service->queueInitialOutreach(
				$userId, $fifth['company_id'],
				$fifth['recipient_id'], 'fifth-key', null
			);
			$this->fail('Suppressed recipient was queued');
		} catch (Throwable $e) {
			$this->assertStringContainsString(
				'suppressed_opt_out', $e->getMessage()
			);
		}
		$this->assertSame(0, $this->outreachCount(
			'sales_leads', 'sales_company_id = $1',
			[$fifth['company_id']]
		));
	}

	public function testInitialOutreachConcurrentGenerateNoDuplicates(): void
	{
		$config = self::validateTestDatabaseConfig([
			'AI_SALES_PG_TESTS' => getenv('AI_SALES_PG_TESTS'),
			'AI_SALES_PG_HOST' => getenv('AI_SALES_PG_HOST'),
			'AI_SALES_PG_PORT' => getenv('AI_SALES_PG_PORT'),
			'AI_SALES_PG_DB' => getenv('AI_SALES_PG_DB'),
			'AI_SALES_PG_USER' => getenv('AI_SALES_PG_USER'),
			'AI_SALES_PG_PASSWORD' =>
				getenv('AI_SALES_PG_PASSWORD'),
		]);
		$dsn = 'host=' . self::escapeConnectionValue($config['host'])
			. ' port=' . self::escapeConnectionValue($config['port'])
			. ' dbname=' . self::escapeConnectionValue($config['dbname'])
			. ' user=' . self::escapeConnectionValue($config['user'])
			. ' password=' . self::escapeConnectionValue(
				$config['password']
			)
			. ' connect_timeout=5';
		$userId = $this->insertReturningId(
			"INSERT INTO users (name) VALUES ('Admin') "
			. "RETURNING user_id"
		);
		$fixture = $this->outreachRecipientFixture(
			'Concurrent Co', 'WHATSAPP',
			'concurrent@example.com'
		);
		$root = dirname(__DIR__, 3);
		$workerCode = str_replace(
			'__ROOT__',
			var_export($root, true),
			<<<'WORKER'
<?php
require __ROOT__ . '/vendor/autoload.php';
require __ROOT__ . '/public/logic/global_arrays.php';
require __ROOT__ . '/public/inc/functions.php';
$GLOBALS['sql'] = pg_connect(getenv('RECIPIENT_DSN'), PGSQL_CONNECT_FORCE_NEW);
if (!$GLOBALS['sql']) { fwrite(STDERR, "connect failed\n"); exit(2); }
$db = pg_fetch_result(pg_query($GLOBALS['sql'], 'SELECT current_database()'), 0, 0);
if ($db !== 'allstockcontrol_test') { fwrite(STDERR, "wrong db\n"); exit(2); }
pg_query($GLOBALS['sql'], "SET statement_timeout = '25s'");
pg_query($GLOBALS['sql'], "SET lock_timeout = '20s'");
file_put_contents(getenv('RECIPIENT_PID_FILE'), (string)pg_fetch_result(pg_query($GLOBALS['sql'], 'SELECT pg_backend_pid()'), 0, 0));
try {
	$result = App\AiSales\SalesInitialOutreachService::makeDefault()
		->queueInitialOutreach(
			(int)getenv('RECIPIENT_USER_ID'),
			(int)getenv('RECIPIENT_COMPANY_ID'),
			(int)getenv('RECIPIENT_CONTACT_ID'),
			(string)getenv('RECIPIENT_KEY'),
			null
		);
	echo $result['job']['sales_outreach_job_id']
		. ':' . $result['sales_lead_id']
		. ':' . $result['conversation_id'];
} catch (Throwable $e) {
	fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n");
	exit(3);
}
WORKER
		);
		$worker = tempnam(sys_get_temp_dir(), 'recipientworker-');
		$this->assertNotFalse($worker);
		$this->assertNotFalse(
			file_put_contents($worker, $workerCode)
		);
		$holder = self::connect();
		$processes = [];
		try {
			// Hold the per-company recipient lock so both
			// real Generate calls queue on 6959.
			$held = pg_query_params(
				$holder,
				'SELECT pg_advisory_lock(6959, $1)',
				[$fixture['company_id']]
			);
			$this->assertNotFalse($held);
			foreach (['first', 'second'] as $mode) {
				$outFile = tempnam(
					sys_get_temp_dir(), 'recipientout-'
				);
				$errFile = tempnam(
					sys_get_temp_dir(), 'recipienterr-'
				);
				$this->assertNotFalse($outFile);
				$this->assertNotFalse($errFile);
				$env = array_merge(getenv() ?: [], [
					'RECIPIENT_DSN' => $dsn,
					'RECIPIENT_PID_FILE' =>
						$worker . '-' . $mode . '.pid',
					'RECIPIENT_USER_ID' => (string)$userId,
					'RECIPIENT_COMPANY_ID' =>
						(string)$fixture['company_id'],
					'RECIPIENT_CONTACT_ID' =>
						(string)$fixture['recipient_id'],
					'RECIPIENT_KEY' => 'concurrent-' . $mode,
				]);
				$process = proc_open(
					[PHP_BINARY, $worker],
					[
						0 => ['file', '/dev/null', 'r'],
						1 => ['file', $outFile, 'w'],
						2 => ['file', $errFile, 'w'],
					],
					$pipes, null, $env
				);
				$this->assertIsResource($process);
				$processes[$mode] = [
					'process' => $process,
					'out' => $outFile,
					'err' => $errFile,
					'exit' => null,
				];
			}
			// Both workers wait on advisory 6959 for this
			// company before either creates anything.
			$deadline = microtime(true) + 15;
			$waiting = 0;
			while (microtime(true) < $deadline) {
				$waiting = $this->outreachCount(
					'pg_locks',
					"locktype = 'advisory' AND classid = 6959 "
					. 'AND objid = $1 AND objsubid = 2 '
					. 'AND granted = FALSE',
					[$fixture['company_id']]
				);
				if ($waiting >= 2) {
					break;
				}
				usleep(50000);
			}
			$this->assertGreaterThanOrEqual(
				2, $waiting,
				'Both Generate workers must wait on 6959; '
				. 'errors: '
				. implode(' | ', array_map(
					static fn (array $info): string =>
						(string)@file_get_contents($info['err']),
					$processes
				))
			);
			pg_query_params(
				$holder,
				'SELECT pg_advisory_unlock(6959, $1)',
				[$fixture['company_id']]
			);
			foreach ($processes as $mode => &$info) {
				$deadline = microtime(true) + 25;
				while (microtime(true) < $deadline) {
					$status = proc_get_status($info['process']);
					if (!$status['running']) {
						$info['exit'] = $status['exitcode'];
						break;
					}
					usleep(50000);
				}
				$this->assertSame(
					0, $info['exit'],
					(string)file_get_contents($info['err'])
				);
			}
			unset($info);
			$outputs = array_map(
				static fn (array $info): string =>
					trim((string)file_get_contents($info['out'])),
				$processes
			);
			$this->assertSame(
				$outputs['first'], $outputs['second']
			);
			$this->assertSame(1, $this->outreachCount(
				'sales_leads', 'sales_company_id = $1',
				[$fixture['company_id']]
			));
			$this->assertSame(1, $this->outreachCount(
				'sales_conversations',
				'sales_contact_id = $1',
				[$fixture['recipient_id']]
			));
			$this->assertSame(1, $this->outreachCount(
				'sales_outreach_jobs',
				'sales_company_id = $1',
				[$fixture['company_id']]
			));
		} finally {
			@pg_query_params(
				$holder,
				'SELECT pg_advisory_unlock(6959, $1)',
				[$fixture['company_id']]
			);
			pg_close($holder);
			foreach ($processes as $info) {
				if (is_resource($info['process'])) {
					$status = proc_get_status($info['process']);
					if ($status['running']) {
						proc_terminate($info['process']);
					}
					proc_close($info['process']);
				}
				@unlink($info['out']);
				@unlink($info['err']);
			}
			@unlink($worker);
			@unlink($worker . '-first.pid');
			@unlink($worker . '-second.pid');
		}
	}

}
