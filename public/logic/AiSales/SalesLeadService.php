<?php

namespace App\AiSales;

class SalesLeadService
{
	private SalesLeadRepository $repository;

	public function __construct(
		SalesLeadRepository $repository
	) {
		$this->repository = $repository;
	}

	public function getLeadsByCompany(
		int $salesCompanyId
	): array {
		if ($salesCompanyId <= 0) {
			throw new \InvalidArgumentException(
				"Invalid sales company ID."
			);
		}

		$result = $this->repository->findByCompanyId(
			$salesCompanyId
		);

		if (
			empty($result["success"]) ||
			empty($result["data"])
		) {
			return [];
		}

		$leads = array_values($result["data"]);

		foreach ($leads as &$lead) {
			$lead["sales_lead_id"] = (int)($lead["sales_lead_id"] ?? 0);
			$lead["sales_company_id"] = (int)($lead["sales_company_id"] ?? 0);
			$primaryContactId = $lead["primary_contact_id"] ?? null;
			$lead["primary_contact_id"] = $primaryContactId !== null
                ? (int)$primaryContactId
                : null;
			$lead["score"] = (int)($lead["score"] ?? 0);
			$lead["stage"] = (string)($lead["stage"] ?? "NEW");
		}

		unset($lead);

		return $leads;
	}


	public function createFromQualifiedCompany(
		array $company,
		array $primaryContact,
		int $userId
	): array {
		$salesCompanyId =
			(int)(
				$company["sales_company_id"]
					?? 0
			);


		if ($salesCompanyId <= 0) {
			throw new \InvalidArgumentException(
				"Invalid sales company ID."
			);
		}


		if ($userId <= 0) {
			throw new \InvalidArgumentException(
				"Invalid user ID."
			);
		}


		$qualificationStatus =
			strtoupper(
				trim(
					(string)(
						$company["qualification_status"]
							?? ''
					)
				)
			);


		if (
			$qualificationStatus !==
				"COMPLETED"
		) {
			throw new \RuntimeException(
				"Company qualification must be completed before creating a sales lead."
			);
		}


		$qualificationLevel =
			strtoupper(
				trim(
					(string)(
						$company["qualification_level"]
							?? ''
					)
				)
			);


		if (
			!in_array(
				$qualificationLevel,
				[
					"MEDIUM",
					"HIGH"
				],
				true
			)
		) {
			throw new \RuntimeException(
				"Company is not qualified for a sales lead."
			);
		}


		$contactSearchStatus =
			strtoupper(
				trim(
					(string)(
						$company["contact_search_status"]
							?? ''
					)
				)
			);


		if (
			$contactSearchStatus !==
				"COMPLETED"
		) {
			throw new \RuntimeException(
				"Contact search must be completed before creating a sales lead."
			);
		}


		$primaryContactId =
			(int)(
				$primaryContact["sales_contact_id"]
					?? 0
			);


		if ($primaryContactId <= 0) {
			throw new \InvalidArgumentException(
				"Valid primary contact is required."
			);
		}


		$isPrimary =
			$this->isDatabaseTrue(
				$primaryContact["is_primary"]
					?? false
			);


		if (!$isPrimary) {
			throw new \InvalidArgumentException(
				"Primary sales contact is required."
			);
		}


		$existingResult =
			$this->repository->findByCompanyId(
				$salesCompanyId
			);


		if (
			!empty($existingResult["success"]) &&
			!empty($existingResult["data"])
		) {
			$existingLead =
				array_values(
					$existingResult["data"]
				)[0];


			return [
				"sales_lead_id" =>
					(int)(
						$existingLead["sales_lead_id"]
							?? 0
					),

				"primary_contact_id" =>
					isset($existingLead["primary_contact_id"])
						? (int)$existingLead["primary_contact_id"]
						: null,

				"created" =>
					false
			];
		}


		$score =
			(int)(
				$company["qualification_score"]
					?? 0
			);


		if (
			$score < 0 ||
			$score > 100
		) {
			throw new \InvalidArgumentException(
				"Invalid qualification score."
			);
		}


		$scoreReason =
			trim(
				(string)(
					$company["qualification_reason"]
						?? ''
				)
			);


		if ($scoreReason === '') {
			throw new \InvalidArgumentException(
				"Qualification reason is required."
			);
		}


		$salesLeadId =
			$this->repository->create(
				[
					"sales_company_id" =>
						$salesCompanyId,

					"primary_contact_id" =>
						$primaryContactId,

					"market" =>
						$this->nullableString(
							$company["market"]
								?? null
						),

					"country" =>
						$this->nullableString(
							$company["country"]
								?? null
						),

					"language" =>
						$this->nullableString(
							$company["language"]
								?? null
						),

					"stage" =>
						"NEW",

					"score" =>
						$score,

					"score_reason" =>
						$scoreReason,

					"source" =>
						"AI",

					"next_action" =>
						"Review first outreach",

					"ai_summary" =>
						$this->nullableString(
							$company["research_summary"]
								?? null
						),

					"created_by" =>
						$userId
				]
			);


		return [
			"sales_lead_id" =>
				$salesLeadId,

			"primary_contact_id" =>
				$primaryContactId,

			"created" =>
				true
		];
	}


	/**
	 * Lead for an initial outreach to a selected recipient.
	 * Four identities stay separate: the company primary
	 * contact, the lead primary contact, the selected
	 * recipient and the conversation contact/channel. The
	 * recipient does not need to be primary and is never
	 * promoted to primary; an existing lead (and its
	 * primary) is reused untouched, and a new lead records
	 * the company primary contact when one exists, or no
	 * primary at all. Company prerequisites are the
	 * canonical generation prerequisites, so a recipient
	 * shown eligible is never rejected here by a hidden
	 * rule.
	 *
	 * @return array{sales_lead_id:int,
	 *   primary_contact_id:?int,created:bool}
	 */
	public function ensureLeadForOutreach(
		array $company,
		array $recipientContact,
		?array $companyPrimaryContact,
		int $userId
	): array {
		$salesCompanyId = (int)(
			$company["sales_company_id"] ?? 0
		);
		if ($salesCompanyId <= 0) {
			throw new \InvalidArgumentException(
				"Invalid sales company ID."
			);
		}
		if ($userId <= 0) {
			throw new \InvalidArgumentException(
				"Invalid user ID."
			);
		}
		$recipientId = (int)(
			$recipientContact["sales_contact_id"] ?? 0
		);
		if ($recipientId <= 0
			|| (int)($recipientContact["sales_company_id"] ?? 0)
				!== $salesCompanyId) {
			throw new \InvalidArgumentException(
				"Sales contact does not belong to sales company."
			);
		}
		$primaryContactId = null;
		if ($companyPrimaryContact !== null) {
			$primaryContactId = (int)(
				$companyPrimaryContact["sales_contact_id"] ?? 0
			);
			if ($primaryContactId <= 0
				|| (int)(
					$companyPrimaryContact["sales_company_id"]
						?? 0
				) !== $salesCompanyId
				|| !$this->isDatabaseTrue(
					$companyPrimaryContact["is_primary"] ?? false
				)) {
				throw new \InvalidArgumentException(
					"Company primary contact is invalid."
				);
			}
		}
		$prerequisites =
			SalesOutreachPolicy::companyPrerequisiteReasons(
				$company
			);
		if ($prerequisites !== []) {
			throw new \RuntimeException(
				"OUTREACH_INELIGIBLE: "
				. implode(",", $prerequisites)
			);
		}
		$existingResult = $this->repository->findByCompanyId(
			$salesCompanyId
		);
		if (!empty($existingResult["success"])
			&& !empty($existingResult["data"])) {
			$existingLead = array_values(
				$existingResult["data"]
			)[0];
			return [
				"sales_lead_id" => (int)(
					$existingLead["sales_lead_id"] ?? 0
				),
				"primary_contact_id" =>
					isset($existingLead["primary_contact_id"])
						? (int)$existingLead["primary_contact_id"]
						: null,
				"created" => false,
			];
		}
		$salesLeadId = $this->repository->create([
			"sales_company_id" => $salesCompanyId,
			"primary_contact_id" => $primaryContactId,
			"market" => $this->nullableString(
				$company["market"] ?? null
			),
			"country" => $this->nullableString(
				$company["country"] ?? null
			),
			"language" => $this->nullableString(
				$company["language"] ?? null
			),
			"stage" => "NEW",
			"score" => (int)($company["qualification_score"] ?? 0),
			"score_reason" => trim((string)(
				$company["qualification_reason"] ?? ''
			)),
			"source" => "AI",
			"next_action" => "Review first outreach",
			"ai_summary" => $this->nullableString(
				$company["research_summary"] ?? null
			),
			"created_by" => $userId,
		]);
		return [
			"sales_lead_id" => $salesLeadId,
			"primary_contact_id" => $primaryContactId,
			"created" => true,
		];
	}


	private function nullableString(
		mixed $value
	): ?string {
		if ($value === null) {
			return null;
		}


		$value =
			trim(
				(string)$value
			);


		return
			$value !== ''
				? $value
				: null;
	}


	private function isDatabaseTrue(
		mixed $value
	): bool {
		return
			$value === true ||
			$value === "t" ||
			$value === 1 ||
			$value === "1";
	}
}