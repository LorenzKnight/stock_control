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
		$providerId = $email === 'buyer@example.com'
			? '<initial-1@example.com>'
			: '<initial-' . md5($email) . '@example.com>';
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
				 $8,
				 'SENT', TRUE, $2::timestamp,
				 $2::timestamp, 'INITIAL',
				 $3::jsonb, $4, $5, $6, 'EMAIL', $7,
				 $2::timestamp)
			 RETURNING sales_message_id",
			[
				$conversationId, $sentAt,
				json_encode($snapshot), $language,
				$contactId, $companyId, $snapshot['hash'],
				$providerId,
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
			'SELECT status, approved,
			        follow_up_terminal_reason
			 FROM sales_messages
			 WHERE sales_message_id = $1',
			[$draftId]
		);
		// Terminal representation: DISCARDED with the
		// cancellation reason preserved, never reopened
		// as an approvable PENDING_APPROVAL draft.
		$this->assertSame('DISCARDED', $row['status']);
		$this->assertSame('f', $row['approved']);
		$this->assertSame(
			'commercial_reply_received',
			$row['follow_up_terminal_reason']
		);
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
				'Only messages pending approval',
				$e->getMessage()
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
		$this->assertSame(1, (int)$this->scalar(
			"SELECT COUNT(*) FROM information_schema.columns
			 WHERE table_name = 'sales_messages'
			   AND column_name =
			       'follow_up_terminal_reason'"
		));
		$this->assertSame(1, (int)$this->scalar(
			"SELECT COUNT(*) FROM pg_constraint
			 WHERE conname =
			     'sales_messages_follow_up_terminal_shape'"
		));
	}

	private function jobRow(int $step = 1): array
	{
		return $this->row(
			"SELECT * FROM sales_outreach_jobs
			 WHERE kind = 'FOLLOW_UP'
			   AND sequence_step = $1
			 ORDER BY sales_outreach_job_id DESC LIMIT 1",
			[$step]
		);
	}

	private function approveDraft(array $seed, int $draftId): array
	{
		$repo = new SalesMessageRepository();
		$draft = $repo->findById($draftId);
		$this->service()->approveMessage(
			$draftId, 1, (string)$draft['updated_at'],
			$this->confirmation($seed)
		);
		return $repo->findById($draftId);
	}

	private function insertInboundEvent(
		array $seed,
		string $processing,
		?string $classification,
		bool $withConversation = true
	): void {
		static $uid = 1000;
		$uid++;
		$this->query(
			"INSERT INTO sales_inbound_events
				(mailbox_key, uidvalidity, uid,
				 from_email, classification,
				 processing_status, review_status,
				 conversation_id)
			 VALUES ('INBOX', 1, $1, $2, $3, $4,
			         'NOT_REQUIRED', $5)",
			[
				$uid, $seed['email'], $classification,
				$processing,
				$withConversation
					? (int)$seed['conversation'] : null,
			]
		);
	}

	public function testCancelRefusedDuringAndAfterSmtpAcceptance(): void
	{
		$seed = $this->seed(6);
		$draftId = $this->preparedDraft($seed);
		$approved = $this->approveDraft($seed, $draftId);
		$jobId = (int)$this->jobRow(1)['sales_outreach_job_id'];
		$cancelDuring = null;
		$sender = $this->createMock(SalesEmailSender::class);
		$sender->expects($this->once())->method('send')
			->willReturnCallback(
				function ($to, $subject, $body, $inReplyTo,
					$references, $messageId)
					use ($jobId, &$cancelDuring): array {
					// Before SMTP acceptance the draft is
					// SENDING: cancellation is refused.
					$cancelDuring = (new SalesFollowUpService())
						->cancelJob(
							$jobId, 'operator_cancelled', 1
						);
					return [
						'provider_message_id' => $messageId,
					];
				}
			);
		$this->service($sender)->sendMessage(
			$draftId, (string)$approved['updated_at']
		);
		$this->assertFalse($cancelDuring);
		$this->assertSame('SENT', $this->scalar(
			'SELECT status FROM sales_messages
			 WHERE sales_message_id = $1', [$draftId]
		));
		// After acceptance: sent history is immutable.
		$this->assertFalse(
			(new SalesFollowUpService())->cancelJob(
				$jobId, 'operator_cancelled', 1
			)
		);
		$this->assertSame(
			'COMPLETED', $this->jobRow(1)['status']
		);
		$repo = new SalesMessageRepository();
		$sent = $repo->findById($draftId);
		$this->assertFalse($repo->discardDraft(
			$draftId, (string)$sent['updated_at']
		));
		$this->assertFalse($repo->editDraft(
			$draftId, (string)$sent['message'],
			(string)$sent['updated_at'],
			(string)$sent['subject']
		));
		// The sent step can never be scheduled again:
		// idempotent return of the completed job, no
		// second job/draft for step 1.
		$again = (new SalesFollowUpService())
			->scheduleForAnchor((int)$seed['anchor'], 1);
		$this->assertFalse($again['created']);
		$this->assertSame(
			$jobId, (int)$again['sales_outreach_job_id']
		);
		$this->assertSame(1, (int)$this->scalar(
			"SELECT COUNT(*) FROM sales_outreach_jobs
			 WHERE kind = 'FOLLOW_UP'
			   AND sequence_step = 1"
		));
		$this->assertSame(1, (int)$this->scalar(
			"SELECT COUNT(*) FROM sales_messages
			 WHERE outreach_kind = 'FOLLOW_UP'
			   AND follow_up_step = 1"
		));
		// A reply cancels the scheduled step 2 but never
		// the sent step 1 job/draft.
		$this->service()->receiveMessage(
			(int)$seed['conversation'],
			'Gracias, me interesa.',
			'Re: Control de inventario para Rodasi',
			'<reply-after-send@example.com>'
		);
		$this->assertSame(
			'COMPLETED', $this->jobRow(1)['status']
		);
		$this->assertSame(
			'CANCELLED', $this->jobRow(2)['status']
		);
		$this->assertSame('SENT', $this->scalar(
			'SELECT status FROM sales_messages
			 WHERE sales_message_id = $1', [$draftId]
		));
	}

	public function testSendUncertainProtectedUntilReconciled(): void
	{
		$seed = $this->seed(6);
		$draftId = $this->preparedDraft($seed);
		$approved = $this->approveDraft($seed, $draftId);
		$jobId = (int)$this->jobRow(1)['sales_outreach_job_id'];
		$repo = new SalesMessageRepository();
		$this->assertTrue($repo->claimForSend(
			$draftId, 'claim-uncertain',
			(string)$approved['updated_at'],
			'<fu-uncertain@example.com>',
			'<initial-1@example.com>', null,
			(string)$approved['outreach_approved_hash'],
			(string)$seed['email']
		));
		// SENDING: cancellation refused.
		$this->assertFalse(
			(new SalesFollowUpService())->cancelJob(
				$jobId, 'operator_cancelled', 1
			)
		);
		$this->assertTrue($repo->failSend(
			$draftId, 'claim-uncertain',
			'outcome unknown', true
		));
		$this->assertSame('SEND_UNCERTAIN', $this->scalar(
			'SELECT status FROM sales_messages
			 WHERE sales_message_id = $1', [$draftId]
		));
		// Uncertain: protected, no cancel/reschedule.
		$this->assertFalse(
			(new SalesFollowUpService())->cancelJob(
				$jobId, 'operator_cancelled', 1
			)
		);
		$this->assertSame(
			['send_uncertain_unresolved'],
			(new SalesFollowUpService())
				->draftIneligibilityReasons($draftId)
		);
		// Explicit reconciliation (confirmed not sent)
		// returns it to APPROVED; only then can the
		// operator cancel and explicitly re-schedule.
		$this->assertTrue($repo->resolveUncertainSend(
			$draftId, false, null, 1, 'mailbox checked'
		));
		$this->assertTrue(
			(new SalesFollowUpService())->cancelJob(
				$jobId, 'operator_cancelled', 1
			)
		);
		$this->assertSame('DISCARDED', $this->scalar(
			'SELECT status FROM sales_messages
			 WHERE sales_message_id = $1', [$draftId]
		));
		$newDraftId = $this->preparedDraft($seed);
		$this->assertNotSame($draftId, $newDraftId);
		$this->assertSame('DISCARDED', $this->scalar(
			'SELECT status FROM sales_messages
			 WHERE sales_message_id = $1', [$draftId]
		));
	}

	public function testCancelAndDiscardAllowExplicitReschedule(): void
	{
		$seed = $this->seed(6);
		$draftId = $this->preparedDraft($seed);
		$jobId = (int)$this->jobRow(1)['sales_outreach_job_id'];
		$this->assertTrue(
			(new SalesFollowUpService())->cancelJob(
				$jobId, 'operator_cancelled', 1
			)
		);
		$row = $this->row(
			'SELECT status, follow_up_terminal_reason
			 FROM sales_messages WHERE sales_message_id = $1',
			[$draftId]
		);
		$this->assertSame('DISCARDED', $row['status']);
		$this->assertSame(
			'operator_cancelled',
			$row['follow_up_terminal_reason']
		);
		// Cancelled draft: not editable/approvable/
		// claimable, and does not block other workflows
		// as an active draft.
		$repo = new SalesMessageRepository();
		$discarded = $repo->findById($draftId);
		$this->assertFalse($repo->editDraft(
			$draftId, (string)$discarded['message'],
			(string)$discarded['updated_at'],
			(string)$discarded['subject']
		));
		$this->assertFalse($repo->claimForSend(
			$draftId, 'claim-cancelled',
			(string)$discarded['updated_at'],
			'<x@example.com>', null, null, null,
			(string)$seed['email']
		));
		$state = (new SalesFollowUpService())
			->stateForConversation(
				(int)$seed['conversation']
			);
		$this->assertTrue($state['can_schedule']);
		// Explicit re-schedule prepares a new draft; the
		// discarded one is never resurrected.
		$secondId = $this->preparedDraft($seed);
		$this->assertNotSame($draftId, $secondId);
		$this->assertSame('DISCARDED', $this->scalar(
			'SELECT status FROM sales_messages
			 WHERE sales_message_id = $1', [$draftId]
		));
		// Operator discard of the prepared draft cancels
		// its job atomically and frees the step again.
		$second = $repo->findById($secondId);
		$this->assertTrue($repo->discardDraft(
			$secondId, (string)$second['updated_at']
		));
		$this->assertSame(
			'CANCELLED', $this->jobRow(1)['status']
		);
		$this->assertSame(
			'draft_discarded',
			$this->jobRow(1)['cancellation_reason']
		);
		$thirdId = $this->preparedDraft($seed);
		$this->assertNotSame($secondId, $thirdId);
		$this->assertSame(3, (int)$this->scalar(
			"SELECT COUNT(*) FROM sales_messages
			 WHERE outreach_kind = 'FOLLOW_UP'"
		));
		$this->assertSame(1, (int)$this->scalar(
			"SELECT COUNT(*) FROM sales_messages
			 WHERE outreach_kind = 'FOLLOW_UP'
			   AND status = 'PENDING_APPROVAL'"
		));
	}

	public function testUnresolvedInboundBlocksSweepAndClaim(): void
	{
		$variants = [
			['PENDING', null, false],
			['FAILED', null, true],
			['PENDING', 'COMMERCIAL_REPLY', false],
			['FAILED', 'COMMERCIAL_REPLY', true],
			['QUARANTINED', null, true],
		];
		foreach ($variants as [$processing, $class, $withConv]) {
			$this->setUp();
			$seed = $this->seed(6);
			$draftId = $this->preparedDraft($seed);
			$approved = $this->approveDraft($seed, $draftId);
			// Persisted before classification/routing
			// completes: relevant by exact sender even
			// without a conversation match yet.
			$this->insertInboundEvent(
				$seed, $processing, $class, $withConv
			);
			$repo = new SalesMessageRepository();
			$this->assertFalse(
				$repo->claimForSend(
					$draftId, 'claim-inbound',
					(string)$approved['updated_at'],
					'<fu-inbound@example.com>',
					'<initial-1@example.com>', null,
					(string)$approved[
						'outreach_approved_hash'
					],
					(string)$seed['email']
				),
				$processing . '/' . ($class ?? 'NULL')
			);
			$this->assertSame('APPROVED', $this->scalar(
				'SELECT status FROM sales_messages
				 WHERE sales_message_id = $1', [$draftId]
			));
			$sweep = (new SalesFollowUpService())->sweep();
			$this->assertSame(1, $sweep['cancelled']);
			$this->assertSame(
				'CANCELLED', $this->jobRow(1)['status']
			);
			$this->assertSame('DISCARDED', $this->scalar(
				'SELECT status FROM sales_messages
				 WHERE sales_message_id = $1', [$draftId]
			));
		}
		// Classified auto-reply, processed, no review:
		// does not block.
		$this->setUp();
		$seed = $this->seed(6);
		$draftId = $this->preparedDraft($seed);
		$this->insertInboundEvent(
			$seed, 'PROCESSED', 'AUTO_REPLY', true
		);
		$this->assertSame(
			[],
			(new SalesFollowUpService())
				->draftIneligibilityReasons($draftId)
		);
	}

	public function testExactRecipientAndJobGate(): void
	{
		$seed = $this->seed(6);
		$draftId = $this->preparedDraft($seed);
		$service = new SalesFollowUpService();
		$this->assertSame(
			['recipient_mismatch'],
			$service->draftIneligibilityReasons(
				$draftId, 'other@example.com'
			)
		);
		// Approval with a caller snapshot naming another
		// recipient is rejected at the repository.
		$repo = new SalesMessageRepository();
		$draft = $repo->findById($draftId);
		$snapshot = $draft['outreach_snapshot'];
		if (is_string($snapshot)) {
			$snapshot = json_decode($snapshot, true);
		}
		$snapshot['recipient_email'] = 'other@example.com';
		try {
			$repo->approve(
				$draftId, 1, (string)$draft['updated_at'],
				null, $snapshot
			);
			$this->fail('mismatched recipient approved');
		} catch (RuntimeException $e) {
			$this->assertStringContainsString(
				'recipient_mismatch', $e->getMessage()
			);
		}
		// Missing job association fails closed.
		$jobId = (int)$this->jobRow(1)['sales_outreach_job_id'];
		$this->query(
			'UPDATE sales_outreach_jobs
			 SET sales_message_id = NULL
			 WHERE sales_outreach_job_id = $1',
			[$jobId]
		);
		$this->assertSame(
			['follow_up_job_missing'],
			$service->draftIneligibilityReasons($draftId)
		);
		$this->query(
			'UPDATE sales_outreach_jobs
			 SET sales_message_id = $2
			 WHERE sales_outreach_job_id = $1',
			[$jobId, $draftId]
		);
		// Inconsistent job recipient fails closed.
		$this->query(
			"UPDATE sales_outreach_jobs
			 SET recipient_email = 'other@example.com'
			 WHERE sales_outreach_job_id = $1",
			[$jobId]
		);
		$this->assertSame(
			['follow_up_job_inconsistent'],
			$service->draftIneligibilityReasons($draftId)
		);
		$this->query(
			'UPDATE sales_outreach_jobs
			 SET recipient_email = $2
			 WHERE sales_outreach_job_id = $1',
			[$jobId, $seed['email']]
		);
		$this->assertSame(
			[], $service->draftIneligibilityReasons($draftId)
		);
		// Claim with caller recipient mismatch is refused
		// even after a valid approval.
		$approved = $this->approveDraft($seed, $draftId);
		$this->assertFalse($repo->claimForSend(
			$draftId, 'claim-mismatch',
			(string)$approved['updated_at'],
			'<fu-mismatch@example.com>',
			'<initial-1@example.com>', null,
			(string)$approved['outreach_approved_hash'],
			'other@example.com'
		));
		$this->assertSame('APPROVED', $this->scalar(
			'SELECT status FROM sales_messages
			 WHERE sales_message_id = $1', [$draftId]
		));
	}

	public function testGroundingFabricatedReferenceBlocksApproval(): void
	{
		$seed = $this->seed(6);
		$draftId = $this->preparedDraft($seed);
		$repo = new SalesMessageRepository();
		$draft = $repo->findById($draftId);
		$fabricated = str_replace(
			substr((string)$seed['sent_at'], 0, 10),
			'2020-01-01',
			(string)$draft['message']
		);
		$this->assertTrue($repo->editDraft(
			$draftId, $fabricated,
			(string)$draft['updated_at'],
			(string)$draft['subject']
		));
		$fresh = $repo->findById($draftId);
		try {
			$this->service()->approveMessage(
				$draftId, 1, (string)$fresh['updated_at'],
				$this->confirmation($seed)
			);
			$this->fail('fabricated reference approved');
		} catch (Throwable $e) {
			$this->assertStringContainsString(
				'follow_up_reference_mismatch',
				$e->getMessage()
			);
		}
		$this->assertSame(
			'PENDING_APPROVAL', $this->scalar(
				'SELECT status FROM sales_messages
				 WHERE sales_message_id = $1', [$draftId]
			)
		);
	}

	public function testSweepPromotionPriorityAndPolicyChanges(): void
	{
		// Prepared ineligible draft (older due date) must
		// not starve promotion of a due job.
		$seedA = $this->seed(6, 'es', 'a@example.com');
		$draftA = $this->preparedDraft($seedA);
		$this->query(
			"UPDATE sales_contacts
			 SET email = 'changed@example.com'
			 WHERE sales_contact_id = $1",
			[$seedA['contact']]
		);
		$seedB = $this->seed(6, 'es', 'b@example.com');
		(new SalesFollowUpService())->scheduleForAnchor(
			(int)$seedB['anchor'], 1
		);
		$sweep = (new SalesFollowUpService())->sweep(1);
		$this->assertSame(1, $sweep['promoted']);
		$this->assertSame([], $sweep['errors']);
		$sweep = (new SalesFollowUpService())->sweep();
		$this->assertSame(1, $sweep['cancelled']);
		$this->assertSame('DISCARDED', $this->scalar(
			'SELECT status FROM sales_messages
			 WHERE sales_message_id = $1', [$draftA]
		));

		// Interval lengthened after scheduling:
		// reschedule, never cancel or generate early.
		$this->setUp();
		$seed = $this->seed(6);
		(new SalesFollowUpService())->scheduleForAnchor(
			(int)$seed['anchor'], 1
		);
		$_ENV['AI_SALES_FOLLOW_UP_FIRST_DAYS'] = '10';
		try {
			$sweep = (new SalesFollowUpService())->sweep();
			$this->assertSame(0, $sweep['promoted']);
			$this->assertSame(1, $sweep['rescheduled']);
			$this->assertSame(
				'SCHEDULED', $this->jobRow(1)['status']
			);
			$expected = SalesFollowUpPolicy::dueAt(
				1, (string)$seed['sent_at']
			)->format('Y-m-d H:i:s');
			$this->assertStringStartsWith(
				$expected,
				gmdate(
					'Y-m-d H:i:s',
					strtotime(
						(string)$this->jobRow(1)['due_at']
					)
				)
			);
		} finally {
			unset($_ENV['AI_SALES_FOLLOW_UP_FIRST_DAYS']);
		}
		$sweep = (new SalesFollowUpService())->sweep();
		$this->assertSame(1, $sweep['promoted']);

		// Generation under a lengthened interval
		// reschedules the claimed job instead of
		// cancelling or failing it.
		$claimed = (new SalesOutreachJobRepository())
			->claimNext();
		$this->assertNotNull($claimed);
		$_ENV['AI_SALES_FOLLOW_UP_FIRST_DAYS'] = '10';
		try {
			(new SalesFollowUpService())->generateDraftForJob(
				$claimed, (string)$claimed['claim_token']
			);
			$this->fail('generated before interval elapsed');
		} catch (
			\App\AiSales\DraftGenerationDefinitiveException $e
		) {
			$this->assertStringContainsString(
				'FOLLOW_UP_RESCHEDULED', $e->getMessage()
			);
		} finally {
			unset($_ENV['AI_SALES_FOLLOW_UP_FIRST_DAYS']);
		}
		$this->assertSame(
			'SCHEDULED', $this->jobRow(1)['status']
		);
		$this->assertSame(0, (int)$this->scalar(
			"SELECT COUNT(*) FROM sales_messages
			 WHERE outreach_kind = 'FOLLOW_UP'"
		));

		// Max steps reduced after scheduling step 2:
		// sweep cancels with max_steps_reached.
		$this->setUp();
		$seed = $this->seed(20);
		$draftId = $this->preparedDraft($seed);
		$approved = $this->approveDraft($seed, $draftId);
		$sender = $this->createMock(SalesEmailSender::class);
		$sender->method('send')->willReturnCallback(
			static fn ($to, $s, $b, $i, $r, $mid): array => [
				'provider_message_id' => $mid,
			]
		);
		$this->service($sender)->sendMessage(
			$draftId, (string)$approved['updated_at']
		);
		$this->assertSame(
			'SCHEDULED', $this->jobRow(2)['status']
		);
		$_ENV['AI_SALES_FOLLOW_UP_MAX_STEPS'] = '1';
		try {
			$sweep = (new SalesFollowUpService())->sweep();
			$this->assertSame(1, $sweep['cancelled']);
			$this->assertSame(
				'max_steps_reached',
				$this->jobRow(2)['cancellation_reason']
			);
			// Sent step 1 remains immutable history.
			$this->assertSame(
				'COMPLETED', $this->jobRow(1)['status']
			);
		} finally {
			unset($_ENV['AI_SALES_FOLLOW_UP_MAX_STEPS']);
		}
	}

	public function testUnrenderableEvidenceGeneratesFollowUp(): void
	{
		$seed = $this->seed(6);
		$activity = 'Distribuye repuestos automotrices '
			. 'al por mayor, sin almacén propio';
		$this->query(
			"UPDATE sales_companies
			 SET company_name = 'Pro American',
			     business_activity = $2,
			     verified_name = 'Pro American',
			     research_status = 'COMPLETED',
			     identity_source = 'VERIFIED',
			     research_evidence = $3::jsonb
			 WHERE sales_company_id = $1",
			[
				$seed['company'], $activity,
				json_encode([
					'identity_fields' => [[
						'field' => 'business_activity',
						'value' => $activity,
						'state' => 'verified',
						'strength' => 'official',
						'source_urls' => [
							'https://example.com/',
						],
					]],
					'claims' => [[
						'field' => 'operations',
						'text' => $activity,
						'status' => 'verified',
						'strength' => 'official',
						'source_urls' => [
							'https://example.com/',
						],
					]],
					'unknowns' => [],
					'evidence' => [[
						'url' => 'https://example.com/',
					]],
				]),
			]
		);
		$draftId = $this->preparedDraft($seed);
		$draft = $this->row(
			'SELECT * FROM sales_messages
			 WHERE sales_message_id = $1', [$draftId]
		);
		$this->assertSame(
			'PENDING_APPROVAL', $draft['status']
		);
		$this->assertStringNotContainsString(
			'exploratoria', (string)$draft['message']
		);
		$snapshot = json_decode(
			(string)$draft['outreach_snapshot'], true
		);
		$this->assertSame(
			'follow_up_reference',
			$snapshot['generation']['personalization']
		);
		$this->assertSame(
			'personalization_evidence_not_renderable',
			$snapshot['generation']
				['personalization_limitation']
		);
		$this->assertSame(
			[],
			(new SalesFollowUpService())
				->draftIneligibilityReasons($draftId)
		);
	}

	private function subprocessScript(string $body): string
	{
		$root = dirname(__DIR__, 3);
		$script = tempnam(
			sys_get_temp_dir(), 'followup-worker-'
		) . '.php';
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
			' . $body);
		return $script;
	}

	private function startWorker(
		string $script,
		array $args
	): array {
		$process = proc_open(
			array_merge([PHP_BINARY, $script], $args),
			[1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
			$pipes
		);
		$this->assertNotFalse($process);
		return [$process, $pipes];
	}

	private function finishWorker(array $worker): string
	{
		[$process, $pipes] = $worker;
		$output = trim(stream_get_contents($pipes[1]));
		$errors = stream_get_contents($pipes[2]);
		fclose($pipes[1]);
		fclose($pipes[2]);
		$this->assertSame(0, proc_close($process), $errors);
		return $output;
	}

	private function holdRecipientLock(string $email)
	{
		$conn = pg_connect(
			'host=' . getenv('AI_SALES_PG_HOST')
			. ' port=' . getenv('AI_SALES_PG_PORT')
			. ' dbname=' . getenv('AI_SALES_PG_DB')
			. ' user=' . getenv('AI_SALES_PG_USER')
			. ' password=' . getenv('AI_SALES_PG_PASSWORD'),
			PGSQL_CONNECT_FORCE_NEW
		);
		$this->assertNotFalse($conn);
		$result = pg_query_params(
			$conn,
			'SELECT pg_advisory_lock(6958, hashtext($1))',
			[$email]
		);
		$this->assertNotFalse($result);
		return $conn;
	}

	public function testConcurrentClaimVersusInboundEvent(): void
	{
		$seed = $this->seed(6);
		$draftId = $this->preparedDraft($seed);
		$approved = $this->approveDraft($seed, $draftId);
		$script = $this->subprocessScript(
			'$repo = new App\\AiSales\\SalesMessageRepository();
			 $ok = $repo->claimForSend(
			     (int)$argv[1], "claim-concurrent",
			     $argv[2], "<fu-concurrent@example.com>",
			     "<initial-1@example.com>", null,
			     $argv[3], $argv[4]
			 );
			 echo $ok ? "claimed" : "refused";'
		);
		$lock = $this->holdRecipientLock(
			(string)$seed['email']
		);
		try {
			$worker = $this->startWorker($script, [
				(string)$draftId,
				(string)$approved['updated_at'],
				(string)$approved['outreach_approved_hash'],
				(string)$seed['email'],
			]);
			// Claim is blocked on the recipient lock
			// (6958) after taking the send lock (6954);
			// the inbound event persists meanwhile and
			// the final gate must see it.
			usleep(700000);
			$this->insertInboundEvent(
				$seed, 'PENDING', null, false
			);
			pg_query_params(
				$lock,
				'SELECT pg_advisory_unlock(6958, hashtext($1))',
				[$seed['email']]
			);
			$output = $this->finishWorker($worker);
		} finally {
			@pg_close($lock);
			@unlink($script);
		}
		$this->assertSame('refused', $output);
		$this->assertSame('APPROVED', $this->scalar(
			'SELECT status FROM sales_messages
			 WHERE sales_message_id = $1', [$draftId]
		));
	}

	public function testConcurrentCancelVersusPromotion(): void
	{
		$seed = $this->seed(6);
		$job = (new SalesFollowUpService())
			->scheduleForAnchor((int)$seed['anchor'], 1);
		$cancelScript = $this->subprocessScript(
			'$ok = (new App\\AiSales\\SalesFollowUpService())
			     ->cancelJob(
			         (int)$argv[1],
			         "operator_cancelled", 1
			     );
			 echo $ok ? "cancelled" : "refused";'
		);
		$sweepScript = $this->subprocessScript(
			'$sweep = (new App\\AiSales\\SalesFollowUpService())
			     ->sweep();
			 echo json_encode($sweep);'
		);
		$lock = $this->holdRecipientLock(
			(string)$seed['email']
		);
		try {
			$cancelWorker = $this->startWorker(
				$cancelScript,
				[(string)$job['sales_outreach_job_id']]
			);
			$sweepWorker = $this->startWorker(
				$sweepScript, []
			);
			usleep(700000);
			pg_query_params(
				$lock,
				'SELECT pg_advisory_unlock(6958, hashtext($1))',
				[$seed['email']]
			);
			$cancelOutput = $this->finishWorker($cancelWorker);
			$this->finishWorker($sweepWorker);
		} finally {
			@pg_close($lock);
			@unlink($cancelScript);
			@unlink($sweepScript);
		}
		$this->assertSame('cancelled', $cancelOutput);
		// Whichever order promotion/cancellation ran,
		// the job ends cancelled and nothing generates.
		$this->assertSame(
			'CANCELLED', $this->jobRow(1)['status']
		);
		$stats = $this->processor()->process(5);
		$this->assertSame(0, $stats['completed']);
		$this->assertSame(0, (int)$this->scalar(
			"SELECT COUNT(*) FROM sales_messages
			 WHERE outreach_kind = 'FOLLOW_UP'"
		));
	}

}
