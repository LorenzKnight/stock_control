<?php

use App\AiSales\AiSalesAgentClient;
use App\AiSales\AiSalesAgentTimeoutException;
use App\AiSales\AiSalesWorkflowBudget;
use App\AiSales\SalesCompanyRepository;
use App\AiSales\SalesCompanyService;

require_once('../inc/cors.php');
require_once('../logic/stock_be.php');

header("Content-Type: application/json");


$response = [
	"success" => false,
	"message" => "Invalid request."
];


// Research only (Phase 3): this endpoint never starts
// qualification, contact discovery, lead creation,
// conversation or outreach. Those are explicit separate
// actions; qualification is the deterministic
// SalesQualificationService via qualify_sales_company.php.
// The budget covers the synchronous research call only.
$budget = new AiSalesWorkflowBudget();

$deferredStages = [];


try {
	if ($_SERVER["REQUEST_METHOD"] !== "POST") {
		throw new Exception(
			"Method not allowed."
		);
	}

	$authUser = requireAuth();
	$userId = (int)($authUser["user_id"] ?? 0);

	if ($userId <= 0) {
		throw new Exception(
			"Unauthorized access."
		);
	}


	$hasRootAccess =
		check_user_permission(
			$userId,
			"root_access"
		);

	$hasSystemAdminAccess =
		check_user_permission(
			$userId,
			"system_admin"
		);


	if (
		!$hasRootAccess &&
		!$hasSystemAdminAccess
	) {
		throw new Exception(
			"Permission denied."
		);
	}


	$input =
		json_decode(
			file_get_contents(
				'php://input'
			),
			true
		);

	if (!is_array($input)) {
		throw new InvalidArgumentException(
			"Invalid JSON input."
		);
	}

	$salesCompanyId = (int)($input["sales_company_id"] ?? 0);

	// Research is always research-only, for new and
	// existing prospects alike: qualification, contact
	// discovery, leads, conversations and outreach are
	// explicit separate actions and are never chained
	// here, so existing scores, contacts, leads,
	// conversations and messages are preserved
	// untouched. The legacy research_only flag is still
	// accepted (and must be a real boolean when present)
	// so old clients keep working, but false no longer
	// re-enables any downstream chain.
	if (
		array_key_exists("research_only", $input) &&
		!is_bool($input["research_only"])
	) {
		throw new InvalidArgumentException(
			"Invalid research_only flag."
		);
	}

	$researchOnly = true;

	if ($salesCompanyId <= 0) {
		throw new InvalidArgumentException(
			"Invalid sales company ID."
		);
	}

	$repository = new SalesCompanyRepository();

	$service = new SalesCompanyService(
		$repository
	);


	$company = $repository->findById(
		$salesCompanyId
	);

	if ($company === null) {
		throw new RuntimeException(
			"Sales company not found."
		);
	}

	$researchTimeout =
		$budget->timeoutFor(
			"research"
		);

	if ($researchTimeout === null) {
		throw new RuntimeException(
			"Research workflow budget exhausted before research could start."
		);
	}

	// Atomic claim: a second concurrent request for
	// the same company is rejected here, before any
	// status change, so it cannot mark the running
	// research as failed or duplicate downstream
	// records. Re-running a COMPLETED, FAILED or
	// INSUFFICIENT_EVIDENCE prospect claims the same
	// row; no new prospect is created.
	if (
		!$service->claimResearchRun(
			$salesCompanyId
		)
	) {
		throw new RuntimeException(
			"Company research is already in progress for this company."
		);
	}


	try {
		// Re-read after the claim so manual identity
		// corrections and historical evidence saved
		// since the first read are the ones preserved
		// by completeResearch().
		$company = $repository->findById(
			$salesCompanyId
		);

		if ($company === null) {
			throw new RuntimeException(
				"Sales company not found."
			);
		}

		$client = new AiSalesAgentClient();

		$research = $client->researchCompany(
			$company,
			$researchTimeout
		);


		$service->completeResearch(
			$salesCompanyId,
			$company,
			$research
		);

		$qualification = null;
		$contactSearch = null;
		$createdContacts = [];
		$lead = null;
		$conversation = null;
		$outreach = null;
		$researchOutcome = strtoupper(
			trim(
				(string)(
					$research["outcome"]
					?? $research["status"]
					?? "COMPLETED"
				)
			)
		);
	} catch (Throwable $e) {
        error_log(
            "AI Sales company research failed: " .
            $e->getMessage()
        );

		try {
			$service->markResearchFailed(
				$salesCompanyId
			);

		} catch (Throwable $statusError) {
			error_log(
				"Could not mark company research as failed: " .
				$statusError->getMessage()
			);
		}

		throw $e;
	}


	try {
		log_activity(
			$userId,
			"research_sales_company",
			"AI researched sales company: " .
				($company["company_name"] ?? ''),
			"sales_companies",
			$salesCompanyId
		);

	} catch (Throwable $e) {
		error_log(
			"Could not log AI Sales company research: " .
				$e->getMessage()
		);
	}


	$response = [
		"success" => true,
		"message" =>
			$researchOutcome ===
				"INSUFFICIENT_EVIDENCE"
				? "Company research finished with insufficient evidence."
				: "Company researched successfully.",
		"data" =>
			[
				"sales_company_id" => $salesCompanyId,
				"research_only" => $researchOnly,
				"research_outcome" => $researchOutcome,
				"research" => $research,
                "qualification" => $qualification,
				"contact_search" => $contactSearch,
				"contacts_created" => count($createdContacts),
				"lead" => $lead,
				"conversation" => $conversation,
				"outreach" => $outreach,
				"deferred_stages" =>
					array_values(
						array_unique(
							$deferredStages
						)
					)
			]
	];

} catch (Throwable $e) {
	$response["message"] =
			$e->getMessage();
}


echo json_encode(
	$response,
	JSON_UNESCAPED_UNICODE |
	JSON_UNESCAPED_SLASHES
);

exit;