<?php
use App\AiSales\SalesInboundReviewService;
require_once('../inc/cors.php');
require_once('../logic/stock_be.php');
header("Content-Type: application/json");
$response = ["success" => false, "message" => "Invalid request.", "data" => []];
try {
	if (($_SERVER["REQUEST_METHOD"] ?? "") !== "GET") throw new Exception("Method not allowed.");
	$authUser = requireAuth();
	$userId = (int)($authUser["user_id"] ?? 0);
	if ($userId <= 0 || (!check_user_permission($userId, "root_access") && !check_user_permission($userId, "system_admin"))) throw new Exception("Permission denied.");
	// Authorized operator detail view (bounded evidence
	// excerpt, no raw headers) for one event.
	$eventId = (int)($_GET["sales_inbound_event_id"] ?? 0);
	if ($eventId > 0) {
		$event = (new SalesInboundReviewService())->getEventDetail($eventId);
		$response = ["success" => true, "message" => "Inbound event loaded.", "data" => $event];
		echo json_encode($response);
		exit;
	}
	$limit = (int)($_GET["limit"] ?? 50);
	$reviewStatus = trim((string)($_GET["review_status"] ?? ""));
	$classification = trim((string)($_GET["classification"] ?? ""));
	$events = (new SalesInboundReviewService())->listEvents(
		$limit,
		$reviewStatus !== "" ? $reviewStatus : null,
		$classification !== "" ? $classification : null
	);
	$response = ["success" => true, "message" => "Inbound events loaded.", "data" => $events];
} catch (InvalidArgumentException $e) {
	$response["message"] = $e->getMessage();
} catch (Throwable $e) {
	error_log("[AI Sales] list inbound events failed: " . (new ReflectionClass($e))->getShortName());
	$response["message"] = "Could not load inbound events.";
}
echo json_encode($response);
exit;
