<?php

namespace App\AiSales;

/**
 * Worker for asynchronous initial outreach generation.
 * Generates a PENDING_APPROVAL draft only; never approves
 * or sends. Eligibility is re-checked at generation time.
 */
class SalesOutreachJobProcessor
{
	public function __construct(
		private SalesOutreachJobRepository $jobs,
		private SalesMessageService $messages
	) {
	}

	public function process(int $limit = 10): array
	{
		$stats = [
			'processed' => 0,
			'completed' => 0,
			'failed' => 0,
			'errors' => [],
		];
		for ($i = 0; $i < max(1, $limit); $i++) {
			$job = $this->jobs->claimNext();
			if ($job === null) {
				break;
			}
			$stats['processed']++;
			$token = (string)($job['claim_token'] ?? '');
			try {
				$payload = $job['request_payload'] ?? [];
				$result = $this->messages
					->generateFirstOutreach(
						(int)$job['conversation_id'],
						60,
						$payload['language'] ?? null,
						$this->jobs->suppressedEmails()
					);
				$messageId = (int)(
					$result['sales_message_id'] ?? 0
				);
				if ($messageId <= 0
					|| !$this->jobs->markCompleted(
						(int)$job['sales_outreach_job_id'],
						$token,
						$messageId
					)) {
					throw new \RuntimeException(
						'Outreach job completion was fenced out.'
					);
				}
				$stats['completed']++;
			} catch (DraftGenerationDefinitiveException $e) {
				$this->jobs->recordFailure(
					(int)$job['sales_outreach_job_id'],
					$token,
					$e->getMessage(),
					true
				);
				$stats['failed']++;
				$stats['errors'][] = $e->getMessage();
			} catch (\Throwable $e) {
				$this->jobs->recordFailure(
					(int)$job['sales_outreach_job_id'],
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
