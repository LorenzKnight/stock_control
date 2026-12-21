<?php

namespace App\AiSales;

class SalesCompanyService
{
	private SalesCompanyRepository $repository;


	public function __construct(
		SalesCompanyRepository $repository
	) {
		$this->repository =
			$repository;
	}


	public function getCompanies(
		string $search = ''
	): array {
		$search =
			trim(
				$search
			);

		$result =
			$this->repository->findAll(
				$search
			);

		if (
			empty($result["success"]) ||
			empty($result["data"])
		) {
			return [];
		}

		return array_values(
			$result["data"]
		);
	}


	public function createProspect(
		array $company,
		int $userId,
		?string $market = null,
		?string $language = null
	): array {
		if ($userId <= 0) {
			throw new \InvalidArgumentException(
				"Invalid user ID."
			);
		}


		$companyName =
			trim(
				(string)(
					$company["name"] ?? ''
				)
			);

		if ($companyName === '') {
			throw new \InvalidArgumentException(
				"Company name is required."
			);
		}


		$website =
			$this->nullableString(
				$company["website"] ?? null
			);


		$domain =
			strtolower(
				trim(
					(string)(
						$company["domain"] ?? ''
					)
				)
			);

		$domain =
			preg_replace(
				'/^www\./i',
				'',
				$domain
			) ?? $domain;


		if (
			$domain === '' &&
			$website !== null
		) {
			$host =
				parse_url(
					$website,
					PHP_URL_HOST
				);

			if (is_string($host)) {
				$domain =
					strtolower(
						trim(
							$host
						)
					);

				$domain =
					preg_replace(
						'/^www\./i',
						'',
						$domain
					) ?? $domain;
			}
		}


		if ($domain === '') {
			throw new \InvalidArgumentException(
				"Company domain is required."
			);
		}


		$existingCompany =
			$this->repository->findByDomain(
				$domain
			);


		if ($existingCompany !== null) {
			return [
				"sales_company_id" =>
					(int)$existingCompany[
						"sales_company_id"
					],

				"created" =>
					false,

				"company_name" =>
					$existingCompany[
						"company_name"
					] ?? $companyName,

				"domain" =>
					$domain
			];
		}


		$sourceType =
			strtoupper(
				trim(
					(string)(
						$company["source_type"]
						?? "DISCOVERY"
					)
				)
			);


		$source =
			$sourceType === "SUGGESTION"
				? "MANUAL"
				: "WEB";


		$salesCompanyId =
			$this->repository->create(
				[
					"company_name" =>
						$companyName,

					"website" =>
						$website,

					"domain" =>
						$domain,

					"market" =>
						$this->nullableString(
							$market
						),

					"country" =>
						$this->nullableString(
							$company["country"]
								?? null
						),

					"city" =>
						$this->nullableString(
							$company["city"]
								?? null
						),

					"industry" =>
						$this->nullableString(
							$company["industry"]
								?? null
						),

					"language" =>
						$this->nullableString(
							$language
						),

					"description" =>
						$this->nullableString(
							$company["source_text"]
								?? null
						),

					"source" =>
						$source,

					"source_url" =>
						$this->nullableString(
							$company["source_url"]
								?? null
						),

					"ai_researched" =>
						false,

					"research_status" =>
						"PENDING",

					"created_by" =>
						$userId
				]
			);


		return [
			"sales_company_id" =>
				$salesCompanyId,

			"created" =>
				true,

			"company_name" =>
				$companyName,

			"domain" =>
				$domain
		];
	}


	private function nullableString(
		mixed $value
	): ?string {
		if (
			$value === null ||
			!is_scalar($value)
		) {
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


	public function markResearching(
		int $salesCompanyId
	): void {
		$this->repository->updateResearch(
			$salesCompanyId,
			[
				"research_status" =>
					"RESEARCHING",

				"updated_at" =>
					date(
						"Y-m-d H:i:s"
					)
			]
		);
	}


	/**
	 * Persist a research outcome.
	 *
	 * COMPLETED stores the verified identity, summary and
	 * evidence, except that fields a human verified manually
	 * (manually_verified_fields) and an already verified
	 * identity facing weaker external data (no verified_name
	 * in the new research) are never overwritten, and null
	 * research values never erase existing data.
	 *
	 * INSUFFICIENT_EVIDENCE only records the outcome, the
	 * evidence/unknowns and the model: the prior summary,
	 * identity, qualification scores and contacts stay as
	 * they were.
	 */
	public function completeResearch(
		int $salesCompanyId,
		array $company,
		array $research
	): void {
		$outcome =
			$this->researchOutcome(
				$research
			);

		$summary =
			$this->nullableString(
				$research["summary"] ?? null
			);

		if (
			$outcome === "COMPLETED" &&
			$summary === null
		) {
			throw new \InvalidArgumentException(
				"Research summary is required."
			);
		}


		$evidenceJson =
			$this->researchEvidenceJson(
				$company,
				$research
			);

		$model =
			$this->nullableString(
				$research["model"] ?? null
			) ??
			$this->nullableString(
				$company["research_model"] ?? null
			);

		$now =
			date(
				"Y-m-d H:i:s"
			);


		if ($outcome === "INSUFFICIENT_EVIDENCE") {
			$this->repository->updateResearch(
				$salesCompanyId,
				[
					"research_status" =>
						"INSUFFICIENT_EVIDENCE",

					"research_evidence" =>
						$evidenceJson,

					"research_model" =>
						$model,

					"updated_at" =>
						$now
				]
			);

			return;
		}


		$sources =
			$research["sources"] ?? [];

		if (!is_array($sources)) {
			$sources = [];
		}

		$encodedSources =
			$this->encodeJson(
				array_values(
					$sources
				),
				"Could not encode company research sources."
			);


		$identity =
			$this->resolveResearchIdentity(
				$company,
				$research
			);


		$this->repository->updateResearch(
			$salesCompanyId,
			[
				"verified_name" =>
					$identity["verified_name"],

				"country" =>
					$identity["country"],

				"country_code" =>
					$identity["country_code"],

				"city" =>
					$identity["city"],

				"industry" =>
					$identity["industry"],

				"business_activity" =>
					$identity["business_activity"],

				"language" =>
					$identity["language"],

				"description" =>
					$identity["description"],

				"identity_source" =>
					$identity["identity_source"],

				"research_summary" =>
					$summary,

				"research_inventory_context" =>
					$this->nullableString(
						$research["inventory_context"]
							?? null
					) ??
					$this->nullableString(
						$company[
							"research_inventory_context"
						] ?? null
					),

				"research_sources" =>
					$encodedSources,

				"research_evidence" =>
					$evidenceJson,

				"research_model" =>
					$model,

				"research_status" =>
					"COMPLETED",

				"ai_researched" =>
					true,

				"researched_at" =>
					$now,

				"updated_at" =>
					$now
			]
		);
	}


	private function researchOutcome(
		array $research
	): string {
		$outcome =
			$research["outcome"]
			?? $research["status"]
			?? null;

		if ($outcome === null) {
			return "COMPLETED";
		}

		if (!is_string($outcome)) {
			throw new \InvalidArgumentException(
				"Invalid research outcome."
			);
		}

		$outcome =
			strtoupper(
				trim(
					$outcome
				)
			);

		if ($outcome === "VERIFIED") {
			$outcome = "COMPLETED";
		}

		if (
			!in_array(
				$outcome,
				[
					"COMPLETED",
					"INSUFFICIENT_EVIDENCE"
				],
				true
			)
		) {
			throw new \InvalidArgumentException(
				"Invalid research outcome."
			);
		}

		return $outcome;
	}


	private function manuallyVerifiedFields(
		array $company
	): array {
		$fields =
			$company["manually_verified_fields"]
			?? [];

		if (is_string($fields)) {
			$decoded =
				json_decode(
					$fields,
					true
				);

			$fields =
				is_array($decoded)
					? $decoded
					: [];
		}

		if (!is_array($fields)) {
			return [];
		}

		$normalized = [];

		foreach ($fields as $field) {
			if (is_string($field)) {
				$field =
					trim(
						$field
					);

				if ($field !== '') {
					$normalized[] = $field;
				}
			}
		}

		return $normalized;
	}


	private function resolveResearchIdentity(
		array $company,
		array $research
	): array {
		$manualFields =
			$this->manuallyVerifiedFields(
				$company
			);

		$existingVerifiedName =
			$this->nullableString(
				$company["verified_name"] ?? null
			);

		$incomingVerifiedName =
			$this->nullableString(
				$research["verified_name"] ?? null
			);

		// An identity already backed by a verified name is
		// stronger than external research that could not
		// verify a name: keep the existing identity fields.
		$preserveVerifiedIdentity =
			$existingVerifiedName !== null &&
			$incomingVerifiedName === null;


		$identityFields = [
			"verified_name",
			"country",
			"country_code",
			"city",
			"industry",
			"business_activity",
			"language",
			"description"
		];

		$identity = [];

		foreach ($identityFields as $field) {
			$existing =
				$this->nullableString(
					$company[$field] ?? null
				);

			if (
				$preserveVerifiedIdentity ||
				in_array(
					$field,
					$manualFields,
					true
				)
			) {
				$identity[$field] =
					$existing;

				continue;
			}

			$identity[$field] =
				$this->nullableString(
					$research[$field] ?? null
				) ??
				$existing;
		}


		$existingSource =
			$this->nullableString(
				$company["identity_source"] ?? null
			);

		if ($existingSource !== null) {
			$existingSource =
				strtoupper(
					$existingSource
				);
		}

		if (
			$existingSource === "MANUAL" ||
			!empty($manualFields)
		) {
			$identitySource = "MANUAL";

		} elseif ($incomingVerifiedName !== null) {
			$identitySource = "VERIFIED";

		} elseif ($existingVerifiedName !== null) {
			$identitySource =
				$existingSource ?? "VERIFIED";

		} else {
			$identitySource = null;

			foreach ($identityFields as $field) {
				if ($identity[$field] !== null) {
					$identitySource = "INFERRED";

					break;
				}
			}
		}

		$identity["identity_source"] =
			$identitySource;

		return $identity;
	}


	private function researchEvidenceJson(
		array $company,
		array $research
	): ?string {
		$hasEvidenceData =
			array_key_exists(
				"claims",
				$research
			) ||
			array_key_exists(
				"unknowns",
				$research
			) ||
			array_key_exists(
				"evidence",
				$research
			);

		if (!$hasEvidenceData) {
			// Legacy research payloads carry no evidence;
			// keep whatever evidence is already stored.
			$existing =
				$company["research_evidence"]
				?? null;

			if (is_string($existing)) {
				return $existing;
			}

			if (is_array($existing)) {
				return $this->encodeJson(
					$existing,
					"Could not encode company research evidence."
				);
			}

			return null;
		}

		$claims =
			$research["claims"] ?? [];

		$unknowns =
			$research["unknowns"] ?? [];

		$evidence =
			$research["evidence"] ?? [];

		return $this->encodeJson(
			[
				"claims" =>
					is_array($claims)
						? array_values(
							$claims
						)
						: [],

				"unknowns" =>
					is_array($unknowns)
						? array_values(
							$unknowns
						)
						: [],

				"evidence" =>
					is_array($evidence)
						? array_values(
							$evidence
						)
						: []
			],
			"Could not encode company research evidence."
		);
	}


	private function encodeJson(
		array $value,
		string $errorMessage
	): string {
		$encoded =
			json_encode(
				$value,
				JSON_UNESCAPED_UNICODE |
				JSON_UNESCAPED_SLASHES
			);

		if ($encoded === false) {
			throw new \RuntimeException(
				$errorMessage
			);
		}

		return $encoded;
	}


	public function markResearchFailed(
		int $salesCompanyId
	): void {
		$this->repository->updateResearch(
			$salesCompanyId,
			[
				"research_status" =>
					"FAILED",

				"ai_researched" =>
					false,

				"updated_at" =>
					date(
						"Y-m-d H:i:s"
					)
			]
		);
	}


	public function markQualifying(
		int $salesCompanyId
	): void {
		$this->repository->updateQualification(
			$salesCompanyId,
			[
				"qualification_status" =>
					"QUALIFYING",

				"updated_at" =>
					date(
						"Y-m-d H:i:s"
					)
			]
		);
	}


	public function completeQualification(
		int $salesCompanyId,
		array $qualification
	): void {
		$score =
			(int)(
				$qualification["score"] ?? -1
			);

		$level =
			strtoupper(
				trim(
					(string)(
						$qualification["level"] ?? ''
					)
				)
			);

		$reason =
			trim(
				(string)(
					$qualification["reason"] ?? ''
				)
			);


		if (
			$score < 0 ||
			$score > 100
		) {
			throw new \InvalidArgumentException(
				"Invalid qualification score."
			);
		}

		if (
			!in_array(
				$level,
				[
					"LOW",
					"MEDIUM",
					"HIGH"
				],
				true
			)
		) {
			throw new \InvalidArgumentException(
				"Invalid qualification level."
			);
		}

		if ($reason === '') {
			throw new \InvalidArgumentException(
				"Qualification reason is required."
			);
		}


		$qualifiedAt =
			date(
				"Y-m-d H:i:s"
			);


		$this->repository->updateQualification(
			$salesCompanyId,
			[
				"qualification_score" =>
					$score,

				"qualification_level" =>
					$level,

				"qualification_reason" =>
					$reason,

				"qualification_status" =>
					"COMPLETED",

				"qualified_at" =>
					$qualifiedAt,

				"updated_at" =>
					$qualifiedAt
			]
		);
	}


	public function markQualificationFailed(
		int $salesCompanyId
	): void {
		$this->repository->updateQualification(
			$salesCompanyId,
			[
				"qualification_status" =>
					"FAILED",

				"updated_at" =>
					date(
						"Y-m-d H:i:s"
					)
			]
		);
	}


	public function markContactSearching(
		int $salesCompanyId
	): void {
		$this->repository->updateContactSearch(
			$salesCompanyId,
			[
				"contact_search_status" =>
					"SEARCHING",

				"updated_at" =>
					date(
						"Y-m-d H:i:s"
					)
			]
		);
	}


	public function completeContactSearch(
		int $salesCompanyId,
		bool $contactsFound
	): void {
		$searchedAt =
			date(
				"Y-m-d H:i:s"
			);


		$this->repository->updateContactSearch(
			$salesCompanyId,
			[
				"contact_search_status" =>
					$contactsFound
						? "COMPLETED"
						: "NOT_FOUND",

				"contact_searched_at" =>
					$searchedAt,

				"updated_at" =>
					$searchedAt
			]
		);
	}


	public function markContactSearchFailed(
		int $salesCompanyId
	): void {
		$this->repository->updateContactSearch(
			$salesCompanyId,
			[
				"contact_search_status" =>
					"FAILED",

				"updated_at" =>
					date(
						"Y-m-d H:i:s"
					)
			]
		);
	}


	public function markContactSearchSkipped(
		int $salesCompanyId
	): void {
		$this->repository->updateContactSearch(
			$salesCompanyId,
			[
				"contact_search_status" =>
					"SKIPPED",

				"updated_at" =>
					date(
						"Y-m-d H:i:s"
					)
			]
		);
	}
}