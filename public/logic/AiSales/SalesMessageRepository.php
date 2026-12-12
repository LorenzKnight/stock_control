<?php

namespace App\AiSales;

class SalesMessageRepository
{
	public function findByConversationId(
		int $conversationId
	): array {
		$result = \select_from(
			"sales_messages",
			[
				"sales_message_id",
				"conversation_id",
				"direction",
				"sender_type",
				"subject",
				"message",
				"provider_message_id",
				"source_inbound_message_id",
				"status",
				"ai_generated",
				"ai_model",
				"approved",
				"approved_by_user_id",
				"approved_at",
				"sent_at",
				"received_at",
				"created_at",
				"updated_at"
			],
			[
				"conversation_id" => $conversationId
			],
			[
				// Deterministic order even when messages share
				// the same created_at timestamp. The helper
				// appends the direction to the raw clause.
				"order_by" => "created_at ASC, sales_message_id",
				"order_direction" => "ASC",
				"return_type" => "array"
			]
		);

		if (!is_array($result)) {
			throw new \RuntimeException(
				"SalesMessageRepository expected an array response."
			);
		}

		return $result;
	}


	public function findByProviderMessageId(
		string $providerMessageId
	): ?array {
		$normalizedId = trim(
			$providerMessageId,
			" <> \t\n\r"
		);

		if ($normalizedId === '') {
			return null;
		}

		$candidates = [
			$normalizedId,
			'<' . $normalizedId . '>'
		];

		foreach ($candidates as $candidate) {
			$result = \select_from(
				"sales_messages",
				[
					"sales_message_id",
					"conversation_id",
					"direction",
					"status",
					"provider_message_id"
				],
				[
					"provider_message_id" => $candidate
				],
				[
					"fetch_first" => true,
					"return_type" => "array"
				]
			);

			if (!is_array($result)) {
				throw new \RuntimeException(
					"Invalid sales message lookup response."
				);
			}

			if (
				!empty($result["success"]) &&
				!empty($result["data"])
			) {
				return $result["data"];
			}
		}

		return null;
	}


    public function findById(
		int $salesMessageId
	): ?array {
		$result = \select_from(
			"sales_messages",
			[
				"sales_message_id",
				"conversation_id",
				"direction",
				"sender_type",
				"subject",
				"message",
				"status",
				"ai_generated",
				"approved",
				"approved_by_user_id",
				"approved_at",
				"sent_at",
				"received_at",
				"created_at",
				"updated_at"
			],
			[
				"sales_message_id" => $salesMessageId
			],
			[
				"fetch_first" => true,
				"return_type" => "array"
			]
		);

		if (!is_array($result)) {
			throw new \RuntimeException(
				"SalesMessageRepository expected an array response."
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


	public function approve(
		int $salesMessageId,
		int $approvedByUserId
	): void {
		$result = \update_table(
			"sales_messages",
			[
				"status" => "APPROVED",
				"approved" => true,
				"approved_by_user_id" => $approvedByUserId,
				"approved_at" => date("Y-m-d H:i:s"),
				"updated_at" => date("Y-m-d H:i:s")
			],
			[
				"sales_message_id" => $salesMessageId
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
				"Could not approve sales message."
			);
		}
	}


	public function markAsSent(
		int $salesMessageId,
		string $sentAt,
		?string $providerMessageId = null
	): void {
		$result = \update_table(
			"sales_messages",
			[
				"status" => "SENT",
				"provider_message_id" => $providerMessageId,
				"sent_at" => $sentAt,
				"updated_at" => $sentAt
			],
			[
				"sales_message_id" => $salesMessageId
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
				"Could not mark sales message as sent."
			);
		}
	}


	public function createInbound(
		array $data
	): int {
		$result = \insert_into(
			"sales_messages",
			$data,
			[
				"id" => "sales_message_id",
				"return_type" => "array"
			]
		);

		if (
			!is_array($result) ||
			empty($result["success"]) ||
			empty($result["id"])
		) {
			throw new \RuntimeException(
				$result["message"]
					?? "Could not create inbound sales message."
			);
		}

		return (int)$result["id"];
	}


	public function createAiDraft(
		array $data
	): int {
		$result = \insert_into(
			"sales_messages",
			$data,
			[
				"id" => "sales_message_id",
				"return_type" => "array"
			]
		);

		if (
			!is_array($result) ||
			empty($result["success"]) ||
			empty($result["id"])
		) {
			throw new \RuntimeException(
				$result["message"]
					?? "Could not create AI sales draft."
			);
		}

		return (int)$result["id"];
	}

	public function findUnreadByUser(int $userId): array
	{
		if ($userId <= 0) {
			throw new \InvalidArgumentException(
				"Invalid user ID."
			);
		}

		$result = \select_from(
			"sales_messages sm
			INNER JOIN sales_conversations sc
				ON sc.conversation_id = sm.conversation_id
			INNER JOIN sales_leads sl
				ON sl.sales_lead_id = sc.sales_lead_id
			LEFT JOIN sales_message_reads smr
				ON smr.sales_message_id = sm.sales_message_id
				AND smr.user_id = {$userId}",
			[
				"sm.sales_message_id AS sales_message_id",
				"sc.conversation_id AS conversation_id",
				"sl.sales_company_id AS sales_company_id"
			],
			[
				"sm.direction" => "INBOUND",
				"sm.status" => "RECEIVED",
				"smr.sales_message_id" => null
			],
			[
				"return_type" => "array"
			]
		);

		if (!is_array($result)) {
			throw new \RuntimeException(
				"Invalid unread messages response."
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
				"Could not retrieve unread messages."
			);
		}

		return array_values($result["data"] ?? []);
	}


	public function markConversationAsRead(
		int $userId,
		int $conversationId
	): int {
		if ($userId <= 0 || $conversationId <= 0) {
			throw new \InvalidArgumentException(
				"Invalid user or conversation ID."
			);
		}

		return $this->markUnreadMessagesAsRead(
			$userId,
			"conversation_id",
			$conversationId
		);
	}


	public function markCompanyAsRead(
		int $userId,
		int $companyId
	): int {
		if ($userId <= 0 || $companyId <= 0) {
			throw new \InvalidArgumentException(
				"Invalid user or company ID."
			);
		}

		return $this->markUnreadMessagesAsRead(
			$userId,
			"sales_company_id",
			$companyId
		);
	}


	public function markConversationAsUnread(
		int $userId,
		int $conversationId
	): int {
		if ($userId <= 0 || $conversationId <= 0) {
			throw new \InvalidArgumentException(
				"Invalid user or conversation ID."
			);
		}

		$result = \select_from(
			"sales_message_reads smr
			INNER JOIN sales_messages sm
				ON sm.sales_message_id = smr.sales_message_id",
			[
				"sm.sales_message_id AS sales_message_id"
			],
			[
				"sm.conversation_id" => $conversationId,
				"sm.direction" => "INBOUND",
				"sm.status" => "RECEIVED",
				"smr.user_id" => $userId
			],
			[
				"order_by" => "sm.created_at",
				"order_direction" => "DESC",
				"limit" => 1,
				"fetch_first" => true,
				"return_type" => "array"
			]
		);

		if (!is_array($result)) {
			throw new \RuntimeException(
				"Invalid sales message lookup response."
			);
		}

		if (empty($result["success"])) {
			if (($result["message"] ?? '') === "No records found") {
				return 0;
			}

			throw new \RuntimeException(
				"Could not retrieve conversation messages."
			);
		}

		$messageId = (int)$result["data"]["sales_message_id"];

		$deleted = \delete_from(
			"sales_message_reads",
			[
				"sales_message_id" => $messageId,
				"user_id" => $userId
			],
			[
				"return_type" => "array"
			]
		);

		if (!is_array($deleted) || empty($deleted["success"])) {
			throw new \RuntimeException(
				"Could not mark conversation as unread."
			);
		}

		return (int)($deleted["count"] ?? 0);
	}


	private function markUnreadMessagesAsRead(
		int $userId,
		string $field,
		int $targetId
	): int {
		$messages = $this->findUnreadByUser($userId);
		$markedRead = 0;

		foreach ($messages as $message) {
			if ((int)$message[$field] !== $targetId) {
				continue;
			}

			$messageId = (int)$message["sales_message_id"];

			$result = \insert_into(
				"sales_message_reads",
				[
					"sales_message_id" => $messageId,
					"user_id" => $userId
				],
				[
					"return_type" => "array"
				]
			);

			if (empty($result["success"])) {
				// Otra solicitud pudo registrar la lectura.
				$existing = \select_from(
					"sales_message_reads",
					["sales_message_id"],
					[
						"sales_message_id" => $messageId,
						"user_id" => $userId
					],
					[
						"fetch_first" => true,
						"return_type" => "array"
					]
				);

				if (empty($existing["success"])) {
					throw new \RuntimeException(
						"Could not mark sales message as read."
					);
				}

				continue;
			}

			$markedRead++;
		}

		return $markedRead;
	}


	public function findBySourceInboundMessageId(
		int $sourceInboundMessageId
	): ?array {
		if ($sourceInboundMessageId <= 0) {
			throw new \InvalidArgumentException(
				"Invalid source inbound message ID."
			);
		}

		$result = \select_from(
			"sales_messages",
			[
				"sales_message_id",
				"conversation_id",
				"direction",
				"status",
				"source_inbound_message_id",
				"ai_model",
				"created_at"
			],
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
				"Invalid AI draft lookup response."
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
				$result["message"] ??
				"Could not retrieve AI draft."
			);
		}

		return $result["data"] ?? null;
	}


	public function acquireAiDraftLock(
		int $conversationId
	): bool {
		if ($conversationId <= 0) {
			throw new \InvalidArgumentException(
				"Invalid conversation ID."
			);
		}

		global $sql;

		if (!$sql) {
			$sql = \get_pg_connection();
		}

		$result = pg_query_params(
			$sql,
			"SELECT pg_try_advisory_lock(6953, $1)",
			[$conversationId]
		);

		if ($result === false) {
			throw new \RuntimeException(
				"Could not acquire AI draft lock."
			);
		}

		return pg_fetch_result($result, 0, 0) === 't';
	}


	public function releaseAiDraftLock(
		int $conversationId
	): void {
		global $sql;

		if (!$sql) {
			throw new \RuntimeException(
				"PostgreSQL connection unavailable."
			);
		}

		$result = pg_query_params(
			$sql,
			"SELECT pg_advisory_unlock(6953, $1)",
			[$conversationId]
		);

		if (
			$result === false ||
			pg_fetch_result($result, 0, 0) !== 't'
		) {
			throw new \RuntimeException(
				"Could not release AI draft lock."
			);
		}
	}
}