<?php

namespace App\AiSales;

/**
 * Deterministic, evidence-based qualification scorer (evidence-v1).
 *
 * Three independent dimensions, each 0-100, each explained by
 * contributions carrying the evidence snippet, its source URLs and
 * its verification status:
 *
 * - business_fit: does the company itself hold/sell inventory in a
 *   way AllStockControl can serve? Keyword evidence (EN/ES/SV) from
 *   verified/inferred claims, identity fields, description, business
 *   activity, industry and inventory context. Inferred evidence earns
 *   half points (rounded). One evidence snippet never counts twice:
 *   the matched keyword text is claimed by the first criterion that
 *   uses it, so another criterion needs a distinct snippet or a
 *   distinct keyword group inside the same snippet. Operational
 *   needs are never assumed (no invented Excel/ERP/pain): only
 *   explicit phrases earn full points; a catalog/branches signal
 *   earns at most half, flagged as a potential opportunity.
 * - evidence_confidence: how much the underlying research can be
 *   trusted (verified identity fields, official sources, field
 *   coverage, freshness, corroboration; conflicts/missing penalize).
 * - contact_readiness: is there a verified, actionable way to reach
 *   a relevant person? Missing contacts never reduce business_fit.
 *   A published email is not a deliverability verification.
 *
 * Unknown stays unknown. A definitive LOW requires affirmative
 * poor-fit evidence (an explicit cap: no own inventory, 3PL,
 * freight-only or service-only) or broad documented coverage
 * (at least three informative business snippets, at least two
 * verified, across at least two distinct fields) that still
 * scores below 40. Sparse evidence that merely fails to match
 * fit keywords is limited knowledge, not poor fit: the outcome
 * is INSUFFICIENT_EVIDENCE, level is null, business_fit is the
 * provisional computed value and the assessment is preliminary,
 * so a historical score is preserved instead of overwritten by
 * uncertainty. Positive evidence may still produce a preliminary
 * MEDIUM/HIGH assessment before coverage is broad.
 *
 * Pure function of its inputs, except freshness, which compares
 * researched_at against $company['scored_at'] when provided and
 * against the current time otherwise.
 */
final class SalesQualificationScorer
{
	public const MODEL_VERSION = "evidence-v1";

	private const FIT_WEIGHTS = [
		"own_inventory" => 30,
		"sku_complexity" => 20,
		"warehouse_distribution" => 20,
		"icp_compatibility" => 15,
		"operational_needs" => 10,
		"multi_location" => 5
	];

	/** Criteria claim evidence in this order. */
	private const FIT_ORDER = [
		"own_inventory",
		"sku_complexity",
		"warehouse_distribution",
		"icp_compatibility",
		"multi_location",
		"operational_needs"
	];

	private const CORE_FIELDS = [
		"name",
		"country",
		"city",
		"industry",
		"business_activity",
		"description"
	];

	// Phase 2 channel_provenance statuses that independently
	// verify the channel they are attached to. MANUAL and
	// VERIFIED are the persisted provenance values written by
	// SalesContactService::normalizeProvenance().
	private const VERIFIED_CHANNEL_STATUSES = [
		"OFFICIAL_PUBLISHED",
		"EXTERNALLY_CORROBORATED",
		"MANUAL",
		"VERIFIED",
		"MANUALLY_VERIFIED",
		"MANUAL_VERIFIED"
	];

	/**
	 * @param array $company  Company row / research payload (see class doc).
	 * @param array $contacts List of contact rows.
	 */
	public static function score(array $company, array $contacts): array
	{
		$evidence = self::decodeArray($company["research_evidence"] ?? null);
		$manualFields = self::manualFields($company);
		$identity = self::identityEntries($evidence, $manualFields);
		$claims = self::claimEntries($evidence);
		$snippets = self::collectSnippets(
			$company,
			$evidence,
			$identity,
			$claims,
			$manualFields
		);

		$flags = [];
		$fit = self::scoreBusinessFit($snippets, $flags);
		$confidence = self::scoreConfidence(
			$company,
			$evidence,
			$identity,
			$claims,
			$manualFields,
			$flags
		);
		$readiness = self::scoreContactReadiness($contacts, $flags);

		$sufficiency = self::evidenceSufficiency($snippets, $fit);
		$insufficient = !$sufficiency["has_activity_evidence"]
			|| (
				$fit["business_fit"] < 40
				&& !$sufficiency["sufficient_for_definitive_low"]
			);
		$preliminary = $sufficiency["preliminary"];
		if ($insufficient) {
			$flags[] = "insufficient_evidence";
			if ($sufficiency["has_activity_evidence"]) {
				$flags[] = "limited_evidence_not_poor_fit";
			}
		}
		if ($preliminary) {
			$flags[] = "preliminary_assessment";
		}
		if (
			strtoupper((string) ($company["research_status"] ?? ""))
				=== "INSUFFICIENT_EVIDENCE"
			&& $sufficiency["has_activity_evidence"]
		) {
			// Historical activity evidence exists even though
			// the latest research attempt was insufficient
			// (Onelux shape), whether or not it is enough for
			// a definitive qualification level.
			$flags[] = "research_status_insufficient";
		}

		$level = null;
		if (!$insufficient) {
			$level = $fit["business_fit"] >= 70
				? "HIGH"
				: ($fit["business_fit"] >= 40 ? "MEDIUM" : "LOW");
		}

		if ($insufficient) {
			$reasonCode = "insufficient_evidence";
		} elseif ($fit["cap_applied"] && $fit["raw_business_fit"] >= 70) {
			$reasonCode = "fit_capped";
		} elseif ($level === "HIGH") {
			$reasonCode = "strong_business_fit";
		} elseif ($level === "MEDIUM") {
			$reasonCode = "moderate_business_fit";
		} else {
			$reasonCode = "poor_business_fit";
		}

		return [
			"model_version" => self::MODEL_VERSION,
			"outcome" => $insufficient
				? "INSUFFICIENT_EVIDENCE"
				: "COMPLETED",
			"business_fit" => $fit["business_fit"],
			"raw_business_fit" => $fit["raw_business_fit"],
			"evidence_confidence" => $confidence["score"],
			"contact_readiness" => $readiness["score"],
			"level" => $level,
			"reason_code" => $reasonCode,
			"contributions" => array_merge(
				$fit["contributions"],
				$confidence["contributions"],
				$readiness["contributions"]
			),
			"flags" => array_values(array_unique($flags)),
			"caps" => $fit["caps"],
			"preliminary" => $preliminary,
			"evidence_sufficiency" => $sufficiency
		];
	}

	// ---------------------------------------------------------------
	// Evidence collection
	// ---------------------------------------------------------------

	/**
	 * Normalized identity entries keyed by canonical field, from both
	 * the list shape [{field,value,state|status,source_urls}] and the
	 * map shape {field:{value,status,source_urls}}.
	 */
	private static function identityEntries(
		array $evidence,
		array $manualFields
	): array {
		$raw = $evidence["identity_fields"] ?? [];
		if (!is_array($raw)) {
			return [];
		}
		$entries = [];
		$allVerified = [];
		foreach ($raw as $key => $entry) {
			if (is_string($entry)) {
				$entry = ["value" => $entry];
			}
			if (!is_array($entry)) {
				continue;
			}
			$field = self::canonicalField(
				(string) ($entry["field"] ?? (is_string($key) ? $key : ""))
			);
			if ($field === "") {
				continue;
			}
			$status = self::normalizeStatus(
				(string) ($entry["status"] ?? $entry["state"] ?? "")
			);
			if (in_array($field, $manualFields, true)) {
				$status = "verified";
			}
			$value = $entry["value"] ?? null;
			$value = is_scalar($value) ? trim((string) $value) : "";
			if ($value === "" || self::isUnknownStatement($value)) {
				$status = "unknown";
				$value = "";
			}
			if ($status === "verified" && $value !== "") {
				// Keep every verified value (not only the
				// winning entry) so genuine conflicts stay
				// detectable with their own sources.
				$allVerified[$field][] = [
					"value" => $value,
					"source_urls" => self::entrySourceUrls($entry, $evidence)
				];
			}
			$candidate = [
				"field" => $field,
				"value" => $value,
				"status" => $status,
				"source_urls" => self::entrySourceUrls($entry, $evidence),
				"source_indexes" => self::indexList($entry["source_indexes"] ?? []),
				"strength" => strtolower((string) ($entry["strength"] ?? ""))
			];
			$existing = $entries[$field] ?? null;
			if (
				$existing === null
				|| self::statusRank($status)
					> self::statusRank($existing["status"])
			) {
				$entries[$field] = $candidate;
			} else {
				$entries[$field]["source_urls"] = array_values(array_unique(
					array_merge(
						$existing["source_urls"],
						$candidate["source_urls"]
					)
				));
				$entries[$field]["source_indexes"] = array_values(array_unique(
					array_merge(
						$existing["source_indexes"],
						$candidate["source_indexes"]
					)
				));
			}
		}
		foreach ($allVerified as $field => $values) {
			if (isset($entries[$field])) {
				$entries[$field]["verified_values"] = $values;
			}
		}
		return $entries;
	}

	/**
	 * Normalized claims from both the list shape
	 * [{field,text,status,source_urls}] and the grouped shape
	 * {verified:[...], inferred:[...], unknown:[...]}.
	 */
	private static function claimEntries(array $evidence): array
	{
		$raw = $evidence["claims"] ?? [];
		if (!is_array($raw)) {
			return [];
		}
		$claims = [];
		$push = function ($entry, string $groupStatus) use (&$claims, $evidence): void {
			if (is_string($entry)) {
				$entry = ["text" => $entry];
			}
			if (!is_array($entry)) {
				return;
			}
			$rawText = $entry["text"] ?? $entry["value"] ?? "";
			$text = is_scalar($rawText) ? trim((string) $rawText) : "";
			if ($text === "") {
				return;
			}
			$status = self::normalizeStatus(
				(string) ($entry["status"] ?? $entry["state"] ?? $groupStatus)
			);
			if (self::isUnknownStatement($text)) {
				$status = "unknown";
			}
			$claims[] = [
				"field" => self::canonicalField(
					(string) ($entry["field"] ?? "")
				),
				"text" => $text,
				"status" => $status,
				"source_urls" => self::entrySourceUrls($entry, $evidence),
				"source_indexes" => self::indexList($entry["source_indexes"] ?? []),
				"strength" => strtolower((string) ($entry["strength"] ?? ""))
			];
		};
		foreach ($raw as $key => $entry) {
			if (
				is_string($key)
				&& in_array(
					strtolower($key),
					["verified", "inferred", "unknown"],
					true
				)
				&& is_array($entry)
			) {
				foreach ($entry as $grouped) {
					$push($grouped, strtolower($key));
				}
			} else {
				$push($entry, "");
			}
		}
		return $claims;
	}

	/**
	 * Business-evidence snippets, de-duplicated by normalized text
	 * (strongest status wins, source URLs merge). Unknown statements
	 * are never evidence.
	 */
	private static function collectSnippets(
		array $company,
		array $evidence,
		array $identity,
		array $claims,
		array $manualFields
	): array {
		$snippets = [];
		$add = function (
			string $text,
			string $status,
			string $field,
			array $sourceUrls,
			array $sourceIndexes = []
		) use (&$snippets): void {
			$text = trim($text);
			if (
				$text === ""
				|| $status === "unknown"
				|| self::isUnknownStatement($text)
			) {
				return;
			}
			$norm = self::normalizeText($text);
			if ($norm === "") {
				return;
			}
			$existing = $snippets[$norm] ?? null;
			if ($existing === null) {
				$snippets[$norm] = [
					"text" => $text,
					"norm" => $norm,
					"status" => $status,
					"field" => $field,
					"source_urls" => $sourceUrls,
					"source_indexes" => $sourceIndexes
				];
				return;
			}
			if (self::statusRank($status) > self::statusRank($existing["status"])) {
				$snippets[$norm]["status"] = $status;
				$snippets[$norm]["text"] = $text;
			}
			if (
				self::fieldPriority($field)
					> self::fieldPriority($existing["field"])
			) {
				$snippets[$norm]["field"] = $field;
			}
			$snippets[$norm]["source_urls"] = array_values(array_unique(
				array_merge($existing["source_urls"], $sourceUrls)
			));
			$snippets[$norm]["source_indexes"] = array_values(array_unique(
				array_merge($existing["source_indexes"], $sourceIndexes)
			));
		};

		$fitFields = [
			"industry",
			"business_activity",
			"description",
			"inventory_context"
		];
		foreach ($identity as $field => $entry) {
			if (in_array($field, $fitFields, true)) {
				$add(
					$entry["value"],
					$entry["status"],
					$field,
					$entry["source_urls"],
					$entry["source_indexes"] ?? []
				);
			}
		}
		$excludedClaimFields = ["name", "country", "city", "language"];
		foreach ($claims as $claim) {
			if (in_array($claim["field"], $excludedClaimFields, true)) {
				continue;
			}
			$add(
				$claim["text"],
				$claim["status"],
				$claim["field"] === "" ? "claim" : $claim["field"],
				$claim["source_urls"],
				$claim["source_indexes"] ?? []
			);
		}
		$summary = $evidence["summary"] ?? $company["summary"] ?? $company["research_summary"] ?? null;
		if (is_string($summary)) {
			// An AI summary is inference, never verified evidence.
			$add($summary, "inferred", "summary", []);
		}
		$flatAliases = [
			"inventory_context" => ["inventory_context", "research_inventory_context"]
		];
		foreach ($fitFields as $field) {
			$value = null;
			foreach ($flatAliases[$field] ?? [$field] as $alias) {
				if (is_string($company[$alias] ?? null) && trim($company[$alias]) !== "") {
					$value = $company[$alias];
					break;
				}
			}
			if ($value === null) {
				continue;
			}
			// A verified identity entry verifies only its own
			// matching value. A different flat database value
			// is never promoted by unrelated historical
			// provenance: it stays inferred, without the
			// entry's source references. Manual verification
			// of the field itself still verifies the flat value.
			$entry = $identity[$field] ?? null;
			$matches = $entry !== null
				&& $entry["value"] !== ""
				&& self::normalizeText($entry["value"])
					=== self::normalizeText($value);
			$status = $matches ? $entry["status"] : "inferred";
			if ($status === "unknown") {
				$status = "inferred";
			}
			if (in_array($field, $manualFields, true)) {
				$status = "verified";
			}
			$add(
				$value,
				$status,
				$field,
				$matches ? $entry["source_urls"] : [],
				$matches ? ($entry["source_indexes"] ?? []) : []
			);
		}
		return array_values($snippets);
	}

	private static function hasActivityEvidence(array $snippets): bool
	{
		foreach ($snippets as $snippet) {
			if (
				in_array(
					$snippet["field"],
					[
						"business_activity",
						"industry",
						"description",
						"inventory_context"
					],
					true
				)
			) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Deterministic minimum-evidence sufficiency. Absence of
	 * fit keywords in sparse text proves nothing about the
	 * company, so a definitive LOW needs either affirmative
	 * poor-fit evidence (an explicit incompatibility cap) or
	 * broad documented coverage that still scores low.
	 * Anything thinner is a preliminary assessment: positive
	 * evidence may indicate MEDIUM/HIGH, but a low provisional
	 * value stays INSUFFICIENT_EVIDENCE with a null level.
	 */
	private static function evidenceSufficiency(
		array $snippets,
		array $fit
	): array {
		$informative = 0;
		$verifiedInformative = 0;
		$fields = [];
		foreach ($snippets as $snippet) {
			// The AI summary is inference about the evidence,
			// never an independent documented fact.
			if ($snippet["field"] === "summary") {
				continue;
			}
			$informative++;
			$fields[$snippet["field"]] = true;
			if ($snippet["status"] === "verified") {
				$verifiedInformative++;
			}
		}
		$affirmativePoorFit = false;
		foreach ($fit["caps"] as $cap) {
			if (in_array($cap["code"], [
				"no_own_inventory",
				"third_party_logistics",
				"freight_only",
				"service_only"
			], true)) {
				$affirmativePoorFit = true;
			}
		}
		$broadCoverage = $informative >= 3
			&& $verifiedInformative >= 2
			&& count($fields) >= 2;
		$hasActivity = self::hasActivityEvidence($snippets);
		$basis = [];
		if (!$hasActivity) {
			$basis[] = "no_activity_evidence";
		}
		if ($affirmativePoorFit) {
			$basis[] = "affirmative_poor_fit_evidence";
		}
		if ($broadCoverage) {
			$basis[] = "broad_documented_coverage";
		}
		if (
			$hasActivity
			&& !$affirmativePoorFit
			&& !$broadCoverage
		) {
			$basis[] = "limited_evidence";
		}
		return [
			"has_activity_evidence" => $hasActivity,
			"informative_snippets" => $informative,
			"verified_informative_snippets" => $verifiedInformative,
			"distinct_fields" => count($fields),
			"affirmative_poor_fit" => $affirmativePoorFit,
			"broad_coverage" => $broadCoverage,
			"sufficient_for_definitive_low" =>
				$affirmativePoorFit || $broadCoverage,
			"preliminary" => $hasActivity
				&& !$affirmativePoorFit
				&& !$broadCoverage,
			"basis" => $basis
		];
	}

	// ---------------------------------------------------------------
	// Business fit
	// ---------------------------------------------------------------

	private static function scoreBusinessFit(array $snippets, array &$flags): array
	{
		$config = self::fitKeywordConfig();
		$claimed = ["terms" => [], "concepts" => []];
		// terms: snippet norm => [keyword text => true];
		// concepts: semantic fact => true, claimed globally so
		// the same fact in differently worded claims (EN/ES/SV
		// synonyms) never counts for two criteria.
		$byCriterion = [];

		foreach (self::FIT_ORDER as $criterion) {
			$max = self::FIT_WEIGHTS[$criterion];
			if ($criterion === "operational_needs") {
				$byCriterion[$criterion] = self::scoreOperationalNeeds(
					$snippets,
					$claimed,
					$max
				);
				continue;
			}
			$best = null;
			foreach ($snippets as $snippet) {
				$match = self::matchSnippet(
					$snippet,
					$config[$criterion],
					$claimed["terms"][$snippet["norm"]] ?? [],
					$claimed["concepts"]
				);
				if ($match === null) {
					continue;
				}
				$points = self::tierPoints(
					$max,
					$match["tier"],
					$snippet["status"]
				);
				// Deterministic, order-independent choice:
				// points, verified status, distinct matched
				// concepts, then lexical norm.
				$concepts = count(array_unique(array_map(
					static fn (string $term): string =>
						self::conceptOf($term),
					$match["matched"]
				)));
				if (
					$best === null
					|| $points > $best["points"]
					|| (
						$points === $best["points"]
						&& $snippet["status"] === "verified"
						&& $best["snippet"]["status"] !== "verified"
					)
					|| (
						$points === $best["points"]
						&& $snippet["status"] === $best["snippet"]["status"]
						&& $concepts > $best["concepts"]
					)
					|| (
						$points === $best["points"]
						&& $snippet["status"] === $best["snippet"]["status"]
						&& $concepts === $best["concepts"]
						&& strcmp($snippet["norm"], $best["snippet"]["norm"]) < 0
					)
				) {
					$best = [
						"points" => $points,
						"tier" => $match["tier"],
						"matched" => $match["matched"],
						"concepts" => $concepts,
						"snippet" => $snippet
					];
				}
			}
			if ($best === null) {
				$byCriterion[$criterion] = self::contribution(
					"business_fit",
					$criterion,
					0,
					$max,
					"",
					[],
					"none",
					"no_evidence"
				);
				continue;
			}
			foreach ($best["matched"] as $matchedTerm) {
				self::claimTerm($claimed, $best["snippet"]["norm"], $matchedTerm);
			}
			$byCriterion[$criterion] = self::contribution(
				"business_fit",
				$criterion,
				$best["points"],
				$max,
				$best["snippet"]["text"],
				$best["snippet"]["source_urls"],
				$best["snippet"]["status"],
				$best["snippet"]["status"] === "inferred"
					? "inferred_evidence"
					: "matched_" . $best["tier"] . "_evidence",
				$best["snippet"]["source_indexes"] ?? []
			);
		}

		$contributions = [];
		$raw = 0;
		foreach (self::FIT_WEIGHTS as $criterion => $max) {
			$contributions[] = $byCriterion[$criterion];
			$raw += $byCriterion[$criterion]["points"];
		}

		$caps = self::detectCaps(
			$snippets,
			$byCriterion["own_inventory"]["points"],
			$flags
		);
		$fit = $raw;
		$capApplied = false;
		foreach ($caps as $index => $cap) {
			$caps[$index]["applied"] = $raw > $cap["cap"];
			if ($caps[$index]["applied"]) {
				$capApplied = true;
				$fit = min($fit, $cap["cap"]);
			}
		}
		if ($capApplied) {
			$contributions[] = self::contribution(
				"business_fit",
				"fit_cap",
				$fit - $raw,
				0,
				"",
				[],
				"none",
				"fit_capped",
				[],
				["kind" => "cap"]
			);
		}

		return [
			"business_fit" => max(0, min(100, $fit)),
			"raw_business_fit" => max(0, min(100, $raw)),
			"cap_applied" => $capApplied,
			"contributions" => $contributions,
			"caps" => $caps
		];
	}

	/**
	 * Explicit operational pain earns full points; a catalog/branches
	 * signal is only a potential opportunity (max half) and is never
	 * reported as a confirmed need. Nothing is assumed.
	 */
	private static function scoreOperationalNeeds(
		array $snippets,
		array &$claimed,
		int $max
	): array {
		$explicit = [
			// Confirmed pain only. Generic inventory
			// management/control/system/ERP terminology
			// describes a function or an existing system,
			// never a confirmed operational problem.
			"manual (stock|inventory|inventario|lager)",
			"(inventario|stock|lager) manual",
			"(stock|inventory|inventario|lager) (is |es )?(managed|controlled|tracked|gestionado|controlado) manually",
			"(inventario|stock) (gestionado|controlado) manualmente",
			"manuell (lagerhantering|inventariehantering)",
			"(spreadsheet|hoja de calculo|kalkylblad|excel) (for|para|de) (inventory|stock|inventario|lager)",
			"(inventory|stock|inventario|lager) (in|en) (excel|spreadsheet|hoja de calculo|kalkylblad)",
			"stockouts?|out of stock|falta de stock|sin stock|slutsalt",
			"(frequent|recurrent|frecuentes|recurrentes) (stockouts|faltas de stock|agotamientos)",
			"(inventory|stock|inventario) (problems?|issues?|errors?|problemas|errores)",
			"problemas de (inventario|stock)",
			"needs? (an? )?(inventory|stock) (system|control|software)",
			"necesita (un )?(sistema|control) de inventario",
			"behover (ett )?(lager|inventarie)system",
			"(difficulty|difficult|dificultad|problemas) (tracking|controlando|gestionando) (inventory|stock|inventario)",
			"inventory discrepancies|discrepancias de inventario|lagerdifferenser",
			"overstock|exceso de inventario|overlager"
		];
		$best = null;
		foreach ($snippets as $snippet) {
			$matched = self::matchPatterns(
				$snippet["norm"],
				$explicit,
				$claimed["terms"][$snippet["norm"]] ?? [],
				$claimed["concepts"]
			);
			if ($matched === []) {
				continue;
			}
			$points = $snippet["status"] === "inferred"
				? (int) round($max / 2)
				: $max;
			if ($best === null || $points > $best["points"]) {
				$best = [
					"points" => $points,
					"matched" => $matched,
					"snippet" => $snippet
				];
			}
		}
		if ($best !== null) {
			foreach ($best["matched"] as $matchedTerm) {
				self::claimTerm($claimed, $best["snippet"]["norm"], $matchedTerm);
			}
			return self::contribution(
				"business_fit",
				"operational_needs",
				$best["points"],
				$max,
				$best["snippet"]["text"],
				$best["snippet"]["source_urls"],
				$best["snippet"]["status"],
				"explicit_operational_need",
				$best["snippet"]["source_indexes"] ?? []
			);
		}

		$potential = [
			"catalog\w*|katalog\w*",
			"sucursales|branches|filiales",
			"puntos de venta|points of sale"
		];
		foreach ($snippets as $snippet) {
			$matched = self::matchPatterns(
				$snippet["norm"],
				$potential,
				$claimed["terms"][$snippet["norm"]] ?? [],
				$claimed["concepts"]
			);
			if ($matched === []) {
				continue;
			}
			$points = (int) round($max / 2);
			if ($snippet["status"] === "inferred") {
				$points = (int) round($points / 2);
			}
			if ($best === null || $points > $best["points"]) {
				$best = [
					"points" => $points,
					"matched" => $matched,
					"snippet" => $snippet
				];
			}
		}
		if ($best === null) {
			return self::contribution(
				"business_fit",
				"operational_needs",
				0,
				$max,
				"",
				[],
				"none",
				"no_evidence"
			);
		}
		foreach ($best["matched"] as $matchedTerm) {
				self::claimTerm($claimed, $best["snippet"]["norm"], $matchedTerm);
			}
		return self::contribution(
			"business_fit",
			"operational_needs",
			$best["points"],
			$max,
			$best["snippet"]["text"],
			$best["snippet"]["source_urls"],
			$best["snippet"]["status"],
			"potential_opportunity",
			$best["snippet"]["source_indexes"] ?? []
		);
	}

	/**
	 * Keyword tiers per criterion, matched against accent-stripped
	 * lowercase text (EN/ES/SV). Strong = full weight, moderate =
	 * 60%, weak = 35%; inferred evidence then halves (rounded).
	 */
	private static function fitKeywordConfig(): array
	{
		return [
			"own_inventory" => [
				// Full points only for explicit own-stock
				// evidence. Wholesale/distribution/retail/
				// importing are commercial indicators, not
				// proof of own physical inventory: they earn
				// conservative partial (moderate) points.
				"strong" => [
					"own inventory|inventario propio|stock propio|eget lager|propio inventario|existencias propias",
					"(maintains|holds|keeps|mantiene|tiene|posee|hallar|har) (its own |su propio |eget )?(inventory|inventario|stock|lager)",
					"inventory (in|at) (our|its|their) warehouse|inventario en (nuestro|su) almacen|produkter i (vart|eget) lager",
					"in stock|en stock|stock disponible|disponibilidad inmediata|i lager|lagerbestand",
					"almacena (sus )?productos|lagrar egna produkter|stores its own products"
				],
				"moderate" => [
					"distribuidor\w*|distributor\w*|distribuye|distribuyen|distributes|distributing|distribucion|distribution",
					"wholesale\w*|mayorista\w*|al por mayor|grossist\w*|partihandel|comercializadora\w*|comercializa\w*",
					"retailer\w*|retail|minorista\w*|detaljhandel|detaljist\w*|detaljhandlare|aterforsaljare",
					"manufacturer\w*|fabricante\w*|fabrica\b|tillverkare|tillverkar",
					"importador\w*|importer\w*|importor\w*|importerar|importa\b",
					"(we|they) sell (products|goods|parts)|vende\\w* (productos|mercancia|repuestos|articulos)|sells (products|goods|parts)|saljer (produkter|varor|reservdelar)",
					"venta de (productos|mercancia|repuestos|articulos)|ventas de (productos|mercancia)|sale of (products|goods)|sales of (products|goods)",
					"tienda (online|virtual)|online store|webbutik|e commerce|comercio electronico"
				],
				"weak" => [
					"distribucion|distribution|distribu\w*",
					"tienda\w*|store\w*|butik\w*|shop\w*",
					"productos|products|produkter|mercancia|merchandise",
					"comercio|commercial|comercial",
					"marca\w*|brand\w*|varumarke",
					"clientes|customers|kunder"
				]
			],
			"sku_complexity" => [
				"strong" => [
					"\bsku\w*\b|referencias|articulos|artiklar",
					"(thousands|miles|tusentals|hundreds|cientos) (of |de )?(products|productos|produkter|references|referencias)",
					"amplia (gama|variedad)|wide (range|variety|selection)|brett sortiment|stort sortiment",
					"spare parts|repuestos|reservdelar|autopartes|auto parts|repuestos automotrices",
					"variantes|variants|tallas y colores|sizes and colors|storlekar"
				],
				"moderate" => [
					"catalog\w*|katalog\w*",
					"gama de|range of|sortiment|linea de productos|product line",
					"partes|piezas|parts|delar|componentes|components|komponenter",
					"modelos|models|modeller"
				],
				"weak" => [
					"productos|products|produkter",
					"variedad|variety|urval"
				]
			],
			"warehouse_distribution" => [
				"strong" => [
					"warehouse\w*|almacen\w*|bodega\w*|lager\b|lagret|lagerhall",
					"distribution cent(er|re)|centro de distribucion|distributionscenter|logistics cent(er|re)|centro logistico|logistikcenter",
					"fulfillment|centro de almacenamiento"
				],
				"moderate" => [
					"distribucion|distribution|distribuye|distribuyen|distributes",
					"logistica|logistics|logistik",
					"envios|shipping|deliveries|leveranser|despacho\w*",
					"flota|fleet|fordonsflotta"
				],
				"weak" => [
					"entrega\w*|delivery|leverans",
					"transporte|transport"
				]
			],
			"icp_compatibility" => [
				"strong" => [
					"pyme\w*|pequena (y mediana )?empresa|small (and medium )?(business|company)|smaforetag|medelstort foretag",
					"ferreteria\w*|hardware store|bygghandel",
					"farmacia\w*|pharmacy|apotek",
					"supermercado\w*|supermarket|livsmedelsbutik",
					"autopartes|auto parts|repuestos|reservdelar",
					"materiales de construccion|building materials|byggmaterial",
					"electronica|electronics|elektronik"
				],
				"moderate" => [
					"wholesale\w*|mayorista\w*|grossist\w*|comercializadora\w*",
					"retail|minorista\w*|detaljhandel|detaljhandlare|aterforsaljare",
					"distribuidor\w*|distributor\w*",
					"muebles|furniture|mobler",
					"ropa|clothing|klader|textil\w*",
					"cosmeticos|cosmetics|kosmetika|belleza|beauty",
					"juguetes|toys|leksaker",
					"alimentos|food products|livsmedel",
					"bebidas|beverages|drycker"
				],
				"weak" => [
					"negocio\w*|business|foretag",
					"empresa familiar|family (business|company)|familjeforetag"
				]
			],
			"multi_location" => [
				// Plural, numeric or explicitly multiple
				// locations only: a singular branch/store
				// never proves multiple locations.
				"strong" => [
					"sucursales|branches|filiales|filialer",
					"([2-9]|[0-9]{2,}) (sucursales|branches|tiendas|stores|butiker|filiales|locations|ubicaciones)",
					"(dos|tres|cuatro|cinco|two|three|four|five|tva|tre|fyra|fem) (sucursales|branches|tiendas|stores|butiker|filiales)",
					"multiple (locations|stores|branches|warehouses)|multiples (sucursales|tiendas|ubicaciones)|varias (tiendas|ubicaciones|sucursales)|flera (butiker|filialer|lager)",
					"cadena de tiendas|store chain|butikskedja",
					"puntos de venta|points of sale|flera forsaljningsstallen"
				],
				"moderate" => [
					"tiendas en|stores in|butiker i"
				],
				"weak" => []
			]
		];
	}

	/**
	 * Caps from explicit negative evidence. 3PL/freight/no-own-
	 * inventory caps fit at 35, service-only at 25, and evidenced
	 * enterprise ERP/WMS at 45 pending human review.
	 */
	private static function detectCaps(
		array $snippets,
		int $ownInventoryPoints,
		array &$flags
	): array {
		$rules = [
			[
				"code" => "no_own_inventory",
				"cap" => 35,
				"flag" => "no_own_inventory",
				"patterns" => [
					"no (own )?inventory|does not (hold|keep|own) inventory",
					"sin inventario( propio)?|no (mantiene|tiene|posee) inventario",
					"inventory (held|owned) by (clients|customers|third parties)",
					"inventario de (clientes|terceros)",
					"inget eget lager|utan eget lager",
					"asset light|sin stock propio|no stock of (its|their) own"
				]
			],
			[
				"code" => "third_party_logistics",
				"cap" => 35,
				"flag" => "third_party_logistics",
				"patterns" => [
					"\b3pl\b|third party logistics|logistica de terceros|tredjepartslogistik",
					"logistics (services|solutions) for (other|third party)",
					"servicios logisticos para (terceros|otras empresas)",
					"warehousing for (clients|customers|third parties)",
					"almacenamiento para (clientes|terceros)"
				]
			],
			[
				"code" => "freight_only",
				"cap" => 35,
				"flag" => "freight_only",
				"patterns" => [
					"freight forward\w*|agente de carga|spedition|speditionsforetag",
					"transporte de carga|freight (transport|services) (only|company)",
					"empresa de transporte de carga|godstransport"
				]
			],
			[
				"code" => "service_only",
				"cap" => 25,
				"flag" => "service_only",
				"patterns" => [
					"service only|services only|solo servicios|endast tjanster",
					"does not sell products|no vende productos|saljer inga produkter",
					"purely a service|empresa de servicios sin productos"
				]
			],
			[
				"code" => "enterprise_systems",
				"cap" => 45,
				"flag" => "enterprise_systems_review",
				"patterns" => [
					"\bsap\b|sap s 4hana|sap erp|oracle (erp|fusion)|microsoft dynamics 365|dynamics 365",
					"manhattan (wms|associates)|blue yonder|enterprise (erp|wms|resource planning)",
					"sistema erp empresarial|avancerat affarssystem|enterprise warehouse management"
				]
			]
		];

		$caps = [];
		foreach ($rules as $rule) {
			foreach ($snippets as $snippet) {
				$matched = self::matchPatterns(
					$snippet["norm"],
					$rule["patterns"],
					[]
				);
				if ($matched === []) {
					continue;
				}
				$caps[] = [
					"code" => $rule["code"],
					"cap" => $rule["cap"],
					"applied" => false,
					"evidence" => $snippet["text"],
					"source_urls" => $snippet["source_urls"],
					"source_indexes" => $snippet["source_indexes"] ?? [],
					"verification_status" => $snippet["status"],
					"reason_code" => $rule["code"]
				];
				$flags[] = $rule["flag"];
				break;
			}
		}

		// A service-industry company with no own-inventory evidence
		// at all is service-only even without the explicit phrase.
		$hasServiceCap = false;
		foreach ($caps as $cap) {
			if ($cap["code"] === "service_only") {
				$hasServiceCap = true;
			}
		}
		if (!$hasServiceCap && $ownInventoryPoints === 0) {
			$servicePatterns = [
				"consultoria|consulting|konsultforetag|konsulttjanster",
				"agencia de (marketing|publicidad)|marketing agency|reklambyra",
				"professional services|servicios profesionales",
				"software (development|consulting) services|desarrollo de software|it services|servicios de ti|it tjanster",
				"asesoria|advisory services|redovisning|contabilidad|accounting services",
				"servicios de (limpieza|seguridad|mantenimiento)|cleaning services|security services"
			];
			foreach ($snippets as $snippet) {
				if (
					self::matchPatterns($snippet["norm"], $servicePatterns, [])
					=== []
				) {
					continue;
				}
				$caps[] = [
					"code" => "service_only",
					"cap" => 25,
					"applied" => false,
					"evidence" => $snippet["text"],
					"source_urls" => $snippet["source_urls"],
					"source_indexes" => $snippet["source_indexes"] ?? [],
					"verification_status" => $snippet["status"],
					"reason_code" => "service_only_no_own_inventory_evidence"
				];
				$flags[] = "service_only";
				break;
			}
		}
		return $caps;
	}

	/** Claim the earning term and its semantic concept. */
	private static function claimTerm(array &$claimed, string $norm, string $term): void
	{
		$claimed["terms"][$norm][$term] = true;
		$concept = self::conceptOf($term);
		// Sector/catalog facts may legitimately inform a
		// distinct dimension (ICP sector vs SKU complexity,
		// catalog vs potential opportunity); commercial-model
		// facts are claimed globally so synonyms never count
		// twice for overlapping criteria.
		if (!in_array($concept, ["auto_parts", "sector", "smb", "catalog"], true)) {
			$claimed["concepts"][$concept] = true;
		}
	}

	/**
	 * Semantic fact a matched term evidences, across EN/ES/SV
	 * synonyms and differently worded claims. Distinct facts
	 * (warehouse vs distribution, catalog vs branches) keep
	 * distinct concepts and may each earn their criterion.
	 */
	private static function conceptOf(string $term): string
	{
		$map = [
			"operational_pain" => "/manual|manuell|spreadsheet|hoja de calculo|kalkylblad|excel|stockout|out of stock|falta de stock|sin stock|agotad|slutsalt|problem|issue|error|necesita|needs|behover/",
			"warehouse" => "/distribution cent|centro de distribucion|distributionscenter|logistics cent|centro logistico|logistikcenter|warehouse|almacen|bodega|lager|fulfillment|almacenamiento/",
			"sku" => "/sku|referencias|articulos|artiklar|variantes|variants|tallas|storlekar|sizes|thousands|miles|tusentals|hundreds|cientos/",
			"distribution" => "/distribu|distribution/",
			"wholesale" => "/wholesale|mayorista|por mayor|grossist|partihandel/",
			"retail" => "/retail|minorista|detalj/",
			"import" => "/import/",
			"manufacturing" => "/manufacturer|fabricante|fabrica|tillverk/",
			"own_inventory" => "/own inventory|inventario propio|stock propio|eget lager|propio inventario|in stock|en stock|existencias propias|lagerbestand/",
			"catalog" => "/catalog|katalog/",
			"branches" => "/sucursal|branch|filial|puntos de venta|points of sale|butiker|tiendas|stores|locations|ubicaciones|kedja|cadena|chain/",
			"auto_parts" => "/autopartes|auto parts|repuestos|reservdelar|spare parts/",
			"products" => "/productos|products|produkter|mercancia|merchandise/",
			"store" => "/tienda|store|butik|shop|webbutik|e commerce|comercio electronico/",
			"selling" => "/sell|vende|venta|saljer|forsaljning|sale/",
			"logistics" => "/logist/",
			"shipping" => "/envios|shipping|deliver|leverans|despacho|entrega|flota|fleet|transporte|transport/",
			"range" => "/gama|range|sortiment|variedad|variety|urval|linea de productos|product line/",
			"parts" => "/partes|piezas|parts|delar|componentes|components|komponenter|modelos|models|modeller/",
			"smb" => "/pyme|pequena|small|smaforetag|medelstort|familiar|family|familje/",
			"sector" => "/ferreteria|hardware|farmacia|pharmacy|apotek|supermercado|supermarket|livsmedel|construccion|building|bygg|electronica|electronics|elektronik|muebles|furniture|mobler|ropa|clothing|klader|textil|cosmeticos|cosmetics|kosmetika|belleza|beauty|juguetes|toys|leksaker|alimentos|food|bebidas|beverages|drycker/",
			"brand" => "/marca|brand|varumarke/",
			"customers" => "/clientes|customers|kunder/",
			"commerce" => "/comercio|commercial|comercial|negocio|business|foretag/",
		];
		foreach ($map as $concept => $pattern) {
			if (preg_match($pattern, $term) === 1) {
				return $concept;
			}
		}
		return $term;
	}

	/**
	 * Best tier match in one snippet whose matched keyword text has
	 * not already been claimed by another criterion.
	 */
	private static function matchSnippet(
		array $snippet,
		array $tiers,
		array $claimedTerms,
		array $claimedConcepts = []
	): ?array {
		foreach (["strong", "moderate", "weak"] as $tier) {
			$matched = self::matchPatterns(
				$snippet["norm"],
				$tiers[$tier] ?? [],
				$claimedTerms,
				$claimedConcepts
			);
			if ($matched !== []) {
				return ["tier" => $tier, "matched" => $matched];
			}
		}
		return null;
	}

	/**
	 * Matched keyword texts for patterns, skipping claimed terms,
	 * terms overlapping a claimed term ("distribution" inside
	 * "distribution center" is the same evidence), and negated
	 * matches ("no own inventory" is not own-inventory evidence).
	 */
	private static function matchPatterns(
		string $norm,
		array $patterns,
		array $claimedTerms,
		array $claimedConcepts = []
	): array {
		$matched = [];
		foreach ($patterns as $pattern) {
			$count = preg_match_all(
				"/\b(?:" . $pattern . ")\b/u",
				$norm,
				$matches,
				PREG_OFFSET_CAPTURE
			);
			if ($count === false || $count === 0) {
				continue;
			}
			foreach ($matches[0] as $match) {
				$term = trim($match[0]);
				if (
					$term === ""
					|| isset($claimedTerms[$term])
					|| isset($claimedConcepts[self::conceptOf($term)])
				) {
					continue;
				}
				$overlaps = false;
				foreach (array_keys($claimedTerms) as $claimed) {
					if (
						strpos(" " . $term . " ", " " . $claimed . " ")
							!== false
						|| strpos(" " . $claimed . " ", " " . $term . " ")
							!== false
					) {
						$overlaps = true;
						break;
					}
				}
				if ($overlaps || self::isNegated($norm, $match[1])) {
					continue;
				}
				// Inventory held for clients/third parties is
				// not own inventory.
				if (
					preg_match(
						"/(inventario|inventory|stock|productos|products) (de|for|of) (clientes|terceros|clients|customers|third parties)|almacena productos de clientes|holds inventory for clients|sin inventario propio|no own inventory/",
						$norm
					) === 1
					&& preg_match(
						"/own inventory|inventario propio|stock propio|eget lager|existencias propias/",
						$term
					) !== 1
					&& (
						in_array(
							self::conceptOf($term),
							["own_inventory", "warehouse", "products"],
							true
						)
						|| preg_match("/inventario|inventory|stock|almacena|lager/", $term) === 1
					)
				) {
					continue;
				}
				$matched[] = $term;
				break;
			}
		}
		return $matched;
	}

	/** True when a negation appears in the four words before $offset. */
	private static function isNegated(string $norm, int $offset): bool
	{
		$prefix = trim(substr($norm, 0, $offset));
		if ($prefix === "") {
			return false;
		}
		$words = explode(" ", $prefix);
		$window = array_slice($words, -4);
		foreach (
			[
				"no", "sin", "not", "never", "nunca", "tampoco",
				"utan", "inget", "ingen", "doesn", "don", "non"
			] as $negation
		) {
			if (in_array($negation, $window, true)) {
				return true;
			}
		}
		return false;
	}

	private static function tierPoints(
		int $max,
		string $tier,
		string $status
	): int {
		$fraction = $tier === "strong"
			? 1.0
			: ($tier === "moderate" ? 0.6 : 0.35);
		$points = (int) round($max * $fraction);
		if ($status === "inferred") {
			$points = (int) round($points / 2);
		}
		return $points;
	}

	// ---------------------------------------------------------------
	// Evidence confidence
	// ---------------------------------------------------------------

	private static function scoreConfidence(
		array $company,
		array $evidence,
		array $identity,
		array $claims,
		array $manualFields,
		array &$flags
	): array {
		$contributions = [];

		// Per-field best status and verified values (for conflicts).
		$fieldStatus = [];
		$verifiedValues = [];
		$unknownFields = [];
		foreach ($identity as $field => $entry) {
			$fieldStatus[$field] = $entry["status"];
			if ($entry["status"] === "verified" && $entry["value"] !== "") {
				$verifiedValues[$field][] = [
					"value" => $entry["value"],
					"source_urls" => $entry["source_urls"] ?? []
				];
				foreach ($entry["verified_values"] ?? [] as $extra) {
					$verifiedValues[$field][] = $extra;
				}
			}
			if ($entry["status"] === "unknown") {
				$unknownFields[$field] = true;
			}
		}
		foreach ($claims as $claim) {
			$field = $claim["field"];
			if ($field === "") {
				continue;
			}
			$current = $fieldStatus[$field] ?? "unknown";
			if (self::statusRank($claim["status"]) > self::statusRank($current)) {
				$fieldStatus[$field] = $claim["status"];
			}
			if ($claim["status"] === "verified") {
				$value = self::claimValue($claim["text"]);
				if ($value !== "") {
					$verifiedValues[$field][] = [
						"value" => $value,
						"source_urls" => $claim["source_urls"] ?? []
					];
				}
			}
			if ($claim["status"] === "unknown") {
				$unknownFields[$field] = true;
			}
		}
		foreach (self::CORE_FIELDS as $field) {
			$flat = $company[$field] ?? null;
			if ($field === "name") {
				$flat = $company["verified_name"]
					?? $company["company_name"]
					?? $company["name"]
					?? null;
			}
			if (is_string($flat) && trim($flat) !== "") {
				if (!isset($fieldStatus[$field])) {
					$fieldStatus[$field] = "inferred";
				}
			}
			if (in_array($field, $manualFields, true)) {
				$fieldStatus[$field] = "verified";
			}
		}

		// A verified identity entry verifies only its own
		// value: a different flat value is a conflict, not
		// a verified field (manual verification excepted).
		$flatMismatchFields = [];
		foreach (self::CORE_FIELDS as $field) {
			$entry = $identity[$field] ?? null;
			if (
				$entry === null
				|| $entry["status"] !== "verified"
				|| $entry["value"] === ""
				|| in_array($field, $manualFields, true)
			) {
				continue;
			}
			$flat = $field === "name"
				? ($company["verified_name"] ?? $company["company_name"] ?? $company["name"] ?? null)
				: ($company[$field] ?? null);
			if (
				is_string($flat)
				&& trim($flat) !== ""
				&& !self::fieldValuesEquivalent($field, $flat, $entry["value"])
			) {
				$flatMismatchFields[] = $field;
				$fieldStatus[$field] = "inferred";
			}
		}

		$verifiedCore = [];
		$coveredCore = [];
		$missingCore = [];
		foreach (self::CORE_FIELDS as $field) {
			$status = $fieldStatus[$field] ?? "unknown";
			if ($status === "verified") {
				$verifiedCore[] = $field;
				$coveredCore[] = $field;
			} elseif ($status === "inferred") {
				$coveredCore[] = $field;
			} else {
				$missingCore[] = $field;
			}
		}

		$identityPoints = (int) round(
			30 * count($verifiedCore) / count(self::CORE_FIELDS)
		);
		$contributions[] = self::contribution(
			"evidence_confidence",
			"identity_fields_verified",
			$identityPoints,
			30,
			$verifiedCore === []
				? ""
				: "Verified: " . implode(", ", $verifiedCore),
			[],
			$verifiedCore === [] ? "none" : "verified",
			$verifiedCore === []
				? "no_verified_identity_fields"
				: "verified_identity_fields"
		);

		$sources = self::collectSources($company, $evidence, $identity, $claims);
		$websiteCount = count($sources["official_website"]);
		$socialCount = count($sources["official_social"]);
		$externalCount = count($sources["external"]);
		$unverifiedCount = count($sources["unverified"]);
		// Corporate website pages carry the full source
		// weight. A corroborated official social profile is
		// real evidence but never a website page: it adds a
		// small bonus and cannot by itself reach the tiers
		// reserved for official website coverage.
		if ($websiteCount >= 3) {
			$sourcePoints = 20;
		} elseif ($websiteCount === 2) {
			$sourcePoints = 16;
		} elseif ($websiteCount === 1) {
			$sourcePoints = 10;
		} elseif ($socialCount > 0) {
			$sourcePoints = 6;
		} elseif ($externalCount > 0) {
			$sourcePoints = 6;
		} else {
			$sourcePoints = 0;
		}
		if ($websiteCount > 0 && $socialCount > 0) {
			$sourcePoints = min(20, $sourcePoints + 3);
		}
		$classifiedSources = [];
		foreach ($sources as $classification => $urls) {
			foreach ($urls as $url) {
				$classifiedSources[] = [
					"url" => $url,
					"classification" => $classification
				];
			}
		}
		$contributions[] = self::contribution(
			"evidence_confidence",
			"official_sources",
			$sourcePoints,
			20,
			"Official website sources: " . $websiteCount
				. ", official social sources: " . $socialCount
				. ", external sources: " . $externalCount
				. ", unverified sources: " . $unverifiedCount,
			array_slice(
				array_column($classifiedSources, "url"),
				0,
				10
			),
			$websiteCount > 0
				? "verified"
				: (($socialCount > 0 || $externalCount > 0)
					? "inferred"
					: "none"),
			$websiteCount > 0
				? "official_sources_present"
				: ($socialCount > 0
					? "official_social_sources_only"
					: ($externalCount > 0
						? "external_sources_only"
						: "no_sources")),
			[],
			["sources" => array_slice($classifiedSources, 0, 10)]
		);

		$coveragePoints = (int) round(
			20 * count($coveredCore) / count(self::CORE_FIELDS)
		);
		$contributions[] = self::contribution(
			"evidence_confidence",
			"field_evidence_coverage",
			$coveragePoints,
			20,
			$missingCore === []
				? "All core fields covered"
				: "Missing: " . implode(", ", $missingCore),
			[],
			$coveredCore === [] ? "none" : "inferred",
			$missingCore === [] ? "full_coverage" : "missing_fields"
		);

		$freshness = self::freshnessPoints($company, $flags);
		$contributions[] = self::contribution(
			"evidence_confidence",
			"research_freshness",
			$freshness["points"],
			15,
			$freshness["evidence"],
			[],
			$freshness["points"] > 0 ? "verified" : "none",
			$freshness["reason_code"]
		);

		$domains = [];
		foreach (
			array_merge(
				$sources["official_website"],
				$sources["official_social"],
				$sources["external"]
			) as $url
		) {
			$host = self::urlHost($url);
			if ($host !== "") {
				$domains[$host] = true;
			}
		}
		$domainCount = count($domains);
		$corroborationPoints = $domainCount >= 3
			? 15
			: ($domainCount === 2 ? 11 : ($domainCount === 1 ? 5 : 0));
		$contributions[] = self::contribution(
			"evidence_confidence",
			"corroboration",
			$corroborationPoints,
			15,
			"Distinct source domains: " . $domainCount,
			[],
			$domainCount >= 2 ? "verified" : ($domainCount === 1 ? "inferred" : "none"),
			$domainCount >= 2
				? "corroborated_by_multiple_sources"
				: "single_or_no_source"
		);

		// Conflicts: two genuinely different verified values
		// for one field, or a structured flat value that
		// genuinely differs from the verified entry. Equivalent
		// country names/codes (DO = Dominican Republic =
		// Republica Dominicana) are the same value, unknown or
		// absent information never contradicts a verified
		// field, and historical values only conflict when they
		// are themselves verified current claims.
		$conflictDetails = [];
		foreach ($verifiedValues as $field => $values) {
			$byCanonical = [];
			foreach ($values as $item) {
				$value = is_array($item) ? (string)($item["value"] ?? "") : (string)$item;
				$canonical = self::canonicalFieldValue($field, $value);
				if ($canonical === "" || strlen($canonical) > 80) {
					continue;
				}
				$byCanonical[$canonical]["value"] = $value;
				foreach ((is_array($item) ? $item["source_urls"] ?? [] : []) as $url) {
					$byCanonical[$canonical]["source_urls"][$url] = true;
				}
			}
			$canonicals = array_keys($byCanonical);
			$conflicting = [];
			for ($i = 0; $i < count($canonicals); $i++) {
				for ($j = $i + 1; $j < count($canonicals); $j++) {
					if (
						strpos($canonicals[$i], $canonicals[$j]) === false
						&& strpos($canonicals[$j], $canonicals[$i]) === false
					) {
						$conflicting[$canonicals[$i]] = true;
						$conflicting[$canonicals[$j]] = true;
					}
				}
			}
			if ($conflicting !== []) {
				$detailValues = [];
				$detailUrls = [];
				foreach (array_keys($conflicting) as $canonical) {
					$detailValues[] = $byCanonical[$canonical]["value"];
					foreach (array_keys($byCanonical[$canonical]["source_urls"] ?? []) as $url) {
						$detailUrls[$url] = true;
					}
				}
				$conflictDetails[] = [
					"field" => $field,
					"values" => $detailValues,
					"source_urls" => array_keys($detailUrls)
				];
			}
		}
		// Free-text flat summaries (activity/industry/
		// description, company vs verified name) routinely
		// differ in wording from the verified entry: they
		// are downgraded to inferred above, never promoted,
		// but only structured-field mismatches (country/
		// city) are conflicts.
		$structuredMismatches = array_values(array_intersect(
			$flatMismatchFields,
			["country", "city"]
		));
		foreach ($structuredMismatches as $field) {
			$entry = $identity[$field] ?? null;
			$flat = $company[$field] ?? null;
			$already = false;
			foreach ($conflictDetails as $detail) {
				if ($detail["field"] === $field) {
					$already = true;
				}
			}
			if (!$already && $entry !== null && is_string($flat)) {
				$conflictDetails[] = [
					"field" => $field,
					"values" => [$entry["value"], trim($flat)],
					"source_urls" => $entry["source_urls"] ?? []
				];
			}
		}
		$penalty = min(
			20,
			10 * count($conflictDetails)
		);
		if ($penalty > 0) {
			$flags[] = "conflicting_evidence";
			$parts = [];
			$conflictUrls = [];
			foreach ($conflictDetails as $detail) {
				$parts[] = "Conflicting verified " . $detail["field"]
					. " values: " . implode(" vs ", $detail["values"]);
				foreach ($detail["source_urls"] as $url) {
					$conflictUrls[$url] = true;
				}
			}
			$contributions[] = self::contribution(
				"evidence_confidence",
				"conflict_penalty",
				-$penalty,
				0,
				implode("; ", $parts),
				array_keys($conflictUrls),
				"verified",
				"conflicting_evidence",
				[],
				["conflicts" => $conflictDetails, "kind" => "penalty"]
			);
		}

		// Missing activity/industry evidence is penalized beyond the
		// coverage share: the core question is unanswered.
		if (
			($fieldStatus["business_activity"] ?? "unknown") === "unknown"
			&& ($fieldStatus["industry"] ?? "unknown") === "unknown"
		) {
			$contributions[] = self::contribution(
				"evidence_confidence",
				"missing_activity_penalty",
				-5,
				0,
				"No business activity or industry evidence",
				[],
				"none",
				"missing_activity_evidence",
				[],
				["kind" => "penalty"]
			);
		}

		$total = 0;
		foreach ($contributions as $contribution) {
			$total += $contribution["points"];
		}
		$score = max(0, min(100, $total));
		if ($score !== $total) {
			$contributions[] = self::contribution(
				"evidence_confidence",
				"clamp_adjustment",
				$score - $total,
				0,
				"",
				[],
				"none",
				"score_clamped",
				[],
				["kind" => "adjustment"]
			);
		}
		return ["score" => $score, "contributions" => $contributions];
	}

	private static function freshnessPoints(array $company, array &$flags): array
	{
		$researchedAt = $company["researched_at"] ?? null;
		$timestamp = is_string($researchedAt) && trim($researchedAt) !== ""
			? strtotime($researchedAt)
			: false;
		if ($timestamp === false) {
			$flags[] = "missing_researched_at";
			return [
				"points" => 0,
				"evidence" => "",
				"reason_code" => "missing_researched_at"
			];
		}
		$scoredAt = $company["scored_at"] ?? null;
		$now = is_string($scoredAt) && strtotime($scoredAt) !== false
			? strtotime($scoredAt)
			: time();
		$ageDays = max(0, (int) floor(($now - $timestamp) / 86400));
		if ($ageDays > 180) {
			$flags[] = "stale_research";
		}
		$points = $ageDays <= 30
			? 15
			: ($ageDays <= 90
				? 12
				: ($ageDays <= 180 ? 8 : ($ageDays <= 365 ? 4 : 0)));
		return [
			"points" => $points,
			"evidence" => "Researched " . $ageDays . " days ago",
			"reason_code" => $ageDays > 180
				? "stale_research"
				: "fresh_research"
		];
	}

	/**
	 * Distinct source URLs by classification:
	 * - official_website: on the company's own website host;
	 * - official_social: a social profile (Instagram,
	 *   Facebook, LinkedIn, ...) with demonstrated company
	 *   association (declared official by research evidence);
	 * - external: an independent source, including external
	 *   domains merely declared official and social profiles
	 *   without demonstrated association;
	 * - unverified: a source explicitly marked unverified /
	 *   unsupported.
	 * A declared-official flag alone never turns an external
	 * domain or a social profile into a corporate website
	 * page. www/non-www duplicates collapse and the strongest
	 * classification wins per URL.
	 */
	private static function collectSources(
		array $company,
		array $evidence,
		array $identity,
		array $claims
	): array {
		$websiteHost = self::urlHost(
			(string) ($company["website"] ?? $company["url"] ?? "")
		);
		$rank = [
			"unverified" => 0,
			"external" => 1,
			"official_social" => 2,
			"official_website" => 3
		];
		$byKey = [];
		$add = function (
			string $url,
			bool $declaredOfficial,
			bool $declaredUnverified = false
		) use (&$byKey, $websiteHost, $rank): void {
			$url = trim($url);
			if ($url === "") {
				return;
			}
			$host = self::urlHost($url);
			if (
				$websiteHost !== ""
				&& $host === $websiteHost
			) {
				$classification = "official_website";
			} elseif (self::isSocialHost($host)) {
				$classification = $declaredOfficial
					? "official_social"
					: "external";
			} elseif ($declaredUnverified) {
				$classification = "unverified";
			} else {
				$classification = "external";
			}
			$key = self::normalizeUrl($url);
			$existing = $byKey[$key] ?? null;
			if (
				$existing === null
				|| $rank[$classification]
					> $rank[$existing["classification"]]
			) {
				$byKey[$key] = [
					"url" => $url,
					"classification" => $classification
				];
			}
		};

		foreach (["evidence", "sources"] as $listKey) {
			$list = $evidence[$listKey] ?? [];
			if (!is_array($list)) {
				continue;
			}
			foreach ($list as $item) {
				if (is_string($item)) {
					$add($item, false);
				} elseif (is_array($item)) {
					$type = strtolower(
						(string) ($item["source_type"] ?? $item["type"] ?? "")
					);
					$strength = strtolower(
						(string) ($item["strength"] ?? "")
					);
					$add(
						(string) ($item["url"] ?? $item["source_url"] ?? ""),
						strpos($type, "official") !== false
							|| $strength === "official",
						strpos($type, "unverified") !== false
							|| strpos($type, "unsupported") !== false
							|| $strength === "unverified"
					);
				}
			}
		}
		$researchSources = $company["research_sources"] ?? null;
		if (is_string($researchSources)) {
			$researchSources = self::decodeArray($researchSources);
		}
		if (is_array($researchSources)) {
			foreach ($researchSources as $url) {
				if (is_string($url)) {
					$add($url, false);
				} elseif (is_array($url)) {
					$type = strtolower(
						(string) ($url["source_type"] ?? $url["type"] ?? "")
					);
					$add(
						(string) ($url["url"] ?? $url["source_url"] ?? ""),
						strpos($type, "official") !== false
					);
				}
			}
		}
		foreach ($identity as $entry) {
			foreach ($entry["source_urls"] as $url) {
				$add($url, $entry["strength"] === "official");
			}
		}
		foreach ($claims as $claim) {
			foreach ($claim["source_urls"] as $url) {
				$add($url, $claim["strength"] === "official");
			}
		}
		$result = [
			"official_website" => [],
			"official_social" => [],
			"external" => [],
			"unverified" => []
		];
		foreach ($byKey as $item) {
			$result[$item["classification"]][] = $item["url"];
		}
		return $result;
	}

	private static function isSocialHost(string $host): bool
	{
		foreach ([
			"instagram.com",
			"facebook.com",
			"fb.com",
			"linkedin.com",
			"twitter.com",
			"x.com",
			"youtube.com",
			"tiktok.com"
		] as $social) {
			if (
				$host === $social
				|| substr($host, -strlen("." . $social))
					=== "." . $social
			) {
				return true;
			}
		}
		return false;
	}

	/** Value part of a claim like "Verified city: Santo Domingo". */
	private static function claimValue(string $text): string
	{
		$text = trim($text);
		if (
			preg_match(
				"/^(?:verified|verificado)?\s*[a-z_ ]{2,30}:\s*(.+)$/iu",
				$text,
				$m
			) === 1
		) {
			return trim($m[1]);
		}
		return strlen($text) <= 80 ? $text : "";
	}

	// ---------------------------------------------------------------
	// Contact readiness
	// ---------------------------------------------------------------

	private static function scoreContactReadiness(
		array $contacts,
		array &$flags
	): array {
		$usable = [];
		$doNotContact = 0;
		foreach ($contacts as $contact) {
			if (!is_array($contact)) {
				continue;
			}
			if (
				self::truthy($contact["do_not_contact"] ?? false)
				|| self::truthy($contact["opted_out"] ?? false)
			) {
				$doNotContact++;
				continue;
			}
			if (
				strtoupper(trim((string) ($contact["verification_status"] ?? "")))
					=== "REJECTED"
			) {
				$flags[] = "rejected_contacts_excluded";
				continue;
			}
			$usable[] = $contact;
		}
		if ($contacts === []) {
			$flags[] = "no_contacts";
		}
		if ($doNotContact > 0) {
			$flags[] = "do_not_contact";
		}

		$contributions = [];
		$contributions[] = self::scoreVerifiedEmail($usable, $flags);
		$contributions[] = self::scoreRelevantContact($usable);
		$contributions[] = self::scoreVerifiedPhone($usable, $flags);
		$contributions[] = self::scoreContactForm($usable);
		$contributions[] = self::scorePrimaryActionable($usable);

		$total = 0;
		foreach ($contributions as $contribution) {
			$total += $contribution["points"];
		}
		return [
			"score" => max(0, min(100, $total)),
			"contributions" => $contributions
		];
	}

	private static function scoreVerifiedEmail(array $contacts, array &$flags): array
	{
		$freeDomains = [
			"gmail.com", "googlemail.com", "yahoo.com", "yahoo.es",
			"hotmail.com", "hotmail.es", "outlook.com", "live.com",
			"icloud.com", "aol.com", "protonmail.com", "proton.me"
		];
		$best = null;
		$unverified = null;
		foreach ($contacts as $contact) {
			$email = trim((string) ($contact["email"] ?? ""));
			if ($email === "" || strpos($email, "@") === false) {
				continue;
			}
			$at = strrchr($email, "@");
			$domain = $at === false ? "" : strtolower(substr($at, 1));
			$channel = self::channelStatus($contact, "email");
			if (!$channel["verified"]) {
				$unverified = $unverified ?? [
					"domain" => $domain,
					"status" => $channel["status"]
				];
				continue;
			}
			$corporate = !in_array($domain, $freeDomains, true);
			$points = $corporate ? 35 : 15;
			if ($best === null || $points > $best["points"]) {
				$best = [
					"points" => $points,
					"domain" => $domain,
					"corporate" => $corporate,
					"status" => $channel["status"],
					"source_url" => $channel["source_url"]
				];
			}
		}
		if ($best === null) {
			if ($unverified !== null) {
				$flags[] = "unverified_contact_channels";
			}
			return self::contribution(
				"contact_readiness",
				"verified_corporate_email",
				0,
				35,
				$unverified === null
					? ""
					: "Unverified email at " . $unverified["domain"],
				[],
				$unverified["status"] ?? "none",
				$unverified === null ? "no_email" : "unverified_email"
			);
		}
		$flags[] = "email_deliverability_not_verified";
		return self::contribution(
			"contact_readiness",
			"verified_corporate_email",
			$best["points"],
			35,
			"Published email at " . $best["domain"],
			$best["source_url"] === "" ? [] : [$best["source_url"]],
			$best["status"],
			$best["corporate"]
				? "email_published_not_deliverability_verified"
				: "free_email_domain"
		);
	}

	private static function scoreRelevantContact(array $contacts): array
	{
		$relevantTerms = [
			"operations", "operaciones", "operativa", "warehouse",
			"almacen", "bodega", "inventory", "inventario",
			"purchasing", "compras", "procurement", "logistics",
			"logistica", "supply chain", "owner", "propietario",
			"dueno", "founder", "fundador", "general manager",
			"gerente general", "director", "ceo", "lager", "inkop",
			"gerente", "manager", "administrador", "administrator"
		];
		$genericNames = [
			"ventas", "sales", "info", "contacto", "contact",
			"admin", "soporte", "support", "atencion al cliente",
			"customer service", "generic", "general"
		];
		$best = null;
		foreach ($contacts as $contact) {
			$name = trim((string) (
				$contact["name"]
				?? $contact["full_name"]
				?? $contact["contact_name"]
				?? trim(
					(string) ($contact["first_name"] ?? "")
					. " "
					. (string) ($contact["last_name"] ?? "")
				)
			));
			$named = $name !== ""
				&& strpos($name, "@") === false
				&& !in_array(self::normalizeText($name), $genericNames, true);
			$role = self::normalizeText(trim(
				(string) ($contact["job_title"] ?? $contact["title"] ?? $contact["role"] ?? "")
				. " "
				. (string) ($contact["department"] ?? $contact["area"] ?? "")
			));
			$relevant = false;
			foreach ($relevantTerms as $term) {
				if (
					preg_match("/\b" . preg_quote($term, "/") . "\b/u", $role)
					=== 1
				) {
					$relevant = true;
					break;
				}
			}
			if (!$named && !$relevant) {
				continue;
			}
			// A verified actionable channel never verifies
			// the person's name or role: only name/department
			// provenance does.
			$nameVerified = self::channelStatus($contact, "name")["verified"];
				$roleVerified = self::channelStatus($contact, "department")["verified"];
				$verified = $nameVerified && $roleVerified;
				if ($named && $relevant) {
					$points = $verified ? 25 : (($nameVerified || $roleVerified) ? 18 : 12);
					$reason = $verified
						? "relevant_named_contact"
						: "relevant_named_contact_unverified";
				} elseif ($relevant) {
					$verified = $roleVerified;
					$points = $verified ? 12 : 6;
				$reason = "relevant_department_only";
			} else {
				$points = 8;
				$reason = "named_contact_unknown_relevance";
			}
			if ($best === null || $points > $best["points"]) {
				$best = [
					"points" => $points,
					"evidence" => trim($name . " " . $role),
					"verified" => $verified,
					"reason_code" => $reason
				];
			}
		}
		if ($best === null) {
			return self::contribution(
				"contact_readiness",
				"relevant_named_contact",
				0,
				25,
				"",
				[],
				"none",
				"no_relevant_named_contact"
			);
		}
		return self::contribution(
			"contact_readiness",
			"relevant_named_contact",
			$best["points"],
			25,
			$best["evidence"],
			[],
			$best["verified"] ? "verified" : "unverified",
			$best["reason_code"]
		);
	}

	private static function scoreVerifiedPhone(array $contacts, array &$flags): array
	{
		$unverified = null;
		foreach ($contacts as $contact) {
			foreach (["whatsapp", "phone"] as $channelName) {
				$value = trim((string) ($contact[$channelName] ?? ""));
				if ($value === "") {
					continue;
				}
				$channel = self::channelStatus($contact, $channelName);
				if ($channel["verified"]) {
					return self::contribution(
						"contact_readiness",
						"verified_phone_or_whatsapp",
						20,
						20,
						"Verified " . $channelName . " channel",
						$channel["source_url"] === ""
							? []
							: [$channel["source_url"]],
						$channel["status"],
						"verified_" . $channelName
					);
				}
				$unverified = $unverified ?? $channel["status"];
			}
		}
		if ($unverified !== null) {
			$flags[] = "unverified_contact_channels";
		}
		return self::contribution(
			"contact_readiness",
			"verified_phone_or_whatsapp",
			0,
			20,
			"",
			[],
			$unverified ?? "none",
			$unverified === null
				? "no_phone_or_whatsapp"
				: "unverified_phone_or_whatsapp"
		);
	}

	private static function scoreContactForm(array $contacts): array
	{
		$unverifiedForm = null;
		foreach ($contacts as $contact) {
			$url = trim((string) (
				$contact["contact_form_url"]
				?? $contact["form_url"]
				?? ""
			));
			if ($url === "") {
				continue;
			}
			$channel = self::channelStatus($contact, "contact_form_url");
			if (!$channel["verified"]) {
				// An unverified or provenance-less form earns
				// no verified-channel points.
				$unverifiedForm = $channel["status"];
				continue;
			}
			return self::contribution(
				"contact_readiness",
				"contact_form",
				10,
				10,
				"Contact form: " . $url,
				[$url],
				$channel["status"],
				"contact_form_available"
			);
		}
		return self::contribution(
			"contact_readiness",
			"contact_form",
			0,
			10,
			$unverifiedForm === null ? "" : "Unverified contact form",
			[],
			$unverifiedForm ?? "none",
			$unverifiedForm === null
				? "no_contact_form"
				: "unverified_contact_form"
		);
	}

	private static function scorePrimaryActionable(array $contacts): array
	{
		$hasPrimary = false;
		foreach ($contacts as $contact) {
			$isPrimary = self::truthy(
				$contact["is_primary"] ?? $contact["primary"] ?? false
			);
			if (!$isPrimary) {
				continue;
			}
			$hasPrimary = true;
			if (self::hasVerifiedChannel($contact)) {
				return self::contribution(
					"contact_readiness",
					"primary_actionable_contact",
					10,
					10,
					"Primary contact has a verified actionable channel",
					[],
					"verified",
					"primary_actionable"
				);
			}
		}
		if ($hasPrimary) {
			return self::contribution(
				"contact_readiness",
				"primary_actionable_contact",
				0,
				10,
				"Primary contact has no verified actionable channel",
				[],
				"unverified",
				"primary_not_actionable"
			);
		}
		return self::contribution(
			"contact_readiness",
			"primary_actionable_contact",
			0,
			10,
			"",
			[],
			"none",
			"no_primary_contact"
		);
	}

	/**
	 * Per-channel verification from channel_provenance (array or
	 * JSON string) only. The headline verification_status never
	 * verifies an independently unsupported channel, and missing
	 * provenance (legacy rows) never implies verification. The
	 * one genuine legacy exception is a manually entered contact
	 * (source_type MANUAL, or headline MANUAL with manual source):
	 * a human entered those exact channel values. REJECTED
	 * contacts are excluded before scoring.
	 */
	private static function channelStatus(array $contact, string $channel): array
	{
		$provenance = $contact["channel_provenance"] ?? null;
		if (is_string($provenance)) {
			$provenance = self::decodeArray($provenance);
		}
		$aliases = [
			"contact_form_url" => ["contact_form_url", "form_url", "form", "contact_form"],
			"name" => ["name", "full_name", "contact_name", "first_name", "last_name"],
			"department" => ["department", "job_title", "title", "role"]
		];
		$keys = $aliases[$channel] ?? [$channel];
		if (is_array($provenance)) {
			foreach ($keys as $key) {
				$entry = $provenance[$key] ?? null;
				if (!is_array($entry)) {
					continue;
				}
				$status = strtoupper(trim((string) (
					$entry["status"]
					?? $entry["verification_status"]
					?? ""
				)));
				if ($status === "") {
					continue;
				}
				return [
					"present" => true,
					"verified" => in_array(
						$status,
						self::VERIFIED_CHANNEL_STATUSES,
						true
					),
					"status" => $status,
					"source_url" => trim((string) ($entry["source_url"] ?? ""))
				];
			}
		}
		$sourceType = strtoupper(trim((string) (
			$contact["source_type"] ?? ""
		)));
		$headline = strtoupper(trim((string) (
			$contact["verification_status"] ?? ""
		)));
		$hasProvenance = is_array($provenance) && $provenance !== [];
		if ($sourceType === "MANUAL" && !$hasProvenance) {
			return [
				"present" => false,
				"verified" => true,
				"status" => "MANUAL",
				"source_url" => trim((string) ($contact["source_url"] ?? ""))
			];
		}
		if ($headline !== "") {
			// Reported for explanation, never as verification.
			return [
				"present" => false,
				"verified" => false,
				"status" => $headline,
				"source_url" => ""
			];
		}
		return [
			"present" => false,
			"verified" => false,
			"status" => "none",
			"source_url" => ""
		];
	}

	private static function hasVerifiedChannel(array $contact): bool
	{
		foreach (["email", "phone", "whatsapp"] as $channel) {
			if (
				trim((string) ($contact[$channel] ?? "")) !== ""
				&& self::channelStatus($contact, $channel)["verified"]
			) {
				return true;
			}
		}
		$form = trim((string) (
			$contact["contact_form_url"] ?? $contact["form_url"] ?? ""
		));
		if ($form !== "") {
			$channel = self::channelStatus($contact, "contact_form_url");
			if ($channel["verified"]) {
				return true;
			}
		}
		return false;
	}

	// ---------------------------------------------------------------
	// Helpers
	// ---------------------------------------------------------------

	/**
	 * One scoring contribution. Normal contributions always
	 * satisfy 0 <= points <= max_points; penalties, caps and
	 * clamp adjustments are separate kinds with max_points 0
	 * and non-positive points, never a normal criterion
	 * exceeding its maximum. A violation is a scorer defect
	 * and throws instead of being silently clamped.
	 */
	private static function contribution(
		string $dimension,
		string $criterion,
		int $points,
		int $maxPoints,
		string $evidence,
		array $sourceUrls,
		string $verificationStatus,
		string $reasonCode,
		array $sourceIndexes = [],
		array $extra = []
	): array {
		$kind = (string)($extra["kind"] ?? "");
		if ($kind === "") {
			$kind = $maxPoints > 0 ? "normal" : "adjustment";
		}
		if (
			$kind === "normal"
			&& ($points < 0 || $points > $maxPoints)
		) {
			throw new \InvalidArgumentException(
				"Scoring contribution exceeds its maximum: "
				. $dimension . "/" . $criterion
			);
		}
		if (
			$kind !== "normal"
			&& ($maxPoints !== 0
				|| (($kind === "penalty" || $kind === "cap")
					&& $points > 0))
		) {
			throw new \InvalidArgumentException(
				"Scoring penalty/cap must be non-positive "
				. "with no maximum: "
				. $dimension . "/" . $criterion
			);
		}
		unset($extra["kind"]);
		return array_merge([
			"dimension" => $dimension,
			"criterion" => $criterion,
			"kind" => $kind,
			"points" => $points,
			"max_points" => $maxPoints,
			"evidence" => strlen($evidence) > 300
				? substr($evidence, 0, 300)
				: $evidence,
			"source_urls" => array_values(array_unique($sourceUrls)),
			"source_indexes" => array_values(array_unique($sourceIndexes)),
			"verification_status" => $verificationStatus,
			"reason_code" => $reasonCode
		], $extra);
	}

	private static function decodeArray($value): array
	{
		if (is_array($value)) {
			return $value;
		}
		if (is_string($value) && trim($value) !== "") {
			$decoded = json_decode($value, true);
			return is_array($decoded) ? $decoded : [];
		}
		return [];
	}

	private static function manualFields(array $company): array
	{
		$raw = $company["manually_verified_fields"] ?? [];
		if (is_string($raw)) {
			$raw = self::decodeArray($raw);
		}
		$fields = [];
		if (is_array($raw)) {
			foreach ($raw as $key => $value) {
				$field = is_string($value)
					? $value
					: (is_string($key) ? $key : "");
				$canonical = self::canonicalField($field);
				if ($canonical !== "") {
					$fields[] = $canonical;
				}
			}
		}
		return array_values(array_unique($fields));
	}

	private static function canonicalField(string $field): string
	{
		$field = strtolower(trim($field));
		$aliases = [
			"verified_name" => "name",
			"company_name" => "name",
			"legal_name" => "name",
			"verified_country" => "country",
			"verified_city" => "city",
			"location" => "city",
			"activity" => "business_activity",
			"sector" => "industry"
		];
		return $aliases[$field] ?? $field;
	}

	private static function normalizeStatus(string $status): string
	{
		$status = strtolower(trim($status));
		if (
			in_array(
				$status,
				["verified", "manual", "manually_verified", "official"],
				true
			)
		) {
			return "verified";
		}
		if ($status === "inferred") {
			return "inferred";
		}
		return "unknown";
	}

	private static function statusRank(string $status): int
	{
		return $status === "verified" ? 2 : ($status === "inferred" ? 1 : 0);
	}

	private static function fieldPriority(string $field): int
	{
		$priorities = [
			"business_activity" => 5,
			"industry" => 4,
			"inventory_context" => 3,
			"description" => 2,
			"summary" => 1
		];
		return $priorities[$field] ?? 2;
	}

	private static function isUnknownStatement(string $text): bool
	{
		$norm = self::normalizeText($text);
		foreach (
			[
				"could not be established",
				"cannot be established",
				"no se pudo establecer",
				"no pudo establecerse",
				"not established",
				"insufficient evidence",
				"evidencia insuficiente",
				"unknown"
			] as $phrase
		) {
			if ($norm === $phrase || strpos($norm, $phrase) !== false) {
				// "unknown" only as the whole statement.
				if ($phrase === "unknown" && $norm !== "unknown") {
					continue;
				}
				return true;
			}
		}
		return false;
	}

	/**
	 * Canonical comparison value for a structured field.
	 * Country values fold to their ISO 3166 alpha-2 code
	 * across EN/ES/SV names, alpha-2/alpha-3 codes and
	 * composite multilingual aliases (parenthetical
	 * translations, slash/dash separated equivalents), so
	 * spelling/language/formatting variants of one country
	 * never read as conflicting countries. A composite
	 * value only canonicalizes when every meaningful
	 * component resolves, independently and exactly, to
	 * the same country: no unrestricted substring matching
	 * and never the first recognized country of a genuinely
	 * conflicting composite. Unknown or ambiguous country
	 * values canonicalize to "" and never contradict a
	 * verified country. Original evidence text and source
	 * references are preserved untouched elsewhere.
	 */
	private static function canonicalFieldValue(
		string $field,
		string $value
	): string {
		if ($field !== "country") {
			return self::normalizeText($value);
		}
		return self::countryCode($value) ?? "";
	}

	private static function fieldValuesEquivalent(
		string $field,
		string $a,
		string $b
	): bool {
		if ($field === "country") {
			$codeA = self::countryCode($a);
			$codeB = self::countryCode($b);
			// Unknown or ambiguous on either side is not a
			// verified contradiction.
			return $codeA === null
				|| $codeB === null
				|| $codeA === $codeB;
		}
		return self::canonicalFieldValue($field, $a)
			=== self::canonicalFieldValue($field, $b);
	}

	/**
	 * Resolve a country value to one ISO alpha-2 code, or
	 * null when unknown/ambiguous. Composite values are
	 * split on parentheses, slashes, commas, semicolons,
	 * pipes and spaced dashes; each component must resolve
	 * exactly (dictionary name/code, or an exact covering
	 * segmentation into dictionary names/codes) and all
	 * components must identify the same country.
	 */
	private static function countryCode(string $value): ?string
	{
		$map = self::countryAliases();
		$parts = preg_split(
			"/[()\[\]\/\\\\|;,]+|\s+(?:\x{2014}|\x{2013}|-)\s+/u",
			$value
		);
		if ($parts === false) {
			return null;
		}
		$codes = [];
		foreach ($parts as $part) {
			$norm = self::normalizeText($part);
			if ($norm === "" || $norm === "the") {
				continue;
			}
			$componentCodes = self::countryComponentCodes(
				$norm,
				$map
			);
			if ($componentCodes === null) {
				return null;
			}
			foreach ($componentCodes as $code) {
				$codes[$code] = true;
			}
		}
		if (count($codes) !== 1) {
			return null;
		}
		return array_key_first($codes);
	}

	/**
	 * Codes for one normalized component: an exact
	 * dictionary hit, or an exact segmentation of every
	 * token into dictionary names/codes (longest phrase
	 * first). Any unmatched token makes the component
	 * unknown (null) instead of selecting a substring.
	 *
	 * @param array<string,string> $map
	 * @return list<string>|null
	 */
	private static function countryComponentCodes(
		string $norm,
		array $map
	): ?array {
		if (isset($map[$norm])) {
			return [$map[$norm]];
		}
		$tokens = explode(" ", $norm);
		$codes = [];
		$offset = 0;
		while ($offset < count($tokens)) {
			$matched = false;
			$maxPhrase = min(4, count($tokens) - $offset);
			for ($length = $maxPhrase; $length >= 1; $length--) {
				$phrase = implode(
					" ",
					array_slice($tokens, $offset, $length)
				);
				if (isset($map[$phrase])) {
					$codes[] = $map[$phrase];
					$offset += $length;
					$matched = true;
					break;
				}
			}
			if (!$matched) {
				return null;
			}
		}
		return $codes === [] ? null : $codes;
	}

	/** @return array<string,string> normalized alias => alpha-2 */
	private static function countryAliases(): array
	{
		static $map = null;
		if ($map === null) {
			$countries = [
				"DO" => ["dominican republic", "republica dominicana", "dominikanska republiken", "dom", "do"],
				"ES" => ["spain", "espana", "spanien", "esp", "es"],
				"SE" => ["sweden", "suecia", "sverige", "swe", "se"],
				"MX" => ["mexico", "mejico", "mex", "mx"],
				"CO" => ["colombia", "col", "co"],
				"CL" => ["chile", "chl", "cl"],
				"PE" => ["peru", "per", "pe"],
				"PA" => ["panama", "pan", "pa"],
				"EC" => ["ecuador", "ecu", "ec"],
				"BR" => ["brazil", "brasil", "bra", "br"],
				"HN" => ["honduras", "hnd", "hn"],
				"GT" => ["guatemala", "gtm", "gt"],
				"CR" => ["costa rica", "cri", "cr"],
				"AR" => ["argentina", "arg", "ar"],
				"UY" => ["uruguay", "ury", "uy"],
				"PY" => ["paraguay", "pry", "py"],
				"BO" => ["bolivia", "bol", "bo"],
				"VE" => ["venezuela", "ven", "ve"],
				"PR" => ["puerto rico", "pri", "pr"],
				"CU" => ["cuba", "cub", "cu"],
				"NI" => ["nicaragua", "nic", "ni"],
				"SV" => ["el salvador", "slv", "sv"],
				"US" => ["united states", "united states of america", "estados unidos", "usa", "eeuu", "forenta staterna", "us"],
				"CA" => ["canada", "can", "ca"],
				"GB" => ["united kingdom", "reino unido", "storbritannien", "gbr", "gb", "uk"],
				"DE" => ["germany", "alemania", "tyskland", "deu", "de"],
				"FR" => ["france", "francia", "frankrike", "fra", "fr"],
				"IT" => ["italy", "italia", "italien", "ita", "it"],
				"PT" => ["portugal", "prt", "pt"],
				"NL" => ["netherlands", "paises bajos", "holland", "nederlanderna", "nld", "nl"],
				"NO" => ["norway", "noruega", "norge", "nor", "no"],
				"DK" => ["denmark", "dinamarca", "danmark", "dnk", "dk"],
				"FI" => ["finland", "finlandia", "fin", "fi"],
				"PL" => ["poland", "polonia", "polen", "pol", "pl"],
				"CN" => ["china", "chn", "cn"],
				"JP" => ["japan", "japon", "jpn", "jp"],
				"IN" => ["india", "ind", "in"],
				"AU" => ["australia", "aus", "au"],
				"GR" => ["greece", "grecia", "grekland", "grc", "gr"],
				"IE" => ["ireland", "irlanda", "irland", "irl", "ie"],
				"BE" => ["belgium", "belgica", "belgien", "bel", "be"],
				"CH" => ["switzerland", "suiza", "schweiz", "che", "ch"],
				"AT" => ["austria", "osterrike", "aut", "at"],
				"CZ" => ["czechia", "czech republic", "chequia", "tjeckien", "cze", "cz"],
				"HU" => ["hungary", "hungria", "ungern", "hun", "hu"],
				"RO" => ["romania", "rumania", "rumanien", "rou", "ro"],
				"BG" => ["bulgaria", "bulgarien", "bgr", "bg"],
				"HR" => ["croatia", "croacia", "kroatien", "hrv", "hr"],
				"SK" => ["slovakia", "eslovaquia", "slovakien", "svk", "sk"],
				"SI" => ["slovenia", "eslovenia", "slovenien", "svn", "si"],
				"LT" => ["lithuania", "lituania", "litauen", "ltu", "lt"],
				"LV" => ["latvia", "letonia", "lettland", "lva", "lv"],
				"EE" => ["estonia", "estland", "est", "ee"],
				"IS" => ["iceland", "islandia", "island", "isl", "is"],
				"LU" => ["luxembourg", "luxemburgo", "lux", "lu"],
				"MT" => ["malta", "mlt", "mt"],
				"CY" => ["cyprus", "chipre", "cypern", "cyp", "cy"],
				"HT" => ["haiti", "hti", "ht"],
				"JM" => ["jamaica", "jam", "jm"],
				"TT" => ["trinidad and tobago", "trinidad y tobago", "tto", "tt"],
				"BS" => ["bahamas", "bhs", "bs"],
				"BZ" => ["belize", "belice", "blz", "bz"],
				"GY" => ["guyana", "guy", "gy"],
				"SR" => ["suriname", "surinam", "sur", "sr"],
				"NZ" => ["new zealand", "nueva zelanda", "nya zeeland", "nzl", "nz"],
			];
			$map = [];
			foreach ($countries as $code => $names) {
				foreach ($names as $name) {
					$map[$name] = $code;
				}
			}
		}
		return $map;
	}

	/** Lowercase, accent-stripped, punctuation collapsed to spaces. */
	private static function normalizeText(string $text): string
	{
		$text = function_exists("mb_strtolower")
			? mb_strtolower($text, "UTF-8")
			: strtolower($text);
		$text = strtr($text, [
			"á" => "a", "à" => "a", "ä" => "a", "å" => "a", "â" => "a",
			"é" => "e", "è" => "e", "ë" => "e", "ê" => "e",
			"í" => "i", "ì" => "i", "ï" => "i", "î" => "i",
			"ó" => "o", "ò" => "o", "ö" => "o", "ô" => "o", "ø" => "o",
			"ú" => "u", "ù" => "u", "ü" => "u", "û" => "u",
			"ñ" => "n", "ç" => "c", "ß" => "ss", "æ" => "ae"
		]);
		$text = preg_replace("/[^a-z0-9]+/u", " ", $text);
		return trim(preg_replace("/\s+/u", " ", (string) $text));
	}

	/**
	 * Source URLs of an identity/claim entry: its own
	 * source_urls plus URLs resolved from positional
	 * source_indexes against this attempt's evidence list
	 * (evidence[] entries with url/source_url), preserving
	 * claim-to-source references that carry indexes only.
	 */
	private static function entrySourceUrls(array $entry, array $evidence): array
	{
		$urls = self::urlList($entry["source_urls"] ?? []);
		$list = $evidence["evidence"] ?? [];
		if (is_array($list)) {
			$byIndex = [];
			foreach (array_values($list) as $position => $item) {
				$key = is_array($item) && isset($item["index"]) && is_numeric($item["index"])
					? (int)$item["index"]
					: $position;
				$byIndex[$key] = $item;
			}
			foreach (self::indexList($entry["source_indexes"] ?? []) as $index) {
				$item = $byIndex[$index] ?? null;
				if (is_string($item)) {
					$urls[] = $item;
				} elseif (is_array($item)) {
					$url = trim((string) ($item["url"] ?? $item["source_url"] ?? ""));
					if ($url !== "") {
						$urls[] = $url;
					}
				}
			}
		}
		return array_values(array_unique($urls));
	}

	private static function indexList($value): array
	{
		if (!is_array($value)) {
			return [];
		}
		$indexes = [];
		foreach ($value as $index) {
			if (is_numeric($index) && (int) $index >= 0) {
				$indexes[] = (int) $index;
			}
		}
		return array_values(array_unique($indexes));
	}

	private static function urlList($value): array
	{
		if (is_string($value)) {
			$value = [$value];
		}
		if (!is_array($value)) {
			return [];
		}
		$urls = [];
		foreach ($value as $url) {
			if (is_string($url) && trim($url) !== "") {
				$urls[] = trim($url);
			}
		}
		return array_values(array_unique($urls));
	}

	private static function urlHost(string $url): string
	{
		$host = parse_url(trim($url), PHP_URL_HOST);
		if (!is_string($host) || $host === "") {
			return "";
		}
		$host = strtolower($host);
		return strpos($host, "www.") === 0 ? substr($host, 4) : $host;
	}

	private static function normalizeUrl(string $url): string
	{
		$host = self::urlHost($url);
		$path = parse_url(trim($url), PHP_URL_PATH);
		$path = is_string($path) ? rtrim($path, "/") : "";
		return $host === "" ? strtolower(trim($url)) : $host . $path;
	}

	private static function truthy($value): bool
	{
		if (is_bool($value)) {
			return $value;
		}
		if (is_numeric($value)) {
			return (int) $value !== 0;
		}
		if (is_string($value)) {
			return in_array(
				strtolower(trim($value)),
				["1", "true", "yes", "si", "t"],
				true
			);
		}
		return false;
	}
}
