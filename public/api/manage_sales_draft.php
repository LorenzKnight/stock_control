<?php
use App\AiSales\SalesAiDraftJobRepository;
use App\AiSales\SalesConversationRepository;
use App\AiSales\SalesLeadRepository;
use App\AiSales\SalesMessageRepository;
use App\AiSales\SalesMessageService;
use App\AiSales\SalesCompanyRepository;
use App\AiSales\SalesContactRepository;
use App\AiSales\SalesOutreachJobRepository;
use App\AiSales\SalesOutreachPolicy;
use App\AiSales\SalesReplyTemplateCatalog;
use App\AiSales\SalesFollowUpPolicy;
use App\AiSales\SalesFollowUpService;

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
			$existing = $repository->findById($salesMessageId);
			if ($existing === null) {
				throw new InvalidArgumentException(
					"Sales message not found."
				);
			}
			$isFollowUp =
				($existing["outreach_kind"] ?? null)
					=== "FOLLOW_UP";
			$isInitialLike =
				($existing["outreach_kind"] ?? null) === "INITIAL"
				|| $isFollowUp
				|| (empty($existing["outreach_kind"])
					&& empty(
						$existing["source_inbound_message_id"]
					));
			if ($isFollowUp) {
				// Editing revalidates sequence eligibility
				// fail-closed: a cancelled/ineligible
				// follow-up draft cannot be edited back
				// into an approvable state. A valid edit
				// invalidates approval (repository).
				$reasons = (new SalesFollowUpService())
					->draftIneligibilityReasons(
						$salesMessageId
					);
				if ($reasons !== []) {
					throw new InvalidArgumentException(
						"FOLLOW_UP_INELIGIBLE: "
						. implode(",", $reasons)
					);
				}
			}
			if ($isInitialLike) {
				$subject = isset($_POST["subject"])
					? trim((string)$_POST["subject"])
					: trim((string)($existing["subject"] ?? ""));
				$errors = SalesOutreachPolicy::validateContent(
					$subject,
					$message
				);
				if ($errors !== []) {
					throw new InvalidArgumentException(
						"Invalid outreach content: "
						. implode(",", $errors)
					);
				}
			}
			if (!$isInitialLike
				&& !empty($existing["source_inbound_message_id"])) {
				// Reply drafts: same placeholder/subject
				// validation as manual creation, plus
				// fail-closed suppression/hold check.
				$subject = isset($_POST["subject"])
					? trim((string)$_POST["subject"])
					: trim((string)($existing["subject"] ?? ""));
				if ($subject === ""
					|| mb_strlen($subject) > 500
					|| mb_strlen($message) > 20000) {
					throw new InvalidArgumentException(
						"Invalid reply draft content."
					);
				}
				SalesReplyTemplateCatalog::assertNoPlaceholders($subject);
				SalesReplyTemplateCatalog::assertNoPlaceholders($message);
				// Exact snapshot identity, classification,
				// staleness and restrictions, fail closed.
				(new SalesMessageService(
					$repository,
					new SalesConversationRepository(),
					new SalesLeadRepository(),
					new SalesCompanyRepository(),
					new SalesContactRepository()
				))->assertReplyDraftEditable($salesMessageId);
				$recipient = $repository
					->recipientEmailForMessage($salesMessageId);
				if ($recipient === null) {
					throw new InvalidArgumentException(
						"Reply recipient cannot be verified."
					);
				}
				try {
					$suppressed = (new SalesOutreachJobRepository())
						->suppressedEmails();
				} catch (Throwable $e) {
					throw new InvalidArgumentException(
						"Suppression status cannot be verified."
					);
				}
				if (in_array($recipient, $suppressed, true)) {
					throw new InvalidArgumentException(
						"Recipient is suppressed or on "
						. "communication hold."
					);
				}
			}
			$retained = null;
			if ($isInitialLike) {
				$assertions = $existing["outreach_assertions"] ?? [];
				if (is_string($assertions)) { $d=json_decode($assertions,true); $assertions=is_array($d)?$d:[]; }
				$retained=[];
				foreach ((array)$assertions as $a) if (is_array($a) && trim((string)($a["text"]??"")) !== "" && str_contains(mb_strtolower($message), mb_strtolower(trim((string)$a["text"])))) $retained[]=$a;
			}
			if ($isFollowUp) {
				// Edited follow-up content stays bound
				// to the exact anchor: fabricated
				// previous-email references and wrong
				// final-step closings are rejected at
				// edit time, not only at approval.
				$conversation = (new SalesConversationRepository())
					->findById((int)$existing["conversation_id"]);
				$lead = $conversation !== null
					? (new SalesLeadRepository())->findById(
						(int)$conversation["sales_lead_id"]
					) : null;
				$company = $lead !== null
					? (new SalesCompanyRepository())->findById(
						(int)$lead["sales_company_id"]
					) : null;
				$contact = $conversation !== null
					? (new SalesContactRepository())->findById(
						(int)$conversation["sales_contact_id"]
					) : null;
				$anchor = $repository->findById(
					(int)($existing["follow_up_anchor_message_id"] ?? 0)
				);
				if ($company === null || $contact === null
					|| $anchor === null) {
					throw new InvalidArgumentException(
						"FOLLOW_UP_INELIGIBLE: eligibility_unverifiable"
					);
				}
				$grounding = SalesFollowUpPolicy::validateDraft(
					[
						"subject" => $subject,
						"message" => $message,
						"assertions" => $retained ?? [],
					],
					SalesOutreachPolicy::context(
						$company, $contact,
						(string)($existing["outreach_language"] ?? "en")
					),
					$anchor,
					(int)($existing["follow_up_step"] ?? 0)
				);
				if (!$grounding["valid"]) {
					throw new InvalidArgumentException(
						"FOLLOW_UP_INELIGIBLE: "
						. implode(",", $grounding["errors"])
					);
				}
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
					: null,
				$retained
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
					),
				($_POST["overwrite_operator_content"] ?? "")
					=== "1"
			);
			break;

		case "regenerate_outreach":
			$expectedUpdatedAt =
				($_POST["expected_updated_at"] ?? "") !== ""
					? $_POST["expected_updated_at"]
					: throw new InvalidArgumentException(
						"expected_updated_at is required."
					);
			$message = $repository->findById($salesMessageId);
			if ($message === null
				|| ($message["outreach_kind"] ?? null)
					!== "INITIAL"
				|| !in_array($message["status"] ?? "", [
					"PENDING_APPROVAL", "APPROVED", "DRAFT",
				], true)
				|| (string)($message["updated_at"] ?? "")
					!== $expectedUpdatedAt) {
				throw new InvalidArgumentException(
					"Outreach draft cannot be regenerated "
					. "in its current state."
				);
			}
			$conversation = (new SalesConversationRepository())
				->findById((int)$message["conversation_id"]);
			$lead = $conversation !== null
				? (new SalesLeadRepository())->findById(
					(int)$conversation["sales_lead_id"]
				) : null;
			$company = $lead !== null
				? (new SalesCompanyRepository())->findById(
					(int)$lead["sales_company_id"]
				) : null;
			$contactId = (int)(
				$message["outreach_recipient_contact_id"]
				?? $conversation["sales_contact_id"]
				?? $lead["primary_contact_id"] ?? 0
			);
			$contact = $contactId > 0
				? (new SalesContactRepository())
					->findById($contactId) : null;
			if ($conversation === null || $lead === null
				|| $company === null || $contact === null
				|| (int)$contact["sales_company_id"]
					!== (int)$company["sales_company_id"]
				|| strtoupper((string)(
					$conversation["channel"] ?? ""
				)) !== "EMAIL") {
				throw new InvalidArgumentException(
					"Outreach recipient identity mismatch."
				);
			}
			// Regeneration is internal draft preparation:
			// no communication confirmation is required,
			// accepted or carried over. Recipient
			// restrictions still fail closed.
			$jobs = new SalesOutreachJobRepository();
			try {
				$suppressed = $jobs->suppressedEmails();
			} catch (Throwable $e) {
				$suppressed = null; // fail closed below
			}
			$eligibility =
				SalesOutreachPolicy::generationEligibility(
					$company,
					$contact,
					$suppressed
				);
			if (!$eligibility["eligible"]) {
				throw new InvalidArgumentException(
					"Recipient is not eligible: "
					. implode(",", $eligibility["reasons"])
				);
			}
			$requestKey = trim((string)(
				$_POST["request_key"] ?? ""
			));
			if ($requestKey === ""
				|| strlen($requestKey) > 128) {
				$requestKey = "regen-" . $salesMessageId
					. "-" . bin2hex(random_bytes(8));
			}
			$job = $jobs->enqueue(
				$userId,
				(int)$company["sales_company_id"],
				(int)$conversation["conversation_id"],
				$contactId,
				$requestKey,
				[
					"language" =>
						$message["outreach_language"] ?? null,
					"operator_confirmation" => null,
				],
				"REGENERATE",
				$salesMessageId,
				$expectedUpdatedAt
			);
			$ok = true;
			$extraData = [
				"job" =>
					SalesOutreachJobRepository::publicView($job),
			];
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
		"message" => "Done.",
		"data" => $extraData ?? null,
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
