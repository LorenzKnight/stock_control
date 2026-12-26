<?php

use App\AiSales\SalesCompanyRepository;
use App\AiSales\SalesContactRepository;
use App\AiSales\SalesQualificationService;

require_once('../inc/cors.php');
require_once('../logic/stock_be.php');

header("Content-Type: application/json");

/**
 * Bounded read-only qualification history for one
 * company. Same authorization as the qualify endpoint
 * (root_access or system_admin); reads only the
 * requested company's history rows.
 */
$response = [
	"success" => false,
	"message" => "Invalid request."
];

try {
	if (($_SERVER["REQUEST_METHOD"] ?? '') !== "GET") {
		http_response_code(405);
		throw new Exception(
			"Method not allowed."
		);
	}

	$authUser = requireAuth();
	$userId = (int)($authUser["user_id"] ?? 0);

	if ($userId <= 0) {
		http_response_code(401);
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
		http_response_code(403);
		throw new Exception(
			"Permission denied."
		);
	}

	$salesCompanyId = (int)($_GET["sales_company_id"] ?? 0);
	if ($salesCompanyId <= 0) {
		http_response_code(400);
		throw new InvalidArgumentException(
			"Invalid sales company ID."
		);
	}
	$limit = (int)($_GET["limit"] ?? 20);

	$service = new SalesQualificationService(
		new SalesCompanyRepository(),
		new SalesContactRepository()
	);

	try {
		$history = $service->history(
			$salesCompanyId,
			$limit
		);
	} catch (RuntimeException $e) {
		if ($e->getMessage() === 'Sales company not found.') {
			http_response_code(404);
		}
		throw $e;
	}

	$response = [
		"success" => true,
		"message" => "Qualification history loaded.",
		"data" => [
			"sales_company_id" => $salesCompanyId,
			"history" => $history
		]
	];

} catch (Throwable $e) {
	$response["message"] =
		$e->getMessage();
}

echo json_encode(
	$response,
	JSON_UNESCAPED_UNICODE |
	JSON_UNESCAPED_SLASHES
);
exit;
