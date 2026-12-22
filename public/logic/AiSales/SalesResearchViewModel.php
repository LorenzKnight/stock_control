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
			array $meta = []
		) use (&$sources, &$sourceIds): ?string {
			if ($url === null || trim($url) === '') {
				return null;
			}
			$key = SalesResearchIdentity::sourceUrlKey($url);
			if (isset($sourceIds[$key])) {
				$id = $sourceIds[$key];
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
				'corroborated' => $meta['corroborated'] ?? null
			];
			return $id;
		};

		// Evidence entries seed the registry with metadata;
		// claim/field URLs then resolve to the same ids.
		foreach (self::evidenceEntries($reconciled) as $entry) {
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
				]
			);
		}
		foreach (self::plainSources($company) as $url) {
			$registerSource($url);
		}

		$fields = self::shapeFields(
			$reconciled['identity_fields'] ?? [],
			'last_successful',
			$registerSource
		);
		$claims = self::shapeClaims(
			$reconciled['claims'] ?? [],
			'last_successful',
			$registerSource
		);

		$attempt = is_array($reconciled['latest_attempt'] ?? null)
			? $reconciled['latest_attempt']
			: null;
		$latestAttempt = self::shapeLatestAttempt(
			$attempt,
			$company,
			$registerSource
		);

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
			'last_successful_research' => [
				'researched_at' => self::nullableString(
					$company['researched_at'] ?? null
				),
				'fields' => self::fieldsByName($fields),
				'claims' => $claims,
				'unknowns' => array_values(
					$reconciled['unknowns'] ?? []
				)
			],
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
			'diagnostics' => self::shapeDiagnostics(
				$reconciled,
				$attempt
			)
		];
	}

	private static function shapeFields(
		array $identityFields,
		string $attempt,
		callable $registerSource
	): array {
		$fields = [];
		foreach ($identityFields as $entry) {
			if (!is_array($entry) || empty($entry['field'])) {
				continue;
			}
			$sourceIds = [];
			foreach ((array)($entry['source_urls'] ?? []) as $url) {
				$id = $registerSource(
					is_string($url) ? $url : null
				);
				if ($id !== null && !in_array($id, $sourceIds, true)) {
					$sourceIds[] = $id;
				}
			}
			$fields[] = [
				'field' => (string)$entry['field'],
				'value' => self::nullableString(
					$entry['value'] ?? null
				),
				'state' => self::state($entry['state'] ?? null),
				'strength' => self::nullableString(
					$entry['strength'] ?? null
				) ?? 'unknown',
				'source_ids' => $sourceIds,
				'attempt' => $attempt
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
		callable $registerSource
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
			$sourceIds = [];
			foreach ((array)($claim['source_urls'] ?? []) as $url) {
				$id = $registerSource(
					is_string($url) ? $url : null
				);
				if ($id !== null && !in_array($id, $sourceIds, true)) {
					$sourceIds[] = $id;
				}
			}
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

	private static function shapeLatestAttempt(
		?array $attempt,
		array $company,
		callable $registerSource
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
				$registerSource
			),
			'claims' => self::shapeClaims(
				$attempt['claims'] ?? [],
				'latest_attempt',
				$registerSource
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
		$collect = static function ($bag) use (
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
					$collect($reason);
				}
			}
			foreach (['gate_code', 'failure_code', 'code'] as $name) {
				$code = self::nullableString($bag[$name] ?? null);
				if ($code === null || isset($seen[$code])) {
					continue;
				}
				$seen[$code] = true;
				$diagnostics[] = [
					'code' => $code,
					'message_key' => 'diag_' . $code
				];
			}
		};
		$collect($attempt['diagnostics'] ?? null);
		$collect($reconciled['diagnostics'] ?? null);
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
		$entries = [];
		foreach ([
			$reconciled['evidence'] ?? [],
			$reconciled['latest_attempt']['evidence'] ?? []
		] as $list) {
			if (is_array($list)) {
				foreach ($list as $entry) {
					if (is_array($entry)) {
						$entries[] = $entry;
					}
				}
			}
		}
		return $entries;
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
