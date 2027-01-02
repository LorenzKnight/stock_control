<?php

namespace App\AiSales;

class SalesMessageService
{
	private SalesMessageRepository $repository;

	private SalesConversationRepository $conversationRepository;

	private SalesLeadRepository $leadRepository;

	private ?SalesCompanyRepository $companyRepository;

	private ?SalesContactRepository $contactRepository;

	private ?AiSalesAgentClient $aiSalesAgentClient;

	private ?SalesEmailSender $emailSender;

	private $adminAuthorizer;

	private SalesOperationalNotifier $notifier;

	private $suppressionProvider;

	public function __construct(
		SalesMessageRepository $repository,
		SalesConversationRepository $conversationRepository,
		SalesLeadRepository $leadRepository,
		?SalesCompanyRepository $companyRepository = null,
		?SalesContactRepository $contactRepository = null,
		?AiSalesAgentClient $aiSalesAgentClient = null,
		?SalesEmailSender $emailSender = null,
		?callable $adminAuthorizer = null,
		?SalesOperationalNotifier $notifier = null,
		?callable $suppressionProvider = null
	) {
		$this->repository =
			$repository;

		$this->conversationRepository =
			$conversationRepository;

		$this->leadRepository =
			$leadRepository;

		$this->companyRepository =
			$companyRepository;

		$this->contactRepository =
			$contactRepository;

		$this->aiSalesAgentClient =
			$aiSalesAgentClient;

		$this->emailSender =
			$emailSender;

		$this->adminAuthorizer = $adminAuthorizer
			?? static function (int $userId): bool {
				return function_exists(
					'check_user_permission'
				) && (
					check_user_permission(
						$userId,
						'root_access'
					) || check_user_permission(
						$userId,
						'system_admin'
					)
				);
			};

		$this->notifier = $notifier
			?? new SalesOperationalNotifier();
		$this->suppressionProvider = $suppressionProvider;
	}

	public function setSuppressionProvider(
		?callable $provider
	): void {
		$this->suppressionProvider = $provider;
	}

	/** Fail closed: lookup failure is never empty. */
	private function suppressedEmails(): array
	{
		try {
			$emails = $this->suppressionProvider !== null
				? ($this->suppressionProvider)()
				: (new SalesOutreachJobRepository())
					->suppressedEmails();
		} catch (\Throwable $e) {
			throw new \RuntimeException(
				'OUTREACH_STALE: suppression_unverifiable',
				0,
				$e
			);
		}
		if (!is_array($emails)) {
			throw new \RuntimeException(
				'OUTREACH_STALE: suppression_unverifiable'
			);
		}
		return $emails;
	}

	private function isInitialLike(array $message): bool
	{
		return ($message['outreach_kind'] ?? null) === 'INITIAL'
			|| (empty($message['outreach_kind'])
				&& empty($message['source_inbound_message_id']));
	}

	private function isFollowUp(array $message): bool
	{
		return ($message['outreach_kind'] ?? null)
			=== 'FOLLOW_UP';
	}

	/** INITIAL, FOLLOW_UP and legacy initial-like drafts
	 * share the outreach snapshot/approval/send gates. */
	private function isOutreachLike(array $message): bool
	{
		return $this->isInitialLike($message)
			|| $this->isFollowUp($message);
	}

	public function getMessagesByConversation(
		int $conversationId
	): array {
		if ($conversationId <= 0) {
			throw new \InvalidArgumentException(
				"Invalid conversation ID."
			);
		}

		$result = $this->repository->findByConversationId(
			$conversationId
		);

		if (
			empty($result["success"]) ||
			empty($result["data"])
		) {
			return [];
		}

		$messages = array_values(
			$result["data"]
		);

		foreach ($messages as &$message) {

			$message["sales_message_id"] =
				(int)($message["sales_message_id"] ?? 0);

			$message["conversation_id"] =
				(int)($message["conversation_id"] ?? 0);


			$approvedByUserId =
				$message["approved_by_user_id"] ?? null;

			$message["approved_by_user_id"] =
				$approvedByUserId !== null
					? (int)$approvedByUserId
					: null;


			$message["direction"] =
				(string)(
					$message["direction"] ?? ''
				);

			$message["sender_type"] =
				(string)(
					$message["sender_type"] ?? ''
				);

			$message["status"] =
				(string)(
					$message["status"] ?? "DRAFT"
				);


			$message["ai_generated"] =
				$this->isDatabaseTrue(
					$message["ai_generated"] ?? false
				);

			$message["approved"] =
				$this->isDatabaseTrue(
					$message["approved"] ?? false
				);

			$message["post_send_pending"] =
				$this->isDatabaseTrue(
					$message["post_send_pending"]
					?? false
				);

			if (
				isset($message["send_error"]) &&
				$message["send_error"] !== ''
			) {
				$message["send_error"] =
					SalesAiDraftJobRepository
						::sanitizeError(
							(string)$message["send_error"]
						);
			}
		}

		unset($message);

		$maxInboundId = 0;
		foreach ($messages as $message) {
			if ($message["direction"] === "INBOUND" &&
				$message["status"] === "RECEIVED") {
				$maxInboundId = max(
					$maxInboundId,
					$message["sales_message_id"]
				);
			}
		}
		foreach ($messages as &$message) {
			$sourceId = (int)(
				$message["source_inbound_message_id"] ?? 0
			);
			$message["possibly_stale"] =
				$sourceId > 0 &&
				$maxInboundId > $sourceId &&
				in_array(
					$message["status"],
					["PENDING_APPROVAL", "APPROVED", "DRAFT"],
					true
				);
		}
		unset($message);

		return $messages;
	}


	public function sendMessage(
		int $salesMessageId,
		string $expectedUpdatedAt,
		?array $operatorConfirmation = null
	): array {
		if ($salesMessageId <= 0) {
			throw new \InvalidArgumentException(
				"Invalid sales message ID."
			);
		}

		$message =
			$this->repository->findById(
				$salesMessageId
			);

		if ($message === null) {
			throw new \Exception(
				"Sales message not found."
			);
		}

		$status =
			(string)($message["status"] ?? '');

		if ($status !== "APPROVED") {
			throw new \Exception(
				"Only approved messages can be sent."
			);
		}

		$direction =
			(string)($message["direction"] ?? '');

		if ($direction !== "OUTBOUND") {
			throw new \Exception(
				"Only outbound messages can be sent."
			);
		}

		$approved =
			$this->isDatabaseTrue(
				$message["approved"] ?? false
			);

		if (!$approved) {
			throw new \Exception(
				"Message must be approved before sending."
			);
		}

		$conversationId =
			(int)($message["conversation_id"] ?? 0);

		if ($conversationId <= 0) {
			throw new \Exception(
				"Conversation not found for sales message."
			);
		}

		$conversation =
			$this->conversationRepository->findById(
				$conversationId
			);

		if ($conversation === null) {
			throw new \Exception(
				"Sales conversation not found."
			);
		}

		$salesLeadId =
			(int)($conversation["sales_lead_id"] ?? 0);

		if ($salesLeadId <= 0) {
			throw new \Exception(
				"Sales lead not found for conversation."
			);
		}

		$lead =
			$this->leadRepository->findById(
				$salesLeadId
			);

		if ($lead === null) {
			throw new \Exception(
				"Sales lead not found."
			);
		}

		$currentStage =
			(string)($lead["stage"] ?? "NEW");

		$channel =
			strtoupper(
				trim(
					(string)($conversation["channel"] ?? '')
				)
			);


		if (
			$channel === "EMAIL" &&
			$this->emailSender === null
		) {
			throw new \RuntimeException(
				"Sales email sender is required for EMAIL conversations."
			);
		}

		// Reply drafts: exact snapshot identity,
		// classification, staleness and restrictions
		// revalidated fail-closed before sending.
		if ($channel === "EMAIL"
			&& (int)($message["source_inbound_message_id"]
				?? 0) > 0) {
			$this->assertReplyDraftCurrent(
				$message,
				true,
				[
					'conversation' => $conversation,
					'lead' => $lead,
				]
			);
		}
		// Sending uses only the confirmation bound into
		// the approved snapshot; a caller-supplied
		// confirmation can never substitute it.
		$outreach = $this->assertOutreachCurrent($message);

		$providerMessageId =
			null;

		$now = null;
		$sentPersisted = false;


		if ($this->emailSender !== null) {

			if ($this->contactRepository === null) {
				throw new \RuntimeException(
					"Sales contact repository is required for email delivery."
				);
			}


			if ($channel !== "EMAIL") {
				throw new \RuntimeException(
					"Sales email sender only supports EMAIL conversations."
				);
			}


			$salesContactId =
				(int)($conversation["sales_contact_id"] ?? 0);

			if ($salesContactId <= 0) {
				throw new \RuntimeException(
					"Sales contact not found for conversation."
				);
			}


			$contact =
				$this->contactRepository->findById(
					$salesContactId
				);

			if ($contact === null) {
				throw new \RuntimeException(
					"Sales contact not found."
				);
			}


			$contactCompanyId =
				(int)($contact["sales_company_id"] ?? 0);

			$leadCompanyId =
				(int)($lead["sales_company_id"] ?? 0);

			if (
				$leadCompanyId <= 0 ||
				$contactCompanyId !== $leadCompanyId
			) {
				throw new \RuntimeException(
					"Sales contact does not belong to sales company."
				);
			}


			if (
				$this->isDatabaseTrue(
					$contact["do_not_contact"] ?? false
				)
			) {
				throw new \RuntimeException(
					"Sales contact is marked as do not contact."
				);
			}


			$email =
				trim(
					(string)($contact["email"] ?? '')
				);

			if (
				$email === '' ||
				!filter_var(
					$email,
					FILTER_VALIDATE_EMAIL
				)
			) {
				throw new \RuntimeException(
					"Sales contact does not have a valid email address."
				);
			}


			// Every send path, including legacy drafts and
			// replies, rechecks suppression/restrictions.
			$sendEligibility = SalesOutreachPolicy::eligibility(
				['sales_company_id' => $leadCompanyId],
				$contact,
				$this->suppressedEmails(),
				false,
				$outreach['snapshot']['operator_confirmation']
					?? null,
				$this->isOutreachLike($message)
			);
			$sendReasons = $sendEligibility['reasons'];
			if (!$this->isOutreachLike($message)
				&& !empty($message['source_inbound_message_id'])) {
				// A reply to a received inbound message has
				// its email channel evidenced by that inbound
				// message; suppression/restrictions still apply.
				$sendReasons = array_values(array_diff(
					$sendReasons,
					['unverified_email_channel']
				));
			}
			if ($sendReasons !== []) {
				throw new \RuntimeException(
					'OUTREACH_STALE: '
					. implode(',', $sendReasons)
				);
			}
			if ((int)($message["source_inbound_message_id"]
					?? 0) > 0
				&& (mb_strtolower(trim($email)) !== mb_strtolower(trim((string)(
					$message['reply_recipient_email'] ?? ''
				))) || $salesContactId !== (int)(
					$message['reply_recipient_contact_id'] ?? 0
				))) {
				throw new \RuntimeException(
					'OUTREACH_STALE: smtp_recipient_mismatch'
				);
			}
			if ($this->isOutreachLike($message)
				&& (mb_strtolower($email) !== (string)(
					$outreach['snapshot']['recipient_email'] ?? ''
				) || $salesContactId !== (int)(
					$outreach['snapshot']['contact_id'] ?? 0
				))) {
				throw new \RuntimeException(
					'OUTREACH_STALE: smtp_recipient_mismatch'
				);
			}

			$subject =
				trim(
					(string)($message["subject"] ?? '')
				);

			if ($subject === '') {
				throw new \RuntimeException(
					"Sales email subject is required."
				);
			}


			$messageBody =
				trim(
					(string)($message["message"] ?? '')
				);

			if ($messageBody === '') {
				throw new \RuntimeException(
					"Sales email message is required."
				);
			}


			// Threading references the exact source
			// inbound message, not the latest mail in
			// the conversation.
			$inReplyTo = null;
			$references = null;
			$sourceId = (int)(
				$message["source_inbound_message_id"] ?? 0
			);

			if ($sourceId > 0) {
				$source = $this->repository
					->findById($sourceId);

				// An explicit source must be valid;
				// never silently send as a standalone
				// email instead.
				if (
					$source === null ||
					(int)($source["conversation_id"] ?? 0)
						!== $conversationId ||
					($source["direction"] ?? '')
						!== "INBOUND" ||
					($source["status"] ?? '')
						!== "RECEIVED"
				) {
					throw new
						DraftGenerationDefinitiveException(
							"Source inbound message is " .
							"not valid for this " .
							"conversation."
						);
				}

				$inReplyTo = SalesEmailSender
					::normalizeMessageId(
						$source["provider_message_id"]
						?? null
					);

				if ($inReplyTo === null) {
					throw new
						DraftGenerationDefinitiveException(
							"Source inbound message has " .
							"no valid Message-ID."
						);
				}

				// Historical chain fallback: when the
				// source has no References, rebuild
				// from its In-Reply-To.
				$sourceReferences =
					$source["email_references"] ?? null;

				if (
					trim((string)$sourceReferences)
						=== ''
				) {
					$sourceReferences =
						$source[
							"in_reply_to_provider_message_id"
						] ?? null;
				}

				$references = SalesEmailSender
					::buildReferences(
						$sourceReferences,
						$inReplyTo
					);
			}

			// Atomic claim: only one concurrent request
			// can send this approved message. No
			// transaction is held during SMTP delivery.
			// Recheck immediately before the protected
			// claim/SMTP operation with fresh state.
			$freshMessage = $this->repository
				->findById($salesMessageId);
			if ($freshMessage === null
				|| (string)($freshMessage['updated_at'] ?? '')
					!== $expectedUpdatedAt) {
				throw new \RuntimeException(
					'OUTREACH_STALE: message_changed'
				);
			}
			if ((int)($freshMessage[
					"source_inbound_message_id"] ?? 0) > 0) {
				$this->assertReplyDraftCurrent(
					$freshMessage,
					true,
					[
						'conversation' => $conversation,
						'lead' => $lead,
						'contact' => $contact,
					]
				);
			}
			$outreach = $this->assertOutreachCurrent(
				$freshMessage
			);
			if ($this->isOutreachLike($freshMessage)
				&& mb_strtolower($email) !== (string)(
					$outreach['snapshot']['recipient_email'] ?? ''
				)) {
				throw new \RuntimeException(
					'OUTREACH_STALE: smtp_recipient_mismatch'
				);
			}
			if ($this->isFollowUp($message)) {
				// Thread onto the exact anchor message
				// the follow-up references.
				$anchorId = (int)(
					$message['follow_up_anchor_message_id']
					?? 0
				);
				$anchor = $anchorId > 0
					? $this->repository->findById($anchorId)
					: null;
				if ($anchor === null
					|| (int)($anchor['conversation_id'] ?? 0)
						!== $conversationId) {
					throw new \RuntimeException(
						'FOLLOW_UP_INELIGIBLE: anchor_not_sent'
					);
				}
				$inReplyTo = SalesEmailSender
					::normalizeMessageId(
						$anchor['provider_message_id'] ?? null
					);
				if ($inReplyTo === null) {
					throw new \RuntimeException(
						'FOLLOW_UP_INELIGIBLE: '
						. 'anchor_evidence_missing'
					);
				}
				$references = SalesEmailSender
					::buildReferences(
						$anchor['email_references'] ?? null,
						$inReplyTo
					);
			}

			$claimToken = bin2hex(random_bytes(16));

			// Generate and persist the Message-ID with
			// the claim, before SMTP. Each confirmed-safe
			// manual retry gets a fresh Message-ID; the
			// previous attempt ID stays in send_error
			// history until the new claim replaces it.
			$fromEmail = trim(
				(string)(
					$_ENV["AI_SALES_FROM_EMAIL"]
					?? "sales@allstockcontrol.com"
				)
			);
			$providerMessageId = SalesEmailSender
				::generateMessageId($fromEmail);

			if (
				!$this->repository->claimForSend(
					$salesMessageId,
					$claimToken,
					$expectedUpdatedAt,
					$providerMessageId,
					$inReplyTo,
					$references,
					$this->isOutreachLike($message)
						? (string)($message[
							'outreach_approved_hash'
						] ?? '')
						: null,
					$email
				)
			) {
				$sourceId = (int)($message[
					"source_inbound_message_id"
				] ?? 0);
				if ($sourceId > 0 && $this->repository
					->hasNewerInbound(
						(int)$message["conversation_id"],
						$sourceId
					)) {
					throw new \RuntimeException(
						"STALE_DRAFT: a newer inbound " .
						"message makes this draft stale."
					);
				}
				throw new \RuntimeException(
					"Sales message is already being " .
					"sent or is no longer approved."
				);
			}

			// Claim committed (SENDING persisted)
			// before any SMTP call.
			$this->notifier->notifyOperationalStatus(
				$conversationId,
				'send',
				'SENDING',
				$salesMessageId
			);

			try {
				try {
					$delivery = $this->emailSender->send(
						$email,
						$subject,
						$messageBody,
						$inReplyTo,
						$references,
						$providerMessageId
					);
				} catch (
					EmailSendConfirmedFailureException $e
				) {
					if ($this->repository->failSend(
						$salesMessageId,
						$claimToken,
						"Email delivery failed before " .
						"provider acceptance.",
						false
					)) {
						$this->notifier
							->notifyOperationalStatus(
								$conversationId,
								'send',
								'APPROVED',
								$salesMessageId
							);
					}
					throw $e;
				} catch (EmailSendUncertainException $e) {
					if ($this->repository->failSend(
						$salesMessageId,
						$claimToken,
						"Email delivery outcome is " .
						"uncertain; manual resolution " .
						"required.",
						true
					)) {
						$this->notifier
							->notifyOperationalStatus(
								$conversationId,
								'send',
								'SEND_UNCERTAIN',
								$salesMessageId
							);
					}
					throw $e;
				} catch (\Throwable $e) {
					$this->repository->releaseSendLock(
						$salesMessageId
					);
					throw $e;
				}

				$providerMessageId =
					SalesEmailSender::normalizeMessageId(
						$delivery["provider_message_id"]
						?? null
					) ?? $providerMessageId;

				$now = date("Y-m-d H:i:s");

				try {
					$completed = $this->repository
						->completeSend(
							$salesMessageId,
							$claimToken,
							$providerMessageId,
							$inReplyTo,
							$references,
							$now
						);
				} catch (\Throwable $e) {
					// Sent successfully but local persistence
					// failed: park as uncertain with the
					// provider ID, never resend blindly.
					try {
						if ($this->repository->failSend(
							$salesMessageId,
							$claimToken,
							"Sent but local persistence " .
							"failed; manual resolution " .
							"required.",
							true,
							$providerMessageId,
							$now
						)) {
							$this->notifier
								->notifyOperationalStatus(
									$conversationId,
									'send',
									'SEND_UNCERTAIN',
									$salesMessageId
								);
						}
					} catch (\Throwable $ignored) {
						// Stale SENDING recovery will park
						// it as SEND_UNCERTAIN.
					}

					throw new EmailSendUncertainException(
						"Email sent but local persistence " .
						"failed; manual resolution required.",
						0,
						$e
					);
				}

				if (!$completed) {
					$this->repository->releaseSendLock(
						$salesMessageId
					);
					throw new EmailSendUncertainException(
						"Email sent but send claim was " .
						"lost; manual resolution required."
					);
				}

				$sentPersisted = true;

				// SENT persisted with
				// post_send_pending = TRUE until the
				// finalization transaction below.
				$this->notifier
					->notifyOperationalStatus(
						$conversationId,
						'send',
						'POST_SEND_PENDING',
						$salesMessageId
					);

				$this->repository->releaseSendLock(
					$salesMessageId
				);
			} finally {
				// Centralized release: exactly once,
				// same PostgreSQL session, original
				// exception preserved.
				try {
					$this->repository->releaseSendLock(
						$salesMessageId
					);
				} catch (\Throwable $ignored) {
				}
			}
		}

		$newStage = null;

		if (
			in_array(
				$currentStage,
				[
					"NEW",
					"RESEARCHING"
				],
				true
			)
		) {
			$newStage = "CONTACTED";
		}

		$now =
			$now ?? date("Y-m-d H:i:s");

		if (empty($sentPersisted)) {
			$this->repository->markAsSent(
				$salesMessageId,
				$now,
				$providerMessageId
			);

			$this->conversationRepository
				->markWaitingReply(
					$conversationId,
					$now
				);

			$this->leadRepository
				->updateAfterContact(
					$salesLeadId,
					$now,
					$newStage,
					"Wait for reply"
				);

			$this->notifier->notifyOperationalStatus(
				$conversationId,
				'send',
				'SENT',
				$salesMessageId
			);
		} else {
			// Short finalization transaction only;
			// guarded updates never overwrite newer
			// inbound state. If this fails the message
			// stays SENT and cannot be resent.
			global $sql;

			if (
				$sql &&
				!pg_query($sql, "BEGIN")
			) {
				throw new \RuntimeException(
					"Could not begin finalization."
				);
			}

			try {
				$this->conversationRepository
					->markWaitingReplyIfNotNewer(
						$conversationId,
						$now
					);

				$this->leadRepository
					->updateAfterContactIfNotAdvanced(
						$salesLeadId,
						$now,
						$newStage,
						"Wait for reply"
					);

				// Phase 5C-1: schedule the next
				// follow-up from this confirmed send,
				// atomically with finalization. Only
				// INITIAL/FOLLOW_UP anchors with SMTP
				// evidence schedule; ineligibility at
				// this instant schedules nothing and
				// never fails the send.
				if ($sql) {
					(new SalesFollowUpService())
						->scheduleAfterSend(
							$salesMessageId
						);
				}

				$this->repository
					->clearPostSendPending(
						$salesMessageId
					);

				if (
					$sql &&
					!pg_query($sql, "COMMIT")
				) {
					throw new \RuntimeException(
						"Could not commit finalization."
					);
				}

				// post_send_pending cleared and
				// committed: fully finalized.
				$this->notifier
					->notifyOperationalStatus(
						$conversationId,
						'send',
						'SENT',
						$salesMessageId
					);
			} catch (\Throwable $e) {
				if ($sql) {
					pg_query($sql, "ROLLBACK");
				}

				// post_send_pending stays TRUE for
				// scheduler reconciliation; the SENT
				// message can never be resent.
				error_log(
					"[AI Sales] Send finalized but " .
					"conversation/lead update failed " .
					"for message {$salesMessageId}."
				);
			}
		}

		return [
			"sales_message_id" =>
				$salesMessageId,

			"conversation_id" =>
				$conversationId,

			"sales_lead_id" =>
				$salesLeadId,

			"previous_stage" =>
				$currentStage,

			"current_stage" =>
				$newStage ?? $currentStage,

			"sent_at" =>
				$now,
			
			"provider_message_id" =>
				$providerMessageId
		];
	}


	public function receiveMessage(
		int $conversationId,
		string $message,
		?string $subject = null,
		?string $providerMessageId = null,
		?string $inReplyTo = null,
		?string $references = null,
		bool $classificationVerified = false
	): array {
		if ($conversationId <= 0) {
			throw new \InvalidArgumentException(
				"Invalid conversation ID."
			);
		}

		$message =
			trim($message);

		if ($message === '') {
			throw new \InvalidArgumentException(
				"Message cannot be empty."
			);
		}

		if (!$classificationVerified) {
			// Manual registration path: deterministic
			// classification cannot be bypassed. An
			// opt-out, bounce or auto-reply must never
			// enter the commercial lifecycle (REPLIED
			// stage + AI draft) through this method.
			// The mailbox processor passes true only
			// after classifying (or an operator
			// override) and routing as commercial.
			$classification =
				(new SalesInboundClassifier())->classify([
					"subject" => $subject,
					"body_text" => $message,
					"from_email" => null,
					"headers" => []
				]);
			if (
				$classification["classification"]
				!== SalesInboundClassifier::COMMERCIAL_REPLY
			) {
				throw new \InvalidArgumentException(
					"Manual inbound message classified as "
					. $classification["classification"]
					. "; only commercial replies can be"
					. " registered manually."
				);
			}
		}


		$conversation =
			$this->conversationRepository->findById(
				$conversationId
			);

		if ($conversation === null) {
			throw new \Exception(
				"Sales conversation not found."
			);
		}


		$salesLeadId =
			(int)(
				$conversation["sales_lead_id"]
				?? 0
			);

		if ($salesLeadId <= 0) {
			throw new \Exception(
				"Sales lead not found for conversation."
			);
		}


		$lead =
			$this->leadRepository->findById(
				$salesLeadId
			);

		if ($lead === null) {
			throw new \Exception(
				"Sales lead not found."
			);
		}


		$currentStage =
			(string)(
				$lead["stage"]
				?? "NEW"
			);


		$now =
			date("Y-m-d H:i:s");


		$subject =
			$subject !== null
				? trim($subject)
				: null;

		if ($subject === '') {
			$subject = null;
		}


		$providerMessageId =
			$providerMessageId !== null
				? trim($providerMessageId)
				: null;

		if ($providerMessageId === '') {
			$providerMessageId = null;
		}


		$salesMessageId =
			$this->repository->createInbound([
				"conversation_id" =>
					$conversationId,

				"direction" =>
					"INBOUND",

				"sender_type" =>
					"CONTACT",

				"subject" =>
					$subject,

				"message" =>
					$message,

				"provider_message_id" =>
					$providerMessageId,

				"in_reply_to_provider_message_id" =>
					SalesEmailSender::normalizeMessageId(
						$inReplyTo
					),

				"email_references" =>
					SalesEmailSender::buildReferences(
						$references,
						null
					),

				"status" =>
					"RECEIVED",

				"ai_generated" =>
					false,

				"approved" =>
					false,

				"received_at" =>
					$now,

				"updated_at" =>
					$now
			]);


		// Phase 5C-1: a commercial reply ends any live
		// follow-up sequence for this conversation, in
		// the same transaction when the mailbox
		// processor holds one (conversation lock 6955
		// already held; no recipient lock is taken, so
		// the global order cannot invert). Prepared
		// follow-up drafts lose approval here and the
		// approve/claim gates block them regardless.
		global $sql;
		if ($sql) {
			(new SalesFollowUpService())
				->cancelForConversation(
					$conversationId,
					'commercial_reply_received'
				);
		}

		$this->conversationRepository
			->markOpenAfterReply(
				$conversationId,
				$now
			);


		$newStage =
			$currentStage;

		if (
			in_array(
				$currentStage,
				[
					"NEW",
					"RESEARCHING",
					"CONTACTED"
				],
				true
			)
		) {
			$this->leadRepository
				->markReplied(
					$salesLeadId,
					$now
				);

			$newStage =
				"REPLIED";

		} else {
			$this->leadRepository
				->updateAfterContact(
					$salesLeadId,
					$now
				);
		}


		return [
			"sales_message_id" =>
				$salesMessageId,

			"conversation_id" =>
				$conversationId,

			"sales_lead_id" =>
				$salesLeadId,

			"previous_stage" =>
				$currentStage,

			"current_stage" =>
				$newStage,

			"received_at" =>
				$now
		];
	}



	/**
	 * Generate outreach via the agent, falling back to the
	 * grounded deterministic template on recoverable agent
	 * failures (provider/auth/rate-limit/timeout/service,
	 * invalid structured response, missing subject, content
	 * validation, transport). Previously only an ungrounded
	 * AI draft reached the fallback; an HTTP 500 from the
	 * agent threw before it and no draft was produced.
	 * The original failure category is returned for
	 * persistence so systemic failures stay visible.
	 *
	 * @return array{0:array,1:array} [generated, generation]
	 */
	private function generateOutreachWithFallback(
		array $context,
		?int $timeout = null
	): array {
		$this->aiSalesAgentClient ??=
			new AiSalesAgentClient();
		try {
			$generated = $timeout === null
				? $this->aiSalesAgentClient
					->generateFirstOutreach($context)
				: $this->aiSalesAgentClient
					->generateFirstOutreach($context, $timeout);
			$validation = SalesOutreachPolicy::validateDraft(
				$generated, $context
			);
			if ($validation['valid']) {
				return [$generated, [
					'method' => 'ai',
					'model' => $generated['model'] ?? null,
					'failure_category' => null,
					'correlation_id' => null,
					'personalization' =>
						SalesOutreachPolicy::personalizationClassification(
							$context,
							$validation['assertions']
						),
					'evidence_refs_used' =>
						$validation['claim_refs'],
				]];
			}
			$category = 'content_validation';
			$correlationId = null;
		} catch (AiSalesAgentRequestException $e) {
			$category = $e->errorCategory()
				?? 'provider_service_failure';
			$correlationId = $e->correlationId();
		} catch (AiSalesAgentTimeoutException $e) {
			$category = 'provider_timeout';
			$correlationId = null;
		} catch (\RuntimeException $e) {
			// Client-side agent failures: empty outreach,
			// missing subject, invalid JSON, unconfigured
			// URL, transport. Classify by controlled
			// wording; never persist the raw message.
			$message = $e->getMessage();
			$category = str_contains($message, 'without an email subject')
				? 'missing_subject'
				: (str_contains($message, 'not configured')
					|| str_contains($message, 'resolve AI Sales Agent URL')
					? 'provider_auth_config'
					: (str_contains($message, 'invalid JSON')
						|| str_contains($message, 'empty outreach')
						? 'invalid_structured_response'
						: 'provider_service_failure'));
			$correlationId = null;
		}
		error_log(
			'AI Sales outreach fallback: category='
			. $category
			. ' correlation_id='
			. ($correlationId ?? '-')
		);
		$generated = SalesOutreachPolicy::templateDraft($context);
		$validation = SalesOutreachPolicy::validateDraft(
			$generated, $context
		);
		if (!$validation['valid']) {
			// Failed-attempt diagnostics stay on the job;
			// the preserved existing draft and its
			// generation metadata are never overwritten.
			throw new DraftGenerationDefinitiveException(
				'OUTREACH_INVALID_DRAFT: '
				. implode(',', $validation['errors']),
				[
					'stage' => 'fallback_validation',
					'failure_category' => $category,
					'correlation_id' => $correlationId,
					'validation_codes' =>
						$validation['errors'],
					'fallback_attempted' => true,
					'usable_personalization_evidence' =>
						($context['commercial_angle']
							['usable_evidence_refs'] ?? [])
							!== [],
				]
			);
		}
		return [$generated, [
			'method' => 'template_fallback',
			'model' => $generated['model'] ?? null,
			'failure_category' => $category,
			'correlation_id' => $correlationId,
			'personalization' =>
				SalesOutreachPolicy::personalizationClassification(
					$context,
					$validation['assertions']
				),
			'evidence_refs_used' => $validation['claim_refs'],
		]];
	}

	public function generateFirstOutreach(
		int $conversationId,
		?int $timeout = null,
		?string $operatorLanguage = null,
		?array $suppressedEmails = null,
		?array $operatorConfirmation = null,
		?array $fence = null,
		?int $expectedContactId = null,
		?int $expectedCompanyId = null
	): array {
		if ($conversationId <= 0) {
			throw new \InvalidArgumentException(
				"Invalid conversation ID."
			);
		}


		$conversation =
			$this->conversationRepository
				->findById(
					$conversationId
				);


		if ($conversation === null) {
			throw new \Exception(
				"Sales conversation not found."
			);
		}


		$salesLeadId =
			(int)(
				$conversation["sales_lead_id"]
					?? 0
			);


		if ($salesLeadId <= 0) {
			throw new \Exception(
				"Sales lead not found for conversation."
			);
		}


		$lead =
			$this->leadRepository
				->findById(
					$salesLeadId
				);


		if ($lead === null) {
			throw new \Exception(
				"Sales lead not found."
			);
		}


		$salesCompanyId =
			(int)(
				$lead["sales_company_id"]
					?? 0
			);


		if ($salesCompanyId <= 0) {
			throw new \Exception(
				"Sales company not found for lead."
			);
		}


		$this->companyRepository ??=
			new SalesCompanyRepository();


		$company =
			$this->companyRepository
				->findById(
					$salesCompanyId
				);


		if ($company === null) {
			throw new \Exception(
				"Sales company not found."
			);
		}


		// The conversation contact is the recipient. The
		// lead primary contact is a separate identity and
		// is only a legacy fallback when no exact recipient
		// is expected (pre-outreach conversations without a
		// contact); a fenced/expected recipient must match
		// the conversation contact exactly.
		$salesContactId =
			(int)(
				$conversation["sales_contact_id"]
					??
				($expectedContactId === null
					? $lead["primary_contact_id"]
					: 0)
					??
				0
			);


		if ($salesContactId <= 0) {
			throw new \Exception(
				"Sales contact not found for conversation."
			);
		}


		$this->contactRepository ??=
			new SalesContactRepository();


		$contact =
			$this->contactRepository
				->findById(
					$salesContactId
				);


		if ($contact === null) {
			throw new \Exception(
				"Sales contact not found."
			);
		}


		if (
			(int)(
				$contact["sales_company_id"]
					?? 0
			)
			!== $salesCompanyId
		) {
			throw new \Exception(
				"Sales contact does not belong to sales company."
			);
		}


		if (($expectedContactId !== null
				&& $expectedContactId !== $salesContactId)
			|| ($expectedCompanyId !== null
				&& $expectedCompanyId !== $salesCompanyId)
			|| strtoupper((string)(
				$conversation['channel'] ?? 'EMAIL'
			)) !== 'EMAIL') {
			throw new DraftGenerationDefinitiveException(
				'OUTREACH_IDENTITY_MISMATCH'
			);
		}
		$scopeExisting = $this->repository
			->findInitialOutreachScope(
				$salesCompanyId,
				$salesContactId
			);
		if ($scopeExisting !== null) {
			return [
				'sales_message_id' => (int)(
					$scopeExisting['sales_message_id'] ?? 0
				),
				'conversation_id' => (int)(
					$scopeExisting['conversation_id']
					?? $conversationId
				),
				'sales_lead_id' => $salesLeadId,
				'status' => (string)(
					$scopeExisting['status']
					?? 'PENDING_APPROVAL'
				),
				'ai_model' => $scopeExisting['ai_model'] ?? null,
				'created' => false,
			];
		}

		/*
		 * Prevent duplicate initial outreach.
		 */
		$messageResult =
			$this->repository
				->findByConversationId(
					$conversationId
				);


		if (
			!empty($messageResult["success"]) &&
			!empty($messageResult["data"])
		) {
			foreach (
				$messageResult["data"]
					as $existingMessage
			) {
				if (
					(string)(
						$existingMessage["direction"]
							?? ''
					) === "OUTBOUND" &&
					(string)(
						$existingMessage["sender_type"]
							?? ''
					) === "AI"
				) {
					return [
						"sales_message_id" =>
							(int)(
								$existingMessage[
									"sales_message_id"
								] ?? 0
							),

						"conversation_id" =>
							$conversationId,

						"sales_lead_id" =>
							$salesLeadId,

						"status" =>
							(string)(
								$existingMessage["status"]
									?? "PENDING_APPROVAL"
							),

						"ai_model" =>
							$existingMessage["ai_model"]
								?? null,

						"created" =>
							false
					];
				}
			}


			throw new \Exception(
				"Initial outreach can only be generated for a new conversation."
			);
		}


		// Internal draft generation never requires or
		// records a communication eligibility confirmation
		// ($operatorConfirmation is accepted only for
		// signature compatibility and is never persisted);
		// confirmation is an explicit approval-time action.
		// Every recipient restriction still fails closed.
		$eligibility =
			SalesOutreachPolicy::generationEligibility(
				$company,
				$contact,
				$suppressedEmails
					?? $this->suppressedEmails()
			);
		if (!$eligibility['eligible']) {
			throw new DraftGenerationDefinitiveException(
				'OUTREACH_INELIGIBLE: '
				. implode(',', $eligibility['reasons'])
			);
		}
		$language = SalesOutreachPolicy::language(
			$operatorLanguage, $contact, $company
		);
		$context = SalesOutreachPolicy::context(
			$company, $contact, $language
		);
		[$generatedOutreach, $generation] =
			$this->generateOutreachWithFallback(
				$context, $timeout
			);
		$validation = SalesOutreachPolicy::validateDraft(
			$generatedOutreach, $context
		);
		$snapshot = SalesOutreachPolicy::snapshot(
			$company, $contact, $language,
			$generatedOutreach['model'] ?? null,
			null,
			$generation
		);

		$now =
			date(
				"Y-m-d H:i:s"
			);


		$draftData = [
					"conversation_id" =>
						$conversationId,

					"direction" =>
						"OUTBOUND",

					"sender_type" =>
						"AI",

					"subject" =>
						$generatedOutreach["subject"]
							?? null,

					"message" =>
						$generatedOutreach["message"],

					"status" =>
						"PENDING_APPROVAL",

					"ai_generated" =>
						true,

					"ai_model" =>
						$generatedOutreach["model"]
							?? null,

					"approved" =>
						false,

					"outreach_kind" => "INITIAL",
				"outreach_snapshot" => json_encode($snapshot),
				"outreach_claim_refs" =>
					json_encode($validation['claim_refs']),
				"outreach_language" => $language,
				"outreach_recipient_contact_id" => $salesContactId,
				"outreach_product_knowledge_version" =>
					SalesProductKnowledge::VERSION,
				"outreach_snapshot_hash" => $snapshot['hash'],
				"outreach_company_id" => $salesCompanyId,
				"outreach_channel" => "EMAIL",
				"outreach_assertions" =>
					json_encode($validation['assertions']),
				"outreach_approved_hash" => null,

				"updated_at" =>
						$now
			];
		$salesMessageId = $fence !== null
			? $this->repository->createOutreachDraftFenced(
				$draftData,
				(int)($fence['job_id'] ?? 0),
				(string)($fence['claim_token'] ?? '')
			)
			: $this->repository->createAiDraft($draftData);
		if ($salesMessageId === null || $salesMessageId <= 0) {
			throw new DraftGenerationDefinitiveException(
				'OUTREACH_JOB_FENCED'
			);
		}


		$this->conversationRepository
			->updateSubject(
				$conversationId,
				$generatedOutreach["subject"]
					?? null
			);


		return [
			"sales_message_id" =>
				$salesMessageId,

			"conversation_id" =>
				$conversationId,

			"sales_lead_id" =>
				$salesLeadId,

			"status" =>
				"PENDING_APPROVAL",

			"ai_model" =>
				$generatedOutreach["model"]
					?? null,

			"created" =>
				true,

			"created_at" =>
				$now
		];
	}


	/**
	 * Resolve and validate the exact reply context shared by
	 * manual, template and AI reply generation. Fail closed
	 * on identity mismatch, non-commercial classification,
	 * suppression and active communication holds.
	 *
	 * @return array{conversation:array,lead:array,
	 *   company:array,contact:array,source:array,
	 *   recipient_email:string}
	 */
	private function replyContext(
		int $conversationId,
		int $sourceInboundMessageId,
		bool $requireLatest = true,
		?array $knownSource = null,
		?array $known = null
	): array {
		$conversation = $known['conversation']
			?? $this->conversationRepository
				->findById($conversationId);
		if ($conversation === null) {
			throw new DraftGenerationDefinitiveException(
				"Sales conversation not found."
			);
		}
		if (strtoupper((string)(
			$conversation["channel"] ?? "EMAIL"
		)) !== "EMAIL") {
			throw new DraftGenerationDefinitiveException(
				"Reply drafts require an EMAIL conversation."
			);
		}
		if (strtoupper(trim((string)(
			$conversation["status"] ?? "OPEN"
		))) === "CLOSED") {
			throw new DraftGenerationDefinitiveException(
				"Reply drafts require an open conversation."
			);
		}
		$lead = $known['lead']
			?? $this->leadRepository->findById(
				(int)($conversation["sales_lead_id"] ?? 0)
			);
		if ($lead === null) {
			throw new DraftGenerationDefinitiveException(
				"Sales lead not found."
			);
		}
		$company = $known['company']
			?? ($this->companyRepository !== null
				? $this->companyRepository->findById(
					(int)($lead["sales_company_id"] ?? 0)
				)
				: [
					"sales_company_id" => (int)(
						$lead["sales_company_id"] ?? 0
					),
				]);
		if ($company === null) {
			throw new DraftGenerationDefinitiveException(
				"Sales company not found."
			);
		}
		// Exact recipient: the conversation contact only.
		// The lead primary is never substituted, including
		// when the conversation contact is missing: fail
		// closed until the exact recipient is established.
		$contactId = (int)(
			$conversation["sales_contact_id"] ?? 0
		);
		if ($contactId <= 0) {
			throw new DraftGenerationDefinitiveException(
				"Sales contact not found for conversation."
			);
		}
		$this->contactRepository ??=
			new SalesContactRepository();
		$contact = (isset($known['contact'])
			&& (int)($known['contact']
				["sales_contact_id"] ?? 0) === $contactId)
			? $known['contact']
			: $this->contactRepository
				->findById($contactId);
		if ($contact === null
			|| (int)($contact["sales_company_id"] ?? 0)
				!== (int)($company["sales_company_id"] ?? 0)) {
			throw new DraftGenerationDefinitiveException(
				"Sales contact does not belong to sales company."
			);
		}
		$email = mb_strtolower(trim(
			(string)($contact["email"] ?? '')
		));
		if ($email === ''
			|| filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
			throw new DraftGenerationDefinitiveException(
				"Sales contact does not have a valid email address."
			);
		}
		if ($this->isDatabaseTrue(
			$contact["do_not_contact"] ?? false
		)) {
			throw new DraftGenerationDefinitiveException(
				"Sales contact is marked as do not contact."
			);
		}
		$source = $knownSource
			?? $this->repository->findById(
				$sourceInboundMessageId
			);
		if ($source === null
			|| (int)($source["conversation_id"] ?? 0)
				!== $conversationId
			|| (string)($source["direction"] ?? '')
				!== "INBOUND"
			|| (string)($source["status"] ?? '')
				!== "RECEIVED") {
			throw new DraftGenerationDefinitiveException(
				"Source message must be an inbound message "
				. "with RECEIVED status in this conversation."
			);
		}
		// A reply to an older inbound while a newer one
		// exists would be stale on creation.
		if ($requireLatest
			&& $this->repository->hasNewerInbound(
				$conversationId,
				$sourceInboundMessageId
			)) {
			throw new DraftGenerationDefinitiveException(
				"STALE_DRAFT: newer inbound message exists."
			);
		}
		// Only an eligible commercial reply may proceed.
		// The canonical persisted event (earliest
		// non-duplicate) decides when it carries a
		// classification; a NULL classification or a
		// legacy message without any event is classified
		// deterministically from its actual content
		// (body_text contract). Non-commercial,
		// ambiguous and unclassified content never
		// bypasses classification.
		$event = $this->repository
			->inboundClassificationForMessage(
				$sourceInboundMessageId
			);
		if ($event !== null
			&& (string)($event["review_status"] ?? '')
				=== 'PENDING_REVIEW') {
			throw new DraftGenerationDefinitiveException(
				"Inbound message is pending review."
			);
		}
		$classification = $event !== null
			? trim((string)($event["classification"] ?? ''))
			: '';
		if ($classification === '') {
			$classification = (new SalesInboundClassifier())
				->classify([
					'subject' => (string)(
						$source["subject"] ?? ''
					),
					'body_text' => (string)(
						$source["message"] ?? ''
					),
					'from_email' => $email,
				])['classification'];
		}
		if ($classification
			!== SalesInboundClassifier::COMMERCIAL_REPLY) {
			throw new DraftGenerationDefinitiveException(
				"Non-commercial inbound classification: "
				. $classification
			);
		}
		// Suppression + active holds, fail closed on lookup
		// failure (suppressedEmails throws).
		if (in_array(
			$email,
			$this->suppressedEmails(),
			true
		)) {
			throw new DraftGenerationDefinitiveException(
				"Recipient is suppressed or on communication hold."
			);
		}
		return [
			'conversation' => $conversation,
			'lead' => $lead,
			'company' => $company,
			'contact' => $contact,
			'source' => $source,
			'recipient_email' => $email,
		];
	}

	/**
	 * Fail-closed currentness for an existing reply
	 * draft (edit/approve/send/regenerate): persisted
	 * recipient snapshot present and still identical to
	 * the exact conversation contact/email, source
	 * classification still commercial, no newer inbound
	 * (when required), suppression/holds/DNC enforced
	 * via replyContext(). Legacy drafts without a
	 * snapshot are blocked, never silently rebound.
	 */
	private function assertReplyDraftCurrent(
		array $message,
		bool $requireLatest = true,
		?array $known = null
	): array {
		$sourceId = (int)(
			$message["source_inbound_message_id"] ?? 0
		);
		$conversationId = (int)(
			$message["conversation_id"] ?? 0
		);
		$snapshotContactId = (int)(
			$message["reply_recipient_contact_id"] ?? 0
		);
		$snapshotEmail = mb_strtolower(trim((string)(
			$message["reply_recipient_email"] ?? ''
		)));
		if ($sourceId <= 0 || $conversationId <= 0
			|| $snapshotContactId <= 0
			|| $snapshotEmail === '') {
			throw new DraftGenerationDefinitiveException(
				"Reply draft has no exact recipient "
				. "snapshot; discard and recreate it."
			);
		}
		$context = $this->replyContext(
			$conversationId,
			$sourceId,
			$requireLatest,
			null,
			$known
		);
		if ((int)($context['contact']
				["sales_contact_id"] ?? 0)
				!== $snapshotContactId
			|| $context['recipient_email']
				!== $snapshotEmail) {
			throw new DraftGenerationDefinitiveException(
				"Reply recipient changed since draft "
				. "creation; discard and recreate it."
			);
		}
		return $context;
	}

	/** Operator edit gate for reply drafts. */
	public function assertReplyDraftEditable(
		int $salesMessageId
	): void {
		$message = $this->repository->findById(
			$salesMessageId
		);
		if ($message === null
			|| (int)($message[
				"source_inbound_message_id"] ?? 0) <= 0) {
			throw new DraftGenerationDefinitiveException(
				"Reply draft not found."
			);
		}
		$this->assertReplyDraftCurrent($message);
	}

	private static function validateReplyContent(
		string $subject,
		string $body
	): array {
		$subject = trim(preg_replace(
			'/\s+/u',
			' ',
			$subject
		) ?? '');
		$body = trim($body);
		if ($subject === '' || mb_strlen($subject) > 500) {
			throw new \InvalidArgumentException(
				"A reply subject of at most 500 characters "
				. "is required."
			);
		}
		if ($body === '' || mb_strlen($body) > 20000) {
			throw new \InvalidArgumentException(
				"A reply body of at most 20000 characters "
				. "is required."
			);
		}
		SalesReplyTemplateCatalog::assertNoPlaceholders(
			$subject
		);
		SalesReplyTemplateCatalog::assertNoPlaceholders(
			$body
		);
		return [$subject, $body];
	}

	/**
	 * Create an operator-authored reply draft without any
	 * AI provider involvement. Serialized with AI draft
	 * generation on the same per-conversation lock; the
	 * partial unique index guarantees one active draft per
	 * inbound message even under races the lock cannot see.
	 */
	public function createManualReplyDraft(
		int $conversationId,
		int $sourceInboundMessageId,
		string $subject,
		string $body,
		string $method = 'MANUAL',
		?string $templateKey = null,
		?string $language = null,
		?array $expectedRecipient = null
	): array {
		if ($conversationId <= 0
			|| $sourceInboundMessageId <= 0) {
			throw new \InvalidArgumentException(
				"Invalid conversation or source message ID."
			);
		}
		if (!in_array($method, ['MANUAL', 'TEMPLATE'], true)) {
			throw new \InvalidArgumentException(
				"Manual reply method must be MANUAL or TEMPLATE."
			);
		}
		if ($method === 'TEMPLATE'
			&& ($templateKey === null
				|| !in_array(
					$templateKey,
					SalesReplyTemplateCatalog::KEYS,
					true
				))) {
			throw new \InvalidArgumentException(
				"Unknown reply template."
			);
		}
		if ($language !== null && !in_array(
			$language,
			SalesReplyTemplateCatalog::LANGUAGES,
			true
		)) {
			throw new \InvalidArgumentException(
				"Unsupported reply language."
			);
		}
		[$subject, $body] = self::validateReplyContent(
			$subject,
			$body
		);
		if (!$this->repository->acquireAiDraftLock(
			$conversationId
		)) {
			throw new DraftGenerationLockConflictException(
				"Another draft operation is finishing "
				. "for this conversation; retry in a "
				. "few seconds."
			);
		}
		try {
			$context = $this->replyContext(
				$conversationId,
				$sourceInboundMessageId
			);
			if ($expectedRecipient !== null
				&& ((int)($expectedRecipient['contact_id']
						?? 0) !== (int)($context['contact']
						["sales_contact_id"] ?? 0)
					|| mb_strtolower(trim((string)(
						$expectedRecipient['email'] ?? ''
					))) !== $context['recipient_email'])) {
				throw new DraftGenerationDefinitiveException(
					"Reply recipient changed; reload and "
					. "retry."
				);
			}
			$existing = $this->repository
				->findBySourceInboundMessageId(
					$sourceInboundMessageId
				);
			if ($existing !== null
				&& (string)($existing["status"] ?? '')
					!== 'DISCARDED') {
				throw new DraftGenerationDefinitiveException(
					"An active reply draft already exists "
					. "for this inbound message."
				);
			}
			$now = date("Y-m-d H:i:s");
			$id = $this->repository->createAiDraft([
				"conversation_id" => $conversationId,
				"source_inbound_message_id" =>
					$sourceInboundMessageId,
				"direction" => "OUTBOUND",
				"sender_type" => "USER",
				"subject" => $subject,
				"message" => $body,
				"status" => "PENDING_APPROVAL",
				"ai_generated" => false,
				"ai_model" => null,
				"reply_generation_method" => $method,
				"reply_template_key" => $method === 'TEMPLATE'
					? $templateKey : null,
				"reply_language" => $language,
				"reply_recipient_contact_id" => (int)(
					$context['contact']
						["sales_contact_id"] ?? 0
				),
				"reply_recipient_email" =>
					$context['recipient_email'],
				"approved" => false,
				"updated_at" => $now,
			]);
			return [
				"sales_message_id" => $id,
				"conversation_id" => $conversationId,
				"sales_lead_id" => (int)(
					$context['lead']["sales_lead_id"] ?? 0
				),
				"source_inbound_message_id" =>
					$sourceInboundMessageId,
				"recipient_email" =>
					$context['recipient_email'],
				"status" => "PENDING_APPROVAL",
				"reply_generation_method" => $method,
				"reply_template_key" => $method === 'TEMPLATE'
					? $templateKey : null,
				"reply_language" => $language,
				"created" => true,
				"created_at" => $now,
			];
		} finally {
			$this->repository->releaseAiDraftLock(
				$conversationId
			);
		}
	}

	/**
	 * Create a reply draft from a deterministic template.
	 * Variables are derived server-side from the exact
	 * conversation contact/company; operators may edit the
	 * resulting draft afterwards.
	 */
	public function createTemplateReplyDraft(
		int $conversationId,
		int $sourceInboundMessageId,
		string $templateKey,
		string $language,
		?string $capabilityKey = null,
		?string $subjectOverride = null,
		?string $bodyOverride = null
	): array {
		// Read-only context for template variables;
		// createManualReplyDraft() revalidates exact
		// identity under the short creation lock and
		// rejects if the recipient changed meanwhile.
		$context = $this->replyContext(
			$conversationId,
			$sourceInboundMessageId
		);
		$contact = $context['contact'];
		$contactName = trim(
			(string)($contact["first_name"] ?? '')
			. ' '
			. (string)($contact["last_name"] ?? '')
		);
		$rendered = SalesReplyTemplateCatalog::render(
			$templateKey,
			$language,
			[
				'contact_name' => $contactName,
				'company_name' => (string)(
					$context['company']["name"]
					?? $context['company']["company_name"]
					?? ''
				),
			],
			$capabilityKey
				?? 'real_time_movements'
		);
		return $this->createManualReplyDraft(
			$conversationId,
			$sourceInboundMessageId,
			$subjectOverride ?? $rendered['subject'],
			$bodyOverride ?? $rendered['body'],
			'TEMPLATE',
			$templateKey,
			$language,
			[
				'contact_id' => (int)($context['contact']
					["sales_contact_id"] ?? 0),
				'email' => $context['recipient_email'],
			]
		);
	}

	public function generateAiDraft(
		int $conversationId,
		?int $sourceInboundMessageId = null
	): array {
		if ($conversationId <= 0) {
			throw new \InvalidArgumentException(
				"Invalid conversation ID."
			);
		}

		if (
			$sourceInboundMessageId !== null &&
			$sourceInboundMessageId <= 0
		) {
			throw new \InvalidArgumentException(
				"Invalid source inbound message ID."
			);
		}

		// No draft lock is held during the AI provider
		// call: manual/template creation stays available
		// while AI is slow or unavailable. Persistence
		// below is fenced under a short lock instead.
		$draftCreated = false;
		{

			$conversation =
				$this->conversationRepository
					->findById(
						$conversationId
					);

			if ($conversation === null) {
				throw new DraftGenerationDefinitiveException(
					"Sales conversation not found."
				);
			}


			$salesLeadId =
				(int)(
					$conversation["sales_lead_id"]
						?? 0
				);

			if ($salesLeadId <= 0) {
				throw new DraftGenerationDefinitiveException(
					"Sales lead not found for conversation."
				);
			}


			$lead =
				$this->leadRepository
					->findById(
						$salesLeadId
					);

			if ($lead === null) {
				throw new DraftGenerationDefinitiveException(
					"Sales lead not found."
				);
			}


			$salesCompanyId =
				(int)(
					$lead["sales_company_id"]
						?? 0
				);

			if ($salesCompanyId <= 0) {
				throw new DraftGenerationDefinitiveException(
					"Sales company not found for lead."
				);
			}


			$this->companyRepository ??=
				new SalesCompanyRepository();

			$company =
				$this->companyRepository
					->findById(
						$salesCompanyId
					);

			if ($company === null) {
				throw new DraftGenerationDefinitiveException(
					"Sales company not found."
				);
			}


			$salesContactId =
				(int)(
					$conversation["sales_contact_id"]
						?? 0
				);

			if ($salesContactId <= 0) {
				throw new DraftGenerationDefinitiveException(
					"Sales contact not found for conversation."
				);
			}


			$this->contactRepository ??=
				new SalesContactRepository();

			$contact =
				$this->contactRepository
					->findById(
						$salesContactId
					);

			if ($contact === null) {
				throw new DraftGenerationDefinitiveException(
					"Sales contact not found."
				);
			}


			if (
				(int)($contact["sales_company_id"] ?? 0)
				!== $salesCompanyId
			) {
				throw new DraftGenerationDefinitiveException(
					"Sales contact does not belong to sales company."
				);
			}


			$messageResult =
				$this->repository
					->findByConversationId(
						$conversationId
					);

			if (
				empty($messageResult["success"]) ||
				empty($messageResult["data"])
			) {
				throw new DraftGenerationDefinitiveException(
					"Sales conversation has no messages."
				);
			}


			$messages =
				array_values(
					$messageResult["data"]
				);

			if ($sourceInboundMessageId === null) {
				$latestMessage =
					end(
						$messages
					);

				if (!is_array($latestMessage)) {
					throw new \Exception(
						"AI draft can only be generated after an inbound message."
					);
				}

				$latestDirection = (string)(
					$latestMessage["direction"] ?? ''
				);

				if ($latestDirection === "INBOUND") {
					$sourceInboundMessageId = (int)(
						$latestMessage["sales_message_id"] ?? 0
					);
				} elseif (
					$latestDirection === "OUTBOUND" &&
					(int)(
						$latestMessage["source_inbound_message_id"]
							?? 0
					) > 0
				) {
					// Legacy mode without explicit source: the
					// latest message is already a draft (or sent
					// reply) for an earlier inbound message.
					// Resolve that origin so the existing draft
					// is returned idempotently below instead of
					// failing or duplicating.
					$sourceInboundMessageId = (int)
						$latestMessage["source_inbound_message_id"];
				} else {
					throw new \Exception(
						"AI draft can only be generated after an inbound message."
					);
				}

				if ($sourceInboundMessageId <= 0) {
					throw new \RuntimeException(
						"Invalid source inbound message ID."
					);
				}
			}

			// Resolve the exact source message inside this
			// conversation and limit the context to messages up
			// to and including it, so a reply to an older inbound
			// message never incorporates later messages.
			$sourceIndex = null;

			foreach ($messages as $index => $message) {
				if (
					(int)($message["sales_message_id"] ?? 0)
					=== $sourceInboundMessageId
				) {
					$sourceIndex = $index;
					break;
				}
			}

			if ($sourceIndex === null) {
				throw new DraftGenerationDefinitiveException(
					"Source inbound message not found in conversation."
				);
			}

			$sourceMessage = $messages[$sourceIndex];

			if (
				(string)($sourceMessage["direction"] ?? '')
					!== "INBOUND" ||
				(string)($sourceMessage["status"] ?? '')
					!== "RECEIVED"
			) {
				throw new DraftGenerationDefinitiveException(
					"Source message must be an inbound message with RECEIVED status."
				);
			}

			$messages = array_slice(
				$messages,
				0,
				$sourceIndex + 1
			);

			// Fail-closed reply eligibility
			// (classification, suppression, holds, exact
			// recipient) before returning an existing
			// draft or invoking AI. An existing active
			// manual/template draft is never overwritten.
			$replyContext = $this->replyContext(
				$conversationId,
				$sourceInboundMessageId,
				false,
				$sourceMessage,
				[
					'conversation' => $conversation,
					'lead' => $lead,
					'company' => $company,
					'contact' => $contact,
				]
			);

			$existingDraft = $this->repository
				->findBySourceInboundMessageId(
					$sourceInboundMessageId
				);

			if ($existingDraft !== null
				&& (string)($existingDraft["status"] ?? '')
					!== 'DISCARDED') {
				// Idempotent: an active draft for this source
				// message already exists (for example, a retry
				// after generation succeeded but a later
				// operation failed). Return it instead of
				// creating a duplicate.
				$draftCreated = true;

				return [
					"sales_message_id" =>
						(int)(
							$existingDraft["sales_message_id"]
								?? 0
						),

					"conversation_id" =>
						$conversationId,

					"sales_lead_id" =>
						$salesLeadId,

					"source_inbound_message_id" =>
						$sourceInboundMessageId,

					"status" =>
						(string)(
							$existingDraft["status"]
								?? "PENDING_APPROVAL"
						),

					"ai_model" =>
						$existingDraft["ai_model"]
							?? null,

					"created" =>
						false,

					"created_at" =>
						$existingDraft["created_at"]
							?? null
				];
			}

			$fenceMaxDraftId = $this->repository
				->maxDraftIdForSource(
					$sourceInboundMessageId
				);
			$newerInboundBefore = $this->repository
				->hasNewerInbound(
					$conversationId,
					$sourceInboundMessageId
				);

			$contactName =
				trim(
					(string)(
						$contact["first_name"]
							?? ''
					) .
					" " .
					(string)(
						$contact["last_name"]
							?? ''
					)
				);


			$messageContext = $this->buildDraftMessageContext(
				$messages,
				$sourceMessage ?? null
			);

			if (empty($messageContext)) {
				throw new \Exception(
					"Sales conversation has no usable message history."
				);
			}


			$context = $this->buildDraftContext(
				$company,
				$contactName,
				$contact,
				$lead,
				$conversation,
				$messageContext
			);


			$this->aiSalesAgentClient ??=
				new AiSalesAgentClient();


			$generatedReply =
				$this->aiSalesAgentClient
					->generateReply(
						$context
					);


			$this->assertCompleteGeneratedMessage(
				(string)($generatedReply["message"] ?? '')
			);
			// Short fenced finalization: revalidate exact
			// identity/classification/restrictions, never
			// overwrite a manual draft that won the race,
			// and never recreate a draft the operator
			// created and discarded during the AI call.
			if (!$this->repository->acquireAiDraftLock(
				$conversationId
			)) {
				throw new DraftGenerationLockConflictException(
					"Another draft operation is finishing "
					. "for this conversation; retry in a "
					. "few seconds."
				);
			}
			try {
				$raced = $this->repository
					->findBySourceInboundMessageId(
						$sourceInboundMessageId
					);
				if ($raced !== null
					&& (string)($raced["status"] ?? '')
						!== 'DISCARDED') {
					$draftCreated = true;
					return [
						"sales_message_id" => (int)(
							$raced["sales_message_id"] ?? 0
						),
						"conversation_id" => $conversationId,
						"sales_lead_id" => $salesLeadId,
						"source_inbound_message_id" =>
							$sourceInboundMessageId,
						"status" => (string)(
							$raced["status"]
								?? "PENDING_APPROVAL"
						),
						"ai_model" =>
							$raced["ai_model"] ?? null,
						"created" => false,
						"created_at" =>
							$raced["created_at"] ?? null,
					];
				}
				if ($raced !== null
					&& (int)($raced["sales_message_id"]
						?? 0) > $fenceMaxDraftId) {
					throw new DraftGenerationDefinitiveException(
						"draft_discarded"
					);
				}
				$finalContext = $this->replyContext(
					$conversationId,
					$sourceInboundMessageId,
					false,
					$sourceMessage
				);
				if ((int)($finalContext['contact']
						["sales_contact_id"] ?? 0)
						!== $salesContactId
					|| $finalContext['recipient_email']
						!== $replyContext['recipient_email']) {
					throw new DraftGenerationDefinitiveException(
						"Reply recipient changed during "
						. "generation."
					);
				}
				if (!$newerInboundBefore
					&& $this->repository->hasNewerInbound(
						$conversationId,
						$sourceInboundMessageId
					)) {
					throw new DraftGenerationDefinitiveException(
						"STALE_DRAFT: newer inbound "
						. "message exists."
					);
				}
				$now = date("Y-m-d H:i:s");
				try {
					$salesMessageId = $this->repository
						->createAiDraft([
							"conversation_id" =>
								$conversationId,
							"source_inbound_message_id" =>
								$sourceInboundMessageId,
							"direction" => "OUTBOUND",
							"sender_type" => "AI",
							"subject" =>
								$generatedReply["subject"]
									?? null,
							"message" =>
								$generatedReply["message"],
							"status" => "PENDING_APPROVAL",
							"ai_generated" => true,
							"ai_model" =>
								$generatedReply["model"]
									?? null,
							"reply_generation_method" => "AI",
							"reply_recipient_contact_id" =>
								$salesContactId,
							"reply_recipient_email" =>
								$replyContext[
									'recipient_email'],
							"approved" => false,
							"updated_at" => $now,
						]);
				} catch (\Throwable $insertError) {
					// Unique active-draft index backstop:
					// a concurrent creator won; return
					// its draft instead of erroring.
					$winner = $this->repository
						->findBySourceInboundMessageId(
							$sourceInboundMessageId
						);
					if ($winner === null
						|| (string)($winner["status"]
							?? '') === 'DISCARDED') {
						throw $insertError;
					}
					$draftCreated = true;
					return [
						"sales_message_id" => (int)(
							$winner["sales_message_id"]
								?? 0
						),
						"conversation_id" =>
							$conversationId,
						"sales_lead_id" => $salesLeadId,
						"source_inbound_message_id" =>
							$sourceInboundMessageId,
						"status" => (string)(
							$winner["status"]
								?? "PENDING_APPROVAL"
						),
						"ai_model" =>
							$winner["ai_model"] ?? null,
						"created" => false,
						"created_at" =>
							$winner["created_at"] ?? null,
					];
				}
				$draftCreated = true;
				return [
					"sales_message_id" => $salesMessageId,
					"conversation_id" => $conversationId,
					"sales_lead_id" => $salesLeadId,
					"source_inbound_message_id" =>
						$sourceInboundMessageId,
					"status" => "PENDING_APPROVAL",
					"ai_model" =>
						$generatedReply["model"] ?? null,
					"created" => true,
					"created_at" => $now,
				];
			} finally {
				try {
					$this->repository->releaseAiDraftLock(
						$conversationId
					);
				} catch (\Throwable $releaseError) {
					if ($draftCreated) {
						error_log(
							'[AI Sales] Could not release '
							. 'AI draft lock for conversation '
							. $conversationId
						);
					} else {
						throw $releaseError;
					}
				}
			}
		}
	}


	private function isDatabaseTrue(
		mixed $value
	): bool {
		return
			$value === true ||
			$value === "t" ||
			$value === 1 ||
			$value === "1";
	}


    /**
     * Manual resolution of a SEND_UNCERTAIN message
     * after checking the provider mailbox. Uncertain
     * sends are never retried automatically.
     */
    public function resolveUncertainSend(
        int $salesMessageId,
        bool $wasSent,
        ?string $providerMessageId = null,
        ?int $resolvedByUserId = null,
        ?string $evidence = null
    ): bool {
        if ($salesMessageId <= 0) {
            throw new \InvalidArgumentException(
                "Invalid sales message ID."
            );
        }

        if (
            $resolvedByUserId === null ||
            $resolvedByUserId <= 0 ||
            trim((string)$evidence) === ''
        ) {
            throw new \InvalidArgumentException(
                "Manual resolution requires an " .
                "identified administrator and " .
                "operational evidence."
            );
        }

        if (
            !($this->adminAuthorizer)(
                $resolvedByUserId
            )
        ) {
            throw new \RuntimeException(
                "Manual resolution requires an " .
                "authorized administrator."
            );
        }

        global $sql;

        // Never join, commit or roll back a transaction
        // owned by the caller: resolution must run in
        // its own transaction on an idle connection.
        if (
            $sql &&
            pg_transaction_status($sql) !==
                PGSQL_TRANSACTION_IDLE
        ) {
            throw new \RuntimeException(
                "Manual resolution requires an idle " .
                "database connection; a foreign " .
                "transaction is active."
            );
        }

        $existingMessage = $this->repository
            ->findById($salesMessageId);
        $conversationId = (int)(
            $existingMessage["conversation_id"] ?? 0
        );

        // An active send worker holds this lock; a
        // premature resolution cannot preempt it.
        if (
            !$this->repository->tryAcquireSendLock(
                $salesMessageId
            )
        ) {
            throw new \RuntimeException(
                "Send is still in progress; manual " .
                "resolution is not allowed yet."
            );
        }

        try {
            if ($sql && !pg_query($sql, "BEGIN")) {
                throw new \RuntimeException(
                    "Could not begin resolution."
                );
            }

            try {
                $resolved = $this->repository
                    ->resolveUncertainSend(
                        $salesMessageId,
                        $wasSent,
                        SalesEmailSender
                            ::normalizeMessageId(
                                $providerMessageId
                            ),
                        $resolvedByUserId,
                        trim((string)$evidence)
                    );

                if ($resolved && $wasSent) {
                    $message = $this->repository
                        ->findById($salesMessageId);

                    if ($message !== null) {
                        // Unknown send date: use the
                        // attempt start only as ordering
                        // reference, never as sent_at.
                        $sentAt = $message["sent_at"]
                            ?? $message["smtp_accepted_at"]
                            ?? $message[
                                "send_attempt_started_at"
                            ]
                            ?? null;
                        $conversationId = (int)(
                            $message["conversation_id"]
                            ?? 0
                        );

                        if ($sentAt !== null) {
                            $this->conversationRepository
                                ->markWaitingReplyIfNotNewer(
                                    $conversationId,
                                    (string)$sentAt
                                );
                        }

                        $conversation = $this
                            ->conversationRepository
                            ->findById($conversationId);

                        $leadId = (int)(
                            $conversation[
                                "sales_lead_id"
                            ] ?? 0
                        );

                        if ($leadId > 0 && $sentAt !== null) {
                            $this->leadRepository
                                ->updateAfterContactIfNotAdvanced(
                                    $leadId,
                                    (string)$sentAt,
                                    "CONTACTED",
                                    "Wait for reply"
                                );
                        }

                        // Confirmed-sent resolution only
                        // schedules with real delivery
                        // evidence (sent_at +
                        // smtp_accepted_at); an unknown
                        // send time schedules nothing.
                        if ($sql) {
                            (new SalesFollowUpService())
                                ->scheduleAfterSend(
                                    $salesMessageId
                                );
                        }

                        $this->repository
                            ->clearPostSendPending(
                                $salesMessageId
                            );
                    }
                }

                if ($sql && !pg_query($sql, "COMMIT")) {
                    throw new \RuntimeException(
                        "Could not commit resolution."
                    );
                }
            } catch (\Throwable $e) {
                if ($sql) {
                    pg_query($sql, "ROLLBACK");
                }
                throw $e;
            }

            // Resolution (and its audit fields) is
            // committed; only now announce it. A
            // notification failure never reopens the
            // resolution or triggers a resend.
            if ($resolved) {
                $this->notifier
                    ->notifyOperationalStatus(
                        $conversationId,
                        'send',
                        $wasSent ? 'SENT' : 'APPROVED',
                        $salesMessageId
                    );
            }

            return $resolved;
        } finally {
            $this->repository->releaseSendLock(
                $salesMessageId
            );
        }
    }

    /**
     * Reconcile conversation/lead updates pending
     * after a confirmed send. Never calls SMTP.
     */
    public function reconcilePostSendPending(
        int $limit = 50
    ): int {
        $pending = $this->repository
            ->findPostSendPending($limit);
        $reconciled = 0;

        foreach ($pending as $row) {
            $messageId = (int)$row["sales_message_id"];
            $conversationId = (int)(
                $row["conversation_id"] ?? 0
            );
            $sentAt = $row["sent_at"]
                ?? $row["smtp_accepted_at"]
                ?? $row["send_attempt_started_at"]
                ?? null;

            global $sql;

            if ($sql && !pg_query($sql, "BEGIN")) {
                throw new \RuntimeException(
                    "Could not begin reconciliation."
                );
            }

            try {
                if ($sentAt !== null) {
                    $this->conversationRepository
                        ->markWaitingReplyIfNotNewer(
                            $conversationId,
                            (string)$sentAt
                        );
                }

                $conversation = $this
                    ->conversationRepository
                    ->findById($conversationId);
                $leadId = (int)(
                    $conversation["sales_lead_id"] ?? 0
                );

                if ($leadId > 0 && $sentAt !== null) {
                    $this->leadRepository
                        ->updateAfterContactIfNotAdvanced(
                            $leadId,
                            (string)$sentAt,
                            "CONTACTED",
                            "Wait for reply"
                        );
                }

                if ($sql) {
                    (new SalesFollowUpService())
                        ->scheduleAfterSend($messageId);
                }

                $this->repository
                    ->clearPostSendPending($messageId);

                if ($sql && !pg_query($sql, "COMMIT")) {
                    throw new \RuntimeException(
                        "Could not commit reconciliation."
                    );
                }

                $this->notifier
                    ->notifyOperationalStatus(
                        $conversationId,
                        'send',
                        'SENT',
                        $messageId
                    );

                $reconciled++;
            } catch (\Throwable $e) {
                if ($sql) {
                    pg_query($sql, "ROLLBACK");
                }
                throw $e;
            }
        }

        return $reconciled;
    }


	private function outreachContext(array $message): array
	{
		$conversation = $this->conversationRepository
			->findById((int)($message['conversation_id'] ?? 0));
		if ($conversation === null) {
			throw new \RuntimeException(
				'OUTREACH_STALE: conversation_missing'
			);
		}
		$lead = $this->leadRepository->findById(
			(int)($conversation['sales_lead_id'] ?? 0)
		);
		if ($lead === null) {
			throw new \RuntimeException(
				'OUTREACH_STALE: lead_missing'
			);
		}
		$this->companyRepository ??=
			new SalesCompanyRepository();
		$this->contactRepository ??=
			new SalesContactRepository();
		$company = $this->companyRepository->findById(
			(int)($lead['sales_company_id'] ?? 0)
		);
		$contactId = (int)(
			$message['outreach_recipient_contact_id']
			?? $conversation['sales_contact_id']
			?? $lead['primary_contact_id'] ?? 0
		);
		$contact = $contactId > 0
			? $this->contactRepository->findById($contactId)
			: null;
		if ($company === null || $contact === null) {
			throw new \RuntimeException(
				'OUTREACH_STALE: recipient_missing'
			);
		}
		if (strtoupper((string)(
			$conversation['channel'] ?? 'EMAIL'
		)) !== 'EMAIL') {
			throw new \RuntimeException(
				'OUTREACH_STALE: channel_changed'
			);
		}
		// Exact identity relations across the whole cycle:
		// recipient belongs to the lead company, the
		// conversation contact (when recorded) is the
		// recipient, and recorded outreach scope matches.
		// The lead primary contact is never substituted for
		// the recipient here.
		$conversationContactId = (int)(
			$conversation['sales_contact_id'] ?? 0
		);
		$outreachCompanyId = (int)(
			$message['outreach_company_id'] ?? 0
		);
		if ((int)($contact['sales_company_id'] ?? 0)
				!== (int)($company['sales_company_id'] ?? 0)
			|| ($conversationContactId > 0
				&& $conversationContactId !== $contactId)
			|| ($outreachCompanyId > 0
				&& $outreachCompanyId
					!== (int)($company['sales_company_id'] ?? 0))) {
			throw new \RuntimeException(
				'OUTREACH_STALE: identity_mismatch'
			);
		}
		return [$conversation, $lead, $company, $contact];
	}

	/**
	 * Fail-closed currentness for approve/send, with the
	 * three dimensions kept separate: recipient blocked
	 * reasons, material staleness and communication
	 * confirmation. A draft without confirmation is valid
	 * and never stale for that reason alone.
	 *
	 * Approval ($forApproval) requires an explicit
	 * auditable operator confirmation supplied in this
	 * action for the exact recipient; it is bound to the
	 * current material snapshot (whose material must be
	 * unchanged, so confirmation can never hide a genuine
	 * material change) and persisted atomically with the
	 * approval hash by the repository. A confirmation
	 * stored by an older generation flow never approves.
	 *
	 * Sending ignores any confirmation passed by the
	 * caller: the stored confirmation bound at approval
	 * must still be valid for the exact recipient, the
	 * approved subject/body hash must match exactly, the
	 * material snapshot must be current and the recipient
	 * must currently be eligible with a verified
	 * suppression lookup.
	 *
	 * @return array{snapshot:array,approval_hash:?string,company:array,contact:array}
	 */
	private function assertOutreachCurrent(
		array $message,
		?array $operatorConfirmation = null,
		bool $forApproval = false
	): array {
		if (!$this->isOutreachLike($message)) {
			return [
				'snapshot' => [],
				'approval_hash' => null,
				'company' => [],
				'contact' => [],
			];
		}
		if ($this->isFollowUp($message)) {
			// Sequence eligibility (anchor evidence,
			// interval, no reply/hold/suppression/
			// cancellation, exact identity) fail-closed
			// before approval and before sending. The
			// repository repeats it under the locks.
			global $sql;
			if (!$sql) {
				throw new \RuntimeException(
					'FOLLOW_UP_INELIGIBLE: '
					. 'eligibility_unverifiable'
				);
			}
			$reasons = (new SalesFollowUpService())
				->draftIneligibilityReasons(
					(int)$message['sales_message_id']
				);
			if ($reasons !== []) {
				throw new \RuntimeException(
					'FOLLOW_UP_INELIGIBLE: '
					. implode(',', $reasons)
				);
			}
		}
		[, , $company, $contact] =
			$this->outreachContext($message);
		$snapshot = $message['outreach_snapshot'] ?? null;
		if (is_string($snapshot)) {
			$decoded = json_decode($snapshot, true);
			$snapshot = is_array($decoded) ? $decoded : null;
		}
		$contentErrors = SalesOutreachPolicy::validateContent(
			(string)($message['subject'] ?? ''),
			(string)($message['message'] ?? '')
		);
		if ($contentErrors !== []) {
			throw new \RuntimeException(
				'OUTREACH_STALE: invalid_content:'
				. implode(',', $contentErrors)
			);
		}
		if (!is_array($snapshot)
			|| empty($snapshot['material'])) {
			// Legacy content was never grounded against a
			// complete snapshot. Confirmation alone must
			// never bind it: explicit regeneration is
			// required, otherwise it remains blocked.
			throw new \RuntimeException(
				'OUTREACH_STALE: legacy_regeneration_required'
			);
		}
		$language = (string)($snapshot['language']
			?? $message['outreach_language'] ?? 'en');
		$context = SalesOutreachPolicy::context(
			$company, $contact, $language
		);
		$assertions = $message['outreach_assertions'] ?? [];
		if (is_string($assertions)) {
			$d = json_decode($assertions, true);
			$assertions = is_array($d) ? $d : [];
		}
		if ($this->isFollowUp($message)) {
			// Follow-up grounding is bound to the exact
			// persisted anchor, never the generic INITIAL
			// shape: fabricated previous-email date/
			// subject or a wrong final-step closing
			// fails here and again at the repository
			// approval/claim gates.
			$anchorId = (int)(
				$message['follow_up_anchor_message_id']
				?? 0
			);
			$anchor = $anchorId > 0
				? $this->repository->findById($anchorId)
				: null;
			if ($anchor === null) {
				throw new \RuntimeException(
					'FOLLOW_UP_INELIGIBLE: anchor_not_sent'
				);
			}
			$grounding = SalesFollowUpPolicy::validateDraft(
				[
					'subject' => $message['subject'] ?? '',
					'message' => $message['message'] ?? '',
					'assertions' => $assertions,
				],
				$context,
				$anchor,
				(int)($message['follow_up_step'] ?? 0)
			);
		} else {
			$grounding = SalesOutreachPolicy::validateDraft(
				[
					'subject' => $message['subject'] ?? '',
					'message' => $message['message'] ?? '',
					'assertions' => $assertions,
				],
				$context
			);
		}
		if (!$grounding['valid']) {
			throw new \RuntimeException(
				'OUTREACH_STALE: grounding_invalid:'
				. implode(',', $grounding['errors'])
			);
		}
		// Suppression lookup failure throws here, fail
		// closed, before any approval/send transition.
		$review = SalesOutreachPolicy::reviewState(
			$snapshot,
			$company,
			$contact,
			$this->suppressedEmails(),
			(string)($message['status'] ?? '')
		);
		if ($review['blocked_reasons'] !== []) {
			throw new \RuntimeException(
				'OUTREACH_BLOCKED: '
				. implode(',', $review['blocked_reasons'])
			);
		}
		if ($review['stale_reasons'] !== []) {
			throw new \RuntimeException(
				'OUTREACH_STALE: '
				. implode(',', $review['stale_reasons'])
			);
		}
		if ($forApproval) {
			if (!SalesOutreachPolicy::confirmationValid(
				$operatorConfirmation,
				$company,
				$contact
			)) {
				throw new \RuntimeException(
					'OUTREACH_CONFIRMATION_REQUIRED: '
					. 'operator_confirmation_required'
				);
			}
			$boundSnapshot = SalesOutreachPolicy::snapshot(
				$company,
				$contact,
				$language,
				$snapshot['model'] ?? null,
				$operatorConfirmation,
				is_array($snapshot['generation'] ?? null)
					? $snapshot['generation']
					: null
			);
			// The confirmation binds to the exact material
			// context the draft was generated from; the
			// stale check above already proved it current,
			// and the material hash (confirmation excluded)
			// must be identical.
			if (!hash_equals(
				SalesOutreachPolicy::snapshotHash($snapshot),
				$boundSnapshot['hash']
			)) {
				throw new \RuntimeException(
					'OUTREACH_STALE: material_context_changed'
				);
			}
			if ($this->isFollowUp($message)) {
				// Preserve the exact sequence binding in
				// the approved snapshot: a fresh material
				// snapshot must never drop step/anchor/
				// job identity (approval hash covers it).
				if (!is_array($snapshot['follow_up'] ?? null)) {
					throw new \RuntimeException(
						'FOLLOW_UP_INELIGIBLE: '
						. 'follow_up_job_inconsistent'
					);
				}
				$boundSnapshot['follow_up'] =
					$snapshot['follow_up'];
			}
			return [
				'snapshot' => $boundSnapshot,
				'approval_hash' =>
					SalesOutreachPolicy::approvalHash(
						$message,
						$boundSnapshot
					),
				'company' => $company,
				'contact' => $contact,
			];
		}
		if (!$review['confirmation_valid']) {
			throw new \RuntimeException(
				'OUTREACH_CONFIRMATION_REQUIRED: '
				. 'operator_confirmation_required'
			);
		}
		$approvalHash = SalesOutreachPolicy::approvalHash(
			$message,
			$snapshot
		);
		if (($message['status'] ?? '') === 'APPROVED') {
			$stored = (string)(
				$message['outreach_approved_hash'] ?? ''
			);
			if ($stored === ''
				|| !hash_equals($stored, $approvalHash)) {
				throw new \RuntimeException(
					'OUTREACH_STALE: approval_binding_mismatch'
				);
			}
		}
		return [
			'snapshot' => $snapshot,
			'approval_hash' => $approvalHash,
			'company' => $company,
			'contact' => $contact,
		];
	}

	/**
	 * Async regeneration worker entry. Manual edits are
	 * preserved until fenced persistence succeeds; a late
	 * worker cannot overwrite edits/approval/newer draft.
	 */
	public function regenerateInitialOutreach(
		int $salesMessageId,
		string $expectedUpdatedAt,
		?array $suppressedEmails = null,
		?array $operatorConfirmation = null,
		?array $fence = null
	): bool {
		$draft = $this->repository->findById($salesMessageId);
		if ($draft === null
			|| ($draft['outreach_kind'] ?? null) !== 'INITIAL'
			|| !in_array($draft['status'] ?? '', [
				'PENDING_APPROVAL', 'APPROVED', 'DRAFT',
			], true)
			|| (string)($draft['updated_at'] ?? '')
				!== $expectedUpdatedAt) {
			return false;
		}
		[$conversation, $lead, $company, $contact] =
			$this->outreachContext($draft);
		if ($fence !== null
			&& ((int)($fence['company_id'] ?? 0)
				!== (int)$company['sales_company_id']
			|| (int)($fence['conversation_id'] ?? 0)
				!== (int)$conversation['conversation_id']
			|| (int)($fence['contact_id'] ?? 0)
				!== (int)$contact['sales_contact_id']
			|| (int)($fence['target_message_id'] ?? 0)
				!== $salesMessageId)) {
			throw new DraftGenerationDefinitiveException(
				'OUTREACH_IDENTITY_MISMATCH'
			);
		}
		$snapshot = $draft['outreach_snapshot'] ?? null;
		if (is_string($snapshot)) {
			$decoded = json_decode($snapshot, true);
			$snapshot = is_array($decoded) ? $decoded : [];
		}
		// Regeneration is internal draft preparation: no
		// communication confirmation is required, carried
		// over or fabricated ($operatorConfirmation and any
		// confirmation stored on the previous draft are
		// dropped; the regenerated draft needs a fresh
		// explicit confirmation at approval). Recipient
		// restrictions still fail closed.
		$confirmation = null;
		$eligibility =
			SalesOutreachPolicy::generationEligibility(
				$company,
				$contact,
				$suppressedEmails
					?? $this->suppressedEmails()
			);
		if (!$eligibility['eligible']) {
			throw new DraftGenerationDefinitiveException(
				'OUTREACH_INELIGIBLE: '
				. implode(',', $eligibility['reasons'])
			);
		}
		$language = (string)(
			$draft['outreach_language'] ?? 'en'
		);
		$context = SalesOutreachPolicy::context(
			$company, $contact, $language
		);
		[$generated, $generation] =
			$this->generateOutreachWithFallback($context);
		$validation = SalesOutreachPolicy::validateDraft(
			$generated, $context
		);
		$newSnapshot = SalesOutreachPolicy::snapshot(
			$company, $contact, $language,
			$generated['model'] ?? null,
			$confirmation,
			$generation
		);
		if ($fence !== null) {
			return $this->repository
				->replaceOutreachDraftFenced(
					$salesMessageId,
					(string)($generated['subject'] ?? ''),
					(string)$generated['message'],
					$expectedUpdatedAt,
					$newSnapshot,
					$validation['claim_refs'],
					$generated['model'] ?? null,
					$validation['assertions'],
					(int)($fence['job_id'] ?? 0),
					(string)($fence['claim_token'] ?? '')
				);
		}
		return $this->repository->replaceOutreachDraft(
			$salesMessageId,
			(string)($generated['subject'] ?? ''),
			(string)$generated['message'],
			$expectedUpdatedAt,
			$newSnapshot,
			$validation['claim_refs'],
			$generated['model'] ?? null,
			$validation['assertions']
		);
	}

    public function approveMessage(
		int $salesMessageId,
		int $approvedByUserId,
		string $expectedUpdatedAt,
		?array $operatorConfirmation = null
	): void {
		if ($salesMessageId <= 0) {
			throw new \InvalidArgumentException(
				"Invalid sales message ID."
			);
		}

		if ($approvedByUserId <= 0) {
			throw new \InvalidArgumentException(
				"Invalid approving user ID."
			);
		}

		$message =
			$this->repository->findById(
				$salesMessageId
			);

		if ($message === null) {
			throw new \Exception(
				"Sales message not found."
			);
		}

		$status =
			(string)($message["status"] ?? '');

		if ($status !== "PENDING_APPROVAL") {
			throw new \Exception(
				"Only messages pending approval can be approved."
			);
		}

		$direction =
			(string)($message["direction"] ?? '');

		if ($direction !== "OUTBOUND") {
			throw new \Exception(
				"Only outbound messages can be approved."
			);
		}

		if ((int)($message["source_inbound_message_id"]
				?? 0) > 0) {
			$this->assertReplyDraftCurrent($message);
		}
		$outreach = $this->assertOutreachCurrent(
			$message,
			$operatorConfirmation,
			true
		);
		$this->repository->approve(
			$salesMessageId,
			$approvedByUserId,
			$expectedUpdatedAt,
			$outreach['approval_hash'],
			$outreach['snapshot'] !== [] ? $outreach['snapshot'] : null
		);
	}
	public function regenerateDraft(
		int $salesMessageId,
		string $expectedUpdatedAt,
		bool $overwriteOperatorContent = false
	): bool {
		$draft = $this->repository->findById(
			$salesMessageId
		);
		if (
			$draft === null ||
			!in_array(
				$draft["status"] ?? '',
				["PENDING_APPROVAL", "APPROVED", "DRAFT"],
				true
			) ||
			(string)($draft["updated_at"] ?? '') !==
				$expectedUpdatedAt
		) {
			return false;
		}
		$sourceId = (int)(
			$draft["source_inbound_message_id"] ?? 0
		);
		$conversationId =
			(int)$draft["conversation_id"];
		$source = $sourceId > 0
			? $this->repository->findById($sourceId)
			: null;
		if (
			$source === null ||
			(int)$source["conversation_id"] !==
				$conversationId ||
			$source["direction"] !== "INBOUND" ||
			$source["status"] !== "RECEIVED"
		) {
			return false;
		}
		// Operator-authored content is never silently
		// overwritten: explicit confirmation is required
		// to replace a manual/template (or manually edited)
		// draft with AI output.
		$method = (string)(
			$draft["reply_generation_method"] ?? ''
		);
		if (!$overwriteOperatorContent
			&& in_array($method, ['MANUAL', 'TEMPLATE'], true)) {
			throw new DraftGenerationDefinitiveException(
				"Operator-authored draft requires explicit "
				. "confirmation before AI regeneration."
			);
		}
		// Exact identity/classification/staleness gate
		// before any AI invocation. No draft lock is
		// held during the provider call, so manual
		// creation/edit/discard stay available; the
		// optimistic-concurrency replace below makes
		// any concurrent operator action win.
		$context = $this->assertReplyDraftCurrent($draft, false);
		$messages = array_values(array_filter(
			$this->getMessagesByConversation(
				$conversationId
			),
			fn ($m) =>
				$m["sales_message_id"] <= $sourceId
		));
		$this->aiSalesAgentClient ??=
			new AiSalesAgentClient();
		$contact = $context['contact'];
		$contactName = trim(
			($contact["first_name"] ?? '') . ' ' .
			($contact["last_name"] ?? '')
		);
		$generated = $this->aiSalesAgentClient
			->generateReply($this->buildDraftContext(
				$context['company'],
				$contactName,
				$contact,
				$context['lead'],
				$context['conversation'],
				$this->buildDraftMessageContext(
				$messages,
				$source
			)));
		$this->assertCompleteGeneratedMessage(
			(string)($generated["message"] ?? '')
		);
		// Revalidate after the provider call: recipient,
		// classification, restrictions and staleness may
		// have changed while AI was running. AI failure
		// above preserves the existing draft untouched.
		$fresh = $this->repository->findById(
			$salesMessageId
		);
		if ($fresh === null
			|| (string)($fresh["updated_at"] ?? '')
				!== $expectedUpdatedAt
			|| !in_array($fresh["status"] ?? '', [
				"PENDING_APPROVAL", "APPROVED", "DRAFT",
			], true)) {
			return false;
		}
		$this->assertReplyDraftCurrent($fresh, false);
		return $this->repository->replaceReplyDraft(
			$salesMessageId,
			isset($generated["subject"])
				? (string)$generated["subject"] : null,
			(string)$generated["message"],
			$expectedUpdatedAt,
			isset($generated["model"])
				? (string)$generated["model"] : null
		);
	}

	private function assertCompleteGeneratedMessage(string $message): void
	{
		$trimmed = trim($message);
		// E7-030: a clearly truncated generation
		// (e.g. "Hola Anna, much ...") must never
		// replace a usable draft. Legitimate short
		// replies are allowed; only empty content
		// and trailing ellipsis truncation reject.
		// Provider finish_reason/status is the primary
		// completeness signal; this is only a fallback.
		// Legitimate trailing ellipsis after a complete
		// clause (e.g. "Quedo atento...") is allowed;
		// the observed fragment pattern "Hola Anna, much ..."
		// (spaced ellipsis, no sentence terminator) rejects.
		$spacedEllipsisFragment = (bool)preg_match(
			'/^[^.!?]*,\s*\S+\s+(\.\.\.|\x{2026})$/u',
			$trimmed
		);
		if ($trimmed === '' || $spacedEllipsisFragment) {
			throw new \Exception(
				'AI generated an incomplete draft.'
			);
		}
	}

	private function buildDraftContext(
		array $company,
		string $contactName,
		array $contact,
		array $lead,
		array $conversation,
		array $messageContext
	): array {
	return [
		"product" => [
			"name" =>
				"AllStockControl",

			"verified_facts" => [
				"AllStockControl helps companies manage inventory and stock operations from one system."
			]
		],

		"company" => [
			"name" =>
				(string)(
					$company["company_name"]
						?? ''
				),

			"industry" =>
				$company["industry"]
					?? null,

			"country" =>
				$company["country"]
					?? null,

			"city" =>
				$company["city"]
					?? null
		],

		"contact" => [
			"name" =>
				$contactName,

			"job_title" =>
				$contact["job_title"]
					?? null
		],

		"lead" => [
			"stage" =>
				(string)(
					$lead["stage"]
						?? ''
				),

			"market" =>
				$lead["market"]
					?? null,

			"country" =>
				$lead["country"]
					?? null
		],

		"conversation" => [
			"channel" =>
				(string)(
					$conversation["channel"]
						?? ''
				),

			"subject" =>
				$conversation["subject"]
					?? null
		],

		"messages" =>
			$messageContext
	];
	}
	private function buildDraftMessageContext(
		array $messages,
		?array $sourceMessage
	): array {
	$messageContext = [];

	foreach ($messages as $message) {
		$direction =
			(string)(
				$message["direction"]
					?? ''
			);

		$status =
			(string)(
				$message["status"]
					?? ''
			);


		if (
			$direction === "OUTBOUND" &&
			!in_array(
				$status,
				[
					"SENT",
					"DELIVERED"
				],
				true
			)
		) {
			continue;
		}

		if ($direction === "OUTBOUND") {
			// A draft created before the source message
			// but sent after it was not part of the
			// conversation when the source arrived.
			// Compare the effective send time, not the
			// creation time.
			$sentAt = $message["sent_at"] ?? $message["smtp_accepted_at"] ?? $message["send_resolved_at"] ?? null; // ordering reference only, never fabricated sent_at
			$sourceCreatedAt =
				$sourceMessage["created_at"] ?? null;

			// Manually resolved SENT (sent_at NULL) uses
			// smtp_accepted_at/send_resolved_at only as
			// ordering reference; legacy SENT without any
			// reference keeps historical inclusion.
			if (
				$sentAt !== null &&
				$sourceCreatedAt !== null &&
				strtotime((string)$sentAt) >
					strtotime((string)$sourceCreatedAt)
			) {
				continue;
			}
		}


		if (
			$direction === "INBOUND" &&
			$status !== "RECEIVED"
		) {
			continue;
		}


		$messageContext[] = [
			"direction" =>
				$direction,

			"sender_type" =>
				(string)(
					$message["sender_type"]
						?? ''
				),

			"subject" =>
				$message["subject"]
					?? null,

			"message" =>
				(string)(
					$message["message"]
						?? ''
				)
		];
	}


		return $messageContext;
	}
}
