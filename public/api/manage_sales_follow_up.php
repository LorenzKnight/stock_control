<?php
use App\AiSales\SalesFollowUpService;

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
	$service = new SalesFollowUpService();
	$method = $_SERVER["REQUEST_METHOD"] ?? "GET";

	if ($method === "GET") {
		$conversationId = (int)(
			$_GET["conversation_id"] ?? 0
		);
		if ($conversationId <= 0) {
			throw new InvalidArgumentException(
				"conversation_id required."
			);
		}
		$response = [
			"success" => true,
			"message" => "OK",
			"data" => $service->stateForConversation(
				$conversationId
			),
		];
	} elseif ($method === "POST") {
		$action = (string)($_POST["action"] ?? "");
		if ($action === "schedule") {
			// Explicit operator enrollment for one exact
			// sent anchor. Eligibility is revalidated
			// fail-closed in the service; scheduling
			// never approves or sends anything.
			$anchorId = (int)(
				$_POST["anchor_message_id"] ?? 0
			);
			if ($anchorId <= 0) {
				throw new InvalidArgumentException(
					"anchor_message_id required."
				);
			}
			$job = $service->scheduleForAnchor(
				$anchorId, $userId
			);
			$response = [
				"success" => true,
				"message" => "Follow-up scheduled.",
				"data" => [
					"job" => SalesFollowUpService::publicView(
						$job
					),
					"created" => !empty($job["created"]),
				],
			];
		} elseif ($action === "cancel") {
			$jobId = (int)(
				$_POST["sales_outreach_job_id"] ?? 0
			);
			if ($jobId <= 0) {
				throw new InvalidArgumentException(
					"sales_outreach_job_id required."
				);
			}
			$cancelled = $service->cancelJob(
				$jobId, 'operator_cancelled', $userId
			);
			$response = [
				"success" => $cancelled,
				"message" => $cancelled
					? "Follow-up cancelled."
					: "Follow-up is not cancellable.",
				"data" => ["cancelled" => $cancelled],
			];
		} else {
			throw new InvalidArgumentException(
				"Unknown follow-up action."
			);
		}
	} else {
		throw new Exception("Method not allowed.");
	}
} catch (InvalidArgumentException $e) {
	$response["message"] = $e->getMessage();
} catch (RuntimeException $e) {
	// Stable machine codes (FOLLOW_UP_INELIGIBLE: ...)
	// are safe to expose; anything else stays generic.
	$message = $e->getMessage();
	$response["message"] = str_starts_with(
		$message, 'FOLLOW_UP_'
	) ? $message : "Follow-up action failed.";
	error_log("[AI Sales] follow-up action failed: "
		. (new ReflectionClass($e))->getShortName());
} catch (Throwable $e) {
	error_log("[AI Sales] follow-up action failed: "
		. (new ReflectionClass($e))->getShortName());
	$response["message"] = "Follow-up action failed.";
}
echo json_encode($response);
exit;
