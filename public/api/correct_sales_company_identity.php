<?php

use App\AiSales\SalesCompanyRepository;
use App\AiSales\SalesCompanyService;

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
				'php://input'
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

	$fields = $input["fields"] ?? null;

	if (!is_array($fields)) {
		throw new InvalidArgumentException(
			"Identity fields are required."
		);
	}


	$repository = new SalesCompanyRepository();

	$service = new SalesCompanyService(
		$repository
	);


	$company = $repository->findById(
		$salesCompanyId
	);

	if ($company === null) {
		throw new RuntimeException(
			"Sales company not found."
		);
	}


	// A research in flight resolves identity against its
	// start-of-request snapshot; correcting mid-flight
	// could be overwritten when it completes.
	if (
		strtoupper(
			(string)(
				$company["research_status"] ?? ''
			)
		) === "RESEARCHING"
	) {
		throw new RuntimeException(
			"Company research is in progress; correct the identity after it finishes."
		);
	}


	// Validation (field whitelist, lengths, country_code
	// and language formats) and persistence live in the
	// service; corrected fields become manually verified
	// and research can never overwrite them afterwards.
	$result = $service->correctIdentityManually(
		$salesCompanyId,
		$company,
		$fields
	);


	try {
		log_activity(
			$userId,
			"correct_sales_company_identity",
			"Manually corrected sales company identity fields: " .
				implode(
					", ",
					array_keys(
						$fields
					)
				),
			"sales_companies",
			$salesCompanyId
		);

	} catch (Throwable $e) {
		error_log(
			"Could not log AI Sales identity correction: " .
				$e->getMessage()
		);
	}


	$response = [
		"success" => true,
		"message" =>
			"Company identity corrected manually.",
		"data" =>
			[
				"sales_company_id" => $salesCompanyId,
				"identity_fields" =>
					$result["identity_fields"],
				"manually_verified_fields" =>
					$result["manually_verified_fields"],
				"company" =>
					$repository->findById(
						$salesCompanyId
					)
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
