<?php
namespace App\AiSales;

class SalesAiDraftJobRepository
{
    public function findBySourceInboundMessageId(
        int $sourceInboundMessageId
    ): ?array {
        if ($sourceInboundMessageId <= 0) {
            throw new \InvalidArgumentException(
                "Invalid source inbound message ID."
            );
        }

        $result = \select_from(
            "sales_ai_draft_jobs",
            ["*"],
            [
                "source_inbound_message_id" =>
                    $sourceInboundMessageId
            ],
            [
                "fetch_first" => true,
                "return_type" => "array"
            ]
        );

        if (!is_array($result)) {
            throw new \RuntimeException(
                "Invalid AI draft job lookup response."
            );
        }

        if (empty($result["success"])) {
            if (
                ($result["message"] ?? '') ===
                "No records found"
            ) {
                return null;
            }

            throw new \RuntimeException(
                "Could not retrieve AI draft job."
            );
        }

        return $result["data"] ?? null;
    }


    public function enqueue(
        int $sourceInboundMessageId
    ): void {
        if ($sourceInboundMessageId <= 0) {
            throw new \InvalidArgumentException(
                "Invalid source inbound message ID."
            );
        }

        if (
            $this->findBySourceInboundMessageId(
                $sourceInboundMessageId
            ) !== null
        ) {
            return;
        }

        $result = \insert_into(
            "sales_ai_draft_jobs",
            [
                "source_inbound_message_id" =>
                    $sourceInboundMessageId,
                "status" => "PENDING",
                "attempts" => 0
            ],
            [
                "return_type" => "array"
            ]
        );

        if (
            !is_array($result) ||
            empty($result["success"])
        ) {
            throw new \RuntimeException(
                "Could not enqueue AI draft generation."
            );
        }
    }


    public function findPendingJobs(int $limit = 10): array
    {
        if ($limit < 1 || $limit > 100) {
            throw new \InvalidArgumentException(
                "Limit must be between 1 and 100."
            );
        }

        $result = \select_from(
            "sales_ai_draft_jobs",
            [
                "source_inbound_message_id",
                "status",
                "attempts",
                "next_attempt_at"
            ],
            [
                "status" => "PENDING",
                "next_attempt_at" => [
                    "condition" => "<=",
                    "value" => date("Y-m-d H:i:s")
                ]
            ],
            [
                "order_by" => "next_attempt_at",
                "order_direction" => "ASC",
                "limit" => $limit,
                "return_type" => "array"
            ]
        );

        if (!is_array($result)) {
            throw new \RuntimeException(
                "Invalid pending AI draft jobs response."
            );
        }

        if (empty($result["success"])) {
            if (
                ($result["message"] ?? '') ===
                "No records found"
            ) {
                return [];
            }

            throw new \RuntimeException(
                $result["message"] ??
                "Could not retrieve pending AI draft jobs."
            );
        }

        return array_values($result["data"] ?? []);
    }


    public function markCompleted(
        int $sourceInboundMessageId
    ): void {
        if ($sourceInboundMessageId <= 0) {
            throw new \InvalidArgumentException(
                "Invalid source inbound message ID."
            );
        }

        $result = \update_table(
            "sales_ai_draft_jobs",
            [
                "status" => "COMPLETED",
                "last_error" => null,
                "updated_at" => date("Y-m-d H:i:s")
            ],
            [
                "source_inbound_message_id" =>
                    $sourceInboundMessageId
            ],
            [
                "return_type" => "array"
            ]
        );

        if (!is_array($result) || empty($result["success"])) {
            throw new \RuntimeException(
                "Could not complete AI draft job."
            );
        }
    }


    public function recordFailure(
        int $sourceInboundMessageId,
        string $error,
        int $maxAttempts = 3
    ): void {
        if ($sourceInboundMessageId <= 0 || $maxAttempts <= 0) {
            throw new \InvalidArgumentException(
                "Invalid AI draft retry parameters."
            );
        }

        $job = $this->findBySourceInboundMessageId(
            $sourceInboundMessageId
        );

        if ($job === null) {
            throw new \RuntimeException(
                "AI draft job not found."
            );
        }

        if ($job["status"] !== "PENDING") {
            throw new \RuntimeException(
                "Only pending AI draft jobs can be retried."
            );
        }

        $attempts = (int)$job["attempts"] + 1;

        $status = $attempts >= $maxAttempts
            ? "FAILED"
            : "PENDING";

        $nextAttemptAt = date(
            "Y-m-d H:i:s",
            time() + (60 * (2 ** ($attempts - 1)))
        );

        $result = \update_table(
            "sales_ai_draft_jobs",
            [
                "status" => $status,
                "attempts" => $attempts,
                "last_error" => substr($error, 0, 2000),
                "next_attempt_at" => $nextAttemptAt,
                "updated_at" => date("Y-m-d H:i:s")
            ],
            [
                "source_inbound_message_id" =>
                    $sourceInboundMessageId
            ],
            [
                "return_type" => "array"
            ]
        );

        if (!is_array($result) || empty($result["success"])) {
            throw new \RuntimeException(
                "Could not update AI draft retry status."
            );
        }
    }
}
