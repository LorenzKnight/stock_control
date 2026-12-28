<?php

use App\AiSales\SalesCompanyRepository;
use App\AiSales\SalesContactRepository;
use App\AiSales\SalesConversationRepository;
use App\AiSales\SalesConversationService;
use App\AiSales\SalesLeadRepository;
use App\AiSales\SalesLeadService;
use App\AiSales\SalesOutreachJobRepository;
use App\AiSales\SalesOutreachPolicy;

require_once('../inc/cors.php');
require_once('../logic/stock_be.php');

header("Content-Type: application/json");
$response = ["success" => false, "message" => "Invalid request."];

try {
	if ($_SERVER["REQUEST_METHOD"] !== "POST") {
		throw new Exception("Method not allowed.");
	}
	$authUser = requireAuth();
	$userId = (int)($authUser["user_id"] ?? 0);
	if ($userId <= 0
		|| (!check_user_permission($userId, "root_access")
			&& !check_user_permission($userId, "system_admin"))) {
		throw new Exception("Permission denied.");
	}
	$input = json_decode(
		file_get_contents("php://input"), true
	);
	if (!is_array($input)) {
		$input = $_POST;
	}
	$companyId = (int)($input["sales_company_id"] ?? 0);
	$contactId = (int)($input["sales_contact_id"] ?? 0);
	$language = isset($input["language"])
		? (string)$input["language"] : null;
	$requestKey = trim((string)($input["request_key"] ?? ''));
	if ($companyId <= 0 || $requestKey === ''
		|| strlen($requestKey) > 128) {
		throw new InvalidArgumentException(
			"sales_company_id and request_key are required."
		);
	}
	$companies = new SalesCompanyRepository();
	$contacts = new SalesContactRepository();
	$company = $companies->findById($companyId);
	if ($company === null) {
		throw new Exception("Sales company not found.");
	}
	$contact = null;
	if ($contactId > 0) {
		$contact = $contacts->findById($contactId);
	} else {
		$result = $contacts->findByCompanyId($companyId);
		foreach ($result["data"] ?? [] as $candidate) {
			if (SalesOutreachPolicy::truthy(
				$candidate["is_primary"] ?? false
			)) {
				$contact = $candidate;
				break;
			}
		}
	}
	if ($contact === null
		|| (int)($contact["sales_company_id"] ?? 0)
			!== $companyId) {
		throw new Exception("Sales contact not found for company.");
	}
	// Internal draft generation: no communication
	// eligibility confirmation is required, accepted or
	// recorded here. The operator confirms explicitly at
	// draft approval; sending revalidates it. Recipient
	// restrictions (verified email provenance, ownership,
	// rejected, do-not-contact, suppression fail-closed)
	// still block generation.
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
		http_response_code(422);
		$response = [
			"success" => false,
			"message" => "Recipient is not eligible for outreach.",
			"data" => [
				"generation_eligible" => false,
				"reasons" => $eligibility["reasons"],
			],
		];
		echo json_encode($response);
		exit;
	}
	// Explicit operator action: lead + conversation are
	// created/reused here, never by qualification/research.
	$leadService = new SalesLeadService(
		new SalesLeadRepository()
	);
	$lead = $leadService->createFromQualifiedCompany(
		$company, $contact, $userId
	);
	$conversationService = new SalesConversationService(
		new SalesConversationRepository()
	);
	$conversation = $conversationService
		->getOrCreateInitialConversation($lead, $contact);
	if (strtoupper((string)($conversation["channel"] ?? ''))
		!== 'EMAIL') {
		throw new RuntimeException(
			"Initial outreach requires an EMAIL conversation."
		);
	}
	$resolvedLanguage = SalesOutreachPolicy::language(
		$language, $contact, $company
	);
	$job = $jobs->enqueue(
		$userId,
		$companyId,
		(int)$conversation["conversation_id"],
		(int)$contact["sales_contact_id"],
		$requestKey,
		[
			"language" => $resolvedLanguage,
			"operator_confirmation" => null,
		]
	);
	http_response_code(202);
	$response = [
		"success" => true,
		"message" => "Outreach generation queued.",
		"data" => [
			"job" => SalesOutreachJobRepository::publicView($job),
			"conversation_id" =>
				(int)$conversation["conversation_id"],
			"sales_contact_id" =>
				(int)$contact["sales_contact_id"],
			"language" => $resolvedLanguage,
			"generation_eligible" => true,
			"confirmation_required_at_approval" => true,
		],
	];
} catch (InvalidArgumentException $e) {
	$response["message"] = $e->getMessage();
} catch (Throwable $e) {
	error_log("[AI Sales] generate outreach failed: "
		. (new ReflectionClass($e))->getShortName());
	$response["message"] =
		"Could not queue outreach generation.";
}
echo json_encode($response);
exit;
