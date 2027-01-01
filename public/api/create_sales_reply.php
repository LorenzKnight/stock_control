<?php

use App\AiSales\SalesCompanyRepository;
use App\AiSales\SalesContactRepository;
use App\AiSales\SalesConversationRepository;
use App\AiSales\SalesLeadRepository;
use App\AiSales\SalesMessageRepository;
use App\AiSales\SalesMessageService;
use App\AiSales\SalesReplyTemplateCatalog;

require_once('../inc/cors.php');
require_once('../logic/stock_be.php');

header("Content-Type: application/json");

$response = [
	"success" => false,
	"message" => "Invalid request."
];

try {
	if ($_SERVER["REQUEST_METHOD"] !== "POST") {
		throw new Exception("Method not allowed.");
	}
	$authUser = requireAuth();
	$userId = (int)($authUser["user_id"] ?? 0);
	if ($userId <= 0
		|| (!check_user_permission($userId, "root_access")
			&& !check_user_permission(
				$userId,
				"system_admin"
			))) {
		throw new Exception("Permission denied.");
	}

	$action = (string)($_POST["action"] ?? "manual");
	if ($action === "templates") {
		$language = (string)($_POST["language"] ?? "es");
		$response = [
			"success" => true,
			"message" => "Reply templates loaded.",
			"data" => SalesReplyTemplateCatalog::list(
				$language
			),
		];
		echo json_encode($response);
		exit;
	}

	$conversationId = (int)(
		$_POST["conversation_id"] ?? 0
	);
	$sourceId = (int)(
		$_POST["source_inbound_message_id"] ?? 0
	);
	if ($conversationId <= 0 || $sourceId <= 0) {
		throw new InvalidArgumentException(
			"Invalid conversation or source message ID."
		);
	}

	$service = new SalesMessageService(
		new SalesMessageRepository(),
		new SalesConversationRepository(),
		new SalesLeadRepository(),
		new SalesCompanyRepository(),
		new SalesContactRepository()
		// No AI client: manual/template replies must work
		// with the AI provider completely unavailable.
	);

	if ($action === "template") {
		$result = $service->createTemplateReplyDraft(
			$conversationId,
			$sourceId,
			(string)($_POST["template_key"] ?? ""),
			(string)($_POST["language"] ?? "es"),
			isset($_POST["capability_key"])
				&& $_POST["capability_key"] !== ""
				? (string)$_POST["capability_key"] : null,
			isset($_POST["subject"])
				&& trim((string)$_POST["subject"]) !== ""
				? (string)$_POST["subject"] : null,
			isset($_POST["message"])
				&& trim((string)$_POST["message"]) !== ""
				? (string)$_POST["message"] : null
		);
	} elseif ($action === "manual") {
		$result = $service->createManualReplyDraft(
			$conversationId,
			$sourceId,
			(string)($_POST["subject"] ?? ""),
			(string)($_POST["message"] ?? ""),
			'MANUAL',
			null,
			isset($_POST["language"])
				&& $_POST["language"] !== ""
				? (string)$_POST["language"] : null
		);
	} else {
		throw new InvalidArgumentException(
			"Unknown action."
		);
	}

	try {
		log_activity(
			$userId,
			"create_sales_reply",
			"Created "
				. ($result["reply_generation_method"] ?? "")
				. " reply draft message ID: "
				. (int)($result["sales_message_id"] ?? 0),
			"sales_messages",
			(int)($result["sales_message_id"] ?? 0)
		);
	} catch (Throwable $e) {
		error_log(
			"[AI Sales] reply audit log failed: "
			. get_class($e)
		);
	}

	$response = [
		"success" => true,
		"message" => "Reply draft created.",
		"data" => $result,
	];
} catch (InvalidArgumentException $e) {
	$response["message"] = $e->getMessage();
} catch (Throwable $e) {
	error_log(
		"[AI Sales] create_sales_reply failed: "
		. get_class($e)
	);
	// Controlled categories only; never raw provider or
	// mailbox content.
	$message = $e->getMessage();
	$response["message"] = preg_match(
		'/^(STALE_DRAFT|Non-commercial|Recipient is|'
		. 'An active reply|Inbound message|'
		. 'Sales contact|Sales conversation|'
		. 'Sales lead|Sales company|Source message|'
		. 'Reply drafts|Draft generation)/',
		$message
	) === 1 ? $message : "Could not create reply draft.";
}

echo json_encode($response);
exit;
