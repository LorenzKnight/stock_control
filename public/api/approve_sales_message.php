<?php
use App\AiSales\SalesMessageRepository;
use App\AiSales\SalesConversationRepository;
use App\AiSales\SalesLeadRepository;
use App\AiSales\SalesMessageService;
use App\AiSales\SalesCompanyRepository;
use App\AiSales\SalesContactRepository;
use App\AiSales\SalesOutreachPolicy;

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
			$leadRepository,
			new SalesCompanyRepository(),
			new SalesContactRepository()
		);

	$expectedUpdatedAt =
		$_POST["expected_updated_at"] ?? "";
	if ($expectedUpdatedAt === "") {
		throw new InvalidArgumentException(
			"expected_updated_at is required."
		);
	}
	$confirmation = null;
	if (!empty($_POST["operator_confirmed_eligibility"])) {
		$message = $messageRepository->findById($salesMessageId);
		$conversation = $message !== null
			? $conversationRepository->findById(
				(int)($message["conversation_id"] ?? 0)
			) : null;
		$lead = $conversation !== null
			? $leadRepository->findById(
				(int)($conversation["sales_lead_id"] ?? 0)
			) : null;
		$company = $lead !== null
			? (new SalesCompanyRepository())->findById(
				(int)($lead["sales_company_id"] ?? 0)
			) : null;
		$contactId = (int)(
			$message["outreach_recipient_contact_id"]
			?? $conversation["sales_contact_id"]
			?? $lead["primary_contact_id"] ?? 0
		);
		$contact = $contactId > 0
			? (new SalesContactRepository())
				->findById($contactId) : null;
		if ($company !== null && $contact !== null) {
			$confirmation =
				SalesOutreachPolicy::operatorConfirmation(
					$userId, $company, $contact, true
				);
		}
	}
	$service->approveMessage(
		$salesMessageId,
		$userId,
		$expectedUpdatedAt,
		$confirmation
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

} catch (InvalidArgumentException $e) {
	$response["message"] = $e->getMessage();
} catch (Throwable $e) {
	error_log("[AI Sales] approve failed: "
		. (new ReflectionClass($e))->getShortName());
	$response["message"] =
		str_starts_with($e->getMessage(), "OUTREACH_STALE:")
			|| str_starts_with(
				$e->getMessage(),
				"OUTREACH_BLOCKED:"
			)
			|| str_starts_with(
				$e->getMessage(),
				"OUTREACH_CONFIRMATION_REQUIRED:"
			)
			? $e->getMessage()
			: "Could not approve sales message.";
}

echo json_encode($response);
exit;