<?php
use App\AiSales\SalesMessageRepository;
use App\AiSales\SalesConversationRepository;
use App\AiSales\SalesLeadRepository;
use App\AiSales\SalesMessageService;

require_once('../inc/cors.php');
require_once('../logic/stock_be.php');

header("Content-Type: application/json");

$response = [
	"success" => false,
	"message" => "Invalid request."
];

try {
	if ($_SERVER["REQUEST_METHOD"] !== "POST") {
		throw new Exception(
			"Method not allowed."
		);
	}

	$authUser = requireAuth();

	$userId = (int)($authUser["user_id"] ?? 0);

	if ($userId <= 0) {
		throw new Exception(
			"Unauthorized access."
		);
	}

	$hasRootAccess =
		check_user_permission(
			$userId,
			"root_access"
		);

	$hasSystemAdminAccess =
		check_user_permission(
			$userId,
			"system_admin"
		);

	if (
		!$hasRootAccess &&
		!$hasSystemAdminAccess
	) {
		throw new Exception(
			"Permission denied."
		);
	}

	$salesMessageId = (int)($_POST["sales_message_id"] ?? 0);

	if ($salesMessageId <= 0) {
		throw new InvalidArgumentException(
			"Invalid sales message ID."
		);
	}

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

	$expectedUpdatedAt =
		$_POST["expected_updated_at"] ?? "";
	if ($expectedUpdatedAt === "") {
		throw new InvalidArgumentException(
			"expected_updated_at is required."
		);
	}
	$service->approveMessage(
		$salesMessageId,
		$userId,
		$expectedUpdatedAt
	);

	try {
		log_activity(
			$userId,
			"approve_ai_sales_message",
			"Approved AI Sales message ID: {$salesMessageId}",
			"sales_messages",
			$salesMessageId
		);
	} catch (Throwable $e) {
		error_log(
			"Could not log AI Sales message approval: " .
			$e->getMessage()
		);
	}

	$response = [
		"success" => true,
		"message" => "Sales message approved successfully."
	];

} catch (Throwable $e) {
	$response["message"] = $e->getMessage();
}

echo json_encode($response);
exit;