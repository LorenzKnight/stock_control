<?php
use App\AiSales\SalesLeadRepository;
use App\AiSales\SalesLeadService;

require_once('../logic/stock_be.php');

header("Content-Type: application/json");

$response = [
	"success" => false,
	"message" => "No sales leads found.",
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

	$repository = new SalesLeadRepository();
	$service = new SalesLeadService($repository);

	$leads = $service->getLeadsByCompany(
        $salesCompanyId
    );

	$response = [
		"success" => true,
		"message" => empty($leads)
			? "No sales leads found."
			: "Sales leads loaded.",
		"data" => $leads
	];

} catch (Throwable $e) {
	error_log("[AI Sales] read endpoint failed: "
		. (new ReflectionClass($e))->getShortName());
	$response["message"] = "Could not load sales data.";
}

echo json_encode($response);
exit;