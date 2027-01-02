<?php

namespace App\AiSales;

/**
 * Global advisory lock acquisition order (never invert):
 *
 *   6954 message send (session, try-lock)
 *   -> 6958 recipient (session in claimForSend,
 *      transaction-scoped in approve/suppression)
 *   -> 6955 conversation (transaction-scoped)
 *
 * Inbound reception takes its message-id lock before
 * 6955 and never acquires 6954/6958 afterwards, so it
 * cannot form a cycle with approval, claim or
 * suppression. The remaining namespaces (6953 draft,
 * 6956 discard/retry, 6957 qualification, 6961 outreach
 * scope) are each acquired alone, never nested inside
 * the locks above. Every acquisition result is checked;
 * transaction-scoped locks release on COMMIT/ROLLBACK,
 * and the session locks are released by
 * releaseSendLock() on every non-confirmed path.
 */
class SalesMessageRepository
{
    private static array $heldSendLocks = [];
    private static array $heldRecipientLocks = [];

    private SalesOperationalNotifier $notifier;

    public function __construct(
        ?SalesOperationalNotifier $notifier = null
    ) {
        $this->notifier = $notifier
            ?? new SalesOperationalNotifier();
    }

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
				"reply_generation_method",
				"reply_template_key",
				"reply_language",
				"reply_recipient_contact_id",
				"reply_recipient_email",
				"approved",
				"approved_by_user_id",
				"approved_at",
				"provider_message_id",
				"source_inbound_message_id",
				"reply_generation_method",
				"reply_template_key",
				"reply_language",
				"reply_recipient_contact_id",
				"reply_recipient_email",
				"outreach_kind",
				"outreach_snapshot",
				"outreach_claim_refs",
				"outreach_language",
				"outreach_recipient_contact_id",
				"outreach_product_knowledge_version",
				"outreach_snapshot_hash",
				"outreach_company_id",
				"outreach_channel",
				"outreach_assertions",
				"outreach_approved_hash",
				"follow_up_step",
				"follow_up_anchor_message_id",
				"follow_up_recipient_email",
				"follow_up_terminal_reason",
				"follow_up_terminal_at",
				"in_reply_to_provider_message_id",
				"email_references",
				"sent_at",
				"smtp_accepted_at",
				"send_resolved_at",
				"send_attempt_started_at",
				"send_error",
				"post_send_pending",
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
				"provider_message_id",
				"source_inbound_message_id",
				"reply_generation_method",
				"reply_template_key",
				"reply_language",
				"reply_recipient_contact_id",
				"reply_recipient_email",
				"outreach_kind",
				"outreach_snapshot",
				"outreach_claim_refs",
				"outreach_language",
				"outreach_recipient_contact_id",
				"outreach_product_knowledge_version",
				"outreach_snapshot_hash",
				"outreach_company_id",
				"outreach_channel",
				"outreach_assertions",
				"outreach_approved_hash",
				"follow_up_step",
				"follow_up_anchor_message_id",
				"follow_up_recipient_email",
				"follow_up_terminal_reason",
				"follow_up_terminal_at",
				"in_reply_to_provider_message_id",
				"email_references",
				"sent_at",
				"smtp_accepted_at",
				"send_attempt_started_at",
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
		int $approvedByUserId,
		string $expectedUpdatedAt,
		?string $approvedHash = null,
		?array $outreachSnapshot = null
	): void {
		$conn = $this->connection();
		// Follow-up approval binds to the persisted
		// recipient snapshot: a caller snapshot naming a
		// different recipient is rejected before any
		// lock is taken on the wrong identity.
		$followUpRecipientEmail = null;
		$kindPre = pg_query_params(
			$conn,
			'SELECT outreach_kind, '
			. 'lower(trim(COALESCE('
			. 'follow_up_recipient_email, \'\'))) '
			. 'FROM sales_messages '
			. 'WHERE sales_message_id = $1',
			[$salesMessageId]
		);
		if ($kindPre === false
			|| pg_num_rows($kindPre) !== 1) {
			throw new \RuntimeException(
				'OUTREACH_STALE: follow_up_unverifiable'
			);
		}
		if (pg_fetch_result($kindPre, 0, 0) === 'FOLLOW_UP') {
			$followUpRecipientEmail = trim((string)
				pg_fetch_result($kindPre, 0, 1));
			if ($followUpRecipientEmail === '') {
				throw new \RuntimeException(
					'FOLLOW_UP_INELIGIBLE: identity_changed'
				);
			}
			if (is_array($outreachSnapshot)
				&& $outreachSnapshot !== []
				&& mb_strtolower(trim((string)(
					$outreachSnapshot['recipient_email']
					?? ''
				))) !== $followUpRecipientEmail) {
				throw new \RuntimeException(
					'FOLLOW_UP_INELIGIBLE: '
					. 'recipient_mismatch'
				);
			}
		}
		// Reply drafts (source inbound, no outreach snapshot)
		// get the same fail-closed suppression/hold gate as
		// outreach: exact conversation recipient, recipient
		// lock 6958 before conversation lock 6955.
		$replyRecipientEmail = null;
		if (!is_array($outreachSnapshot)
			|| $outreachSnapshot === []) {
			$src = pg_query_params(
				$conn,
				'SELECT source_inbound_message_id '
				. 'FROM sales_messages '
				. 'WHERE sales_message_id = $1',
				[$salesMessageId]
			);
			if ($src === false) {
				throw new \RuntimeException(
					'OUTREACH_STALE: suppression_unverifiable'
				);
			}
			if (pg_num_rows($src) === 1
				&& pg_fetch_result($src, 0, 0) !== null) {
				$replyRecipientEmail =
					$this->recipientEmailForMessage(
						$salesMessageId
					);
				if ($replyRecipientEmail === null) {
					throw new \RuntimeException(
						'OUTREACH_STALE: missing_recipient'
					);
				}
			}
		}

		if (
			pg_transaction_status($conn) !== PGSQL_TRANSACTION_IDLE ||
			!pg_query($conn, "BEGIN ISOLATION LEVEL READ COMMITTED")
		) {
			throw new \RuntimeException(
				"Could not begin approval transaction."
			);
		}

		try {
			$message = \select_from(
				"sales_messages",
				[
					"conversation_id"
				],
				[
					"sales_message_id" => $salesMessageId
				],
				[
					"fetch_first" => true,
					"return_type" => "array"
				]
			);

			if (
				!is_array($message) ||
				empty($message["success"]) ||
				empty($message["data"]["conversation_id"])
			) {
				throw new \RuntimeException(
					"Could not find sales message."
				);
			}

			$conversationId = (int)$message["data"]["conversation_id"];

			// Global lock order: recipient (6958) before
			// conversation (6955), matching claimForSend()
			// (6954 -> 6958 -> 6955) and suppression
			// (6958 alone). Taking 6955 first here could
			// deadlock against a claim holding the
			// recipient session lock and waiting for 6955.
			$recipientEmail = $replyRecipientEmail;
			if (is_array($outreachSnapshot) && $outreachSnapshot !== []) {
				$recipientEmail = mb_strtolower(trim((string)($outreachSnapshot['recipient_email'] ?? '')));
				if ($recipientEmail === '') throw new \RuntimeException('OUTREACH_STALE: missing_recipient');
				$recipientLock = pg_query_params($conn, "SELECT pg_advisory_xact_lock(6958, hashtext($1))", [$recipientEmail]);
				if ($recipientLock === false) throw new \RuntimeException('OUTREACH_STALE: suppression_unverifiable');
			}

			if ($followUpRecipientEmail !== null
				&& $recipientEmail === null) {
				$recipientEmail = $followUpRecipientEmail;
				$recipientLock = pg_query_params($conn, "SELECT pg_advisory_xact_lock(6958, hashtext($1))", [$followUpRecipientEmail]);
				if ($recipientLock === false) throw new \RuntimeException('OUTREACH_STALE: suppression_unverifiable');
			}
			if ($replyRecipientEmail !== null) {
				$recipientLock = pg_query_params($conn, "SELECT pg_advisory_xact_lock(6958, hashtext($1))", [$replyRecipientEmail]);
				if ($recipientLock === false) throw new \RuntimeException('OUTREACH_STALE: suppression_unverifiable');
				// Recipient identity must not have changed
				// between derivation and lock acquisition.
				if ($this->recipientEmailForMessage($salesMessageId) !== $replyRecipientEmail) {
					throw new \RuntimeException('OUTREACH_STALE: recipient_changed');
				}
				// Exact identity: snapshot contact/email must
				// still be the conversation contact. A contact
				// email change after draft creation blocks
				// approval instead of redirecting the draft.
				$identity = pg_query_params($conn,
					"SELECT 1 FROM sales_messages m
					 JOIN sales_conversations conv
					   ON conv.conversation_id = m.conversation_id
					 JOIN sales_contacts c
					   ON c.sales_contact_id = conv.sales_contact_id
					 WHERE m.sales_message_id = $1
					   AND m.reply_recipient_contact_id IS NOT NULL
					   AND m.reply_recipient_contact_id =
					       conv.sales_contact_id
					   AND lower(trim(m.reply_recipient_email)) = $2
					   AND lower(trim(c.email)) = $2
					   AND COALESCE(c.do_not_contact, FALSE) = FALSE
					   AND upper(COALESCE(conv.status, 'OPEN'))
					       <> 'CLOSED'",
					[$salesMessageId, $replyRecipientEmail]);
				if ($identity === false) {
					throw new \RuntimeException('OUTREACH_STALE: suppression_unverifiable');
				}
				if (pg_num_rows($identity) !== 1) {
					throw new \RuntimeException('OUTREACH_STALE: recipient_changed');
				}
			}
			// Serialize with inbound reception (6955).
			$convLock = pg_query_params(
				$conn,
				"SELECT pg_advisory_xact_lock(6955, $1)",
				[$conversationId]
			);

			if ($convLock === false) {
				throw new \RuntimeException(
					"Could not acquire conversation lock."
				);
			}

			if ($recipientEmail !== null && $recipientEmail !== '') {
				// Suppression is checked only while holding
				// the recipient lock, so a concurrent
				// suppressEmail() cannot interleave between
				// this check and the approval transition.
				// Suppression and active communication
				// holds (pending-review opt-out/bounce)
				// both block approval, checked only
				// while holding the recipient lock.
				$suppressed = pg_query_params($conn, "SELECT 1 FROM sales_contact_suppressions WHERE lower(email)=$1 UNION ALL SELECT 1 FROM sales_communication_holds WHERE lower(email)=$1 AND status='ACTIVE'", [$recipientEmail]);
				if ($suppressed === false) throw new \RuntimeException('OUTREACH_STALE: suppression_unverifiable');
				if (pg_num_rows($suppressed) > 0) throw new \RuntimeException('OUTREACH_STALE: suppressed_opt_out');
			}
			// Phase 5C-1: follow-up eligibility is
			// revalidated under 6958 -> 6955 in this
			// same transaction. A cancelled sequence, a
			// reply after the anchor, a hold/suppression,
			// identity change, closure or an unelapsed
			// interval can never be approved.
			$kindRow = pg_query_params($conn, 'SELECT outreach_kind FROM sales_messages WHERE sales_message_id = $1', [$salesMessageId]);
			if ($kindRow === false || pg_num_rows($kindRow) !== 1) throw new \RuntimeException('OUTREACH_STALE: follow_up_unverifiable');
			if (pg_fetch_result($kindRow, 0, 0) === 'FOLLOW_UP') {
				$reasons = (new SalesFollowUpService($conn))->draftIneligibilityReasons($salesMessageId, $recipientEmail, ['PENDING_APPROVAL']);
				if ($reasons !== []) throw new \RuntimeException('FOLLOW_UP_INELIGIBLE: ' . implode(',', $reasons));
			}
			// update_table() only supports CURRENT_TIMESTAMP
			// expressions, so outreach scope columns are only
			// written when a snapshot is being persisted;
			// omitting them preserves existing values.
			$updateData = [
				"status" => "APPROVED",
				"approved" => true,
				"approved_by_user_id" => $approvedByUserId,
				"approved_at" => [
					"expression" => "CURRENT_TIMESTAMP"
				],
				"outreach_approved_hash" => $approvedHash,
				"updated_at" => [
					"expression" => "CURRENT_TIMESTAMP"
				]
			];
			if (is_array($outreachSnapshot) && $outreachSnapshot !== []) {
				$updateData["outreach_snapshot"] =
					json_encode($outreachSnapshot);
				$updateData["outreach_snapshot_hash"] =
					$outreachSnapshot['hash'] ?? null;
				$updateData["outreach_company_id"] =
					isset($outreachSnapshot['company_id'])
						? (int)$outreachSnapshot['company_id']
						: null;
				$updateData["outreach_recipient_contact_id"] =
					isset($outreachSnapshot['contact_id'])
						? (int)$outreachSnapshot['contact_id']
						: null;
				$updateData["outreach_channel"] =
					$outreachSnapshot['channel'] ?? null;
				$updateData["outreach_language"] =
					$outreachSnapshot['language'] ?? null;
				$updateData["outreach_product_knowledge_version"] =
					$outreachSnapshot['product_knowledge_version']
						?? null;
			}
			$result = \update_table(
				"sales_messages",
				$updateData,
				[
					"sales_message_id" => $salesMessageId,
					"conversation_id" => $conversationId,
					"status" => "PENDING_APPROVAL",
					"direction" => "OUTBOUND",
					"updated_at" => $expectedUpdatedAt,
					"RAW" => "NOT EXISTS (
						SELECT 1
						FROM sales_messages newer
						WHERE newer.conversation_id =
							sales_messages.conversation_id
						AND newer.direction = 'INBOUND'
						AND newer.status = 'RECEIVED'
						AND newer.sales_message_id >
							sales_messages.source_inbound_message_id
					)"
				],
				[
					"return_type" => "array"
				]
			);

			if (
				!is_array($result) ||
				empty($result["success"]) ||
				(int)($result["count"] ?? 0) !== 1
			) {
				throw new \RuntimeException(
					"Could not approve sales message."
				);
			}

			if (!pg_query($conn, "COMMIT")) {
				throw new \RuntimeException(
					"Could not commit approval."
				);
			}
		} catch (\Throwable $e) {
			try {
				if (!pg_query($conn, "ROLLBACK")) {
					error_log(
						"Could not rollback approval transaction."
					);
				}
			} catch (\Throwable $cleanup) {
				error_log(
					"Approval cleanup: " . $cleanup->getMessage()
				);
			}

			throw $e;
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
		// Prefer the active (non-discarded) draft; discarded
		// drafts are history. Only when no active draft exists
		// is the latest discarded draft returned, so callers
		// can distinguish "discarded, may recreate manually"
		// from "active draft already exists".
		$result = pg_query_params(
			$this->connection(),
			"SELECT sales_message_id, conversation_id,
			        direction, status,
			        source_inbound_message_id, ai_model,
			        reply_generation_method,
			        reply_template_key, reply_language,
			        reply_recipient_contact_id,
			        reply_recipient_email,
			        subject, message, created_at, updated_at
			 FROM sales_messages
			 WHERE source_inbound_message_id = $1
			 ORDER BY (status = 'DISCARDED') ASC,
			          sales_message_id DESC
			 LIMIT 1",
			[$sourceInboundMessageId]
		);
		if ($result === false) {
			throw new \RuntimeException(
				"Could not retrieve reply draft."
			);
		}
		$row = pg_fetch_assoc($result);
		return $row === false ? null : $row;
	}

	/** Classification of the inbound event behind a message. */
	public function inboundClassificationForMessage(
		int $salesMessageId
	): ?array {
		// Canonical event: the earliest non-duplicate
		// association wins. A later duplicate delivery
		// must never override the classification (or
		// pending review) of the original event.
		$result = pg_query_params(
			$this->connection(),
			"SELECT classification, review_status,
			        processing_status, match_status
			 FROM sales_inbound_events
			 WHERE sales_message_id = $1
			 ORDER BY (processing_status = 'DUPLICATE') ASC,
			          sales_inbound_event_id ASC
			 LIMIT 1",
			[$salesMessageId]
		);
		if ($result === false) {
			throw new \RuntimeException(
				'classification_unverifiable'
			);
		}
		$row = pg_fetch_assoc($result);
		return $row === false ? null : $row;
	}

	/**
	 * Exact reply recipient email bound to a draft, or
	 * null. Reply drafts (source inbound set) resolve
	 * only from their persisted recipient snapshot:
	 * legacy drafts without a snapshot fail closed
	 * (null) instead of inheriting whatever contact the
	 * conversation points at today. Non-reply messages
	 * keep the exact conversation-contact derivation.
	 */
	public function recipientEmailForMessage(
		int $salesMessageId
	): ?string {
		$result = pg_query_params(
			$this->connection(),
			"SELECT m.source_inbound_message_id,
			        m.outreach_kind,
			        lower(trim(COALESCE(
			            m.follow_up_recipient_email, '')))
			            AS follow_up_email,
			        lower(trim(COALESCE(
			            m.reply_recipient_email, '')))
			            AS snapshot_email,
			        lower(trim(COALESCE(c.email, '')))
			            AS contact_email
			 FROM sales_messages m
			 JOIN sales_conversations conv
			   ON conv.conversation_id = m.conversation_id
			 LEFT JOIN sales_contacts c
			   ON c.sales_contact_id =
			      conv.sales_contact_id
			 WHERE m.sales_message_id = $1",
			[$salesMessageId]
		);
		if ($result === false) {
			throw new \RuntimeException(
				'suppression_unverifiable'
			);
		}
		if (pg_num_rows($result) !== 1) {
			return null;
		}
		$row = pg_fetch_assoc($result) ?: [];
		// Follow-up drafts resolve only from their
		// persisted recipient snapshot, never from the
		// conversation contact of the day.
		$email = ($row['outreach_kind'] ?? null)
				=== 'FOLLOW_UP'
			? trim((string)($row['follow_up_email'] ?? ''))
			: (($row['source_inbound_message_id'] ?? null)
				!== null
				? trim((string)(
					$row['snapshot_email'] ?? ''
				))
				: trim((string)(
					$row['contact_email'] ?? ''
				)));
		return $email === '' ? null : $email;
	}

	/** Highest draft id ever created for a source, or 0. */
	public function maxDraftIdForSource(
		int $sourceInboundMessageId
	): int {
		$result = pg_query_params(
			$this->connection(),
			"SELECT COALESCE(MAX(sales_message_id), 0)
			 FROM sales_messages
			 WHERE source_inbound_message_id = $1",
			[$sourceInboundMessageId]
		);
		if ($result === false) {
			throw new \RuntimeException(
				'Could not read reply draft fence.'
			);
		}
		return (int)pg_fetch_result($result, 0, 0);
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

    private function connection()
    {
        global $sql;

        if (!$sql) {
            $sql = \get_pg_connection();
        }

        return $sql;
    }

    /**
     * Atomically claim an approved message for sending.
     * Only one concurrent request can win; the message
     * moves APPROVED -> SENDING.
     */
    private function pruneClosedSendLock(int $salesMessageId): void
    {
        if (!isset(self::$heldSendLocks[$salesMessageId])) {
            return;
        }
        $held = self::$heldSendLocks[$salesMessageId];
        // A closed session releases its advisory locks
        // server-side; keeping the reference would block
        // every later acquisition in this process forever.
        try {
            $alive = $held instanceof \PgSql\Connection &&
                pg_connection_status($held) === PGSQL_CONNECTION_OK;
        } catch (\Throwable $e) {
            // pg_connection_status() throws Error on a
            // connection that has already been closed.
            $alive = false;
        }
        if (!$alive) {
            unset(self::$heldSendLocks[$salesMessageId]);
            unset(self::$heldRecipientLocks[$salesMessageId]);
        }
    }

    public function claimForSend(
		int $salesMessageId,
		string $claimToken,
		string $expectedUpdatedAt,
		?string $providerMessageId = null,
		?string $inReplyTo = null,
		?string $references = null,
		?string $expectedApprovedHash = null,
		?string $recipientEmail = null
	): bool {
		$this->pruneClosedSendLock($salesMessageId);
		if (isset(self::$heldSendLocks[$salesMessageId])) {
			return false;
		}

		$conn = $this->connection();

		if (pg_transaction_status($conn) !== PGSQL_TRANSACTION_IDLE) {
			return false;
		}

		// Session lock held throughout the send attempt.
		$lock = pg_query_params(
			$conn,
			"SELECT pg_try_advisory_lock(6954, $1)",
			[$salesMessageId]
		);

		if (
			$lock === false ||
			pg_fetch_result($lock, 0, 0) !== 't'
		) {
			return false;
		}

		self::$heldSendLocks[$salesMessageId] = $conn;
		$recipientEmail = $recipientEmail !== null ? mb_strtolower(trim($recipientEmail)) : null;
		// Fail closed on any source/snapshot lookup
		// failure: a reply draft must never proceed to
		// claim without exact recipient validation, and
		// a caller-supplied recipient that differs from
		// the persisted snapshot is rejected outright.
		$src = pg_query_params($conn,
			'SELECT source_inbound_message_id,'
			. ' lower(trim(COALESCE(reply_recipient_email, \'\'))),'
			. ' outreach_kind,'
			. ' lower(trim(COALESCE(follow_up_recipient_email, \'\')))'
			. ' FROM sales_messages WHERE sales_message_id = $1',
			[$salesMessageId]);
		if ($src === false || pg_num_rows($src) !== 1) {
			$this->releaseSendLock($salesMessageId);
			return false;
		}
		$isReply = pg_fetch_result($src, 0, 0) !== null;
		if (pg_fetch_result($src, 0, 2) === 'FOLLOW_UP') {
			// Exact persisted recipient/job identity at
			// the final claim: caller mismatch or a
			// missing snapshot fails closed before the
			// recipient lock is taken.
			$persisted = trim((string)
				pg_fetch_result($src, 0, 3));
			if ($persisted === ''
				|| ($recipientEmail !== null
					&& $recipientEmail !== ''
					&& $recipientEmail !== $persisted)) {
				$this->releaseSendLock($salesMessageId);
				return false;
			}
			$recipientEmail = $persisted;
		}
		if ($isReply) {
			$snapshotEmail = trim((string)pg_fetch_result($src, 0, 1));
			if ($snapshotEmail === ''
				|| ($recipientEmail !== null
					&& $recipientEmail !== ''
					&& $recipientEmail !== $snapshotEmail)) {
				$this->releaseSendLock($salesMessageId);
				return false;
			}
			$recipientEmail = $snapshotEmail;
		} elseif ($recipientEmail === null || $recipientEmail === '') {
			$recipientEmail = $this->recipientEmailForMessage($salesMessageId);
		}
		if ($recipientEmail !== null && $recipientEmail !== '') {
			// Global lock order 6954 -> 6958 -> 6955:
			// the recipient session lock is taken before
			// the conversation lock inside the claim
			// transaction and is held throughout SMTP
			// delivery, so suppression cannot interleave
			// between the in-claim suppression check and
			// the send. approve() takes 6958 before 6955
			// for the same reason; inverting either side
			// deadlocks.
			$rlock = pg_query_params($conn, "SELECT pg_advisory_lock(6958, hashtext($1))", [$recipientEmail]);
			if ($rlock === false) { $this->releaseSendLock($salesMessageId); return false; }
			self::$heldRecipientLocks[$salesMessageId] = $recipientEmail;
		}

		$claimConfirmed = false;
		$transactionStarted = false;

		try {
			if (!pg_query(
				$conn,
				"BEGIN ISOLATION LEVEL READ COMMITTED"
			)) {
				throw new \RuntimeException(
					"Could not begin claim transaction."
				);
			}

			$transactionStarted = true;

			$message = \select_from(
				"sales_messages",
				[
					"conversation_id"
				],
				[
					"sales_message_id" => $salesMessageId
				],
				[
					"fetch_first" => true,
					"return_type" => "array"
				]
			);

			if (
				!is_array($message) ||
				empty($message["success"]) ||
				empty($message["data"]["conversation_id"])
			) {
				throw new \RuntimeException(
					"Could not find sales message."
				);
			}

			$conversationId = (int)$message["data"]["conversation_id"];

			// Serialize with inbound reception.
			$convLock = pg_query_params(
				$conn,
				"SELECT pg_advisory_xact_lock(6955, $1)",
				[$conversationId]
			);

			if ($convLock === false) {
				throw new \RuntimeException(
					"Could not acquire conversation lock."
				);
			}

			if ($recipientEmail !== null && $recipientEmail !== '') {
				// Final send gate: suppression or an
				// active communication hold blocks the
				// claim. The recipient session lock
				// (6958) is already held, so a hold
				// created concurrently cannot slip
				// between this check and SMTP.
				$supp = pg_query_params($conn, "SELECT 1 FROM sales_contact_suppressions WHERE lower(email)=$1 UNION ALL SELECT 1 FROM sales_communication_holds WHERE lower(email)=$1 AND status='ACTIVE'", [$recipientEmail]);
				if ($supp === false || pg_num_rows($supp) > 0) { pg_query($conn,'ROLLBACK'); $transactionStarted=false; return false; }
			}
			// Phase 5C-1 final follow-up gate under
			// 6954 -> 6958 -> 6955, immediately before
			// the claim UPDATE: a follow-up that became
			// ineligible after approval (reply, hold,
			// suppression, cancellation, identity change,
			// closure, uncertain send) is never claimed
			// and SMTP is never invoked for it.
			$kindRow = pg_query_params($conn, 'SELECT outreach_kind FROM sales_messages WHERE sales_message_id = $1', [$salesMessageId]);
			if ($kindRow === false || pg_num_rows($kindRow) !== 1) { pg_query($conn,'ROLLBACK'); $transactionStarted=false; return false; }
			if (pg_fetch_result($kindRow, 0, 0) === 'FOLLOW_UP') {
				try {
					$reasons = (new SalesFollowUpService($conn))->draftIneligibilityReasons($salesMessageId, $recipientEmail, ['APPROVED']);
				} catch (\Throwable $e) {
					pg_query($conn,'ROLLBACK'); $transactionStarted=false; return false;
				}
				if ($reasons !== []) { pg_query($conn,'ROLLBACK'); $transactionStarted=false; return false; }
			}
			if ($isReply) {
				// Final exact-identity + classification gate
				// under 6954 -> 6958 -> 6955: snapshot still
				// equals the conversation contact, contact
				// is not do-not-contact, conversation is not
				// closed, and the canonical inbound event
				// (earliest non-duplicate) is not classified
				// non-commercial or pending review. Lookup
				// failure fails closed.
				$gate = pg_query_params($conn,
					"SELECT 1 FROM sales_messages m
					 JOIN sales_conversations conv
					   ON conv.conversation_id = m.conversation_id
					 JOIN sales_contacts c
					   ON c.sales_contact_id = conv.sales_contact_id
					 WHERE m.sales_message_id = $1
					   AND m.reply_recipient_contact_id =
					       conv.sales_contact_id
					   AND lower(trim(m.reply_recipient_email)) = $2
					   AND lower(trim(c.email)) = $2
					   AND COALESCE(c.do_not_contact, FALSE) = FALSE
					   AND upper(COALESCE(conv.status, 'OPEN'))
					       <> 'CLOSED'
					   AND NOT EXISTS (
					       SELECT 1 FROM (
					           SELECT classification, review_status
					           FROM sales_inbound_events e
					           WHERE e.sales_message_id =
					               m.source_inbound_message_id
					           ORDER BY
					             (e.processing_status = 'DUPLICATE') ASC,
					             e.sales_inbound_event_id ASC
					           LIMIT 1
					       ) canon
					       WHERE canon.review_status = 'PENDING_REVIEW'
					          OR (canon.classification IS NOT NULL
					              AND canon.classification
					                  <> 'COMMERCIAL_REPLY')
					   )",
					[$salesMessageId, $recipientEmail]);
				if ($gate === false || pg_num_rows($gate) !== 1) {
					pg_query($conn, 'ROLLBACK');
					$transactionStarted = false;
					return false;
				}
				// Legacy source without a persisted
				// classification is classified from its
				// actual content at claim time too, so a
				// direct claim cannot bypass the service
				// gate for opt-out/auto/OOO/bounce text.
				$legacy = pg_query_params($conn,
					"SELECT src.subject, src.message,
					        canon.classification
					 FROM sales_messages m
					 JOIN sales_messages src
					   ON src.sales_message_id =
					      m.source_inbound_message_id
					 LEFT JOIN LATERAL (
					     SELECT classification
					     FROM sales_inbound_events e
					     WHERE e.sales_message_id =
					         m.source_inbound_message_id
					     ORDER BY
					       (e.processing_status =
					          'DUPLICATE') ASC,
					       e.sales_inbound_event_id ASC
					     LIMIT 1
					 ) canon ON TRUE
					 WHERE m.sales_message_id = $1",
					[$salesMessageId]);
				if ($legacy === false
					|| pg_num_rows($legacy) !== 1) {
					pg_query($conn, 'ROLLBACK');
					$transactionStarted = false;
					return false;
				}
				$legacyRow = pg_fetch_assoc($legacy);
				$classification = trim((string)(
					$legacyRow['classification'] ?? ''
				));
				if ($classification === '') {
					$classification =
						(new SalesInboundClassifier())
							->classify([
								'subject' => (string)(
									$legacyRow['subject']
										?? ''
								),
								'body_text' => (string)(
									$legacyRow['message']
										?? ''
								),
								'from_email' =>
									$recipientEmail,
							])['classification'];
				}
				if ($classification !==
					SalesInboundClassifier::COMMERCIAL_REPLY) {
					pg_query($conn, 'ROLLBACK');
					$transactionStarted = false;
					return false;
				}
			}
			$result = pg_query_params(
				$conn,
				"UPDATE sales_messages
				SET status = 'SENDING',
					send_claimed_at = CURRENT_TIMESTAMP,
					send_attempt_started_at = CURRENT_TIMESTAMP,
					send_claim_token = $2,
					provider_message_id = $3::varchar,
					in_reply_to_provider_message_id = $4,
					email_references = $5,
					send_attempt_history =
						COALESCE(
							send_attempt_history || ' ',
							''
						) || COALESCE($3::text, ''),
					send_error = NULL,
					updated_at = CURRENT_TIMESTAMP
				WHERE sales_message_id = (
					SELECT sales_message_id
					FROM sales_messages
					WHERE sales_message_id = $1
					AND conversation_id = $7
					AND status = 'APPROVED'
					AND approved = TRUE
					AND direction = 'OUTBOUND'
					AND updated_at = $6::timestamp
					AND ($8::varchar IS NULL
						OR outreach_approved_hash = $8::varchar)
					AND NOT EXISTS (
						SELECT 1
						FROM sales_messages newer
						WHERE newer.conversation_id =
							sales_messages.conversation_id
						AND newer.direction = 'INBOUND'
						AND newer.status = 'RECEIVED'
						AND newer.sales_message_id >
							sales_messages.source_inbound_message_id
					)
					FOR UPDATE SKIP LOCKED
				)
				RETURNING sales_message_id",
				[
					$salesMessageId,
					$claimToken,
					$providerMessageId,
					$inReplyTo,
					$references,
					$expectedUpdatedAt,
					$conversationId,
					$expectedApprovedHash
				]
			);

			if ($result === false) {
				throw new \RuntimeException(
					"Could not claim sales message for sending."
				);
			}

			$updated = pg_num_rows($result) === 1;

			if (!pg_query($conn, "COMMIT")) {
				throw new \RuntimeException(
					"Could not commit claim transaction."
				);
			}

			$transactionStarted = false;
			$claimConfirmed = $updated;

			return $claimConfirmed;

		} catch (\Throwable $e) {
			if ($transactionStarted) {
				try {
					if (!pg_query($conn, "ROLLBACK")) {
						error_log(
							"Could not rollback claim transaction."
						);
					}
				} catch (\Throwable $cleanup) {
					error_log(
						"Claim cleanup: " . $cleanup->getMessage()
					);
				}
			}

			throw $e;

		} finally {
			if (!$claimConfirmed) {
				try {
					$this->releaseSendLock($salesMessageId);
				} catch (\Throwable $cleanup) {
					error_log(
						"Send lock release: " . $cleanup->getMessage()
					);
				}
			}
		}
	}

    public function releaseSendLock(
        int $salesMessageId
    ): void {
        $this->pruneClosedSendLock($salesMessageId);
        if (empty(self::$heldSendLocks[$salesMessageId])) {
            return;
        }
        $lockConnection =
            self::$heldSendLocks[$salesMessageId];
        // Never roll back a transaction we do not own.
        // In an aborted transaction the unlock would be
        // ignored, so keep the reference for a later retry.
        if (
            pg_transaction_status($lockConnection)
                === PGSQL_TRANSACTION_INERROR
        ) {
            error_log(
                'releaseSendLock: connection in error ' .
                'state; keeping lock reference.'
            );
            return;
        }
        // Release the recipient lock first and verify
        // it: dropping the registry entry on an
        // unconfirmed unlock would leak the session
        // lock and block suppression/approval for this
        // recipient until the connection closes. On
        // failure both references are kept so a later
        // releaseSendLock() can retry.
        if (isset(self::$heldRecipientLocks[$salesMessageId])) {
            $recipientResult = pg_query_params(
                $lockConnection,
                "SELECT pg_advisory_unlock(6958, hashtext($1))",
                [self::$heldRecipientLocks[$salesMessageId]]
            );
            if (
                $recipientResult === false ||
                pg_fetch_result($recipientResult, 0, 0) !== 't'
            ) {
                error_log(
                    'releaseSendLock: recipient ' .
                    'pg_advisory_unlock did not confirm ' .
                    'release; keeping lock references.'
                );
                return;
            }
            unset(self::$heldRecipientLocks[$salesMessageId]);
        }
        $result = pg_query_params(
            $lockConnection,
            "SELECT pg_advisory_unlock(6954, $1)",
            [$salesMessageId]
        );
        if (
            $result === false ||
            pg_fetch_result($result, 0, 0) !== 't'
        ) {
            error_log(
                'releaseSendLock: pg_advisory_unlock ' .
                'did not confirm release.'
            );
            return;
        }
        unset(self::$heldSendLocks[$salesMessageId]);
    }

    public function tryAcquireSendLock(
        int $salesMessageId
    ): bool {
        $this->pruneClosedSendLock($salesMessageId);
        if (isset(self::$heldSendLocks[$salesMessageId])) {
            return false;
        }
        $lock = pg_query_params(
            $this->connection(),
            "SELECT pg_try_advisory_lock(6954, $1)",
            [$salesMessageId]
        );

        $acquired = $lock !== false &&
            pg_fetch_result($lock, 0, 0) === 't';

        if ($acquired) {
            self::$heldSendLocks[$salesMessageId] =
            $this->connection();
        }

        return $acquired;
    }

    public function completeSend(
        int $salesMessageId,
        string $claimToken,
        ?string $providerMessageId,
        ?string $inReplyTo,
        ?string $references,
        string $sentAt
    ): bool {
        $result = pg_query_params(
            $this->connection(),
            "UPDATE sales_messages
             SET status = 'SENT',
                 provider_message_id = $3::varchar,
                 in_reply_to_provider_message_id = $4,
                 email_references = $5,
                 sent_at = $6,
                 smtp_accepted_at = $6,
                 send_claimed_at = NULL,
                 send_claim_token = NULL,
                 send_error = NULL,
                 post_send_pending = TRUE,
                 updated_at = CURRENT_TIMESTAMP
             WHERE sales_message_id = $1
               AND status = 'SENDING'
               AND send_claim_token = $2
             RETURNING sales_message_id",
            [
                $salesMessageId,
                $claimToken,
                $providerMessageId,
                $inReplyTo,
                $references,
                $sentAt
            ]
        );

        if ($result === false) {
            throw new \RuntimeException(
                "Could not persist sent sales message."
            );
        }

        return pg_num_rows($result) === 1;
    }

    /**
     * Confirmed pre-send failure returns the message to
     * APPROVED for a later manual retry. Uncertain
     * outcome parks it in SEND_UNCERTAIN, which is never
     * retried automatically.
     */
    public function failSend(
        int $salesMessageId,
        string $claimToken,
        string $error,
        bool $uncertain,
        ?string $providerMessageId = null,
        ?string $smtpAcceptedAt = null
    ): bool {
        $result = pg_query_params(
            $this->connection(),
            "UPDATE sales_messages
             SET status = CASE WHEN $4::boolean
                     THEN 'SEND_UNCERTAIN'
                     ELSE 'APPROVED' END,
                 provider_message_id = COALESCE(
                     $5, provider_message_id
                 ),
                 smtp_accepted_at = COALESCE(
                     $6, smtp_accepted_at
                 ),
                 send_error = $3,
                 send_claimed_at = NULL,
                 send_claim_token = NULL,
                 updated_at = CURRENT_TIMESTAMP
             WHERE sales_message_id = $1
               AND status = 'SENDING'
               AND send_claim_token = $2
             RETURNING sales_message_id",
            [
                $salesMessageId,
                $claimToken,
                substr($error, 0, 500),
                $uncertain ? 'true' : 'false',
                $providerMessageId,
                $smtpAcceptedAt
            ]
        );

        if ($result === false) {
            $this->releaseSendLock($salesMessageId);
            throw new \RuntimeException(
                "Could not update sales message send state."
            );
        }

        $updated = pg_num_rows($result) === 1;
        $this->releaseSendLock($salesMessageId);

        return $updated;
    }

    /**
     * Interrupted SENDING claims become SEND_UNCERTAIN:
     * the provider may have accepted the message, so it
     * must be resolved manually, never resent blindly.
     */
    public function recoverStaleSending(
        int $staleAfterSeconds = 900
    ): int {
        $result = pg_query_params(
            $this->connection(),
            "UPDATE sales_messages
             SET status = 'SEND_UNCERTAIN',
                 send_error =
                     'Send interrupted; outcome unknown.',
                 send_claimed_at = NULL,
                 send_claim_token = NULL,
                 updated_at = CURRENT_TIMESTAMP
             WHERE status = 'SENDING'
               AND send_claimed_at < CURRENT_TIMESTAMP
                   - ($1 || ' seconds')::interval
               AND pg_try_advisory_lock(
                   6954, sales_message_id
               )
             RETURNING sales_message_id, conversation_id",
            [$staleAfterSeconds]
        );

        if ($result === false) {
            throw new \RuntimeException(
                "Could not recover interrupted sends."
            );
        }

        $recovered = pg_fetch_all($result) ?: [];

        foreach ($recovered as $row) {
            $recoveredId = (int)$row['sales_message_id'];
            // pg_try_advisory_lock succeeding proves the
            // original sending session (and its recipient
            // session lock) is gone; do not try to unlock
            // that recipient lock on this connection.
            unset(self::$heldRecipientLocks[$recoveredId]);
            self::$heldSendLocks[$recoveredId] =
                $this->connection();
            $this->releaseSendLock($recoveredId);

            // Already committed by the autocommit
            // UPDATE above; never resent automatically.
            $this->notifier->notifyOperationalStatus(
                (int)($row['conversation_id'] ?? 0),
                'send',
                'SEND_UNCERTAIN',
                $recoveredId
            );
        }

        return count($recovered);
    }

    /**
     * Manual resolution of an uncertain send after
     * checking the provider mailbox: confirmed sent, or
     * confirmed not sent and back to APPROVED.
     */
    public function resolveUncertainSend(
        int $salesMessageId,
        bool $wasSent,
        ?string $providerMessageId = null,
        ?int $resolvedByUserId = null,
        ?string $evidence = null
    ): bool {
        $result = pg_query_params(
            $this->connection(),
            "UPDATE sales_messages
             SET status = CASE WHEN $2::boolean
                     THEN 'SENT' ELSE 'APPROVED' END,
                 provider_message_id = COALESCE(
                     $3, provider_message_id
                 ),
                 sent_at = CASE WHEN $2::boolean
                     THEN COALESCE(
                         sent_at,
                         smtp_accepted_at
                     )
                     ELSE sent_at END,
                 post_send_pending = CASE
                     WHEN $2::boolean THEN TRUE
                     ELSE post_send_pending END,
                 send_error = NULL,
                 send_resolved_by_user_id = $4,
                 send_resolved_at = CURRENT_TIMESTAMP,
                 send_resolution_evidence = $5,
                 updated_at = CURRENT_TIMESTAMP
             WHERE sales_message_id = $1
               AND status = 'SEND_UNCERTAIN'
             RETURNING sales_message_id",
            [
                $salesMessageId,
                $wasSent ? 'true' : 'false',
                $providerMessageId,
                $resolvedByUserId,
                $evidence !== null
                    ? substr($evidence, 0, 500)
                    : null
            ]
        );

        if ($result === false) {
            throw new \RuntimeException(
                "Could not resolve uncertain send."
            );
        }

        return pg_num_rows($result) === 1;
    }

    public function findPostSendPending(
        int $limit = 50
    ): array {
        $result = pg_query_params(
            $this->connection(),
            "SELECT sales_message_id, conversation_id,
                    sent_at, smtp_accepted_at,
                    send_attempt_started_at
             FROM sales_messages
             WHERE post_send_pending = TRUE
               AND status IN ('SENT', 'DELIVERED')
             ORDER BY sent_at ASC
             LIMIT $1",
            [$limit]
        );

        if ($result === false) {
            throw new \RuntimeException(
                "Could not list post-send pending."
            );
        }

        return pg_fetch_all($result) ?: [];
    }

    public function clearPostSendPending(
        int $salesMessageId
    ): bool {
        $result = pg_query_params(
            $this->connection(),
            "UPDATE sales_messages
             SET post_send_pending = FALSE,
                 updated_at = CURRENT_TIMESTAMP
             WHERE sales_message_id = $1
               AND post_send_pending = TRUE
             RETURNING sales_message_id",
            [$salesMessageId]
        );

        return $result !== false &&
            pg_num_rows($result) === 1;
    }

    public function editDraft(
        int $salesMessageId,
        string $message,
        string $expectedUpdatedAt,
        ?string $subject = null,
        ?array $retainedAssertions = null
    ): bool {
        $result = pg_query_params(
            $this->connection(),
            "UPDATE sales_messages
             SET message = $2,
                 subject = COALESCE($4, subject),
                 status = 'PENDING_APPROVAL',
                 approved = FALSE,
                 approved_by_user_id = NULL,
                 approved_at = NULL,
                 outreach_approved_hash = NULL,
                 reply_generation_method = CASE
                     WHEN source_inbound_message_id IS NOT NULL
                     THEN 'MANUAL'
                     ELSE reply_generation_method END,
                 ai_generated = CASE
                     WHEN source_inbound_message_id IS NOT NULL
                     THEN FALSE ELSE ai_generated END,
                 outreach_assertions = COALESCE($5::jsonb, outreach_assertions),
                 outreach_claim_refs = CASE WHEN $5::jsonb IS NULL THEN outreach_claim_refs ELSE COALESCE((SELECT jsonb_agg(DISTINCT ref) FROM jsonb_array_elements($5::jsonb) a, jsonb_array_elements_text(a->'refs') ref), '[]'::jsonb) END,
                 updated_at = CURRENT_TIMESTAMP
             WHERE sales_message_id = $1
               AND direction = 'OUTBOUND'
               AND status IN (
                   'PENDING_APPROVAL', 'APPROVED', 'DRAFT'
               )
               AND updated_at = $3::timestamp
               AND NOT EXISTS (
                   SELECT 1 FROM sales_outreach_jobs j
                   WHERE j.kind = 'FOLLOW_UP'
                     AND j.sales_message_id =
                         sales_messages.sales_message_id
                     AND j.status = 'CANCELLED'
               )
             RETURNING sales_message_id",
            [$salesMessageId, $message, $expectedUpdatedAt, $subject, $retainedAssertions === null ? null : (json_encode($retainedAssertions) ?: '[]')]
        );
        return $result !== false &&
            pg_num_rows($result) === 1;
    }

    /** Replace a reply draft after explicit AI regeneration. */
    public function replaceReplyDraft(
        int $salesMessageId,
        ?string $subject,
        string $message,
        string $expectedUpdatedAt,
        ?string $model
    ): bool {
        $result = pg_query_params(
            $this->connection(),
            "UPDATE sales_messages
             SET subject = COALESCE($2, subject),
                 message = $3,
                 status = 'PENDING_APPROVAL',
                 approved = FALSE,
                 approved_by_user_id = NULL,
                 approved_at = NULL,
                 ai_generated = TRUE,
                 ai_model = $5,
                 reply_generation_method = 'AI',
                 reply_template_key = NULL,
                 updated_at = CURRENT_TIMESTAMP
             WHERE sales_message_id = $1
               AND direction = 'OUTBOUND'
               AND source_inbound_message_id IS NOT NULL
               AND status IN (
                   'PENDING_APPROVAL', 'APPROVED', 'DRAFT'
               )
               AND updated_at = $4::timestamp
             RETURNING sales_message_id",
            [$salesMessageId, $subject, $message,
             $expectedUpdatedAt, $model]
        );
        return $result !== false &&
            pg_num_rows($result) === 1;
    }

    /** Replace an initial outreach draft after explicit
     * regeneration; approval is invalidated. */
    public function replaceOutreachDraft(
        int $salesMessageId,
        string $subject,
        string $message,
        string $expectedUpdatedAt,
        array $snapshot,
        array $claimRefs,
        ?string $model,
        array $assertions = []
    ): bool {
        $result = pg_query_params(
            $this->connection(),
            "UPDATE sales_messages SET
                subject = $2, message = $3,
                status = 'PENDING_APPROVAL',
                approved = FALSE,
                approved_by_user_id = NULL,
                approved_at = NULL,
                ai_model = $7,
                outreach_snapshot = $5::jsonb,
                outreach_claim_refs = $6::jsonb,
                outreach_assertions = $9::jsonb,
                outreach_approved_hash = NULL,
                outreach_snapshot_hash = $8,
                updated_at = CURRENT_TIMESTAMP
             WHERE sales_message_id = $1
               AND outreach_kind = 'INITIAL'
               AND status IN ('PENDING_APPROVAL','APPROVED','DRAFT')
               AND updated_at = $4::timestamp
             RETURNING sales_message_id",
            [
                $salesMessageId, $subject, $message,
                $expectedUpdatedAt,
                json_encode($snapshot) ?: '{}',
                json_encode($claimRefs) ?: '[]',
                $model, $snapshot['hash'] ?? null,
                json_encode($assertions) ?: '[]',
            ]
        );
        return $result !== false &&
            pg_num_rows($result) === 1;
    }

    public function discardDraft(
        int $salesMessageId,
        string $expectedUpdatedAt
    ): bool {
        $conn = $this->connection();
        $status = pg_transaction_status($conn);
        if ($status === PGSQL_TRANSACTION_INERROR) {
            return false;
        }
        $ownTransaction = $status === PGSQL_TRANSACTION_IDLE;
        if ($ownTransaction && !pg_query($conn, 'BEGIN')) {
            return false;
        }
        try {
            $source = pg_query_params(
                $conn,
                'SELECT source_inbound_message_id, outreach_kind, '
                . 'lower(trim(COALESCE(follow_up_recipient_email, \'\'))), '
                . 'conversation_id '
                . 'FROM sales_messages WHERE sales_message_id = $1',
                [$salesMessageId]
            );
            if ($source === false || pg_num_rows($source) !== 1) {
                if ($ownTransaction) {
                    pg_query($conn, 'ROLLBACK');
                }
                return false;
            }
            $sourceId = pg_fetch_result($source, 0, 0);
            $isFollowUp = pg_fetch_result($source, 0, 1)
                === 'FOLLOW_UP';
            if ($isFollowUp) {
                // Global lock order 6958 -> 6955, held
                // across the discard + job cancellation
                // so a concurrent claim/approval/cancel
                // cannot interleave. A sent/uncertain
                // draft never matches the UPDATE below.
                $fuRecipient = trim((string)
                    pg_fetch_result($source, 0, 2));
                if ($fuRecipient === '') {
                    if ($ownTransaction) {
                        pg_query($conn, 'ROLLBACK');
                    }
                    return false;
                }
                $fuLock = pg_query_params(
                    $conn,
                    'SELECT pg_advisory_xact_lock(6958, hashtext($1))',
                    [$fuRecipient]
                );
                if ($fuLock === false) {
                    throw new \RuntimeException('Could not acquire discard lock.');
                }
                $fuConvLock = pg_query_params(
                    $conn,
                    'SELECT pg_advisory_xact_lock(6955, $1)',
                    [(int)pg_fetch_result($source, 0, 3)]
                );
                if ($fuConvLock === false) {
                    throw new \RuntimeException('Could not acquire discard lock.');
                }
            }
            // Serialize with retryFailed() (namespace 6956
            // keyed by source) so a concurrent retry cannot
            // observe the pre-discard state and resurrect a
            // PENDING job for a discarded draft.
            $lock = pg_query_params(
                $conn,
                'SELECT pg_advisory_xact_lock(6956, $1)',
                [(int)($sourceId ?: 0)]
            );
            if ($lock === false) {
                throw new \RuntimeException('Could not acquire discard lock.');
            }
            $result = pg_query_params(
                $conn,
                "UPDATE sales_messages
                 SET status = 'DISCARDED',
                     approved = FALSE,
                     approved_by_user_id = NULL,
                     approved_at = NULL,
                     outreach_approved_hash = NULL,
                     follow_up_terminal_reason = CASE
                         WHEN outreach_kind = 'FOLLOW_UP'
                         THEN COALESCE(
                             follow_up_terminal_reason,
                             'draft_discarded'
                         )
                         ELSE follow_up_terminal_reason END,
                     follow_up_terminal_at = CASE
                         WHEN outreach_kind = 'FOLLOW_UP'
                         THEN COALESCE(
                             follow_up_terminal_at,
                             CURRENT_TIMESTAMP
                         )
                         ELSE follow_up_terminal_at END,
                     updated_at = CURRENT_TIMESTAMP
                 WHERE sales_message_id = $1
                   AND direction = 'OUTBOUND'
                   AND status IN (
                       'PENDING_APPROVAL', 'APPROVED', 'DRAFT'
                   )
                   AND updated_at = $2::timestamp
                 RETURNING sales_message_id",
                [$salesMessageId, $expectedUpdatedAt]
            );
            $discarded = $result !== false &&
                pg_num_rows($result) === 1;
            if ($discarded && $isFollowUp) {
                // Cancelling the associated job in the
                // same transaction frees the step for an
                // explicit re-schedule; the discarded
                // draft itself is never resurrected. A
                // missing job association is tolerated
                // here (the draft gate already blocked
                // approval), an inconsistent/sent one
                // rolls the discard back.
                $jobRow = pg_query_params(
                    $conn,
                    "SELECT COUNT(*) FROM sales_outreach_jobs
                     WHERE kind = 'FOLLOW_UP'
                       AND sales_message_id = $1",
                    [$salesMessageId]
                );
                if ($jobRow === false) {
                    throw new \RuntimeException('Could not verify follow-up job for discarded draft.');
                }
                if ((int)pg_fetch_result($jobRow, 0, 0) > 0
                    && !(new SalesFollowUpService($conn))
                        ->cancelForDraftInTransaction(
                            $conn, $salesMessageId,
                            'draft_discarded'
                        )) {
                    throw new \RuntimeException('Could not cancel follow-up job for discarded draft.');
                }
            }
            if ($discarded && $sourceId) {
                // A retry that won the race left a PENDING
                // job, and a worker may already have claimed
                // it (PROCESSING); discarding must not leave
                // either runnable. Clearing the claim token
                // makes the old worker's completion/failure
                // updates no-ops (they are guarded by
                // status = 'PROCESSING' AND claim_token).
                $job = pg_query_params(
                    $conn,
                    "UPDATE sales_ai_draft_jobs
                     SET status = 'FAILED',
                         last_error = 'draft_discarded',
                         claimed_at = NULL,
                         claim_token = NULL,
                         updated_at = CURRENT_TIMESTAMP
                     WHERE source_inbound_message_id = $1
                       AND status IN (
                           'PENDING', 'FAILED', 'PROCESSING'
                       )",
                    [(int)$sourceId]
                );
                if ($job === false) {
                    throw new \RuntimeException('Could not stop draft job for discarded draft.');
                }
            }
            if ($ownTransaction && !pg_query($conn, $discarded ? 'COMMIT' : 'ROLLBACK')) {
                throw new \RuntimeException('Could not finish discard transaction.');
            }
            return $discarded;
        } catch (\Throwable $e) {
            if ($ownTransaction) {
                @pg_query($conn, 'ROLLBACK');
            }
            throw $e;
        }
    }

    /**
     * Insert initial draft and complete its job in one
     * transaction, fenced by the worker claim token and
     * the company/contact/channel duplicate scope. A late
     * or fenced-out worker persists nothing.
     */
    public function createOutreachDraftFenced(
        array $data,
        int $jobId,
        string $claimToken
    ): ?int {
        $conn = $this->connection();
        if (pg_transaction_status($conn) !== PGSQL_TRANSACTION_IDLE
            || !pg_query($conn, 'BEGIN ISOLATION LEVEL READ COMMITTED')) {
            throw new \RuntimeException('Could not begin outreach persistence.');
        }
        try {
            $scope = pg_query_params(
                $conn,
                "SELECT pg_advisory_xact_lock(6961, hashtext($1))",
                [($data['outreach_company_id'] ?? 0) . ':'
                    . ($data['outreach_recipient_contact_id'] ?? 0)
                    . ':EMAIL']
            );
            if ($scope === false) {
                throw new \RuntimeException('Could not lock outreach scope.');
            }
            $job = pg_query_params(
                $conn,
                "SELECT sales_company_id, conversation_id,
                        sales_contact_id, kind
                 FROM sales_outreach_jobs
                 WHERE sales_outreach_job_id = $1
                   AND status = 'PROCESSING'
                   AND claim_token = $2
                 FOR UPDATE",
                [$jobId, $claimToken]
            );
            if ($job === false || pg_num_rows($job) !== 1) {
                pg_query($conn, 'ROLLBACK');
                return null;
            }
            $jobRow = pg_fetch_assoc($job) ?: [];
            if (($jobRow['kind'] ?? '') !== 'INITIAL'
                || (int)$jobRow['sales_company_id']
                    !== (int)($data['outreach_company_id'] ?? 0)
                || (int)$jobRow['conversation_id']
                    !== (int)($data['conversation_id'] ?? 0)
                || (int)$jobRow['sales_contact_id']
                    !== (int)($data['outreach_recipient_contact_id'] ?? 0)) {
                pg_query($conn, 'ROLLBACK');
                return null;
            }
            $existing = pg_query_params(
                $conn,
                "SELECT sales_message_id FROM sales_messages
                 WHERE outreach_kind = 'INITIAL'
                   AND status <> 'DISCARDED'
                   AND outreach_company_id = $1
                   AND outreach_recipient_contact_id = $2
                   AND outreach_channel = 'EMAIL'
                 LIMIT 1",
                [$data['outreach_company_id'],
                 $data['outreach_recipient_contact_id']]
            );
            if ($existing === false) {
                throw new \RuntimeException('Could not check outreach scope.');
            }
            if (pg_num_rows($existing) === 1) {
                $existingId = (int)pg_fetch_result($existing, 0, 0);
                $done = pg_query_params(
                    $conn,
                    "UPDATE sales_outreach_jobs
                     SET status = 'COMPLETED', claim_token = NULL,
                         sales_message_id = $3,
                         updated_at = CURRENT_TIMESTAMP
                     WHERE sales_outreach_job_id = $1
                       AND status = 'PROCESSING'
                       AND claim_token = $2",
                    [$jobId, $claimToken, $existingId]
                );
                if ($done === false || pg_affected_rows($done) !== 1
                    || !pg_query($conn, 'COMMIT')) {
                    throw new \RuntimeException('Could not complete outreach job.');
                }
                return $existingId;
            }
            $messageId = $this->createAiDraft($data);
            $done = pg_query_params(
                $conn,
                "UPDATE sales_outreach_jobs
                 SET status = 'COMPLETED', claim_token = NULL,
                     sales_message_id = $3,
                     updated_at = CURRENT_TIMESTAMP
                 WHERE sales_outreach_job_id = $1
                   AND status = 'PROCESSING'
                   AND claim_token = $2",
                [$jobId, $claimToken, $messageId]
            );
            if ($done === false || pg_affected_rows($done) !== 1) {
                pg_query($conn, 'ROLLBACK');
                return null;
            }
            if (!pg_query($conn, 'COMMIT')) {
                throw new \RuntimeException('Could not commit outreach draft.');
            }
            return $messageId;
        } catch (\Throwable $e) {
            @pg_query($conn, 'ROLLBACK');
            throw $e;
        }
    }

    /**
     * Replace a draft from async regeneration only while
     * the job claim and exact draft version still hold;
     * manual edits / approval after enqueue win.
     */
    public function replaceOutreachDraftFenced(
        int $salesMessageId,
        string $subject,
        string $message,
        string $expectedUpdatedAt,
        array $snapshot,
        array $claimRefs,
        ?string $model,
        array $assertions,
        int $jobId,
        string $claimToken
    ): bool {
        $conn = $this->connection();
        if (pg_transaction_status($conn) !== PGSQL_TRANSACTION_IDLE
            || !pg_query($conn, 'BEGIN ISOLATION LEVEL READ COMMITTED')) {
            throw new \RuntimeException('Could not begin regeneration persistence.');
        }
        try {
            $job = pg_query_params(
                $conn,
                "SELECT kind, target_message_id, expected_updated_at,
                        sales_company_id, conversation_id,
                        sales_contact_id
                 FROM sales_outreach_jobs
                 WHERE sales_outreach_job_id = $1
                   AND status = 'PROCESSING'
                   AND claim_token = $2
                 FOR UPDATE",
                [$jobId, $claimToken]
            );
            if ($job === false || pg_num_rows($job) !== 1) {
                pg_query($conn, 'ROLLBACK');
                return false;
            }
            $jobRow = pg_fetch_assoc($job) ?: [];
            if (($jobRow['kind'] ?? '') !== 'REGENERATE'
                || (int)($jobRow['target_message_id'] ?? 0)
                    !== $salesMessageId
                || strtotime((string)(
                    $jobRow['expected_updated_at'] ?? ''
                )) !== strtotime($expectedUpdatedAt)) {
                pg_query($conn, 'ROLLBACK');
                return false;
            }
            $replaced = $this->replaceOutreachDraft(
                $salesMessageId, $subject, $message,
                $expectedUpdatedAt, $snapshot, $claimRefs,
                $model, $assertions
            );
            if (!$replaced) {
                pg_query($conn, 'ROLLBACK');
                return false;
            }
            $done = pg_query_params(
                $conn,
                "UPDATE sales_outreach_jobs
                 SET status = 'COMPLETED', claim_token = NULL,
                     sales_message_id = $3,
                     updated_at = CURRENT_TIMESTAMP
                 WHERE sales_outreach_job_id = $1
                   AND status = 'PROCESSING'
                   AND claim_token = $2",
                [$jobId, $claimToken, $salesMessageId]
            );
            if ($done === false || pg_affected_rows($done) !== 1) {
                pg_query($conn, 'ROLLBACK');
                return false;
            }
            if (!pg_query($conn, 'COMMIT')) {
                throw new \RuntimeException('Could not commit regeneration.');
            }
            return true;
        } catch (\Throwable $e) {
            @pg_query($conn, 'ROLLBACK');
            throw $e;
        }
    }

    public function findInitialOutreachScope(
        int $companyId,
        int $contactId
    ): ?array {
        $result = pg_query_params(
            $this->connection(),
            "SELECT sales_message_id, conversation_id, status,
                    ai_model
             FROM sales_messages
             WHERE outreach_kind = 'INITIAL'
               AND status <> 'DISCARDED'
               AND outreach_company_id = $1
               AND outreach_recipient_contact_id = $2
               AND outreach_channel = 'EMAIL'
             ORDER BY sales_message_id LIMIT 1",
            [$companyId, $contactId]
        );
        if ($result === false) {
            throw new \RuntimeException(
                'Could not check initial outreach scope.'
            );
        }
        return pg_num_rows($result) === 1
            ? (pg_fetch_assoc($result) ?: null) : null;
    }

    public function hasNewerInbound(
        int $conversationId,
        int $sourceInboundMessageId
    ): bool {
        $result = pg_query_params(
            $this->connection(),
            "SELECT 1 FROM sales_messages
             WHERE conversation_id = $1
               AND direction = 'INBOUND'
               AND status = 'RECEIVED'
               AND sales_message_id > $2
             LIMIT 1",
            [$conversationId, $sourceInboundMessageId]
        );
        if ($result === false) {
            throw new \RuntimeException(
                'staleness_unverifiable'
            );
        }
        return pg_num_rows($result) === 1;
    }
}
