<?php
namespace App\AiSales;

/**
 * Processes claimed AI draft jobs. No database
 * transaction is held during the external AI call:
 * claiming, generation and completion are separate
 * short operations guarded by the claim token.
 *
 * Human approval remains mandatory: generated drafts
 * stay PENDING_APPROVAL and nothing is sent here.
 */
class SalesAiDraftJobProcessor
{
    public function __construct(
        private SalesAiDraftJobRepository $jobs,
        private SalesMessageRepository $messages,
        private SalesMessageService $service
    ) {}

    public function process(int $limit = 10): array
    {
        if ($limit < 1 || $limit > 100) {
            throw new \InvalidArgumentException(
                "Limit must be between 1 and 100."
            );
        }

        $stats = [
            "processed" => 0,
            "completed" => 0,
            "failed" => 0,
            "released" => 0,
            "skipped" => 0,
            "errors" => []
        ];

        for ($i = 0; $i < $limit; $i++) {
            $claimToken = bin2hex(random_bytes(16));
            $job = $this->jobs->claimNext($claimToken);

            if ($job === null) {
                break;
            }

            $sourceId = (int)(
                $job["source_inbound_message_id"] ?? 0
            );

            if ($sourceId <= 0) {
                $stats["skipped"]++;
                continue;
            }

            $stats["processed"]++;

            try {
                // Reconcile: a draft already exists for
                // this exact source, do not call the AI.
                $existingDraft = $this->messages
                    ->findBySourceInboundMessageId(
                        $sourceId
                    );

                if ($existingDraft !== null) {
                    $this->complete(
                        $sourceId,
                        $claimToken,
                        $stats
                    );
                    continue;
                }

                $sourceMessage = $this->messages
                    ->findById($sourceId);

                if (
                    $sourceMessage === null ||
                    $sourceMessage["direction"] !== "INBOUND" ||
                    $sourceMessage["status"] !== "RECEIVED"
                ) {
                    throw new \InvalidArgumentException(
                        "Invalid source inbound message."
                    );
                }

                $conversationId = (int)(
                    $sourceMessage["conversation_id"] ?? 0
                );

                $draft = $this->service->generateAiDraft(
                    $conversationId,
                    $sourceId
                );

                if (
                    (int)(
                        $draft["source_inbound_message_id"]
                        ?? 0
                    ) !== $sourceId
                ) {
                    throw new \RuntimeException(
                        "Generated draft does not belong " .
                        "to the job source message."
                    );
                }

                $this->complete(
                    $sourceId,
                    $claimToken,
                    $stats
                );

            } catch (\Throwable $e) {
                $this->handleFailure(
                    $sourceId,
                    $claimToken,
                    $e,
                    $stats
                );
            }
        }

        return $stats;
    }

    private function complete(
        int $sourceId,
        string $claimToken,
        array &$stats
    ): void {
        if (
            $this->jobs->markCompleted(
                $sourceId,
                $claimToken
            )
        ) {
            $stats["completed"]++;
        } else {
            // Ownership was lost (job recovered as
            // abandoned); the new owner decides.
            $stats["skipped"]++;
            error_log(
                "[AI Sales] Draft job {$sourceId}: " .
                "completion skipped, ownership lost."
            );
        }
    }

    private function handleFailure(
        int $sourceId,
        string $claimToken,
        \Throwable $e,
        array &$stats
    ): void {
        $message = $e->getMessage();

        try {
            if (
                str_contains(
                    $message,
                    "already running for this conversation"
                )
            ) {
                // Advisory lock held elsewhere: retry
                // soon without consuming an attempt.
                $this->jobs->releaseWithoutAttempt(
                    $sourceId,
                    $claimToken
                );
                $stats["released"]++;
            } else {
                $updated = $this->jobs->recordFailure(
                    $sourceId,
                    $claimToken,
                    $message,
                    $this->isDefinitive($e)
                );

                if ($updated === null) {
                    $stats["skipped"]++;
                } else {
                    $stats["failed"]++;
                }
            }
        } catch (\Throwable $jobError) {
            $stats["errors"][] = [
                "source_id" => $sourceId,
                "error" => SalesAiDraftJobRepository
                    ::sanitizeError(
                        $jobError->getMessage()
                    )
            ];
        }

        error_log(
            "[AI Sales] Draft job {$sourceId}: " .
            SalesAiDraftJobRepository::sanitizeError(
                $message
            )
        );
    }

    private function isDefinitive(
        \Throwable $e
    ): bool {
        if ($e instanceof \InvalidArgumentException) {
            return true;
        }

        $message = $e->getMessage();

        foreach (
            [
                "not found for conversation",
                "not found for lead",
                "Sales conversation not found",
                "Sales lead not found",
                "Sales company not found",
                "Invalid source inbound message"
            ] as $needle
        ) {
            if (str_contains($message, $needle)) {
                return true;
            }
        }

        return false;
    }
}
