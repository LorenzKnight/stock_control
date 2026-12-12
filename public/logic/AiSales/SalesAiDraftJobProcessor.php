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
            "recovered" => 0,
            "skipped" => 0,
            "errors" => []
        ];

        $stats["recovered"] =
            $this->jobs->recoverAbandoned();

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
                    if (
                        !$this->isValidDraft($existingDraft)
                    ) {
                        throw new
                            DraftGenerationDefinitiveException(
                                "Existing draft for source " .
                                "message is not valid."
                            );
                    }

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
                    throw new
                        DraftGenerationDefinitiveException(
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
        try {
            if (
                $e instanceof
                    DraftGenerationLockConflictException
            ) {
                // Advisory lock held elsewhere: retry
                // soon without consuming an attempt.
                if (
                    $this->jobs->releaseWithoutAttempt(
                        $sourceId,
                        $claimToken
                    )
                ) {
                    $stats["released"]++;
                } else {
                    $stats["skipped"]++;
                }
            } else {
                $updated = $this->jobs->recordFailure(
                    $sourceId,
                    $claimToken,
                    $this->safeErrorMessage($e),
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
                "error" => "Could not update draft job."
            ];
        }

        error_log(
            "[AI Sales] Draft job {$sourceId}: " .
            $this->safeErrorMessage($e)
        );
    }

    /**
     * Controlled, safe error text for storage and logs:
     * our own definitive messages verbatim, everything
     * else reduced to a sanitized first line so provider
     * responses, email bodies and credentials are never
     * persisted.
     */
    private function safeErrorMessage(
        \Throwable $e
    ): string {
        if (
            $e instanceof
                DraftGenerationDefinitiveException ||
            $e instanceof
                DraftGenerationLockConflictException
        ) {
            return $e->getMessage();
        }

        // Controlled categories only: never persist
        // provider responses, email bodies or secrets.
        $message = $e->getMessage();
        $type = (new \ReflectionClass($e))
            ->getShortName();

        if (
            str_contains($message, 'AI Sales Agent') ||
            str_contains($message, 'AI provider')
        ) {
            return "AI provider request failed ({$type}).";
        }

        if (
            str_contains($message, 'PostgreSQL') ||
            str_contains($message, 'pg_')
        ) {
            return "Database operation failed ({$type}).";
        }

        return "Unexpected draft generation error " .
            "({$type}).";
    }

    private function isValidDraft(array $draft): bool
    {
        return ($draft["direction"] ?? '') === "OUTBOUND"
            && in_array(
                $draft["status"] ?? '',
                [
                    "DRAFT",
                    "PENDING_APPROVAL",
                    "APPROVED",
                    "SENT",
                    "DELIVERED"
                ],
                true
            );
    }

    private function isDefinitive(
        \Throwable $e
    ): bool {
        return $e instanceof
                DraftGenerationDefinitiveException
            || $e instanceof \InvalidArgumentException;
    }
}
