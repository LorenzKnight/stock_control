<?php

namespace App\AiSales;

/**
 * Explicit, deterministic, evidence-based qualification.
 *
 * Replaces the old endpoint behaviour (research must be
 * COMPLETED, external AI score, then automatic contact
 * search / lead / outreach) for the explicit qualify
 * action:
 *
 * - Scoring is the pure PHP SalesQualificationScorer; no
 *   external AI call is made here.
 * - Research does not need to be COMPLETED: a company
 *   with identity/activity evidence can receive a
 *   preliminary qualification, and the scorer's
 *   INSUFFICIENT_EVIDENCE outcome is a distinct, valid
 *   result (qualification_status 'INSUFFICIENT', the
 *   21-char outcome name does not fit VARCHAR(20)).
 * - Qualification only: this service never triggers
 *   contact search, lead creation, conversations,
 *   outreach or email.
 * - Every attempt appends a sales_qualification_history
 *   row in the same transaction as the company update,
 *   and the previous qualification (including legacy
 *   pre-evidence-v1 scores) is archived into history
 *   before it is replaced, de-duplicated by company,
 *   qualified_at, score and model version.
 *   An insufficient-evidence attempt keeps the historical
 *   score/level/reason/qualified_at/dimension columns and
 *   the snapshot that produced them; only
 *   qualification_status and updated_at change, and
 *   qualification_breakdown stores the historical and
 *   latest-attempt breakdowns separately, so a previous
 *   score is never
 *   erased by a weaker later attempt.
 * - Concurrency: persistence runs in one short
 *   transaction holding a per-company advisory xact lock
 *   (namespace 6957; 6955/6956 are conversations/drafts)
 *   and re-verifies, under SELECT ... FOR UPDATE, that
 *   the input fingerprint and the base qualification
 *   token still match what was scored. If a concurrent
 *   research/contact/qualification write landed in
 *   between, the attempt rolls back and reloads/rescores
 *   once; a second mismatch is a conflict error instead
 *   of an older result overwriting a newer one. The
 *   final UPDATE is additionally conditional on the base
 *   qualified_at.
 *
 * Persistence uses the existing pg_* connection helper
 * (global $sql / get_pg_connection()), the same way the
 * job repositories do: a multi-statement
 * transaction with advisory lock cannot go through the
 * select_from/update_table helpers. The optional
 * $executor callable (SQL + params => list of assoc
 * rows) exists for unit tests; production uses pg_*.
 *
 * The service owns its transaction: callers must not
 * invoke qualify() inside an ambient transaction.
 */
class SalesQualificationService
{
	public const ADVISORY_LOCK_NAMESPACE = 6957;
	public const STATUS_INSUFFICIENT = 'INSUFFICIENT';
	public const OUTCOME_INSUFFICIENT = 'INSUFFICIENT_EVIDENCE';

	private const MAX_ATTEMPTS = 2;

	private SalesCompanyRepository $companyRepository;
	private SalesContactRepository $contactRepository;

	/** @var mixed pg connection, resolved lazily */
	private $connection;

	/**
	 * Injected query executor (test seam). Its return
	 * is mixed on purpose: exec() validates it at
	 * runtime instead of trusting the callable.
	 *
	 * @var null|callable(string, array): mixed
	 */
	private $executor;

	/** @var callable(array, array): array */
	private $scorer;

	/** @var callable(): string */
	private $clock;

	/**
	 * @param mixed $connection pg connection or null
	 * @param null|callable(string, array): mixed $executor
	 * @param null|callable(array, array): array $scorer
	 * @param null|callable(): string $clock
	 */
	public function __construct(
		SalesCompanyRepository $companyRepository,
		SalesContactRepository $contactRepository,
		$connection = null,
		?callable $executor = null,
		?callable $scorer = null,
		?callable $clock = null
	) {
		$this->companyRepository = $companyRepository;
		$this->contactRepository = $contactRepository;
		$this->connection = $connection;
		$this->executor = $executor;
		$this->scorer = $scorer
			?? static fn (array $company, array $contacts): array =>
				SalesQualificationScorer::score($company, $contacts);
		$this->clock = $clock
			?? static fn (): string => date('Y-m-d H:i:s');
	}

	/**
	 * Qualify one company explicitly. Returns the
	 * qualification payload (legacy score/level/reason
	 * plus the three dimensions and breakdown).
	 *
	 * @throws \InvalidArgumentException invalid ids
	 * @throws \RuntimeException company not found,
	 *         scorer contract violation, or a concurrent
	 *         change that survived one reload/retry
	 */
	public function qualify(int $salesCompanyId, int $userId): array
	{
		if ($salesCompanyId <= 0) {
			throw new \InvalidArgumentException(
				'Invalid sales company ID.'
			);
		}
		if ($userId <= 0) {
			throw new \InvalidArgumentException(
				'Invalid user ID.'
			);
		}

		for ($attempt = 1; $attempt <= self::MAX_ATTEMPTS; $attempt++) {
			$company = $this->companyRepository->findById(
				$salesCompanyId
			);
			if ($company === null) {
				throw new \RuntimeException(
					'Sales company not found.'
				);
			}

			$contacts = $this->loadContacts($salesCompanyId);
			$snapshot = self::snapshotFor($company, $contacts);

			$qualifiedAt = ($this->clock)();
			// Pin the scorer's freshness reference to the
			// qualification time so the result is a pure
			// function of the snapshot inputs.
			$scoringCompany = $company;
			$scoringCompany['scored_at'] = $qualifiedAt;
			$result = $this->validateScorerResult(
				($this->scorer)($scoringCompany, $contacts)
			);
			$snapshot['model_version'] = $result['model_version'];

			$insufficient =
				$result['outcome'] === self::OUTCOME_INSUFFICIENT;
			// Preliminary either because research is not
			// completed or because the scorer's evidence
			// coverage is too limited for a definitive
			// verdict (sparse low evidence never becomes a
			// definitive LOW; it is insufficient instead).
			$preliminary =
				strtoupper((string)($company['research_status'] ?? ''))
				!== 'COMPLETED'
				|| !empty($result['preliminary']);
			$historicalScore = isset($company['qualification_score'])
				&& $company['qualification_score'] !== ''
				? (int)$company['qualification_score']
				: null;
			$preserved = $insufficient && $historicalScore !== null;

			$breakdown = [
				'model_version' => $result['model_version'],
				'outcome' => $result['outcome'],
				'reason_code' => $result['reason_code'],
				'preliminary' => $preliminary,
				'research_status' =>
					$company['research_status'] ?? null,
				'dimensions' => [
					'business_fit' => $result['business_fit'],
					'evidence_confidence' =>
						$result['evidence_confidence'],
					'contact_readiness' =>
						$result['contact_readiness'],
				],
				'level' => $result['level'],
				'raw_business_fit' => $result['raw_business_fit'],
				'contributions' => $result['contributions'],
				'flags' => $result['flags'],
				'caps' => $result['caps'],
				'evidence_sufficiency' =>
					$result['evidence_sufficiency'] ?? null,
				'preserved_historical' => $preserved,
				'attempted_at' => $qualifiedAt,
			];
			$reason = $this->buildReason(
				$result,
				$preliminary,
				$preserved
			);
			$breakdown['reason'] = $reason;
			// Stored breakdown keeps the preserved historical
			// score's breakdown separate from the latest
			// insufficient attempt and its breakdown.
			$storedBreakdown = $breakdown;
			if ($preserved) {
				$previous = $company['qualification_breakdown'] ?? null;
				if (is_string($previous)) {
					$previous = json_decode($previous, true);
				}
				$historicalBreakdown = is_array($previous)
					? ($previous['historical'] ?? $previous)
					: null;
				$storedBreakdown = [
					'historical' => $historicalBreakdown,
					'latest_attempt' => $breakdown,
				];
			}
			$historyId = $this->persist(
				$salesCompanyId,
				$userId,
				$company,
				$snapshot,
				$result,
				$breakdown,
				$storedBreakdown,
				$reason,
				$qualifiedAt,
				$insufficient
			);

			if ($historyId === null) {
				// Inputs or the base qualification changed
				// under us; reload and rescore once rather
				// than overwrite the newer state.
				continue;
			}

			return [
				'score' => $preserved
					? $historicalScore
					: $result['business_fit'],
				'level' => $preserved
					? ($company['qualification_level'] ?? null)
					: $result['level'],
				'reason' => $reason,
				'status' => $insufficient
					? self::STATUS_INSUFFICIENT
					: 'COMPLETED',
				'outcome' => $result['outcome'],
				'model_version' => $result['model_version'],
				'business_fit' => $result['business_fit'],
				'evidence_confidence' =>
					$result['evidence_confidence'],
				'contact_readiness' =>
					$result['contact_readiness'],
				'reason_code' => $result['reason_code'],
				'raw_business_fit' => $result['raw_business_fit'],
				'contributions' => $result['contributions'],
				'flags' => $result['flags'],
				'caps' => $result['caps'],
				'evidence_sufficiency' =>
					$result['evidence_sufficiency'] ?? null,
				'breakdown' => $breakdown,
				'snapshot' => $snapshot,
				'preliminary' => $preliminary,
				'preserved_historical' => $preserved,
				'qualified_at' => $preserved
					? ($company['qualified_at'] ?? null)
					: $qualifiedAt,
				'history_id' => $historyId,
			];
		}

		throw new \RuntimeException(
			'Company changed during qualification; please retry.'
		);
	}

	/**
	 * Fingerprint of the exact inputs a qualification is
	 * computed from: research evidence hash, researched_at,
	 * research status, identity fields and contact
	 * ids/markers. The hash covers only those inputs (not
	 * the base qualification token), so isStale() can
	 * compare it against the current inputs later.
	 */
	public static function snapshotFor(
		array $company,
		array $contacts
	): array {
		$identity = [];
		// Every scorer input: identity, description,
		// summary, inventory context, sources and manual
		// verification state (aliases folded to the
		// canonical scorer keys).
		foreach ([
			'company_name',
			'verified_name',
			'name',
			'website',
			'url',
			'domain',
			'country',
			'country_code',
			'city',
			'industry',
			'business_activity',
			'description',
			'language',
			'identity_source',
		] as $field) {
			$value = $company[$field] ?? null;
			$identity[$field] = $value === null
				? null
				: trim((string)$value);
		}
		$identity['summary'] = self::nullableString(
			$company['summary'] ?? $company['research_summary'] ?? null
		);
		$identity['inventory_context'] = self::nullableString(
			$company['inventory_context']
				?? $company['research_inventory_context']
				?? null
		);
		$identity['research_sources'] = self::canonicalValue(
			$company['research_sources'] ?? null
		);
		$identity['manually_verified_fields'] = self::canonicalValue(
			$company['manually_verified_fields'] ?? null
		);

		$markers = [];
		foreach (self::normalizeContacts($contacts) as $contact) {
			$markers[] = self::contactMarker($contact);
		}
		usort(
			$markers,
			static fn (array $a, array $b): int =>
				$a['sales_contact_id'] <=> $b['sales_contact_id']
		);

		$fingerprint = [
			'research_evidence_hash' => self::evidenceHash(
				$company['research_evidence'] ?? null
			),
			'researched_at' => isset($company['researched_at'])
				&& $company['researched_at'] !== ''
				? (string)$company['researched_at']
				: null,
			'research_status' =>
				$company['research_status'] ?? null,
			'identity' => $identity,
			'contacts' => $markers,
		];

		return $fingerprint + [
			'version' => 1,
			'hash' => hash(
				'sha256',
				self::canonicalJson($fingerprint)
			),
			'base_qualification' => [
				'status' =>
					$company['qualification_status'] ?? null,
				'score' => isset($company['qualification_score'])
					&& $company['qualification_score'] !== ''
					? (int)$company['qualification_score']
					: null,
				'qualified_at' =>
					$company['qualified_at'] ?? null,
			],
		];
	}

	/**
	 * Canonical staleness: whether the stored qualification
	 * no longer matches the active model or the current
	 * research/identity/contact inputs, with a stable reason
	 * code. Historical scores without a snapshot (legacy AI
	 * scores) and scores from another model version are
	 * stale, never current. The UI renders this verdict; it
	 * does not reinterpret staleness itself.
	 *
	 * @return array{stale: bool, reason_code: ?string}
	 */
	public static function staleness(
		array $company,
		?array $contacts
	): array {
		if (
			empty($company['qualified_at'])
			|| !isset($company['qualification_score'])
			|| $company['qualification_score'] === ''
		) {
			return ['stale' => false, 'reason_code' => null];
		}
		if (
			!empty($company['qualification_model_version'])
			&& $company['qualification_model_version']
				!== SalesQualificationScorer::MODEL_VERSION
		) {
			return [
				'stale' => true,
				'reason_code' => 'model_version_mismatch',
			];
		}
		$stored = $company['qualification_snapshot'] ?? null;
		if (is_string($stored)) {
			$stored = json_decode($stored, true);
		}
		if (!is_array($stored) || empty($stored['hash'])) {
			return [
				'stale' => true,
				'reason_code' => 'missing_snapshot',
			];
		}
		$storedModel = $stored['model_version'] ?? null;
		if (
			$storedModel !== null
			&& $storedModel !== SalesQualificationScorer::MODEL_VERSION
		) {
			return [
				'stale' => true,
				'reason_code' => 'model_version_mismatch',
			];
		}
		// Contacts null means unknown, not zero: compare
		// every other input and keep stored contact markers.
		$current = self::snapshotFor($company, $contacts ?? []);
		if ($contacts === null) {
			$current['contacts'] = $stored['contacts'] ?? [];
			$fingerprint = $current;
			unset($fingerprint['version'], $fingerprint['hash'], $fingerprint['base_qualification'], $fingerprint['model_version']);
			$current['hash'] = hash('sha256', self::canonicalJson($fingerprint));
		}
		if (hash_equals((string)$stored['hash'], $current['hash'])) {
			return ['stale' => false, 'reason_code' => null];
		}
		$reason = 'inputs_changed';
		if (
			($stored['contacts'] ?? null) !== $current['contacts']
			&& ($stored['identity'] ?? null) === $current['identity']
			&& ($stored['research_evidence_hash'] ?? null)
				=== $current['research_evidence_hash']
		) {
			$reason = 'contacts_changed';
		} elseif (
			($stored['identity'] ?? null) !== $current['identity']
			&& ($stored['research_evidence_hash'] ?? null)
				=== $current['research_evidence_hash']
		) {
			$reason = 'identity_changed';
		} elseif (
			($stored['research_evidence_hash'] ?? null)
				!== $current['research_evidence_hash']
			|| ($stored['researched_at'] ?? null)
				!== $current['researched_at']
			|| ($stored['research_status'] ?? null)
				!== $current['research_status']
		) {
			$reason = 'research_changed';
		}
		return ['stale' => true, 'reason_code' => $reason];
	}

	public static function isStale(
		array $company,
		?array $contacts
	): bool {
		// No stored score: nothing to be stale (callers that
		// need the historical-score verdict use staleness()).
		if (
			empty($company['qualified_at'])
			|| !isset($company['qualification_score'])
			|| $company['qualification_score'] === ''
		) {
			$stored = $company['qualification_snapshot'] ?? null;
			if (is_string($stored)) {
				$stored = json_decode($stored, true);
			}
			return !is_array($stored) || empty($stored['hash']);
		}
		return self::staleness($company, $contacts)['stale'];
	}

	private function loadContacts(int $salesCompanyId): array
	{
		$result = $this->contactRepository->findByCompanyId(
			$salesCompanyId
		);

		return self::normalizeContacts($result);
	}

	/**
	 * Accept either a plain contact list or the
	 * select_from envelope {success, data} that
	 * SalesContactRepository::findByCompanyId() returns.
	 */
	private static function normalizeContacts(array $contacts): array
	{
		if (
			array_key_exists('success', $contacts)
			&& array_key_exists('data', $contacts)
		) {
			if (empty($contacts['success']) || !is_array($contacts['data'])) {
				return [];
			}
			$contacts = $contacts['data'];
		}

		return array_values(array_filter(
			$contacts,
			static fn ($contact): bool => is_array($contact)
		));
	}

	private static function contactMarker(array $contact): array
	{
		$relevant = [];
		foreach ([
			'email',
			'phone',
			'whatsapp',
			'contact_form_url',
			'form_url',
			'contact_type',
			'department',
			'area',
			'job_title',
			'title',
			'role',
			'name',
			'full_name',
			'contact_name',
			'first_name',
			'last_name',
			'verification_status',
			'source_type',
			'source_url',
			'channel_provenance',
		] as $field) {
			$value = $contact[$field] ?? null;
			if ($field === 'channel_provenance' && is_string($value)) {
				$decoded = json_decode($value, true);
				$value = json_last_error() === JSON_ERROR_NONE
					? $decoded
					: trim($value);
			}
			$relevant[$field] = is_string($value)
				? trim($value)
				: $value;
		}
		foreach (['confidence_score', 'relevance_score'] as $field) {
			$value = $contact[$field] ?? null;
			$relevant[$field] = $value === null || $value === ''
				? null
				: (int)$value;
		}

		return [
			'sales_contact_id' =>
				(int)($contact['sales_contact_id'] ?? 0),
			'updated_at' => isset($contact['updated_at'])
				&& $contact['updated_at'] !== ''
				? (string)$contact['updated_at']
				: null,
			'is_primary' => self::toBool(
				$contact['is_primary'] ?? false
			),
			'do_not_contact' => self::toBool(
				$contact['do_not_contact']
					?? $contact['opted_out']
					?? false
			),
			// Hash of the scored fields, so an edit that
			// forgets to bump updated_at still goes stale.
			'fields_hash' => hash(
				'sha256',
				self::canonicalJson($relevant)
			),
		];
	}

	/** JSON-or-value input in canonical comparable form. */
	private static function canonicalValue($value)
	{
		if (is_string($value)) {
			$decoded = json_decode($value, true);
			if (json_last_error() === JSON_ERROR_NONE) {
				return $decoded;
			}
			return trim($value) === '' ? null : trim($value);
		}
		return $value;
	}

	private static function toBool($value): bool
	{
		if (is_bool($value)) {
			return $value;
		}
		if (is_int($value)) {
			return $value !== 0;
		}

		return in_array(
			strtolower(trim((string)$value)),
			['t', 'true', '1', 'yes'],
			true
		);
	}

	private static function evidenceHash($evidence): ?string
	{
		if ($evidence === null || $evidence === '') {
			return null;
		}
		if (is_string($evidence)) {
			$decoded = json_decode($evidence, true);
			$evidence = json_last_error() === JSON_ERROR_NONE
				? $decoded
				: trim($evidence);
		}

		return hash('sha256', self::canonicalJson($evidence));
	}

	private static function canonicalJson($value): string
	{
		$json = json_encode(
			self::canonicalize($value),
			JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
		);

		return $json === false ? 'null' : $json;
	}

	private static function canonicalize($value)
	{
		if (!is_array($value)) {
			return $value;
		}
		$isList = array_is_list($value);
		foreach ($value as $key => $item) {
			$value[$key] = self::canonicalize($item);
		}
		if (!$isList) {
			ksort($value);
		}

		return $value;
	}

	private function validateScorerResult($result): array
	{
		if (!is_array($result)) {
			throw new \RuntimeException(
				'Invalid qualification scorer result.'
			);
		}

		$modelVersion = trim((string)($result['model_version'] ?? ''));
		$outcome = strtoupper(trim((string)($result['outcome'] ?? '')));
		if ($modelVersion === '' || $outcome === '') {
			throw new \RuntimeException(
				'Invalid qualification scorer result.'
			);
		}
		$insufficient = $outcome === self::OUTCOME_INSUFFICIENT;

		$dimensions = [];
		foreach ([
			'business_fit',
			'evidence_confidence',
			'contact_readiness',
		] as $field) {
			$value = $result[$field] ?? null;
			if ($value === null) {
				if (!$insufficient) {
					throw new \RuntimeException(
						'Invalid qualification scorer result.'
					);
				}
				$dimensions[$field] = null;
				continue;
			}
			if (!is_numeric($value) || (int)$value != $value) {
				throw new \RuntimeException(
					'Invalid qualification scorer result.'
				);
			}
			$value = (int)$value;
			if ($value < 0 || $value > 100) {
				throw new \RuntimeException(
					'Invalid qualification scorer result.'
				);
			}
			$dimensions[$field] = $value;
		}

		$level = $result['level'] ?? null;
		$level = $level === null
			? null
			: strtoupper(trim((string)$level));
		if ($level === '') {
			$level = null;
		}
		if (
			($level === null && !$insufficient)
			|| ($level !== null && !in_array(
				$level,
				['LOW', 'MEDIUM', 'HIGH'],
				true
			))
		) {
			throw new \RuntimeException(
				'Invalid qualification scorer result.'
			);
		}

		foreach (['contributions', 'flags', 'caps'] as $field) {
			if (
				isset($result[$field])
				&& !is_array($result[$field])
			) {
				throw new \RuntimeException(
					'Invalid qualification scorer result.'
				);
			}
		}
		// Contribution invariants: a normal contribution
		// never exceeds its maximum (no silent clamping),
		// penalties/caps/adjustments are separate kinds,
		// and per-dimension totals equal the dimension
		// scores. A scorer violating this is rejected
		// before anything is persisted.
		$totals = [];
		foreach ($result['contributions'] ?? [] as $item) {
			if (!is_array($item)) {
				throw new \RuntimeException(
					'Invalid qualification scorer result.'
				);
			}
			$dimension = (string)($item['dimension'] ?? '');
			$points = $item['points'] ?? null;
			$max = $item['max_points'] ?? null;
			if (
				$dimension === ''
				|| !is_numeric($points)
				|| !is_numeric($max)
			) {
				throw new \RuntimeException(
					'Invalid qualification scorer result.'
				);
			}
			$kind = (string)($item['kind'] ?? (
				$max > 0 ? 'normal' : 'adjustment'
			));
			if (
				$kind === 'normal'
				&& ($points < 0 || $points > $max)
			) {
				throw new \RuntimeException(
					'Invalid qualification scorer result: '
					. 'contribution exceeds its maximum.'
				);
			}
			if (
				$kind !== 'normal'
				&& ($max != 0
					|| (($kind === 'penalty' || $kind === 'cap')
						&& $points > 0))
			) {
				throw new \RuntimeException(
					'Invalid qualification scorer result.'
				);
			}
			$totals[$dimension] = ($totals[$dimension] ?? 0)
				+ $points;
		}
		foreach ([
			'business_fit' => $dimensions['business_fit'],
			'evidence_confidence' =>
				$dimensions['evidence_confidence'],
			'contact_readiness' =>
				$dimensions['contact_readiness'],
		] as $dimension => $score) {
			if (
				$score !== null
				&& isset($totals[$dimension])
				&& $totals[$dimension] != $score
			) {
				throw new \RuntimeException(
					'Invalid qualification scorer result: '
					. 'dimension total mismatch.'
				);
			}
		}

		return [
			'model_version' => $modelVersion,
			'outcome' => $outcome,
			'business_fit' => $dimensions['business_fit'],
			'evidence_confidence' =>
				$dimensions['evidence_confidence'],
			'contact_readiness' =>
				$dimensions['contact_readiness'],
			'level' => $level,
			'raw_business_fit' => isset($result['raw_business_fit'])
				&& is_numeric($result['raw_business_fit'])
				? (int)$result['raw_business_fit']
				: null,
			'reason_code' => trim(
				(string)($result['reason_code'] ?? '')
			),
			'contributions' => $result['contributions'] ?? [],
			'flags' => $result['flags'] ?? [],
			'caps' => $result['caps'] ?? [],
			'preliminary' => !empty($result['preliminary']),
			'evidence_sufficiency' => is_array(
				$result['evidence_sufficiency'] ?? null
			)
				? $result['evidence_sufficiency']
				: null,
		];
	}

	private function buildReason(
		array $result,
		bool $preliminary,
		bool $preserved
	): string {
		$code = $result['reason_code'] !== ''
			? $result['reason_code']
			: 'UNSPECIFIED';

		if ($result['outcome'] === self::OUTCOME_INSUFFICIENT) {
			$reason = $preliminary
				? 'Preliminary assessment only: the available '
					. 'evidence is too limited to conclude this '
					. 'company is a poor fit (reason code: '
					. $code . ').'
				: 'Insufficient evidence to qualify this '
					. 'company yet (reason code: ' . $code . ').';
			if ($preserved) {
				$reason .= ' The previous qualification is '
					. 'preserved as historical.';
			}

			return $reason;
		}

		$reason = sprintf(
			'Business fit %d/100, evidence confidence %d/100, '
				. 'contact readiness %d/100; level %s '
				. '(reason code: %s).',
			$result['business_fit'],
			$result['evidence_confidence'],
			$result['contact_readiness'],
			$result['level'],
			$code
		);
		if ($preliminary) {
			$reason .= ' Preliminary qualification: research '
				. 'is not fully verified yet.';
		}

		return $reason;
	}

	/**
	 * Persist history + company update in one transaction.
	 * Returns the history id, or null when the locked row
	 * no longer matches the scored inputs/base token and
	 * the caller should reload and rescore.
	 */
	private function persist(
		int $salesCompanyId,
		int $userId,
		array $company,
		array $snapshot,
		array $result,
		array $breakdown,
		array $storedBreakdown,
		string $reason,
		string $qualifiedAt,
		bool $insufficient
	): ?int {
		$inTransaction = false;
		try {
			$this->exec('BEGIN', []);
			$inTransaction = true;

			$this->exec(
				'SELECT pg_advisory_xact_lock($1, $2)',
				[self::ADVISORY_LOCK_NAMESPACE, $salesCompanyId]
			);

			$rows = $this->exec(
				'SELECT sales_company_id, company_name, '
				. 'verified_name, website, domain, country, '
				. 'country_code, city, industry, language, '
				. 'description, business_activity, '
				. 'identity_source, manually_verified_fields, '
				. 'research_status, research_evidence, '
				. 'research_summary, '
				. 'research_inventory_context, '
				. 'research_sources, researched_at, '
				. 'qualification_status, '
				. 'qualification_score, qualification_level, '
				. 'qualification_reason, '
				. 'business_fit_score, '
				. 'evidence_confidence_score, '
				. 'contact_readiness_score, '
				. 'qualification_model_version, '
				. 'qualification_breakdown, '
				. 'qualification_snapshot, qualified_at '
				. 'FROM sales_companies '
				. 'WHERE sales_company_id = $1 FOR UPDATE',
				[$salesCompanyId]
			);
			if ($rows === []) {
				$this->exec('ROLLBACK', []);
				$inTransaction = false;
				throw new \RuntimeException(
					'Sales company not found.'
				);
			}
			$current = $rows[0];

			$contactRows = $this->exec(
				'SELECT sales_contact_id, first_name, '
				. 'last_name, email, phone, whatsapp, '
				. 'contact_form_url, contact_type, '
				. 'department, job_title, verification_status, '
				. 'source_type, source_url, '
				. 'channel_provenance, confidence_score, '
				. 'relevance_score, is_primary, '
				. 'do_not_contact, updated_at '
				. 'FROM sales_contacts '
				. 'WHERE sales_company_id = $1',
				[$salesCompanyId]
			);

			$currentSnapshot = self::snapshotFor(
				$current,
				$contactRows
			);
			$base = $snapshot['base_qualification'];
			$tokenMatches =
				self::nullableString($current['qualified_at'] ?? null)
					=== self::nullableString($base['qualified_at'])
				&& self::nullableInt(
					$current['qualification_score'] ?? null
				) === $base['score']
				&& self::nullableString(
					$current['qualification_status'] ?? null
				) === self::nullableString($base['status']);

			if (
				!$tokenMatches
				|| !hash_equals(
					$snapshot['hash'],
					$currentSnapshot['hash']
				)
			) {
				$this->exec('ROLLBACK', []);
				$inTransaction = false;

				return null;
			}

			$this->archivePreviousQualification(
				$salesCompanyId,
				$current
			);

			$historyRows = $this->exec(
				'INSERT INTO sales_qualification_history ('
				. 'sales_company_id, qualified_by, '
				. 'model_version, outcome, business_fit, '
				. 'evidence_confidence, contact_readiness, '
				. 'level, reason_code, reason, breakdown, '
				. 'snapshot, qualified_at) VALUES ('
				. '$1, $2, $3, $4, $5, $6, $7, $8, $9, '
				. '$10, $11::jsonb, $12::jsonb, '
				. '$13::timestamptz) '
				. 'RETURNING sales_qualification_history_id',
				[
					$salesCompanyId,
					$userId,
					$result['model_version'],
					$result['outcome'],
					$result['business_fit'],
					$result['evidence_confidence'],
					$result['contact_readiness'],
					$result['level'],
					$result['reason_code'] !== ''
						? $result['reason_code']
						: null,
					$reason,
					self::canonicalJson($breakdown),
					self::canonicalJson($snapshot),
					$qualifiedAt,
				]
			);
			if ($historyRows === []) {
				throw new \RuntimeException(
					'Could not record qualification history.'
				);
			}
			$historyId = (int)(
				$historyRows[0]['sales_qualification_history_id']
				?? 0
			);

			if ($insufficient) {
				// Preserve the historical score, level,
				// reason, qualified_at, dimensions and
				// snapshot; only the latest-attempt status
				// and breakdown move.
				$updated = $this->exec(
					'UPDATE sales_companies SET '
					. 'qualification_status = $2, '
					. 'qualification_breakdown = $3::jsonb, '
					. 'updated_at = $4::timestamp '
					. 'WHERE sales_company_id = $1 '
					. 'AND qualified_at IS NOT DISTINCT FROM '
					. '$5::timestamp '
					. 'RETURNING sales_company_id',
					[
						$salesCompanyId,
						self::STATUS_INSUFFICIENT,
						self::canonicalJson($storedBreakdown),
						$qualifiedAt,
						$base['qualified_at'],
					]
				);
			} else {
				$updated = $this->exec(
					'UPDATE sales_companies SET '
					. 'qualification_status = $2, '
					. 'qualification_score = $3, '
					. 'qualification_level = $4, '
					. 'qualification_reason = $5, '
					. 'qualified_at = $6::timestamp, '
					. 'qualification_model_version = $7, '
					. 'business_fit_score = $8, '
					. 'evidence_confidence_score = $9, '
					. 'contact_readiness_score = $10, '
					. 'qualification_breakdown = $11::jsonb, '
					. 'qualification_snapshot = $12::jsonb, '
					. 'updated_at = $13::timestamp '
					. 'WHERE sales_company_id = $1 '
					. 'AND qualified_at IS NOT DISTINCT FROM '
					. '$14::timestamp '
					. 'RETURNING sales_company_id',
					[
						$salesCompanyId,
						'COMPLETED',
						$result['business_fit'],
						$result['level'],
						$reason,
						$qualifiedAt,
						$result['model_version'],
						$result['business_fit'],
						$result['evidence_confidence'],
						$result['contact_readiness'],
						self::canonicalJson($storedBreakdown),
						self::canonicalJson($snapshot),
						$qualifiedAt,
						$base['qualified_at'],
					]
				);
			}

			if ($updated === []) {
				$this->exec('ROLLBACK', []);
				$inTransaction = false;

				return null;
			}

			$this->exec('COMMIT', []);
			$inTransaction = false;

			return $historyId;
		} catch (\Throwable $e) {
			if ($inTransaction) {
				try {
					$this->exec('ROLLBACK', []);
				} catch (\Throwable $rollbackError) {
					error_log(
						'AI Sales qualification rollback failed: '
						. $rollbackError->getMessage()
					);
				}
			}
			throw $e;
		}
	}

	/**
	 * Archive the currently stored qualification into
	 * history before a new attempt replaces it. Legacy
	 * scores (no model version / breakdown / dimensions)
	 * are preserved with what is actually known: the
	 * model_version column is NOT NULL, so an unknown
	 * legacy model is recorded as the explicit sentinel
	 * 'legacy-unknown' with original_model_version null in
	 * the breakdown instead of inventing metadata.
	 * De-duplicated by (company, qualified_at, score,
	 * model_version) so re-qualification never duplicates
	 * an already-archived score.
	 */
	private function archivePreviousQualification(
		int $salesCompanyId,
		array $current
	): void {
		$score = self::nullableInt(
			$current['qualification_score'] ?? null
		);
		$qualifiedAt = self::nullableString(
			$current['qualified_at'] ?? null
		);
		if ($score === null || $qualifiedAt === null) {
			return;
		}
		$modelVersion = self::nullableString(
			$current['qualification_model_version'] ?? null
		);
		$storedModel = $modelVersion ?? 'legacy-unknown';
		$existing = $this->exec(
			'SELECT sales_qualification_history_id '
			. 'FROM sales_qualification_history '
			. 'WHERE sales_company_id = $1 '
			. 'AND qualified_at = $2::timestamptz '
			. 'AND business_fit = $3 '
			. 'AND model_version = $4 '
			. 'LIMIT 1',
			[$salesCompanyId, $qualifiedAt, $score, $storedModel]
		);
		if ($existing !== []) {
			return;
		}
		$breakdown = $current['qualification_breakdown'] ?? null;
		if (is_string($breakdown)) {
			$breakdown = json_decode($breakdown, true);
		}
		if (is_array($breakdown) && isset($breakdown['historical'])) {
			$breakdown = is_array($breakdown['historical'])
				? $breakdown['historical']
				: null;
		}
		if (!is_array($breakdown)) {
			$breakdown = [
				'archived_legacy' => true,
				'original_model_version' => $modelVersion,
				'archived_from_status' => self::nullableString(
					$current['qualification_status'] ?? null
				),
			];
		}
		$outcome = self::nullableString($breakdown['outcome'] ?? null)
			?? (strtoupper((string)(
				$current['qualification_status'] ?? ''
			)) === self::STATUS_INSUFFICIENT
				? self::OUTCOME_INSUFFICIENT
				: 'COMPLETED');
		$snapshot = $current['qualification_snapshot'] ?? null;
		if (is_string($snapshot)) {
			$snapshot = json_decode($snapshot, true);
		}
		$this->exec(
			'INSERT INTO sales_qualification_history ('
			. 'sales_company_id, qualified_by, '
			. 'model_version, outcome, business_fit, '
			. 'evidence_confidence, contact_readiness, '
			. 'level, reason_code, reason, breakdown, '
			. 'snapshot, qualified_at) VALUES ('
			. '$1, $2, $3, $4, $5, $6, $7, $8, $9, '
			. '$10, $11::jsonb, $12::jsonb, '
			. '$13::timestamptz) '
			. 'RETURNING sales_qualification_history_id',
			[
				$salesCompanyId,
				null,
				$storedModel,
				$outcome,
				self::nullableInt(
					$current['business_fit_score'] ?? null
				) ?? $score,
				self::nullableInt(
					$current['evidence_confidence_score'] ?? null
				),
				self::nullableInt(
					$current['contact_readiness_score'] ?? null
				),
				self::nullableString(
					$current['qualification_level'] ?? null
				),
				self::nullableString($breakdown['reason_code'] ?? null),
				self::nullableString(
					$current['qualification_reason'] ?? null
				),
				self::canonicalJson($breakdown),
				is_array($snapshot)
					? self::canonicalJson($snapshot)
					: null,
				$qualifiedAt,
			]
		);
	}

	/**
	 * Bounded read-only qualification history for one
	 * company, newest first. Each entry distinguishes
	 * current / historical / preliminary /
	 * insufficient-evidence attempts. Authorization is the
	 * endpoint's job (root_access / system_admin, same as
	 * the qualify endpoint); this method only reads the
	 * requested company's rows.
	 */
	public function history(
		int $salesCompanyId,
		int $limit = 20
	): array {
		if ($salesCompanyId <= 0) {
			throw new \InvalidArgumentException(
				'Invalid sales company ID.'
			);
		}
		$limit = max(1, min(50, $limit));
		$companyRows = $this->exec(
			'SELECT qualification_score, qualified_at, '
			. 'qualification_model_version '
			. 'FROM sales_companies '
			. 'WHERE sales_company_id = $1',
			[$salesCompanyId]
		);
		if ($companyRows === []) {
			throw new \RuntimeException(
				'Sales company not found.'
			);
		}
		$company = $companyRows[0];
		$rows = $this->exec(
			'SELECT sales_qualification_history_id, '
			. 'qualified_by, model_version, outcome, '
			. 'business_fit, evidence_confidence, '
			. 'contact_readiness, level, reason_code, '
			. 'reason, breakdown, qualified_at, created_at '
			. 'FROM sales_qualification_history '
			. 'WHERE sales_company_id = $1 '
			. 'ORDER BY qualified_at DESC, '
			. 'sales_qualification_history_id DESC '
			. 'LIMIT $2',
			[$salesCompanyId, $limit]
		);
		$history = [];
		$currentMarked = false;
		foreach ($rows as $row) {
			$breakdown = $row['breakdown'] ?? null;
			if (is_string($breakdown)) {
				$breakdown = json_decode($breakdown, true);
			}
			$preliminary = null;
			if (is_array($breakdown)) {
				if (array_key_exists('preliminary', $breakdown)) {
					$preliminary = (bool)$breakdown['preliminary'];
				} elseif (
					is_array($breakdown['evidence_sufficiency'] ?? null)
					&& array_key_exists(
						'preliminary',
						$breakdown['evidence_sufficiency']
					)
				) {
					$preliminary = (bool)
						$breakdown['evidence_sufficiency']['preliminary'];
				}
			}
			$modelVersion = self::nullableString(
				$row['model_version'] ?? null
			);
			$rowQualifiedAt = self::nullableString(
				$row['qualified_at'] ?? null
			);
			$companyQualifiedAt = self::nullableString(
				$company['qualified_at'] ?? null
			);
			$isCurrent =
				$rowQualifiedAt !== null
				&& $companyQualifiedAt !== null
				&& strtotime($rowQualifiedAt)
					=== strtotime($companyQualifiedAt)
				&& self::nullableInt($row['business_fit'] ?? null)
					=== self::nullableInt(
						$company['qualification_score'] ?? null
					)
				&& ($modelVersion
					=== self::nullableString(
						$company['qualification_model_version']
							?? null
					)
					|| ($modelVersion === 'legacy-unknown'
						&& empty(
							$company['qualification_model_version']
						)));
			// Only the newest matching entry is current;
			// same-second re-qualifications stay historical.
			if ($isCurrent && $currentMarked) {
				$isCurrent = false;
			}
			if ($isCurrent) {
				$currentMarked = true;
			}
			$history[] = [
				'history_id' => (int)(
					$row['sales_qualification_history_id'] ?? 0
				),
				'qualified_by' => self::nullableInt(
					$row['qualified_by'] ?? null
				),
				'model_version' => $modelVersion === 'legacy-unknown'
					? null
					: $modelVersion,
				'legacy' => $modelVersion === 'legacy-unknown',
				'outcome' => self::nullableString(
					$row['outcome'] ?? null
				),
				'business_fit' => self::nullableInt(
					$row['business_fit'] ?? null
				),
				'evidence_confidence' => self::nullableInt(
					$row['evidence_confidence'] ?? null
				),
				'contact_readiness' => self::nullableInt(
					$row['contact_readiness'] ?? null
				),
				'level' => self::nullableString($row['level'] ?? null),
				'reason_code' => self::nullableString(
					$row['reason_code'] ?? null
				),
				'reason' => self::nullableString($row['reason'] ?? null),
				'preliminary' => $preliminary,
				'evidence_sufficiency' => is_array($breakdown)
					&& is_array(
						$breakdown['evidence_sufficiency'] ?? null
					)
					? $breakdown['evidence_sufficiency']
					: null,
				'is_current' => $isCurrent,
				'qualified_at' => self::nullableString(
					$row['qualified_at'] ?? null
				),
				'created_at' => self::nullableString(
					$row['created_at'] ?? null
				),
			];
		}
		return $history;
	}

	private static function nullableString($value): ?string
	{
		return $value === null || $value === ''
			? null
			: (string)$value;
	}

	private static function nullableInt($value): ?int
	{
		return $value === null || $value === ''
			? null
			: (int)$value;
	}

	/**
	 * Run one statement and return its rows as a list of
	 * assoc arrays (empty for statements without a result
	 * set). Throws on failure; the caller rolls back.
	 */
	private function exec(string $sql, array $params): array
	{
		if ($this->executor !== null) {
			$rows = ($this->executor)($sql, $params);
			if (!is_array($rows)) {
				throw new \RuntimeException(
					'Qualification query failed.'
				);
			}

			return array_values($rows);
		}

		$connection = $this->connection();
		$result = $params === []
			? pg_query($connection, $sql)
			: pg_query_params($connection, $sql, $params);
		if ($result === false) {
			throw new \RuntimeException(
				'Qualification query failed: '
				. pg_last_error($connection)
			);
		}
		if (pg_num_fields($result) === 0) {
			return [];
		}
		return pg_fetch_all($result) ?: [];
	}

	private function connection()
	{
		if ($this->connection !== null) {
			return $this->connection;
		}
		global $sql;
		if (!$sql) {
			$sql = \get_pg_connection();
		}
		$this->connection = $sql;

		return $this->connection;
	}
}
