<?php
use App\AiSales\SalesInboundReviewService;
require_once('../inc/cors.php');
require_once('../logic/stock_be.php');
header("Content-Type: application/json");
$response = ["success" => false, "message" => "Invalid request."];
try {
	if (($_SERVER["REQUEST_METHOD"] ?? "") !== "POST") throw new Exception("Method not allowed.");
	$authUser = requireAuth();
	$userId = (int)($authUser["user_id"] ?? 0);
	if ($userId <= 0 || (!check_user_permission($userId, "root_access") && !check_user_permission($userId, "system_admin"))) throw new Exception("Permission denied.");
	$input = json_decode(file_get_contents("php://input"), true);
	if (!is_array($input)) $input = $_POST;
	$eventId = (int)($input["sales_inbound_event_id"] ?? 0);
	$action = trim((string)($input["action"] ?? ""));
	// Audited on the event row (reviewed_by/action,
	// override by/at/reason) by the service.
	$event = (new SalesInboundReviewService())->resolve(
		$eventId,
		$action,
		$userId,
		[
			"classification" => $input["classification"] ?? null,
			"reason" => $input["reason"] ?? null,
			// Optimistic stale-view guard: the version
			// the operator actually saw in the queue.
			"expected_updated_at" => $input["expected_updated_at"] ?? null
		]
	);
	$response = ["success" => true, "message" => "Inbound event resolved.", "data" => $event];
} catch (InvalidArgumentException | RuntimeException $e) {
	// Service messages are controlled operator-facing
	// categories (stale view, not pending review,
	// blocking event, historical); no internals.
	$response["message"] = $e->getMessage();
} catch (Throwable $e) {
	error_log("[AI Sales] resolve inbound event failed: " . (new ReflectionClass($e))->getShortName());
	$response["message"] = "Could not resolve inbound event.";
}
echo json_encode($response);
exit;
