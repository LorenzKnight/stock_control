<?php

namespace App\AiSales;

/**
 * Worker for asynchronous outreach generation/regeneration.
 * Generates PENDING_APPROVAL drafts only; never approves or
 * sends. Eligibility and identity are re-checked at
 * generation time and persistence is fenced by claim token
 * (see SalesMessageRepository::*Fenced), so a late worker
 * cannot overwrite manual edits, approval or a newer draft.
 */
class SalesOutreachJobProcessor
{
	public function __construct(
		private SalesOutreachJobRepository $jobs,
		private SalesMessageService $messages,
		private ?SalesFollowUpService $followUps = null
	) {
		$this->followUps ??= new SalesFollowUpService();
	}

	public function process(int $limit = 10): array
	{
		$stats = [
			'processed' => 0,
			'completed' => 0,
			'failed' => 0,
			'follow_up_promoted' => 0,
			'follow_up_cancelled' => 0,
			'follow_up_rescheduled' => 0,
			'errors' => [],
		];
		// Phase 5C-1 sweep in the same worker cycle:
		// cancel no-longer-eligible follow-ups and
		// promote due ones. Never enrolls historical
		// conversations, never approves or sends.
		try {
			$sweep = $this->followUps->sweep();
			$stats['follow_up_promoted'] =
				$sweep['promoted'];
			$stats['follow_up_cancelled'] =
				$sweep['cancelled'];
			$stats['follow_up_rescheduled'] =
				$sweep['rescheduled'];
			foreach ($sweep['errors'] as $error) {
				$stats['errors'][] =
					SalesAiDraftJobRepository
						::sanitizeError((string)$error);
			}
		} catch (\Throwable $e) {
			$stats['errors'][] =
				SalesAiDraftJobRepository::sanitizeError(
					$e->getMessage()
				);
		}
		for ($i = 0; $i < max(1, $limit); $i++) {
			try {
				$job = $this->jobs->claimNext();
			} catch (\Throwable $e) {
				$stats['errors'][] =
					SalesAiDraftJobRepository
						::sanitizeError($e->getMessage());
				break;
			}
			if ($job === null) {
				break;
			}
			$stats['processed']++;
			$token = (string)($job['claim_token'] ?? '');
			$jobId = (int)$job['sales_outreach_job_id'];
			try {
				$payload = $job['request_payload'] ?? [];
				// Generation/regeneration never carries a
				// communication confirmation, including
				// payloads queued by older versions: the
				// operator confirms explicitly at approval.
				$fence = [
					'job_id' => $jobId,
					'claim_token' => $token,
					'company_id' =>
						(int)$job['sales_company_id'],
					'conversation_id' =>
						(int)$job['conversation_id'],
					'contact_id' =>
						(int)$job['sales_contact_id'],
					'target_message_id' =>
						$job['target_message_id'] ?? null,
				];
				if (($job['kind'] ?? 'INITIAL') === 'FOLLOW_UP') {
					// Deterministic template draft only;
					// eligibility revalidated under locks
					// inside generation. Ineligibility
					// cancels the job there and surfaces
					// as FOLLOW_UP_CANCELLED below.
					$this->followUps->generateDraftForJob(
						$job, $token
					);
					$stats['completed']++;
					continue;
				}
				if (($job['kind'] ?? 'INITIAL') === 'REGENERATE') {
					$ok = $this->messages
						->regenerateInitialOutreach(
							(int)$job['target_message_id'],
							(string)$job['expected_updated_at'],
							$this->jobs->suppressedEmails(),
							null,
							$fence
						);
					if (!$ok) {
						// Manual edit / approval / newer
						// draft won; preserve it. The
						// fenced persistence wrote nothing.
						throw new DraftGenerationDefinitiveException(
							'OUTREACH_JOB_FENCED'
						);
					}
					// Fenced persistence completed the job
					// in the same transaction.
					$stats['completed']++;
					continue;
				}
				$result = $this->messages
					->generateFirstOutreach(
						(int)$job['conversation_id'],
						60,
						$payload['language'] ?? null,
						$this->jobs->suppressedEmails(),
						null,
						$fence,
						(int)$job['sales_contact_id'],
						(int)$job['sales_company_id']
					);
				$messageId = (int)(
					$result['sales_message_id'] ?? 0
				);
				if ($messageId <= 0) {
					throw new DraftGenerationDefinitiveException(
						'OUTREACH_JOB_FENCED'
					);
				}
				if (!empty($result['created'])) {
					// createOutreachDraftFenced already
					// completed the job transactionally.
					$stats['completed']++;
					continue;
				}
				// Pre-existing initial draft for the scope:
				// complete this job against it, fenced.
				if (!$this->jobs->markCompleted(
					$jobId,
					$token,
					$messageId
				)) {
					throw new DraftGenerationDefinitiveException(
						'OUTREACH_JOB_FENCED'
					);
				}
				$stats['completed']++;
			} catch (DraftGenerationDefinitiveException $e) {
				if (str_starts_with(
					$e->getMessage(), 'FOLLOW_UP_RESCHEDULED'
				)) {
					// Interval lengthened after
					// scheduling; job is SCHEDULED at
					// the current due date, not failed.
					$stats['follow_up_rescheduled']++;
					continue;
				}
				if (str_starts_with(
					$e->getMessage(), 'FOLLOW_UP_CANCELLED'
				)) {
					// Already cancelled with its reason
					// inside generation; not a failure
					// and never retried.
					$stats['follow_up_cancelled']++;
					continue;
				}
				$this->jobs->recordFailure(
					$jobId,
					$token,
					$e->encodedDiagnostics(),
					true
				);
				$stats['failed']++;
				$stats['errors'][] =
					SalesAiDraftJobRepository::sanitizeError(
						$e->getMessage()
					);
			} catch (\Throwable $e) {
				$this->jobs->recordFailure(
					$jobId,
					$token,
					$e->getMessage(),
					false
				);
				$stats['failed']++;
				$stats['errors'][] =
					SalesAiDraftJobRepository::sanitizeError(
						$e->getMessage()
					);
			}
		}
		return $stats;
	}
}
