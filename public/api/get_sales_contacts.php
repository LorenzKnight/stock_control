<?php
use App\AiSales\SalesCompanyRepository;
use App\AiSales\SalesContactRepository;
use App\AiSales\SalesContactService;
use App\AiSales\SalesOutreachJobRepository;
use App\AiSales\SalesOutreachPolicy;

require_once('../logic/stock_be.php');

header("Content-Type: application/json");

$response = [
	"success" => false,
	"message" => "No sales contacts found.",
	"data" => []
];

try {
	if (($_SERVER["REQUEST_METHOD"] ?? "") !== "GET") {
		throw new Exception("Method not allowed.");
	}
	$authUser = requireAuth();
	$userId = (int)($authUser["user_id"] ?? 0);
	if ($userId <= 0
		|| (!check_user_permission($userId, "root_access")
			&& !check_user_permission($userId, "system_admin"))) {
		throw new Exception("Permission denied.");
	}
	$salesCompanyId = (int)($_GET["sales_company_id"] ?? 0);

	$search = trim($_GET["search"] ?? '');

	$repository = new SalesContactRepository();
	$service = new SalesContactService($repository);

	$contacts = $service->getContactsByCompany(
        $salesCompanyId,
        $search
    );

	// Canonical generation eligibility per contact
	// (internal draft preparation; no communication
	// confirmation needed): recipient restrictions plus
	// the company lead prerequisites, computed from the
	// full company row so a contact shown eligible here
	// is never rejected by a hidden prerequisite when
	// Generate is pressed. A suppression lookup failure
	// fails closed for every contact.
	$company = (new SalesCompanyRepository())
		->findById($salesCompanyId)
		?? ["sales_company_id" => $salesCompanyId];
	try {
		$suppressed = (new SalesOutreachJobRepository())
			->suppressedEmails();
	} catch (Throwable $e) {
		$suppressed = null;
	}
	foreach ($contacts as &$contact) {
		$generation =
			SalesOutreachPolicy::generationEligibility(
				$company,
				$contact,
				$suppressed
			);
		$contact["outreach_generation"] = [
			"eligible" => $generation["eligible"],
			"reasons" => $generation["reasons"],
		];
	}
	unset($contact);

	$response = [
		"success" => true,
		"message" => empty($contacts)
			? "No sales contacts found."
			: "Sales contacts loaded.",
		"data" => $contacts
	];

} catch (Throwable $e) {
	error_log("[AI Sales] read endpoint failed: "
		. (new ReflectionClass($e))->getShortName());
	$response["message"] = "Could not load sales data.";
}

echo json_encode($response);
exit;