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

	$response = [
		"success" => true,
		"message" => empty($messages)
			? "No sales messages found."
			: "Sales messages loaded.",
		"data" => $messages,
		"failed_jobs" => (new SalesAiDraftJobRepository())->listFailedByConversation($conversationId),
		"operational_jobs" => (new SalesAiDraftJobRepository())->listOperationalByConversation($conversationId),
		"translations" => [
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
			"post_send_pending" => tr("ai_sales_post_send_pending", "Sent, finalizing")
		]
	];

} catch (Throwable $e) {
	$response["message"] = $e->getMessage();
}

echo json_encode($response);
exit;