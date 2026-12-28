<?php

use App\AiSales\DraftGenerationDefinitiveException;
use App\AiSales\SalesInitialOutreachService;
use App\AiSales\SalesOutreachJobRepository;

require_once('../inc/cors.php');
require_once('../logic/stock_be.php');

header("Content-Type: application/json");
$response = ["success" => false, "message" => "Invalid request."];

try {
	if ($_SERVER["REQUEST_METHOD"] !== "POST") {
		throw new Exception("Method not allowed.");
	}
	$authUser = requireAuth();
	$userId = (int)($authUser["user_id"] ?? 0);
	if ($userId <= 0
		|| (!check_user_permission($userId, "root_access")
			&& !check_user_permission($userId, "system_admin"))) {
		throw new Exception("Permission denied.");
	}
	$input = json_decode(
		file_get_contents("php://input"), true
	);
	if (!is_array($input)) {
		$input = $_POST;
	}
	$companyId = (int)($input["sales_company_id"] ?? 0);
	$contactId = (int)($input["sales_contact_id"] ?? 0);
	$language = isset($input["language"])
		? (string)$input["language"] : null;
	$requestKey = trim((string)($input["request_key"] ?? ''));
	if ($companyId <= 0 || $requestKey === ''
		|| strlen($requestKey) > 128) {
		throw new InvalidArgumentException(
			"sales_company_id and request_key are required."
		);
	}
	// Internal draft generation for the selected recipient:
	// no communication eligibility confirmation is required,
	// accepted or recorded here. The operator confirms
	// explicitly at draft approval; sending revalidates it.
	// Canonical generation eligibility (verified email
	// recipient, who need not be the company/lead primary,
	// plus company lead prerequisites) is enforced by the
	// service, which creates/reuses lead + EMAIL conversation
	// and enqueues the job atomically.
	$result = SalesInitialOutreachService::makeDefault()
		->queueInitialOutreach(
			$userId,
			$companyId,
			$contactId,
			$requestKey,
			$language
		);
	http_response_code(202);
	$response = [
		"success" => true,
		"message" => "Outreach generation queued.",
		"data" => [
			"job" => SalesOutreachJobRepository::publicView(
				$result["job"]
			),
			"conversation_id" => $result["conversation_id"],
			"sales_lead_id" => $result["sales_lead_id"],
			"sales_contact_id" => $result["sales_contact_id"],
			"language" => $result["language"],
			"generation_eligible" => true,
			"confirmation_required_at_approval" => true,
		],
	];
} catch (DraftGenerationDefinitiveException $e) {
	$message = $e->getMessage();
	if (str_starts_with($message, "OUTREACH_INELIGIBLE: ")) {
		http_response_code(422);
		$response = [
			"success" => false,
			"message" => "Recipient is not eligible for outreach.",
			"data" => [
				"generation_eligible" => false,
				"reasons" => array_values(array_filter(
					explode(
						",",
						substr(
							$message,
							strlen("OUTREACH_INELIGIBLE: ")
						)
					)
				)),
			],
		];
	} else {
		error_log("[AI Sales] generate outreach failed: "
			. (new ReflectionClass($e))->getShortName());
		$response["message"] =
			"Could not queue outreach generation.";
	}
} catch (InvalidArgumentException $e) {
	$response["message"] = $e->getMessage();
} catch (Throwable $e) {
	error_log("[AI Sales] generate outreach failed: "
		. (new ReflectionClass($e))->getShortName());
	$response["message"] =
		"Could not queue outreach generation.";
}
echo json_encode($response);
exit;
