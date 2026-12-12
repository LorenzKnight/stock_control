<?php

namespace App\AiSales;

class SalesConversationRepository
{
	public function findByLeadId(
		int $salesLeadId
	): array {
		$result = \select_from(
			"sales_conversations",
			[
				"conversation_id",
				"sales_lead_id",
				"sales_contact_id",
				"channel",
				"subject",
				"external_thread_id",
				"status",
				"started_at",
				"last_message_at",
				"created_at",
				"updated_at"
			],
			[
				"sales_lead_id" => $salesLeadId
			],
			[
				"order_by" => "created_at",
				"order_direction" => "DESC",
				"return_type" => "array"
			]
		);

		if (!is_array($result)) {
			throw new \RuntimeException(
				"SalesConversationRepository expected an array response."
			);
		}

		return $result;
	}


	public function findById(
		int $conversationId
	): ?array {
		$result = \select_from(
			"sales_conversations",
			[
				"conversation_id",
				"sales_lead_id",
				"sales_contact_id",
				"channel",
				"subject",
				"status",
				"last_message_at"
			],
			[
				"conversation_id" => $conversationId
			],
			[
				"fetch_first" => true,
				"return_type" => "array"
			]
		);

		if (!is_array($result)) {
			throw new \RuntimeException(
				"SalesConversationRepository expected an array response."
			);
		}

		if (
			empty($result["success"]) ||
			empty($result["data"])
		) {
			return null;
		}

		return $result["data"];
	}


	public function markWaitingReply(
		int $conversationId,
		string $lastMessageAt
	): void {
		$result = \update_table(
			"sales_conversations",
			[
				"status" => "WAITING_REPLY",
				"last_message_at" => $lastMessageAt,
				"updated_at" => $lastMessageAt
			],
			[
				"conversation_id" => $conversationId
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
				"Could not update sales conversation after sending message."
			);
		}
	}


	public function markOpenAfterReply(
		int $conversationId,
		string $lastMessageAt
	): void {
		$result = \update_table(
			"sales_conversations",
			[
				"status" => "OPEN",
				"last_message_at" => $lastMessageAt,
				"updated_at" => $lastMessageAt
			],
			[
				"conversation_id" => $conversationId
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
				"Could not update sales conversation after receiving reply."
			);
		}
	}


	public function create(
		array $data
	): int {
		$result =
			\insert_into(
				"sales_conversations",
				$data,
				[
					"id" =>
						"conversation_id",

					"return_type" =>
						"array"
				]
			);


		if (
			!is_array($result) ||
			empty($result["success"]) ||
			empty($result["id"])
		) {
			throw new \RuntimeException(
				$result["message"]
					?? "Could not create sales conversation."
			);
		}


		return (int)$result["id"];
	}


	public function updateSubject(
		int $conversationId,
		?string $subject
	): void {
		$result =
			\update_table(
				"sales_conversations",
				[
					"subject" =>
						$subject,

					"updated_at" =>
						date(
							"Y-m-d H:i:s"
						)
				],
				[
					"conversation_id" =>
						$conversationId
				],
				[
					"return_type" =>
						"array"
				]
			);


		if (
			!is_array($result) ||
			empty($result["success"])
		) {
			throw new \RuntimeException(
				"Could not update sales conversation subject."
			);
		}
	}

	/**
	 * Mark waiting for reply without overwriting a
	 * newer inbound state received while sending.
	 */
	public function markWaitingReplyIfNotNewer(
		int $conversationId,
		string $lastMessageAt
	): bool {
		global $sql;

		if (!$sql) {
			$sql = \get_pg_connection();
		}

		$result = pg_query_params(
			$sql,
			"UPDATE sales_conversations
			 SET status = 'WAITING_REPLY',
			     last_message_at = $2,
			     updated_at = $2
			 WHERE conversation_id = $1
			   AND (
			       last_message_at IS NULL
			       OR last_message_at <= $2
			   )
			 RETURNING conversation_id",
			[$conversationId, $lastMessageAt]
		);

		if ($result === false) {
			throw new \RuntimeException(
				"Could not update sales conversation."
			);
		}

		return pg_num_rows($result) === 1;
	}
}
