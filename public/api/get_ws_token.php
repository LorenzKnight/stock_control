<?php
require_once('../logic/stock_be.php');
header("Content-Type: application/json");
header("Cache-Control: no-store, private");
try {
	$authUser = requireAuth();
	$userId = (int)($authUser["user_id"] ?? 0);
	if ($userId <= 0) { throw new Exception("Permission denied."); }
	$scope = (check_user_permission($userId, "root_access") || check_user_permission($userId, "system_admin")) ? "admin" : "user";
	$secret = getenv('NOTIFY_TOKEN');
	$exp = time() + 3600;
	if ($secret === false || $secret === '') { throw new Exception('Permission denied.'); }
	$token = $exp . '.' . $scope . '.' . hash_hmac('sha256', $userId . '.' . $exp . '.' . $scope, $secret);
	echo json_encode(["success" => true, "ws_token" => $token]);
} catch (Throwable $e) {
	http_response_code(403); echo json_encode(["success" => false, "message" => "Permission denied."]);
}
exit;
