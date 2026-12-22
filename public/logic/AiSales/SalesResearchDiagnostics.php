<?php

namespace App\AiSales;

/**
 * Structured, secret-free research diagnostics.
 *
 * The Python agent may attach a `diagnostics` object to a
 * research response (or to an HTTP error body) explaining, in
 * structured form, what it checked and why it reached its
 * outcome: reason codes/messages, counters such as sources
 * checked or pages fetched, per-stage notes, and similar.
 * That payload is untrusted external data, so it is bounded
 * and sanitized here before it is persisted in PostgreSQL
 * (sales_research_jobs.diagnostics and
 * sales_companies.research_evidence) or shown in the UI:
 *
 * - only JSON-like values survive (string/number/bool/null,
 *   lists and maps), with depth, entry-count and string-length
 *   caps;
 * - keys must look like identifiers and secret-looking keys
 *   (token, password, secret, authorization, api key, cookie,
 *   credential, ...) are dropped with their values;
 * - strings pass through the shared error sanitizer, which
 *   redacts bearer tokens and `key=value` secrets;
 * - `retryable`/`failure_class`/`failure_code`, when
 *   present, are the agent's explicit transient-vs-genuine/
 *   permanent classification of an INSUFFICIENT_EVIDENCE
 *   outcome and are preserved verbatim; `retryable` must be
 *   a boolean (non-boolean values are dropped, never
 *   coerced) and unknown failure classes/codes are dropped;
 * - a normalized `reasons` list of {code, message} is always
 *   derived when the payload carries reason information (a
 *   `reasons` list, or top-level `reason` / `reason_code` /
 *   `code` / `message` fields), filling a human-readable
 *   message for known codes so the UI never has to show a
 *   bare machine code.
 *
 * The same normalizer is used on the way in (agent client),
 * on the way out (job public view) and when merging failure
 * diagnostics, so a value read back from the database is
 * re-sanitized before it reaches the browser.
 */
final class SalesResearchDiagnostics
{
	private const MAX_DEPTH = 4;
	private const MAX_ENTRIES = 50;
	private const MAX_STRING_LENGTH = 500;
	private const MAX_REASONS = 20;

	/** Human-readable messages for known reason codes. */
	private const REASON_MESSAGES = [
		'insufficient_evidence' =>
			'Not enough verified evidence was found to ' .
			'confirm this company\'s identity.',
		'no_official_website' =>
			'No official company website could be confirmed.',
		'official_website_unreachable' =>
			'The official company website could not be reached.',
		'identity_not_corroborated' =>
			'The company identity could not be corroborated ' .
			'by independent sources.',
		'conflicting_identity' =>
			'Sources disagree about this company\'s identity.',
		'research_timeout' =>
			'The research took too long and timed out. ' .
			'It will be retried automatically.',
		'provider_unavailable' =>
			'The research provider was unavailable. ' .
			'It will be retried automatically.',
		'provider_error' =>
			'The research provider returned an error.',
		'invalid_provider_response' =>
			'The research provider returned an unreadable ' .
			'response.',
		'company_busy' =>
			'Another research or downstream stage is ' .
			'already running for this company.',
		'worker_interrupted' =>
			'The research worker was interrupted before ' .
			'finishing. The job was recovered for retry.',
		'company_not_found' =>
			'The company no longer exists.',
		'invalid_company' =>
			'The company data is not valid for research.',
		'total_timeout' =>
			'The research ran out of its time budget ' .
			'before enough evidence was verified.',
		'evidence_timeout' =>
			'Evidence retrieval ran out of its time budget.',
		'no_evidence' =>
			'No usable evidence was retrieved for this ' .
			'company.',
		'no_accepted_evidence' =>
			'Retrieved evidence did not pass verification ' .
			'for this company.',
		'official_website_not_found' =>
			'No official company website could be confirmed.',
		'transient_research_failure' =>
			'Company research was interrupted by a ' .
			'temporary problem. It will be retried ' .
			'automatically.',
		'transient_research_failed' =>
			'Company research was interrupted by a ' .
			'temporary problem and could not be ' .
			'completed. Please retry.',
		'official_retrieval_timeout' =>
			'Retrieving the official company website ' .
			'timed out.',
		'official_retrieval_failed' =>
			'The official company website could not be ' .
			'retrieved.',
		'external_search_timeout' =>
			'Searching for corroborating sources timed out.',
		'external_search_failed' =>
			'Searching for corroborating sources failed.',
		'evidence_budget_exhausted' =>
			'Evidence retrieval ran out of its time budget.',
		'total_budget_exhausted' =>
			'The research ran out of its time budget ' .
			'before enough evidence was verified.',
		'connection_failed' =>
			'A source could not be reached.',
		'dns_resolution_failed' =>
			'A source address could not be resolved.',
		'dns_timeout' =>
			'Resolving a source address timed out.',
		'request_timeout' =>
			'Retrieving a source timed out.',
	];

	/**
	 * Diagnostic codes that, on their own, mean the run ran
	 * out of time rather than reaching a genuine verdict.
	 * Used only when the agent sent no explicit boolean
	 * `retryable` classification (older agents).
	 */
	private const CORE_TIMEOUT_CODES = [
		'research_timeout',
		'total_timeout',
		'evidence_timeout',
		'evidence_budget_exhausted',
		'total_budget_exhausted',
	];

	/**
	 * Transient retrieval/search codes. Without an explicit
	 * `retryable`, these only activate a retry when no
	 * evidence was accepted at all, so a genuine verdict
	 * reached from other sources is never retried merely
	 * because one optional source failed.
	 */
	private const TRANSIENT_SOURCE_CODES = [
		'official_retrieval_timeout',
		'official_retrieval_failed',
		'official_website_unreachable',
		'external_search_timeout',
		'external_search_failed',
		'connection_failed',
		'dns_resolution_failed',
		'dns_timeout',
		'request_timeout',
		'provider_unavailable',
		'ai_provider_failed',
	];

	/**
	 * Normalize an untrusted diagnostics payload.
	 *
	 * Returns null when there is nothing usable to keep, so
	 * legacy responses without diagnostics stay byte-identical
	 * in shape. $fallbackReason is a {code, message} pair (or
	 * a plain code string) used to seed `reasons` when the
	 * payload itself carries no reason information, e.g. the
	 * insufficient-evidence outcome or a worker-side failure.
	 */
	public static function normalize(
		$value,
		$fallbackReason = null
	): ?array {
		$diagnostics = [];

		if (is_array($value)) {
			$clean = self::sanitizeValue($value, 0);
			if (is_array($clean)) {
				$diagnostics = $clean;
			}
		} elseif (is_string($value) && trim($value) !== '') {
			$diagnostics = [
				'reasons' => [
					[
						'code' => null,
						'message' => self::sanitizeString($value),
					],
				],
			];
		}

		$reasons = self::extractReasons($diagnostics);

		if ($fallbackReason !== null) {
			// The agent reports per-stage diagnostic
			// events ({stage, status, code, ...}); when
			// explaining an insufficient outcome, surface
			// the failed/timeout/rejected events as
			// understandable reasons next to the outcome
			// reason itself.
			foreach (
				self::extractEventReasons($diagnostics)
				as $eventReason
			) {
				$duplicate = false;
				foreach ($reasons as $reason) {
					if (
						$reason['code'] ===
							$eventReason['code']
					) {
						$duplicate = true;
						break;
					}
				}
				if (!$duplicate) {
					$reasons[] = $eventReason;
				}
			}
		}

		if ($fallbackReason !== null) {
			$fallbackReasons = self::extractReasons([
				'reasons' => [$fallbackReason],
			]);
			foreach ($fallbackReasons as $fallback) {
				$present = false;
				foreach ($reasons as $reason) {
					if (
						$reason['code'] !== null &&
						$reason['code'] ===
							$fallback['code']
					) {
						$present = true;
						break;
					}
				}
				if (!$present) {
					array_unshift($reasons, $fallback);
				}
			}
			$reasons = array_slice(
				$reasons,
				0,
				self::MAX_REASONS
			);
		}

		if ($reasons !== []) {
			$diagnostics['reasons'] = $reasons;
		} else {
			unset($diagnostics['reasons']);
		}

		// Top-level reason carriers are folded into the
		// normalized reasons list; keeping both would let
		// them disagree in the UI.
		unset(
			$diagnostics['reason'],
			$diagnostics['reason_code']
		);

		// The retry classification is a control field, not
		// display text: only a real boolean survives, so a
		// string like "false" can never be read as truthy.
		if (
			array_key_exists('retryable', $diagnostics) &&
			!is_bool($diagnostics['retryable'])
		) {
			unset($diagnostics['retryable']);
		}
		if (
			array_key_exists('failure_class', $diagnostics) &&
			!in_array(
				$diagnostics['failure_class'],
				[
					'genuine_insufficient_evidence',
					'permanent',
					'transient',
				],
				true
			)
		) {
			unset($diagnostics['failure_class']);
		}
		foreach (['failure_code', 'code'] as $codeKey) {
			if (
				array_key_exists($codeKey, $diagnostics) &&
				!(
					is_string($diagnostics[$codeKey]) &&
					preg_match(
						'/^[a-z][a-z0-9_]{1,63}$/',
						$diagnostics[$codeKey]
					) === 1
				)
			) {
				unset($diagnostics[$codeKey]);
			}
		}

		return $diagnostics === [] ? null : $diagnostics;
	}

	/**
	 * Whether an INSUFFICIENT_EVIDENCE outcome is a
	 * transient failure the async job should retry, rather
	 * than a genuine/permanent verdict.
	 *
	 * Contract with the Python agent: diagnostics carries
	 * `retryable` (boolean), `failure_class`
	 * (genuine_insufficient_evidence|permanent|transient)
	 * and `failure_code` on every research response and on
	 * HTTP error diagnostics (mirrored at the response top
	 * level). retryable/failure_class=transient means a
	 * transient cause (timeout, budget exhaustion,
	 * unreachable official site, search/provider failure)
	 * prevented a genuine verdict; false/genuine/permanent
	 * means the evidence was actually evaluated and found
	 * insufficient (no/weak/conflicting evidence, robots/
	 * SSRF/content rejections, analysis rejected) or a
	 * deterministic blocker applies, and must not be
	 * retried. The explicit classification is authoritative
	 * in both directions. Under async_research the agent
	 * may deliver a transient failure as a retryable HTTP
	 * error carrying these diagnostics instead of a 200
	 * insufficient outcome; both paths retry the job with
	 * diagnostics preserved.
	 *
	 * Older agents send no field; then only unambiguous
	 * timeout/budget codes activate a retry, plus transient
	 * source failures when zero evidence was accepted.
	 * Anything else is treated as genuine: no retry.
	 */
	public static function isRetryable(
		?array $diagnostics
	): bool {
		if ($diagnostics === null) {
			return false;
		}
		$diagnostics = self::normalize($diagnostics);
		if ($diagnostics === null) {
			return false;
		}
		$failureClass =
			$diagnostics['failure_class'] ?? null;
		if ($failureClass === 'transient') {
			return true;
		}
		if (
			$failureClass ===
				'genuine_insufficient_evidence' ||
			$failureClass === 'permanent'
		) {
			return false;
		}
		if (is_bool($diagnostics['retryable'] ?? null)) {
			return $diagnostics['retryable'];
		}

		$codes = self::diagnosticCodes($diagnostics);
		if (
			array_intersect(
				$codes,
				self::CORE_TIMEOUT_CODES
			) !== []
		) {
			return true;
		}

		$accepted =
			$diagnostics['accepted_evidence_count'] ?? null;
		if (
			(is_int($accepted) || is_float($accepted)) &&
			(int)$accepted === 0 &&
			array_intersect(
				$codes,
				self::TRANSIENT_SOURCE_CODES
			) !== []
		) {
			return true;
		}
		if (
			(is_int($accepted) || is_float($accepted)) &&
			(int)$accepted === 0
		) {
			foreach ($codes as $code) {
				if (
					preg_match(
						'/^(?:robots_)?http_(408|429|5[0-9][0-9])$/',
						$code
					) === 1
				) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Every controlled code carried by normalized
	 * diagnostics: reasons, diagnostic events and stage
	 * summaries.
	 *
	 * @return array<int, string>
	 */
	private static function diagnosticCodes(
		array $diagnostics
	): array {
		$codes = [];
		$collect = static function ($code) use (&$codes): void {
			if (
				is_string($code) &&
				preg_match(
					'/^[a-z][a-z0-9_]{1,63}$/',
					strtolower(trim($code))
				) === 1
			) {
				$codes[] = strtolower(trim($code));
			}
		};

		foreach (
			$diagnostics['reasons'] ?? [] as $reason
		) {
			if (is_array($reason)) {
				$collect($reason['code'] ?? null);
			}
		}
		foreach (
			$diagnostics['events'] ?? [] as $event
		) {
			if (!is_array($event)) {
				continue;
			}
			$status = strtolower(
				(string)($event['status'] ?? '')
			);
			if (
				in_array(
					$status,
					['failed', 'timeout', 'rejected'],
					true
				)
			) {
				$collect($event['code'] ?? null);
			}
		}
		foreach (
			$diagnostics['stages'] ?? [] as $stage
		) {
			if (
				!is_array($stage) ||
				!is_array($stage['codes'] ?? null)
			) {
				continue;
			}
			foreach ($stage['codes'] as $code) {
				$collect($code);
			}
		}

		return array_values(array_unique($codes));
	}

	/**
	 * Merge worker-side diagnostics over agent diagnostics:
	 * agent fields are preserved, worker fields win on key
	 * collision, and reasons from both are kept (worker
	 * reasons first, duplicates removed).
	 */
	public static function merge(
		?array $agentDiagnostics,
		?array $workerDiagnostics
	): ?array {
		if ($agentDiagnostics === null) {
			return self::normalize($workerDiagnostics);
		}
		if ($workerDiagnostics === null) {
			return self::normalize($agentDiagnostics);
		}

		$merged = array_merge(
			$agentDiagnostics,
			$workerDiagnostics
		);

		$reasons = [];
		$seen = [];
		foreach (
			array_merge(
				self::extractReasons($workerDiagnostics),
				self::extractReasons($agentDiagnostics)
			) as $reason
		) {
			$key = ($reason['code'] ?? '') . "\x1f" .
				$reason['message'];
			if (isset($seen[$key])) {
				continue;
			}
			$seen[$key] = true;
			$reasons[] = $reason;
			if (count($reasons) >= self::MAX_REASONS) {
				break;
			}
		}
		if ($reasons !== []) {
			$merged['reasons'] = $reasons;
		}

		return self::normalize($merged);
	}

	/** Build diagnostics carrying a single known reason. */
	public static function forReason(
		string $code,
		?string $message = null,
		array $extra = []
	): array {
		$diagnostics = $extra;
		$diagnostics['reasons'] = [
			[
				'code' => $code,
				'message' => $message,
			],
		];

		return self::normalize($diagnostics) ?? [
			'reasons' => [
				[
					'code' => $code,
					'message' => self::reasonMessage($code),
				],
			],
		];
	}

	public static function reasonMessage(string $code): string
	{
		return self::REASON_MESSAGES[$code] ??
			'Company research could not be completed (' .
			str_replace('_', ' ', $code) . ').';
	}

	/**
	 * Extract the normalized {code, message} reasons list
	 * from a (possibly unsanitized) diagnostics array.
	 *
	 * @return array<int, array{code: ?string, message: string}>
	 */
	private static function extractReasons(array $diagnostics): array
	{
		$candidates = [];

		if (
			isset($diagnostics['reasons']) &&
			is_array($diagnostics['reasons'])
		) {
			$candidates = $diagnostics['reasons'];
		}

		foreach (
			['reason', 'reason_code', 'code', 'message'] as $key
		) {
			if (
				isset($diagnostics[$key]) &&
				is_string($diagnostics[$key]) &&
				trim($diagnostics[$key]) !== ''
			) {
				// A top-level code/message pair describes
				// one reason; a lone reason string is its
				// own message.
				$candidates[] = [
					'code' => $diagnostics['reason_code'] ??
						$diagnostics['code'] ??
						null,
					'message' => $diagnostics['message'] ??
						$diagnostics['reason'] ??
						null,
				];
				break;
			}
		}

		$reasons = [];
		$seen = [];

		foreach ($candidates as $candidate) {
			$code = null;
			$message = null;

			if (is_string($candidate)) {
				$candidate = trim($candidate);
				if ($candidate === '') {
					continue;
				}
				// A bare snake_case string is a code; any
				// other string is a human message.
				if (
					preg_match(
						'/^[a-z][a-z0-9_]{1,63}$/',
						$candidate
					) === 1
				) {
					$code = $candidate;
				} else {
					$message = $candidate;
				}
			} elseif (is_array($candidate)) {
				foreach (
					['code', 'reason_code', 'type'] as $key
				) {
					if (
						isset($candidate[$key]) &&
						is_string($candidate[$key]) &&
						preg_match(
							'/^[A-Za-z][A-Za-z0-9_.-]{0,63}$/',
							trim($candidate[$key])
						) === 1
					) {
						$code = strtolower(
							trim($candidate[$key])
						);
						break;
					}
				}
				foreach (
					['message', 'reason', 'detail', 'text']
					as $key
				) {
					if (
						isset($candidate[$key]) &&
						is_string($candidate[$key]) &&
						trim($candidate[$key]) !== ''
					) {
						$message = trim($candidate[$key]);
						break;
					}
				}
			} else {
				continue;
			}

			if ($message === null && $code !== null) {
				$message = self::reasonMessage($code);
			}
			if ($message === null || $message === '') {
				continue;
			}

			$message = self::sanitizeString($message);
			$key = ($code ?? '') . "\x1f" . $message;
			if (isset($seen[$key])) {
				continue;
			}
			$seen[$key] = true;
			$reasons[] = [
				'code' => $code,
				'message' => $message,
			];

			if (count($reasons) >= self::MAX_REASONS) {
				break;
			}
		}

		return $reasons;
	}

	/**
	 * Reasons from agent diagnostic events with a
	 * failed/timeout/rejected status. Unknown codes are
	 * humanized with their stage so the UI never shows a
	 * bare machine code.
	 *
	 * @return array<int, array{code: ?string, message: string}>
	 */
	private static function extractEventReasons(
		array $diagnostics
	): array {
		$events = $diagnostics['events'] ?? null;
		if (!is_array($events)) {
			return [];
		}
		$reasons = [];
		$seen = [];
		foreach ($events as $event) {
			if (!is_array($event)) {
				continue;
			}
			$status = strtolower(
				(string)($event['status'] ?? '')
			);
			$code = strtolower(
				trim((string)($event['code'] ?? ''))
			);
			if (
				!in_array(
					$status,
					['failed', 'timeout', 'rejected'],
					true
				) ||
				$code === '' ||
				$code === 'ok' ||
				preg_match(
					'/^[a-z][a-z0-9_]{1,63}$/',
					$code
				) !== 1 ||
				isset($seen[$code])
			) {
				continue;
			}
			$seen[$code] = true;
			$stage = strtolower(
				trim((string)($event['stage'] ?? ''))
			);
			$message = self::REASON_MESSAGES[$code] ??
				ucfirst(str_replace('_', ' ', $code)) .
				($stage !== ''
					? ' (' . str_replace(
						'_',
						' ',
						$stage
					) . ' stage).'
					: '.');
			$reasons[] = [
				'code' => $code,
				'message' => self::sanitizeString($message),
			];
			if (count($reasons) >= self::MAX_REASONS) {
				break;
			}
		}
		return $reasons;
	}

	private static function sanitizeValue($value, int $depth)
	{
		if ($value === null || is_bool($value)) {
			return $value;
		}
		if (is_int($value)) {
			return $value;
		}
		if (is_float($value)) {
			return is_finite($value) ? $value : null;
		}
		if (is_string($value)) {
			return self::sanitizeString($value);
		}
		if (!is_array($value) || $depth >= self::MAX_DEPTH) {
			return null;
		}

		$isList = $value === [] ||
			array_keys($value) ===
				range(0, count($value) - 1);

		$clean = [];
		foreach ($value as $key => $item) {
			if (count($clean) >= self::MAX_ENTRIES) {
				break;
			}
			if (!$isList) {
				if (
					!is_string($key) ||
					preg_match(
						'/^[A-Za-z][A-Za-z0-9_.-]{0,63}$/',
						$key
					) !== 1 ||
					self::isSecretKey($key)
				) {
					continue;
				}
			}
			$sanitized = self::sanitizeValue(
				$item,
				$depth + 1
			);
			if ($sanitized === null && $item !== null) {
				continue;
			}
			if ($isList) {
				$clean[] = $sanitized;
			} else {
				$clean[$key] = $sanitized;
			}
		}

		return $clean;
	}

	private static function isSecretKey(string $key): bool
	{
		return preg_match(
			'/(token|password|passwd|secret|authorization|' .
			'api[_-]?key|cookie|credential|private[_-]?key|' .
			'session)/i',
			$key
		) === 1;
	}

	private static function sanitizeString(string $value): string
	{
		$clean = SalesAiDraftJobRepository::sanitizeError(
			$value
		);

		return mb_substr(
			$clean,
			0,
			self::MAX_STRING_LENGTH
		);
	}
}
