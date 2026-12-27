<?php
use App\AiSales\SalesMessageRepository;
use App\AiSales\SalesConversationRepository;
use App\AiSales\SalesLeadRepository;
use App\AiSales\SalesMessageService;
use App\AiSales\SalesContactRepository;
use App\AiSales\SalesCompanyRepository;
use App\AiSales\SalesEmailSender;

require_once('../inc/cors.php');
require_once('../logic/stock_be.php');

global $sql;

if (!$sql) {
	$sql = get_pg_connection();
}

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

	$contactRepository =
		new SalesContactRepository();

	$emailSender =
		new SalesEmailSender();


	$service =
		new SalesMessageService(
			$messageRepository,
			$conversationRepository,
			$leadRepository,
			new SalesCompanyRepository(),
			$contactRepository,
			null,
			$emailSender
		);

	// No outer transaction: the send claim must be
	// committed before SMTP, and no rollback may ever
	// return a possibly-sent message to APPROVED.
	$expectedUpdatedAt =
		$_POST["expected_updated_at"] ?? "";
	if ($expectedUpdatedAt === "") {
		throw new InvalidArgumentException(
			"expected_updated_at is required."
		);
	}
	$result =
		$service->sendMessage(
			$salesMessageId,
			$expectedUpdatedAt
		);

	try {
		log_activity(
			$userId,
			"send_ai_sales_message",
			"Marked AI Sales message ID: {$salesMessageId} as sent.",
			"sales_messages",
			$salesMessageId
		);
	} catch (Throwable $e) {
		error_log(
			"Could not log AI Sales message send."
		);
	}

	$response = [
		"success" => true,
		"message" => "Sales message marked as sent successfully.",
		"data" => $result
	];

} catch (Throwable $e) {
	// Controlled messages only; never expose internal
	// exception details.
	$response["message"] = match (true) {
		$e instanceof InvalidArgumentException =>
			"Invalid request.",
		$e instanceof
			\App\AiSales\EmailSendUncertainException =>
			"Email delivery outcome is uncertain. " .
			"Manual resolution is required before " .
			"any new attempt.",
		$e instanceof
			\App\AiSales\EmailSendConfirmedFailureException =>
			"Email delivery failed before provider " .
			"acceptance. The message can be retried.",
		default =>
			"Could not send sales message."
	};

	error_log(
		"[AI Sales] Send endpoint failed (" .
		(new ReflectionClass($e))->getShortName() .
		")."
	);
}

echo json_encode($response);
exit;