<?php

namespace App\AiSales;

class AiSalesAgentClient
{
	private string $url;

	private ?string $token;

	public function __construct(
		?string $url = null,
		?string $token = null
	) {
		$this->url =
			trim(
				$url ??
				(string)getenv(
					'AI_SALES_AGENT_URL'
				)
			);

		$resolvedToken =
			$token ??
			getenv(
				'AI_SALES_AGENT_TOKEN'
			);

		$this->token =
			$resolvedToken !== false &&
			trim((string)$resolvedToken) !== ''
				? trim((string)$resolvedToken)
				: null;
	}


    private function resolveEndpointUrl(
        string $endpoint
    ): string {
        if ($this->url === '') {
            throw new \RuntimeException(
                "AI Sales Agent URL is not configured."
            );
        }

        $baseUrl =
            preg_replace(
                '#/generate-reply/?$#',
                '',
                $this->url
            );

        if (
            $baseUrl === null ||
            trim($baseUrl) === ''
        ) {
            throw new \RuntimeException(
                "Could not resolve AI Sales Agent URL."
            );
        }

        return
            rtrim(
                $baseUrl,
                '/'
            ) .
            '/' .
            ltrim(
                $endpoint,
                '/'
            );
    }


    private function postJson(
        string $url,
        array $payload,
        int $timeout = 30
    ): array {
        $timeout = max(1, $timeout);
        $jsonPayload =
            json_encode(
                $payload,
                JSON_UNESCAPED_UNICODE |
                JSON_UNESCAPED_SLASHES
            );

        if ($jsonPayload === false) {
            throw new \RuntimeException(
                "Could not encode AI Sales request."
            );
        }


        $headers = [
            "Content-Type: application/json",
            "Accept: application/json"
        ];

        if ($this->token !== null) {
            $headers[] =
                "Authorization: Bearer " .
                $this->token;
        }


        $curl =
            curl_init(
                $url
            );

        if ($curl === false) {
            throw new \RuntimeException(
                "Could not initialize AI Sales request."
            );
        }


        curl_setopt_array(
            $curl,
            [
                CURLOPT_POST =>
                    true,

                CURLOPT_RETURNTRANSFER =>
                    true,

                CURLOPT_HTTPHEADER =>
                    $headers,

                CURLOPT_POSTFIELDS =>
                    $jsonPayload,

                CURLOPT_CONNECTTIMEOUT =>
                    min(5, $timeout),

                CURLOPT_TIMEOUT =>
                    $timeout
            ]
        );


        $response =
            curl_exec(
                $curl
            );

        $httpCode =
            (int)curl_getinfo(
                $curl,
                CURLINFO_HTTP_CODE
            );

        $curlError =
            curl_error(
                $curl
            );

        $curlErrno =
            curl_errno(
                $curl
            );

        curl_close(
            $curl
        );


        if ($response === false) {
            // A stage that only ran out of its allocated
            // slice of the global workflow budget is
            // deferred by the caller, not marked failed.
            if (
                $curlErrno ===
                    CURLE_OPERATION_TIMEDOUT
            ) {
                throw new AiSalesAgentTimeoutException(
                    "AI Sales Agent request timed out after " .
                    $timeout .
                    "s."
                );
            }

            throw new \RuntimeException(
                "AI Sales Agent request failed: " .
                $curlError
            );
        }


        if (
            $httpCode < 200 ||
            $httpCode >= 300
        ) {
            // Preserve structured diagnostics from the
            // error body (sanitized, secret-free) so async
            // workers can persist an understandable reason;
            // the message itself never carries the body.
            $errorData = json_decode(
                (string)$response,
                true
            );
            $diagnostics = null;
            if (is_array($errorData)) {
                $diagnostics =
                    SalesResearchDiagnostics::normalize(
                        $errorData["diagnostics"] ?? null
                    );
                if ($diagnostics === null) {
                    $diagnostics =
                        SalesResearchDiagnostics::normalize(
                            array_intersect_key(
                                $errorData,
                                array_flip([
                                    "code",
                                    "reason_code",
                                    "reason",
                                    "message",
                                    "reasons",
                                ])
                            )
                        );
                }
            }
            throw new AiSalesAgentRequestException(
                "AI Sales Agent returned HTTP {$httpCode}.",
                $httpCode,
                $diagnostics
            );
        }


        $data =
            json_decode(
                $response,
                true
            );

        if (!is_array($data)) {
            throw new \RuntimeException(
                "AI Sales Agent returned invalid JSON."
            );
        }


        return $data;
    }


    public function generateFirstOutreach(
		array $context,
		?int $timeout = null
	): array {
		if (empty($context)) {
			throw new \InvalidArgumentException(
				"AI Sales outreach context cannot be empty."
			);
		}


		$payload = [
			"task" =>
				"generate_first_outreach",

			"context" =>
				$context
		];


		$data =
			$this->postJson(
				$this->resolveEndpointUrl(
					"generate-outreach"
				),
				$payload,
				$timeout ?? 30
			);


		$subject =
			trim(
				(string)(
					$data["subject"] ?? ''
				)
			);

		$message =
			trim(
				(string)(
					$data["message"] ?? ''
				)
			);

		$model =
			trim(
				(string)(
					$data["model"] ?? ''
				)
			);


		if ($message === '') {
			throw new \RuntimeException(
				"AI Sales Agent returned an empty outreach."
			);
		}


		$channel =
			strtoupper(
				trim(
					(string)(
						$context["conversation"]["channel"]
							?? ''
					)
				)
			);


		if (
			$channel === "EMAIL" &&
			$subject === ''
		) {
			throw new \RuntimeException(
				"AI Sales Agent returned an outreach without an email subject."
			);
		}


		return [
			"subject" =>
				$subject !== ''
					? $subject
					: null,

			"message" =>
				$message,

			"model" =>
				$model !== ''
					? $model
					: null
		];
	}


	public function generateReply(
        array $context,
        ?int $timeout = null
    ): array {
        if (empty($context)) {
            throw new \InvalidArgumentException(
                "AI Sales context cannot be empty."
            );
        }


        $payload = [
            "task" =>
                "generate_sales_reply",

            "context" =>
                $context
        ];


        $data =
            $this->postJson(
                $this->resolveEndpointUrl(
                    "generate-reply"
                ),
                $payload,
                $timeout ?? 30
            );


        $subject =
            trim(
                (string)(
                    $data["subject"] ?? ''
                )
            );

        $message =
            trim(
                (string)(
                    $data["message"] ?? ''
                )
            );

        $model =
            trim(
                (string)(
                    $data["model"] ?? ''
                )
            );


        if ($message === '') {
            throw new \RuntimeException(
                "AI Sales Agent returned an empty reply."
            );
        }


        return [
            "subject" =>
                $subject !== ''
                    ? $subject
                    : null,

            "message" =>
                $message,

            "model" =>
                $model !== ''
                    ? $model
                    : null
        ];
    }


    public function discoverCompanies(
        array $request,
        ?int $timeout = null
    ): array {
        $searches =
            $request["searches"] ?? null;

        if (
            !is_array($searches) ||
            empty($searches)
        ) {
            throw new \InvalidArgumentException(
                "At least one company search is required."
            );
        }


        $suggestions =
            $request["suggestions"] ?? [];

        if (!is_array($suggestions)) {
            throw new \InvalidArgumentException(
                "Company suggestions must be an array."
            );
        }


        $payload = [
            "searches" =>
                array_values(
                    $searches
                ),

            "suggestions" =>
                array_values(
                    $suggestions
                )
        ];


        $data =
            $this->postJson(
                $this->resolveEndpointUrl(
                    "discover-companies"
                ),
                $payload,
                $timeout ?? 80
            );


        $companies =
            $data["companies"] ?? null;

        if (!is_array($companies)) {
            throw new \RuntimeException(
                "AI Sales Agent returned invalid company discovery data."
            );
        }


        return $companies;
    }


	/**
	 * Execution profile for asynchronous research-only
	 * re-runs: the Python agent bounds itself to <= 90s
	 * under this profile, so the PHP worker timeout is
	 * 100s (90s of work plus transport slack). The
	 * synchronous initial workflow sends no profile and
	 * keeps its 32s cap inside the 52s endpoint budget.
	 */
	public const ASYNC_RESEARCH_PROFILE = 'async_research';

	public const ASYNC_RESEARCH_TIMEOUT_SECONDS = 100;

	/**
	 * Execution profile label for asynchronous verified
	 * contact discovery: the PHP worker timeout is 100s.
	 * The synchronous initial workflow sends no profile
	 * (and no evidence_urls) and keeps its existing
	 * budget.
	 */
	public const ASYNC_CONTACT_PROFILE =
		'async_contact_discovery';

	public const ASYNC_CONTACT_TIMEOUT_SECONDS = 100;

	public function researchCompany(
		array $company,
		?int $timeout = null,
		?string $executionProfile = null
	): array {
		if (
			$executionProfile !== null &&
			$executionProfile !==
				self::ASYNC_RESEARCH_PROFILE
		) {
			throw new \InvalidArgumentException(
				"Unknown research execution profile."
			);
		}

		$companyName =
			trim(
				(string)(
					$company["company_name"] ?? ''
				)
			);

		if ($companyName === '') {
			throw new \InvalidArgumentException(
				"Company name is required for research."
			);
		}


		$payload = $this->researchPayload(
			$company,
			$companyName,
			$executionProfile
		);

		$data =
			$this->postJson(
				$this->resolveEndpointUrl(
					"research-company"
				),
				$payload,
				$this->researchTimeout(
					$timeout,
					$executionProfile
				)
			);


		return $this->validateResearchResponse(
			$data
		);
	}


	/**
	 * Research request payload. The synchronous initial
	 * workflow sends no execution_profile (agent default
	 * sync budgets); the async worker sends
	 * execution_profile=async_research.
	 */
	private function researchPayload(
		array $company,
		string $companyName,
		?string $executionProfile
	): array {
		$manuallyVerifiedFields =
			$company["manually_verified_fields"]
				?? [];

		if (is_string($manuallyVerifiedFields)) {
			$decoded =
				json_decode(
					$manuallyVerifiedFields,
					true
				);

			$manuallyVerifiedFields =
				is_array($decoded)
					? $decoded
					: [];
		}

		if (!is_array($manuallyVerifiedFields)) {
			$manuallyVerifiedFields = [];
		}


		$payload = [
			"name" =>
				$companyName,

			"website" =>
				$company["website"] ?? null,

			"domain" =>
				$company["domain"] ?? null,

			"market" =>
				$company["market"] ?? null,

			"country" =>
				$company["country"] ?? null,

			"country_code" =>
				$company["country_code"] ?? null,

			"city" =>
				$company["city"] ?? null,

			"industry" =>
				$company["industry"] ?? null,

			"language" =>
				$company["language"] ?? null,

			"verified_name" =>
				$company["verified_name"] ?? null,

			"business_activity" =>
				$company["business_activity"] ?? null,

			"identity_source" =>
				$company["identity_source"] ?? null,

			"manually_verified_fields" =>
				array_values(
					$manuallyVerifiedFields
				),

			// Per-field identity state/strength already
			// persisted, so the agent knows which fields
			// stronger evidence already backs.
			"identity_fields" =>
				$this->storedIdentityFields(
					$company
				)
		];

		if ($executionProfile !== null) {
			$payload["execution_profile"] =
				$executionProfile;
		}
		return $payload;
	}

	/**
	 * Hard timeout cap per profile: 32s synchronous
	 * (Python <= 28s + slack, inside the 52s endpoint
	 * budget), 100s async (Python <= 90s + slack). A
	 * caller asking for more is capped; asking for less
	 * is honored.
	 */
	private function researchTimeout(
		?int $timeout,
		?string $executionProfile
	): int {
		$cap = $executionProfile ===
			self::ASYNC_RESEARCH_PROFILE
			? self::ASYNC_RESEARCH_TIMEOUT_SECONDS
			: AiSalesWorkflowBudget::RESEARCH_TIMEOUT_SECONDS;
		return max(1, min($timeout ?? $cap, $cap));
	}

	/**
	 * Validate and normalize a research-company response.
	 *
	 * Contract: status/outcome is COMPLETED or
	 * INSUFFICIENT_EVIDENCE; summary is nullable (required only
	 * for COMPLETED); identity fields are nullable strings,
	 * also accepted under their verified_* mirror names;
	 * sources, claims, unknowns, evidence and identity_fields
	 * are arrays. Claims keep every source index/URL, evidence
	 * keeps its index and retrieval metadata, and
	 * identity_fields keep per-field state
	 * (unknown|inferred|verified) and strength
	 * (manual|official|external|inferred|unknown). Legacy
	 * payloads without identity_fields get them synthesized
	 * from the flat fields so persistence and UI always see
	 * the same shape. The response is untrusted external
	 * data: unknown outcome values and non-array collections
	 * are rejected, individual unsafe entries (non-http(s)
	 * URLs, empty claims) are dropped, and an external claim
	 * of "manual" strength is downgraded to "official" —
	 * only a human correction through the manual endpoint
	 * may mint manual evidence.
	 */
	private function validateResearchResponse(
		array $data
	): array {
		$summary =
			$this->researchNullableString(
				$data,
				"summary",
				10000
			);


		$outcomeRaw =
			$data["outcome"]
			?? $data["status"]
			?? null;

		if ($outcomeRaw === null) {
			// Legacy agent responses carry no outcome; a
			// summary means the research completed.
			if ($summary === null) {
				throw new \RuntimeException(
					"AI Sales Agent returned an empty company research summary."
				);
			}

			$outcome = "COMPLETED";

		} else {
			if (!is_string($outcomeRaw)) {
				throw new \RuntimeException(
					"AI Sales Agent returned an invalid research outcome."
				);
			}

			$outcome =
				strtoupper(
					trim(
						$outcomeRaw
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
				throw new \RuntimeException(
					"AI Sales Agent returned an invalid research outcome."
				);
			}
		}


		if (
			$outcome === "COMPLETED" &&
			$summary === null
		) {
			throw new \RuntimeException(
				"AI Sales Agent returned an empty company research summary."
			);
		}


		// verified_* mirrors fill the canonical fields
		// BEFORE any normalization, so e.g. a lone
		// verified_country_code is not dropped by the
		// country_code validation below.
		foreach (
			self::RESEARCH_FIELD_ALIASES
				as $canonical => $aliases
		) {
			if (!empty($data[$canonical])) {
				continue;
			}

			foreach ($aliases as $alias) {
				if (!empty($data[$alias])) {
					$data[$canonical] =
						$data[$alias];

					break;
				}
			}
		}


		$identity = [];

		foreach (
			self::RESEARCH_IDENTITY_FIELDS
				as $field => $maxLength
		) {
			$identity[$field] =
				$this->researchNullableString(
					$data,
					$field,
					$maxLength
				);
		}


		$identityFields =
			$this->researchIdentityFields(
				$data,
				$identity
			);

		// Reconcile both directions: a value carried only
		// by identity_fields fills the flat field (unless
		// its state is unknown), and a flat value missing
		// from identity_fields is already synthesized
		// there by researchIdentityFields().
		foreach ($identityFields as $entry) {
			$field = $entry["field"];

			if (
				$identity[$field] === null &&
				$entry["value"] !== null &&
				$entry["state"] !== "unknown"
			) {
				$identity[$field] =
					$entry["value"];
			}
		}


		$identity["country_code"] =
			$this->normalizeCountryCode(
				$identity["country_code"]
			);

		if ($identity["language"] !== null) {
			$identity["language"] =
				strtolower(
					$identity["language"]
				);
		}

		foreach ($identityFields as $position => $entry) {
			if ($entry["field"] === "country_code") {
				$entry["value"] =
					$this->normalizeCountryCode(
						$entry["value"]
					);
			}

			if (
				$entry["field"] === "language" &&
				$entry["value"] !== null
			) {
				$entry["value"] =
					strtolower(
						$entry["value"]
					);
			}

			if ($entry["value"] === null) {
				$entry["state"] = "unknown";
				$entry["strength"] = "unknown";
			}

			$identityFields[$position] = $entry;
		}


		// One identity contract: derive per-field indicators
		// from identity_fields + claims + flat values, prune
		// unknowns contradicting verified fields, canonicalize
		// claim fields and de-duplicate claims/unknowns.  A
		// verified claim fills a flat field the agent left null
		// and upgrades an unknown/inferred grid entry.
		$reconciled =
			SalesResearchIdentity::reconcile(
				$identityFields,
				$this->researchClaims(
					$data
				),
				$this->researchUnknowns(
					$data
				),
				$identity,
				[],
				false
			);
		$identityFields =
			$reconciled["identity_fields"];
		foreach ($reconciled["values"] as $field => $value) {
			if ($value !== null) {
				$identity[$field] = $value;
			}
		}
		$identity["country_code"] =
			$this->normalizeCountryCode(
				$identity["country_code"]
			);
		if ($identity["language"] !== null) {
			$identity["language"] =
				strtolower(
					$identity["language"]
				);
		}
		$claims = $reconciled["claims"];
		$unknowns = $reconciled["unknowns"];


		$evidence =
			$this->researchEvidence(
				$data
			);

		$sources =
			$this->researchSources(
				$data
			);

		if ($sources === []) {
			// Legacy/evidence-only payloads: the evidence
			// URLs are the sources.
			$sources = SalesResearchIdentity::dedupeUrls(
				array_map(
					static fn (array $entry) =>
						$entry["url"] ?? null,
					$evidence
				)
			);
		}


		return [
			"status" =>
				$outcome,

			"outcome" =>
				$outcome,

			"summary" =>
				$summary,

			"description" =>
				$identity["description"],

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

			// verified_* mirrors of the canonical fields.
			"verified_country" =>
				$identity["country"],

			"verified_country_code" =>
				$identity["country_code"],

			"verified_city" =>
				$identity["city"],

			"verified_industry" =>
				$identity["industry"],

			"verified_activity" =>
				$identity["business_activity"],

			"verified_business_activity" =>
				$identity["business_activity"],

			"verified_language" =>
				$identity["language"],

			"identity_fields" =>
				$identityFields,

			"inventory_context" =>
				$this->researchNullableString(
					$data,
					"inventory_context",
					10000
				),

			"sources" =>
				$sources,

			"claims" =>
				$claims,

			"unknowns" =>
				$unknowns,

			"evidence" =>
				$evidence,

			"model" =>
				$this->researchNullableString(
					$data,
					"model",
					255
				),

			// Structured, sanitized diagnostics (reason
			// codes/messages, counters, stage notes) or
			// null for legacy responses that carry none.
			// An insufficient outcome always gets an
			// understandable reason, even when the agent
			// sent no diagnostics at all.
			"diagnostics" =>
				$this->researchDiagnostics(
					$data,
					$outcome
				)
		];
	}


	/**
	 * Diagnostics from a research response: the structured
	 * `diagnostics` object when present, otherwise any
	 * top-level reason carriers, normalized and sanitized.
	 * The agent mirrors its retry classification
	 * (retryable/failure_class/failure_code) at the response
	 * top level and inside diagnostics; missing diagnostics
	 * fields are folded in from the top level so the async
	 * processor and stored evidence always see one shape.
	 * INSUFFICIENT_EVIDENCE always yields a reason so the UI
	 * can explain the outcome; COMPLETED without diagnostics
	 * stays null (legacy shape).
	 */
	private function researchDiagnostics(
		array $data,
		string $outcome
	): ?array {
		$fallback = $outcome ===
			"INSUFFICIENT_EVIDENCE"
			? 'insufficient_evidence'
			: null;
		$diagnostics =
			SalesResearchDiagnostics::normalize(
				$data["diagnostics"] ?? null,
				$fallback
			);

		if ($diagnostics === null) {
			$diagnostics =
				SalesResearchDiagnostics::normalize(
					array_intersect_key(
						$data,
						array_flip([
							"code",
							"reason_code",
							"reason",
							"message",
							"reasons",
						])
					),
					$fallback
				);
		}

		if (
			$diagnostics !== null ||
			$outcome === "INSUFFICIENT_EVIDENCE"
		) {
			$classification = array_intersect_key(
				$data,
				array_flip([
					"retryable",
					"failure_class",
					"failure_code",
				])
			);
			if ($classification !== []) {
				$diagnostics =
					SalesResearchDiagnostics::normalize(
						array_merge(
							$classification,
							$diagnostics ?? []
						),
						$fallback
					);
			}
		}

		if (
			$outcome === "INSUFFICIENT_EVIDENCE" &&
			(
				$diagnostics === null ||
				empty($diagnostics["reasons"])
			)
		) {
			$diagnostics = SalesResearchDiagnostics::merge(
				$diagnostics,
				SalesResearchDiagnostics::forReason(
					'insufficient_evidence'
				)
			);
		}

		return $diagnostics;
	}


	/** Identity columns and their maximum lengths. */
	private const RESEARCH_IDENTITY_FIELDS = [
		"verified_name" => 255,
		"country" => 100,
		"country_code" => 10,
		"city" => 150,
		"industry" => 150,
		"business_activity" => 10000,
		"language" => 10,
		"description" => 10000
	];

	/** Canonical identity field => accepted mirror names. */
	private const RESEARCH_FIELD_ALIASES = [
		"verified_name" => [],
		"country" => [
			"verified_country"
		],
		"country_code" => [
			"verified_country_code"
		],
		"city" => [
			"verified_city"
		],
		"industry" => [
			"verified_industry"
		],
		"business_activity" => [
			"verified_activity",
			"verified_business_activity",
			"activity"
		],
		"language" => [
			"verified_language"
		],
		"description" => [
			"verified_description"
		]
	];


	private function normalizeCountryCode(
		?string $value
	): ?string {
		if ($value === null) {
			return null;
		}

		$value =
			strtoupper(
				trim(
					$value
				)
			);

		return preg_match(
			'/^[A-Z]{2,3}$/',
			$value
		) === 1
			? $value
			: null;
	}


	/**
	 * Identity fields already persisted on the company row,
	 * sent with the research request. Malformed stored JSON
	 * degrades to an empty list, never to a failed request.
	 */
	private function storedIdentityFields(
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

		if (!is_array($evidence)) {
			return [];
		}

		$fields =
			$evidence["identity_fields"] ?? [];

		return is_array($fields)
			? array_values(
				$fields
			)
			: [];
	}


	/**
	 * Normalize identity_fields to one entry per identity
	 * column, in canonical order:
	 * {field, value, state, strength, source_indexes,
	 *  source_urls}. Fields the agent did not report are
	 * synthesized from the flat values (verified_name is
	 * inferred (a flat verified_name is not evidence), absent
	 * values unknown) so legacy payloads stay
	 * distinguishable per field.
	 */
	private function researchIdentityFields(
		array $data,
		array $identity
	): array {
		$reported = [];

		foreach (
			$this->researchArrayField(
				$data,
				"identity_fields"
			) as $entry
		) {
			if (!is_array($entry)) {
				continue;
			}

			$field =
				$this->canonicalIdentityField(
					$this->researchEntryString(
						$entry,
						[
							"field",
							"name",
							"attribute"
						],
						100
					)
				);

			if ($field === null) {
				continue;
			}

			$value =
				$this->researchEntryString(
					$entry,
					[
						"value",
						"text"
					],
					self::RESEARCH_IDENTITY_FIELDS[$field]
				);

			$state =
				strtolower(
					trim(
						(string)(
							$entry["state"]
							?? $entry["status"]
							?? ''
						)
					)
				);

			if (
				!in_array(
					$state,
					[
						"unknown",
						"inferred",
						"verified"
					],
					true
				)
			) {
				$state =
					$value !== null
						? "inferred"
						: "unknown";
			}

			if ($value === null) {
				$state = "unknown";
			}

			$strength =
				strtolower(
					trim(
						(string)(
							$entry["strength"]
							?? ''
						)
					)
				);

			if (
				!in_array(
					$strength,
					[
						"manual",
						"official",
						"external",
						"inferred",
						"unknown",
						"none"
					],
					true
				)
			) {
				$strength =
					$state === "verified"
						? "external"
						: $state;
			}

			// External data cannot mint manual evidence.
			if ($strength === "manual") {
				$strength = "official";
			}
			// Verified requires field-specific provenance;
			// an unsupported verified entry is inferred, so it
			// cannot outrank a supported entry for the field.
			if ($state === "verified"
				&& $this->researchSourceIndexes($entry) === []
				&& $this->researchSourceUrls($entry, $data) === []) {
				$state = "inferred";
				$strength = "inferred";
			}

			if ($state === "unknown") {
				$strength = "unknown";
			}

			$candidate = [
				"field" =>
					$field,

				"value" =>
					$value,

				"state" =>
					$state,

				"strength" =>
					$strength,

				"source_indexes" =>
					$this->researchSourceIndexes(
						$entry
					),

				"source_urls" =>
					$this->researchSourceUrls(
						$entry,
						$data
					)
			];
			if (
				!isset($reported[$field]) ||
				SalesResearchIdentity::rank($candidate) >
					SalesResearchIdentity::rank(
						$reported[$field]
					)
			) {
				$reported[$field] = $candidate;
			}
		}


		$fields = [];

		foreach (
			self::RESEARCH_IDENTITY_FIELDS
				as $field => $maxLength
		) {
			if (isset($reported[$field])) {
				$fields[] =
					$reported[$field];

				continue;
			}

			$value =
				$identity[$field] ?? null;

			if ($value === null) {
				$state = "unknown";
				$strength = "unknown";

			} else {
				$state = "inferred";
				$strength = "inferred";
			}

			$fields[] = [
				"field" =>
					$field,

				"value" =>
					$value,

				"state" =>
					$state,

				"strength" =>
					$strength,

				"source_indexes" =>
					[],

				"source_urls" =>
					[]
			];
		}

		return $fields;
	}


	private function canonicalIdentityField(
		?string $field
	): ?string {
		return SalesResearchIdentity::canonicalField($field);
	}

	/** Source indexes of an entry, deduplicated, order kept. */
	private function researchSourceIndexes(
		array $entry
	): array {
		$indexes = [];

		$raw =
			$entry["source_indexes"]
			?? $entry["source_indices"]
			?? [];

		if (!is_array($raw)) {
			$raw = [
				$raw
			];
		}

		foreach ($raw as $candidate) {
			if (
				!is_int($candidate) &&
				!(
					is_string($candidate) &&
					preg_match(
						'/^\d+$/',
						trim($candidate)
					) === 1
				)
			) {
				continue;
			}

			$index =
				(int)$candidate;

			if (
				$index >= 0 &&
				!in_array(
					$index,
					$indexes,
					true
				)
			) {
				$indexes[] = $index;
			}

			if (count($indexes) >= 50) {
				break;
			}
		}

		return $indexes;
	}


	/**
	 * Every safe source URL of an entry: explicit
	 * source_urls/source_url/url first, then the URLs its
	 * source_indexes resolve to in evidence/sources.
	 * Deduplicated, order kept; unsafe URLs are dropped.
	 */
	private function researchSourceUrls(
		array $entry,
		array $data
	): array {
		$urls = [];

		$candidates = [];

		if (
			isset($entry["source_urls"]) &&
			is_array($entry["source_urls"])
		) {
			$candidates =
				$entry["source_urls"];
		}

		$candidates[] =
			$entry["source_url"] ?? null;

		$candidates[] =
			$entry["url"] ?? null;

		foreach ($candidates as $candidate) {
			$url =
				$this->researchSafeUrl(
					$candidate
				);

			if (
				$url !== null &&
				!in_array(
					$url,
					$urls,
					true
				)
			) {
				$urls[] = $url;
			}
		}

		$evidenceByIndex = [];
		if (isset($data["evidence"]) && is_array($data["evidence"])) {
			foreach ($data["evidence"] as $position => $evidenceEntry) {
				if (!is_array($evidenceEntry)) {
					continue;
				}
				$evidenceIndex =
					isset($evidenceEntry["index"])
					&& is_numeric($evidenceEntry["index"])
						? (int)$evidenceEntry["index"]
						: $position;
				$evidenceByIndex[$evidenceIndex] ??= $evidenceEntry;
			}
		}

		foreach (
			$this->researchSourceIndexes($entry)
				as $index
		) {
			$evidenceEntry =
				$evidenceByIndex[$index] ?? null;

			$candidate =
				is_array($evidenceEntry)
					? (
						$evidenceEntry["url"]
						?? $evidenceEntry["source_url"]
						?? null
					)
					: null;

			if ($candidate === null) {
				$sourceEntry =
					$data["sources"][$index] ?? null;

				$candidate =
					is_array($sourceEntry)
						? (
							$sourceEntry["url"]
							?? $sourceEntry["source_url"]
							?? null
						)
						: $sourceEntry;
			}

			$url =
				$this->researchSafeUrl(
					$candidate
				);

			if (
				$url !== null &&
				!in_array(
					$url,
					$urls,
					true
				)
			) {
				$urls[] = $url;
			}
		}

		return array_slice(
			$urls,
			0,
			50
		);
	}


	private function researchNullableString(
		array $data,
		string $key,
		int $maxLength
	): ?string {
		$value =
			$data[$key] ?? null;

		if ($value === null) {
			return null;
		}

		if (!is_scalar($value)) {
			throw new \RuntimeException(
				"AI Sales Agent returned an invalid research field: " .
				$key .
				"."
			);
		}

		$value =
			trim(
				(string)$value
			);

		if ($value === '') {
			return null;
		}

		if (mb_strlen($value) > $maxLength) {
			$value =
				trim(
					mb_substr(
						$value,
						0,
						$maxLength
					)
				);
		}

		return $value !== ''
			? $value
			: null;
	}


	private function researchArrayField(
		array $data,
		string $key
	): array {
		$value =
			$data[$key] ?? [];

		if (!is_array($value)) {
			throw new \RuntimeException(
				"AI Sales Agent returned invalid research " .
				$key .
				"."
			);
		}

		return array_values(
			$value
		);
	}


	private function researchSafeUrl(
		mixed $value
	): ?string {
		if (!is_string($value)) {
			return null;
		}

		$value =
			trim(
				$value
			);

		if ($value === '') {
			return null;
		}

		$scheme =
			strtolower(
				(string)parse_url(
					$value,
					PHP_URL_SCHEME
				)
			);

		$host =
			parse_url(
				$value,
				PHP_URL_HOST
			);

		if (
			!in_array(
				$scheme,
				[
					"http",
					"https"
				],
				true
			) ||
			!is_string($host) ||
			trim($host) === ''
		) {
			return null;
		}

		return mb_substr(
			$value,
			0,
			2000
		);
	}


	private function researchSources(
		array $data
	): array {
		$sources = [];

		foreach (
			$this->researchArrayField(
				$data,
				"sources"
			) as $entry
		) {
			$url = null;

			if (is_string($entry)) {
				$url =
					$this->researchSafeUrl(
						$entry
					);

			} elseif (is_array($entry)) {
				$url =
					$this->researchSafeUrl(
						$entry["url"]
						?? $entry["source_url"]
						?? null
					);
			}

			if ($url !== null) {
				$sources[] = $url;
			}

			if (count($sources) >= 50) {
				break;
			}
		}

		return array_slice(
			SalesResearchIdentity::dedupeUrls($sources),
			0,
			50
		);
	}


	private function researchClaimStatus(
		mixed $value
	): string {
		if (!is_string($value)) {
			return "inferred";
		}

		$status =
			strtolower(
				trim(
					$value
				)
			);

		if (
			in_array(
				$status,
				[
					"verified",
					"confirmed"
				],
				true
			)
		) {
			return "verified";
		}

		if (
			in_array(
				$status,
				[
					"unknown",
					"uncertain",
					"unverified"
				],
				true
			)
		) {
			return "unknown";
		}

		return "inferred";
	}


	private function researchEntryString(
		array $entry,
		array $keys,
		int $maxLength
	): ?string {
		foreach ($keys as $key) {
			$value =
				$entry[$key] ?? null;

			if (
				is_scalar($value) &&
				trim((string)$value) !== ''
			) {
				return mb_substr(
					trim(
						(string)$value
					),
					0,
					$maxLength
				);
			}
		}

		return null;
	}


	private function researchClaims(
		array $data
	): array {
		$claims = [];

		foreach (
			$this->researchArrayField(
				$data,
				"claims"
			) as $entry
		) {
			if (is_string($entry)) {
				$entry = [
					"text" =>
						$entry
				];
			}

			if (!is_array($entry)) {
				continue;
			}

			$field =
				$this->researchEntryString(
					$entry,
					[
						"field",
						"name",
						"attribute"
					],
					100
				);

			$text =
				$this->researchEntryString(
					$entry,
					[
						"text",
						"claim",
						"value",
						"statement"
					],
					2000
				);

			if (
				$field === null &&
				$text === null
			) {
				continue;
			}

			// Every source of the claim is kept, not just
			// the first: indexes into evidence/sources and
			// all resolved URLs, with source_url as the
			// legacy first-URL mirror.
			$sourceIndexes =
				$this->researchSourceIndexes(
					$entry
				);

			$sourceUrls =
				$this->researchSourceUrls(
					$entry,
					$data
				);

			$claims[] = [
				"field" =>
					$field,

				"text" =>
					$text,

				"strength" =>
					is_string($entry["strength"] ?? null)
						? strtolower(
								trim($entry["strength"])
							)
						: null,

				"status" =>
					$this->researchClaimStatus(
						$entry["status"]
						?? $entry["confidence"]
						?? $entry["level"]
						?? $entry["verification"]
						?? null
					),

				"source_indexes" =>
					$sourceIndexes,

				"source_urls" =>
					$sourceUrls,

				"source_url" =>
					$sourceUrls[0] ?? null
			];

			if (count($claims) >= 100) {
				break;
			}
		}

		return $claims;
	}


	private function researchUnknowns(
		array $data
	): array {
		$unknowns = [];
		$seenUnknowns = [];

		foreach (
			$this->researchArrayField(
				$data,
				"unknowns"
			) as $entry
		) {
			$text = null;

			if (is_string($entry)) {
				$text =
					trim(
						$entry
					) !== ''
						? mb_substr(
							trim(
								$entry
							),
							0,
							500
						)
						: null;

			} elseif (is_array($entry)) {
				$text =
					$this->researchEntryString(
						$entry,
						[
							"text",
							"field",
							"name",
							"claim"
						],
						500
					);
			}

			if ($text !== null) {
				$key =
					SalesResearchIdentity::dedupeKey($text);

				if (!isset($seenUnknowns[$key])) {
					$seenUnknowns[$key] = true;
					$unknowns[] = $text;
				}
			}

			if (count($unknowns) >= 100) {
				break;
			}
		}

		return $unknowns;
	}


	private function researchEvidence(
		array $data
	): array {
		$evidence = [];

		foreach (
			$this->researchArrayField(
				$data,
				"evidence"
			) as $position => $entry
		) {
			if (!is_array($entry)) {
				continue;
			}

			$field =
				$this->researchEntryString(
					$entry,
					[
						"field",
						"name",
						"attribute"
					],
					100
				);

			$text =
				$this->researchEntryString(
					$entry,
					[
						"quote",
						"snippet",
						"text",
						"evidence",
						"claim"
					],
					2000
				);

			$sourceUrl =
				$this->researchSafeUrl(
					$entry["url"]
					?? $entry["source_url"]
					?? null
				);

			// The agent's own index is the identity claims
			// reference; fall back to the list position for
			// legacy entries without one.
			$index =
				isset($entry["index"]) &&
				is_numeric($entry["index"]) &&
				(int)$entry["index"] >= 0
					? (int)$entry["index"]
					: $position;

			$title =
				$this->researchEntryString(
					$entry,
					["title"],
					500
				);

			if (
				$text === null &&
				$sourceUrl === null &&
				$title === null
			) {
				continue;
			}

			$domain = null;

			if ($sourceUrl !== null) {
				$host =
					parse_url(
						$sourceUrl,
						PHP_URL_HOST
					);

				if (is_string($host)) {
					$domain =
						strtolower(
							trim(
								$host
							)
						);
				}
			}

			if ($domain === null) {
				$providedDomain =
					$this->researchEntryString(
						$entry,
						[
							"domain"
						],
						255
					);

				if (
					$providedDomain !== null &&
					preg_match(
						'/^[A-Za-z0-9.-]+$/',
						$providedDomain
					) === 1
				) {
					$domain =
						strtolower(
							$providedDomain
						);
				}
			}

			$evidence[] = [
				"index" =>
					$index,

				"url" =>
					$sourceUrl,

				"source_type" =>
					$this->researchEntryString(
						$entry,
						["source_type"],
						50
					),

				"title" =>
					$title,

				"page_kind" =>
					$this->researchEntryString(
						$entry,
						["page_kind"],
						50
					),

				"retrieved" =>
					$this->researchRetrievedFlag(
						$entry["retrieved"] ?? null
					),

				"corroborated" =>
					$this->researchBooleanFlag(
						$entry["corroborated"] ?? null
					),

				// Legacy mirrors for existing consumers.
				"field" =>
					$field,

				"text" =>
					$text,

				"source_url" =>
					$sourceUrl,

				"domain" =>
					$domain
			];

			if (count($evidence) >= 100) {
				break;
			}
		}

		return $evidence;
	}


	/**
	 * retrieved is either a boolean or a retrieval
	 * timestamp string; both are preserved, anything else
	 * becomes null (unknown, never fabricated).
	 */
	private function researchRetrievedFlag(
		mixed $value
	): bool|string|null {
		if (is_bool($value)) {
			return $value;
		}

		if (
			is_string($value) &&
			trim($value) !== ''
		) {
			return mb_substr(
				trim($value),
				0,
				64
			);
		}

		return null;
	}


	private function researchBooleanFlag(
		mixed $value
	): ?bool {
		if (is_bool($value)) {
			return $value;
		}

		if ($value === 1 || $value === 0) {
			return $value === 1;
		}

		if (is_string($value)) {
			$normalized =
				strtolower(
					trim($value)
				);

			if (
				in_array(
					$normalized,
					["true", "yes", "1"],
					true
				)
			) {
				return true;
			}

			if (
				in_array(
					$normalized,
					["false", "no", "0"],
					true
				)
			) {
				return false;
			}
		}

		return null;
	}


    public function qualifyCompany(
        array $company,
        ?int $timeout = null
    ): array {
        $companyName =
            trim(
                (string)(
                    $company["company_name"] ?? ''
                )
            );

        if ($companyName === '') {
            throw new \InvalidArgumentException(
                "Company name is required for qualification."
            );
        }


        $researchSummary =
            trim(
                (string)(
                    $company["research_summary"] ?? ''
                )
            );

        if ($researchSummary === '') {
            throw new \InvalidArgumentException(
                "Company research is required before qualification."
            );
        }


        $payload = [
            "name" =>
                $companyName,

            "market" =>
                $company["market"] ?? null,

            "country" =>
                $company["country"] ?? null,

            "city" =>
                $company["city"] ?? null,

            "industry" =>
                $company["industry"] ?? null,

            "language" =>
                $company["language"] ?? null,

            "research_summary" =>
                $researchSummary,

            "inventory_context" =>
                $company[
                    "research_inventory_context"
                ] ?? null
        ];


        $data =
            $this->postJson(
                $this->resolveEndpointUrl(
                    "qualify-company"
                ),
                $payload,
                $timeout ?? 60
            );


        $score =
            (int)(
                $data["score"] ?? -1
            );

        $level =
            strtoupper(
                trim(
                    (string)(
                        $data["level"] ?? ''
                    )
                )
            );

        $reason =
            trim(
                (string)(
                    $data["reason"] ?? ''
                )
            );


        if (
            $score < 0 ||
            $score > 100
        ) {
            throw new \RuntimeException(
                "AI Sales Agent returned an invalid qualification score."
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
            throw new \RuntimeException(
                "AI Sales Agent returned an invalid qualification level."
            );
        }

        if ($reason === '') {
            throw new \RuntimeException(
                "AI Sales Agent returned an empty qualification reason."
            );
        }


        return [
            "score" =>
                $score,

            "level" =>
                $level,

            "reason" =>
                $reason,

            "model" =>
                $data["model"] ?? null
        ];
    }


    public function findCompanyContacts(
        array $company,
        ?int $timeout = null,
        array $evidenceUrls = [],
        ?string $executionProfile = null
    ): array {
        if (
            $executionProfile !== null &&
            $executionProfile !==
                self::ASYNC_CONTACT_PROFILE
        ) {
            throw new \InvalidArgumentException(
                "Unknown contact discovery execution profile."
            );
        }
        $companyName =
            trim(
                (string)(
                    $company["company_name"] ?? ''
                )
            );

        if ($companyName === '') {
            throw new \InvalidArgumentException(
                "Company name is required for contact search."
            );
        }


        $payload = [
            "name" =>
                $companyName,

            "website" =>
                $company["website"] ?? null,

            "domain" =>
                $company["domain"] ?? null,

            "market" =>
                $company["market"] ?? null,

            "country" =>
                $company["country"] ?? null,

            "city" =>
                $company["city"] ?? null,

            "industry" =>
                $company["industry"] ?? null,

            "language" =>
                $company["language"] ?? null,

            "research_summary" =>
                $company["research_summary"] ?? null
        ];

        // Async verified discovery (Phase 2) additionally
        // hands the agent the official evidence URLs from
        // stored research so it can start from verified
        // sources instead of rediscovering the company.
        // The synchronous workflow sends neither field and
        // keeps its exact previous payload.
        if ($executionProfile !== null) {
            // The profile is a PHP-side budget label; the
            // agent request schema carries evidence_urls
            // only.
            $payload["evidence_urls"] =
                array_values($evidenceUrls);
        }


        $effectiveTimeout =
            $executionProfile ===
                self::ASYNC_CONTACT_PROFILE
                ? max(
                    1,
                    min(
                        $timeout ??
                            self::ASYNC_CONTACT_TIMEOUT_SECONDS,
                        self::ASYNC_CONTACT_TIMEOUT_SECONDS
                    )
                )
                : ($timeout ?? 120);

        $data =
            $this->postJson(
                $this->resolveEndpointUrl(
                    "find-company-contacts"
                ),
                $payload,
                $effectiveTimeout
            );


        $contacts =
            $data["contacts"] ?? null;

        if (!is_array($contacts)) {
            throw new \RuntimeException(
                "AI Sales Agent returned invalid company contacts."
            );
        }


        return [
            "contacts" =>
                array_values(
                    $contacts
                ),

            // Phase 2 contract (tolerated as missing for
            // older agents): outcome COMPLETED |
            // NO_CONTACTS_FOUND | INSUFFICIENT_EVIDENCE
            // plus structured diagnostics.
            "outcome" =>
                isset($data["outcome"]) &&
                is_string($data["outcome"])
                    ? $data["outcome"]
                    : (isset($data["status"]) &&
                        is_string($data["status"])
                        ? $data["status"]
                        : null),

            "diagnostics" =>
                isset($data["diagnostics"]) &&
                is_array($data["diagnostics"])
                    ? $data["diagnostics"]
                    : null,

            "model" =>
                $data["model"] ?? null
        ];
    }
}