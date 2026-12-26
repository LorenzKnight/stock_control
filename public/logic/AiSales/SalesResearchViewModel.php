<?php

namespace App\AiSales;

/**
 * Canonical presentation contract for Company Research.
 *
 * Built once in PHP from the stored company row; JavaScript
 * renders it verbatim and never reclassifies identity state,
 * prunes unknowns, de-duplicates claims/sources or recomputes
 * qualification staleness.  Identity reconciliation itself is
 * delegated to SalesResearchIdentity (single algorithm), and
 * this class only shapes the result for presentation:
 *
 * - profile: current stored flat values;
 * - last_successful_research: fields/claims/evidence of the
 *   retained (historical) research, attempt-tagged;
 * - latest_attempt: the newest run, kept separate so an
 *   insufficient/failed attempt never masquerades as, or
 *   negates, the historical verification;
 * - fields/claims/counts/sources: the canonical display set
 *   (counts always equal the rendered item counts, sources
 *   are a unique registry referenced by id);
 * - qualification: score, level, timestamp and staleness;
 * - job: current asynchronous status;
 * - diagnostics: localizable codes with message keys; raw
 *   codes stay available for the expanded technical view.
 *
 * Read-only: building the view model performs no DB writes
 * and never promotes an unsupported value to verified.
 */
final class SalesResearchViewModel
{
	private const STATE_RANK = [
		'unknown' => 0,
		'inferred' => 1,
		'verified' => 2
	];

	/**
	 * $canonicalStaleness is the verdict computed
	 *        once from the original persisted inputs by the
	 *        caller (enrichCompany). When provided it is used
	 *        verbatim: the verdict is never recomputed against
	 *        presentation-reconciled evidence, whose shape
	 *        differs from the stored snapshot inputs and would
	 *        produce false STALE results. Direct callers that
	 *        pass a raw stored row may omit it.
	 * @param array{stale: bool, reason_code: ?string}|null $canonicalStaleness
	 */
	public static function fromCompany(
		array $company,
		?array $contacts = null,
		?array $canonicalStaleness = null
	): array {
		$evidence = self::decodeEvidence(
			$company['research_evidence'] ?? null
		);
		// Source indexes are positional within each attempt's
		// own evidence list; capture both namespaces before
		// reconciliation de-duplicates evidence entries.
		$historicalIndexUrls = self::indexUrlMap(
			$evidence['evidence'] ?? []
		);
		$latestIndexUrls = self::indexUrlMap(
			$evidence['latest_attempt']['evidence'] ?? []
		);
		$flat = self::flatValues($company);
		$manual = self::manualFields($company);

		$reconciled = SalesResearchIdentity::reconcileEvidence(
			$evidence,
			$flat,
			$manual,
			self::nullableString($company['identity_source'] ?? null)
		);

		$sources = [];
		$sourceIds = [];
		$registerSource = static function (
			?string $url,
			array $meta = [],
			?string $attempt = null
		) use (&$sources, &$sourceIds): ?string {
			if ($url === null || trim($url) === '') {
				return null;
			}
			$key = SalesResearchIdentity::sourceUrlKey($url);
			if (isset($sourceIds[$key])) {
				$id = $sourceIds[$key];
				if ($attempt !== null && !in_array(
					$attempt,
					$sources[$id]['attempts'],
					true
				)) {
					$sources[$id]['attempts'][] = $attempt;
				}
				foreach ($meta as $name => $value) {
					if (($sources[$id][$name] ?? null) === null
						&& $value !== null) {
						$sources[$id][$name] = $value;
					}
				}
				return $id;
			}
			$id = 'src-' . (count($sources) + 1);
			$sourceIds[$key] = $id;
			$sources[$id] = [
				'id' => $id,
				'url' => trim($url),
				'title' => $meta['title'] ?? null,
				'source_type' => $meta['source_type'] ?? null,
				'page_kind' => $meta['page_kind'] ?? null,
				'corroborated' => $meta['corroborated'] ?? null,
				'attempts' => $attempt !== null ? [$attempt] : []
			];
			return $id;
		};

		// Evidence entries seed the registry with metadata;
		// claim/field URLs then resolve to the same ids.
		foreach (self::evidenceEntries($reconciled) as $attemptName => $entries) {
			foreach ($entries as $entry) {
			$registerSource(
				self::nullableString(
					$entry['url'] ?? $entry['source_url'] ?? null
				),
				[
					'title' => self::nullableString(
						$entry['title'] ?? null
					),
					'source_type' => self::nullableString(
						$entry['source_type'] ?? null
					),
					'page_kind' => self::nullableString(
						$entry['page_kind'] ?? null
					),
					'corroborated' => isset($entry['corroborated'])
						? (bool)$entry['corroborated']
						: null
				],
				$attemptName
			);
			}
		}
		foreach (self::plainSources($company) as $url) {
			$registerSource($url);
		}

		$fields = self::shapeFields(
			$reconciled['identity_fields'] ?? [],
			'last_successful',
			$registerSource,
			$historicalIndexUrls
		);
		$claims = self::shapeClaims(
			$reconciled['claims'] ?? [],
			'last_successful',
			$registerSource,
			$historicalIndexUrls
		);

		// Presentation de-duplication only: claims that merely
		// repeat an identity field value (already shown in the
		// grid/header) are folded into that field, keeping
		// their source references; the generic removed-claims
		// notice is not an unknown fact and leaves the count.
		[$fields, $claims] = self::dedupePresentationClaims(
			$fields,
			$claims
		);

		$attempt = is_array($reconciled['latest_attempt'] ?? null)
			? $reconciled['latest_attempt']
			: null;
		$latestAttempt = self::shapeLatestAttempt(
			$attempt,
			$company,
			$registerSource,
			$latestIndexUrls
		);
		if ($latestAttempt !== null) {
			[$latestAttempt, $fields, $claims] =
				self::dedupeLatestAttempt(
					$latestAttempt,
					$fields,
					$claims
				);
		}
		$diagnostics = self::shapeDiagnostics(
			$reconciled,
			$attempt
		);
		// A successful historical research exists only when a
		// completed run was retained; manual verification or a
		// lone insufficient attempt never fabricates one.
		$hasSuccessful = self::nullableString(
			$company['researched_at'] ?? null
		) !== null;
		$historicalFields = array_values(array_filter(
			$fields,
			static fn ($field) => $field['origin'] !== 'manual'
		));

		$staleness = SalesResearchIdentity::qualificationStaleness(
			$company
		);
		// Canonical snapshot staleness is the only verdict,
		// calculated once from the original persisted inputs.
		// JavaScript renders stale/stale_reason_code verbatim.
		$canonical = $canonicalStaleness
			?? SalesQualificationService::staleness(
				$company,
				$contacts
			);
		$qualificationStale = $canonical['stale'];
		$score = $company['qualification_score'] ?? null;
		$breakdown = $company['qualification_breakdown'] ?? null;
		if (is_string($breakdown)) {
			$breakdown = json_decode($breakdown, true);
		}
		$historicalBreakdown = null;
		$latestAttemptBreakdown = null;
		if (is_array($breakdown)) {
			if (
				array_key_exists('historical', $breakdown)
				|| array_key_exists('latest_attempt', $breakdown)
			) {
				$historicalBreakdown = $breakdown['historical'] ?? null;
				$latestAttemptBreakdown = $breakdown['latest_attempt'] ?? null;
			} elseif (
				strtoupper((string)($company['qualification_status'] ?? ''))
					=== 'INSUFFICIENT'
				&& is_numeric($score)
			) {
				// Pre-wrapper rows: the stored breakdown is the
				// latest insufficient attempt, not the
				// historical score's breakdown.
				$latestAttemptBreakdown = $breakdown;
			} else {
				$historicalBreakdown = $breakdown;
			}
		}

		return [
			'profile' => $flat + [
				'company_name' => self::nullableString(
					$company['company_name'] ?? $company['name'] ?? null
				),
				'website' => self::nullableString(
					$company['website'] ?? null
				),
				'manually_verified_fields' => $manual
			],
			'last_successful_research' => $hasSuccessful ? [
				'researched_at' => self::nullableString(
					$company['researched_at'] ?? null
				),
				'fields' => self::fieldsByName($historicalFields),
				'claims' => $claims,
				'unknowns' => array_values(
					$reconciled['unknowns'] ?? []
				),
				'diagnostics' => array_values(array_filter(
					$diagnostics,
					static fn ($d) => $d['attempt'] === 'last_successful'
				))
			] : null,
			'latest_attempt' => $latestAttempt,
			'fields' => $fields,
			'claims' => $claims,
			'counts' => [
				'verified' => count($claims['verified']),
				'inferred' => count($claims['inferred']),
				'unknown' => count($claims['unknown']),
				'sources' => count($sources)
			],
			'sources' => array_values($sources),
			'qualification' => [
				'score' => is_numeric($score) ? $score + 0 : null,
				'level' => self::nullableString(
					$company['qualification_level'] ?? null
				),
				'qualified_at' => self::nullableString(
					$company['qualified_at'] ?? null
				),
				'business_fit' => is_numeric($company['business_fit_score'] ?? null) ? $company['business_fit_score'] + 0 : null,
				'evidence_confidence' => is_numeric($company['evidence_confidence_score'] ?? null) ? $company['evidence_confidence_score'] + 0 : null,
				'contact_readiness' => is_numeric($company['contact_readiness_score'] ?? null) ? $company['contact_readiness_score'] + 0 : null,
				'model_version' => self::nullableString($company['qualification_model_version'] ?? null),
				'status' => self::nullableString($company['qualification_status'] ?? null),
				'stale' => $qualificationStale,
				'stale_reason_code' => $canonical['reason_code'],
				'preliminary' => self::breakdownPreliminary($historicalBreakdown),
				'evidence_sufficiency' => self::breakdownSufficiency($historicalBreakdown),
				'outcome' => is_array($historicalBreakdown)
					? self::nullableString($historicalBreakdown['outcome'] ?? null)
					: null,
				'reason_code' => is_array($historicalBreakdown)
					? self::nullableString($historicalBreakdown['reason_code'] ?? null)
					: null,
				'breakdown_integrity' => self::breakdownIntegrity($historicalBreakdown),
				'historical' => is_numeric($score) ? [
					'score' => $score + 0,
					'level' => self::nullableString($company['qualification_level'] ?? null),
					'qualified_at' => self::nullableString($company['qualified_at'] ?? null),
					'business_fit' => is_numeric($company['business_fit_score'] ?? null) ? $company['business_fit_score'] + 0 : null,
					'evidence_confidence' => is_numeric($company['evidence_confidence_score'] ?? null) ? $company['evidence_confidence_score'] + 0 : null,
					'contact_readiness' => is_numeric($company['contact_readiness_score'] ?? null) ? $company['contact_readiness_score'] + 0 : null,
					'model_version' => self::nullableString($company['qualification_model_version'] ?? null),
					'preliminary' => self::breakdownPreliminary($historicalBreakdown),
					'evidence_sufficiency' => self::breakdownSufficiency($historicalBreakdown),
					'breakdown_integrity' => self::breakdownIntegrity($historicalBreakdown),
					'breakdown' => $historicalBreakdown,
				] : null,
				'latest_attempt' => $latestAttemptBreakdown === null
					? null
					: [
						'outcome' => is_array($latestAttemptBreakdown)
							? self::nullableString($latestAttemptBreakdown['outcome'] ?? null)
							: null,
						'reason' => is_array($latestAttemptBreakdown)
							? self::nullableString($latestAttemptBreakdown['reason'] ?? null)
							: null,
						'reason_code' => is_array($latestAttemptBreakdown)
							? self::nullableString($latestAttemptBreakdown['reason_code'] ?? null)
							: null,
						'model_version' => is_array($latestAttemptBreakdown)
							? self::nullableString($latestAttemptBreakdown['model_version'] ?? null)
							: null,
						'attempted_at' => is_array($latestAttemptBreakdown)
							? self::nullableString($latestAttemptBreakdown['attempted_at'] ?? null)
							: null,
						'dimensions' => is_array($latestAttemptBreakdown)
							&& is_array($latestAttemptBreakdown['dimensions'] ?? null)
							? $latestAttemptBreakdown['dimensions']
							: null,
						'breakdown' => $latestAttemptBreakdown,
					],
				'latest_research_at' =>
					$staleness['latest_research_at']
			],
			'job' => [
				'status' => strtoupper(trim((string)(
					$company['research_job_status']
					?? $company['research_status']
					?? 'PENDING'
				))),
				'retry_count' => isset($company['research_retry_count'])
					? (int)$company['research_retry_count']
					: null
			],
			'diagnostics' => $diagnostics
		];
	}

	/**
	 * Preliminary / sufficiency facts from a persisted
	 * breakdown, verbatim. Preliminary is independent from
	 * COMPLETED, STALE and insufficient-evidence outcomes
	 * and is never inferred here or in JavaScript.
	 */
	private static function breakdownPreliminary($breakdown): ?bool
	{
		if (!is_array($breakdown)) {
			return null;
		}
		if (array_key_exists('preliminary', $breakdown)) {
			return (bool)$breakdown['preliminary'];
		}
		$sufficiency = $breakdown['evidence_sufficiency'] ?? null;
		if (
			is_array($sufficiency)
			&& array_key_exists('preliminary', $sufficiency)
		) {
			return (bool)$sufficiency['preliminary'];
		}
		return null;
	}

	private static function breakdownSufficiency($breakdown): ?array
	{
		if (
			is_array($breakdown)
			&& is_array($breakdown['evidence_sufficiency'] ?? null)
		) {
			return $breakdown['evidence_sufficiency'];
		}
		return null;
	}

	/**
	 * Contribution invariant check for a persisted
	 * breakdown: normal contributions never exceed their
	 * maximum and per-dimension totals match the stored
	 * dimension scores. Violations are reported, never
	 * silently clamped or hidden.
	 */
	private static function breakdownIntegrity($breakdown): ?array
	{
		if (
			!is_array($breakdown)
			|| !is_array($breakdown['contributions'] ?? null)
		) {
			return null;
		}
		$violations = [];
		$totals = [];
		foreach ($breakdown['contributions'] as $item) {
			if (!is_array($item)) {
				continue;
			}
			$dimension = (string)($item['dimension'] ?? '');
			$points = $item['points'] ?? null;
			$max = $item['max_points'] ?? null;
			$kind = (string)($item['kind'] ?? (
				is_numeric($max) && $max > 0 ? 'normal' : 'adjustment'
			));
			if (is_numeric($points) && $dimension !== '') {
				$totals[$dimension] = ($totals[$dimension] ?? 0)
					+ $points;
			}
			if (
				$kind === 'normal'
				&& is_numeric($points)
				&& is_numeric($max)
				&& ($points < 0 || $points > $max)
			) {
				$violations[] = [
					'dimension' => $dimension,
					'criterion' => (string)($item['criterion'] ?? ''),
					'points' => $points + 0,
					'max_points' => $max + 0,
					'violation' => 'points_exceed_maximum'
				];
			}
		}
		$dimensions = is_array($breakdown['dimensions'] ?? null)
			? $breakdown['dimensions']
			: [];
		foreach ($dimensions as $dimension => $score) {
			if (
				is_numeric($score)
				&& isset($totals[$dimension])
				&& $totals[$dimension] != $score
			) {
				$violations[] = [
					'dimension' => (string)$dimension,
					'criterion' => null,
					'points' => $totals[$dimension] + 0,
					'max_points' => $score + 0,
					'violation' => 'dimension_total_mismatch'
				];
			}
		}
		return [
			'valid' => $violations === [],
			'violations' => $violations,
			'dimension_totals' => $totals
		];
	}

	private static function shapeFields(
		array $identityFields,
		string $attempt,
		callable $registerSource,
		array $indexUrls = []
	): array {
		$fields = [];
		foreach ($identityFields as $entry) {
			if (!is_array($entry) || empty($entry['field'])) {
				continue;
			}
			$sourceIds = self::resolveSourceIds(
				$entry,
				$registerSource,
				$indexUrls,
				$attempt
			);
			$strength = self::nullableString(
				$entry['strength'] ?? null
			) ?? 'unknown';
			$fields[] = [
				'field' => (string)$entry['field'],
				'value' => self::nullableString(
					$entry['value'] ?? null
				),
				'state' => self::state($entry['state'] ?? null),
				'strength' => $strength,
				'source_ids' => $sourceIds,
				// Manual verification is its own origin, never
				// presented as an AI research result.
				'attempt' => $strength === 'manual'
					? 'manual' : $attempt,
				'origin' => $strength === 'manual'
					? 'manual' : 'research'
			];
		}
		return $fields;
	}

	/**
	 * Claims grouped by state, de-duplicated only when the
	 * canonical field, normalized value and verification
	 * state all match.  A weaker-state claim is a distinct
	 * presentation fact: it is never folded into, and its
	 * provenance never merges into, a stronger-state claim.
	 */
	private static function shapeClaims(
		array $claims,
		string $attempt,
		callable $registerSource,
		array $indexUrls = []
	): array {
		$byKey = [];
		foreach ($claims as $claim) {
			if (!is_array($claim)) {
				continue;
			}
			$text = self::nullableString($claim['text'] ?? null);
			if ($text === null) {
				continue;
			}
			$state = self::state(
				$claim['status'] ?? $claim['state'] ?? null
			);
			$field = SalesResearchIdentity::canonicalClaimField(
				self::nullableString($claim['field'] ?? null),
				$text
			);
			$key = self::factKey(
				$field,
				self::claimValueKey($field, $text),
				$state
			);
			$sourceIds = self::resolveSourceIds(
				$claim,
				$registerSource,
				$indexUrls,
				$attempt
			);
			$shaped = [
				'field' => $field,
				'text' => $text,
				'status' => $state,
				'strength' => self::nullableString(
					$claim['strength'] ?? null
				) ?? $state,
				'source_ids' => $sourceIds,
				'attempt' => $attempt
			];
			if (!isset($byKey[$key])) {
				$byKey[$key] = $shaped;
			} else {
				$byKey[$key]['source_ids'] = self::mergeSourceIds(
					$byKey[$key]['source_ids'],
					$sourceIds
				);
			}
		}
		$grouped = ['verified' => [], 'inferred' => [], 'unknown' => []];
		foreach ($byKey as $claim) {
			$grouped[$claim['status']][] = $claim;
		}
		return $grouped;
	}

	private const REMOVED_CLAIMS_NOTICE =
		'Some proposed claims could not be verified from the evidence and were removed.';

	/**
	 * Canonical presentation identity of a fact: canonical
	 * field + normalized value + verification state.  Text
	 * prefixes are never part of the identity, so distinct
	 * commercial facts that merely share a prefix (Onelux
	 * vs Oneluxcar, Santo Domingo vs Santo Domingo Este)
	 * are always preserved.
	 */
	private static function factKey(
		string $field,
		string $normalizedValue,
		string $state
	): string {
		$canonical = SalesResearchIdentity::canonicalField($field)
			?? $field;
		return $canonical . '|' . $normalizedValue . '|' . $state;
	}

	/**
	 * Normalized claim value: a labelled claim for its own
	 * canonical field ("Verified city: Santo Domingo")
	 * carries the value after the label; any other claim
	 * text is the value itself.
	 */
	private static function claimValueKey(
		string $field,
		string $text
	): string {
		if (preg_match(
			'/^([a-z][a-z ]{0,40})\s*:\s*(.+)$/i',
			trim($text),
			$matches
		) === 1) {
			$labelField = SalesResearchIdentity::canonicalField(
				str_replace(
					' ',
					'_',
					mb_strtolower(trim($matches[1]))
				)
			);
			$canonical = SalesResearchIdentity::canonicalField($field)
				?? $field;
			if ($labelField !== null && $labelField === $canonical) {
				return SalesResearchIdentity::dedupeKey($matches[2]);
			}
		}
		return SalesResearchIdentity::dedupeKey($text);
	}

	private static function mergeSourceIds(
		array $existing,
		array $additional
	): array {
		return array_values(array_unique(array_merge(
			$existing,
			$additional
		)));
	}

	/**
	 * Fold display-redundant claims into the identity field
	 * they repeat (same canonical field and normalized
	 * value).  Provenance merges only when the claim
	 * independently supports the field value at the same
	 * verification state: an inferred claim, or a claim
	 * about another field, never merges its sources into a
	 * verified field.
	 */
	private static function dedupePresentationClaims(
		array $fields,
		array $claims
	): array {
		$fieldIndexByKey = [];
		foreach ($fields as $index => $field) {
			if (($field['value'] ?? null) !== null) {
				$fieldIndexByKey[self::factKey(
					(string)$field['field'],
					SalesResearchIdentity::dedupeKey(
						(string)$field['value']
					),
					''
				)] = $index;
			}
		}
		foreach (['verified', 'inferred', 'unknown'] as $status) {
			$kept = [];
			foreach ($claims[$status] ?? [] as $claim) {
				if ($claim['text'] === self::REMOVED_CLAIMS_NOTICE) {
					continue;
				}
				$match = $status === 'unknown' ? null
					: ($fieldIndexByKey[self::factKey(
						(string)$claim['field'],
						self::claimValueKey(
							(string)$claim['field'],
							(string)$claim['text']
						),
						''
					)] ?? null);
				if ($match !== null) {
					if ($status === $fields[$match]['state']) {
						$fields[$match]['source_ids'] =
							self::mergeSourceIds(
								$fields[$match]['source_ids'],
								$claim['source_ids']
							);
					}
					continue;
				}
				$kept[] = $claim;
			}
			$claims[$status] = $kept;
		}
		return [$fields, $claims];
	}

	/**
	 * The latest attempt must not re-display facts already
	 * shown in the retained research above it.  A latest
	 * claim is redundant only when canonical field,
	 * normalized value and verification state all match a
	 * shown field or claim; its supporting evidence then
	 * merges into that shown fact.  Distinct facts sharing
	 * a text prefix, a value under another field, or the
	 * same value at a weaker state are preserved as-is.
	 *
	 * @return array{0: array, 1: array, 2: array}
	 */
	private static function dedupeLatestAttempt(
		array $latestAttempt,
		array $fields,
		array $claims
	): array {
		$shown = [];
		foreach ($fields as $index => $field) {
			if (($field['value'] ?? null) !== null) {
				$shown[self::factKey(
					(string)$field['field'],
					SalesResearchIdentity::dedupeKey(
						(string)$field['value']
					),
					(string)$field['state']
				)] = ['kind' => 'field', 'index' => $index];
			}
		}
		foreach ($claims as $status => $group) {
			foreach ($group as $index => $claim) {
				$key = self::factKey(
					(string)$claim['field'],
					self::claimValueKey(
						(string)$claim['field'],
						(string)$claim['text']
					),
					(string)$status
				);
				if (!isset($shown[$key])) {
					$shown[$key] = [
						'kind' => 'claim',
						'status' => (string)$status,
						'index' => $index
					];
				}
			}
		}
		foreach (['verified', 'inferred', 'unknown'] as $status) {
			$kept = [];
			foreach ($latestAttempt['claims'][$status] ?? [] as $claim) {
				if ($claim['text'] === self::REMOVED_CLAIMS_NOTICE) {
					continue;
				}
				$key = self::factKey(
					(string)$claim['field'],
					self::claimValueKey(
						(string)$claim['field'],
						(string)$claim['text']
					),
					$status
				);
				$target = $shown[$key] ?? null;
				if ($target === null) {
					$kept[] = $claim;
					continue;
				}
				if ($target['kind'] === 'field') {
					$fields[$target['index']]['source_ids'] =
						self::mergeSourceIds(
							$fields[$target['index']]['source_ids'],
							$claim['source_ids']
						);
				} else {
					$claims[$target['status']][$target['index']]
						['source_ids'] = self::mergeSourceIds(
							$claims[$target['status']]
								[$target['index']]['source_ids'],
							$claim['source_ids']
						);
				}
			}
			$latestAttempt['claims'][$status] = $kept;
		}
		$shownUnknowns = [];
		foreach ($claims['unknown'] ?? [] as $claim) {
			$shownUnknowns[self::factKey(
				(string)$claim['field'],
				SalesResearchIdentity::dedupeKey(
					(string)$claim['text']
				),
				'unknown'
			)] = true;
		}
		$latestAttempt['unknowns'] = array_values(array_filter(
			$latestAttempt['unknowns'] ?? [],
			static function ($unknown) use ($shownUnknowns) {
				$text = is_array($unknown)
					? (string)($unknown['text'] ?? '')
					: (string)$unknown;
				if ($text === self::REMOVED_CLAIMS_NOTICE) {
					return false;
				}
				$key = self::factKey(
					SalesResearchIdentity::canonicalClaimField(
						null,
						$text
					),
					SalesResearchIdentity::dedupeKey($text),
					'unknown'
				);
				return !isset($shownUnknowns[$key]);
			}
		));
		return [$latestAttempt, $fields, $claims];
	}

	private static function shapeLatestAttempt(
		?array $attempt,
		array $company,
		callable $registerSource,
		array $indexUrls = []
	): ?array {
		if ($attempt === null) {
			return null;
		}
		$status = strtoupper(trim((string)(
			$attempt['outcome']
			?? $attempt['status']
			?? $company['research_status']
			?? 'INSUFFICIENT_EVIDENCE'
		)));
		return [
			'status' => $status,
			'succeeded' => $status === 'COMPLETED',
			'attempted_at' => self::nullableString(
				$attempt['attempted_at'] ?? null
			),
			'fields' => self::shapeFields(
				$attempt['identity_fields'] ?? [],
				'latest_attempt',
				$registerSource,
				$indexUrls
			),
			'claims' => self::shapeClaims(
				$attempt['claims'] ?? [],
				'latest_attempt',
				$registerSource,
				$indexUrls
			),
			'unknowns' => array_values($attempt['unknowns'] ?? [])
		];
	}

	private static function shapeDiagnostics(
		array $reconciled,
		?array $attempt
	): array {
		$diagnostics = [];
		$seen = [];
		$collect = static function ($bag, string $attemptName) use (
			&$diagnostics,
			&$seen,
			&$collect
		): void {
			if (!is_array($bag)) {
				return;
			}
			$reasons = is_array($bag['reasons'] ?? null)
				? $bag['reasons'] : [];
			foreach ($reasons as $reason) {
				if (is_array($reason)) {
					$collect($reason, $attemptName);
				}
			}
			foreach (['gate_code', 'failure_code', 'code'] as $name) {
				$code = self::nullableString($bag[$name] ?? null);
				$key = $attemptName . '|' . $code;
				if ($code === null || isset($seen[$key])) {
					continue;
				}
				$seen[$key] = true;
				$diagnostics[] = [
					'code' => $code,
					'message_key' => 'diag_' . $code,
					'attempt' => $attemptName
				];
			}
		};
		$collect($reconciled['diagnostics'] ?? null, 'last_successful');
		$collect($attempt['diagnostics'] ?? null, 'latest_attempt');
		return $diagnostics;
	}

	private static function fieldsByName(array $fields): array
	{
		$byName = [];
		foreach ($fields as $field) {
			$byName[$field['field']] = $field;
		}
		return $byName;
	}

	private static function evidenceEntries(array $reconciled): array
	{
		$grouped = [];
		foreach ([
			'last_successful' => $reconciled['evidence'] ?? [],
			'latest_attempt' =>
				$reconciled['latest_attempt']['evidence'] ?? []
		] as $attemptName => $list) {
			$grouped[$attemptName] = [];
			if (is_array($list)) {
				foreach ($list as $entry) {
					if (is_array($entry)) {
						$grouped[$attemptName][] = $entry;
					}
				}
			}
		}
		return $grouped;
	}

	/** Positional source_index => URL within one attempt. */
	private static function indexUrlMap(mixed $evidence): array
	{
		$map = [];
		if (!is_array($evidence)) {
			return $map;
		}
		foreach (array_values($evidence) as $position => $entry) {
			if (!is_array($entry)) {
				continue;
			}
			$url = self::nullableString(
				$entry['url'] ?? $entry['source_url'] ?? null
			);
			if ($url !== null) {
				// Stable evidence index wins over position.
				$index = isset($entry['index']) && is_numeric($entry['index'])
					? (int)$entry['index']
					: $position;
				$map[$index] = $url;
			}
		}
		return $map;
	}

	/**
	 * Resolve both source_urls and positional source_indexes
	 * (against this attempt's own evidence list) into
	 * canonical registry ids, preserving original evidence.
	 */
	private static function resolveSourceIds(
		array $entry,
		callable $registerSource,
		array $indexUrls,
		string $attempt
	): array {
		$ids = [];
		$urls = [];
		foreach ((array)($entry['source_urls'] ?? []) as $url) {
			if (is_string($url)) {
				$urls[] = $url;
			}
		}
		$single = self::nullableString($entry['source_url'] ?? null);
		if ($single !== null) {
			$urls[] = $single;
		}
		foreach ((array)($entry['source_indexes'] ?? []) as $index) {
			if (is_numeric($index)
				&& isset($indexUrls[(int)$index])) {
				$urls[] = $indexUrls[(int)$index];
			}
		}
		foreach ($urls as $url) {
			$id = $registerSource($url, [], $attempt);
			if ($id !== null && !in_array($id, $ids, true)) {
				$ids[] = $id;
			}
		}
		return $ids;
	}

	private static function plainSources(array $company): array
	{
		$value = $company['research_sources'] ?? null;
		if (is_string($value) && trim($value) !== '') {
			$decoded = json_decode($value, true);
			$value = is_array($decoded) ? $decoded : [];
		}
		$urls = [];
		foreach ((array)$value as $source) {
			$url = is_array($source)
				? self::nullableString(
					$source['url'] ?? $source['source_url'] ?? null
				)
				: self::nullableString($source);
			if ($url !== null) {
				$urls[] = $url;
			}
		}
		return $urls;
	}

	private static function flatValues(array $company): array
	{
		$values = [];
		foreach (array_keys(SalesResearchIdentity::FIELDS) as $field) {
			$values[$field] = self::nullableString(
				$company[$field] ?? null
			);
		}
		return $values;
	}

	private static function manualFields(array $company): array
	{
		$value = $company['manually_verified_fields'] ?? [];
		if (is_string($value) && trim($value) !== '') {
			$decoded = json_decode($value, true);
			$value = is_array($decoded) ? $decoded : [];
		}
		return array_values(array_filter(
			(array)$value,
			static fn ($field) => is_string($field)
				&& isset(SalesResearchIdentity::FIELDS[$field])
		));
	}

	private static function decodeEvidence(mixed $value): array
	{
		if (is_string($value) && trim($value) !== '') {
			$decoded = json_decode($value, true);
			return is_array($decoded) ? $decoded : [];
		}
		return is_array($value) ? $value : [];
	}

	private static function state(mixed $value): string
	{
		$state = strtolower(trim((string)($value ?? '')));
		return isset(self::STATE_RANK[$state]) ? $state : 'unknown';
	}

	private static function nullableString(mixed $value): ?string
	{
		if (!is_string($value) && !is_numeric($value)) {
			return null;
		}
		$value = trim((string)$value);
		return $value === '' ? null : $value;
	}
}
