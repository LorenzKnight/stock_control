<?php

use App\AiSales\SalesCompanyRepository;
use App\AiSales\SalesContactRepository;
use App\AiSales\SalesConversationRepository;
use App\AiSales\SalesEmailSender;
use App\AiSales\SalesFollowUpPolicy;
use App\AiSales\SalesFollowUpService;
use App\AiSales\SalesLeadRepository;
use App\AiSales\SalesMessageRepository;
use App\AiSales\SalesMessageService;
use App\AiSales\SalesOutreachJobProcessor;
use App\AiSales\SalesOutreachJobRepository;
use App\AiSales\SalesOutreachPolicy;
use PHPUnit\Framework\TestCase;

/**
 * Phase 5C-1 deterministic commercial follow-up
 * scheduling against real PostgreSQL. SMTP is mocked
 * and must never be invoked by scheduling/generation;
 * no AI provider is involved at all.
 */
final class SalesFollowUpSchedulingPostgresTest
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
			. 'sales_ai_draft_jobs, sales_outreach_jobs, '
			. 'sales_messages, sales_activities, '
			. 'sales_conversations, sales_leads, '
			. 'sales_contacts, sales_companies, users '
			. 'CASCADE'
		);
		$this->assertNotFalse(
			$result,
			pg_last_error(self::$connection)
		);
		$GLOBALS['sql'] = self::$connection;
		pg_query(
			self::$connection,
			'SELECT pg_advisory_unlock_all()'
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

	// Note: setUp truncates without RESTART IDENTITY;
	// other suites may leak advisory send locks for
	// low message ids, and fresh ids avoid collisions.
	private function query(string $sql, array $params = [])
	{
		$result = $params === []
			? pg_query(self::$connection, $sql)
			: pg_query_params(
				self::$connection, $sql, $params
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
			$this->query($sql, $params), 0, 0
		);
	}

	private function row(string $sql, array $params = []): array
	{
		return pg_fetch_assoc(
			$this->query($sql, $params)
		) ?: [];
	}

	/**
	 * Company + verified contact + lead + conversation
	 * + a sent INITIAL anchor with delivery evidence
	 * $sentDaysAgo days in the past (UTC).
	 *
	 * @return array<string,int|string>
	 */
	private function seed(
		float $sentDaysAgo = 6,
		string $language = 'es',
		string $email = 'buyer@example.com'
	): array {
		$companyId = (int)$this->scalar(
			"INSERT INTO sales_companies
				(company_name, language)
			 VALUES ('Rodasi', $1)
			 RETURNING sales_company_id",
			[$language]
		);
		$provenance = json_encode([
			'email' => [
				'verification_status' =>
					'OFFICIAL_PUBLISHED',
				'value' => $email,
			],
		]);
		$contactId = (int)$this->scalar(
			'INSERT INTO sales_contacts
				(sales_company_id, email, first_name,
				 is_primary, language,
				 verification_status, channel_provenance)
			 VALUES ($1, $2, \'Ana\', TRUE, $3,
				 \'OFFICIAL_PUBLISHED\', $4::jsonb)
			 RETURNING sales_contact_id',
			[$companyId, $email, $language, $provenance]
		);
		$leadId = (int)$this->scalar(
			"INSERT INTO sales_leads
				(sales_company_id, primary_contact_id,
				 stage, language)
			 VALUES ($1, $2, 'CONTACTED', $3)
			 RETURNING sales_lead_id",
			[$companyId, $contactId, $language]
		);
		$conversationId = (int)$this->scalar(
			"INSERT INTO sales_conversations
				(sales_lead_id, sales_contact_id,
				 channel, status)
			 VALUES ($1, $2, 'EMAIL', 'WAITING_REPLY')
			 RETURNING conversation_id",
			[$leadId, $contactId]
		);
		$company = $this->row(
			'SELECT * FROM sales_companies
			 WHERE sales_company_id = $1',
			[$companyId]
		);
		$contact = $this->row(
			'SELECT * FROM sales_contacts
			 WHERE sales_contact_id = $1',
			[$contactId]
		);
		$snapshot = SalesOutreachPolicy::snapshot(
			$company, $contact, $language, 'test-model'
		);
		$sentAt = gmdate(
			'Y-m-d H:i:s',
			time() - (int)($sentDaysAgo * 86400)
		);
		$anchorId = (int)$this->scalar(
			"INSERT INTO sales_messages
				(conversation_id, direction, sender_type,
				 subject, message, provider_message_id,
				 status, approved, sent_at,
				 smtp_accepted_at, outreach_kind,
				 outreach_snapshot, outreach_language,
				 outreach_recipient_contact_id,
				 outreach_company_id, outreach_channel,
				 outreach_snapshot_hash, updated_at)
			 VALUES ($1, 'OUTBOUND', 'AI',
				 'Control de inventario para Rodasi',
				 'Hola, mensaje inicial.',
				 '<initial-1@example.com>',
				 'SENT', TRUE, $2::timestamp,
				 $2::timestamp, 'INITIAL',
				 $3::jsonb, $4, $5, $6, 'EMAIL', $7,
				 $2::timestamp)
			 RETURNING sales_message_id",
			[
				$conversationId, $sentAt,
				json_encode($snapshot), $language,
				$contactId, $companyId, $snapshot['hash'],
			]
		);
		return [
			'company' => $companyId,
			'contact' => $contactId,
			'lead' => $leadId,
			'conversation' => $conversationId,
			'anchor' => $anchorId,
			'email' => $email,
			'sent_at' => $sentAt,
		];
	}

	private function service(
		?SalesEmailSender $sender = null
	): SalesMessageService {
		return new SalesMessageService(
			new SalesMessageRepository(),
			new SalesConversationRepository(),
			new SalesLeadRepository(),
			new SalesCompanyRepository(),
			new SalesContactRepository(),
			null,
			$sender,
			static fn (int $id): bool => $id === 1
		);
	}

	private function processor(): SalesOutreachJobProcessor
	{
		return new SalesOutreachJobProcessor(
			new SalesOutreachJobRepository(),
			$this->service()
		);
	}

	private function confirmation(array $seed): array
	{
		$company = $this->row(
			'SELECT * FROM sales_companies
			 WHERE sales_company_id = $1',
			[$seed['company']]
		);
		$contact = $this->row(
			'SELECT * FROM sales_contacts
			 WHERE sales_contact_id = $1',
			[$seed['contact']]
		);
		return SalesOutreachPolicy::operatorConfirmation(
			1, $company, $contact, true
		);
	}

	/** Schedule + sweep + generate; returns draft id. */
	private function preparedDraft(array $seed): int
	{
		$job = (new SalesFollowUpService())
			->scheduleForAnchor((int)$seed['anchor'], 1);
		$stats = $this->processor()->process(5);
		$this->assertSame([], $stats['errors']);
		$draftId = (int)$this->scalar(
			'SELECT sales_message_id FROM sales_outreach_jobs
			 WHERE sales_outreach_job_id = $1',
			[$job['sales_outreach_job_id']]
		);
		$this->assertGreaterThan(0, $draftId);
		return $draftId;
	}

	public function testScheduleDueGenerationNoAutoApproveSend(): void
	{
		$seed = $this->seed(6);
		$service = new SalesFollowUpService();
		$job = $service->scheduleForAnchor(
			(int)$seed['anchor'], 1
		);
		$this->assertTrue($job['created']);
		$this->assertSame('SCHEDULED', $job['status']);
		$this->assertSame(1, $job['sequence_step']);
		// Due exactly 5 calendar days after the send.
		$expectedDue = SalesFollowUpPolicy::dueAt(
			1, (string)$seed['sent_at']
		)->format('Y-m-d H:i:s');
		$this->assertStringStartsWith(
			$expectedDue,
			gmdate(
				'Y-m-d H:i:s',
				strtotime((string)$job['due_at'])
			)
		);
		// Idempotent re-schedule returns the same job.
		$again = $service->scheduleForAnchor(
			(int)$seed['anchor'], 1
		);
		$this->assertFalse($again['created']);
		$this->assertSame(
			$job['sales_outreach_job_id'],
			$again['sales_outreach_job_id']
		);
		$this->assertSame(1, (int)$this->scalar(
			"SELECT COUNT(*) FROM sales_outreach_jobs
			 WHERE kind = 'FOLLOW_UP'"
		));
		// Worker sweep promotes and prepares the draft;
		// SMTP/AI are never involved, nothing approved.
		$sender = $this->createMock(SalesEmailSender::class);
		$sender->expects($this->never())->method('send');
		$processor = new SalesOutreachJobProcessor(
			new SalesOutreachJobRepository(),
			$this->service($sender)
		);
		$stats = $processor->process(5);
		$this->assertSame(1, $stats['follow_up_promoted']);
		$this->assertSame(1, $stats['completed']);
		$draft = $this->row(
			"SELECT * FROM sales_messages
			 WHERE outreach_kind = 'FOLLOW_UP'"
		);
		$this->assertSame(
			'PENDING_APPROVAL', $draft['status']
		);
		$this->assertSame('f', $draft['approved']);
		$this->assertSame(
			SalesFollowUpPolicy::TEMPLATE_MODEL,
			$draft['ai_model']
		);
		$this->assertStringContainsString(
			'mi correo anterior del '
			. substr((string)$seed['sent_at'], 0, 10),
			(string)$draft['message']
		);
		$this->assertSame('COMPLETED', $this->scalar(
			'SELECT status FROM sales_outreach_jobs
			 WHERE sales_outreach_job_id = $1',
			[$job['sales_outreach_job_id']]
		));
		// Audit trail exists.
		$this->assertSame(2, (int)$this->scalar(
			"SELECT COUNT(*) FROM sales_activities
			 WHERE activity_type IN (
			     'follow_up_scheduled',
			     'follow_up_draft_prepared'
			 )"
		));
	}

	public function testIntervalNotElapsedDoesNotGenerate(): void
	{
		$seed = $this->seed(4);
		$job = (new SalesFollowUpService())
			->scheduleForAnchor((int)$seed['anchor'], 1);
		$stats = $this->processor()->process(5);
		$this->assertSame(0, $stats['follow_up_promoted']);
		$this->assertSame(0, $stats['completed']);
		$this->assertSame('SCHEDULED', $this->scalar(
			'SELECT status FROM sales_outreach_jobs
			 WHERE sales_outreach_job_id = $1',
			[$job['sales_outreach_job_id']]
		));
		$this->assertSame(0, (int)$this->scalar(
			"SELECT COUNT(*) FROM sales_messages
			 WHERE outreach_kind = 'FOLLOW_UP'"
		));
	}

	public function testUnsentLegacyAndUncertainNeverSchedule(): void
	{
		$seed = $this->seed(6);
		// Approved but unsent anchor.
		$this->query(
			"UPDATE sales_messages
			 SET status = 'APPROVED', sent_at = NULL,
			     smtp_accepted_at = NULL
			 WHERE sales_message_id = $1",
			[$seed['anchor']]
		);
		try {
			(new SalesFollowUpService())->scheduleForAnchor(
				(int)$seed['anchor'], 1
			);
			$this->fail('unsent anchor scheduled');
		} catch (RuntimeException $e) {
			$this->assertStringContainsString(
				'anchor_not_sent', $e->getMessage()
			);
		}
		// Legacy SENT without SMTP evidence.
		$this->query(
			"UPDATE sales_messages
			 SET status = 'SENT',
			     sent_at = NOW() - INTERVAL '6 days',
			     smtp_accepted_at = NULL
			 WHERE sales_message_id = $1",
			[$seed['anchor']]
		);
		try {
			(new SalesFollowUpService())->scheduleForAnchor(
				(int)$seed['anchor'], 1
			);
			$this->fail('legacy anchor scheduled');
		} catch (RuntimeException $e) {
			$this->assertStringContainsString(
				'anchor_evidence_missing', $e->getMessage()
			);
		}
		// Unresolved SEND_UNCERTAIN in the conversation.
		$this->query(
			"UPDATE sales_messages
			 SET smtp_accepted_at = sent_at
			 WHERE sales_message_id = $1",
			[$seed['anchor']]
		);
		$this->query(
			"INSERT INTO sales_messages
				(conversation_id, direction, sender_type,
				 subject, message, status)
			 VALUES ($1, 'OUTBOUND', 'AI', 'x', 'y',
				 'SEND_UNCERTAIN')",
			[$seed['conversation']]
		);
		try {
			(new SalesFollowUpService())->scheduleForAnchor(
				(int)$seed['anchor'], 1
			);
			$this->fail('uncertain conversation scheduled');
		} catch (RuntimeException $e) {
			$this->assertStringContainsString(
				'send_uncertain_unresolved',
				$e->getMessage()
			);
		}
		$this->assertSame(0, (int)$this->scalar(
			"SELECT COUNT(*) FROM sales_outreach_jobs
			 WHERE kind = 'FOLLOW_UP'"
		));
	}

	public function testNoHistoricalEnrollment(): void
	{
		$this->seed(30);
		$stats = $this->processor()->process(5);
		$this->assertSame(0, $stats['processed']);
		$this->assertSame(0, (int)$this->scalar(
			"SELECT COUNT(*) FROM sales_outreach_jobs
			 WHERE kind = 'FOLLOW_UP'"
		));
	}

	public function testReplyCancelsScheduledAndPreparedDraft(): void
	{
		$seed = $this->seed(6);
		$draftId = $this->preparedDraft($seed);
		// Approve first: reply must invalidate approval.
		$repo = new SalesMessageRepository();
		$draft = $repo->findById($draftId);
		$this->service()->approveMessage(
			$draftId, 1, (string)$draft['updated_at'],
			$this->confirmation($seed)
		);
		$this->assertSame('APPROVED', $this->scalar(
			'SELECT status FROM sales_messages
			 WHERE sales_message_id = $1',
			[$draftId]
		));
		$this->service()->receiveMessage(
			(int)$seed['conversation'],
			'Gracias, me interesa.',
			'Re: Control de inventario para Rodasi',
			'<reply-1@example.com>'
		);
		$job = $this->row(
			"SELECT * FROM sales_outreach_jobs
			 WHERE kind = 'FOLLOW_UP'"
		);
		$this->assertSame('CANCELLED', $job['status']);
		$this->assertSame(
			'commercial_reply_received',
			$job['cancellation_reason']
		);
		$row = $this->row(
			'SELECT status, approved FROM sales_messages
			 WHERE sales_message_id = $1',
			[$draftId]
		);
		$this->assertSame('PENDING_APPROVAL', $row['status']);
		$this->assertSame('f', $row['approved']);
		// Re-approval and send are blocked; SMTP never.
		$sender = $this->createMock(SalesEmailSender::class);
		$sender->expects($this->never())->method('send');
		$fresh = $repo->findById($draftId);
		try {
			$this->service($sender)->approveMessage(
				$draftId, 1, (string)$fresh['updated_at'],
				$this->confirmation($seed)
			);
			$this->fail('cancelled draft approved');
		} catch (Throwable $e) {
			$this->assertStringContainsString(
				'FOLLOW_UP_INELIGIBLE', $e->getMessage()
			);
		}
	}

	public function testHoldAndSuppressionCancel(): void
	{
		$seed = $this->seed(6);
		(new SalesFollowUpService())->scheduleForAnchor(
			(int)$seed['anchor'], 1
		);
		$holds = new \App\AiSales\SalesCommunicationHoldRepository();
		$holds->createHold(
			(string)$seed['email'],
			'OPT_OUT_PENDING_REVIEW',
			null,
			(int)$seed['company'],
			(int)$seed['contact'],
			1
		);
		$job = $this->row(
			"SELECT * FROM sales_outreach_jobs
			 WHERE kind = 'FOLLOW_UP'"
		);
		$this->assertSame('CANCELLED', $job['status']);
		$this->assertSame(
			'opt_out_hold', $job['cancellation_reason']
		);

		$this->setUp();
		$seed = $this->seed(6);
		$this->preparedDraft($seed);
		$ok = (new SalesOutreachJobRepository())
			->suppressEmail(
				(string)$seed['email'], 'OPT_OUT',
				(int)$seed['company'],
				(int)$seed['contact'], 1
			);
		$this->assertTrue($ok);
		$job = $this->row(
			"SELECT * FROM sales_outreach_jobs
			 WHERE kind = 'FOLLOW_UP'"
		);
		$this->assertSame('CANCELLED', $job['status']);
		$this->assertSame(
			'suppressed_opt_out',
			$job['cancellation_reason']
		);
	}

	public function testIdentityChangeAndClosureCancelOnSweep(): void
	{
		$seed = $this->seed(6);
		(new SalesFollowUpService())->scheduleForAnchor(
			(int)$seed['anchor'], 1
		);
		$this->query(
			"UPDATE sales_contacts
			 SET email = 'other@example.com'
			 WHERE sales_contact_id = $1",
			[$seed['contact']]
		);
		$sweep = (new SalesFollowUpService())->sweep();
		$this->assertSame(1, $sweep['cancelled']);
		$this->assertSame(
			'identity_changed',
			$this->scalar(
				"SELECT cancellation_reason
				 FROM sales_outreach_jobs
				 WHERE kind = 'FOLLOW_UP'"
			)
		);

		$this->setUp();
		$seed = $this->seed(6);
		(new SalesFollowUpService())->scheduleForAnchor(
			(int)$seed['anchor'], 1
		);
		$this->query(
			"UPDATE sales_conversations
			 SET status = 'CLOSED'
			 WHERE conversation_id = $1",
			[$seed['conversation']]
		);
		$sweep = (new SalesFollowUpService())->sweep();
		$this->assertSame(1, $sweep['cancelled']);
		$this->assertSame(
			'conversation_closed',
			$this->scalar(
				"SELECT cancellation_reason
				 FROM sales_outreach_jobs
				 WHERE kind = 'FOLLOW_UP'"
			)
		);
	}

	public function testPendingReviewInboundCancelsOnSweep(): void
	{
		$seed = $this->seed(6);
		(new SalesFollowUpService())->scheduleForAnchor(
			(int)$seed['anchor'], 1
		);
		$this->query(
			"INSERT INTO sales_inbound_events
				(mailbox_key, uidvalidity, uid,
				 from_email, classification,
				 review_status, conversation_id)
			 VALUES ('INBOX', 1, 42, $1, 'AMBIGUOUS',
				 'PENDING_REVIEW', $2)",
			[$seed['email'], $seed['conversation']]
		);
		$sweep = (new SalesFollowUpService())->sweep();
		$this->assertSame(1, $sweep['cancelled']);
		$this->assertSame(
			'inbound_pending_review',
			$this->scalar(
				"SELECT cancellation_reason
				 FROM sales_outreach_jobs
				 WHERE kind = 'FOLLOW_UP'"
			)
		);
	}

	public function testApproveSendSchedulesStepTwoThenMax(): void
	{
		$seed = $this->seed(6);
		$draftId = $this->preparedDraft($seed);
		$repo = new SalesMessageRepository();
		$draft = $repo->findById($draftId);
		$sender = $this->createMock(SalesEmailSender::class);
		$sender->expects($this->once())->method('send')
			->willReturnCallback(
				function (
					$to, $subject, $body,
					$inReplyTo, $references, $messageId
				) use ($seed): array {
					$this->assertSame($seed['email'], $to);
					// Threaded onto the exact anchor.
					$this->assertSame(
						'<initial-1@example.com>',
						$inReplyTo
					);
					return [
						'provider_message_id' => $messageId,
					];
				}
			);
		$service = $this->service($sender);
		$service->approveMessage(
			$draftId, 1, (string)$draft['updated_at'],
			$this->confirmation($seed)
		);
		$approved = $repo->findById($draftId);
		$result = $service->sendMessage(
			$draftId, (string)$approved['updated_at']
		);
		$this->assertSame($draftId, $result['sales_message_id']);
		$this->assertSame('SENT', $this->scalar(
			'SELECT status FROM sales_messages
			 WHERE sales_message_id = $1',
			[$draftId]
		));
		// Step 2 auto-scheduled from the real send, due
		// 7 days later; nothing else was sent.
		$step2 = $this->row(
			"SELECT * FROM sales_outreach_jobs
			 WHERE kind = 'FOLLOW_UP'
			   AND sequence_step = 2"
		);
		$this->assertSame('SCHEDULED', $step2['status']);
		$this->assertSame(
			$draftId, (int)$step2['anchor_message_id']
		);
		$sentAt = (string)$this->scalar(
			'SELECT sent_at FROM sales_messages
			 WHERE sales_message_id = $1',
			[$draftId]
		);
		$expected = SalesFollowUpPolicy::dueAt(2, $sentAt)
			->format('Y-m-d H:i:s');
		$this->assertStringStartsWith(
			$expected,
			gmdate(
				'Y-m-d H:i:s',
				strtotime((string)$step2['due_at'])
			)
		);
	}

	public function testEditInvalidatesApprovalAndCancelledEditBlocked(): void
	{
		$seed = $this->seed(6);
		$draftId = $this->preparedDraft($seed);
		$repo = new SalesMessageRepository();
		$draft = $repo->findById($draftId);
		$this->service()->approveMessage(
			$draftId, 1, (string)$draft['updated_at'],
			$this->confirmation($seed)
		);
		$approved = $repo->findById($draftId);
		$edited = $repo->editDraft(
			$draftId,
			(string)$approved['message'],
			(string)$approved['updated_at'],
			(string)$approved['subject']
		);
		$this->assertTrue($edited);
		$row = $this->row(
			'SELECT status, approved,
			        outreach_approved_hash
			 FROM sales_messages
			 WHERE sales_message_id = $1',
			[$draftId]
		);
		$this->assertSame('PENDING_APPROVAL', $row['status']);
		$this->assertSame('f', $row['approved']);
		$this->assertNull($row['outreach_approved_hash']);
		// Cancel, then editing must fail at repository.
		$jobId = (int)$this->scalar(
			"SELECT sales_outreach_job_id
			 FROM sales_outreach_jobs
			 WHERE kind = 'FOLLOW_UP'"
		);
		$this->assertTrue(
			(new SalesFollowUpService())->cancelJob(
				$jobId, 'operator_cancelled', 1
			)
		);
		$fresh = $repo->findById($draftId);
		$this->assertFalse($repo->editDraft(
			$draftId,
			(string)$fresh['message'],
			(string)$fresh['updated_at'],
			(string)$fresh['subject']
		));
	}

	public function testCancelVersusClaimFencesWorker(): void
	{
		$seed = $this->seed(6);
		$job = (new SalesFollowUpService())
			->scheduleForAnchor((int)$seed['anchor'], 1);
		(new SalesFollowUpService())->sweep();
		$claimed = (new SalesOutreachJobRepository())
			->claimNext();
		$this->assertNotNull($claimed);
		$this->assertSame(
			(int)$job['sales_outreach_job_id'],
			(int)$claimed['sales_outreach_job_id']
		);
		// Cancellation wins over the in-flight claim.
		$this->assertTrue(
			(new SalesFollowUpService())->cancelJob(
				(int)$job['sales_outreach_job_id'],
				'operator_cancelled', 1
			)
		);
		try {
			(new SalesFollowUpService())->generateDraftForJob(
				$claimed,
				(string)$claimed['claim_token']
			);
			$this->fail('fenced worker generated a draft');
		} catch (
			\App\AiSales\DraftGenerationDefinitiveException $e
		) {
			$this->assertStringContainsString(
				'FENCED', $e->getMessage()
			);
		}
		$this->assertSame(0, (int)$this->scalar(
			"SELECT COUNT(*) FROM sales_messages
			 WHERE outreach_kind = 'FOLLOW_UP'"
		));
	}

	public function testStaleClaimRecoveryIsBounded(): void
	{
		$seed = $this->seed(6);
		$job = (new SalesFollowUpService())
			->scheduleForAnchor((int)$seed['anchor'], 1);
		(new SalesFollowUpService())->sweep();
		$jobs = new SalesOutreachJobRepository();
		$claimed = $jobs->claimNext();
		$this->assertNotNull($claimed);
		// Worker died: stale claim below cap requeues.
		$this->query(
			"UPDATE sales_outreach_jobs
			 SET claimed_at =
			     CURRENT_TIMESTAMP - INTERVAL '1 hour'
			 WHERE sales_outreach_job_id = $1",
			[$job['sales_outreach_job_id']]
		);
		$reclaimed = $jobs->claimNext();
		$this->assertNotNull($reclaimed);
		$this->assertSame(
			2, (int)$reclaimed['attempts']
		);
		// At the cap, a stale claim fails terminally.
		$this->query(
			"UPDATE sales_outreach_jobs
			 SET attempts = 3,
			     claimed_at =
			         CURRENT_TIMESTAMP - INTERVAL '1 hour'
			 WHERE sales_outreach_job_id = $1",
			[$job['sales_outreach_job_id']]
		);
		$this->assertNull($jobs->claimNext());
		$this->assertSame('FAILED', $this->scalar(
			'SELECT status FROM sales_outreach_jobs
			 WHERE sales_outreach_job_id = $1',
			[$job['sales_outreach_job_id']]
		));
	}

	public function testTemplatesGeneratedInAllLanguages(): void
	{
		$expected = [
			'es' => 'mi correo anterior del',
			'en' => 'my previous email of',
			'sv' => 'mitt tidigare mejl den',
		];
		foreach ($expected as $language => $needle) {
			$this->setUp();
			$seed = $this->seed(6, $language);
			$draftId = $this->preparedDraft($seed);
			$body = (string)$this->scalar(
				'SELECT message FROM sales_messages
				 WHERE sales_message_id = $1',
				[$draftId]
			);
			$this->assertStringContainsString(
				$needle, $body, $language
			);
			$this->assertStringNotContainsString(
				'{{', $body
			);
		}
	}

	public function testConcurrentSchedulersCreateOneJob(): void
	{
		$seed = $this->seed(6);
		$script = tempnam(
			sys_get_temp_dir(), 'followup-schedule-'
		) . '.php';
		$root = dirname(__DIR__, 3);
		file_put_contents($script, '<?php
			require ' . var_export(
				$root . '/vendor/autoload.php', true
			) . ';
			require ' . var_export(
				$root . '/tests/bootstrap.php', true
			) . ';
			$GLOBALS["sql"] = pg_connect(
				"host=" . getenv("AI_SALES_PG_HOST")
				. " port=" . getenv("AI_SALES_PG_PORT")
				. " dbname=" . getenv("AI_SALES_PG_DB")
				. " user=" . getenv("AI_SALES_PG_USER")
				. " password=" . getenv(
					"AI_SALES_PG_PASSWORD"
				)
			);
			$job = (new App\AiSales\SalesFollowUpService())
				->scheduleForAnchor(
					(int)$argv[1], 1
				);
			echo $job["sales_outreach_job_id"];
		');
		try {
			$processes = [];
			foreach ([1, 2] as $i) {
				$processes[] = proc_open(
					[PHP_BINARY, $script,
					 (string)$seed['anchor']],
					[1 => ['pipe', 'w'],
					 2 => ['pipe', 'w']],
					$pipes
				);
				$allPipes[] = $pipes;
			}
			$outputs = [];
			foreach ($processes as $i => $process) {
				$outputs[] = trim(stream_get_contents(
					$allPipes[$i][1]
				));
				$errors = stream_get_contents(
					$allPipes[$i][2]
				);
				fclose($allPipes[$i][1]);
				fclose($allPipes[$i][2]);
				$this->assertSame(
					0, proc_close($process), $errors
				);
			}
			$this->assertSame($outputs[0], $outputs[1]);
			$this->assertSame(1, (int)$this->scalar(
				"SELECT COUNT(*) FROM sales_outreach_jobs
				 WHERE kind = 'FOLLOW_UP'"
			));
		} finally {
			@unlink($script);
		}
	}

	public function testRescheduleAfterOperatorCancel(): void
	{
		$seed = $this->seed(6);
		$service = new SalesFollowUpService();
		$job = $service->scheduleForAnchor(
			(int)$seed['anchor'], 1
		);
		$this->assertTrue($service->cancelJob(
			(int)$job['sales_outreach_job_id'],
			'operator_cancelled', 1
		));
		// Same operator, same anchor/step: a deliberate
		// re-schedule is a new generation, not a
		// duplicate of the cancelled job.
		$again = $service->scheduleForAnchor(
			(int)$seed['anchor'], 1
		);
		$this->assertTrue($again['created']);
		$this->assertNotSame(
			$job['sales_outreach_job_id'],
			$again['sales_outreach_job_id']
		);
		$this->assertSame('SCHEDULED', $again['status']);
		$this->assertSame(2, (int)$this->scalar(
			"SELECT COUNT(*) FROM sales_outreach_jobs
			 WHERE kind = 'FOLLOW_UP'"
		));
	}

	public function testMigration011IsIdempotentOnDumpSchema(): void
	{
		$migration = file_get_contents(
			dirname(__DIR__, 3)
			. '/.conf/postgresql/migrations/'
			. '011_ai_sales_follow_up_scheduling.sql'
		);
		$this->assertNotFalse($migration);
		// Re-applying on the convergent dump schema must
		// succeed (additive, IF NOT EXISTS / re-added
		// checks) and keep the unique indexes.
		$this->assertNotFalse(
			pg_query(self::$connection, $migration),
			pg_last_error(self::$connection)
		);
		$this->assertSame(1, (int)$this->scalar(
			"SELECT COUNT(*) FROM pg_indexes
			 WHERE indexname =
			     'idx_sales_outreach_jobs_follow_up_step_unique'"
		));
		$this->assertSame(1, (int)$this->scalar(
			"SELECT COUNT(*) FROM pg_indexes
			 WHERE indexname =
			     'idx_sales_outreach_jobs_follow_up_due'"
		));
	}
}
