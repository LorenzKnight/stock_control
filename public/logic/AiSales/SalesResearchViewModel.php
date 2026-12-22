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

	public static function fromCompany(array $company): array
	{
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
			$latestAttempt = self::dedupeLatestAttempt(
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
		$score = $company['qualification_score'] ?? null;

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
				'stale' => $staleness['stale'],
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
	 * Claims grouped by state, de-duplicated across states by
	 * field + normalized text (strongest state wins, so a
	 * verified fact is never also listed as inferred).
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
			$field = self::nullableString($claim['field'] ?? null)
				?? 'general';
			$key = $field . '|'
				. SalesResearchIdentity::dedupeKey($text);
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
			if (!isset($byKey[$key])
				|| self::STATE_RANK[$state]
					> self::STATE_RANK[$byKey[$key]['status']]) {
				if (isset($byKey[$key])) {
					$shaped['source_ids'] = array_values(array_unique(
						array_merge(
							$byKey[$key]['source_ids'],
							$sourceIds
						)
					));
				}
				$byKey[$key] = $shaped;
			} else {
				$byKey[$key]['source_ids'] = array_values(
					array_unique(array_merge(
						$byKey[$key]['source_ids'],
						$sourceIds
					))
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
	 * Fold display-redundant claims into the identity field
	 * they repeat.  Distinct facts are preserved; only the
	 * presentation list shrinks, source ids merge into the
	 * field so claim-to-source relationships survive.
	 */
	private static function dedupePresentationClaims(
		array $fields,
		array $claims
	): array {
		$fieldIndexByKey = [];
		foreach ($fields as $index => $field) {
			if (($field['value'] ?? null) !== null) {
				$fieldIndexByKey[SalesResearchIdentity::dedupeKey(
					(string)$field['value']
				)] = $index;
			}
		}
		foreach (['verified', 'inferred', 'unknown'] as $status) {
			$kept = [];
			foreach ($claims[$status] ?? [] as $claim) {
				if ($claim['text'] === self::REMOVED_CLAIMS_NOTICE) {
					continue;
				}
				$textKey = SalesResearchIdentity::dedupeKey(
					$claim['text']
				);
				// "Verified city: Santo Domingo" repeats the
				// city field value after its label.
				$bareKey = preg_replace(
					'/^verified [a-z ]+ /',
					'',
					$textKey
				);
				$match = $fieldIndexByKey[$textKey]
					?? $fieldIndexByKey[$bareKey]
					?? null;
				if ($match !== null && $status !== 'unknown') {
					$fields[$match]['source_ids'] = array_values(
						array_unique(array_merge(
							$fields[$match]['source_ids'],
							$claim['source_ids']
						))
					);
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
	 * shown in the retained research above it; only what the
	 * attempt adds (or still cannot confirm) is listed.
	 */
	private static function dedupeLatestAttempt(
		array $latestAttempt,
		array $fields,
		array $claims
	): array {
		$shown = [];
		foreach ($fields as $field) {
			if (($field['value'] ?? null) !== null) {
				$shown[SalesResearchIdentity::dedupeKey(
					(string)$field['value']
				)] = true;
			}
		}
		foreach ($claims as $group) {
			foreach ($group as $claim) {
				$shown[SalesResearchIdentity::dedupeKey(
					$claim['text']
				)] = true;
			}
		}
		foreach (['verified', 'inferred', 'unknown'] as $status) {
			$latestAttempt['claims'][$status] = array_values(
				array_filter(
					$latestAttempt['claims'][$status] ?? [],
					static function ($claim) use ($shown) {
						if ($claim['text']
							=== self::REMOVED_CLAIMS_NOTICE) {
							return false;
						}
						$key = SalesResearchIdentity::dedupeKey(
							$claim['text']
						);
						$bare = preg_replace(
							'/^verified [a-z ]+ /',
							'',
							$key
						);
						if (isset($shown[$key])
							|| isset($shown[$bare])) {
							return false;
						}
						// Trading-name alias of the shown
						// verified name (Onelux vs Oneluxcar)
						// adds no new fact.
						foreach (array_keys($shown) as $shownKey) {
							if ($bare !== ''
								&& (str_starts_with($shownKey, $bare)
									|| str_starts_with($bare, $shownKey))
								&& min(strlen($bare), strlen($shownKey)) >= 4) {
								return false;
							}
						}
						return true;
					}
				)
			);
		}
		$latestAttempt['unknowns'] = array_values(array_filter(
			$latestAttempt['unknowns'] ?? [],
			static function ($unknown) use ($shown) {
				$text = is_array($unknown)
					? (string)($unknown['text'] ?? '')
					: (string)$unknown;
				return $text !== self::REMOVED_CLAIMS_NOTICE
					&& !isset($shown[
						SalesResearchIdentity::dedupeKey($text)
					]);
			}
		));
		return $latestAttempt;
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
		foreach (array_values($evidence) as $index => $entry) {
			if (!is_array($entry)) {
				continue;
			}
			$url = self::nullableString(
				$entry['url'] ?? $entry['source_url'] ?? null
			);
			if ($url !== null) {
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
