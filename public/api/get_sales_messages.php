<?php
use App\AiSales\SalesMessageRepository;
use App\AiSales\SalesConversationRepository;
use App\AiSales\SalesLeadRepository;
use App\AiSales\SalesMessageService;
use App\AiSales\SalesAiDraftJobRepository;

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

	foreach ($messages as &$m) {
		$m["can_regenerate"] =
			!empty($m["source_inbound_message_id"])
			|| ($m["outreach_kind"] ?? null) === "INITIAL";
		$m["can_send"] = empty($m["possibly_stale"]);
		// Snapshot is internal; expose only review refs.
		unset($m["outreach_snapshot"], $m["outreach_snapshot_hash"]);
		if (isset($m["outreach_claim_refs"])
			&& is_string($m["outreach_claim_refs"])) {
			$m["outreach_claim_refs"] = json_decode(
				$m["outreach_claim_refs"], true
			) ?: [];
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
	$response["message"] = $e->getMessage();
}

echo json_encode($response);
exit;