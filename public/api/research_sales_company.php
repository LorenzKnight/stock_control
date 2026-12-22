<?php

use App\AiSales\AiSalesAgentClient;
use App\AiSales\AiSalesAgentTimeoutException;
use App\AiSales\AiSalesWorkflowBudget;
use App\AiSales\SalesCompanyRepository;
use App\AiSales\SalesCompanyService;
use App\AiSales\SalesContactRepository;
use App\AiSales\SalesContactService;
use App\AiSales\SalesLeadRepository;
use App\AiSales\SalesLeadService;
use App\AiSales\SalesConversationRepository;
use App\AiSales\SalesConversationService;
use App\AiSales\SalesMessageRepository;
use App\AiSales\SalesMessageService;

require_once('../inc/cors.php');
require_once('../logic/stock_be.php');

header("Content-Type: application/json");


$response = [
	"success" => false,
	"message" => "Invalid request."
];


// One global budget for the whole synchronous workflow:
// research (Python <= 28s, client 32s) plus qualification,
// contacts and outreach must answer inside 52s, well under
// the 60s browser/proxy window. Downstream stages only get
// the time actually left; a stage whose minimum slice no
// longer fits is deferred with its status untouched, never
// marked failed for running out of budget.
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

	// Research-only mode re-runs the verified research
	// for an existing prospect without automatically
	// starting qualification, contact search, lead
	// creation or outreach, so existing scores,
	// contacts, leads, conversations and messages are
	// preserved untouched. Absent means the legacy
	// full workflow (new prospect); a present value
	// must be a real boolean.
	if (
		array_key_exists("research_only", $input) &&
		!is_bool($input["research_only"])
	) {
		throw new InvalidArgumentException(
			"Invalid research_only flag."
		);
	}

	$researchOnly =
		($input["research_only"] ?? false) === true;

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


		// Insufficient evidence never starts the
		// qualification, contact, lead or outreach chain;
		// prior scores and contacts stay untouched.
		// Research-only re-runs skip the chain for every
		// outcome, including COMPLETED.
		if (
			!$researchOnly &&
			$researchOutcome !==
				"INSUFFICIENT_EVIDENCE"
		) {
			$previousQualificationStatus = null;

			$previousContactSearchStatus = null;

			$qualificationStarted = false;

			$contactSearchStarted = false;

        try {
            $researchedCompany = $repository->findById(
				$salesCompanyId
			);

            if ($researchedCompany === null) {
                throw new RuntimeException(
                    "Could not reload researched company."
                );
            }

			$previousQualificationStatus =
				$researchedCompany[
					"qualification_status"
				] ?? null;

			$previousContactSearchStatus =
				$researchedCompany[
					"contact_search_status"
				] ?? null;

			$qualificationTimeout =
				$budget->timeoutFor(
					"qualification"
				);

			if ($qualificationTimeout === null) {
				// Deferred, not failed: qualification
				// status stays as it was and the stage
				// can be retried on its own endpoint.
				throw new AiSalesAgentTimeoutException(
					"Qualification deferred: workflow budget exhausted."
				);
			}

            $service->markQualifying(
                $salesCompanyId
            );

			$qualificationStarted = true;

            $qualification = $client->qualifyCompany(
				$researchedCompany,
				$qualificationTimeout
			);

            $service->completeQualification(
                $salesCompanyId,
                $qualification
            );

			$qualificationLevel = strtoupper(trim((string)($qualification["level"] ?? '')));

			if (
				in_array(
					$qualificationLevel,
					[
						"MEDIUM",
						"HIGH"
					],
					true
				)
			) {
				try {
					$contactRepository = new SalesContactRepository();

					$contactService = new SalesContactService(
						$contactRepository
					);

					$contactTimeout =
						$budget->timeoutFor(
							"contacts"
						);

					if ($contactTimeout === null) {
						throw new AiSalesAgentTimeoutException(
							"Contact search deferred: workflow budget exhausted."
						);
					}

					$service->markContactSearching(
						$salesCompanyId
					);

					$contactSearchStarted = true;

					$contactSearch = $client->findCompanyContacts(
						$researchedCompany,
						$contactTimeout
					);

					$contacts = $contactSearch["contacts"] ?? [];

					if (!is_array($contacts)) {
						throw new RuntimeException(
							"Invalid contact search response."
						);
					}


					$createdContacts = $contactService->saveFoundContacts(
						$salesCompanyId,
						$contacts,
						$userId
					);

					$contactsFound =
						!empty(
							$contacts
						);


					$service->completeContactSearch(
						$salesCompanyId,
						$contactsFound
					);

					if ($contactsFound) {
						try {
							$primaryContact = $contactService->getPrimaryContactByCompany(
								$salesCompanyId
							);

							if ($primaryContact === null) {
								throw new RuntimeException(
									"No primary contact was found for sales lead creation."
								);
							}

							$leadCompany = $repository->findById(
								$salesCompanyId
							);

							if ($leadCompany === null) {
								throw new RuntimeException(
									"Could not reload company for sales lead creation."
								);
							}


							$leadRepository = new SalesLeadRepository();

							$leadService = new SalesLeadService(
								$leadRepository
							);


							$lead = $leadService->createFromQualifiedCompany(
								$leadCompany,
								$primaryContact,
								$userId
							);

							$leadId = (int)($lead["sales_lead_id"] ?? 0);


							if ($leadId <= 0) {
								throw new RuntimeException(
									"Invalid sales lead ID after lead creation."
								);
							}


							$leadRecord = $leadRepository->findById(
								$leadId
							);


							if ($leadRecord === null) {
								throw new RuntimeException(
									"Could not reload sales lead for initial outreach."
								);
							}


							$conversationRepository = new SalesConversationRepository();

							$conversationService = new SalesConversationService(
								$conversationRepository
							);


							$conversation = $conversationService->getOrCreateInitialConversation(
								$leadRecord,
								$primaryContact
							);


							$conversationId = (int)($conversation["conversation_id"] ?? 0);

							if ($conversationId <= 0) {
								throw new RuntimeException(
									"Invalid sales conversation ID."
								);
							}


							$messageRepository = new SalesMessageRepository();

							$messageService = new SalesMessageService(
								$messageRepository,
								$conversationRepository,
								$leadRepository,
								$repository,
								$contactRepository,
								$client
							);


							$outreachTimeout =
								$budget->timeoutFor(
									"outreach"
								);

							if ($outreachTimeout === null) {
								// Lead and conversation exist;
								// only the draft generation is
								// deferred to a later request.
								$deferredStages[] =
									"outreach";

							} else {
								$outreach = $messageService->generateFirstOutreach(
									$conversationId,
									$outreachTimeout
								);
							}

						} catch (Throwable $leadError) {
							if (
								$leadError instanceof
									AiSalesAgentTimeoutException
							) {
								$deferredStages[] =
									"outreach";
							}

							error_log(
								"AI Sales automatic lead creation failed: " .
									$leadError->getMessage()
							);
						}
					}

				} catch (Throwable $contactError) {
					error_log(
						"AI Sales automatic contact search failed: " .
							$contactError->getMessage()
					);


					try {
						if (
							$contactError instanceof
								AiSalesAgentTimeoutException
						) {
							$deferredStages[] =
								"contacts";

							$deferredStages[] =
								"outreach";

							if ($contactSearchStarted) {
								$service->deferContactSearch(
									$salesCompanyId,
									$previousContactSearchStatus
								);
							}

						} else {
							$service->markContactSearchFailed(
								$salesCompanyId
							);
						}

					} catch (Throwable $statusError) {
						error_log(
							"Could not update company contact search status: " .
								$statusError->getMessage()
						);
					}
				}
			} else {
				try {
					$service->markContactSearchSkipped(
						$salesCompanyId
					);
				} catch (Throwable $contactStatusError) {
					error_log(
						"Could not mark company contact search as skipped: " .
							$contactStatusError->getMessage()
					);
				}
			}

        } catch (Throwable $qualificationError) {
            error_log(
                "AI Sales company qualification failed: " .
                    $qualificationError->getMessage()
            );


            try {
				if (
					$qualificationError instanceof
						AiSalesAgentTimeoutException
				) {
					$deferredStages[] =
						"qualification";

					$deferredStages[] =
						"contacts";

					$deferredStages[] =
						"outreach";

					if ($qualificationStarted) {
						$service->deferQualification(
							$salesCompanyId,
							$previousQualificationStatus
						);
					}

				} else {
	                $service->markQualificationFailed(
	                    $salesCompanyId
	                );
				}

            } catch (Throwable $statusError) {
                error_log(
                    "Could not update company qualification status: " .
                        $statusError->getMessage()
                );
            }
        }
		}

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