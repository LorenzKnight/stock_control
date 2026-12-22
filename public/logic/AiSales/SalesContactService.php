<?php

namespace App\AiSales;

class SalesContactService
{
	private SalesContactRepository $repository;

	public function __construct(
		SalesContactRepository $repository
	) {
		$this->repository = $repository;
	}

	public function getContactsByCompany(
		int $salesCompanyId,
		string $search = ''
	): array {
		if ($salesCompanyId <= 0) {
			throw new \InvalidArgumentException(
				"Invalid sales company ID."
			);
		}

		$search = trim($search);

		$result = $this->repository->findByCompanyId(
			$salesCompanyId,
			$search
		);

		if (
			empty($result["success"]) ||
			empty($result["data"])
		) {
			return [];
		}

		$contacts = array_values(
			$result["data"]
		);

		foreach ($contacts as &$contact) {
			$contact["full_name"] = trim(
				(string)($contact["first_name"] ?? '') .
				' ' .
				(string)($contact["last_name"] ?? '')
			);

			if ($contact["full_name"] === '') {
				// Generic/department contacts may have no
				// person name; label them by department or
				// channel instead of inventing a name.
				$contact["full_name"] = trim(
					(string)($contact["department"] ?? '')
				) ?: trim(
					(string)($contact["email"] ?? '')
				);
			}

			foreach (
				["confidence_score", "relevance_score"]
				as $scoreKey
			) {
				$contact[$scoreKey] =
					isset($contact[$scoreKey]) &&
					$contact[$scoreKey] !== ''
						? (int)$contact[$scoreKey]
						: null;
			}

			$contact["is_primary"] =
				$this->isDatabaseTrue(
					$contact["is_primary"] ?? false
				);

			$contact["do_not_contact"] =
				$this->isDatabaseTrue(
					$contact["do_not_contact"] ?? false
				);
		}

		unset($contact);

		return $contacts;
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


	public function saveFoundContacts(
		int $salesCompanyId,
		array $contacts,
		int $userId
	): array {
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


		$existingResult =
			$this->repository->findByCompanyId(
				$salesCompanyId
			);


		$existingContacts =
			[];

		if (
			!empty($existingResult["success"]) &&
			!empty($existingResult["data"])
		) {
			$existingContacts =
				array_values(
					$existingResult["data"]
				);
		}


		$createdContacts =
			[];


		foreach ($contacts as $contact) {
			$firstName =
				trim(
					(string)(
						$contact["first_name"] ?? ''
					)
				);

			if ($firstName === '') {
				continue;
			}


			$lastName =
				$this->nullableString(
					$contact["last_name"] ?? null
				);

			$email =
				$this->nullableString(
					$contact["email"] ?? null
				);

			$linkedinUrl =
				$this->nullableString(
					$contact["linkedin_url"] ?? null
				);


			if (
				$this->contactAlreadyExists(
					$existingContacts,
					$firstName,
					$lastName,
					$email,
					$linkedinUrl
				)
			) {
				continue;
			}


			$salesContactId =
				$this->repository->create(
					[
						"sales_company_id" =>
							$salesCompanyId,

						"first_name" =>
							$firstName,

						"last_name" =>
							$lastName,

						"job_title" =>
							$this->nullableString(
								$contact["job_title"]
									?? null
							),

						"email" =>
							$email,

						"phone" =>
							$this->nullableString(
								$contact["phone"]
									?? null
							),

						"linkedin_url" =>
							$linkedinUrl,

						"source_url" =>
							$this->nullableString(
								$contact["source_url"]
									?? null
							),

						"source_type" =>
							$this->nullableString(
								$contact["source_type"]
									?? null
							),

						"language" =>
							$this->nullableString(
								$contact["language"]
									?? null
							),

						"is_primary" =>
							(bool)(
								$contact["is_primary"]
									?? false
							),

						"do_not_contact" =>
							false,

						"created_by" =>
							$userId
					]
				);


			$createdContacts[] = [
				"sales_contact_id" =>
					$salesContactId,

				"first_name" =>
					$firstName,

				"last_name" =>
					$lastName
			];


			$existingContacts[] =
				$contact;
		}


		return $createdContacts;
	}


	private function contactAlreadyExists(
		array $contacts,
		string $firstName,
		?string $lastName,
		?string $email,
		?string $linkedinUrl
	): bool {
		foreach ($contacts as $contact) {
			$existingEmail =
				strtolower(
					trim(
						(string)(
							$contact["email"] ?? ''
						)
					)
				);

			$existingLinkedin =
				strtolower(
					trim(
						(string)(
							$contact["linkedin_url"] ?? ''
						)
					)
				);


			if (
				$email !== null &&
				$existingEmail !== '' &&
				$existingEmail === strtolower(
					$email
				)
			) {
				return true;
			}


			if (
				$linkedinUrl !== null &&
				$existingLinkedin !== '' &&
				$existingLinkedin === strtolower(
					$linkedinUrl
				)
			) {
				return true;
			}


			$existingFirstName =
				strtolower(
					trim(
						(string)(
							$contact["first_name"] ?? ''
						)
					)
				);

			$existingLastName =
				strtolower(
					trim(
						(string)(
							$contact["last_name"] ?? ''
						)
					)
				);


			if (
				$existingFirstName ===
					strtolower(
						$firstName
					) &&
				$existingLastName ===
					strtolower(
						(string)$lastName
					)
			) {
				return true;
			}
		}


		return false;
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


	public function getPrimaryContactByCompany(
		int $salesCompanyId
	): ?array {
		$contacts =
			$this->getContactsByCompany(
				$salesCompanyId
			);


		foreach ($contacts as $contact) {
			if (
				!empty(
					$contact["is_primary"]
				)
			) {
				return $contact;
			}
		}


		return null;
	}

	/**
	 * Persist verified contact-discovery results (Phase 2).
	 *
	 * Incoming contacts are untrusted agent output: fields
	 * are normalized/bounded, invalid channels dropped, and
	 * an agent claim of MANUAL verification is downgraded
	 * (only a human may mint manual evidence). Contacts
	 * without any usable channel (email, phone, WhatsApp,
	 * contact form, LinkedIn) are skipped.
	 *
	 * Deduplication against existing rows (and within the
	 * batch) uses normalized email / LinkedIn, and
	 * digit-normalized phone / WhatsApp / normalized
	 * contact-form URL when the identities are compatible
	 * (same name, or one side generic/nameless), so a
	 * shared switchboard number never merges two different
	 * people. Historical contacts are never deleted.
	 *
	 * Merge rules: existing values are never overwritten
	 * with different ones; only missing fields are filled.
	 * Verification status only ever upgrades (never
	 * downgrades), and manual rows (source_type MANUAL or
	 * verification MANUAL) keep their scores/evidence.
	 * REJECTED and do_not_contact rows are left untouched.
	 * Scores of non-manual rows refresh from the latest
	 * discovery; relevance (sales ranking) and confidence
	 * (channel certainty) stay independent.
	 *
	 * Primary: an existing primary is never unset. When no
	 * primary exists, the eligible contact (not
	 * do_not_contact / REJECTED, with a usable channel)
	 * with the highest relevance — preferring verified
	 * contacts, then confidence — becomes primary.
	 *
	 * @return array{created: int, updated: int,
	 *               skipped: int,
	 *               primary_contact_id: ?int,
	 *               contact_ids: int[]}
	 */
	public function persistDiscoveredContacts(
		int $salesCompanyId,
		array $contacts,
		int $userId
	): array {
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

		$existingResult =
			$this->repository->findByCompanyId(
				$salesCompanyId
			);
		$existing = [];
		if (
			!empty($existingResult["success"]) &&
			!empty($existingResult["data"])
		) {
			$existing = array_values(
				$existingResult["data"]
			);
		}

		$created = 0;
		$updated = 0;
		$skipped = 0;
		$contactIds = [];

		foreach ($contacts as $raw) {
			if (!is_array($raw)) {
				$skipped++;
				continue;
			}
			$incoming = $this->normalizeDiscovered($raw);
			if ($incoming === null) {
				$skipped++;
				continue;
			}

			$matchIndex = $this->findDuplicateIndex(
				$existing,
				$incoming
			);

			if ($matchIndex === null) {
				$id = $this->repository->create(
					[
						"sales_company_id" =>
							$salesCompanyId,
						"first_name" =>
							$incoming["first_name"],
						"last_name" =>
							$incoming["last_name"],
						"job_title" =>
							$incoming["job_title"],
						"email" => $incoming["email"],
						"phone" => $incoming["phone"],
						"linkedin_url" =>
							$incoming["linkedin_url"],
						"source_url" =>
							$incoming["source_url"],
						"source_type" =>
							$incoming["source_type"],
						"language" =>
							$incoming["language"],
						"is_primary" => false,
						"do_not_contact" => false,
						"contact_type" =>
							$incoming["contact_type"],
						"department" =>
							$incoming["department"],
						"whatsapp" =>
							$incoming["whatsapp"],
						"contact_form_url" =>
							$incoming["contact_form_url"],
						"verification_status" =>
							$incoming[
								"verification_status"
							],
						"confidence_score" =>
							$incoming["confidence_score"],
						"relevance_score" =>
							$incoming["relevance_score"],
						"evidence" =>
							$incoming["evidence"],
						"discovered_at" =>
							$incoming["discovered_at"],
						"created_by" => $userId,
					]
				);
				$incoming["sales_contact_id"] = $id;
				$incoming["is_primary"] = false;
				$incoming["do_not_contact"] = false;
				$existing[] = $incoming;
				$contactIds[] = $id;
				$created++;
				continue;
			}

			$current = $existing[$matchIndex];
			$contactIds[] =
				(int)$current["sales_contact_id"];

			if (
				strtoupper(trim((string)(
					$current["verification_status"] ?? ''
				))) === "REJECTED" ||
				$this->isDatabaseTrue(
					$current["do_not_contact"] ?? false
				)
			) {
				// Never resurrect or re-channel a
				// rejected / do-not-contact row.
				$skipped++;
				continue;
			}

			$changes = $this->mergeDiscovered(
				$current,
				$incoming
			);
			if ($changes === []) {
				$skipped++;
				continue;
			}
			$changes["updated_at"] =
				date("Y-m-d H:i:s");
			$this->repository->update(
				(int)$current["sales_contact_id"],
				$changes
			);
			$existing[$matchIndex] = array_merge(
				$current,
				$changes
			);
			$updated++;
		}

		$primaryId = $this->ensurePrimaryContact(
			$existing
		);

		return [
			"created" => $created,
			"updated" => $updated,
			"skipped" => $skipped,
			"primary_contact_id" => $primaryId,
			"contact_ids" => array_values(
				array_unique($contactIds)
			),
		];
	}


	/** Normalize one agent contact, or null to skip it. */
	private function normalizeDiscovered(
		array $raw
	): ?array {
		$firstName = $this->boundedString(
			$raw["first_name"] ?? null,
			150
		);
		$lastName = $this->boundedString(
			$raw["last_name"] ?? null,
			150
		);
		if ($firstName === null) {
			$name = $this->boundedString(
				$raw["name"] ?? null,
				300
			);
			if ($name !== null) {
				$parts = preg_split('/\s+/', $name, 2);
				if (is_array($parts) && $parts !== []) {
					$firstName = $parts[0];
					$lastName = $lastName ??
						(isset($parts[1])
							? mb_substr(
								$parts[1],
								0,
								150
							)
							: null);
				}
			}
		}

		$email = $this->boundedString(
			$raw["email"] ?? null,
			255
		);
		if (
			$email !== null &&
			filter_var($email, FILTER_VALIDATE_EMAIL)
				=== false
		) {
			$email = null;
		}
		if ($email !== null) {
			$email = strtolower($email);
		}

		$phone = $this->boundedString(
			$raw["phone"] ?? null,
			100
		);
		$whatsapp = $this->boundedString(
			$raw["whatsapp"] ?? null,
			100
		);
		$linkedin = $this->httpUrl(
			$raw["linkedin_url"] ?? null
		);
		$formUrl = $this->httpUrl(
			$raw["contact_form_url"] ?? null
		);

		if (
			$email === null &&
			$this->digits($phone) === '' &&
			$this->digits($whatsapp) === '' &&
			$linkedin === null &&
			$formUrl === null
		) {
			return null;
		}

		$verification = strtoupper(trim((string)(
			$raw["verification_status"] ?? ''
		)));
		// Agent vocabulary (Phase 2 contract):
		// OFFICIAL_PUBLISHED and
		// EXTERNALLY_CORROBORATED are both verified
		// channels; UNVERIFIED_SUGGESTION is not. The
		// agent cannot mint manual evidence.
		// Preserve the granular provenance for the UI:
		// officially published vs externally
		// corroborated vs unverified suggestion. The
		// agent cannot mint MANUAL evidence.
		$verification = match ($verification) {
			"OFFICIAL", "OFFICIAL_PUBLISHED" =>
				"OFFICIAL_PUBLISHED",
			"EXTERNALLY_CORROBORATED" =>
				"EXTERNALLY_CORROBORATED",
			"VERIFIED" => "VERIFIED",
			"INFERRED" => "INFERRED",
			"REJECTED" => "REJECTED",
			default => "UNVERIFIED_SUGGESTION",
		};

		$evidence = $raw["evidence"] ?? null;
		if (is_array($evidence)) {
			// Agent sends provenance entries as a list
			// of strings; store one per line.
			$evidence = implode(
				"\n",
				array_filter(
					array_map(
						fn ($entry): string =>
							is_string($entry)
								? trim($entry)
								: '',
						$evidence
					)
				)
			);
		}
		$evidence = $this->boundedString(
			is_string($evidence) ? $evidence : null,
			2000
		);
		if ($evidence !== null) {
			$evidence =
				SalesAiDraftJobRepository::sanitizeError(
					$evidence
				);
		}

		$discoveredAt = null;
		$rawDiscovered = $raw["discovered_at"] ?? null;
		if (
			is_string($rawDiscovered) &&
			trim($rawDiscovered) !== ''
		) {
			$timestamp = strtotime($rawDiscovered);
			if ($timestamp !== false) {
				$discoveredAt = date(
					"Y-m-d H:i:s",
					$timestamp
				);
			}
		}

		return [
			"first_name" => $firstName,
			"last_name" => $lastName,
			"job_title" => $this->boundedString(
				$raw["job_title"] ?? null,
				255
			),
			"email" => $email,
			"phone" => $phone,
			"linkedin_url" => $linkedin,
			"source_url" => $this->httpUrl(
				$raw["source_url"] ?? null
			),
			"source_type" => $this->boundedString(
				isset($raw["source_type"])
					? strtoupper(trim((string)
						$raw["source_type"]))
					: null,
				30
			),
			"language" => $this->boundedString(
				$raw["language"] ?? null,
				10
			),
			"contact_type" => $this->boundedString(
				$raw["contact_type"] ?? null,
				30
			),
			"department" => $this->boundedString(
				$raw["department"] ?? null,
				150
			),
			"whatsapp" => $whatsapp,
			"contact_form_url" => $formUrl,
			"verification_status" => $verification,
			"confidence_score" => $this->score(
				$raw["confidence_score"] ?? null
			),
			"relevance_score" => $this->score(
				$raw["relevance_score"] ?? null
			),
			"evidence" => $evidence,
			"discovered_at" => $discoveredAt ??
				date("Y-m-d H:i:s"),
			"agent_is_primary" =>
				!empty($raw["is_primary"]),
		];
	}


	private function findDuplicateIndex(
		array $existing,
		array $incoming
	): ?int {
		foreach ($existing as $index => $current) {
			if (
				$incoming["email"] !== null &&
				strtolower(trim((string)(
					$current["email"] ?? ''
				))) === $incoming["email"]
			) {
				return $index;
			}
			if (
				$incoming["linkedin_url"] !== null &&
				$this->normalizeUrl(
					$current["linkedin_url"] ?? null
				) === $this->normalizeUrl(
					$incoming["linkedin_url"]
				)
			) {
				return $index;
			}
		}

		// Shared channels (switchboard phone, WhatsApp,
		// contact form) only dedupe compatible identities.
		foreach ($existing as $index => $current) {
			if (
				!$this->identitiesCompatible(
					$current,
					$incoming
				)
			) {
				continue;
			}
			$incomingNumbers = array_filter([
				$this->digits($incoming["phone"]),
				$this->digits($incoming["whatsapp"]),
			]);
			$currentNumbers = array_filter([
				$this->digits($current["phone"] ?? null),
				$this->digits(
					$current["whatsapp"] ?? null
				),
			]);
			foreach ($incomingNumbers as $number) {
				if (
					strlen($number) >= 7 &&
					in_array(
						$number,
						$currentNumbers,
						true
					)
				) {
					return $index;
				}
			}
			if (
				$incoming["contact_form_url"] !== null &&
				$this->normalizeUrl(
					$current["contact_form_url"] ?? null
				) === $this->normalizeUrl(
					$incoming["contact_form_url"]
				)
			) {
				return $index;
			}
		}

		return null;
	}


	private function identitiesCompatible(
		array $current,
		array $incoming
	): bool {
		$currentName = $this->normalizedName($current);
		$incomingName = $this->normalizedName($incoming);
		if (
			$currentName === '' ||
			$incomingName === '' ||
			$currentName === $incomingName
		) {
			return true;
		}
		foreach ([$current, $incoming] as $contact) {
			$type = strtoupper(trim((string)(
				$contact["contact_type"] ?? ''
			)));
			if (
				in_array(
					$type,
					[
						"GENERIC", "GENERIC_CORPORATE",
						"DEPARTMENT", "CONTACT_FORM",
						"PHONE", "WHATSAPP",
					],
					true
				)
			) {
				return true;
			}
		}
		return false;
	}


	private function normalizedName(array $contact): string
	{
		$name = trim(
			(string)($contact["first_name"] ?? '') .
			' ' .
			(string)($contact["last_name"] ?? '')
		);
		return strtolower(
			preg_replace('/\s+/', ' ', $name) ?? $name
		);
	}


	/**
	 * Changes to apply to an existing row: missing fields
	 * filled, verification only upgraded, manual rows keep
	 * scores/evidence, nothing overwritten with a
	 * different value.
	 */
	private function mergeDiscovered(
		array $current,
		array $incoming
	): array {
		$manual =
			strtoupper(trim((string)(
				$current["source_type"] ?? ''
			))) === "MANUAL" ||
			strtoupper(trim((string)(
				$current["verification_status"] ?? ''
			))) === "MANUAL";

		$changes = [];
		$fillFields = [
			"first_name", "last_name", "job_title",
			"email", "phone", "linkedin_url",
			"source_url", "source_type", "language",
			"contact_type", "department", "whatsapp",
			"contact_form_url",
		];
		foreach ($fillFields as $field) {
			$currentValue = $current[$field] ?? null;
			if (
				($currentValue === null ||
					trim((string)$currentValue) === '') &&
				$incoming[$field] !== null
			) {
				$changes[$field] = $incoming[$field];
			}
		}

		$currentRank = $this->verificationRank(
			$current["verification_status"] ?? null
		);
		$incomingRank = $this->verificationRank(
			$incoming["verification_status"]
		);
		$upgraded = $incomingRank > $currentRank;
		if ($upgraded && !$manual) {
			$changes["verification_status"] =
				$incoming["verification_status"];
		}

		if (!$manual) {
			foreach (
				["confidence_score", "relevance_score"]
				as $field
			) {
				if ($incoming[$field] === null) {
					continue;
				}
				$currentValue = $current[$field] ?? null;
				if (
					$currentValue === null ||
					$currentValue === '' ||
					(int)$currentValue !==
						$incoming[$field]
				) {
					$changes[$field] =
						$incoming[$field];
				}
			}
			if (
				$incoming["evidence"] !== null &&
				(empty($current["evidence"]) ||
					$upgraded)
			) {
				$changes["evidence"] =
					$incoming["evidence"];
			}
			if (empty($current["discovered_at"])) {
				$changes["discovered_at"] =
					$incoming["discovered_at"];
			}
		}

		return $changes;
	}


	private function verificationRank(
		mixed $status
	): int {
		return match (
			strtoupper(trim((string)($status ?? '')))
		) {
			"MANUAL" => 5,
			"OFFICIAL_PUBLISHED" => 4,
			"VERIFIED" => 3,
			"EXTERNALLY_CORROBORATED" => 3,
			"INFERRED" => 2,
			"UNVERIFIED", "UNVERIFIED_SUGGESTION" => 1,
			default => 0,
		};
	}


	/**
	 * Keep an existing primary; otherwise promote the
	 * highest-relevance eligible contact (verified pool
	 * preferred, confidence breaks relevance ties).
	 * Returns the primary contact id or null.
	 */
	private function ensurePrimaryContact(
		array $contacts
	): ?int {
		foreach ($contacts as $contact) {
			if (
				$this->isDatabaseTrue(
					$contact["is_primary"] ?? false
				)
			) {
				return (int)(
					$contact["sales_contact_id"] ?? 0
				) ?: null;
			}
		}

		$eligible = array_filter(
			$contacts,
			function (array $contact): bool {
				if (
					$this->isDatabaseTrue(
						$contact["do_not_contact"] ??
							false
					) ||
					strtoupper(trim((string)(
						$contact[
							"verification_status"
						] ?? ''
					))) === "REJECTED"
				) {
					return false;
				}
				return
					!empty($contact["email"]) ||
					!empty($contact["whatsapp"]) ||
					!empty($contact["contact_form_url"]) ||
					!empty($contact["phone"]);
			}
		);
		if ($eligible === []) {
			return null;
		}

		$verified = array_filter(
			$eligible,
			fn (array $contact): bool =>
				$this->verificationRank(
					$contact["verification_status"] ??
						null
				) >= 3
		);
		$pool = $verified !== [] ? $verified : $eligible;

		usort(
			$pool,
			function (array $a, array $b): int {
				$relevance =
					(int)($b["relevance_score"] ?? 0) <=>
					(int)($a["relevance_score"] ?? 0);
				if ($relevance !== 0) {
					return $relevance;
				}
				$confidence =
					(int)($b["confidence_score"] ?? 0) <=>
					(int)($a["confidence_score"] ?? 0);
				if ($confidence !== 0) {
					return $confidence;
				}
				return
					(int)($a["sales_contact_id"] ?? 0) <=>
					(int)($b["sales_contact_id"] ?? 0);
			}
		);

		$primary = $pool[0];
		$primaryId =
			(int)($primary["sales_contact_id"] ?? 0);
		if ($primaryId <= 0) {
			return null;
		}
		$this->repository->update(
			$primaryId,
			[
				"is_primary" => true,
				"updated_at" => date("Y-m-d H:i:s"),
			]
		);
		return $primaryId;
	}


	private function boundedString(
		mixed $value,
		int $maxLength
	): ?string {
		if (!is_string($value) && !is_numeric($value)) {
			return null;
		}
		$value = trim((string)$value);
		if ($value === '') {
			return null;
		}
		return mb_substr($value, 0, $maxLength);
	}


	private function httpUrl(mixed $value): ?string
	{
		$url = $this->boundedString($value, 2000);
		if ($url === null) {
			return null;
		}
		$scheme = strtolower(
			(string)parse_url($url, PHP_URL_SCHEME)
		);
		if (!in_array($scheme, ["http", "https"], true)) {
			return null;
		}
		return $url;
	}


	private function normalizeUrl(mixed $value): string
	{
		$url = strtolower(trim((string)($value ?? '')));
		return rtrim($url, '/');
	}


	private function digits(mixed $value): string
	{
		return preg_replace(
			'/\D+/',
			'',
			(string)($value ?? '')
		) ?? '';
	}


	private function score(mixed $value): ?int
	{
		if (!is_numeric($value)) {
			return null;
		}
		return max(0, min(100, (int)round((float)$value)));
	}
}
