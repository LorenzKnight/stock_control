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
		$isInitialLike =
			($m["outreach_kind"] ?? null) === "INITIAL"
			|| (empty($m["outreach_kind"])
				&& empty($m["source_inbound_message_id"])
				&& ($m["direction"] ?? "") === "OUTBOUND");
		$m["can_regenerate"] =
			!empty($m["source_inbound_message_id"])
			|| ($m["outreach_kind"] ?? null) === "INITIAL";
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
				$stale = is_array($snapshot)
					&& !empty($snapshot["material"])
					? SalesOutreachPolicy::staleReasons(
						$snapshot, $company, $contact,
						$suppressed
					)
					: ["missing_snapshot"];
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
					"stale_reasons" => $stale,
					"eligible" => $stale === [],
				];
				if ($stale !== []) {
					$m["possibly_stale"] = true;
					$m["can_send"] = false;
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
		"failed_jobs" => (new SalesAiDraftJobRepository())->listFailedByConversation($conversationId),
		"operational_jobs" => (new SalesAiDraftJobRepository())->listOperationalByConversation($conversationId),
		"translations" => [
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
			"generating_text" => tr("ai_sales_generating_text", "AI is working on your message")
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