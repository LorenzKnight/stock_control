<?php
namespace App\AiSales;

class SalesAiDraftJobProcessor
{
    public function __construct(
        private SalesAiDraftJobRepository $jobs,
        private SalesMessageRepository $messages,
        private SalesMessageService $service
    ) {}


    public function process(int $limit = 10): array
    {
        $stats = [
            "processed" => 0,
            "completed" => 0,
            "failed" => 0,
            "skipped" => 0,
            "errors" => []
        ];

        $pendingJobs = $this->jobs->findPendingJobs(
            $limit
        );

        foreach ($pendingJobs as $job) {
            $sourceId = (int)(
                $job["source_inbound_message_id"] ?? 0
            );

            if ($sourceId <= 0) {
                $stats["skipped"]++;
                continue;
            }

            $stats["processed"]++;

            try {
                $existingDraft = $this->messages
                    ->findBySourceInboundMessageId(
                        $sourceId
                    );

                if ($existingDraft !== null) {
                    $this->jobs->markCompleted($sourceId);

                    $stats["completed"]++;
                    continue;
                }

                $sourceMessage = $this->messages
                    ->findById($sourceId);

                if (
                    $sourceMessage === null ||
                    $sourceMessage["direction"] !== "INBOUND" ||
                    $sourceMessage["status"] !== "RECEIVED"
                ) {
                    throw new \RuntimeException(
                        "Invalid source inbound message."
                    );
                }

                $conversationId = (int)(
                    $sourceMessage["conversation_id"] ?? 0
                );

                $this->service->generateAiDraft(
                    $conversationId
                );

                $this->jobs->markCompleted(
                    $sourceId
                );

                $stats["completed"]++;

            } catch (\Throwable $e) {
                try {
                    $this->jobs->recordFailure(
                        $sourceId,
                        $e->getMessage()
                    );

                    $stats["failed"]++;

                } catch (\Throwable $jobError) {
                    $stats["errors"][] = [
                        "source_id" => $sourceId,
                        "error" => $jobError->getMessage()
                    ];
                }

                error_log(
                    "[AI Sales] Draft job {$sourceId}: " .
                    $e->getMessage()
                );
            }
        }

        return $stats;
    }
}
