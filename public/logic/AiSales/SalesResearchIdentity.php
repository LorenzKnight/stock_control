<?php

namespace App\AiSales;

/**
 * One identity-consistency contract for research evidence.
 *
 * The Python agent, persisted rows and legacy payloads spell the
 * same identity field several ways (``verified_city`` vs ``city``,
 * ``status`` vs ``state``, strength ``none`` vs ``unknown``) and a
 * verified claim can exist while the stored identity_fields entry
 * still says unknown/inferred (Rodasi city, ProAmerican
 * country/city in production), with unknowns claiming the field
 * could not be established.  Every consumer therefore derives the
 * per-field indicator from identity_fields + claims + flat values
 * through this reconciler instead of trusting any single carrier:
 *
 * - field names are canonicalized to the persisted column names;
 * - the strongest compatible state wins per field
 *   (manual > verified > inferred > unknown), so a verified claim
 *   upgrades an unknown/inferred grid entry and a present flat
 *   value is never shown as unknown;
 * - verified requires field-specific provenance (source indexes
 *   or URLs) or explicit manual verification: a stored flat
 *   value, a legacy VERIFIED identity source, or an unsupported
 *   verified entry/claim is inferred, never verified;
 * - unknowns and unknown claims naming an established field are
 *   pruned, and claims/unknowns/sources are de-duplicated;
 * - every unknown statement also has an unknown claim, and the
 *   UI de-duplicates the two carriers by normalized text.
 *
 * The JS card mirrors this algorithm for rows that reach it
 * unreconciled; PHP reconciles on write and on read.
 */
final class SalesResearchIdentity
{
	/** Identity columns and their maximum lengths. */
	public const FIELDS = [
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
		"none" => 0,
		"inferred" => 1,
		"external" => 2,
		"official" => 3,
		"manual" => 4
	];

	/** Canonical field => accepted spellings (agent, legacy, UI). */
	private const FIELD_ALIASES = [
		"verified_name" => [
			"verified_name", "name", "company_name", "legal_name",
			"trading_name", "company", "identity_name"
		],
		"country" => [
			"country", "verified_country", "nation", "country_name"
		],
		"country_code" => [
			"country_code", "verified_country_code",
			"iso_country_code", "iso_code"
		],
		"city" => [
			"city", "verified_city", "headquarters_city",
			"location_city", "municipality", "town"
		],
		"industry" => [
			"industry", "verified_industry", "sector", "vertical"
		],
		"business_activity" => [
			"business_activity", "verified_activity",
			"verified_business_activity", "activity", "operations",
			"business_operations", "business"
		],
		"language" => [
			"language", "verified_language", "primary_language"
		],
		"description" => [
			"description", "verified_description", "summary"
		]
	];

	/**
	 * Field nouns an unknown statement may explicitly name.
	 * Only an explicit noun maps an unknown to a field, so
	 * "legal identity not reconfirmed" stays a general
	 * latest-attempt note instead of contradicting a verified
	 * name.  Keys are accent-folded.
	 */
	private const UNKNOWN_FIELD_NOUNS = [
		"verified_name" => [
			"company name", "verified name", "legal name",
			"trading name", "nombre de la empresa",
			"nombre verificado", "nombre legal", "foretagsnamn"
		],
		"country_code" => [
			"country code", "codigo de pais", "landskod"
		],
		"country" => ["country", "pais", "land"],
		"city" => ["city", "ciudad", "stad", "municipality", "municipio"],
		"business_activity" => [
			"business activity", "activity", "operations",
			"actividad", "verksamhet"
		],
		"industry" => ["industry", "industria", "sector", "bransch"],
		"language" => ["language", "idioma", "sprak"]
	];

	private const UNKNOWN_NEGATIONS = [
		"could not", "couldn't", "cannot", "can not",
		"not established", "not confirmed", "not verified",
		"not reconfirmed", "unknown", "unconfirmed", "unverified",
		"no se pudo", "no pudo", "sin confirmar", "no confirmado",
		"no confirmada", "desconocid", "okand", "inte faststalld"
	];

	public static function fold(string $value): string
	{
		$value = mb_strtolower(trim($value));
		$value = strtr($value, [
			"á" => "a", "à" => "a", "ä" => "a", "â" => "a",
			"é" => "e", "è" => "e", "ë" => "e", "ê" => "e",
			"í" => "i", "ì" => "i", "ï" => "i", "î" => "i",
			"ó" => "o", "ò" => "o", "ö" => "o", "ô" => "o",
			"ú" => "u", "ù" => "u", "ü" => "u", "û" => "u",
			"ñ" => "n", "ç" => "c", "å" => "a", "æ" => "ae",
			"ø" => "o", "ß" => "ss"
		]);
		return $value;
	}

	public static function dedupeKey(string $value): string
	{
		$key = preg_replace(
			'/[^a-z0-9]+/',
			' ',
			self::fold($value)
		);
		return trim((string)$key);
	}

	/** Canonical identity field for a spelling, or null. */
	public static function canonicalField(?string $field): ?string
	{
		if ($field === null) {
			return null;
		}
		$candidate = trim(
			(string)preg_replace(
				'/[^a-z0-9]+/',
				'_',
				mb_strtolower(trim($field))
			),
			'_'
		);
		if ($candidate === '') {
			return null;
		}
		foreach (self::FIELD_ALIASES as $canonical => $aliases) {
			if (in_array($candidate, $aliases, true)) {
				return $canonical;
			}
		}
		return null;
	}

	/**
	 * Canonical claim field: an alias spelling wins, otherwise
	 * the text decides when it names a field (unknown statement
	 * or ``Field: value`` label), otherwise the cleaned label
	 * is kept (``general`` when empty).
	 */
	public static function canonicalClaimField(
		?string $field,
		string $text = ''
	): string {
		$canonical = self::canonicalField($field);
		if ($canonical !== null) {
			return $canonical;
		}
		$unknownField = self::unknownField($text);
		if ($unknownField !== null) {
			return $unknownField;
		}
		if (preg_match(
			'/^(?:verified\s+)?(name|country(?:\s+code)?|city|activity|industry|language)\s*[:\-]/',
			self::fold($text),
			$matches
		) === 1) {
			$labelled = self::canonicalField(
				str_replace(' ', '_', $matches[1])
			);
			if ($labelled !== null) {
				return $labelled;
			}
		}
		$candidate = trim(
			(string)preg_replace(
				'/[^a-z0-9]+/',
				'_',
				mb_strtolower(trim((string)$field))
			),
			'_'
		);
		return $candidate !== '' ? mb_substr($candidate, 0, 100) : 'general';
	}

	/** Field an unknown statement explicitly names, if any. */
	public static function unknownField(string $text): ?string
	{
		$folded = self::fold($text);
		$negated = false;
		foreach (self::UNKNOWN_NEGATIONS as $marker) {
			if (str_contains($folded, $marker)) {
				$negated = true;
				break;
			}
		}
		if (!$negated) {
			return null;
		}
		foreach (self::UNKNOWN_FIELD_NOUNS as $field => $nouns) {
			foreach ($nouns as $noun) {
				if (preg_match(
					'/\b' . preg_quote($noun, '/') . '\b/',
					$folded
				) === 1) {
					return $field;
				}
			}
		}
		return null;
	}

	public static function sourceUrlKey(string $url): string
	{
		$parts = parse_url(trim($url));
		if (!is_array($parts) || empty($parts["host"])) {
			return self::fold($url);
		}
		$host = mb_strtolower((string)$parts["host"]);
		if (str_starts_with($host, "www.")) {
			$host = substr($host, 4);
		}
		$path = rtrim((string)($parts["path"] ?? ''), '/');
		$query = (string)($parts["query"] ?? '');
		return $host . $path . ($query !== '' ? '?' . $query : '');
	}

	/** Safe http(s) URLs, de-duplicated on the normalized URL. */
	public static function dedupeUrls(array $urls): array
	{
		$seen = [];
		$deduped = [];
		foreach ($urls as $url) {
			if (!is_string($url)) {
				continue;
			}
			$url = trim($url);
			$scheme = mb_strtolower(
				(string)parse_url($url, PHP_URL_SCHEME)
			);
			if (!in_array($scheme, ["http", "https"], true)) {
				continue;
			}
			$key = self::sourceUrlKey($url);
			if ($key === '' || isset($seen[$key])) {
				continue;
			}
			$seen[$key] = true;
			$deduped[] = $url;
		}
		return $deduped;
	}

	private static function nullableString(mixed $value): ?string
	{
		if (!is_scalar($value)) {
			return null;
		}
		$value = trim((string)$value);
		return $value !== '' ? $value : null;
	}

	private static function normalizeState(mixed $value, ?string $fieldValue): string
	{
		$state = mb_strtolower(trim((string)($value ?? '')));
		if ($state === "confirmed") {
			$state = "verified";
		}
		if (in_array($state, ["uncertain", "unverified"], true)) {
			$state = "unknown";
		}
		if (!isset(self::STATE_RANK[$state])) {
			$state = $fieldValue !== null ? "inferred" : "unknown";
		}
		if ($fieldValue === null && $state !== "verified") {
			$state = "unknown";
		}
		return $state;
	}

	private static function normalizeStrength(
		mixed $value,
		string $state,
		bool $allowManual
	): string {
		$strength = mb_strtolower(trim((string)($value ?? '')));
		if ($strength === "none" || !isset(self::STRENGTH_RANK[$strength])) {
			$strength = $state === "verified" ? "external" : $state;
		}
		if ($strength === "manual" && !$allowManual) {
			// External data cannot mint manual evidence.
			$strength = "official";
		}
		if ($state === "unknown") {
			$strength = "unknown";
		}
		if ($state === "verified" && in_array($strength, ["unknown", "inferred"], true)) {
			$strength = "external";
		}
		if ($state === "inferred" && $strength === "unknown") {
			$strength = "inferred";
		}
		return $strength;
	}

	private static function sourceIndexes(mixed $indexes): array
	{
		if (!is_array($indexes)) {
			return [];
		}
		$normalized = [];
		foreach ($indexes as $index) {
			if (is_numeric($index) && (int)$index >= 0
				&& !in_array((int)$index, $normalized, true)) {
				$normalized[] = (int)$index;
			}
		}
		return array_slice($normalized, 0, 50);
	}

	private static function entryUrls(array $entry): array
	{
		$urls = [];
		if (isset($entry["source_urls"]) && is_array($entry["source_urls"])) {
			$urls = $entry["source_urls"];
		}
		$urls[] = $entry["source_url"] ?? null;
		return self::dedupeUrls($urls);
	}

	/** Field-specific provenance for a verified assertion. */
	private static function hasProvenance(
		string $strength,
		array $indexes,
		array $urls,
		bool $allowManual
	): bool {
		return $indexes !== [] || $urls !== []
			|| ($allowManual && $strength === "manual");
	}

	/**
	 * Downgrade a verified assertion without provenance.
	 * Existence of a stored value is not evidence for it.
	 *
	 * @return array{0: string, 1: string} state, strength
	 */
	private static function provenanceState(
		string $state,
		string $strength,
		array $indexes,
		array $urls,
		bool $allowManual
	): array {
		if ($state === "verified"
			&& !self::hasProvenance(
				$strength,
				$indexes,
				$urls,
				$allowManual
			)) {
			return ["inferred", "inferred"];
		}
		return [$state, $strength];
	}

	/**
	 * Whether claim text actually supports a field value.
	 * An exact ``Field: value`` label supports it; otherwise
	 * the value must occur as whole tokens (never a misleading
	 * substring such as DO inside Dominican) and must not be
	 * negated by the words immediately before that occurrence.
	 */
	public static function claimSupportsValue(
		string $text,
		?string $value
	): bool {
		if ($value === null || trim($value) === '') {
			return false;
		}
		$label = self::claimLabelValue($text);
		if ($label !== null) {
			return self::dedupeKey($label)
				=== self::dedupeKey($value);
		}
		$claimTokens = array_values(array_filter(
			explode(' ', self::dedupeKey($text)),
			static fn (string $token): bool => $token !== ''
		));
		$valueTokens = array_values(array_filter(
			explode(' ', self::dedupeKey($value)),
			static fn (string $token): bool => $token !== ''
		));
		if ($valueTokens === []
			|| count($valueTokens) > count($claimTokens)) {
			return false;
		}
		$negations = [
			"not", "no", "never", "formerly", "previously",
			"outside", "nunca", "antes", "fuera", "inte",
			"aldrig", "tidigare"
		];
		$lastStart = count($claimTokens) - count($valueTokens);
		for ($start = 0; $start <= $lastStart; $start++) {
			if (array_slice(
				$claimTokens,
				$start,
				count($valueTokens)
			) !== $valueTokens) {
				continue;
			}
			$before = array_slice(
				$claimTokens,
				max(0, $start - 4),
				min(4, $start)
			);
			if (array_intersect($before, $negations) === []) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Normalize identity_fields entries to canonical entries
	 * keyed by field; duplicate spellings keep the strongest.
	 */
	public static function normalizeIdentityFields(
		mixed $entries,
		bool $allowManual
	): array {
		$normalized = [];
		if (!is_array($entries)) {
			return $normalized;
		}
		foreach ($entries as $entry) {
			if (!is_array($entry)) {
				continue;
			}
			$field = self::canonicalField(
				self::nullableString(
					$entry["field"] ?? $entry["name"] ?? $entry["attribute"] ?? null
				)
			);
			if ($field === null) {
				continue;
			}
			$value = self::nullableString(
				$entry["value"] ?? $entry["text"] ?? null
			);
			if ($value !== null) {
				$value = mb_substr($value, 0, self::FIELDS[$field]);
			}
			$state = self::normalizeState(
				$entry["state"] ?? $entry["status"] ?? null,
				$value
			);
			if ($value === null) {
				$state = "unknown";
			}
			$indexes = self::sourceIndexes(
				$entry["source_indexes"] ?? []
			);
			$urls = self::entryUrls($entry);
			$strength = self::normalizeStrength(
				$entry["strength"] ?? null,
				$state,
				$allowManual
			);
			[$state, $strength] = self::provenanceState(
				$state,
				$strength,
				$indexes,
				$urls,
				$allowManual
			);
			$candidate = [
				"field" => $field,
				"value" => $value,
				"state" => $state,
				"strength" => $strength,
				"source_indexes" => $indexes,
				"source_urls" => $urls
			];
			$existing = $normalized[$field] ?? null;
			if ($existing === null
				|| self::rank($candidate) > self::rank($existing)) {
				$normalized[$field] = $candidate;
			}
		}
		return $normalized;
	}

	public static function rank(array $entry): int
	{
		return (self::STATE_RANK[$entry["state"] ?? "unknown"] ?? 0) * 10
			+ (self::STRENGTH_RANK[$entry["strength"] ?? "unknown"] ?? 0);
	}

	/** Value of an explicit ``Field: value`` claim, else null. */
	public static function claimLabelValue(string $text): ?string
	{
		if (preg_match('/^[^:]{1,60}:\s*(.+)$/', trim($text), $matches) !== 1) {
			return null;
		}
		$value = rtrim(trim($matches[1]), '.');
		return $value !== '' ? $value : null;
	}

	/**
	 * Reconcile identity_fields + claims + unknowns + flat
	 * values into one consistent set.  ``$flatValues`` is the
	 * value of record per canonical field (company columns on
	 * read, research flat fields on write); ``$manualFields``
	 * are human-verified canonical fields.
	 *
	 * @return array{identity_fields: array, claims: array,
	 *               unknowns: array, values: array}
	 */
	public static function reconcile(
		array $identityFields,
		array $claims,
		array $unknowns,
		array $flatValues,
		array $manualFields = [],
		bool $allowManual = true
	): array {
		$entries = self::normalizeIdentityFields(
			$identityFields,
			$allowManual
		);

		// Normalize claims first: canonical field, state,
		// strength, de-duplicated sources.
		$normalizedClaims = [];
		foreach ($claims as $claim) {
			if (is_string($claim)) {
				$claim = ["text" => $claim];
			}
			if (!is_array($claim)) {
				continue;
			}
			$text = self::nullableString(
				$claim["text"] ?? $claim["claim"] ?? $claim["value"]
					?? $claim["statement"] ?? null
			);
			if ($text === null) {
				continue;
			}
			$state = self::normalizeState(
				$claim["status"] ?? $claim["state"]
					?? $claim["confidence"] ?? $claim["level"]
					?? $claim["verification"] ?? null,
				$text
			);
			$indexes = self::sourceIndexes(
				$claim["source_indexes"] ?? []
			);
			$urls = $state === "unknown"
				? []
				: self::entryUrls($claim);
			$strength = self::normalizeStrength(
				$claim["strength"] ?? null,
				$state,
				$allowManual
			);
			[$state, $strength] = self::provenanceState(
				$state,
				$strength,
				$indexes,
				$urls,
				$allowManual
			);
			$normalizedClaims[] = [
				"field" => self::canonicalClaimField(
					self::nullableString(
						$claim["field"] ?? $claim["name"]
							?? $claim["attribute"] ?? null
					),
					$text
				),
				"text" => $text,
				"status" => $state,
				"strength" => $strength,
				"source_indexes" => $indexes,
				"source_urls" => $urls,
				"source_url" => null
			];
		}
		foreach ($normalizedClaims as $position => $claim) {
			$normalizedClaims[$position]["source_url"] =
				$claim["source_urls"][0] ?? null;
			// Explicit manual verification is provenance for a
			// claim that supports the manually verified value.
			if (in_array($claim["field"], $manualFields, true)
				&& self::claimSupportsValue(
					$claim["text"],
					self::nullableString(
						$flatValues[$claim["field"]] ?? null
					)
				)) {
				$normalizedClaims[$position]["status"] = "verified";
				$normalizedClaims[$position]["strength"] = "manual";
			}
		}

		$fields = [];
		$values = [];
		foreach (array_keys(self::FIELDS) as $field) {
			$flat = self::nullableString($flatValues[$field] ?? null);
			$entry = $entries[$field] ?? null;
			$fieldClaims = array_values(array_filter(
				$normalizedClaims,
				static fn (array $claim): bool =>
					$claim["field"] === $field
					&& $claim["status"] !== "unknown"
			));

			$value = $flat ?? ($entry["value"] ?? null);
			if ($value === null) {
				foreach ($fieldClaims as $claim) {
					$value = self::claimLabelValue($claim["text"]);
					if ($value === null
						&& in_array($field, [
							"verified_name", "country", "country_code",
							"city", "industry", "language"
						], true)
						&& mb_strlen($claim["text"]) <= 60) {
						$value = $claim["text"];
					}
					if ($value !== null) {
						break;
					}
				}
			}
			if ($value !== null) {
				$value = mb_substr($value, 0, self::FIELDS[$field]);
			}
			$values[$field] = $value;

			if (in_array($field, $manualFields, true) && $value !== null) {
				$fields[] = [
					"field" => $field,
					"value" => $value,
					"state" => "verified",
					"strength" => "manual",
					"source_indexes" => [],
					"source_urls" => []
				];
				continue;
			}

			// Strongest compatible candidate wins.  A stored
			// entry describing a different value than the flat
			// value of record no longer verifies it; a claim
			// upgrades only when it supports this value (label
			// match, or the value appears in the claim text).
			$best = null;
			$consider = static function (
				string $state,
				string $strength,
				array $indexes,
				array $urls
			) use (&$best): void {
				$candidate = [
					"state" => $state,
					"strength" => $strength,
					"source_indexes" => $indexes,
					"source_urls" => $urls
				];
				if ($best === null
					|| self::rank($candidate) > self::rank($best)) {
					$best = $candidate;
				}
			};
			if ($entry !== null && $entry["value"] !== null) {
				$compatible = $flat === null
					|| self::dedupeKey($entry["value"])
						=== self::dedupeKey((string)$value);
				$consider(
					$compatible ? $entry["state"] : "inferred",
					$compatible ? $entry["strength"] : "inferred",
					$entry["source_indexes"],
					$entry["source_urls"]
				);
			}
			foreach ($fieldClaims as $claim) {
				$compatible = $value === null
					|| self::claimSupportsValue(
						$claim["text"],
						$value
					);
				if ($compatible) {
					$consider(
						$claim["status"],
						$claim["strength"],
						$claim["source_indexes"],
						$claim["source_urls"]
					);
				}
			}
			if ($flat !== null) {
				// A stored flat value (including verified_name)
				// is not evidence for itself.
				$consider("inferred", "inferred", [], []);
			}

			if ($value !== null && $best !== null
				&& $best["state"] === "unknown") {
				// A present value is never shown as unknown.
				$best["state"] = "inferred";
				$best["strength"] = "inferred";
			}
			if ($value === null || $best === null) {
				$fields[] = [
					"field" => $field,
					"value" => null,
					"state" => "unknown",
					"strength" => "unknown",
					"source_indexes" => [],
					"source_urls" => []
				];
				$values[$field] = null;
				continue;
			}
			$indexes = $best["source_indexes"];
			$urls = $best["source_urls"];
			foreach (array_merge(
				$entry !== null ? [$entry] : [],
				$fieldClaims
			) as $source) {
				$indexes = array_values(array_unique(array_merge(
					$indexes,
					$source["source_indexes"] ?? []
				)));
				$urls = self::dedupeUrls(array_merge(
					$urls,
					$source["source_urls"] ?? []
				));
			}
			$fields[] = [
				"field" => $field,
				"value" => $value,
				"state" => $best["state"],
				"strength" => self::normalizeStrength(
					$best["strength"],
					$best["state"],
					$allowManual
				),
				"source_indexes" => array_slice($indexes, 0, 50),
				"source_urls" => array_slice($urls, 0, 50)
			];
		}

		$established = [];
		foreach ($fields as $entry) {
			if ($entry["state"] === "verified" && $entry["value"] !== null) {
				$established[$entry["field"]] = true;
			}
		}

		$keptClaims = [];
		$seenClaims = [];
		foreach ($normalizedClaims as $claim) {
			if ($claim["status"] === "unknown") {
				$unknownField = self::unknownField($claim["text"])
					?? (isset(self::FIELDS[$claim["field"]])
						? $claim["field"]
						: null);
				if ($unknownField !== null
					&& isset($established[$unknownField])) {
					continue;
				}
			}
			$key = $claim["status"] . '|' . self::dedupeKey($claim["text"]);
			if (isset($seenClaims[$key])) {
				continue;
			}
			$seenClaims[$key] = true;
			$keptClaims[] = $claim;
		}

		$unknownTexts = [];
		$seenUnknowns = [];
		$addUnknown = static function (string $text) use (
			&$unknownTexts,
			&$seenUnknowns,
			$established
		): void {
			$field = self::unknownField($text);
			if ($field !== null && isset($established[$field])) {
				return;
			}
			$key = self::dedupeKey($text);
			if ($key === '' || isset($seenUnknowns[$key])) {
				return;
			}
			$seenUnknowns[$key] = true;
			$unknownTexts[] = $text;
		};
		foreach ($unknowns as $unknown) {
			$text = is_string($unknown)
				? self::nullableString($unknown)
				: (is_array($unknown)
					? self::nullableString(
						$unknown["text"] ?? $unknown["field"]
							?? $unknown["name"] ?? $unknown["claim"] ?? null
					)
					: null);
			if ($text !== null) {
				$addUnknown($text);
			}
		}
		foreach ($unknownTexts as $text) {
			$key = 'unknown|' . self::dedupeKey($text);
			if (!isset($seenClaims[$key])) {
				$seenClaims[$key] = true;
				$keptClaims[] = [
					"field" => self::canonicalClaimField(null, $text),
					"text" => $text,
					"status" => "unknown",
					"strength" => "unknown",
					"source_indexes" => [],
					"source_urls" => [],
					"source_url" => null
				];
			}
		}

		return [
			"identity_fields" => $fields,
			"claims" => $keptClaims,
			"unknowns" => array_slice($unknownTexts, 0, 100),
			"values" => $values
		];
	}

	/**
	 * Reconcile a whole persisted research_evidence payload:
	 * top-level previous evidence against the company columns,
	 * and the latest attempt against its own identity fields
	 * plus pruning unknowns that contradict the previous
	 * verified identity.  Evidence/sources are de-duplicated
	 * by normalized URL.
	 */
	public static function reconcileEvidence(
		array $evidence,
		array $flatValues,
		array $manualFields = [],
		?string $identitySource = null
	): array {
		$storedFields = is_array($evidence["identity_fields"] ?? null)
			? $evidence["identity_fields"]
			: [];
		// A legacy VERIFIED identity source is not field-specific
		// provenance: present flat fields stay inferred unless an
		// identity entry/claim with sources, or manual
		// verification, supports that exact field.  The parameter
		// is retained for caller compatibility.
		unset($identitySource);
		$reconciled = self::reconcile(
			$storedFields,
			is_array($evidence["claims"] ?? null)
				? $evidence["claims"]
				: [],
			is_array($evidence["unknowns"] ?? null)
				? $evidence["unknowns"]
				: [],
			$flatValues,
			$manualFields,
			true
		);
		$evidence["identity_fields"] = $reconciled["identity_fields"];
		$evidence["claims"] = $reconciled["claims"];
		$evidence["unknowns"] = $reconciled["unknowns"];
		if (isset($evidence["evidence"]) && is_array($evidence["evidence"])) {
			$evidence["evidence"] = self::dedupeEvidence(
				$evidence["evidence"]
			);
		}

		$attempt = $evidence["latest_attempt"] ?? null;
		if (is_array($attempt)) {
			$attemptFlat = [];
			foreach (self::normalizeIdentityFields(
				$attempt["identity_fields"] ?? [],
				false
			) as $field => $entry) {
				$attemptFlat[$field] = $entry["value"];
			}
			$attemptReconciled = self::reconcile(
				is_array($attempt["identity_fields"] ?? null)
					? $attempt["identity_fields"]
					: [],
				is_array($attempt["claims"] ?? null)
					? $attempt["claims"]
					: [],
				is_array($attempt["unknowns"] ?? null)
					? $attempt["unknowns"]
					: [],
				$attemptFlat,
				[],
				false
			);
			// Latest unknowns must not contradict the previous
			// verified identity shown above them.
			$established = [];
			foreach ($reconciled["identity_fields"] as $entry) {
				if ($entry["state"] === "verified"
					&& $entry["value"] !== null) {
					$established[$entry["field"]] = true;
				}
			}
			$attemptUnknowns = [];
			foreach ($attemptReconciled["unknowns"] as $text) {
				$field = self::unknownField($text);
				if ($field === null || !isset($established[$field])) {
					$attemptUnknowns[] = $text;
				}
			}
			$attemptClaims = [];
			foreach ($attemptReconciled["claims"] as $claim) {
				if ($claim["status"] === "unknown") {
					$field = self::unknownField($claim["text"])
						?? (isset(self::FIELDS[$claim["field"]])
							? $claim["field"]
							: null);
					if ($field !== null && isset($established[$field])) {
						continue;
					}
				}
				$attemptClaims[] = $claim;
			}
			$attempt["identity_fields"] =
				$attemptReconciled["identity_fields"];
			$attempt["claims"] = $attemptClaims;
			$attempt["unknowns"] = $attemptUnknowns;
			if (isset($attempt["evidence"]) && is_array($attempt["evidence"])) {
				$attempt["evidence"] = self::dedupeEvidence(
					$attempt["evidence"]
				);
			}
			if (isset($attempt["sources"]) && is_array($attempt["sources"])) {
				$attempt["sources"] = self::dedupeUrls(
					array_map(
						static fn ($source) => is_array($source)
							? ($source["url"] ?? $source["source_url"] ?? null)
							: $source,
						$attempt["sources"]
					)
				);
			}
			$evidence["latest_attempt"] = $attempt;
		}
		return $evidence;
	}

	/** Evidence entries de-duplicated by normalized URL. */
	public static function dedupeEvidence(array $evidence): array
	{
		$seen = [];
		$deduped = [];
		foreach ($evidence as $entry) {
			if (!is_array($entry)) {
				continue;
			}
			$url = self::nullableString(
				$entry["url"] ?? $entry["source_url"] ?? null
			);
			if ($url !== null) {
				$key = self::sourceUrlKey($url);
				if (isset($seen[$key])) {
					continue;
				}
				$seen[$key] = true;
			}
			$deduped[] = $entry;
		}
		return $deduped;
	}

	/**
	 * Whether a stored qualification score is historical/stale:
	 * research is insufficient, failed, pending or researching,
	 * or the latest research (completed run or latest attempt)
	 * is newer than the qualification.  The score and its time
	 * are preserved; only the presentation changes.
	 *
	 * @return array{stale: bool, latest_research_at: ?string}
	 */
	public static function qualificationStaleness(array $company): array
	{
		$evidence = $company["research_evidence"] ?? null;
		if (is_string($evidence) && trim($evidence) !== '') {
			$decoded = json_decode($evidence, true);
			$evidence = is_array($decoded) ? $decoded : [];
		}
		$attemptedAt = is_array($evidence)
			&& is_array($evidence["latest_attempt"] ?? null)
			? self::nullableString(
				$evidence["latest_attempt"]["attempted_at"] ?? null
			)
			: null;
		$researchedAt = self::nullableString(
			$company["researched_at"] ?? null
		);
		$latest = null;
		$latestTime = null;
		foreach ([$researchedAt, $attemptedAt] as $candidate) {
			if ($candidate === null) {
				continue;
			}
			$time = strtotime($candidate);
			if ($time !== false
				&& ($latestTime === null || $time > $latestTime)) {
				$latestTime = $time;
				$latest = $candidate;
			}
		}

		$score = $company["qualification_score"] ?? null;
		$hasScore = is_numeric($score);
		if (!$hasScore) {
			return ["stale" => false, "latest_research_at" => $latest];
		}
		$researchStatus = strtoupper(trim(
			(string)($company["research_status"] ?? '')
		));
		if (in_array($researchStatus, [
			"INSUFFICIENT_EVIDENCE", "FAILED", "PENDING", "RESEARCHING"
		], true)) {
			return ["stale" => true, "latest_research_at" => $latest];
		}
		$qualifiedAt = self::nullableString(
			$company["qualified_at"] ?? null
		);
		$qualifiedTime = $qualifiedAt !== null
			? strtotime($qualifiedAt)
			: false;
		$stale = $qualifiedTime !== false
			&& $latestTime !== null
			&& $qualifiedTime < $latestTime;
		return ["stale" => $stale, "latest_research_at" => $latest];
	}
}
