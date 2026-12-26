<?php

namespace App\AiSales;

class SalesCompanyRepository
{
	public function findAll(
		string $search = ''
	): array {
		$where = [];

		if ($search !== '') {
			$where["OR"] = [
				"company_name ILIKE" => "%{$search}%",
				"verified_name ILIKE" => "%{$search}%",
				"country ILIKE" => "%{$search}%",
				"industry ILIKE" => "%{$search}%"
			];
		}

		$result = \select_from(
			"sales_companies",
			[
				"sales_company_id",
				"company_name",
				"website",
				"domain",
				"market",
				"country",
				"country_code",
				"city",
				"industry",
				"language",
				"description",
				"source",
				"source_url",
				"ai_researched",
				"research_status",
				"research_summary",
				"research_inventory_context",
				"research_sources",
				"verified_name",
				"business_activity",
				"research_evidence",
				"research_model",
				"identity_source",
				"manually_verified_fields",
				"researched_at",
				"qualification_status",
				"qualification_score",
				"qualification_level",
				"qualification_reason",
				"qualified_at",
				"qualification_snapshot",
				"qualification_breakdown",
				"contact_readiness_score",
				"evidence_confidence_score",
				"business_fit_score",
				"qualification_model_version",
				"contact_search_status",
				"contact_searched_at",
				"created_by",
				"created_at",
				"updated_at"
			],
			$where,
			[
				"order_by" => "created_at",
				"order_direction" => "DESC",
				"return_type" => "array"
			]
		);

		if (!is_array($result)) {
			throw new \RuntimeException(
				"SalesCompanyRepository expected an array response."
			);
		}

		return $result;
	}


	public function findById(
		int $salesCompanyId
	): ?array {
		$result = \select_from(
			"sales_companies",
			[
				"sales_company_id",
				"company_name",
				"website",
				"domain",
				"market",
				"country",
				"country_code",
				"city",
				"industry",
				"language",
				"description",
				"source",
				"source_url",
				"ai_researched",
				"research_status",
				"research_summary",
				"research_inventory_context",
				"research_sources",
				"verified_name",
				"business_activity",
				"research_evidence",
				"research_model",
				"identity_source",
				"manually_verified_fields",
				"researched_at",
				"qualification_status",
				"qualification_score",
				"qualification_level",
				"qualification_reason",
				"qualified_at",
				"qualification_snapshot",
				"qualification_breakdown",
				"contact_readiness_score",
				"evidence_confidence_score",
				"business_fit_score",
				"qualification_model_version",
				"contact_search_status",
				"contact_searched_at",
			],
			[
				"sales_company_id" =>
					$salesCompanyId
			],
			[
				"fetch_first" => true,
				"return_type" => "array"
			]
		);

		if (!is_array($result)) {
			throw new \RuntimeException(
				"SalesCompanyRepository expected an array response."
			);
		}

		if (
			empty($result["success"]) ||
			empty($result["data"])
		) {
			return null;
		}

		return $result["data"];
	}


	public function findByDomain(
		string $domain
	): ?array {
		$domain =
			strtolower(
				trim(
					$domain
				)
			);

		if ($domain === '') {
			return null;
		}


		$result =
			\select_from(
				"sales_companies",
				[
					"sales_company_id",
					"company_name",
					"verified_name",
					"website",
					"domain",
					"market",
					"country",
					"country_code",
					"city",
					"industry",
					"business_activity",
					"language",
					"description",
					"source",
					"source_url",
					"ai_researched",
					"research_status",
					"identity_source",
					"manually_verified_fields"
				],
				[
					"domain" =>
						$domain
				],
				[
					"fetch_first" =>
						true,

					"return_type" =>
						"array"
				]
			);


		if (!is_array($result)) {
			throw new \RuntimeException(
				"SalesCompanyRepository expected an array response."
			);
		}


		if (
			empty($result["success"]) ||
			empty($result["data"])
		) {
			return null;
		}


		return $result["data"];
	}


	public function create(
		array $data
	): int {
		$result =
			\insert_into(
				"sales_companies",
				$data,
				[
					"id" =>
						"sales_company_id",

					"return_type" =>
						"array"
				]
			);


		if (
			!is_array($result) ||
			empty($result["success"]) ||
			empty($result["id"])
		) {
			throw new \RuntimeException(
				$result["message"]
					?? "Could not create sales company."
			);
		}


		return (int)$result["id"];
	}


	/**
	 * Atomically claim a company for a research run.
	 *
	 * One UPDATE moves the company to RESEARCHING only
	 * when no fresh research run is in progress, so two
	 * concurrent requests for the same company cannot
	 * both start research (and the downstream chain in
	 * the full workflow) and create duplicates. A
	 * RESEARCHING row whose updated_at is older than
	 * five minutes is an abandoned run: the whole
	 * synchronous workflow budget is 52 seconds, so a
	 * live run can never look that old, and claiming it
	 * again is the recovery path after a crash. A
	 * fresh QUALIFYING/SEARCHING downstream stage of
	 * the full workflow also blocks the claim, so a
	 * re-run cannot interleave with it. The
	 * claim stamps updated_at with the database clock,
	 * the same clock the staleness check compares
	 * against. Returns false when another run holds
	 * the company; the caller must not touch its
	 * status in that case.
	 */
	public function claimResearch(
		int $salesCompanyId
	): bool {
		if ($salesCompanyId <= 0) {
			throw new \InvalidArgumentException(
				"Invalid sales company ID."
			);
		}

		global $sql;

		if (!$sql) {
			$sql = \get_pg_connection();
		}

		$result = pg_query_params(
			$sql,
			"UPDATE sales_companies
			SET research_status = 'RESEARCHING',
				research_claim_token = NULL,
				updated_at = CURRENT_TIMESTAMP
			WHERE sales_company_id = $1
			AND (
				(
					research_status IS DISTINCT FROM
						'RESEARCHING'
					AND qualification_status
						IS DISTINCT FROM 'QUALIFYING'
					AND contact_search_status
						IS DISTINCT FROM 'SEARCHING'
				)
				OR updated_at IS NULL
				OR updated_at <
					CURRENT_TIMESTAMP -
						INTERVAL '5 minutes'
			)
			RETURNING sales_company_id",
			[$salesCompanyId]
		);

		if ($result === false) {
			throw new \RuntimeException(
				"Could not claim company research."
			);
		}

		return pg_num_rows($result) === 1;
	}


	public function updateResearch(
		int $salesCompanyId,
		array $data
	): void {
		if ($salesCompanyId <= 0) {
			throw new \InvalidArgumentException(
				"Invalid sales company ID."
			);
		}


		$result =
			\update_table(
				"sales_companies",
				$data,
				[
					"sales_company_id" =>
						$salesCompanyId
				],
				[
					"return_type" =>
						"array"
				]
			);


		if (
			!is_array($result) ||
			empty($result["success"])
		) {
			throw new \RuntimeException(
				"Could not update company research."
			);
		}
	}


	public function updateQualification(
		int $salesCompanyId,
		array $data
	): void {
		if ($salesCompanyId <= 0) {
			throw new \InvalidArgumentException(
				"Invalid sales company ID."
			);
		}


		$result =
			\update_table(
				"sales_companies",
				$data,
				[
					"sales_company_id" =>
						$salesCompanyId
				],
				[
					"return_type" =>
						"array"
				]
			);


		if (
			!is_array($result) ||
			empty($result["success"])
		) {
			throw new \RuntimeException(
				"Could not update company qualification."
			);
		}
	}


	public function updateContactSearch(
		int $salesCompanyId,
		array $data
	): void {
		if ($salesCompanyId <= 0) {
			throw new \InvalidArgumentException(
				"Invalid sales company ID."
			);
		}


		$result =
			\update_table(
				"sales_companies",
				$data,
				[
					"sales_company_id" =>
						$salesCompanyId
				],
				[
					"return_type" =>
						"array"
				]
			);


		if (
			!is_array($result) ||
			empty($result["success"])
		) {
			throw new \RuntimeException(
				"Could not update company contact search."
			);
		}
	}
}