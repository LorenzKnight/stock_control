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

		return array_map(
			fn (array $company): array =>
				$this->enrichCompany($company),
			array_values(
				$result["data"]
			)
		);
	}


	/** Flat identity values of a company row, canonical keys. */
	private function flatValues(array $company): array
	{
		$values = [];
		foreach (array_keys(self::IDENTITY_FIELDS) as $field) {
			$values[$field] =
				$this->nullableString($company[$field] ?? null);
		}
		return $values;
	}


	/** Flat identity values of a research payload (aliases folded). */
	private function researchFlatValues(array $research): array
	{
		$aliases = [
			"country" => ["country", "verified_country"],
			"country_code" => ["country_code", "verified_country_code"],
			"city" => ["city", "verified_city"],
			"industry" => ["industry", "verified_industry"],
			"business_activity" => [
				"business_activity", "verified_activity",
				"verified_business_activity", "activity"
			],
			"language" => ["language", "verified_language"],
			"description" => ["description", "verified_description"]
		];
		$values = [];
		foreach (array_keys(self::IDENTITY_FIELDS) as $field) {
			$values[$field] = null;
			foreach ($aliases[$field] ?? [$field] as $alias) {
				$value = $this->nullableString($research[$alias] ?? null);
				if ($value !== null) {
					$values[$field] = $value;
					break;
				}
			}
		}
		return $values;
	}


	/**
	 * Read-side identity consistency: persisted evidence is
	 * reconciled (identity_fields + claims + columns) so rows
	 * written before the contract was enforced still render a
	 * grid that agrees with their verified claims, unknowns
	 * never contradict verified fields, and a qualification
	 * score older than the latest research (or left behind by
	 * an insufficient/failed run) is flagged stale while its
	 * score and time are preserved.
	 */
	private function enrichCompany(array $company): array
	{
		$evidence = $company["research_evidence"] ?? null;
		$wasString = is_string($evidence);
		$decoded = $this->storedResearchEvidence($company);
		if ($decoded !== []) {
			$reconciled = SalesResearchIdentity::reconcileEvidence(
				$decoded,
				$this->flatValues($company),
				$this->manuallyVerifiedFields($company),
				$this->nullableString($company["identity_source"] ?? null)
			);
			$company["research_evidence"] = $wasString
				? $this->encodeJson(
					$reconciled,
					"Could not encode company research evidence."
				)
				: $reconciled;
		}
		$staleness = SalesResearchIdentity::qualificationStaleness(
			$company
		);
		$company["qualification_stale"] = $staleness["stale"];
		$company["latest_research_at"] =
			$staleness["latest_research_at"];
		return $company;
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


	/**
	 * Claim the company for one research run; false
	 * means another run is already in progress for
	 * this company and nothing was changed.
	 */
	public function claimResearchRun(
		int $salesCompanyId
	): bool {
		return $this->repository->claimResearch(
			$salesCompanyId
		);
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


	/** Identity columns and their maximum lengths. */
	private const IDENTITY_FIELDS = [
		"verified_name" => 255,
		"country" => 100,
		"country_code" => 10,
		"city" => 150,
		"industry" => 150,
		"business_activity" => 10000,
		"language" => 10,
		"description" => 10000
	];

	private const STATE_RANK = [
		"unknown" => 0,
		"inferred" => 1,
		"verified" => 2
	];

	private const STRENGTH_RANK = [
		"unknown" => 0,
		"inferred" => 1,
		"external" => 2,
		"official" => 3,
		"manual" => 4
	];


	/**
	 * Persist a research outcome.
	 *
	 * COMPLETED stores the identity, summary and evidence,
	 * resolving every identity field on its own evidence:
	 * a field a human verified manually is never overwritten,
	 * and neither is a field whose persisted state/strength
	 * (research_evidence.identity_fields) is stronger than
	 * the incoming one — even when the new research did
	 * verify a name. Equal or stronger incoming evidence
	 * updates the field; null/unknown incoming values never
	 * erase existing data. The resolved per-field
	 * state/strength is persisted back into
	 * research_evidence.identity_fields.
	 *
	 * INSUFFICIENT_EVIDENCE never discards previous verified
	 * evidence: prior claims/unknowns/evidence/identity_fields
	 * and sources stay at the top level and the new attempt
	 * is stored separately under latest_attempt (with its
	 * own unknowns and sources) for the UI to show alongside.
	 * Only when there is no previous verified evidence does
	 * the attempt itself become the top-level evidence, as
	 * before. Identity, summary, scores and contacts are
	 * untouched either way.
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


		$now =
			date(
				"Y-m-d H:i:s"
			);

		$incomingModel =
			$this->nullableString(
				$research["model"] ?? null
			);

		$existingModel =
			$this->nullableString(
				$company["research_model"] ?? null
			);


		if ($outcome === "INSUFFICIENT_EVIDENCE") {
			$previous =
				$this->storedResearchEvidence(
					$company
				);

			// The attempt itself is reconciled first: canonical
			// claim fields, verified claims upgrade its grid,
			// unknowns contradicting its verified fields are
			// pruned and duplicates collapse.
			$attemptReconciled = SalesResearchIdentity::reconcile(
				is_array($research["identity_fields"] ?? null)
					? $research["identity_fields"]
					: [],
				$this->researchList($research, "claims"),
				$this->researchList($research, "unknowns"),
				$this->researchFlatValues($research),
				[],
				false
			);

			$attempt = [
				"outcome" =>
					"INSUFFICIENT_EVIDENCE",

				"claims" =>
					$attemptReconciled["claims"],

				"unknowns" =>
					$attemptReconciled["unknowns"],

				"evidence" =>
					SalesResearchIdentity::dedupeEvidence(
						$this->researchList(
							$research,
							"evidence"
						)
					),

				"identity_fields" =>
					$attemptReconciled["identity_fields"],

				"sources" =>
					SalesResearchIdentity::dedupeUrls(
						array_map(
							static fn ($source) => is_array($source)
								? ($source["url"]
									?? $source["source_url"] ?? null)
								: $source,
							$this->researchList(
								$research,
								"sources"
							)
						)
					),

				"model" =>
					$incomingModel,

				// Structured reasons/counters for this
				// attempt, kept next to the preserved
				// verified evidence for the UI.
				"diagnostics" =>
					SalesResearchDiagnostics::normalize(
						$research["diagnostics"] ?? null,
						'insufficient_evidence'
					),

				"attempted_at" =>
					$now
			];

			if (
				$this->hasVerifiedEvidence(
					$previous
				)
			) {
				// Keep the verified record intact; the
				// failed attempt is visible separately.
				$stored = $previous;
				$stored["latest_attempt"] =
					$attempt;

				$model =
					$existingModel ??
					$incomingModel;

			} else {
				$stored = [
					"claims" =>
						$attempt["claims"],

					"unknowns" =>
						$attempt["unknowns"],

					"evidence" =>
						$attempt["evidence"],

					"identity_fields" =>
						$attempt["identity_fields"],

					"diagnostics" =>
						$attempt["diagnostics"],

					"latest_attempt" =>
						$attempt
				];

				$model =
					$incomingModel ??
					$existingModel;
			}

			// Previous verified evidence and the latest attempt
			// are stored reconciled against each other: latest
			// unknowns never contradict the previous verified
			// identity, and the previous grid agrees with its
			// verified claims.  Qualification score/time are
			// untouched (stale presentation is derived).
			$stored = SalesResearchIdentity::reconcileEvidence(
				$stored,
				$this->flatValues($company),
				$this->manuallyVerifiedFields($company),
				$this->nullableString($company["identity_source"] ?? null)
			);

			$this->repository->updateResearch(
				$salesCompanyId,
				[
					"research_status" =>
						"INSUFFICIENT_EVIDENCE",

					"research_evidence" =>
						$this->encodeJson(
							$stored,
							"Could not encode company research evidence."
						),

					"research_model" =>
						$model,

					"updated_at" =>
						$now
				]
			);

			return;
		}


		$identity =
			$this->resolveResearchIdentity(
				$company,
				$research
			);

		// Merge retained historical evidence into the
		// incoming collection (remapped indexes) so every
		// preserved identity field keeps resolvable,
		// correctly-attributed sources, and research_sources
		// stays consistent with the merged evidence.
		$merged =
			$this->mergedCompletedEvidence(
				$company,
				$research,
				$identity["identity_fields"],
				$identity["retained_identity_fields"]
			);

		// Final identity contract on the merged collection:
		// canonical claim fields, unknowns pruned against the
		// resolved verified identity, claims/unknowns/evidence/
		// sources de-duplicated.  The qualification score/time
		// are preserved; being older than this research makes
		// it stale by derivation, never by deletion.
		$mergedEvidence = SalesResearchIdentity::reconcileEvidence(
			$merged["evidence"],
			$this->flatValues($identity),
			$this->manuallyVerifiedFields($company),
			$this->nullableString($identity["identity_source"] ?? null)
		);
		$merged["evidence"] = $mergedEvidence;
		$merged["sources"] = SalesResearchIdentity::dedupeUrls(
			$merged["sources"]
		);

		$encodedSources =
			$this->encodeJson(
				$merged["sources"],
				"Could not encode company research sources."
			);

		// Diagnostics of this run replace any previous
		// run's: keeping stale reasons next to fresh
		// evidence would mislead. Absent diagnostics
		// (legacy/synchronous responses) store none.
		$completedEvidence = $merged["evidence"];
		$diagnostics =
			SalesResearchDiagnostics::normalize(
				$research["diagnostics"] ?? null
			);
		if ($diagnostics !== null) {
			$completedEvidence["diagnostics"] =
				$diagnostics;
		}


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
					$this->encodeJson(
						$completedEvidence,
						"Could not encode company research evidence."
					),

				"research_model" =>
					$incomingModel ??
					$existingModel,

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


	/**
	 * Manual identity correction by a root/system_admin
	 * user (authorization is enforced by the endpoint).
	 *
	 * Each corrected field is validated, stored in its
	 * column, added to manually_verified_fields and marked
	 * verified/manual in research_evidence.identity_fields,
	 * with identity_source MANUAL. Other identity fields,
	 * claims, evidence and any latest_attempt are preserved.
	 * Research can never overwrite a manually verified field
	 * afterwards. Empty values are rejected: a correction
	 * states what the field is, it does not blank it.
	 *
	 * @return array{identity_fields: array,
	 *               manually_verified_fields: string[]}
	 */
	public function correctIdentityManually(
		int $salesCompanyId,
		array $company,
		array $fields
	): array {
		if ($salesCompanyId <= 0) {
			throw new \InvalidArgumentException(
				"Invalid sales company ID."
			);
		}

		if ($fields === []) {
			throw new \InvalidArgumentException(
				"At least one identity field is required."
			);
		}


		$corrections = [];

		foreach ($fields as $field => $value) {
			if (
				!is_string($field) ||
				!isset(
					self::IDENTITY_FIELDS[$field]
				)
			) {
				throw new \InvalidArgumentException(
					"Unknown identity field: " .
					(string)$field .
					"."
				);
			}

			if (!is_string($value)) {
				throw new \InvalidArgumentException(
					"Identity field " .
					$field .
					" must be a string."
				);
			}

			$value =
				trim(
					$value
				);

			if ($value === '') {
				throw new \InvalidArgumentException(
					"Identity field " .
					$field .
					" cannot be empty."
				);
			}

			if (
				mb_strlen($value) >
					self::IDENTITY_FIELDS[$field]
			) {
				throw new \InvalidArgumentException(
					"Identity field " .
					$field .
					" is too long."
				);
			}

			if ($field === "country_code") {
				$value =
					strtoupper(
						$value
					);

				if (
					preg_match(
						'/^[A-Z]{2,3}$/',
						$value
					) !== 1
				) {
					throw new \InvalidArgumentException(
						"Country code must be 2 or 3 letters."
					);
				}
			}

			if ($field === "language") {
				$value =
					strtolower(
						$value
					);

				if (
					preg_match(
						'/^[a-z]{2,3}(-[a-z]{2})?$/',
						$value
					) !== 1
				) {
					throw new \InvalidArgumentException(
						"Language must be a language code such as es or en."
					);
				}
			}

			$corrections[$field] = $value;
		}


		$manualFields =
			$this->manuallyVerifiedFields(
				$company
			);

		foreach (
			array_keys(
				self::IDENTITY_FIELDS
			) as $field
		) {
			if (
				isset($corrections[$field]) &&
				!in_array(
					$field,
					$manualFields,
					true
				)
			) {
				$manualFields[] = $field;
			}
		}

		// Keep the persisted list in canonical field order.
		$manualFields =
			array_values(
				array_filter(
					array_keys(
						self::IDENTITY_FIELDS
					),
					static fn (string $field): bool =>
						in_array(
							$field,
							$manualFields,
							true
						)
				)
			);


		$stored =
			$this->storedResearchEvidence(
				$company
			);

		foreach (["claims", "unknowns", "evidence"] as $key) {
			$stored[$key] =
				is_array($stored[$key] ?? null)
					? array_values($stored[$key])
					: [];
		}

		// Corrected fields are verified/manual and unknowns
		// contradicting them are pruned from previous and
		// latest evidence alike.
		$correctedFlat = array_merge(
			$this->flatValues($company),
			$corrections
		);
		$stored = SalesResearchIdentity::reconcileEvidence(
			$stored,
			$correctedFlat,
			$manualFields,
			"MANUAL"
		);
		$identityFields = $stored["identity_fields"];

		$update = $corrections;

		$update["manually_verified_fields"] =
			$this->encodeJson(
				$manualFields,
				"Could not encode manually verified fields."
			);

		$update["identity_source"] =
			"MANUAL";

		$update["research_evidence"] =
			$this->encodeJson(
				$stored,
				"Could not encode company research evidence."
			);

		$update["updated_at"] =
			date(
				"Y-m-d H:i:s"
			);


		$this->repository->updateResearch(
			$salesCompanyId,
			$update
		);


		return [
			"identity_fields" =>
				$identityFields,

			"manually_verified_fields" =>
				$manualFields
		];
	}


	/**
	 * Restore the qualification status a deferred stage had
	 * before it was marked QUALIFYING, so running out of
	 * workflow budget never reads as a failed qualification.
	 * Scores/reason are left exactly as they were.
	 */
	public function deferQualification(
		int $salesCompanyId,
		?string $previousStatus
	): void {
		$status =
			strtoupper(
				trim(
					(string)$previousStatus
				)
			);

		if (
			!in_array(
				$status,
				[
					"PENDING",
					"COMPLETED",
					"FAILED"
				],
				true
			)
		) {
			$status = "PENDING";
		}

		$this->repository->updateQualification(
			$salesCompanyId,
			[
				"qualification_status" =>
					$status,

				"updated_at" =>
					date(
						"Y-m-d H:i:s"
					)
			]
		);
	}


	/** Contact-search counterpart of deferQualification(). */
	public function deferContactSearch(
		int $salesCompanyId,
		?string $previousStatus
	): void {
		$status =
			strtoupper(
				trim(
					(string)$previousStatus
				)
			);

		if (
			!in_array(
				$status,
				[
					"PENDING",
					"COMPLETED",
					"NOT_FOUND",
					"FAILED",
					"SKIPPED"
				],
				true
			)
		) {
			$status = "PENDING";
		}

		$this->repository->updateContactSearch(
			$salesCompanyId,
			[
				"contact_search_status" =>
					$status,

				"updated_at" =>
					date(
						"Y-m-d H:i:s"
					)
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
				$canonical =
					SalesResearchIdentity::canonicalField($field);

				if ($canonical !== null
					&& !in_array($canonical, $normalized, true)) {
					$normalized[] = $canonical;
				}
			}
		}

		return $normalized;
	}


	/** Decoded research_evidence of a company row, or []. */
	private function storedResearchEvidence(
		array $company
	): array {
		$evidence =
			$company["research_evidence"] ?? null;

		if (is_string($evidence)) {
			$decoded =
				json_decode(
					$evidence,
					true
				);

			$evidence =
				is_array($decoded)
					? $decoded
					: [];
		}

		return is_array($evidence)
			? $evidence
			: [];
	}


	/**
	 * Previous evidence worth protecting from an
	 * insufficient attempt: verified identity fields, or
	 * claims/evidence carrying a verified claim. A prior
	 * insufficient attempt (unknowns only) is not verified
	 * evidence and may be superseded.
	 */
	private function hasVerifiedEvidence(
		array $stored
	): bool {
		foreach (
			SalesResearchIdentity::normalizeIdentityFields(
				$stored["identity_fields"] ?? [],
				true
			) as $entry
		) {
			if ($entry["state"] === "verified"
				&& $entry["value"] !== null) {
				return true;
			}
		}

		$claims = $stored["claims"] ?? [];
		if (is_array($claims)) {
			foreach ($claims as $claim) {
				if (is_array($claim)
					&& strtolower(trim((string)(
						$claim["status"] ?? $claim["state"] ?? ''
					))) === "verified") {
					return true;
				}
			}
		}

		return false;
	}

	private function researchList(
		array $research,
		string $key
	): array {
		$value =
			$research[$key] ?? [];

		return is_array($value)
			? array_values(
				$value
			)
			: [];
	}



	private function normalizeSourceIndexes(
		mixed $indexes
	): array {
		if (!is_array($indexes)) {
			return [];
		}

		$normalized = [];

		foreach ($indexes as $index) {
			if (
				is_numeric($index) &&
				(int)$index >= 0 &&
				!in_array(
					(int)$index,
					$normalized,
					true
				)
			) {
				$normalized[] =
					(int)$index;
			}
		}

		return array_slice(
			$normalized,
			0,
			50
		);
	}


	private function normalizeSourceUrls(
		mixed $urls
	): array {
		if (!is_array($urls)) {
			return [];
		}
		return array_slice(
			SalesResearchIdentity::dedupeUrls($urls),
			0,
			50
		);
	}

	/**
	 * Per-field identity state already persisted for the
	 * company: stored identity_fields where present, with
	 * values re-anchored to the columns, otherwise derived
	 * from the columns and identity_source (manual fields
	 * are verified/manual, a verified identity's present
	 * fields verified/external, anything else present is
	 * inferred, absent is unknown).
	 *
	 * @return array<int, array> canonical order
	 */
	private function existingIdentityFields(
		array $company
	): array {
		$stored = $this->storedResearchEvidence($company);
		$storedFields = is_array($stored["identity_fields"] ?? null)
			? $stored["identity_fields"]
			: [];
		// Legacy rows without per-field entries: a VERIFIED
		// identity source verifies the present flat fields, so
		// weaker incoming research cannot overwrite them.
		if (strtoupper(trim((string)(
			$company["identity_source"] ?? ''
		))) === "VERIFIED") {
			$reported = SalesResearchIdentity::normalizeIdentityFields(
				$storedFields,
				true
			);
			foreach ($this->flatValues($company) as $field => $value) {
				if ($value !== null && !isset($reported[$field])) {
					$storedFields[] = [
						"field" => $field,
						"value" => $value,
						"state" => "verified",
						"strength" => "external",
						"source_indexes" => [],
						"source_urls" => []
					];
				}
			}
		}
		$reconciled = SalesResearchIdentity::reconcile(
			$storedFields,
			is_array($stored["claims"] ?? null)
				? $stored["claims"]
				: [],
			is_array($stored["unknowns"] ?? null)
				? $stored["unknowns"]
				: [],
			$this->flatValues($company),
			$this->manuallyVerifiedFields($company),
			true
		);
		return $reconciled["identity_fields"];
	}

	/**
	 * Incoming per-field identity state: the agent's
	 * identity_fields where reported, synthesized from the
	 * flat research fields otherwise (verified_name is
	 * verified/external, other present fields inferred,
	 * absent unknown). A flat value fills a reported entry
	 * that carries none, at inferred strength at most,
	 * except verified_name.
	 *
	 * @return array<int, array> canonical order
	 */
	private function incomingIdentityFields(
		array $research
	): array {
		$reconciled = SalesResearchIdentity::reconcile(
			is_array($research["identity_fields"] ?? null)
				? $research["identity_fields"]
				: [],
			$this->researchList($research, "claims"),
			$this->researchList($research, "unknowns"),
			$this->researchFlatValues($research),
			[],
			false
		);
		return $reconciled["identity_fields"];
	}

	/** Comparable evidence rank: state first, then strength. */
	private function identityRank(
		array $entry
	): int {
		return
			(self::STATE_RANK[$entry["state"]] ?? 0) *
				10 +
			(self::STRENGTH_RANK[$entry["strength"]] ?? 0);
	}


	/**
	 * Resolve every identity field independently: manual
	 * fields and stronger persisted evidence win, equal or
	 * stronger incoming evidence updates, unknown incoming
	 * values never erase. Returns column values plus the
	 * resolved identity_fields and identity_source.
	 */
	private function resolveResearchIdentity(
		array $company,
		array $research
	): array {
		$existing =
			$this->existingIdentityFields(
				$company
			);

		$incoming =
			$this->incomingIdentityFields(
				$research
			);

		$manualFields =
			$this->manuallyVerifiedFields(
				$company
			);

		$identity = [];
		$resolved = [];
		$retained = [];

		foreach ($existing as $position => $existingEntry) {
			$field =
				$existingEntry["field"];

			$incomingEntry =
				$incoming[$position];

			if (
				in_array(
					$field,
					$manualFields,
					true
				) &&
				$existingEntry["value"] !== null
			) {
				$winner = $existingEntry;

			} elseif (
				$incomingEntry["value"] === null ||
				$incomingEntry["state"] ===
					"unknown"
			) {
				$winner = $existingEntry;

			} elseif (
				$existingEntry["value"] === null ||
				$this->identityRank(
					$incomingEntry
				) >=
					$this->identityRank(
						$existingEntry
					)
			) {
				$winner = $incomingEntry;

			} else {
				$winner = $existingEntry;
			}

			$identity[$field] =
				$winner["value"];

			if ($winner === $existingEntry) {
				$retained[] = $existingEntry;
			}

			$resolved[] = $winner;
		}


		if (!empty($manualFields)) {
			$identitySource = "MANUAL";

		} elseif (
			$resolved[0]["state"] ===
				"verified" &&
			$resolved[0]["value"] !== null
		) {
			// resolved[0] is verified_name (canonical order).
			$identitySource = "VERIFIED";

		} else {
			$identitySource = null;

			foreach ($resolved as $entry) {
				if ($entry["value"] !== null) {
					$identitySource =
						"INFERRED";

					break;
				}
			}

			$identitySource ??=
				$this->nullableString(
					$company["identity_source"]
						?? null
				);
		}

		$identity["identity_source"] =
			$identitySource !== null
				? strtoupper(
					$identitySource
				)
				: null;

		$identity["identity_fields"] =
			$resolved;

		$identity["retained_identity_fields"] =
			$retained;

		return $identity;
	}


	/**
	 * Evidence + sources for a completed research.
	 *
	 * Incoming claims/unknowns/evidence replace the stored
	 * collection (legacy payloads without evidence data keep
	 * the stored one), EXCEPT the supporting evidence of
	 * identity fields retained from previous research
	 * because their historical evidence is stronger (or
	 * manual): those entries are merged in with remapped
	 * indexes, preserved URLs/provenance, no index
	 * collisions and no duplicates (same URL reuses the
	 * incoming entry). Historical claims for retained
	 * fields are carried over remapped the same way.
	 * research_sources is the incoming source list plus
	 * every retained source URL not already present.
	 *
	 * @return array{evidence: array, sources: array}
	 */
	private function mergedCompletedEvidence(
		array $company,
		array $research,
		array $identityFields,
		array $retainedFields
	): array {
		$stored =
			$this->storedResearchEvidence(
				$company
			);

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

		if ($hasEvidenceData) {
			$claims =
				$this->researchList(
					$research,
					"claims"
				);

			$unknowns =
				$this->researchList(
					$research,
					"unknowns"
				);

			$evidence =
				$this->researchList(
					$research,
					"evidence"
				);

		} else {
			$claims =
				is_array($stored["claims"] ?? null)
					? array_values(
						$stored["claims"]
					)
					: [];

			$unknowns =
				is_array($stored["unknowns"] ?? null)
					? array_values(
						$stored["unknowns"]
					)
					: [];

			$evidence =
				is_array($stored["evidence"] ?? null)
					? array_values(
						$stored["evidence"]
					)
					: [];
		}

		$sources =
			$this->normalizeSourceUrls(
				$this->researchList(
					$research,
					"sources"
				)
			);

		if (!$hasEvidenceData || $retainedFields === []) {
			return [
				"evidence" => [
					"claims" => $claims,
					"unknowns" => $unknowns,
					"evidence" => $evidence,
					"identity_fields" => $identityFields
				],
				"sources" => $sources
			];
		}

		$storedEvidence =
			is_array($stored["evidence"] ?? null)
				? array_values($stored["evidence"])
				: [];

		$storedByIndex = [];

		foreach ($storedEvidence as $entry) {
			if (
				is_array($entry) &&
				isset($entry["index"]) &&
				is_numeric($entry["index"])
			) {
				$storedByIndex[(int)$entry["index"]] =
					$entry;
			}
		}

		// Index the incoming collection by index and URL;
		// drop duplicate URLs and repair index collisions
		// so merged indexes stay unique.
		$merged = [];
		$indexByUrl = [];
		$usedIndexes = [];
		$nextIndex = 0;

		foreach ($evidence as $entry) {
			if (!is_array($entry)) {
				continue;
			}

			$url =
				$this->evidenceEntryUrl($entry);

			if (
				$url !== null &&
				isset($indexByUrl[$url])
			) {
				continue;
			}

			$index =
				isset($entry["index"]) &&
				is_numeric($entry["index"]) &&
				(int)$entry["index"] >= 0 &&
				!isset($usedIndexes[(int)$entry["index"]])
					? (int)$entry["index"]
					: $nextIndex;

			while (isset($usedIndexes[$index])) {
				$index++;
			}

			$entry["index"] = $index;
			$usedIndexes[$index] = true;
			$nextIndex = max($nextIndex, $index + 1);

			if ($url !== null) {
				$indexByUrl[$url] = $index;
			}

			$merged[] = $entry;
		}

		// Resolve one historical reference to a merged
		// index, appending the historical entry (provenance
		// intact) when its URL is not already present.
		$resolveHistorical =
			function (
				?array $storedEntry,
				?string $url,
				string $strength
			) use (
				&$merged,
				&$indexByUrl,
				&$usedIndexes,
				&$nextIndex
			): ?int {
				$entryUrl =
					$storedEntry !== null
						? $this->evidenceEntryUrl(
							$storedEntry
						)
						: null;

				$url = $entryUrl ?? $url;

				if ($url === null) {
					return null;
				}

				if (isset($indexByUrl[$url])) {
					return $indexByUrl[$url];
				}

				while (isset($usedIndexes[$nextIndex])) {
					$nextIndex++;
				}

				$index = $nextIndex++;
				$usedIndexes[$index] = true;
				$indexByUrl[$url] = $index;

				if ($storedEntry !== null) {
					$entry = $storedEntry;
					$entry["historical_index"] =
						isset($storedEntry["index"]) &&
						is_numeric($storedEntry["index"])
							? (int)$storedEntry["index"]
							: null;
					$entry["index"] = $index;
					$entry["url"] = $url;
					$entry["source_url"] = $url;

				} else {
					$entry = [
						"index" => $index,
						"url" => $url,
						"source_url" => $url,
						"domain" =>
							parse_url(
								$url,
								PHP_URL_HOST
							) ?: null,
						"source_type" =>
							"historical_research",
						"strength" => $strength,
						"title" => null,
						"page_kind" => null,
						"retrieved" => false,
						"corroborated" => false,
						"historical_index" => null
					];
				}

				$merged[] = $entry;

				return $index;
			};

		// Remap retained identity fields onto merged indexes.
		$retainedByField = [];

		foreach ($retainedFields as $retained) {
			$indexes = [];
			$urls = [];

			foreach (
				$retained["source_indexes"] ?? []
				as $position => $oldIndex
			) {
				$storedEntry =
					$storedByIndex[(int)$oldIndex]
						?? null;

				$url =
					$retained["source_urls"][$position]
						?? null;

				$mapped =
					$resolveHistorical(
						$storedEntry,
						is_string($url) ? $url : null,
						(string)(
							$retained["strength"]
								?? "external"
						)
					);

				if ($mapped !== null) {
					$indexes[] = $mapped;
					$urls[] =
						array_search(
							$mapped,
							$indexByUrl,
							true
						) ?: null;
				}
			}

			// URLs without a stored index still prove the
			// retained field; keep them resolvable too.
			foreach (
				$retained["source_urls"] ?? []
				as $url
			) {
				if (
					is_string($url) &&
					!in_array($url, $urls, true)
				) {
					$mapped =
						$resolveHistorical(
							null,
							$url,
							(string)(
								$retained["strength"]
									?? "external"
							)
						);

					if ($mapped !== null) {
						$indexes[] = $mapped;
						$urls[] = $url;
					}
				}
			}

			$retained["source_indexes"] =
				array_values(array_unique($indexes));

			$retained["source_urls"] =
				array_values(
					array_unique(
						array_filter(
							$urls,
							static fn ($url): bool =>
								is_string($url) &&
								$url !== ''
						)
					)
				);

			$retainedByField[$retained["field"]] =
				$retained;
		}

		foreach ($identityFields as $position => $entry) {
			if (isset($retainedByField[$entry["field"]])) {
				$identityFields[$position] =
					$retainedByField[$entry["field"]];
			}
		}

		// Carry historical claims for retained fields,
		// remapped, without duplicating incoming claims.
		$storedClaims =
			is_array($stored["claims"] ?? null)
				? array_values($stored["claims"])
				: [];

		$claimKeys = [];

		foreach ($claims as $claim) {
			if (is_array($claim)) {
				$claimKeys[
					$this->claimKey($claim)
				] = true;
			}
		}

		foreach ($storedClaims as $claim) {
			if (
				!is_array($claim) ||
				!isset(
					$retainedByField[
						SalesResearchIdentity::canonicalClaimField(
							is_string($claim["field"] ?? null)
								? $claim["field"]
								: null,
							(string)($claim["text"] ?? '')
						)
					]
				) ||
				isset($claimKeys[$this->claimKey($claim)])
			) {
				continue;
			}

			$indexes = [];
			$urls = [];

			foreach (
				$this->normalizeSourceIndexes(
					$claim["source_indexes"] ?? []
				) as $position => $oldIndex
			) {
				$claimUrls =
					$this->normalizeSourceUrls(
						$claim["source_urls"] ?? []
					);

				$mapped =
					$resolveHistorical(
						$storedByIndex[$oldIndex] ?? null,
						$claimUrls[$position] ?? null,
						(string)(
							$claim["strength"]
								?? "external"
						)
					);

				if ($mapped !== null) {
					$indexes[] = $mapped;
					$urls[] = $indexByUrl === []
						? null
						: array_search(
							$mapped,
							$indexByUrl,
							true
						);
				}
			}

			$claim["source_indexes"] =
				array_values(array_unique($indexes));

			$claim["source_urls"] =
				array_values(
					array_unique(
						array_filter(
							$urls,
							static fn ($url): bool =>
								is_string($url) &&
								$url !== ''
						)
					)
				);

			$claim["source_url"] =
				$claim["source_urls"][0] ?? null;

			$claims[] = $claim;
			$claimKeys[$this->claimKey($claim)] = true;
		}

		// research_sources: incoming plus retained URLs.
		foreach ($retainedByField as $retained) {
			foreach ($retained["source_urls"] as $url) {
				if (!in_array($url, $sources, true)) {
					$sources[] = $url;
				}
			}
		}

		usort(
			$merged,
			static fn (array $a, array $b): int =>
				$a["index"] <=> $b["index"]
		);

		return [
			"evidence" => [
				"claims" => $claims,
				"unknowns" => $unknowns,
				"evidence" => $merged,
				"identity_fields" => $identityFields
			],
			"sources" => $sources
		];
	}


	private function evidenceEntryUrl(
		array $entry
	): ?string {
		foreach (["url", "source_url"] as $key) {
			$url =
				$this->normalizeSourceUrls(
					[$entry[$key] ?? null]
				);

			if ($url !== []) {
				return $url[0];
			}
		}

		return null;
	}


	private function claimKey(
		array $claim
	): string {
		$text = (string)(
			$claim["text"] ?? $claim["value"] ?? ''
		);
		return implode(
			"\x1f",
			[
				SalesResearchIdentity::canonicalClaimField(
					is_string($claim["field"] ?? null)
						? $claim["field"]
						: null,
					$text
				),
				strtolower(trim((string)($claim["status"] ?? ''))),
				SalesResearchIdentity::dedupeKey($text)
			]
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