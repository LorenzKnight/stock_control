<?php

use App\AiSales\SalesOutreachJobRepository;

require_once('../inc/cors.php');
require_once('../logic/stock_be.php');

header("Content-Type: application/json");
$response = ["success" => false, "message" => "Invalid request."];

try {
	$authUser = requireAuth();
	$userId = (int)($authUser["user_id"] ?? 0);
	if ($userId <= 0
		|| (!check_user_permission($userId, "root_access")
			&& !check_user_permission($userId, "system_admin"))) {
		throw new Exception("Permission denied.");
	}
	$jobs = new SalesOutreachJobRepository();
	$jobId = (int)($_GET["sales_outreach_job_id"] ?? 0);
	$companyId = (int)($_GET["sales_company_id"] ?? 0);
	if ($jobId > 0) {
		$job = $jobs->findForUser($jobId, $userId);
		if ($job === null) {
			http_response_code(404);
			$response["message"] = "Outreach job not found.";
			echo json_encode($response);
			exit;
		}
	} elseif ($companyId > 0) {
		$job = $jobs->latestForCompany($companyId, $userId);
	} else {
		throw new InvalidArgumentException(
			"sales_outreach_job_id or sales_company_id required."
		);
	}
	$response = [
		"success" => true,
		"message" => "OK",
		"data" => [
			"job" => SalesOutreachJobRepository::publicView($job),
		],
	];
} catch (InvalidArgumentException $e) {
	$response["message"] = $e->getMessage();
} catch (Throwable $e) {
	error_log("[AI Sales] outreach status failed: "
		. (new ReflectionClass($e))->getShortName());
	$response["message"] = "Could not load outreach status.";
}
echo json_encode($response);
exit;
