<?php
use App\AiSales\SalesConversationRepository;
use App\AiSales\SalesConversationService;

require_once('../logic/stock_be.php');

header("Content-Type: application/json");

$response = [
	"success" => false,
	"message" => "No sales conversations found.",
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
	$salesLeadId = (int)(
		$_GET["sales_lead_id"] ?? 0
	);

	$repository = new SalesConversationRepository();
	$service = new SalesConversationService($repository);

	$conversations = $service->getConversationsByLead(
		$salesLeadId
	);

	$response = [
		"success" => true,
		"message" => empty($conversations)
			? "No sales conversations found."
			: "Sales conversations loaded.",
		"data" => $conversations
	];

} catch (Throwable $e) {
	error_log("[AI Sales] read endpoint failed: "
		. (new ReflectionClass($e))->getShortName());
	$response["message"] = "Could not load sales data.";
}

echo json_encode($response);
exit;