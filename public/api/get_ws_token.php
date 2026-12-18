<?php
require_once('../logic/stock_be.php');
header("Content-Type: application/json");
try {
	$authUser = requireAuth();
	$userId = (int)($authUser["user_id"] ?? 0);
	if ($userId <= 0 || (!check_user_permission($userId, "root_access") && !check_user_permission($userId, "system_admin"))) {
		throw new Exception("Permission denied.");
	}
	$secret = getenv('NOTIFY_TOKEN');
	$exp = time() + 3600;
	$token = ($secret !== false && $secret !== '')
		? $exp . '.' . hash_hmac('sha256', $userId . '.' . $exp, $secret)
		: '';
	echo json_encode(["success" => true, "ws_token" => $token]);
} catch (Throwable $e) {
	echo json_encode(["success" => false, "message" => $e->getMessage()]);
}
exit;
