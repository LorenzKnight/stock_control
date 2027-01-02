<?php
use App\AiSales\SalesMessageRepository;
use App\AiSales\SalesConversationRepository;
use App\AiSales\SalesLeadRepository;
use App\AiSales\SalesMessageService;
use App\AiSales\SalesAiDraftJobRepository;
use App\AiSales\SalesCompanyRepository;
use App\AiSales\SalesContactRepository;
use App\AiSales\SalesOutreachJobRepository;
use App\AiSales\SalesOutreachPolicy;
use App\AiSales\SalesReplyTemplateCatalog;
use App\AiSales\SalesFollowUpService;

require_once('../logic/stock_be.php');
require_once('../logic/mini_language_switcher.php');

header("Content-Type: application/json");

$response = [
	"success" => false,
	"message" => "No sales messages found.",
	"data" => []
];

try {
	$authUser = requireAuth();
	$userId = (int)($authUser["user_id"] ?? 0);
	if ($userId <= 0 || (!check_user_permission($userId, "root_access") && !check_user_permission($userId, "system_admin"))) {
		throw new Exception("Permission denied.");
	}
	$conversationId = (int)(
		$_GET["conversation_id"] ?? 0
	);

	$messageRepository =
		new SalesMessageRepository();

	$conversationRepository =
		new SalesConversationRepository();

	$leadRepository =
		new SalesLeadRepository();

	$service =
		new SalesMessageService(
			$messageRepository,
			$conversationRepository,
			$leadRepository
		);

	$messages =
		$service->getMessagesByConversation(
			$conversationId
		);

	$conversation = $conversationRepository
		->findById($conversationId);
	$lead = $conversation !== null
		? $leadRepository->findById(
			(int)($conversation["sales_lead_id"] ?? 0)
		) : null;
	$company = $lead !== null
		? (new SalesCompanyRepository())->findById(
			(int)($lead["sales_company_id"] ?? 0)
		) : null;
	try {
		$suppressed = (new SalesOutreachJobRepository())
			->suppressedEmails();
	} catch (Throwable $e) {
		$suppressed = null; // fail closed in review state
	}
	foreach ($messages as &$m) {
		$isFollowUp =
			($m["outreach_kind"] ?? null) === "FOLLOW_UP";
		$isInitialLike =
			($m["outreach_kind"] ?? null) === "INITIAL"
			|| $isFollowUp
			|| (empty($m["outreach_kind"])
				&& empty($m["source_inbound_message_id"])
				&& ($m["direction"] ?? "") === "OUTBOUND");
		$m["can_regenerate"] =
			!empty($m["source_inbound_message_id"])
			|| ($m["outreach_kind"] ?? null) === "INITIAL";
		if ($isFollowUp) {
			$m["follow_up"] = [
				"step" => isset($m["follow_up_step"])
					? (int)$m["follow_up_step"] : null,
				"anchor_message_id" =>
					isset($m["follow_up_anchor_message_id"])
						? (int)$m["follow_up_anchor_message_id"]
						: null,
				"recipient_email" =>
					$m["follow_up_recipient_email"] ?? null,
				"terminal_reason" =>
					$m["follow_up_terminal_reason"] ?? null,
			];
		}
		$m["can_send"] = empty($m["possibly_stale"]);
		$snapshot = $m["outreach_snapshot"] ?? null;
		if (is_string($snapshot)) {
			$decoded = json_decode($snapshot, true);
			$snapshot = is_array($decoded) ? $decoded : null;
		}
		if ($isInitialLike && $company !== null) {
			$contactId = (int)(
				$m["outreach_recipient_contact_id"]
				?? $conversation["sales_contact_id"]
				?? $lead["primary_contact_id"] ?? 0
			);
			$contact = $contactId > 0
				? (new SalesContactRepository())
					->findById($contactId) : null;
			if ($contact !== null) {
				$identity = SalesOutreachPolicy::contactIdentity(
					$contact
				);
				// Separated dimensions: generation
				// eligibility / blocked reasons, material
				// staleness and communication confirmation.
				// A draft without confirmation is valid and
				// is not stale for that reason alone.
				$review = is_array($snapshot)
					&& !empty($snapshot["material"])
					? SalesOutreachPolicy::reviewState(
						$snapshot, $company, $contact,
						$suppressed,
						(string)($m["status"] ?? "")
					)
					: [
						"state" => "stale",
						"generation_eligible" => false,
						"generation_reasons" => [],
						"blocked_reasons" => [],
						"stale_reasons" =>
							["missing_snapshot"],
						"confirmation_valid" => false,
						"confirmation_required" => true,
						"pending_approval" =>
							($m["status"] ?? "")
								=== "PENDING_APPROVAL",
						"approved" =>
							($m["status"] ?? "") === "APPROVED",
						"eligible_for_approval" => false,
						"eligible_for_send" => false,
					];
				$stale = $review["stale_reasons"];
				$material = $snapshot["material"] ?? [];
				$m["outreach_review"] = [
					"recipient_name" => $identity["name"],
					"recipient_email" =>
						$snapshot["recipient_email"]
						?? $contact["email"] ?? null,
					"recipient_contact_id" => $contactId,
					"company_id" => (int)($snapshot["company_id"] ?? $contact["sales_company_id"] ?? 0),
					"channel" => $snapshot["channel"] ?? "EMAIL",
					"language" =>
						$m["outreach_language"]
						?? $snapshot["language"] ?? null,
					"commercial_angle" =>
						$material["commercial_angle"] ?? null,
					"evidence" =>
						$material["evidence"]["confirmed"] ?? [],
					"limitations" =>
						$material["evidence"]["limitations"] ?? [],
					"preliminary" =>
						!empty($snapshot["preliminary"]),
					"product_refs" => array_map(
						static fn ($k) => "product:" . $k,
						array_keys(
							$material["capabilities"] ?? []
						)
					),
					"state" => $review["state"],
					"generation_eligible" =>
						$review["generation_eligible"],
					"generation_reasons" =>
						$review["generation_reasons"],
					"blocked_reasons" =>
						$review["blocked_reasons"],
					"stale_reasons" => $stale,
					"confirmation_valid" =>
						$review["confirmation_valid"],
					"confirmation_required" =>
						$review["confirmation_required"],
					"pending_approval" =>
						$review["pending_approval"],
					"approved" => $review["approved"],
					"eligible_for_approval" =>
						$review["eligible_for_approval"],
					"eligible_for_send" =>
						$review["eligible_for_send"],
					"eligible" =>
						$review["eligible_for_approval"]
						|| $review["eligible_for_send"],
					// Sanitized generation diagnostics for the
					// operator: method, actual model, failure
					// category and correlation id when the
					// deterministic fallback covered an agent
					// failure, plus personalization class.
					// Never prompts or provider responses.
					"generation" => [
						"method" => $snapshot["generation"]["method"]
							?? (((string)($m["ai_model"] ?? "")) === "template-fallback-v2"
								? "template_fallback" : "ai"),
						"model" => $snapshot["generation"]["model"]
							?? $snapshot["model"]
							?? $m["ai_model"] ?? null,
						"failure_category" =>
							$snapshot["generation"]["failure_category"] ?? null,
						"correlation_id" =>
							$snapshot["generation"]["correlation_id"] ?? null,
						"personalization" =>
							$snapshot["generation"]["personalization"]
							?? $material["commercial_angle"]["classification"]
							?? null,
						"evidence_refs_used" =>
							$snapshot["generation"]["evidence_refs_used"]
							?? (is_array($m["outreach_claim_refs"] ?? null)
								? $m["outreach_claim_refs"] : []),
					],
				];
				// Only genuine material staleness marks the
				// draft possibly stale; missing confirmation
				// and blocked recipients are separate states.
				if ($stale !== []) {
					$m["possibly_stale"] = true;
				}
				$m["can_send"] = empty($m["possibly_stale"])
					&& $review["eligible_for_send"];
				if ($isFollowUp) {
					// Sequence eligibility is part of the
					// review state the operator sees; the
					// backend gates revalidate regardless.
					try {
						$fuReasons =
							(new SalesFollowUpService())
								->draftIneligibilityReasons(
									(int)$m["sales_message_id"]
								);
					} catch (Throwable $e) {
						$fuReasons =
							["eligibility_unverifiable"];
					}
					$m["outreach_review"]["follow_up"] =
						$m["follow_up"] ?? null;
					$m["outreach_review"]
						["follow_up_blocked_reasons"] =
						$fuReasons;
					if ($fuReasons !== []) {
						$m["outreach_review"]
							["eligible_for_approval"] = false;
						$m["outreach_review"]
							["eligible_for_send"] = false;
						$m["outreach_review"]["eligible"] =
							false;
						$m["can_send"] = false;
					}
				}
			}
		}
		// Snapshot/approval hash are internal; expose only
		// the bounded review data above.
		unset(
			$m["outreach_snapshot"],
			$m["outreach_snapshot_hash"],
			$m["outreach_approved_hash"]
		);
		foreach (["outreach_claim_refs", "outreach_assertions"]
			as $jsonKey) {
			if (isset($m[$jsonKey])
				&& is_string($m[$jsonKey])) {
				$m[$jsonKey] = json_decode(
					$m[$jsonKey], true
				) ?: [];
			}
		}
	}
	unset($m);
	$response = [
		"success" => true,
		"message" => empty($messages)
			? "No sales messages found."
			: "Sales messages loaded.",
		"data" => $messages,
		"follow_up" => (function () use ($conversationId) {
			try {
				return (new SalesFollowUpService())
					->stateForConversation($conversationId);
			} catch (Throwable $e) {
				return [
					"jobs" => [],
					"can_schedule" => false,
					"next_step" => null,
					"anchor_message_id" => null,
					"schedule_blocked_reasons" =>
						["eligibility_unverifiable"],
					"policy" => null,
				];
			}
		})(),
		"failed_jobs" => (new SalesAiDraftJobRepository())->listFailedByConversation($conversationId),
		"operational_jobs" => (new SalesAiDraftJobRepository())->listOperationalByConversation($conversationId),
		"reply_templates" => [
			"es" => SalesReplyTemplateCatalog::list("es"),
			"en" => SalesReplyTemplateCatalog::list("en"),
			"sv" => SalesReplyTemplateCatalog::list("sv"),
		],
		"translations" => [
			"write_manual_reply" => tr("ai_sales_write_manual_reply", "Write manual reply"),
		"use_template" => tr("ai_sales_use_template", "Use reply template"),
		"generate_ai" => tr("ai_sales_generate_ai", "Generate with AI"),
		"reply_subject" => tr("ai_sales_reply_subject", "Subject"),
		"reply_body" => tr("ai_sales_reply_body", "Message"),
		"reply_method" => tr("ai_sales_reply_method", "Generation method"),
		"method_manual" => tr("ai_sales_method_manual", "Manual"),
		"method_template" => tr("ai_sales_method_template", "Template"),
		"method_ai" => tr("ai_sales_method_ai", "AI"),
		"reply_language" => tr("ai_sales_reply_language", "Reply language"),
		"create_draft" => tr("ai_sales_create_draft", "Create draft"),
		"approve" => tr("ai_sales_approve", "Approve"), "edit" => tr("ai_sales_edit", "Edit"),
			"regenerate" => tr("ai_sales_regenerate", "Regenerate"), "discard" => tr("ai_sales_discard", "Discard"),
			"save" => tr("ai_sales_save", "Save"), "send" => tr("ai_sales_send", "Send"),
			"stale_warning" => tr("ai_sales_stale_warning", "Stale draft"),
			"legacy_no_source" => tr("ai_sales_legacy_no_source", "No source message"),
			"discard_confirm" => tr("ai_sales_discard_confirm", "Discard?"),
			"regenerate_confirm" => tr("ai_sales_regenerate_confirm", "Regenerate?"),
			"confirm_title" => tr("ai_sales_confirm_title", "Confirm"),
			"confirm" => tr("confirm", "Confirm"),
			"evidence_required" => tr("ai_sales_evidence_required", "Evidence required"),
			"message_id_label" => tr("ai_sales_message_id", "Message-ID"),
			"attempted_at" => tr("ai_sales_send_attempted_at", "Send attempted"),
			"error_label" => tr("ai_sales_error", "Error"),
			"previous_error" => tr("ai_sales_previous_error", "Previous error"),
			"resolve" => tr("ai_sales_resolve", "Resolve"),
			"loading" => tr("ai_sales_loading", "Working"),
			"action_failed" => tr("ai_sales_action_failed", "Action failed"),
			"edit_conflict" => tr("ai_sales_edit_conflict", "Edit conflict"),
			"retry_invalid_discarded" => tr("ai_sales_retry_invalid_discarded", "Retry unavailable"),
			"approved_label" => tr("ai_sales_approved", "Approved"),
			"failed" => tr("ai_sales_failed", "FAILED"),
			"attempts" => tr("ai_sales_attempts", "Attempts"),
			"message" => tr("ai_sales_message", "Message"),
			"retry" => tr("ai_sales_retry", "Retry"),
			"retry_confirm" => tr("ai_sales_retry_confirm", "Retry?"),
			"connection_error" => tr("ai_sales_connection_error", "Connection error."),
			"invalid_response" => tr("ai_sales_invalid_response", "Invalid server response."),
			"uncertain" => tr("ai_sales_uncertain", "Uncertain send"),
			"confirm_sent" => tr("ai_sales_confirm_sent", "Confirm sent"),
			"confirm_not_sent" => tr("ai_sales_confirm_not_sent", "Confirm not sent"),
			"cancel" => tr("ai_sales_cancel", "Cancel"),
			"evidence" => tr("ai_sales_evidence", "Evidence (required)"),
			"operational" => tr("ai_sales_operational", "Operational status"),
			"job_pending" => tr("ai_sales_job_pending", "Generation pending"),
			"job_processing" => tr("ai_sales_job_processing", "Generating draft"),
			"job_completed" => tr("ai_sales_job_completed", "Draft generated"),
			"next_retry" => tr("ai_sales_next_retry", "Next automatic retry"),
			"started_at" => tr("ai_sales_started_at", "Started"),
			"sending" => tr("ai_sales_sending", "Sending"),
			"post_send_pending" => tr("ai_sales_post_send_pending", "Sent, finalizing"),
			"generating_title" => tr("ai_sales_generating_title", "Generating a new draft..."),
			"generating_text" => tr("ai_sales_generating_text", "AI is working on your message"),
			"outreach_recipient" => tr("ai_sales_outreach_recipient", "outreach_recipient"),
			"outreach_channel" => tr("ai_sales_outreach_channel", "outreach_channel"),
			"outreach_language" => tr("ai_sales_outreach_language", "outreach_language"),
			"outreach_angle" => tr("ai_sales_outreach_angle", "outreach_angle"),
			"outreach_evidence_refs" => tr("ai_sales_outreach_evidence_refs", "outreach_evidence_refs"),
			"outreach_product_refs" => tr("ai_sales_outreach_product_refs", "outreach_product_refs"),
			"outreach_stale_reasons" => tr("ai_sales_outreach_stale_reasons", "outreach_stale_reasons"),
			"outreach_register_opt_out" => tr("ai_sales_outreach_register_opt_out", "outreach_register_opt_out"),
			"outreach_confirm_eligibility" => tr("ai_sales_outreach_confirm_eligibility", "outreach_confirm_eligibility"),
			"outreach_approve_exact" => tr("ai_sales_outreach_approve_exact", "outreach_approve_exact"),
			"outreach_send_exact" => tr("ai_sales_outreach_send_exact", "outreach_send_exact"),
			"outreach_regen_queued" => tr("ai_sales_outreach_regen_queued", "outreach_regen_queued"),
			"outreach_opt_out_confirm" => tr("ai_sales_outreach_opt_out_confirm", "outreach_opt_out_confirm"),
			"outreach_opt_out_registered" => tr("ai_sales_outreach_opt_out_registered", "outreach_opt_out_registered"),
			"outreach_failed" => tr("ai_sales_outreach_failed", "outreach_failed"),
			"outreach_generation_eligible" => tr("ai_sales_outreach_generation_eligible", "outreach_generation_eligible"),
			"outreach_generation_blocked" => tr("ai_sales_outreach_generation_blocked", "outreach_generation_blocked"),
			"outreach_draft_note" => tr("ai_sales_outreach_draft_note", "outreach_draft_note"),
			"outreach_confirmation_required" => tr("ai_sales_outreach_confirmation_required", "outreach_confirmation_required"),
			"outreach_confirmation_confirmed" => tr("ai_sales_outreach_confirmation_confirmed", "outreach_confirmation_confirmed"),
			"outreach_pending_approval" => tr("ai_sales_outreach_pending_approval", "outreach_pending_approval"),
			"outreach_state_approved" => tr("ai_sales_outreach_state_approved", "outreach_state_approved"),
			"outreach_state_stale" => tr("ai_sales_outreach_state_stale", "outreach_state_stale"),
			"outreach_blocked_reasons" => tr("ai_sales_outreach_blocked_reasons", "outreach_blocked_reasons"),
			"outreach_reason_do_not_contact" => tr("ai_sales_outreach_reason_do_not_contact", "outreach_reason_do_not_contact"),
			"outreach_reason_rejected_contact" => tr("ai_sales_outreach_reason_rejected_contact", "outreach_reason_rejected_contact"),
			"outreach_reason_suppressed_opt_out" => tr("ai_sales_outreach_reason_suppressed_opt_out", "outreach_reason_suppressed_opt_out"),
			"outreach_reason_suppression_unverifiable" => tr("ai_sales_outreach_reason_suppression_unverifiable", "outreach_reason_suppression_unverifiable"),
			"outreach_reason_unverified_email_channel" => tr("ai_sales_outreach_reason_unverified_email_channel", "outreach_reason_unverified_email_channel"),
			"outreach_reason_missing_or_invalid_email" => tr("ai_sales_outreach_reason_missing_or_invalid_email", "outreach_reason_missing_or_invalid_email"),
			"outreach_reason_contact_company_mismatch" => tr("ai_sales_outreach_reason_contact_company_mismatch", "outreach_reason_contact_company_mismatch"),
			"outreach_reason_prior_outbound_exists" => tr("ai_sales_outreach_reason_prior_outbound_exists", "outreach_reason_prior_outbound_exists"),
			"outreach_reason_material_context_changed" => tr("ai_sales_outreach_reason_material_context_changed", "outreach_reason_material_context_changed"),
			"outreach_reason_missing_snapshot" => tr("ai_sales_outreach_reason_missing_snapshot", "outreach_reason_missing_snapshot"),
			"outreach_reason_qualification_not_completed" => tr("ai_sales_outreach_reason_qualification_not_completed", "outreach_reason_qualification_not_completed"),
			"outreach_reason_qualification_level_insufficient" => tr("ai_sales_outreach_reason_qualification_level_insufficient", "outreach_reason_qualification_level_insufficient"),
			"outreach_reason_contact_search_not_completed" => tr("ai_sales_outreach_reason_contact_search_not_completed", "outreach_reason_contact_search_not_completed"),
			"outreach_reason_qualification_reason_missing" => tr("ai_sales_outreach_reason_qualification_reason_missing", "outreach_reason_qualification_reason_missing"),
			"outreach_generation_method" => tr("ai_sales_outreach_generation_method", "outreach_generation_method"),
			"outreach_method_ai" => tr("ai_sales_outreach_method_ai", "outreach_method_ai"),
			"outreach_method_fallback" => tr("ai_sales_outreach_method_fallback", "outreach_method_fallback"),
			"outreach_model" => tr("ai_sales_outreach_model", "outreach_model"),
			"outreach_failure_category" => tr("ai_sales_outreach_failure_category", "outreach_failure_category"),
			"outreach_correlation_id" => tr("ai_sales_outreach_correlation_id", "outreach_correlation_id"),
			"outreach_personalization" => tr("ai_sales_outreach_personalization", "outreach_personalization"),
			"outreach_personalized" => tr("ai_sales_outreach_personalized", "outreach_personalized"),
			"outreach_generic_grounded" => tr("ai_sales_outreach_generic_grounded", "outreach_generic_grounded"),
			"outreach_exploratory" => tr("ai_sales_outreach_exploratory", "outreach_exploratory"),
			"outreach_assertions" => tr("ai_sales_outreach_assertions", "outreach_assertions"),
			"outreach_preliminary" => tr("ai_sales_outreach_preliminary", "outreach_preliminary"),
			"outreach_evidence_used" => tr("ai_sales_outreach_evidence_used", "outreach_evidence_used"),
			"outreach_approval_blocked" => tr("ai_sales_outreach_approval_blocked", "outreach_approval_blocked"),
			"outreach_kind_company_fact" => tr("ai_sales_outreach_kind_company_fact", "outreach_kind_company_fact"),
			"outreach_kind_product_capability" => tr("ai_sales_outreach_kind_product_capability", "outreach_kind_product_capability"),
			"outreach_kind_opportunity" => tr("ai_sales_outreach_kind_opportunity", "outreach_kind_opportunity"),
			"outreach_reason_qualification_score_invalid" => tr("ai_sales_outreach_reason_qualification_score_invalid", "outreach_reason_qualification_score_invalid"),
			"follow_up_title" => tr("ai_sales_follow_up_title", "follow_up_title"),
			"follow_up_schedule" => tr("ai_sales_follow_up_schedule", "follow_up_schedule"),
			"follow_up_cancel" => tr("ai_sales_follow_up_cancel", "follow_up_cancel"),
			"follow_up_cancel_confirm" => tr("ai_sales_follow_up_cancel_confirm", "follow_up_cancel_confirm"),
			"follow_up_step" => tr("ai_sales_follow_up_step", "follow_up_step"),
			"follow_up_due" => tr("ai_sales_follow_up_due", "follow_up_due"),
			"follow_up_state_scheduled" => tr("ai_sales_follow_up_state_scheduled", "follow_up_state_scheduled"),
			"follow_up_state_due" => tr("ai_sales_follow_up_state_due", "follow_up_state_due"),
			"follow_up_state_processing" => tr("ai_sales_follow_up_state_processing", "follow_up_state_processing"),
			"follow_up_state_draft_prepared" => tr("ai_sales_follow_up_state_draft_prepared", "follow_up_state_draft_prepared"),
			"follow_up_state_cancelled" => tr("ai_sales_follow_up_state_cancelled", "follow_up_state_cancelled"),
			"follow_up_state_failed" => tr("ai_sales_follow_up_state_failed", "follow_up_state_failed"),
			"follow_up_review_draft" => tr("ai_sales_follow_up_review_draft", "follow_up_review_draft"),
			"follow_up_reason" => tr("ai_sales_follow_up_reason", "follow_up_reason"),
			"follow_up_note" => tr("ai_sales_follow_up_note", "follow_up_note"),
			"follow_up_reason_commercial_reply_received" => tr("ai_sales_follow_up_reason_commercial_reply_received", "follow_up_reason_commercial_reply_received"),
			"follow_up_reason_inbound_pending_review" => tr("ai_sales_follow_up_reason_inbound_pending_review", "follow_up_reason_inbound_pending_review"),
			"follow_up_reason_opt_out_hold" => tr("ai_sales_follow_up_reason_opt_out_hold", "follow_up_reason_opt_out_hold"),
			"follow_up_reason_communication_hold" => tr("ai_sales_follow_up_reason_communication_hold", "follow_up_reason_communication_hold"),
			"follow_up_reason_hard_bounce_hold" => tr("ai_sales_follow_up_reason_hard_bounce_hold", "follow_up_reason_hard_bounce_hold"),
			"follow_up_reason_soft_bounce_hold" => tr("ai_sales_follow_up_reason_soft_bounce_hold", "follow_up_reason_soft_bounce_hold"),
			"follow_up_reason_suppressed_opt_out" => tr("ai_sales_follow_up_reason_suppressed_opt_out", "follow_up_reason_suppressed_opt_out"),
			"follow_up_reason_do_not_contact" => tr("ai_sales_follow_up_reason_do_not_contact", "follow_up_reason_do_not_contact"),
			"follow_up_reason_conversation_closed" => tr("ai_sales_follow_up_reason_conversation_closed", "follow_up_reason_conversation_closed"),
			"follow_up_reason_identity_changed" => tr("ai_sales_follow_up_reason_identity_changed", "follow_up_reason_identity_changed"),
			"follow_up_reason_lead_ineligible" => tr("ai_sales_follow_up_reason_lead_ineligible", "follow_up_reason_lead_ineligible"),
			"follow_up_reason_anchor_not_sent" => tr("ai_sales_follow_up_reason_anchor_not_sent", "follow_up_reason_anchor_not_sent"),
			"follow_up_reason_anchor_evidence_missing" => tr("ai_sales_follow_up_reason_anchor_evidence_missing", "follow_up_reason_anchor_evidence_missing"),
			"follow_up_reason_send_uncertain_unresolved" => tr("ai_sales_follow_up_reason_send_uncertain_unresolved", "follow_up_reason_send_uncertain_unresolved"),
			"follow_up_reason_active_draft_conflict" => tr("ai_sales_follow_up_reason_active_draft_conflict", "follow_up_reason_active_draft_conflict"),
			"follow_up_reason_active_job_conflict" => tr("ai_sales_follow_up_reason_active_job_conflict", "follow_up_reason_active_job_conflict"),
			"follow_up_reason_max_steps_reached" => tr("ai_sales_follow_up_reason_max_steps_reached", "follow_up_reason_max_steps_reached"),
			"follow_up_reason_interval_not_elapsed" => tr("ai_sales_follow_up_reason_interval_not_elapsed", "follow_up_reason_interval_not_elapsed"),
			"follow_up_reason_operator_cancelled" => tr("ai_sales_follow_up_reason_operator_cancelled", "follow_up_reason_operator_cancelled"),
			"follow_up_reason_recipient_ineligible" => tr("ai_sales_follow_up_reason_recipient_ineligible", "follow_up_reason_recipient_ineligible"),
			"follow_up_reason_eligibility_unverifiable" => tr("ai_sales_follow_up_reason_eligibility_unverifiable", "follow_up_reason_eligibility_unverifiable"),
			"follow_up_reason_draft_discarded" => tr("ai_sales_follow_up_reason_draft_discarded", "follow_up_reason_draft_discarded"),
			"follow_up_reason_follow_up_job_missing" => tr("ai_sales_follow_up_reason_follow_up_job_missing", "follow_up_reason_follow_up_job_missing"),
			"follow_up_reason_follow_up_job_inconsistent" => tr("ai_sales_follow_up_reason_follow_up_job_inconsistent", "follow_up_reason_follow_up_job_inconsistent"),
			"follow_up_reason_recipient_mismatch" => tr("ai_sales_follow_up_reason_recipient_mismatch", "follow_up_reason_recipient_mismatch"),
			"follow_up_reason_draft_not_prepared" => tr("ai_sales_follow_up_reason_draft_not_prepared", "follow_up_reason_draft_not_prepared"),
			"follow_up_reason_follow_up_reference_mismatch" => tr("ai_sales_follow_up_reason_follow_up_reference_mismatch", "follow_up_reason_follow_up_reference_mismatch"),
			"follow_up_reason_already_sent" => tr("ai_sales_follow_up_reason_already_sent", "follow_up_reason_already_sent"),
		]
	];

} catch (Throwable $e) {
	error_log("[AI Sales] get messages failed: "
		. (new ReflectionClass($e))->getShortName());
	$response["message"] =
		$e->getMessage() === "Permission denied."
			? "Permission denied."
			: "Could not load sales messages.";
}

echo json_encode($response);
exit;