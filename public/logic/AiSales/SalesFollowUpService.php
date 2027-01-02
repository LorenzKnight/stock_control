<?php

namespace App\AiSales;

/**
 * Deterministic commercial follow-up scheduling
 * (Phase 5C-1) on top of the existing outreach job
 * queue. No parallel queue or worker: SCHEDULED jobs
 * are promoted to PENDING (due) by sweep() inside the
 * existing outreach worker cycle, claimed with the
 * same SKIP LOCKED + fencing pattern, and generation
 * only prepares an editable PENDING_APPROVAL template
 * draft. Approval/sending stay human actions through
 * the existing outreach gates.
 *
 * Lock order is the global one and never inverts:
 * 6954 send -> 6958 recipient -> 6955 conversation.
 * Scheduling/generation/cancellation take 6958 then
 * 6955; inbound reception (already holding 6955) only
 * ever adds the conversation-scoped cancellation,
 * never 6958. No transaction is held during SMTP/AI:
 * generation is a local deterministic template.
 *
 * No historical enrollment: nothing here scans old
 * conversations to create jobs. A follow-up is
 * scheduled only (a) automatically right after a new
 * confirmed send of INITIAL/FOLLOW_UP, or (b) by an
 * explicit operator action for an exact sent anchor.
 */
class SalesFollowUpService
{
	private $connection;

	public function __construct($connection = null)
	{
		$this->connection = $connection;
	}

	private function connection()
	{
		if ($this->connection !== null) {
			return $this->connection;
		}
		global $sql;
		if (!$sql) {
			$sql = \get_pg_connection();
		}
		if (!$sql) {
			throw new \RuntimeException(
				'FOLLOW_UP_UNVERIFIABLE'
			);
		}
		return $sql;
	}

	// -------------------------------------------------
	// Scheduling
	// -------------------------------------------------

	/**
	 * Schedule the next follow-up for an exact sent
	 * anchor. Idempotent per (conversation, step): a
	 * live job for the same step/anchor/recipient is
	 * returned, a conflicting one is an error.
	 *
	 * @throws \RuntimeException FOLLOW_UP_INELIGIBLE: codes
	 */
	public function scheduleForAnchor(
		int $anchorMessageId,
		?int $operatorUserId = null
	): array {
		$conn = $this->connection();
		$anchor = $this->fetchMessage($conn, $anchorMessageId);
		if ($anchor === null) {
			throw new \RuntimeException(
				'FOLLOW_UP_INELIGIBLE: anchor_not_sent'
			);
		}
		$step = SalesFollowUpPolicy::nextStepForAnchor($anchor);
		if ($step === null) {
			throw new \RuntimeException(
				'FOLLOW_UP_INELIGIBLE: max_steps_reached'
			);
		}
		$recipient = $this->anchorRecipientEmail($anchor);
		if ($recipient === null) {
			throw new \RuntimeException(
				'FOLLOW_UP_INELIGIBLE: identity_changed'
			);
		}
		$own = $this->beginIfIdle($conn);
		if (!$own) {
			// Caller transaction (send finalization):
			// a savepoint keeps a scheduling SQL error
			// from poisoning the caller's commit.
			pg_query(
				$conn, 'SAVEPOINT follow_up_schedule'
			);
		}
		try {
			$this->lockRecipient($conn, $recipient);
			$this->lockConversation(
				$conn, (int)$anchor['conversation_id']
			);
			$job = $this->scheduleInTransaction(
				$conn, $anchorMessageId, $step,
				$operatorUserId
			);
			if ($own) {
				$this->commit($conn);
			} else {
				pg_query(
					$conn,
					'RELEASE SAVEPOINT follow_up_schedule'
				);
			}
			return $job;
		} catch (\Throwable $e) {
			if ($own) {
				@pg_query($conn, 'ROLLBACK');
			} else {
				@pg_query(
					$conn,
					'ROLLBACK TO SAVEPOINT '
					. 'follow_up_schedule'
				);
				@pg_query(
					$conn,
					'RELEASE SAVEPOINT follow_up_schedule'
				);
			}
			throw $e;
		}
	}

	/**
	 * Automatic scheduling after a confirmed send.
	 * Participates in the caller's finalization
	 * transaction when one is open (locks 6958 -> 6955;
	 * the send session locks were already released).
	 * Ineligibility at this instant (e.g. a reply or
	 * suppression raced the send) simply does not
	 * schedule; it never fails the send itself.
	 */
	public function scheduleAfterSend(
		int $messageId
	): ?array {
		try {
			$conn = $this->connection();
			$anchor = $this->fetchMessage($conn, $messageId);
			if ($anchor === null
				|| SalesFollowUpPolicy::nextStepForAnchor(
					$anchor
				) === null) {
				return null;
			}
			return $this->scheduleForAnchor($messageId, null);
		} catch (\Throwable $e) {
			error_log(
				'[AI Sales] follow-up not scheduled for '
				. 'message ' . $messageId . ': '
				. SalesAiDraftJobRepository::sanitizeError(
					$e->getMessage()
				)
			);
			return null;
		}
	}

	private function scheduleInTransaction(
		$conn,
		int $anchorMessageId,
		int $step,
		?int $operatorUserId
	): array {
		// Re-read under the locks: identity, eligibility
		// and due date all come from current rows.
		$anchor = $this->fetchMessage($conn, $anchorMessageId);
		if ($anchor === null) {
			throw new \RuntimeException(
				'FOLLOW_UP_INELIGIBLE: anchor_not_sent'
			);
		}
		$existing = $this->liveJobForStep(
			$conn,
			(int)$anchor['conversation_id'],
			$step
		);
		if ($existing !== null) {
			if ((int)$existing['anchor_message_id']
					=== $anchorMessageId
				&& (string)$existing['recipient_email']
					=== $this->anchorRecipientEmail($anchor)) {
				$existing['created'] = false;
				return $existing;
			}
			throw new \RuntimeException(
				'FOLLOW_UP_INELIGIBLE: active_job_conflict'
			);
		}
		$reasons = $this->evaluate(
			$conn, $anchor, $step, null, null, false
		);
		if ($reasons !== []) {
			throw new \RuntimeException(
				'FOLLOW_UP_INELIGIBLE: '
				. implode(',', $reasons)
			);
		}
		$dueAt = SalesFollowUpPolicy::dueAt(
			$step, $anchor['sent_at'] ?? null
		);
		if ($dueAt === null) {
			throw new \RuntimeException(
				'FOLLOW_UP_INELIGIBLE: '
				. 'anchor_evidence_missing'
			);
		}
		$recipient = $this->anchorRecipientEmail($anchor);
		// A cancelled/failed generation keeps its
		// (user_id, request_key) row; a deliberate
		// re-schedule is a new generation with a new
		// key. Concurrent schedulers compute the same
		// generation and the unique indexes arbitrate.
		$prior = pg_query_params(
			$conn,
			"SELECT COUNT(*) FROM sales_outreach_jobs
			 WHERE conversation_id = $1
			   AND kind = 'FOLLOW_UP'
			   AND sequence_step = $2",
			[(int)$anchor['conversation_id'], $step]
		);
		$generation = $prior === false
			? 0
			: (int)pg_fetch_result($prior, 0, 0);
		$requestKey = 'followup:'
			. (int)$anchor['conversation_id']
			. ':' . $step . ':' . $anchorMessageId
			. ($generation > 0
				? ':g' . ($generation + 1)
				: '');
		$payload = json_encode([
			'language' => $anchor['outreach_language']
				?? null,
			'policy_version' => SalesFollowUpPolicy::VERSION,
			'interval_days' =>
				SalesFollowUpPolicy::intervalDaysForStep($step),
		]) ?: '{}';
		$result = pg_query_params(
			$conn,
			"INSERT INTO sales_outreach_jobs (
				user_id, sales_company_id, conversation_id,
				sales_contact_id, kind, channel,
				sequence_step, anchor_message_id,
				recipient_email, due_at,
				request_key, request_payload, status,
				next_attempt_at
			) VALUES (
				$1,$2,$3,$4,'FOLLOW_UP','EMAIL',
				$5,$6,$7,$8::timestamptz,
				$9,$10::jsonb,'SCHEDULED',$8::timestamptz
			)
			ON CONFLICT DO NOTHING
			RETURNING *",
			[
				$operatorUserId,
				(int)$anchor['outreach_company_id'],
				(int)$anchor['conversation_id'],
				(int)$anchor['outreach_recipient_contact_id'],
				$step,
				$anchorMessageId,
				$recipient,
				$dueAt->format('Y-m-d H:i:sP'),
				$requestKey,
				$payload,
			]
		);
		if ($result === false) {
			throw new \RuntimeException(
				'FOLLOW_UP_UNVERIFIABLE'
			);
		}
		if (pg_num_rows($result) !== 1) {
			// Concurrent scheduler won the unique
			// indexes; return its job idempotently.
			$winner = $this->liveJobForStep(
				$conn,
				(int)$anchor['conversation_id'],
				$step
			);
			if ($winner !== null
				&& (int)$winner['anchor_message_id']
					=== $anchorMessageId) {
				$winner['created'] = false;
				return $winner;
			}
			throw new \RuntimeException(
				'FOLLOW_UP_INELIGIBLE: active_job_conflict'
			);
		}
		$job = $this->normalizeJob(
			pg_fetch_assoc($result) ?: []
		);
		$this->audit(
			$conn,
			(int)$anchor['conversation_id'],
			'follow_up_scheduled',
			$job,
			$operatorUserId
		);
		$job['created'] = true;
		return $job;
	}

	// -------------------------------------------------
	// Eligibility (fail-closed, canonical)
	// -------------------------------------------------

	/**
	 * Reason codes blocking a follow-up draft from
	 * being approved/sent/edited right now. Empty means
	 * eligible. Used by approve/send/edit gates.
	 *
	 * @return string[]
	 */
	public function draftIneligibilityReasons(
		int $draftMessageId,
		?string $callerRecipientEmail = null,
		?array $expectedStatuses = null
	): array {
		$conn = $this->connection();
		$draft = $this->fetchMessage($conn, $draftMessageId);
		if ($draft === null
			|| ($draft['outreach_kind'] ?? null)
				!== 'FOLLOW_UP'
			|| ($draft['direction'] ?? '') !== 'OUTBOUND') {
			return ['eligibility_unverifiable'];
		}
		$status = (string)($draft['status'] ?? '');
		if ($status === 'DISCARDED') {
			$reason = (string)(
				$draft['follow_up_terminal_reason'] ?? ''
			);
			return [in_array(
				$reason, SalesFollowUpPolicy::REASONS, true
			) ? $reason : 'draft_discarded'];
		}
		if (in_array($status, ['SENT', 'DELIVERED'], true)) {
			return ['already_sent'];
		}
		if (in_array(
			$status, ['SENDING', 'SEND_UNCERTAIN'], true
		)) {
			return ['send_uncertain_unresolved'];
		}
		if (!in_array($status, [
			'DRAFT', 'PENDING_APPROVAL', 'APPROVED',
		], true)
			|| ($expectedStatuses !== null
				&& !in_array(
					$status, $expectedStatuses, true
				))
			|| ($status === 'APPROVED'
				&& ($draft['approved'] ?? null) !== 't'
				&& ($draft['approved'] ?? null) !== true)) {
			return ['draft_not_prepared'];
		}
		// Exact persisted recipient identity. A caller
		// (approval snapshot / SMTP claim) naming a
		// different recipient is rejected here, at the
		// repository gate, not only by the upper service.
		$persistedRecipient = mb_strtolower(trim((string)(
			$draft['follow_up_recipient_email'] ?? ''
		)));
		if ($persistedRecipient === ''
			|| !filter_var(
				$persistedRecipient, FILTER_VALIDATE_EMAIL
			)) {
			return ['identity_changed'];
		}
		if ($callerRecipientEmail !== null
			&& trim($callerRecipientEmail) !== ''
			&& mb_strtolower(trim($callerRecipientEmail))
				!== $persistedRecipient) {
			return ['recipient_mismatch'];
		}
		$step = (int)($draft['follow_up_step'] ?? 0);
		$anchorId = (int)(
			$draft['follow_up_anchor_message_id'] ?? 0
		);
		if ($step < 1 || $anchorId <= 0) {
			return ['follow_up_job_inconsistent'];
		}
		// Snapshot binding must agree with the persisted
		// follow-up identity (step/anchor/recipient/
		// company/contact/channel).
		$snapshot = $draft['outreach_snapshot'] ?? null;
		if (is_string($snapshot)) {
			$decoded = json_decode($snapshot, true);
			$snapshot = is_array($decoded) ? $decoded : null;
		}
		if (!is_array($snapshot)
			|| !is_array($snapshot['follow_up'] ?? null)
			|| (int)($snapshot['follow_up']['step'] ?? 0)
				!== $step
			|| (int)($snapshot['follow_up']
				['anchor_message_id'] ?? 0) !== $anchorId
			|| mb_strtolower(trim((string)(
				$snapshot['recipient_email'] ?? ''
			))) !== $persistedRecipient
			|| (int)($snapshot['company_id'] ?? 0)
				!== (int)($draft['outreach_company_id'] ?? 0)
			|| (int)($snapshot['contact_id'] ?? 0)
				!== (int)($draft[
					'outreach_recipient_contact_id'
				] ?? 0)
			|| strtoupper((string)(
				$draft['outreach_channel'] ?? ''
			)) !== 'EMAIL') {
			return ['follow_up_job_inconsistent'];
		}
		// Exactly one job association, in the prepared
		// (COMPLETED) state, agreeing on every identity
		// field. A missing/inconsistent association fails
		// closed instead of inheriting eligibility.
		$jobsResult = pg_query_params(
			$conn,
			"SELECT * FROM sales_outreach_jobs
			 WHERE kind = 'FOLLOW_UP'
			   AND sales_message_id = $1
			 ORDER BY sales_outreach_job_id",
			[$draftMessageId]
		);
		if ($jobsResult === false) {
			throw new \RuntimeException(
				'FOLLOW_UP_UNVERIFIABLE'
			);
		}
		$jobs = [];
		while ($row = pg_fetch_assoc($jobsResult)) {
			$jobs[] = $this->normalizeJob($row);
		}
		if ($jobs === []) {
			return ['follow_up_job_missing'];
		}
		if (count($jobs) !== 1) {
			return ['follow_up_job_inconsistent'];
		}
		$job = $jobs[0];
		if (($job['status'] ?? '') === 'CANCELLED') {
			$reason = (string)(
				$job['cancellation_reason'] ?? ''
			);
			return [in_array(
				$reason, SalesFollowUpPolicy::REASONS, true
			) ? $reason : 'operator_cancelled'];
		}
		if (($job['status'] ?? '') !== 'COMPLETED'
			|| (int)$job['conversation_id']
				!== (int)$draft['conversation_id']
			|| (int)($job['sequence_step'] ?? 0) !== $step
			|| (int)($job['anchor_message_id'] ?? 0)
				!== $anchorId
			|| mb_strtolower(trim((string)(
				$job['recipient_email'] ?? ''
			))) !== $persistedRecipient
			|| (int)$job['sales_contact_id']
				!== (int)$draft[
					'outreach_recipient_contact_id'
				]
			|| (int)$job['sales_company_id']
				!== (int)$draft['outreach_company_id']
			|| strtoupper((string)(
				$job['channel'] ?? ''
			)) !== 'EMAIL') {
			return ['follow_up_job_inconsistent'];
		}
		$anchor = $this->fetchMessage($conn, $anchorId);
		if ($anchor === null) {
			return ['anchor_not_sent'];
		}
		if ((int)$anchor['conversation_id']
				!== (int)$draft['conversation_id']
			|| $this->anchorRecipientEmail($anchor)
				!== $persistedRecipient
			|| (int)($anchor[
				'outreach_recipient_contact_id'
			] ?? 0) !== (int)$draft[
				'outreach_recipient_contact_id'
			]
			|| (int)($anchor['outreach_company_id'] ?? 0)
				!== (int)$draft['outreach_company_id']) {
			return ['identity_changed'];
		}
		// Grounding bound to the exact anchor: fabricated
		// previous-email date/subject or a wrong
		// final-step closing can never be approved/sent.
		$ctx = $this->fetchContext(
			$conn, (int)$draft['conversation_id']
		);
		if ($ctx === null) {
			return ['eligibility_unverifiable'];
		}
		[, , $company, $contact] = $ctx;
		$language = (string)(
			$draft['outreach_language']
			?? $snapshot['language'] ?? 'en'
		);
		$assertions = $draft['outreach_assertions'] ?? [];
		if (is_string($assertions)) {
			$decoded = json_decode($assertions, true);
			$assertions = is_array($decoded) ? $decoded : [];
		}
		$grounding = SalesFollowUpPolicy::validateDraft(
			[
				'subject' => $draft['subject'] ?? '',
				'message' => $draft['message'] ?? '',
				'assertions' => $assertions,
			],
			SalesOutreachPolicy::context(
				$company, $contact, $language
			),
			$anchor,
			$step
		);
		if (!$grounding['valid']) {
			return [in_array(
				'follow_up_reference_mismatch',
				$grounding['errors'],
				true
			) ? 'follow_up_reference_mismatch'
				: 'eligibility_unverifiable'];
		}
		return $this->evaluate(
			$conn, $anchor, $step,
			(int)$job['sales_outreach_job_id'],
			$draftMessageId,
			true
		);
	}

	/**
	 * Canonical eligibility evaluation. Every check is
	 * fail-closed: a lookup failure throws instead of
	 * returning an empty reason list.
	 *
	 * @return string[] reason codes, empty = eligible
	 */
	private function evaluate(
		$conn,
		array $anchor,
		int $step,
		?int $excludeJobId,
		?int $excludeDraftId,
		bool $requireDue
	): array {
		$reasons = [];
		if ($step < 1
			|| $step > SalesFollowUpPolicy::maxSteps()) {
			$reasons[] = 'max_steps_reached';
		}
		if (!SalesFollowUpPolicy::anchorHasDeliveryEvidence(
			$anchor
		)) {
			$reasons[] = in_array(
				$anchor['status'] ?? '',
				['SENT', 'DELIVERED'],
				true
			) ? 'anchor_evidence_missing' : 'anchor_not_sent';
		}
		if (SalesFollowUpPolicy::nextStepForAnchor($anchor)
				!== $step
			&& !($step === 1
				&& ($anchor['outreach_kind'] ?? '')
					=== 'INITIAL')) {
			// Step must follow the anchor exactly; a
			// sent step-2 anchor schedules nothing.
			if (($anchor['outreach_kind'] ?? '')
					=== 'FOLLOW_UP'
				&& (int)($anchor['follow_up_step'] ?? 0)
					>= SalesFollowUpPolicy::maxSteps()) {
				$reasons[] = 'max_steps_reached';
			} else {
				$reasons[] = 'identity_changed';
			}
		}
		$conversationId = (int)($anchor['conversation_id'] ?? 0);
		// Real sends count against the sequence limit,
		// never prepared/cancelled drafts: a step that
		// was already sent (or is sending/uncertain) can
		// never be scheduled, prepared or sent again,
		// and the total of distinct sent steps caps the
		// sequence even if job history was cancelled.
		$sentResult = pg_query_params(
			$conn,
			"SELECT DISTINCT follow_up_step, status
			 FROM sales_messages
			 WHERE conversation_id = $1
			   AND outreach_kind = 'FOLLOW_UP'
			   AND status IN (
			       'SENT', 'DELIVERED',
			       'SENDING', 'SEND_UNCERTAIN'
			   )",
			[$conversationId]
		);
		if ($sentResult === false) {
			throw new \RuntimeException(
				'FOLLOW_UP_UNVERIFIABLE'
			);
		}
		$sentSteps = [];
		while ($sentRow = pg_fetch_assoc($sentResult)) {
			$sentStep = (int)$sentRow['follow_up_step'];
			if (in_array($sentRow['status'], [
				'SENT', 'DELIVERED',
			], true)) {
				$sentSteps[$sentStep] = true;
				if ($sentStep === $step) {
					$reasons[] = 'already_sent';
				}
			} elseif ($sentStep === $step) {
				$reasons[] = 'send_uncertain_unresolved';
			}
		}
		if (count($sentSteps)
			>= SalesFollowUpPolicy::maxSteps()) {
			$reasons[] = 'max_steps_reached';
		}
		$ctx = $this->fetchContext($conn, $conversationId);
		if ($ctx === null) {
			return array_values(array_unique(array_merge(
				$reasons, ['eligibility_unverifiable']
			)));
		}
		[$conversation, $lead, $company, $contact] = $ctx;
		$recipient = $this->anchorRecipientEmail($anchor);
		// Exact identity snapshot vs current rows.
		if ($recipient === null
			|| (int)($anchor['outreach_recipient_contact_id']
				?? 0) !== (int)$contact['sales_contact_id']
			|| (int)($conversation['sales_contact_id'] ?? 0)
				!== (int)$contact['sales_contact_id']
			|| (int)($anchor['outreach_company_id'] ?? 0)
				!== (int)$company['sales_company_id']
			|| (int)($contact['sales_company_id'] ?? 0)
				!== (int)$company['sales_company_id']
			|| mb_strtolower(trim((string)(
				$contact['email'] ?? ''
			))) !== $recipient
			|| strtoupper((string)(
				$conversation['channel'] ?? 'EMAIL'
			)) !== 'EMAIL') {
			$reasons[] = 'identity_changed';
		}
		if (strtoupper((string)(
			$conversation['status'] ?? 'OPEN'
		)) === 'CLOSED') {
			$reasons[] = 'conversation_closed';
		}
		if (in_array(
			strtoupper((string)($lead['stage'] ?? '')),
			['REPLIED', 'INTERESTED', 'DEMO',
			 'NEGOTIATION', 'WON', 'LOST'],
			true
		)) {
			$reasons[] = 'lead_ineligible';
		}
		// Recipient restrictions (suppression list
		// includes active holds; distinguished below).
		try {
			$suppressed = (new SalesOutreachJobRepository(
				$conn
			))->suppressedEmails();
		} catch (\Throwable $e) {
			throw new \RuntimeException(
				'FOLLOW_UP_UNVERIFIABLE', 0, $e
			);
		}
		$recipientCheck = SalesOutreachPolicy::eligibility(
			$company, $contact, $suppressed,
			false, null, false
		);
		foreach ($recipientCheck['reasons'] as $code) {
			$reasons[] = match ($code) {
				'do_not_contact' => 'do_not_contact',
				'suppressed_opt_out' => 'suppressed_opt_out',
				'suppression_unverifiable' =>
					'eligibility_unverifiable',
				'contact_company_mismatch' =>
					'identity_changed',
				default => 'recipient_ineligible',
			};
		}
		if ($recipient !== null) {
			$hold = $this->queryOne(
				$conn,
				"SELECT reason FROM
				 sales_communication_holds
				 WHERE lower(email) = $1
				   AND status = 'ACTIVE'",
				[$recipient]
			);
			if ($hold !== null) {
				$reasons[] = match (
					(string)$hold['reason']
				) {
					'OPT_OUT_PENDING_REVIEW' =>
						'opt_out_hold',
					'BOUNCE_PENDING_REVIEW' =>
						'hard_bounce_hold',
					default => 'communication_hold',
				};
				// The hold alone explains the blocked
				// list entry; do not also report it as
				// a permanent suppression.
				$reasons = array_values(array_diff(
					$reasons, ['suppressed_opt_out']
				));
				$suppression = $this->queryOne(
					$conn,
					"SELECT 1 AS x FROM
					 sales_contact_suppressions
					 WHERE lower(email) = $1",
					[$recipient]
				);
				if ($suppression !== null) {
					$reasons[] = 'suppressed_opt_out';
				}
			}
		}
		$anchorId = (int)$anchor['sales_message_id'];
		// Any commercial reply registered after the
		// anchor was created ends the sequence.
		if ($this->exists(
			$conn,
			"SELECT 1 FROM sales_messages
			 WHERE conversation_id = $1
			   AND direction = 'INBOUND'
			   AND status = 'RECEIVED'
			   AND sales_message_id > $2",
			[$conversationId, $anchorId]
		)) {
			$reasons[] = 'commercial_reply_received';
		}
		// Unresolved relevant inbound events. The
		// interval between IMAP persistence and
		// classification/routing is fail-closed: a
		// relevant PENDING/FAILED/QUARANTINED event with
		// NULL classification, or a persisted commercial
		// reply not yet routed, blocks eligibility just
		// like pending review and ambiguous/opt-out/
		// bounce classifications. Relevance is the exact
		// conversation, the exact recipient as sender /
		// affected / blocking / failed-recipient, or a
		// reply reference to the exact anchor message.
		// Classified auto-reply/OOO with no review
		// required does not block; uncertainty does.
		// No created_at lower bound: an unresolved
		// opt-out/bounce persisted before the anchor is
		// still unresolved after it.
		$anchorProviderId = trim((string)(
			$anchor['provider_message_id'] ?? ''
		));
		$event = $this->queryOne(
			$conn,
			"SELECT classification FROM sales_inbound_events
			 WHERE processing_status NOT IN
			       ('DUPLICATE', 'HISTORICAL')
			   AND review_status <> 'RESOLVED'
			   AND (
			       review_status = 'PENDING_REVIEW'
			       OR classification IN (
			           'AMBIGUOUS', 'UNCLASSIFIED',
			           'OPT_OUT', 'HARD_BOUNCE',
			           'SOFT_BOUNCE'
			       )
			       OR (
			           processing_status IN (
			               'PENDING', 'FAILED',
			               'QUARANTINED'
			           )
			           AND (
			               classification IS NULL
			               OR classification =
			                   'COMMERCIAL_REPLY'
			           )
			       )
			   )
			   AND (
			       conversation_id = $1
			       OR lower(COALESCE(from_email, '')) = $2
			       OR lower(COALESCE(
			           affected_recipient, '')) = $2
			       OR lower(COALESCE(
			           blocking_email, '')) = $2
			       OR lower(trim(COALESCE(
			           headers->>'x_failed_recipients',
			           ''))) = $2
			       OR (
			           $3::text <> ''
			           AND position(
			               lower($3::text) IN lower(
			                   COALESCE(
			                       headers->>'in_reply_to',
			                       ''
			                   ) || ' ' || COALESCE(
			                       headers->>'references', ''
			                   )
			               )
			           ) > 0
			       )
			   )
			 ORDER BY sales_inbound_event_id LIMIT 1",
			[
				$conversationId,
				$recipient ?? '',
				$anchorProviderId,
			]
		);
		if ($event !== null) {
			$reasons[] = match (
				(string)($event['classification'] ?? '')
			) {
				'OPT_OUT' => 'opt_out_hold',
				'HARD_BOUNCE' => 'hard_bounce_hold',
				'SOFT_BOUNCE' => 'soft_bounce_hold',
				'COMMERCIAL_REPLY' =>
					'commercial_reply_received',
				default => 'inbound_pending_review',
			};
		}
		// An unresolved uncertain send anywhere in the
		// conversation blocks the sequence: we do not
		// know what the recipient already received.
		if ($this->exists(
			$conn,
			"SELECT 1 FROM sales_messages
			 WHERE conversation_id = $1
			   AND direction = 'OUTBOUND'
			   AND status IN ('SEND_UNCERTAIN', 'SENDING')",
			[$conversationId]
		)) {
			$reasons[] = 'send_uncertain_unresolved';
		}
		// Conflicting live draft (reply or outreach)
		// other than the draft being evaluated.
		if ($this->exists(
			$conn,
			"SELECT 1 FROM sales_messages
			 WHERE conversation_id = $1
			   AND direction = 'OUTBOUND'
			   AND status IN (
			       'DRAFT', 'PENDING_APPROVAL', 'APPROVED'
			   )
			   AND sales_message_id <> $2",
			[$conversationId, $excludeDraftId ?? 0]
		)) {
			$reasons[] = 'active_draft_conflict';
		}
		// Conflicting live job other than this follow-up.
		// A foreign SCHEDULED follow-up does not block a
		// prepared draft: that scheduled job is the
		// inconsistent one (its anchor cannot be sent
		// yet) and the sweep cancels it, not the draft.
		if ($this->exists(
			$conn,
			"SELECT 1 FROM sales_outreach_jobs
			 WHERE conversation_id = $1
			   AND (
			       status IN ('PENDING', 'PROCESSING')
			       OR (
			           status = 'SCHEDULED'
			           AND NOT (
			               kind = 'FOLLOW_UP'
			               AND $3::int > 0
			           )
			       )
			   )
			   AND sales_outreach_job_id <> $2",
			[
				$conversationId, $excludeJobId ?? 0,
				$excludeDraftId ?? 0,
			]
		)) {
			$reasons[] = 'active_job_conflict';
		}
		if ($requireDue) {
			$dueAt = SalesFollowUpPolicy::dueAt(
				$step, $anchor['sent_at'] ?? null
			);
			if ($dueAt === null) {
				$reasons[] = 'anchor_evidence_missing';
			} elseif (new \DateTimeImmutable(
				'now', new \DateTimeZone('UTC')
			) < $dueAt) {
				$reasons[] = 'interval_not_elapsed';
			}
		}
		return array_values(array_unique($reasons));
	}

	// -------------------------------------------------
	// Sweep: promotion + cancellation of ineligible
	// -------------------------------------------------

	/**
	 * One scheduler sweep inside the outreach worker
	 * cycle: cancel scheduled/due follow-ups that are
	 * no longer eligible (reply, hold, suppression,
	 * identity change, closure...), promote due ones
	 * to PENDING. Never enrolls historical
	 * conversations and never generates/approves/sends.
	 *
	 * @return array{promoted:int,cancelled:int,
	 *   rescheduled:int,errors:string[]}
	 */
	public function sweep(int $limit = 50): array
	{
		$conn = $this->connection();
		$limit = max(1, $limit);
		// Due work first, prepared drafts next, future
		// scheduled jobs only with the remaining budget:
		// a backlog of future/ineligible jobs can never
		// starve due promotion, and a prepared draft
		// that became ineligible is cancelled here
		// instead of lingering as an active conflict.
		$select = "SELECT j.* FROM sales_outreach_jobs j
			 WHERE j.kind = 'FOLLOW_UP'
			   AND %s
			 ORDER BY
			       CASE WHEN j.status IN (
			           'SCHEDULED', 'PENDING'
			       ) THEN 0 ELSE 1 END,
			       j.due_at, j.sales_outreach_job_id
			 LIMIT $1";
		$dueResult = pg_query_params(
			$conn,
			sprintf($select, "(
			       (j.status = 'SCHEDULED'
			        AND j.due_at <= CURRENT_TIMESTAMP)
			       OR j.status = 'PENDING'
			       OR (
			           j.status = 'COMPLETED'
			           AND EXISTS (
			               SELECT 1 FROM sales_messages m
			               WHERE m.sales_message_id =
			                   j.sales_message_id
			                 AND m.status IN (
			                     'DRAFT',
			                     'PENDING_APPROVAL',
			                     'APPROVED'
			                 )
			           )
			       )
			   )"),
			[$limit]
		);
		if ($dueResult === false) {
			throw new \RuntimeException(
				'FOLLOW_UP_UNVERIFIABLE'
			);
		}
		$jobs = [];
		while ($row = pg_fetch_assoc($dueResult)) {
			$jobs[] = $this->normalizeJob($row);
		}
		if (count($jobs) < $limit) {
			$futureResult = pg_query_params(
				$conn,
				sprintf($select, "(
				       j.status = 'SCHEDULED'
				       AND j.due_at >
				           CURRENT_TIMESTAMP
				   )"),
				[$limit - count($jobs)]
			);
			if ($futureResult === false) {
				throw new \RuntimeException(
					'FOLLOW_UP_UNVERIFIABLE'
				);
			}
			while ($row = pg_fetch_assoc($futureResult)) {
				$jobs[] = $this->normalizeJob($row);
			}
		}
		$promoted = 0;
		$cancelled = 0;
		$rescheduled = 0;
		$errors = [];
		foreach ($jobs as $job) {
			try {
				$outcome = $this->sweepJob($conn, $job);
				$promoted += $outcome['promoted'];
				$cancelled += $outcome['cancelled'];
				$rescheduled += $outcome['rescheduled'];
			} catch (\Throwable $e) {
				// One failing job never blocks the rest
				// of the sweep, and the failure is a
				// controlled diagnostic, never ignored.
				$errors[] = SalesAiDraftJobRepository
					::sanitizeError($e->getMessage())
					?: 'FOLLOW_UP_UNVERIFIABLE';
			}
		}
		return [
			'promoted' => $promoted,
			'cancelled' => $cancelled,
			'rescheduled' => $rescheduled,
			'errors' => $errors,
		];
	}

	/** @return array{promoted:int,cancelled:int,
	 *   rescheduled:int} */
	private function sweepJob($conn, array $job): array
	{
		$none = [
			'promoted' => 0, 'cancelled' => 0,
			'rescheduled' => 0,
		];
		$jobId = (int)$job['sales_outreach_job_id'];
		$anchor = $this->fetchMessage(
			$conn, (int)$job['anchor_message_id']
		);
		if ($anchor === null) {
			return $this->cancelJob(
				$jobId, 'anchor_not_sent', null
			) ? array_merge($none, ['cancelled' => 1])
				: $none;
		}
		$draftId = (int)($job['sales_message_id'] ?? 0);
		$reasons = $this->evaluate(
			$conn, $anchor,
			(int)$job['sequence_step'],
			$jobId,
			$job['status'] === 'COMPLETED'
				&& $draftId > 0 ? $draftId : null,
			false
		);
		if ($reasons !== []) {
			if ($this->cancelJob(
				$jobId, $reasons[0], null
			)) {
				return array_merge(
					$none, ['cancelled' => 1]
				);
			}
			// Cancellation refused only legitimately
			// when the draft was sent / is sending /
			// uncertain in the meantime (immutable
			// history); anything else is a diagnostic.
			$fresh = $draftId > 0
				? $this->fetchMessage($conn, $draftId)
				: null;
			if ($fresh !== null && in_array(
				$fresh['status'] ?? '',
				['SENT', 'DELIVERED', 'SENDING',
				 'SEND_UNCERTAIN'],
				true
			)) {
				return $none;
			}
			throw new \RuntimeException(
				'FOLLOW_UP_CANCEL_NOT_APPLIED'
			);
		}
		if (!in_array($job['status'] ?? '', [
			'SCHEDULED', 'PENDING',
		], true)) {
			return $none;
		}
		// Policy may have changed after scheduling:
		// due is always recomputed from the anchor send
		// under the current interval. A longer interval
		// reschedules instead of cancelling; a shorter
		// one makes the job due now.
		$currentDue = SalesFollowUpPolicy::dueAt(
			(int)$job['sequence_step'],
			$anchor['sent_at'] ?? null
		);
		if ($currentDue === null) {
			throw new \RuntimeException(
				'FOLLOW_UP_UNVERIFIABLE'
			);
		}
		$now = new \DateTimeImmutable(
			'now', new \DateTimeZone('UTC')
		);
		$storedDue = SalesFollowUpPolicy::parseUtc(
			$job['due_at'] ?? null
		);
		if ($currentDue > $now) {
			if ($job['status'] === 'PENDING'
				|| $storedDue === null
				|| $storedDue != $currentDue) {
				$update = pg_query_params(
					$conn,
					"UPDATE sales_outreach_jobs
					 SET status = 'SCHEDULED',
					     due_at = $2::timestamptz,
					     next_attempt_at =
					         $2::timestamptz,
claim_token = NULL,
					     claimed_at = NULL,
					     updated_at =
					         CURRENT_TIMESTAMP
					 WHERE sales_outreach_job_id = $1
					   AND status IN (
					       'SCHEDULED', 'PENDING'
					   )",
					[
						$jobId,
						$currentDue->format(
							'Y-m-d H:i:sP'
						),
					]
				);
				if ($update === false) {
					throw new \RuntimeException(
						'FOLLOW_UP_PROMOTION_FAILED'
					);
				}
				if (pg_affected_rows($update) === 1) {
					return array_merge($none, [
						'rescheduled' => 1,
					]);
				}
			}
			return $none;
		}
		if ($job['status'] === 'PENDING') {
			if ($storedDue === null
				|| $storedDue != $currentDue) {
				$update = pg_query_params(
					$conn,
					"UPDATE sales_outreach_jobs
					 SET due_at = $2::timestamptz,
					     updated_at =
					         CURRENT_TIMESTAMP
					 WHERE sales_outreach_job_id = $1
					   AND status = 'PENDING'",
					[
						$jobId,
						$currentDue->format(
							'Y-m-d H:i:sP'
						),
					]
				);
				if ($update === false) {
					throw new \RuntimeException(
						'FOLLOW_UP_PROMOTION_FAILED'
					);
				}
			}
			return $none;
		}
		$update = pg_query_params(
			$conn,
			"UPDATE sales_outreach_jobs
			 SET status = 'PENDING',
			     due_at = $2::timestamptz,
			     next_attempt_at = CURRENT_TIMESTAMP,
			     updated_at = CURRENT_TIMESTAMP
			 WHERE sales_outreach_job_id = $1
			   AND status = 'SCHEDULED'",
			[$jobId, $currentDue->format('Y-m-d H:i:sP')]
		);
		if ($update === false) {
			// Promotion DB failure is surfaced, never
			// silently treated as "not due".
			throw new \RuntimeException(
				'FOLLOW_UP_PROMOTION_FAILED'
			);
		}
		// Affected 0 is a concurrent cancellation/claim
		// race, resolved by the fenced transitions.
		return pg_affected_rows($update) === 1
			? array_merge($none, ['promoted' => 1])
			: $none;
	}

	// -------------------------------------------------
	// Cancellation
	// -------------------------------------------------

	/**
	 * Cancel one unsent follow-up job; its prepared
	 * draft becomes DISCARDED with the reason preserved
	 * (history is kept; it can no longer be edited,
	 * approved or sent, and the step can be explicitly
	 * re-scheduled). Sent/uncertain work is refused.
	 * Safe against
	 * a concurrent worker claim: cancelling a
	 * PROCESSING job clears its claim token, so the
	 * worker's fenced completion writes nothing.
	 */
	public function cancelJob(
		int $jobId,
		string $reason,
		?int $operatorUserId = null
	): bool {
		if (!in_array(
			$reason, SalesFollowUpPolicy::REASONS, true
		)) {
			$reason = 'operator_cancelled';
		}
		$conn = $this->connection();
		$job = $this->fetchJob($conn, $jobId);
		if ($job === null
			|| ($job['kind'] ?? '') !== 'FOLLOW_UP') {
			return false;
		}
		$own = $this->beginIfIdle($conn);
		try {
			$this->lockRecipient(
				$conn, (string)$job['recipient_email']
			);
			$this->lockConversation(
				$conn, (int)$job['conversation_id']
			);
			$cancelled = $this->cancelJobInTransaction(
				$conn, $jobId, $reason, $operatorUserId
			);
			if ($own) {
				$this->commit($conn);
			}
			return $cancelled;
		} catch (\Throwable $e) {
			if ($own) {
				@pg_query($conn, 'ROLLBACK');
			}
			throw $e;
		}
	}

	/**
	 * Cancel one follow-up job inside the caller's
	 * transaction. Only unsent work is cancellable:
	 * a prepared draft (DRAFT/PENDING_APPROVAL/APPROVED)
	 * becomes DISCARDED with its terminal reason
	 * preserved, freeing the step for an explicit
	 * re-schedule; a sent/delivered draft is immutable
	 * history and its job is never cancelled, reopened
	 * or regenerated; SENDING/SEND_UNCERTAIN is
	 * protected until explicit reconciliation resolves
	 * it. A COMPLETED job without a consistent draft
	 * association fails closed (returns false).
	 */
	private function cancelJobInTransaction(
		$conn,
		int $jobId,
		string $reason,
		?int $operatorUserId
	): bool {
		$job = $this->queryOne(
			$conn,
			"SELECT * FROM sales_outreach_jobs
			 WHERE sales_outreach_job_id = $1
			   AND kind = 'FOLLOW_UP'
			 FOR UPDATE",
			[$jobId]
		);
		if ($job === null) {
			return false;
		}
		$job = $this->normalizeJob($job);
		if (!in_array($job['status'] ?? '', [
			'SCHEDULED', 'PENDING',
			'PROCESSING', 'COMPLETED',
		], true)) {
			return false;
		}
		$draftId = (int)($job['sales_message_id'] ?? 0);
		if ($job['status'] === 'COMPLETED'
			&& $draftId <= 0) {
			return false;
		}
		$draft = null;
		if ($draftId > 0) {
			$draft = $this->queryOne(
				$conn,
				"SELECT * FROM sales_messages
				 WHERE sales_message_id = $1
				 FOR UPDATE",
				[$draftId]
			);
			if ($draft === null
				|| ($draft['outreach_kind'] ?? null)
					!== 'FOLLOW_UP'
				|| (int)$draft['conversation_id']
					!== (int)$job['conversation_id']
				|| (int)($draft['follow_up_step'] ?? 0)
					!== (int)($job['sequence_step'] ?? 0)
				|| (int)($draft[
					'follow_up_anchor_message_id'
				] ?? 0) !== (int)($job[
					'anchor_message_id'
				] ?? 0)
				|| mb_strtolower(trim((string)(
					$draft['follow_up_recipient_email']
					?? ''
				))) !== mb_strtolower(trim((string)(
					$job['recipient_email'] ?? ''
				)))) {
				return false;
			}
			if (!in_array($draft['status'] ?? '', [
				'DRAFT', 'PENDING_APPROVAL',
				'APPROVED', 'DISCARDED',
			], true)) {
				// SENT/DELIVERED/SENDING/SEND_UNCERTAIN
				// (or anything unexpected): immutable
				// or protected, never cancelled.
				return false;
			}
		}
		$result = pg_query_params(
			$conn,
			"UPDATE sales_outreach_jobs
			 SET status = 'CANCELLED',
			     cancellation_reason = $2,
			     cancelled_at = CURRENT_TIMESTAMP,
claim_token = NULL,
			     claimed_at = NULL,
			     updated_at = CURRENT_TIMESTAMP
			 WHERE sales_outreach_job_id = $1
			   AND kind = 'FOLLOW_UP'
			   AND status IN (
			       'SCHEDULED', 'PENDING',
			       'PROCESSING', 'COMPLETED'
			   )
			 RETURNING *",
			[$jobId, $reason]
		);
		if ($result === false) {
			throw new \RuntimeException(
				'FOLLOW_UP_UNVERIFIABLE'
			);
		}
		if (pg_num_rows($result) !== 1) {
			return false;
		}
		$job = $this->normalizeJob(
			pg_fetch_assoc($result) ?: []
		);
		if ($draft !== null) {
			// Terminal representation: DISCARDED (the
			// existing terminal draft state). It cannot
			// be edited, approved or sent, does not
			// block other workflows as an active draft,
			// and the partial unique indexes free the
			// step for an explicit re-schedule. History
			// and reason are preserved on the draft and
			// on the cancelled job; a discarded draft is
			// never resurrected.
			$invalidate = pg_query_params(
				$conn,
				"UPDATE sales_messages
				 SET status = 'DISCARDED',
				     approved = FALSE,
				     approved_by_user_id = NULL,
				     approved_at = NULL,
				     outreach_approved_hash = NULL,
				     follow_up_terminal_reason =
				         COALESCE(
				             follow_up_terminal_reason,
				             $2
				         ),
				     follow_up_terminal_at =
				         COALESCE(
				             follow_up_terminal_at,
				             CURRENT_TIMESTAMP
				         ),
				     updated_at = CURRENT_TIMESTAMP
				 WHERE sales_message_id = $1
				   AND outreach_kind = 'FOLLOW_UP'
				   AND status IN (
				       'DRAFT', 'PENDING_APPROVAL',
				       'APPROVED', 'DISCARDED'
				   )",
				[$draftId, $reason]
			);
			if ($invalidate === false
				|| pg_affected_rows($invalidate) !== 1) {
				throw new \RuntimeException(
					'FOLLOW_UP_UNVERIFIABLE'
				);
			}
		}
		$this->audit(
			$conn,
			(int)$job['conversation_id'],
			'follow_up_cancelled',
			$job,
			$operatorUserId
		);
		return true;
	}

	/**
	 * Cancel the job associated with a draft inside the
	 * caller's transaction (operator discard path).
	 * Caller must already hold recipient (6958) then
	 * conversation (6955) locks for this draft.
	 */
	public function cancelForDraftInTransaction(
		$conn,
		int $draftMessageId,
		string $reason,
		?int $operatorUserId = null
	): bool {
		if (!in_array(
			$reason, SalesFollowUpPolicy::REASONS, true
		)) {
			$reason = 'draft_discarded';
		}
		$job = $this->jobForDraft($conn, $draftMessageId);
		if ($job === null) {
			return false;
		}
		return $this->cancelJobInTransaction(
			$conn,
			(int)$job['sales_outreach_job_id'],
			$reason,
			$operatorUserId
		);
	}

	/**
	 * Cancel every live follow-up of a conversation.
	 * Caller may already hold the conversation lock
	 * (inbound reception) inside its transaction; this
	 * never acquires the recipient lock, so the global
	 * order cannot invert. Without an open transaction
	 * it runs in its own.
	 */
	public function cancelForConversation(
		int $conversationId,
		string $reason
	): int {
		$conn = $this->connection();
		$own = $this->beginIfIdle($conn);
		try {
			$this->lockConversation($conn, $conversationId);
			$count = $this->cancelWhereInTransaction(
				$conn,
				'conversation_id = $1',
				[$conversationId],
				$reason,
				null
			);
			if ($own) {
				$this->commit($conn);
			}
			return $count;
		} catch (\Throwable $e) {
			if ($own) {
				@pg_query($conn, 'ROLLBACK');
			}
			throw $e;
		}
	}

	/**
	 * Cancel live follow-ups for an exact recipient
	 * inside the caller's transaction. The caller must
	 * already hold the recipient lock (6958) for this
	 * email (suppression / hold creation); conversation
	 * locks (6955) are then taken in sorted order.
	 */
	public function cancelForRecipientInTransaction(
		$conn,
		string $email,
		string $reason
	): int {
		$email = mb_strtolower(trim($email));
		$result = pg_query_params(
			$conn,
			"SELECT DISTINCT conversation_id
			 FROM sales_outreach_jobs j
			 WHERE j.kind = 'FOLLOW_UP'
			   AND j.recipient_email = $1
			   AND (
			       j.status IN (
			           'SCHEDULED', 'PENDING', 'PROCESSING'
			       )
			       OR (
			           j.status = 'COMPLETED'
			           AND EXISTS (
			               SELECT 1 FROM sales_messages m
			               WHERE m.sales_message_id =
			                   j.sales_message_id
			                 AND m.status IN (
			                     'DRAFT',
			                     'PENDING_APPROVAL',
			                     'APPROVED', 'DISCARDED'
			                 )
			           )
			       )
			   )
			 ORDER BY conversation_id",
			[$email]
		);
		if ($result === false) {
			throw new \RuntimeException(
				'FOLLOW_UP_UNVERIFIABLE'
			);
		}
		$conversations = [];
		while ($row = pg_fetch_assoc($result)) {
			$conversations[] =
				(int)$row['conversation_id'];
		}
		foreach ($conversations as $conversationId) {
			$this->lockConversation($conn, $conversationId);
		}
		return $this->cancelWhereInTransaction(
			$conn,
			'recipient_email = $1',
			[$email],
			$reason,
			null
		);
	}

	private function cancelWhereInTransaction(
		$conn,
		string $where,
		array $params,
		string $reason,
		?int $operatorUserId
	): int {
		$result = pg_query_params(
			$conn,
			"SELECT sales_outreach_job_id
			 FROM sales_outreach_jobs
			 WHERE kind = 'FOLLOW_UP'
			   AND (
			       status IN (
			           'SCHEDULED', 'PENDING', 'PROCESSING'
			       )
			       OR (
			           status = 'COMPLETED'
			           AND EXISTS (
			               SELECT 1 FROM sales_messages m
			               WHERE m.sales_message_id =
			                   sales_outreach_jobs
			                       .sales_message_id
			                 AND m.status IN (
			                     'DRAFT',
			                     'PENDING_APPROVAL',
			                     'APPROVED', 'DISCARDED'
			                 )
			           )
			       )
			   )
			   AND {$where}
			 ORDER BY sales_outreach_job_id",
			$params
		);
		if ($result === false) {
			throw new \RuntimeException(
				'FOLLOW_UP_UNVERIFIABLE'
			);
		}
		$count = 0;
		while ($row = pg_fetch_assoc($result)) {
			if ($this->cancelJobInTransaction(
				$conn,
				(int)$row['sales_outreach_job_id'],
				$reason,
				$operatorUserId
			)) {
				$count++;
			}
		}
		return $count;
	}

	// -------------------------------------------------
	// Draft generation (deterministic, fenced)
	// -------------------------------------------------

	/**
	 * Prepare the follow-up draft for a claimed job.
	 * Eligibility is re-evaluated under the recipient
	 * and conversation locks in the same transaction
	 * that inserts the draft and completes the job, so
	 * a reply/hold/suppression/cancellation racing
	 * generation either lands first (job cancelled,
	 * nothing generated) or waits for the locks and
	 * then cancels the prepared draft's approval path.
	 *
	 * @throws DraftGenerationDefinitiveException when
	 *   the job was cancelled as ineligible or fenced
	 */
	public function generateDraftForJob(
		array $job,
		string $claimToken
	): int {
		$conn = $this->connection();
		$jobId = (int)$job['sales_outreach_job_id'];
		$callerConversationId = (int)(
			$job['conversation_id'] ?? 0
		);
		$callerRecipient = mb_strtolower(trim((string)(
			$job['recipient_email'] ?? ''
		)));
		$own = $this->beginIfIdle($conn);
		if (!$own) {
			throw new \RuntimeException(
				'FOLLOW_UP_UNVERIFIABLE'
			);
		}
		try {
			$this->lockRecipient(
				$conn, (string)$job['recipient_email']
			);
			$this->lockConversation(
				$conn, (int)$job['conversation_id']
			);
			$locked = $this->queryOne(
				$conn,
				"SELECT * FROM sales_outreach_jobs
				 WHERE sales_outreach_job_id = $1
				   AND kind = 'FOLLOW_UP'
				   AND status = 'PROCESSING'
				   AND claim_token = $2
				 FOR UPDATE",
				[$jobId, $claimToken]
			);
			if ($locked === null) {
				@pg_query($conn, 'ROLLBACK');
				throw new DraftGenerationDefinitiveException(
					'FOLLOW_UP_JOB_FENCED'
				);
			}
			$job = $this->normalizeJob($locked);
			if ((int)$job['conversation_id']
					!== $callerConversationId
				|| mb_strtolower(trim((string)(
					$job['recipient_email'] ?? ''
				))) !== $callerRecipient) {
				@pg_query($conn, 'ROLLBACK');
				throw new DraftGenerationDefinitiveException(
					'FOLLOW_UP_JOB_FENCED'
				);
			}
			$anchor = $this->fetchMessage(
				$conn, (int)$job['anchor_message_id']
			);
			if ($anchor === null) {
				$this->cancelJobInTransaction(
					$conn, $jobId, 'anchor_not_sent', null
				);
				$this->commit($conn);
				throw new DraftGenerationDefinitiveException(
					'FOLLOW_UP_CANCELLED: anchor_not_sent'
				);
			}
			$reasons = $this->evaluate(
				$conn, $anchor,
				(int)$job['sequence_step'],
				$jobId, null, true
			);
			if ($reasons !== []) {
				if ($reasons === ['interval_not_elapsed']) {
					// Policy interval lengthened after
					// scheduling: reschedule to the
					// current due date, never cancel
					// and never generate early.
					$currentDue = SalesFollowUpPolicy
						::dueAt(
							(int)$job['sequence_step'],
							$anchor['sent_at'] ?? null
						);
					if ($currentDue === null) {
						throw new \RuntimeException(
							'FOLLOW_UP_UNVERIFIABLE'
						);
					}
					$update = pg_query_params(
						$conn,
						"UPDATE sales_outreach_jobs
						 SET status = 'SCHEDULED',
						     due_at = $3::timestamptz,
						     next_attempt_at =
						         $3::timestamptz,
claim_token = NULL,
						     claimed_at = NULL,
						     updated_at =
						         CURRENT_TIMESTAMP
						 WHERE sales_outreach_job_id = $1
						   AND status = 'PROCESSING'
AND claim_token = $2",
						[
							$jobId, $claimToken,
							$currentDue->format(
								'Y-m-d H:i:sP'
							),
						]
					);
					if ($update === false
						|| pg_affected_rows($update)
							!== 1) {
						@pg_query($conn, 'ROLLBACK');
						throw new
							DraftGenerationDefinitiveException(
							'FOLLOW_UP_JOB_FENCED'
						);
					}
					$this->commit($conn);
					throw new
						DraftGenerationDefinitiveException(
						'FOLLOW_UP_RESCHEDULED: '
						. 'interval_not_elapsed'
					);
				}
				$this->cancelJobInTransaction(
					$conn, $jobId, $reasons[0], null
				);
				$this->commit($conn);
				throw new DraftGenerationDefinitiveException(
					'FOLLOW_UP_CANCELLED: '
					. implode(',', $reasons)
				);
			}
			$ctx = $this->fetchContext(
				$conn, (int)$job['conversation_id']
			);
			if ($ctx === null) {
				throw new \RuntimeException(
					'FOLLOW_UP_UNVERIFIABLE'
				);
			}
			[, , $company, $contact] = $ctx;
			$language = SalesOutreachPolicy::language(
				$job['request_payload']['language'] ?? null,
				$contact,
				$company
			);
			$context = SalesOutreachPolicy::context(
				$company, $contact, $language
			);
			$draft = SalesFollowUpPolicy::templateDraft(
				$context, $anchor,
				(int)$job['sequence_step']
			);
			$validation = SalesFollowUpPolicy::validateDraft(
				$draft, $context, $anchor,
				(int)$job['sequence_step']
			);
			if (!$validation['valid']) {
				throw new DraftGenerationDefinitiveException(
					'FOLLOW_UP_TEMPLATE_INVALID: '
					. implode(',', $validation['errors'])
				);
			}
			$snapshot = SalesOutreachPolicy::snapshot(
				$company, $contact, $language,
				SalesFollowUpPolicy::TEMPLATE_MODEL,
				null,
				[
					'method' => 'template_follow_up',
					'model' =>
						SalesFollowUpPolicy::TEMPLATE_MODEL,
					'failure_category' => null,
					'correlation_id' => null,
					'personalization' =>
						$draft['personalization'],
					'personalization_limitation' =>
						$draft[
							'personalization_limitation'
						] ?? null,
					'evidence_refs_used' =>
						$validation['claim_refs'],
				]
			);
			$snapshot['follow_up'] = [
				'step' => (int)$job['sequence_step'],
				'anchor_message_id' =>
					(int)$job['anchor_message_id'],
				'anchor_subject' =>
					$anchor['subject'] ?? null,
				'anchor_sent_at' =>
					$anchor['sent_at'] ?? null,
				'due_at' => $job['due_at'] ?? null,
				'policy_version' =>
					SalesFollowUpPolicy::VERSION,
				'job_id' => $jobId,
			];
			$insert = pg_query_params(
				$conn,
				"INSERT INTO sales_messages (
					conversation_id, direction, sender_type,
					subject, message, status, ai_generated,
					ai_model, approved, outreach_kind,
					outreach_snapshot, outreach_claim_refs,
					outreach_language,
					outreach_recipient_contact_id,
					outreach_product_knowledge_version,
					outreach_snapshot_hash,
					outreach_company_id, outreach_channel,
					outreach_assertions,
					follow_up_step,
					follow_up_anchor_message_id,
					follow_up_recipient_email,
					updated_at
				) VALUES (
					$1,'OUTBOUND','AI',$2,$3,
					'PENDING_APPROVAL',FALSE,$4,FALSE,
					'FOLLOW_UP',$5::jsonb,$6::jsonb,$7,$8,
					$9,$10,$11,'EMAIL',$12::jsonb,
					$13,$14,$15,CURRENT_TIMESTAMP
				) RETURNING sales_message_id",
				[
					(int)$job['conversation_id'],
					$draft['subject'],
					$draft['message'],
					SalesFollowUpPolicy::TEMPLATE_MODEL,
					json_encode($snapshot) ?: '{}',
					json_encode($validation['claim_refs'])
						?: '[]',
					$language,
					(int)$job['sales_contact_id'],
					SalesProductKnowledge::VERSION,
					$snapshot['hash'],
					(int)$job['sales_company_id'],
					json_encode($validation['assertions'])
						?: '[]',
					(int)$job['sequence_step'],
					(int)$job['anchor_message_id'],
					(string)$job['recipient_email'],
				]
			);
			if ($insert === false
				|| pg_num_rows($insert) !== 1) {
				throw new \RuntimeException(
					'FOLLOW_UP_UNVERIFIABLE'
				);
			}
			$messageId = (int)pg_fetch_result($insert, 0, 0);
			$done = pg_query_params(
				$conn,
				"UPDATE sales_outreach_jobs
				 SET status = 'COMPLETED',
				     claim_token = NULL,
				     claimed_at = NULL,
				     sales_message_id = $3,
				     updated_at = CURRENT_TIMESTAMP
				 WHERE sales_outreach_job_id = $1
				   AND status = 'PROCESSING'
				   AND claim_token = $2",
				[$jobId, $claimToken, $messageId]
			);
			if ($done === false
				|| pg_affected_rows($done) !== 1) {
				@pg_query($conn, 'ROLLBACK');
				throw new DraftGenerationDefinitiveException(
					'FOLLOW_UP_JOB_FENCED'
				);
			}
			$job['sales_message_id'] = $messageId;
			$this->audit(
				$conn,
				(int)$job['conversation_id'],
				'follow_up_draft_prepared',
				$job,
				null
			);
			$this->commit($conn);
			return $messageId;
		} catch (\Throwable $e) {
			if (pg_transaction_status($conn)
					!== PGSQL_TRANSACTION_IDLE) {
				@pg_query($conn, 'ROLLBACK');
			}
			throw $e;
		}
	}

	// -------------------------------------------------
	// Read model for the frontend
	// -------------------------------------------------

	/**
	 * Follow-up state for one conversation: every job
	 * (audit history included) plus whether the
	 * operator may schedule the next step manually and
	 * why not. Presentation only; scheduling revalidates.
	 */
	public function stateForConversation(
		int $conversationId
	): array {
		$conn = $this->connection();
		$result = pg_query_params(
			$conn,
			"SELECT * FROM sales_outreach_jobs
			 WHERE conversation_id = $1
			   AND kind = 'FOLLOW_UP'
			 ORDER BY sequence_step,
			          sales_outreach_job_id",
			[$conversationId]
		);
		if ($result === false) {
			throw new \RuntimeException(
				'FOLLOW_UP_UNVERIFIABLE'
			);
		}
		$jobs = [];
		while ($row = pg_fetch_assoc($result)) {
			$jobs[] = self::publicView(
				$this->normalizeJob($row)
			);
		}
		// Latest sent anchor that could schedule next.
		$anchorRow = $this->queryOne(
			$conn,
			"SELECT * FROM sales_messages
			 WHERE conversation_id = $1
			   AND direction = 'OUTBOUND'
			   AND outreach_kind IN ('INITIAL', 'FOLLOW_UP')
			   AND status IN ('SENT', 'DELIVERED')
			 ORDER BY sales_message_id DESC LIMIT 1",
			[$conversationId]
		);
		$canSchedule = false;
		$nextStep = null;
		$anchorId = null;
		$reasons = [];
		if ($anchorRow !== null) {
			$nextStep = SalesFollowUpPolicy::nextStepForAnchor(
				$anchorRow
			);
			$anchorId = (int)$anchorRow['sales_message_id'];
			if ($nextStep === null) {
				$reasons = ['max_steps_reached'];
			} else {
				$live = $this->liveJobForStep(
					$conn, $conversationId, $nextStep
				);
				if ($live !== null) {
					$reasons = ['active_job_conflict'];
				} else {
					$reasons = $this->evaluate(
						$conn, $anchorRow, $nextStep,
						null, null, false
					);
					$canSchedule = $reasons === [];
				}
			}
		}
		return [
			'jobs' => $jobs,
			'can_schedule' => $canSchedule,
			'next_step' => $nextStep,
			'anchor_message_id' => $anchorId,
			'schedule_blocked_reasons' => $reasons,
			'policy' => SalesFollowUpPolicy::config(),
		];
	}

	public static function publicView(array $job): array
	{
		$status = (string)($job['status'] ?? '');
		return [
			'sales_outreach_job_id' =>
				(int)($job['sales_outreach_job_id'] ?? 0),
			'kind' => 'FOLLOW_UP',
			'status' => $status,
			// Lifecycle label key for the frontend:
			// scheduled/due/processing/draft_prepared/
			// cancelled/failed.
			'lifecycle' => match ($status) {
				'SCHEDULED' => 'scheduled',
				'PENDING' => 'due',
				'PROCESSING' => 'processing',
				'COMPLETED' => 'draft_prepared',
				'CANCELLED' => 'cancelled',
				default => 'failed',
			},
			'sequence_step' =>
				isset($job['sequence_step'])
					? (int)$job['sequence_step'] : null,
			'anchor_message_id' =>
				isset($job['anchor_message_id'])
					? (int)$job['anchor_message_id'] : null,
			'sales_message_id' =>
				isset($job['sales_message_id'])
					? (int)$job['sales_message_id'] : null,
			'recipient_email' =>
				$job['recipient_email'] ?? null,
			'due_at' => $job['due_at'] ?? null,
			'attempts' => (int)($job['attempts'] ?? 0),
			'next_attempt_at' =>
				$job['next_attempt_at'] ?? null,
			'cancellation_reason' =>
				$job['cancellation_reason'] ?? null,
			'cancelled_at' => $job['cancelled_at'] ?? null,
			'last_error' => isset($job['last_error'])
				? SalesAiDraftJobRepository::sanitizeError(
					(string)$job['last_error']
				) : null,
			'created_at' => $job['created_at'] ?? null,
			'updated_at' => $job['updated_at'] ?? null,
		];
	}

	// -------------------------------------------------
	// Internals
	// -------------------------------------------------

	private function audit(
		$conn,
		int $conversationId,
		string $type,
		array $job,
		?int $operatorUserId
	): void {
		$lead = $this->queryOne(
			$conn,
			'SELECT sales_lead_id FROM sales_conversations
			 WHERE conversation_id = $1',
			[$conversationId]
		);
		if ($lead === null) {
			throw new \RuntimeException(
				'FOLLOW_UP_UNVERIFIABLE'
			);
		}
		$result = pg_query_params(
			$conn,
			"INSERT INTO sales_activities (
				sales_lead_id, activity_type, description,
				metadata, created_by_type, created_by_user_id
			) VALUES ($1,$2,$3,$4::jsonb,$5,$6)",
			[
				(int)$lead['sales_lead_id'],
				$type,
				$job['cancellation_reason'] ?? $type,
				json_encode([
					'job_id' =>
						(int)$job['sales_outreach_job_id'],
					'conversation_id' => $conversationId,
					'sequence_step' =>
						$job['sequence_step'] ?? null,
					'anchor_message_id' =>
						$job['anchor_message_id'] ?? null,
					'sales_message_id' =>
						$job['sales_message_id'] ?? null,
					'due_at' => $job['due_at'] ?? null,
					'cancellation_reason' =>
						$job['cancellation_reason'] ?? null,
					'policy_version' =>
						SalesFollowUpPolicy::VERSION,
				]) ?: '{}',
				$operatorUserId !== null ? 'USER' : 'SYSTEM',
				$operatorUserId,
			]
		);
		if ($result === false) {
			throw new \RuntimeException(
				'FOLLOW_UP_UNVERIFIABLE'
			);
		}
	}

	private function anchorRecipientEmail(
		array $anchor
	): ?string {
		$snapshot = $anchor['outreach_snapshot'] ?? null;
		if (is_string($snapshot)) {
			$decoded = json_decode($snapshot, true);
			$snapshot = is_array($decoded) ? $decoded : null;
		}
		$email = is_array($snapshot)
			? mb_strtolower(trim((string)(
				$snapshot['recipient_email'] ?? ''
			))) : '';
		if ($email === ''
			&& ($anchor['outreach_kind'] ?? '')
				=== 'FOLLOW_UP') {
			$email = mb_strtolower(trim((string)(
				$anchor['follow_up_recipient_email'] ?? ''
			)));
		}
		return $email !== ''
			&& filter_var($email, FILTER_VALIDATE_EMAIL)
			? $email : null;
	}

	/** @return array{0:array,1:array,2:array,3:array}|null */
	private function fetchContext(
		$conn,
		int $conversationId
	): ?array {
		$conversation = $this->queryOne(
			$conn,
			'SELECT * FROM sales_conversations
			 WHERE conversation_id = $1',
			[$conversationId]
		);
		if ($conversation === null
			|| (int)($conversation['sales_contact_id'] ?? 0)
				<= 0) {
			return null;
		}
		$lead = $this->queryOne(
			$conn,
			'SELECT * FROM sales_leads
			 WHERE sales_lead_id = $1',
			[(int)$conversation['sales_lead_id']]
		);
		$contact = $this->queryOne(
			$conn,
			'SELECT * FROM sales_contacts
			 WHERE sales_contact_id = $1',
			[(int)$conversation['sales_contact_id']]
		);
		if ($lead === null || $contact === null) {
			return null;
		}
		$company = $this->queryOne(
			$conn,
			'SELECT * FROM sales_companies
			 WHERE sales_company_id = $1',
			[(int)$lead['sales_company_id']]
		);
		if ($company === null) {
			return null;
		}
		// JSONB columns arrive as strings; the policy
		// layer decodes where it needs to.
		return [$conversation, $lead, $company, $contact];
	}

	private function fetchMessage(
		$conn,
		int $messageId
	): ?array {
		return $this->queryOne(
			$conn,
			'SELECT * FROM sales_messages
			 WHERE sales_message_id = $1',
			[$messageId]
		);
	}

	private function fetchJob($conn, int $jobId): ?array
	{
		$row = $this->queryOne(
			$conn,
			'SELECT * FROM sales_outreach_jobs
			 WHERE sales_outreach_job_id = $1',
			[$jobId]
		);
		return $row !== null
			? $this->normalizeJob($row) : null;
	}

	private function liveJobForStep(
		$conn,
		int $conversationId,
		int $step
	): ?array {
		$row = $this->queryOne(
			$conn,
			"SELECT * FROM sales_outreach_jobs
			 WHERE conversation_id = $1
			   AND kind = 'FOLLOW_UP'
			   AND sequence_step = $2
			   AND status IN (
			       'SCHEDULED', 'PENDING',
			       'PROCESSING', 'COMPLETED'
			   )
			 ORDER BY sales_outreach_job_id LIMIT 1",
			[$conversationId, $step]
		);
		return $row !== null
			? $this->normalizeJob($row) : null;
	}

	private function jobForDraft(
		$conn,
		int $draftMessageId
	): ?array {
		$row = $this->queryOne(
			$conn,
			"SELECT * FROM sales_outreach_jobs
			 WHERE kind = 'FOLLOW_UP'
			   AND sales_message_id = $1
			 ORDER BY sales_outreach_job_id DESC LIMIT 1",
			[$draftMessageId]
		);
		return $row !== null
			? $this->normalizeJob($row) : null;
	}

	private function normalizeJob(array $row): array
	{
		foreach ([
			'sales_outreach_job_id', 'sales_company_id',
			'conversation_id', 'sales_contact_id',
			'attempts',
		] as $key) {
			$row[$key] = (int)($row[$key] ?? 0);
		}
		foreach ([
			'user_id', 'sequence_step', 'anchor_message_id',
			'sales_message_id', 'target_message_id',
		] as $key) {
			$row[$key] = isset($row[$key])
				? (int)$row[$key] : null;
		}
		$payload = $row['request_payload'] ?? null;
		$row['request_payload'] = is_string($payload)
			? (json_decode($payload, true) ?: [])
			: (is_array($payload) ? $payload : []);
		return $row;
	}

	private function queryOne(
		$conn,
		string $sql,
		array $params
	): ?array {
		$result = pg_query_params($conn, $sql, $params);
		if ($result === false) {
			throw new \RuntimeException(
				'FOLLOW_UP_UNVERIFIABLE'
			);
		}
		return pg_num_rows($result) === 1
			? (pg_fetch_assoc($result) ?: null) : null;
	}

	private function exists(
		$conn,
		string $sql,
		array $params
	): bool {
		$result = pg_query_params($conn, $sql, $params);
		if ($result === false) {
			throw new \RuntimeException(
				'FOLLOW_UP_UNVERIFIABLE'
			);
		}
		return pg_num_rows($result) > 0;
	}

	private function beginIfIdle($conn): bool
	{
		if (pg_transaction_status($conn)
				!== PGSQL_TRANSACTION_IDLE) {
			return false;
		}
		if (!pg_query(
			$conn, 'BEGIN ISOLATION LEVEL READ COMMITTED'
		)) {
			throw new \RuntimeException(
				'FOLLOW_UP_UNVERIFIABLE'
			);
		}
		return true;
	}

	private function commit($conn): void
	{
		if (!pg_query($conn, 'COMMIT')) {
			throw new \RuntimeException(
				'FOLLOW_UP_UNVERIFIABLE'
			);
		}
	}

	private function lockRecipient($conn, string $email): void
	{
		$lock = pg_query_params(
			$conn,
			'SELECT pg_advisory_xact_lock(6958, hashtext($1))',
			[mb_strtolower(trim($email))]
		);
		if ($lock === false) {
			throw new \RuntimeException(
				'FOLLOW_UP_UNVERIFIABLE'
			);
		}
	}

	private function lockConversation(
		$conn,
		int $conversationId
	): void {
		$lock = pg_query_params(
			$conn,
			'SELECT pg_advisory_xact_lock(6955, $1)',
			[$conversationId]
		);
		if ($lock === false) {
			throw new \RuntimeException(
				'FOLLOW_UP_UNVERIFIABLE'
			);
		}
	}
}
