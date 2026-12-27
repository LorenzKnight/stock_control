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

	public function __construct(
		SalesMessageRepository $repository,
		SalesConversationRepository $conversationRepository,
		SalesLeadRepository $leadRepository,
		?SalesCompanyRepository $companyRepository = null,
		?SalesContactRepository $contactRepository = null,
		?AiSalesAgentClient $aiSalesAgentClient = null,
		?SalesEmailSender $emailSender = null,
		?callable $adminAuthorizer = null,
		?SalesOperationalNotifier $notifier = null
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
		string $expectedUpdatedAt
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

		$this->assertOutreachCurrent($message);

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
					$references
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
		?string $references = null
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


	public function generateFirstOutreach(
		int $conversationId,
		?int $timeout = null,
		?string $operatorLanguage = null,
		array $suppressedEmails = []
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


		$salesContactId =
			(int)(
				$conversation["sales_contact_id"]
					??
				$lead["primary_contact_id"]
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


		$eligibility = SalesOutreachPolicy::eligibility(
			$company, $contact, $suppressedEmails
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
		$this->aiSalesAgentClient ??=
			new AiSalesAgentClient();
		$generatedOutreach = $timeout === null
			? $this->aiSalesAgentClient
				->generateFirstOutreach($context)
			: $this->aiSalesAgentClient
				->generateFirstOutreach($context, $timeout);
		$validation = SalesOutreachPolicy::validateDraft(
			$generatedOutreach, $context
		);
		if (!$validation['valid']) {
			throw new DraftGenerationDefinitiveException(
				'OUTREACH_INVALID_DRAFT: '
				. implode(',', $validation['errors'])
			);
		}
		$snapshot = SalesOutreachPolicy::snapshot(
			$company, $contact, $language,
			$generatedOutreach['model'] ?? null
		);

		$now =
			date(
				"Y-m-d H:i:s"
			);


		$salesMessageId =
			$this->repository
				->createAiDraft([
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

				"updated_at" =>
						$now
				]);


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

		if (!$this->repository->acquireAiDraftLock($conversationId)) {
			throw new DraftGenerationLockConflictException(
				"AI draft generation is already running for this conversation."
			);
		}

		$draftCreated = false;

		try {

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
						??
					$lead["primary_contact_id"]
						??
					0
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

			$existingDraft = $this->repository
				->findBySourceInboundMessageId(
					$sourceInboundMessageId
				);

			if ($existingDraft !== null) {
				// Idempotent: a draft for this exact source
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
			$now =
				date(
					"Y-m-d H:i:s"
				);


			$salesMessageId =
				$this->repository
					->createAiDraft([
						"conversation_id" =>
							$conversationId,

						"source_inbound_message_id" =>
							$sourceInboundMessageId,

						"direction" =>
							"OUTBOUND",

						"sender_type" =>
							"AI",

						"subject" =>
							$generatedReply["subject"]
								?? null,

						"message" =>
							$generatedReply["message"],

						"status" =>
							"PENDING_APPROVAL",

						"ai_generated" =>
							true,

						"ai_model" =>
							$generatedReply["model"]
								?? null,

						"approved" =>
							false,

						"updated_at" =>
							$now
					]);


			$draftCreated = true;

			return [
				"sales_message_id" =>
					$salesMessageId,

				"conversation_id" =>
					$conversationId,

				"sales_lead_id" =>
					$salesLeadId,

				"source_inbound_message_id" =>
					$sourceInboundMessageId,

				"status" =>
					"PENDING_APPROVAL",

				"ai_model" =>
					$generatedReply["model"]
						?? null,

				"created" =>
					true,

				"created_at" =>
					$now
			];

		} finally {
			try {
				$this->repository->releaseAiDraftLock(
					$conversationId
				);
			} catch (\Throwable $releaseError) {
				error_log(
					'[AI Sales] Could not release AI draft lock'
					. ' for conversation ' . $conversationId
					. ': ' . $releaseError->getMessage()
				);

				// A release failure must not mask the original
				// exception. It is only surfaced when generation
				// itself succeeded.
				if ($draftCreated) {
					throw $releaseError;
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


	private function assertOutreachCurrent(array $message): void
	{
		if (($message['outreach_kind'] ?? null) !== 'INITIAL') {
			return;
		}
		$snapshot = $message['outreach_snapshot'] ?? null;
		if (is_string($snapshot)) {
			$decoded = json_decode($snapshot, true);
			$snapshot = is_array($decoded) ? $decoded : null;
		}
		if (!is_array($snapshot)) {
			throw new \RuntimeException(
				'OUTREACH_STALE: missing_snapshot'
			);
		}
		$conversation = $this->conversationRepository
			->findById((int)$message['conversation_id']);
		$lead = $conversation === null ? null
			: $this->leadRepository->findById(
				(int)($conversation['sales_lead_id'] ?? 0));
		$this->companyRepository ??=
			new SalesCompanyRepository();
		$this->contactRepository ??=
			new SalesContactRepository();
		$company = $lead === null ? null
			: $this->companyRepository->findById(
				(int)($lead['sales_company_id'] ?? 0));
		$contact = $this->contactRepository->findById(
			(int)($message['outreach_recipient_contact_id']
				?? $conversation['sales_contact_id'] ?? 0));
		if ($company === null || $contact === null) {
			throw new \RuntimeException(
				'OUTREACH_STALE: recipient_missing'
			);
		}
		try {
			$suppressed = (new SalesOutreachJobRepository())
				->suppressedEmails();
		} catch (\Throwable $e) {
			$suppressed = [];
		}
		$reasons = SalesOutreachPolicy::staleReasons(
			$snapshot, $company, $contact, $suppressed
		);
		if ($reasons !== []) {
			throw new \RuntimeException(
				'OUTREACH_STALE: ' . implode(',', $reasons)
			);
		}
	}

	/** Explicit regeneration of an initial outreach draft.
	 * Manual edits are replaced only on this explicit action;
	 * approval is invalidated by replaceOutreachDraft. */
	public function regenerateInitialOutreach(
		int $salesMessageId,
		string $expectedUpdatedAt,
		array $suppressedEmails = []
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
		$conversationId = (int)$draft['conversation_id'];
		$conversation = $this->conversationRepository
			->findById($conversationId);
		$lead = $conversation === null ? null
			: $this->leadRepository->findById(
				(int)($conversation['sales_lead_id'] ?? 0));
		$this->companyRepository ??=
			new SalesCompanyRepository();
		$this->contactRepository ??=
			new SalesContactRepository();
		$company = $lead === null ? null
			: $this->companyRepository->findById(
				(int)($lead['sales_company_id'] ?? 0));
		$contact = $this->contactRepository->findById(
			(int)($draft['outreach_recipient_contact_id']
				?? $conversation['sales_contact_id'] ?? 0));
		if ($company === null || $contact === null) {
			return false;
		}
		$eligibility = SalesOutreachPolicy::eligibility(
			$company, $contact, $suppressedEmails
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
		$this->aiSalesAgentClient ??=
			new AiSalesAgentClient();
		$generated = $this->aiSalesAgentClient
			->generateFirstOutreach($context);
		$validation = SalesOutreachPolicy::validateDraft(
			$generated, $context
		);
		if (!$validation['valid']) {
			throw new DraftGenerationDefinitiveException(
				'OUTREACH_INVALID_DRAFT: '
				. implode(',', $validation['errors'])
			);
		}
		$snapshot = SalesOutreachPolicy::snapshot(
			$company, $contact, $language,
			$generated['model'] ?? null
		);
		return $this->repository->replaceOutreachDraft(
			$salesMessageId,
			(string)($generated['subject'] ?? ''),
			(string)$generated['message'],
			$expectedUpdatedAt,
			$snapshot,
			$validation['claim_refs'],
			$generated['model'] ?? null
		);
	}

    public function approveMessage(
		int $salesMessageId,
		int $approvedByUserId,
		string $expectedUpdatedAt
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

		$this->assertOutreachCurrent($message);
		$this->repository->approve(
			$salesMessageId,
			$approvedByUserId,
			$expectedUpdatedAt
		);
	}
	public function regenerateDraft(
		int $salesMessageId,
		string $expectedUpdatedAt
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
		if (!$this->repository->acquireAiDraftLock(
			$conversationId
		)) {
			throw new DraftGenerationLockConflictException(
				"AI draft generation is already running."
			);
		}
		try {
			$messages = array_values(array_filter(
				$this->getMessagesByConversation(
					$conversationId
				),
				fn ($m) =>
					$m["sales_message_id"] <= $sourceId
			));
			$this->aiSalesAgentClient ??=
				new AiSalesAgentClient();
			$conversation = $this->conversationRepository
				->findById($conversationId) ?? [];
			$lead = $this->leadRepository->findById(
				(int)($conversation["sales_lead_id"] ?? 0)
			) ?? [];
			$this->companyRepository ??=
				new SalesCompanyRepository();
			$company = $this->companyRepository->findById(
				(int)($lead["sales_company_id"] ?? 0)
			) ?? [];
			$this->contactRepository ??=
				new SalesContactRepository();
			$contact = $this->contactRepository->findById(
				(int)($conversation["sales_contact_id"]
					?? $lead["primary_contact_id"] ?? 0)
			) ?? [];
			$contactName = trim(
				($contact["first_name"] ?? '') . ' ' .
				($contact["last_name"] ?? '')
			);
			$generated = $this->aiSalesAgentClient
				->generateReply($this->buildDraftContext(
					$company,
					$contactName,
					$contact,
					$lead,
					$conversation,
					$this->buildDraftMessageContext(
					$messages,
					$source
				)));
			$this->assertCompleteGeneratedMessage(
				(string)($generated["message"] ?? '')
			);
			return $this->repository->editDraft(
				$salesMessageId,
				(string)$generated["message"],
				$expectedUpdatedAt
			);
		} finally {
			$this->repository->releaseAiDraftLock(
				$conversationId
			);
		}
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
