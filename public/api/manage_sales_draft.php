<?php
use App\AiSales\SalesAiDraftJobRepository;
use App\AiSales\SalesConversationRepository;
use App\AiSales\SalesLeadRepository;
use App\AiSales\SalesMessageRepository;
use App\AiSales\SalesMessageService;

require_once('../inc/cors.php');
require_once('../logic/stock_be.php');

header("Content-Type: application/json");

$response = [
	"success" => false,
	"message" => "Invalid request."
];

try {
	if ($_SERVER["REQUEST_METHOD"] !== "POST") {
		throw new Exception("Method not allowed.");
	}

	$authUser = requireAuth();
	$userId = (int)($authUser["user_id"] ?? 0);

	if (
		$userId <= 0 ||
		(
			!check_user_permission($userId, "root_access") &&
			!check_user_permission($userId, "system_admin")
		)
	) {
		throw new Exception("Permission denied.");
	}

	$action = (string)($_POST["action"] ?? "");
	$salesMessageId = (int)($_POST["sales_message_id"] ?? 0);
	$repository = new SalesMessageRepository();

	switch ($action) {
		case "edit":
			$message = trim((string)($_POST["message"] ?? ""));
			if ($salesMessageId <= 0 || $message === "") {
				throw new InvalidArgumentException(
					"Invalid draft edit."
				);
			}
			$ok = $repository->editDraft(
				$salesMessageId,
				$message,
				($_POST["expected_updated_at"] ?? "") !== ""
					? $_POST["expected_updated_at"]
					: throw new InvalidArgumentException(
						"expected_updated_at is required."
					),
				isset($_POST["subject"])
					? trim((string)$_POST["subject"])
					: null
			);
			break;

		case "discard":
			if ($salesMessageId <= 0) {
				throw new InvalidArgumentException(
					"Invalid sales message ID."
				);
			}
			$ok = $repository->discardDraft(
				$salesMessageId,
				($_POST["expected_updated_at"] ?? "") !== ""
					? $_POST["expected_updated_at"]
					: throw new InvalidArgumentException(
						"expected_updated_at is required."
					)
			);
			break;

		case "retry_job":
			$sourceId = (int)(
				$_POST["source_inbound_message_id"] ?? 0
			);
			if ($sourceId <= 0) {
				throw new InvalidArgumentException(
					"Invalid source message ID."
				);
			}
			$ok = (new SalesAiDraftJobRepository())
				->retryFailedWithAudit($sourceId, $userId);
			break;

		case "resolve_uncertain":
			$service = new SalesMessageService(
				$repository,
				new SalesConversationRepository(),
				new SalesLeadRepository()
			);
			if (
				!in_array(
					$_POST["was_sent"] ?? null,
					["0", "1"],
					true
				)
			) {
				throw new InvalidArgumentException(
					"was_sent must be 0 or 1."
				);
			}
			$ok = $service->resolveUncertainSend(
				$salesMessageId,
				$_POST["was_sent"] === "1",
				$_POST["provider_message_id"] ?? null,
				$userId,
				$_POST["evidence"] ?? null
			);
			break;

		case "regenerate":
			$service = new SalesMessageService(
				$repository,
				new SalesConversationRepository(),
				new SalesLeadRepository()
			);
			$ok = $service->regenerateDraft(
				$salesMessageId,
				($_POST["expected_updated_at"] ?? "") !== ""
					? $_POST["expected_updated_at"]
					: throw new InvalidArgumentException(
						"expected_updated_at is required."
					)
			);
			break;

		case "regenerate_outreach":
			$service = new SalesMessageService(
				$repository,
				new SalesConversationRepository(),
				new SalesLeadRepository(),
				new \App\AiSales\SalesCompanyRepository(),
				new \App\AiSales\SalesContactRepository(),
				new \App\AiSales\AiSalesAgentClient()
			);
			$ok = $service->regenerateInitialOutreach(
				$salesMessageId,
				($_POST["expected_updated_at"] ?? "") !== ""
					? $_POST["expected_updated_at"]
					: throw new InvalidArgumentException(
						"expected_updated_at is required."
					),
				(new \App\AiSales\SalesOutreachJobRepository())
					->suppressedEmails()
			);
			break;

		default:
			throw new InvalidArgumentException(
				"Unknown action."
			);
	}

	if (!$ok) {
		throw new RuntimeException(
			"Action not allowed for current state."
		);
	}

	if ($action === "retry_job") { $response = ["success" => true, "message" => "Done."]; echo json_encode($response); exit; }
	$auditId = $action === "retry_job"
		? (int)($_POST["source_inbound_message_id"] ?? 0)
		: $salesMessageId;
	try {
		$auditOk = log_activity(
			$userId,
			"manage_ai_sales_draft",
			"AI Sales draft action {$action} " .
			"for message/job ID: {$auditId}",
			$action === "retry_job"
				? "sales_ai_draft_jobs"
				: "sales_messages",
			$auditId
		);
		if ($auditOk === false) {
			error_log("[AI Sales] audit log returned false for {$action} {$auditId}");
		}
	} catch (Throwable $e) {
		// Change already persisted; do not report
		// failure to the administrator.
		error_log(
			"[AI Sales] audit log failed: " .
			get_class($e)
		);
	}

	$response = [
		"success" => true,
		"message" => "Done."
	];
} catch (InvalidArgumentException $e) {
	$response["message"] = $e->getMessage();
} catch (Throwable $e) {
	error_log(
		"[AI Sales] manage_sales_draft failed: " .
		get_class($e)
	);
	$response["message"] = "Could not complete action.";
}

echo json_encode($response);
exit;
