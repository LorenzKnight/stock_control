<?php

use App\AiSales\AiSalesAgentClient;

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


	$hasRootAccess = check_user_permission(
		$userId,
		"root_access"
	);

	$hasSystemAdminAccess = check_user_permission(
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


	$input =
		json_decode(
			file_get_contents(
				'php://input'
			),
			true
		);

	if (!is_array($input)) {
		throw new InvalidArgumentException(
			"Invalid JSON input."
		);
	}


	$searches = $input["searches"] ?? null;

	if (
		!is_array($searches) ||
		empty($searches)
	) {
		throw new InvalidArgumentException(
			"At least one company search is required."
		);
	}


	$suggestions = $input["suggestions"] ?? [];

	if (!is_array($suggestions)) {
		throw new InvalidArgumentException(
			"Company suggestions must be an array."
		);
	}

	$aiSalesAgentClient = new AiSalesAgentClient();

	$companies =
		$aiSalesAgentClient->discoverCompanies(
			[
				"searches" =>
					$searches,

				"suggestions" =>
					$suggestions
			]
		);


	try {
		$companyCount = count($companies);

		log_activity(
			$userId,
			"discover_sales_companies",
			"Discovered {$companyCount} AI Sales company candidates.",
			"sales_companies",
			0
		);

	} catch (Throwable $e) {
		error_log(
			"Could not log AI Sales company discovery: " .
			$e->getMessage()
		);
	}


	$response = [
		"success" => true,
		"message" => "Companies discovered successfully.",
		"data" => [
			"companies" => $companies
		]
	];

} catch (Throwable $e) {
	$message = $e->getMessage();
	$status = 500;
	if ($e instanceof InvalidArgumentException) $status = 400;
	elseif ($message === "Permission denied.") $status = 403;
	elseif ($message === "Unauthorized access.") $status = 401;
	elseif ($message === "Method not allowed.") $status = 405;
	elseif (str_contains($message, "AI Sales Agent")) $status = 502;
	http_response_code($status);
	error_log("AI Sales company discovery failed [" . get_class($e) . "]: " . $message);
	$response["message"] = $status >= 500 && !str_contains($message, "AI Sales Agent") ? "Could not discover companies." : $message;
}


echo json_encode(
	$response,
	JSON_UNESCAPED_UNICODE |
	JSON_UNESCAPED_SLASHES
);

exit;