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
                    5,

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

        curl_close(
            $curl
        );


        if ($response === false) {
            throw new \RuntimeException(
                "AI Sales Agent request failed: " .
                $curlError
            );
        }


        if (
            $httpCode < 200 ||
            $httpCode >= 300
        ) {
            throw new \RuntimeException(
                "AI Sales Agent returned HTTP {$httpCode}."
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
		array $context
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
				$payload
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
        array $context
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
                $payload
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
        array $request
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
                80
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


	public function researchCompany(
		array $company
	): array {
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
				)
		];


		$data =
			$this->postJson(
				$this->resolveEndpointUrl(
					"research-company"
				),
				$payload,
				120
			);


		return $this->validateResearchResponse(
			$data
		);
	}


	/**
	 * Validate and normalize a research-company response.
	 *
	 * Contract: status/outcome is COMPLETED or
	 * INSUFFICIENT_EVIDENCE; summary is nullable (required only
	 * for COMPLETED); identity fields are nullable strings;
	 * sources, claims, unknowns and evidence are arrays. The
	 * response is untrusted external data: unknown outcome
	 * values and non-array collections are rejected, while
	 * individual unsafe entries (non-http(s) URLs, empty
	 * claims) are dropped instead of failing the research.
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
						"VERIFIED",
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


		$countryCode =
			$this->researchNullableString(
				$data,
				"country_code",
				10
			);

		if ($countryCode !== null) {
			$countryCode =
				strtoupper(
					$countryCode
				);

			if (
				preg_match(
					'/^[A-Z]{2,3}$/',
					$countryCode
				) !== 1
			) {
				$countryCode = null;
			}
		}


		$language =
			$this->researchNullableString(
				$data,
				"language",
				10
			);

		if ($language !== null) {
			$language =
				strtolower(
					$language
				);
		}


		foreach (
			[
				"country" => "verified_country",
				"country_code" => "verified_country_code",
				"city" => "verified_city",
				"business_activity" => "verified_activity"
			] as $canonical => $alias
		) {
			if (
				empty($data[$canonical]) &&
				!empty($data[$alias])
			) {
				$data[$canonical] = $data[$alias];
			}
		}

		return [
			"status" =>
				$outcome,

			"outcome" =>
				$outcome,

			"summary" =>
				$summary,

			"description" =>
				$this->researchNullableString(
					$data,
					"description",
					10000
				),

			"verified_name" =>
				$this->researchNullableString(
					$data,
					"verified_name",
					255
				),

			"country" =>
				$this->researchNullableString(
					$data,
					"country",
					100
				),

			"country_code" =>
				$countryCode,

			"city" =>
				$this->researchNullableString(
					$data,
					"city",
					150
				),

			"industry" =>
				$this->researchNullableString(
					$data,
					"industry",
					150
				),

			"business_activity" =>
				$this->researchNullableString(
					$data,
					"business_activity",
					10000
				),

			"language" =>
				$language,

			"inventory_context" =>
				$this->researchNullableString(
					$data,
					"inventory_context",
					10000
				),

			"sources" =>
				$this->researchSources(
					$data
				),

			"claims" =>
				$this->researchClaims(
					$data
				),

			"unknowns" =>
				$this->researchUnknowns(
					$data
				),

			"evidence" =>
				$this->researchEvidence(
					$data
				),

			"model" =>
				$this->researchNullableString(
					$data,
					"model",
					255
				)
		];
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

			if (
				$url !== null &&
				!in_array(
					$url,
					$sources,
					true
				)
			) {
				$sources[] = $url;
			}

			if (count($sources) >= 50) {
				break;
			}
		}

		return $sources;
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

			$sourceUrl =
				$this->researchSafeUrl(
					$entry["source_url"]
					?? $entry["url"]
					?? null
				);

			if (
				$sourceUrl === null &&
				isset($entry["source_urls"]) &&
				is_array($entry["source_urls"])
			) {
				foreach (
					$entry["source_urls"]
					as $candidate
				) {
					$sourceUrl =
						$this->researchSafeUrl(
							$candidate
						);

					if ($sourceUrl !== null) {
						break;
					}
				}
			}

			if (
				$sourceUrl === null &&
				isset($entry["source_indexes"]) &&
				is_array($entry["source_indexes"])
			) {
				foreach ($entry["source_indexes"] as $idx) {
					$evidenceEntry =
						$data["evidence"][(int)$idx] ?? null;
					$candidate = is_array($evidenceEntry)
						? ($evidenceEntry["url"] ?? null)
						: ($data["sources"][(int)$idx] ?? null);
					$sourceUrl =
						$this->researchSafeUrl($candidate);
					if ($sourceUrl !== null) {
						break;
					}
				}
			}

			$claims[] = [
				"field" =>
					$field,

				"text" =>
					$text,

				"status" =>
					$this->researchClaimStatus(
						$entry["status"]
						?? $entry["confidence"]
						?? $entry["level"]
						?? $entry["verification"]
						?? null
					),

				"source_url" =>
					$sourceUrl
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

			if (
				$text !== null &&
				!in_array(
					$text,
					$unknowns,
					true
				)
			) {
				$unknowns[] = $text;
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
			) as $entry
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
					$entry["source_url"]
					?? $entry["url"]
					?? null
				);

			if (
				$text === null &&
				$sourceUrl === null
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
				"field" =>
					$field,

				"text" =>
					$text,

				"source_url" =>
					$sourceUrl,

				"domain" =>
					$domain,

				"source_type" =>
					$this->researchEntryString(
						$entry,
						["source_type"],
						50
					),

				"page_kind" =>
					$this->researchEntryString(
						$entry,
						["page_kind"],
						50
					),

				"title" =>
					$this->researchEntryString(
						$entry,
						["title"],
						500
					)
			];

			if (count($evidence) >= 100) {
				break;
			}
		}

		return $evidence;
	}


    public function qualifyCompany(
        array $company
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
                60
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
        array $company
    ): array {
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


        $data =
            $this->postJson(
                $this->resolveEndpointUrl(
                    "find-company-contacts"
                ),
                $payload,
                120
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

            "model" =>
                $data["model"] ?? null
        ];
    }
}