<?php

use App\AiSales\SalesCompanyRepository;
use App\AiSales\SalesContactRepository;
use App\AiSales\SalesQualificationService;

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


	$input =
		json_decode(
			file_get_contents(
				"php://input"
			),
			true
		);

	if (!is_array($input)) {
		throw new InvalidArgumentException(
			"Invalid JSON input."
		);
	}


	$salesCompanyId = (int)($input["sales_company_id"] ?? 0);

	if ($salesCompanyId <= 0) {
		throw new InvalidArgumentException(
			"Invalid sales company ID."
		);
	}


	// Explicit qualification only: deterministic PHP
	// scorer, preliminary results allowed before research
	// is fully verified, and no automatic contact search,
	// lead creation, conversation or outreach. Those stay
	// separate explicit actions.
	$service = new SalesQualificationService(
		new SalesCompanyRepository(),
		new SalesContactRepository()
	);

	$qualification = $service->qualify(
		$salesCompanyId,
		$userId
	);

	$insufficient =
		($qualification["outcome"] ?? null)
		=== SalesQualificationService::OUTCOME_INSUFFICIENT;

	$response = [
		"success" => true,
		"message" => $insufficient
			? "Insufficient evidence to qualify this company yet."
			: "Company qualified successfully.",
		"data" =>
			[
				"sales_company_id" => $salesCompanyId,
				"qualification" => $qualification,
				"contact_search" => null,
				"contacts_created" => 0,
				"lead" => null,
				"conversation" => null,
				"outreach" => null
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
