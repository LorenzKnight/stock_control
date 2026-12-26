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
 * Unknown stays unknown: with no verified/inferred business
 * activity or industry evidence at all the outcome is
 * INSUFFICIENT_EVIDENCE and level is null (business_fit is still
 * reported as the provisional computed value). Evidence present but
 * weak is a poor fit: COMPLETED with level LOW.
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

	private const VERIFIED_CHANNEL_STATUSES = [
		"OFFICIAL_PUBLISHED",
		"EXTERNALLY_CORROBORATED",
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

		$insufficient = !self::hasActivityEvidence($snippets);
		if ($insufficient) {
			$flags[] = "insufficient_evidence";
		}
		if (
			strtoupper((string) ($company["research_status"] ?? ""))
				=== "INSUFFICIENT_EVIDENCE"
			&& !$insufficient
		) {
			// Historical verified evidence exists even though the
			// latest research attempt was insufficient (Onelux shape).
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
			"caps" => $fit["caps"]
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
			$candidate = [
				"field" => $field,
				"value" => $value,
				"status" => $status,
				"source_urls" => self::urlList($entry["source_urls"] ?? []),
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
		$push = function ($entry, string $groupStatus) use (&$claims): void {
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
				"source_urls" => self::urlList($entry["source_urls"] ?? []),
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
			array $sourceUrls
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
					"source_urls" => $sourceUrls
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
					$entry["source_urls"]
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
				$claim["source_urls"]
			);
		}
		$summary = $evidence["summary"] ?? $company["summary"] ?? null;
		if (is_string($summary)) {
			// An AI summary is inference, never verified evidence.
			$add($summary, "inferred", "summary", []);
		}
		foreach ($fitFields as $field) {
			$value = $company[$field] ?? null;
			if (!is_string($value) || trim($value) === "") {
				continue;
			}
			// A stored flat value alone is inferred; the identity
			// entry (or manual verification) decides otherwise.
			$status = $identity[$field]["status"] ?? "inferred";
			if ($status === "unknown") {
				// A present flat value is inferred evidence even
				// when the stored identity entry still says unknown.
				$status = "inferred";
			}
			if (in_array($field, $manualFields, true)) {
				$status = "verified";
			}
			$add(
				$value,
				$status,
				$field,
				$identity[$field]["source_urls"] ?? []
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

	// ---------------------------------------------------------------
	// Business fit
	// ---------------------------------------------------------------

	private static function scoreBusinessFit(array $snippets, array &$flags): array
	{
		$config = self::fitKeywordConfig();
		$claimed = []; // snippet norm => [matched keyword text => true]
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
					$claimed[$snippet["norm"]] ?? []
				);
				if ($match === null) {
					continue;
				}
				$points = self::tierPoints(
					$max,
					$match["tier"],
					$snippet["status"]
				);
				if (
					$best === null
					|| $points > $best["points"]
					|| (
						$points === $best["points"]
						&& $snippet["status"] === "verified"
						&& $best["snippet"]["status"] !== "verified"
					)
				) {
					$best = [
						"points" => $points,
						"tier" => $match["tier"],
						"matched" => $match["matched"],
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
			// Claim only the keyword text that earned the points:
			// a distinct keyword group in the same snippet may
			// still serve another criterion, the same text may not.
			$claimed[$best["snippet"]["norm"]][$best["matched"][0]] = true;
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
					: "matched_" . $best["tier"] . "_evidence"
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
				"fit_capped"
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
			"manual (stock|inventory|inventario|lager)",
			"(stock|inventory|inventario) (control|management|gestion|hantering)",
			"control de (inventario|stock|existencias)",
			"gestion de (inventario|stock|existencias)",
			"lagerhantering|inventariehantering",
			"spreadsheet|hoja de calculo|kalkylblad",
			"\bexcel\b",
			"stockouts?|out of stock|falta de stock|sin stock|agotad\w*|slutsalt",
			"(inventory|stock|inventario) (problems?|issues?|errors?|problemas|errores)",
			"problemas de (inventario|stock)",
			"needs? (an? )?(inventory|stock) (system|control|software)",
			"necesita (un )?(sistema|control) de inventario",
			"behover (ett )?(lager|inventarie)system",
			"inventory (tracking|software|system)",
			"sistema de inventario",
			"lagersystem"
		];
		$best = null;
		foreach ($snippets as $snippet) {
			$matched = self::matchPatterns(
				$snippet["norm"],
				$explicit,
				$claimed[$snippet["norm"]] ?? []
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
			// Claim only the keyword text that earned the points:
			// a distinct keyword group in the same snippet may
			// still serve another criterion, the same text may not.
			$claimed[$best["snippet"]["norm"]][$best["matched"][0]] = true;
			return self::contribution(
				"business_fit",
				"operational_needs",
				$best["points"],
				$max,
				$best["snippet"]["text"],
				$best["snippet"]["source_urls"],
				$best["snippet"]["status"],
				"explicit_operational_need"
			);
		}

		$potential = [
			"catalog\w*|katalog\w*",
			"sucursal\w*|branch\w*|filial\w*",
			"puntos de venta|points of sale"
		];
		foreach ($snippets as $snippet) {
			$matched = self::matchPatterns(
				$snippet["norm"],
				$potential,
				$claimed[$snippet["norm"]] ?? []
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
		// Claim only the keyword text that earned the points:
		// a distinct keyword group in the same snippet may
		// still serve another criterion, the same text may not.
		$claimed[$best["snippet"]["norm"]][$best["matched"][0]] = true;
		return self::contribution(
			"business_fit",
			"operational_needs",
			$best["points"],
			$max,
			$best["snippet"]["text"],
			$best["snippet"]["source_urls"],
			$best["snippet"]["status"],
			"potential_opportunity"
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
				"strong" => [
					"distribuidor\w*|distributor\w*|distribuye|distribuyen|distributes|distributing",
					"wholesale|mayorista\w*|al por mayor|grossist\w*|partihandel",
					"retailer\w*|minorista\w*|detaljhandel|detaljist\w*",
					"manufacturer\w*|fabricante\w*|fabrica\b|tillverkare|tillverkar",
					"importador\w*|importer\w*|importor\w*|importerar|importa\b",
					"own inventory|inventario propio|stock propio|eget lager|propio inventario",
					"(we|they) sell|vende\w*|sells|selling|saljer|forsaljning",
					"venta de|ventas de|sale of|sales of",
					"tienda (online|virtual)|online store|webbutik|e commerce|comercio electronico"
				],
				"moderate" => [
					"distribucion|distribution|distribu\w*",
					"tienda\w*|store\w*|butik\w*|shop\w*",
					"productos|products|produkter|mercancia|merchandise",
					"comercio|commercial|comercial"
				],
				"weak" => [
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
					"wholesale|mayorista\w*|grossist\w*",
					"retail|minorista\w*|detaljhandel",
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
				"strong" => [
					"sucursal\w*|branch\w*|filial\w*",
					"multiple (locations|stores|branches)|varias (tiendas|ubicaciones)|flera butiker",
					"cadena de tiendas|store chain|butikskedja",
					"puntos de venta|points of sale"
				],
				"moderate" => [
					"tiendas en|stores in|butiker i",
					"a nivel nacional|nationwide|rikstackande|en todo el pais"
				],
				"weak" => [
					"presencia en|presence in|narvaro i"
				]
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
					"verification_status" => $snippet["status"],
					"reason_code" => "service_only_no_own_inventory_evidence"
				];
				$flags[] = "service_only";
				break;
			}
		}
		return $caps;
	}

	/**
	 * Best tier match in one snippet whose matched keyword text has
	 * not already been claimed by another criterion.
	 */
	private static function matchSnippet(
		array $snippet,
		array $tiers,
		array $claimedTerms
	): ?array {
		foreach (["strong", "moderate", "weak"] as $tier) {
			$matched = self::matchPatterns(
				$snippet["norm"],
				$tiers[$tier] ?? [],
				$claimedTerms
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
		array $claimedTerms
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
				if ($term === "" || isset($claimedTerms[$term])) {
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
				$verifiedValues[$field][] = $entry["value"];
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
					$verifiedValues[$field][] = $value;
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
		$officialCount = count($sources["official"]);
		$externalCount = count($sources["external"]);
		if ($officialCount >= 3) {
			$sourcePoints = 20;
		} elseif ($officialCount === 2) {
			$sourcePoints = 16;
		} elseif ($officialCount === 1) {
			$sourcePoints = 10;
		} elseif ($externalCount > 0) {
			$sourcePoints = 6;
		} else {
			$sourcePoints = 0;
		}
		$contributions[] = self::contribution(
			"evidence_confidence",
			"official_sources",
			$sourcePoints,
			20,
			"Official sources: " . $officialCount
				. ", external sources: " . $externalCount,
			array_slice(
				array_merge($sources["official"], $sources["external"]),
				0,
				10
			),
			$officialCount > 0 ? "verified" : ($externalCount > 0 ? "inferred" : "none"),
			$officialCount > 0
				? "official_sources_present"
				: ($externalCount > 0
					? "external_sources_only"
					: "no_sources")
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
			array_merge($sources["official"], $sources["external"]) as $url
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

		// Conflicts: two different verified values for one field, or
		// an unknown statement contradicting a verified field.
		$conflictFields = [];
		foreach ($verifiedValues as $field => $values) {
			$distinct = [];
			foreach ($values as $value) {
				$norm = self::normalizeText($value);
				if ($norm !== "" && strlen($norm) <= 80) {
					$distinct[$norm] = true;
				}
			}
			$norms = array_keys($distinct);
			for ($i = 0; $i < count($norms); $i++) {
				for ($j = $i + 1; $j < count($norms); $j++) {
					if (
						strpos($norms[$i], $norms[$j]) === false
						&& strpos($norms[$j], $norms[$i]) === false
					) {
						$conflictFields[$field] = true;
					}
				}
			}
		}
		$contradictedFields = [];
		foreach (array_keys($unknownFields) as $field) {
			if (($fieldStatus[$field] ?? "unknown") === "verified") {
				$contradictedFields[] = $field;
			}
		}
		$penalty = min(20, 10 * count($conflictFields))
			+ min(10, 5 * count($contradictedFields));
		if ($penalty > 0) {
			$flags[] = "conflicting_evidence";
			$parts = [];
			if ($conflictFields !== []) {
				$parts[] = "Conflicting verified values: "
					. implode(", ", array_keys($conflictFields));
			}
			if ($contradictedFields !== []) {
				$parts[] = "Unknown contradicts verified: "
					. implode(", ", $contradictedFields);
			}
			$contributions[] = self::contribution(
				"evidence_confidence",
				"conflict_penalty",
				-$penalty,
				0,
				implode("; ", $parts),
				[],
				"verified",
				"conflicting_evidence"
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
				"missing_activity_evidence"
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
				"score_clamped"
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
	 * Distinct source URLs split official/external. Official means
	 * declared official (source_type/strength) or on the company's
	 * own website host. www/non-www duplicates collapse.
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
		$official = [];
		$external = [];
		$add = function (string $url, bool $declaredOfficial) use (
			&$official,
			&$external,
			$websiteHost
		): void {
			$url = trim($url);
			if ($url === "") {
				return;
			}
			$key = self::normalizeUrl($url);
			$isOfficial = $declaredOfficial
				|| ($websiteHost !== "" && self::urlHost($url) === $websiteHost);
			if ($isOfficial) {
				$official[$key] = $url;
				unset($external[$key]);
			} elseif (!isset($official[$key])) {
				$external[$key] = $url;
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
					$add(
						(string) ($item["url"] ?? ""),
						strpos($type, "official") !== false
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
		return [
			"official" => array_values($official),
			"external" => array_values($external)
		];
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
			if (self::truthy($contact["do_not_contact"] ?? $contact["opted_out"] ?? false)) {
				$doNotContact++;
				continue;
			}
			$usable[] = $contact;
		}
		if ($contacts === [] || ($usable === [] && $doNotContact === 0)) {
			$flags[] = "no_contacts";
		}
		if ($usable === [] && $doNotContact > 0) {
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
				?? ""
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
			$verified = self::channelStatus($contact, "name")["verified"]
				|| self::channelStatus($contact, "department")["verified"]
				|| self::hasVerifiedChannel($contact);
			if ($named && $relevant) {
				$points = $verified ? 25 : 12;
				$reason = $verified
					? "relevant_named_contact"
					: "relevant_named_contact_unverified";
			} elseif ($relevant) {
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
			if (!$channel["verified"] && $channel["status"] !== "none") {
				continue;
			}
			return self::contribution(
				"contact_readiness",
				"contact_form",
				10,
				10,
				"Contact form: " . $url,
				[$url],
				$channel["present"] ? $channel["status"] : "published",
				"contact_form_available"
			);
		}
		return self::contribution(
			"contact_readiness",
			"contact_form",
			0,
			10,
			"",
			[],
			"none",
			"no_contact_form"
		);
	}

	private static function scorePrimaryActionable(array $contacts): array
	{
		foreach ($contacts as $contact) {
			$isPrimary = self::truthy(
				$contact["is_primary"] ?? $contact["primary"] ?? false
			);
			if (!$isPrimary) {
				continue;
			}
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
	 * Per-channel verification from channel_provenance (array or JSON
	 * string). Provenance wins over the headline verification_status;
	 * the headline is only a fallback for rows predating provenance.
	 * Only OFFICIAL_PUBLISHED / EXTERNALLY_CORROBORATED (or manual
	 * verification) count; UNVERIFIED earns nothing.
	 */
	private static function channelStatus(array $contact, string $channel): array
	{
		$provenance = $contact["channel_provenance"] ?? null;
		if (is_string($provenance)) {
			$provenance = self::decodeArray($provenance);
		}
		$aliases = [
			"contact_form_url" => ["contact_form_url", "form_url", "form", "contact_form"],
			"name" => ["name", "full_name", "contact_name"],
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
		$headline = strtoupper(trim((string) (
			$contact["verification_status"] ?? ""
		)));
		if ($headline !== "") {
			return [
				"present" => false,
				"verified" => in_array(
					$headline,
					self::VERIFIED_CHANNEL_STATUSES,
					true
				),
				"status" => $headline,
				"source_url" => trim((string) ($contact["source_url"] ?? ""))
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
			if ($channel["verified"] || $channel["status"] === "none") {
				return true;
			}
		}
		return false;
	}

	// ---------------------------------------------------------------
	// Helpers
	// ---------------------------------------------------------------

	private static function contribution(
		string $dimension,
		string $criterion,
		int $points,
		int $maxPoints,
		string $evidence,
		array $sourceUrls,
		string $verificationStatus,
		string $reasonCode
	): array {
		return [
			"dimension" => $dimension,
			"criterion" => $criterion,
			"points" => $points,
			"max_points" => $maxPoints,
			"evidence" => strlen($evidence) > 300
				? substr($evidence, 0, 300)
				: $evidence,
			"source_urls" => array_values(array_unique($sourceUrls)),
			"verification_status" => $verificationStatus,
			"reason_code" => $reasonCode
		];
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
