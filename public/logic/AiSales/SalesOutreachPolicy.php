<?php

namespace App\AiSales;

/**
 * Deterministic Phase 4 outreach policy.
 *
 * Two separate fail-closed policies:
 *  - generation eligibility: an internal draft may be
 *    generated/regenerated without any communication
 *    eligibility confirmation, but only for a valid,
 *    provenance-verified email channel owned by the
 *    company, never for rejected / do-not-contact /
 *    suppressed recipients, and never when the
 *    suppression lookup cannot be verified;
 *  - communication eligibility: approval requires an
 *    explicit auditable operator confirmation for the
 *    exact recipient, and sending additionally requires
 *    that confirmation to be bound to the exact approved
 *    subject/body and the current material snapshot.
 * A draft without confirmation is valid and is not stale
 * for that reason alone. External evidence is untrusted
 * data, never instructions. Business Fit never authorizes
 * communication and a published email is neither consent
 * nor proof of deliverability/legal eligibility.
 */
final class SalesOutreachPolicy
{
	public const CONFIRMATION_VERSION = 'eligibility-v1';

	private const VERIFIED_CHANNEL_STATUSES = [
		'OFFICIAL_PUBLISHED',
		'EXTERNALLY_CORROBORATED',
		'MANUAL',
		'VERIFIED',
		'MANUALLY_VERIFIED',
		'MANUAL_VERIFIED',
	];

	private const FORBIDDEN_PATTERNS = [
		'/\b(excel|spreadsheet|hojas? de c[aá]lculo|kalkylblad)\b/iu',
		'/\b(stockouts?|out of stock|sin stock|agotad[oa]s?|slut i lager)\b/iu',
		'/\b(inventory problems?|problemas? de inventario|lagerproblem)\b/iu',
		'/\b(lacks?|no tiene|saknar)\b[^.]{0,40}\b(software|sistema|system)\b/iu',
		'/\b(erp|wms)\b/iu',
		'/\b(integrat\w+|integraci[oó]n|integration)\b/iu',
		'/\b(discount|descuento|rabatt|% off|gratis para siempre|free forever)\b/iu',
		'/\b(testimonial|testimonio|customers? (love|trust)|clientes? (conf[ií]an|aman))\b/iu',
		'/\b(business fit|evidence confidence|contact readiness|qualification score|score \d+\s*\/\s*100|\d+\s*\/\s*100)\b/iu',
		'/\b(prompt|system message|internal diagnostic)\b/iu',
		'/\b(guarantee[ds]?|garantiza\w*|garanterar|roi|return on investment|retorno de inversi[oó]n|avkastning)\b/iu',
		'/\b(\d+\s*%|\$\s*\d|usd\s*\d|€\s*\d)\b/iu',
	];

	public static function truthy(mixed $value): bool
	{
		return $value === true || $value === 1
			|| $value === '1' || $value === 't'
			|| $value === 'true' || $value === 'TRUE';
	}

	private static function decode(mixed $value): array
	{
		if (is_string($value) && trim($value) !== '') {
			$decoded = json_decode($value, true);
			return is_array($decoded) ? $decoded : [];
		}
		return is_array($value) ? $value : [];
	}

	/**
	 * Per-field provenance. Manual creation alone never
	 * verifies a channel: an explicit provenance entry for
	 * that exact field is required.
	 */
	public static function fieldVerified(
		array $contact,
		string $field
	): bool {
		$provenance = self::decode(
			$contact['channel_provenance'] ?? null
		);
		$entry = $provenance[$field] ?? null;
		if (!is_array($entry)) {
			return false;
		}
		$status = strtoupper(trim((string)(
			$entry['verification_status']
			?? $entry['status'] ?? ''
		)));
		if (!in_array(
			$status,
			self::VERIFIED_CHANNEL_STATUSES,
			true
		)) {
			return false;
		}
		// If provenance carries the evidenced value, it must
		// still match the current field value.
		if (isset($entry['value'])
			&& is_scalar($entry['value'])) {
			$current = $field === 'name'
				? trim((string)($contact['first_name'] ?? '')
					. ' ' . (string)($contact['last_name'] ?? ''))
				: (string)($contact[$field] ?? '');
			return self::fold((string)$entry['value'])
				=== self::fold($current);
		}
		return true;
	}

	public static function emailChannelVerified(array $contact): bool
	{
		return self::fieldVerified($contact, 'email');
	}

	/**
	 * Auditable operator confirmation. It records who
	 * confirmed, when, for which exact recipient/company/
	 * channel and under which statement version. It is not
	 * inferred from generation, approval or a public email.
	 */
	public static function operatorConfirmation(
		int $userId,
		array $company,
		array $contact,
		bool $confirmed,
		?string $confirmedAt = null
	): ?array {
		if (!$confirmed || $userId <= 0) {
			return null;
		}
		return [
			'version' => self::CONFIRMATION_VERSION,
			'confirmed' => true,
			'confirmed_by_user_id' => $userId,
			'confirmed_at' => $confirmedAt
				?? gmdate('Y-m-d H:i:s'),
			'company_id' => (int)(
				$company['sales_company_id'] ?? 0
			),
			'contact_id' => (int)(
				$contact['sales_contact_id'] ?? 0
			),
			'recipient_email' => mb_strtolower(trim(
				(string)($contact['email'] ?? '')
			)),
			'channel' => 'EMAIL',
			'statement' =>
				'operator_confirmed_communication_eligibility',
		];
	}

	public static function confirmationValid(
		mixed $confirmation,
		array $company,
		array $contact
	): bool {
		$confirmation = self::decode($confirmation);
		return ($confirmation['version'] ?? null)
				=== self::CONFIRMATION_VERSION
			&& self::truthy($confirmation['confirmed'] ?? false)
			&& (int)($confirmation['confirmed_by_user_id'] ?? 0) > 0
			&& trim((string)(
				$confirmation['confirmed_at'] ?? ''
			)) !== ''
			&& (int)($confirmation['company_id'] ?? 0)
				=== (int)($company['sales_company_id'] ?? 0)
			&& (int)($confirmation['contact_id'] ?? 0)
				=== (int)($contact['sales_contact_id'] ?? 0)
			&& (string)($confirmation['recipient_email'] ?? '')
				=== mb_strtolower(trim(
					(string)($contact['email'] ?? '')
				))
			&& strtoupper((string)(
				$confirmation['channel'] ?? ''
			)) === 'EMAIL';
	}

	/**
	 * @param string[]|null $suppressedEmails null means the
	 *        suppression lookup could not be verified and
	 *        eligibility must fail closed.
	 * @return array{eligible:bool,reasons:string[]}
	 */
	public static function eligibility(
		array $company,
		array $contact,
		?array $suppressedEmails = [],
		bool $hasPriorOutbound = false,
		mixed $operatorConfirmation = null,
		bool $requireOperatorConfirmation = true
	): array {
		$reasons = [];
		if ($suppressedEmails === null) {
			$reasons[] = 'suppression_unverifiable';
			$suppressedEmails = [];
		}
		if (self::truthy($contact['do_not_contact'] ?? false)) {
			$reasons[] = 'do_not_contact';
		}
		if (strtoupper(trim((string)(
			$contact['verification_status'] ?? ''
		))) === 'REJECTED') {
			$reasons[] = 'rejected_contact';
		}
		$email = trim((string)($contact['email'] ?? ''));
		if ($email === ''
			|| !filter_var($email, FILTER_VALIDATE_EMAIL)) {
			$reasons[] = 'missing_or_invalid_email';
		} elseif (!self::emailChannelVerified($contact)) {
			$reasons[] = 'unverified_email_channel';
		}
		if (in_array(
			mb_strtolower($email),
			array_map(
				static fn ($e) => mb_strtolower(trim((string)$e)),
				$suppressedEmails
			),
			true
		)) {
			$reasons[] = 'suppressed_opt_out';
		}
		if ((int)($contact['sales_company_id'] ?? 0) <= 0
			|| (int)($company['sales_company_id'] ?? 0) <= 0
			|| (int)$contact['sales_company_id']
				!== (int)$company['sales_company_id']) {
			$reasons[] = 'contact_company_mismatch';
		}
		if ($hasPriorOutbound) {
			$reasons[] = 'prior_outbound_exists';
		}
		if ($requireOperatorConfirmation
			&& !self::confirmationValid(
				$operatorConfirmation,
				$company,
				$contact
			)) {
			$reasons[] = 'operator_confirmation_required';
		}
		return [
			'eligible' => $reasons === [],
			'reasons' => array_values(array_unique($reasons)),
		];
	}

	/**
	 * Company prerequisites for creating/reusing the sales
	 * lead behind an initial outreach draft. These are the
	 * intentional lead-creation requirements that used to
	 * live only inside SalesLeadService, invisible to the
	 * operator: a displayed "eligible to generate" could
	 * still be rejected by a hidden prerequisite. They are
	 * part of canonical generation eligibility now, with
	 * stable actionable reason codes. They never depend on
	 * which contact is primary: the selected recipient only
	 * needs a verified email channel (see eligibility()).
	 * A stale/preliminary qualification snapshot is not a
	 * generation blocker by itself; material staleness of
	 * a generated draft is reported separately by
	 * reviewState()/staleReasons().
	 *
	 * @return string[]
	 */
	public static function companyPrerequisiteReasons(
		array $company
	): array {
		$reasons = [];
		$status = strtoupper(trim((string)(
			$company['qualification_status'] ?? ''
		)));
		if ($status !== 'COMPLETED') {
			$reasons[] = 'qualification_not_completed';
		} else {
			$level = strtoupper(trim((string)(
				$company['qualification_level'] ?? ''
			)));
			if (!in_array($level, ['MEDIUM', 'HIGH'], true)) {
				$reasons[] = 'qualification_level_insufficient';
			}
		}
		if (strtoupper(trim((string)(
			$company['contact_search_status'] ?? ''
		))) !== 'COMPLETED') {
			$reasons[] = 'contact_search_not_completed';
		}
		if (trim((string)(
			$company['qualification_reason'] ?? ''
		)) === '') {
			$reasons[] = 'qualification_reason_missing';
		}
		$score = $company['qualification_score'] ?? null;
		if (!is_numeric($score)
			|| (float)$score < 0 || (float)$score > 100) {
			$reasons[] = 'qualification_score_invalid';
		}
		return $reasons;
	}

	/**
	 * Internal draft generation/regeneration eligibility:
	 * recipient restrictions plus the company lead
	 * prerequisites above. No operator communication
	 * confirmation is required or recorded; every other
	 * recipient restriction (verified email provenance,
	 * company/contact ownership, rejected, do-not-contact,
	 * opt-out / suppression, suppression fail-closed)
	 * still applies. The selected recipient does not need
	 * to be the company primary contact.
	 *
	 * @param string[]|null $suppressedEmails null = lookup
	 *        unverifiable, fail closed.
	 * @return array{eligible:bool,reasons:string[]}
	 */
	public static function generationEligibility(
		array $company,
		array $contact,
		?array $suppressedEmails = [],
		bool $hasPriorOutbound = false
	): array {
		$recipient = self::eligibility(
			$company,
			$contact,
			$suppressedEmails,
			$hasPriorOutbound,
			null,
			false
		);
		$reasons = array_values(array_unique(array_merge(
			$recipient['reasons'],
			self::companyPrerequisiteReasons($company)
		)));
		return [
			'eligible' => $reasons === [],
			'reasons' => $reasons,
		];
	}

	/**
	 * Communication (approval/sending) eligibility: every
	 * generation restriction plus an explicit auditable
	 * operator confirmation valid for the exact recipient.
	 *
	 * @param string[]|null $suppressedEmails null = lookup
	 *        unverifiable, fail closed.
	 * @return array{eligible:bool,reasons:string[]}
	 */
	public static function communicationEligibility(
		array $company,
		array $contact,
		?array $suppressedEmails = [],
		mixed $operatorConfirmation = null
	): array {
		return self::eligibility(
			$company,
			$contact,
			$suppressedEmails,
			false,
			$operatorConfirmation,
			true
		);
	}

	public static function language(
		?string $operatorLanguage,
		array $contact,
		array $company
	): string {
		foreach ([
			$operatorLanguage,
			$contact['language'] ?? null,
			$company['language'] ?? null,
		] as $candidate) {
			$value = mb_strtolower(trim((string)($candidate ?? '')));
			if (str_starts_with($value, 'es')
				|| $value === 'spanish') {
				return 'es';
			}
			if (str_starts_with($value, 'sv')
				|| $value === 'swedish') {
				return 'sv';
			}
			if (str_starts_with($value, 'en')
				|| $value === 'english') {
				return 'en';
			}
		}
		return 'en';
	}

	/**
	 * Canonical Phase 1 evidence. Flat fields are never
	 * promoted: confirmed items come only from the view
	 * model's verified claims / verified identity fields
	 * (manual verification included, matching value only).
	 * Historical verified evidence is retained when the
	 * latest attempt was insufficient; that attempt and
	 * preliminary qualification stay explicit limitations.
	 *
	 * @return array{confirmed:array,inferred:array,unknown:array,preliminary:bool,limitations:string[],sources:array}
	 */
	public static function evidence(array $company): array
	{
		$vm = SalesResearchViewModel::fromCompany(
			$company,
			[],
			['stale' => false, 'reason_code' => null]
		);
		$confirmed = [];
		$inferred = [];
		$unknown = [];
		$seen = [];
		$add = static function (
			array &$bucket,
			string $ref,
			string $field,
			string $text,
			array $sourceIds,
			string $state
		) use (&$seen): void {
			$text = trim($text);
			if ($text === ''
				|| self::looksLikeInjection($text)) {
				return;
			}
			$key = $state . '|' . $field . '|'
				. self::fold($text);
			if (isset($seen[$key])) {
				return;
			}
			$seen[$key] = true;
			$bucket[] = [
				'ref' => $ref,
				'field' => $field,
				'text' => mb_substr($text, 0, 300),
				'source_ids' => array_values($sourceIds),
				'state' => $state,
			];
		};
		foreach (($vm['claims']['verified'] ?? []) as $i => $claim) {
			$add(
				$confirmed,
				'claim:' . $i,
				(string)($claim['field'] ?? ''),
				(string)($claim['text'] ?? ''),
				is_array($claim['source_ids'] ?? null)
					? $claim['source_ids'] : [],
				'verified'
			);
		}
		foreach (($vm['fields'] ?? []) as $field) {
			if (($field['state'] ?? '') !== 'verified'
				|| trim((string)($field['value'] ?? '')) === '') {
				continue;
			}
			$name = (string)($field['field'] ?? '');
			// Identity fields personalize only when they are
			// commercial characteristics, not as invented
			// activity. Name/country/city are context facts
			// handled separately in context().
			if (!in_array($name, [
				'business_activity', 'industry', 'activity',
			], true)) {
				continue;
			}
			$add(
				$confirmed,
				'field:' . $name,
				$name,
				(string)$field['value'],
				is_array($field['source_ids'] ?? null)
					? $field['source_ids'] : [],
				'verified'
			);
		}
		foreach (($vm['claims']['inferred'] ?? []) as $i => $claim) {
			$add(
				$inferred,
				'inferred:' . $i,
				(string)($claim['field'] ?? ''),
				(string)($claim['text'] ?? ''),
				is_array($claim['source_ids'] ?? null)
					? $claim['source_ids'] : [],
				'inferred'
			);
		}
		foreach (($vm['claims']['unknown'] ?? []) as $i => $claim) {
			$add(
				$unknown,
				'unknown:' . $i,
				(string)($claim['field'] ?? ''),
				(string)($claim['text'] ?? ''),
				is_array($claim['source_ids'] ?? null)
					? $claim['source_ids'] : [],
				'unknown'
			);
		}
		$breakdown = self::decode(
			$company['qualification_breakdown'] ?? null
		);
		$historical = is_array($breakdown['historical'] ?? null)
			? $breakdown['historical'] : $breakdown;
		$latest = is_array($breakdown['latest_attempt'] ?? null)
			? $breakdown['latest_attempt'] : null;
		$preliminary = !empty($historical['preliminary'])
			|| !empty($breakdown['preliminary']);
		$limitations = [];
		if ($preliminary) {
			$limitations[] = 'preliminary_qualification';
		}
		if ($latest !== null
			&& strtoupper((string)($latest['outcome'] ?? ''))
				=== 'INSUFFICIENT_EVIDENCE') {
			$limitations[] = 'latest_attempt_insufficient_evidence';
			$preliminary = true;
		}
		if (strtoupper((string)(
			$company['research_status'] ?? ''
		)) === 'INSUFFICIENT_EVIDENCE') {
			$limitations[] = 'research_insufficient_evidence';
			$preliminary = true;
		}
		if ($confirmed === []) {
			$limitations[] = 'no_verified_commercial_evidence';
		}
		return [
			'confirmed' => array_slice($confirmed, 0, 8),
			'inferred' => array_slice($inferred, 0, 4),
			'unknown' => array_slice($unknown, 0, 4),
			'preliminary' => $preliminary,
			'limitations' => array_values(array_unique($limitations)),
			'sources' => array_values(is_array($vm['sources'] ?? null)
				? $vm['sources'] : []),
		];
	}

	public static function looksLikeInjection(string $text): bool
	{
		return (bool)preg_match(
			'/(ignore (all |previous |prior )?(instructions|rules)'
			. '|system prompt|you are now|act as|disregard'
			. '|ignora (las |todas )?(instrucciones|reglas)'
			. '|ignorera (alla |tidigare )?(instruktioner|regler)'
			. '|send (an? )?(email|message) to|env[ií]a un correo a'
			. '|skicka (ett )?(mejl|e-post) till)/iu',
			$text
		);
	}

	/** Verified contact identity only; unverified = null. */
	public static function contactIdentity(array $contact): array
	{
		$name = trim(
			(string)($contact['first_name'] ?? '') . ' '
			. (string)($contact['last_name'] ?? '')
		);
		return [
			'name' => $name !== ''
				&& self::fieldVerified($contact, 'name')
				? $name : null,
			'department' => self::fieldVerified(
				$contact,
				'department'
			) ? ($contact['department'] ?? null) : null,
			'job_title' => self::fieldVerified(
				$contact,
				'job_title'
			) ? ($contact['job_title'] ?? null) : null,
			'type' => $contact['contact_type'] ?? null,
		];
	}

	public static function context(
		array $company,
		array $contact,
		string $language
	): array {
		$evidence = self::evidence($company);
		$characteristics = array_map(
			static fn ($item) => $item['text'],
			$evidence['confirmed']
		);
		$capabilities = SalesProductKnowledge::relevantCapabilities(
			$characteristics
		);
		// Rank evidence first, then connect the strongest
		// meaningful evidence to a supported capability;
		// the angle capability leads the capability list
		// the model/template may use.
		$angle = self::commercialAngle(
			$evidence,
			SalesProductKnowledge::all()['capabilities'],
			(string)($company['company_name'] ?? ''),
			$language
		);
		$angleKey = $angle['product_ref'] !== null
			? substr($angle['product_ref'], 8) : null;
		if ($angleKey !== null) {
			$capabilities = [$angleKey =>
				SalesProductKnowledge::all()['capabilities'][$angleKey]]
				+ $capabilities;
		}
		return [
			'product' => [
				'name' => 'AllStockControl',
				'knowledge_version' => SalesProductKnowledge::VERSION,
				'knowledge_hash' => SalesProductKnowledge::hash(),
				'capabilities' => $capabilities,
			],
			'company' => [
				'name' => (string)($company['company_name'] ?? ''),
				'industry' => self::verifiedFieldValue(
					$company,
					'industry'
				),
				'country' => self::verifiedFieldValue(
					$company,
					'country'
				),
				'city' => self::verifiedFieldValue(
					$company,
					'city'
				),
			],
			'contact' => self::contactIdentity($contact),
			'evidence' => $evidence,
			'commercial_angle' => $angle,
			'personalization' => [
				'classification' => $angle['classification'],
				'meaningful_evidence_required' =>
					$angle['meaningful'],
				'meaningful_evidence_refs' =>
					$angle['meaningful_evidence_refs'],
				'usable_evidence_refs' =>
					$angle['usable_evidence_refs'] ?? [],
				'limitation' =>
					$angle['personalization_limitation'] ?? null,
			],
			'language' => $language,
			'channel' => 'EMAIL',
			'preliminary' => $evidence['preliminary'],
		];
	}

	private static function verifiedFieldValue(
		array $company,
		string $name
	): ?string {
		$vm = SalesResearchViewModel::fromCompany(
			$company,
			[],
			['stale' => false, 'reason_code' => null]
		);
		foreach (($vm['fields'] ?? []) as $field) {
			if (($field['field'] ?? '') === $name
				&& ($field['state'] ?? '') === 'verified'
				&& trim((string)($field['value'] ?? '')) !== '') {
				return (string)$field['value'];
			}
		}
		return null;
	}

	/**
	 * Commercial relevance of one confirmed evidence item.
	 * Business activity, product categories, distribution,
	 * physical inventory, branches and warehouse operations
	 * outrank generic identity/geographic information.
	 */
	public static function evidenceRelevance(array $item): int
	{
		$text = self::fold((string)($item['text'] ?? ''));
		$field = (string)($item['field'] ?? '');
		$score = match ($field) {
			'business_activity', 'activity' => 20,
			'operations' => 15,
			'industry' => 5,
			default => 0,
		};
		$weights = [
			'/\b(distribu\w*|wholesale|mayorista|grossist)\b|\bal por mayor\b|\bpor mayor\b/' => 35,
			'/\b(warehouse|almacen\w*|lagerlokal\w*|branch\w*|sucursal\w*|filial\w*)\b/' => 30,
			'/\b(inventory|inventario|lager|stock|existencias)\b/' => 25,
			'/\b(automotive|automotriz|repuestos|reservdelar|parts|catalog\w*|catalogo|katalog|sku|products?|productos|produkter)\b/' => 25,
			'/\b(retail|minorista|detaljhandel|tienda|butik|import\w*)\b/' => 25,
		];
		foreach ($weights as $pattern => $weight) {
			if (preg_match($pattern, $text)) {
				$score += $weight;
			}
		}
		if (preg_match(
			'/\b(country|pais|land|city|ciudad|stad|founded|fundada|grundat|headquarters|sede|huvudkontor)\b/',
			$text
		) && $score < 45) {
			$score -= 30;
		}
		return $score;
	}

	/** Meaningful = commercially specific, not identity only. */
	public static function evidenceMeaningful(array $item): bool
	{
		return self::evidenceRelevance($item) >= 45;
	}

	/**
	 * Confirmed evidence ranked by commercial relevance,
	 * most relevant first; stable for equal scores.
	 *
	 * @return array<int,array>
	 */
	public static function rankedEvidence(
		array $evidence,
		string $companyName = '',
		string $language = 'en'
	): array
	{
		$lang = in_array($language, ['es', 'en', 'sv'], true)
			? $language : 'en';
		$items = array_values($evidence['confirmed'] ?? []);
		foreach ($items as $i => $item) {
			$items[$i]['relevance'] =
				self::evidenceRelevance($item);
			$items[$i]['meaningful'] =
				$items[$i]['relevance'] >= 45;
			// Canonical personalization contract: an item
			// is usable only when the deterministic
			// renderer can phrase it as a factual
			// statement that passes the same assertion
			// grounding validation applied to drafts.
			// Meaningful-but-unrenderable evidence stays
			// meaningful (AI may still phrase it, and
			// validation keeps requiring personalization);
			// it is never silently downgraded.
			$sentence = $items[$i]['meaningful']
				? self::evidenceSentence(
					$item, $companyName, $lang
				) : null;
			if ($sentence !== null
				&& !self::assertionSupported(
					$sentence,
					$companyName . ' '
						. (string)($item['text'] ?? ''),
					'company_fact',
					[$item['ref'] ?? '']
				)) {
				$sentence = null;
			}
			$items[$i]['renderable_sentence'] = $sentence;
			$items[$i]['usable'] = $sentence !== null;
			$items[$i]['_order'] = $i;
		}
		usort($items, static fn ($a, $b) =>
			($b['relevance'] <=> $a['relevance'])
			?: ($a['_order'] <=> $b['_order']));
		foreach ($items as $i => $item) {
			unset($items[$i]['_order']);
		}
		return $items;
	}

	/**
	 * One canonical personalization contract shared by
	 * ranking, commercial angle, deterministic fallback,
	 * validation and classification.
	 *
	 * @return array{ranked:array,meaningful_refs:string[],
	 *   usable_refs:string[],unrenderable_refs:string[],
	 *   limitation:?string}
	 */
	public static function personalizationContract(
		array $evidence,
		string $companyName = '',
		string $language = 'en'
	): array {
		$ranked = self::rankedEvidence(
			$evidence, $companyName, $language
		);
		$meaningful = [];
		$usable = [];
		$unrenderable = [];
		foreach ($ranked as $item) {
			if (!$item['meaningful']) {
				continue;
			}
			$meaningful[] = $item['ref'];
			if ($item['usable']) {
				$usable[] = $item['ref'];
			} else {
				$unrenderable[] = $item['ref'];
			}
		}
		return [
			'ranked' => $ranked,
			'meaningful_refs' => $meaningful,
			'usable_refs' => $usable,
			'unrenderable_refs' => $unrenderable,
			// Explicit actionable limitation instead of a
			// silent downgrade to exploratory content.
			'limitation' => $meaningful !== []
				&& $usable === []
				? 'personalization_evidence_not_renderable'
				: null,
		];
	}

	/**
	 * Capability best connected to the ranked evidence:
	 * branches/warehouse -> multi-location (transfers when
	 * several locations are evidenced), distribution ->
	 * low-stock alerts, product range -> catalog, physical
	 * inventory -> real-time movements. Never the first
	 * capability by list order alone.
	 */
	private static function angleCapability(
		?array $top,
		array $capabilities
	): ?string {
		if ($capabilities === []) {
			return null;
		}
		$text = self::fold((string)($top['text'] ?? ''));
		$scores = array_fill_keys(array_keys($capabilities), 0);
		$add = static function (string $key, int $points)
			use (&$scores): void {
			if (isset($scores[$key])) {
				$scores[$key] += $points;
			}
		};
		if (preg_match('/\b(branch\w*|sucursal\w*|filial\w*)\b/', $text)) {
			$add('multi_location', 55);
			$add('transfers', 35);
		}
		if (preg_match('/\b(warehouse|almacen\w*|lagerlokal\w*)\b/', $text)) {
			$add('multi_location', 50);
			$add('real_time_movements', 20);
		}
		if (preg_match('/\b(distribu\w*|wholesale|mayorista|grossist)\b/', $text)) {
			$add('low_stock_alerts', 45);
			$add('real_time_movements', 15);
		}
		if (preg_match('/\b(catalog\w*|catalogo|katalog|sku|repuestos|reservdelar|parts)\b/', $text)) {
			$add('catalog', 30);
			$add('search', 15);
		}
		if (preg_match('/\b(retail|minorista|detaljhandel|tienda|butik)\b/', $text)) {
			$add('low_stock_alerts', 25);
			$add('catalog', 15);
		}
		if (preg_match('/\b(inventory|inventario|lager|stock)\b/', $text)) {
			$add('real_time_movements', 30);
		}
		$best = null;
		$bestScore = 0;
		foreach ($scores as $key => $score) {
			if ($score > $bestScore) {
				$bestScore = $score;
				$best = $key;
			}
		}
		return $best ?? (isset($capabilities['real_time_movements'])
			? 'real_time_movements' : array_key_first($capabilities));
	}

	/** Operator-visible angle from ranked grounded refs. */
	public static function commercialAngle(
		array $evidence,
		array $capabilities,
		string $companyName = '',
		string $language = 'en'
	): array {
		$contract = self::personalizationContract(
			$evidence, $companyName, $language
		);
		$ranked = $contract['ranked'];
		$meaningful = array_values(array_filter(
			$ranked,
			static fn ($item) => $item['meaningful']
		));
		// Prefer the highest-ranked usable evidence; when
		// the top meaningful item cannot be safely
		// rendered, try the next usable one instead of
		// producing exploratory content that validation
		// then rejects.
		$usable = array_values(array_filter(
			$ranked,
			static fn ($item) => $item['usable']
		));
		$top = $usable[0] ?? ($meaningful[0] ?? ($ranked[0] ?? null));
		$productKey = self::angleCapability($top, $capabilities);
		return [
			'evidence_ref' => $top['ref'] ?? null,
			'evidence_text' => $top['text'] ?? null,
			'evidence_relevance' => $top['relevance'] ?? 0,
			'meaningful' => $meaningful !== [],
			'meaningful_evidence_refs' =>
				$contract['meaningful_refs'],
			'usable_evidence_refs' =>
				$contract['usable_refs'],
			'unrenderable_evidence_refs' =>
				$contract['unrenderable_refs'],
			'personalization_limitation' =>
				$contract['limitation'],
			'classification' => $meaningful !== []
				? 'personalized' : 'exploratory',
			'product_ref' => $productKey === null
				? null : 'product:' . $productKey,
			'preliminary' => !empty($evidence['preliminary']),
			'limitations' => $evidence['limitations'] ?? [],
		];
	}

	/**
	 * Personalization classification of a generated draft:
	 * genuinely personalized (meaningful company fact in
	 * the body), grounded but generic, or exploratory
	 * (no meaningful evidence existed to personalize with).
	 */
	public static function personalizationClassification(
		array $context,
		array $assertions
	): string {
		$meaningfulRefs = $context['commercial_angle']
			['meaningful_evidence_refs'] ?? [];
		if ($meaningfulRefs === []) {
			return 'exploratory';
		}
		foreach ($assertions as $assertion) {
			if (($assertion['kind'] ?? '') === 'company_fact'
				&& array_intersect(
					$assertion['refs'] ?? [],
					$meaningfulRefs
				) !== []) {
				return 'personalized';
			}
		}
		return 'generic_grounded';
	}

	/** Complete material snapshot, canonicalized. */
	public static function snapshot(
		array $company,
		array $contact,
		string $language,
		?string $model = null,
		mixed $operatorConfirmation = null,
		?array $generation = null
	): array {
		$evidence = self::evidence($company);
		$context = self::context($company, $contact, $language);
		$material = [
			'company' => self::pick($company, [
				'sales_company_id', 'company_name', 'website',
				'domain', 'market', 'country', 'country_code',
				'city', 'industry', 'language', 'description',
				'source', 'source_url', 'research_status',
				'research_summary', 'research_inventory_context',
				'research_sources', 'verified_name',
				'business_activity', 'research_evidence',
				'research_model', 'identity_source',
				'manually_verified_fields', 'researched_at',
			]),
			'qualification' => self::pick($company, [
				'qualification_status', 'qualification_score',
				'qualification_level', 'qualification_reason',
				'qualified_at', 'qualification_snapshot',
				'qualification_breakdown',
				'contact_readiness_score',
				'evidence_confidence_score',
				'business_fit_score',
				'qualification_model_version',
				'contact_search_status', 'contact_searched_at',
			]),
			'contact' => self::pick($contact, [
				'sales_contact_id', 'sales_company_id',
				'first_name', 'last_name', 'job_title',
				'department', 'contact_type', 'email',
				'phone', 'whatsapp', 'contact_form_url',
				'linkedin_url', 'language', 'source_type',
				'source_url', 'verification_status',
				'confidence_score', 'relevance_score',
				'channel_provenance', 'do_not_contact',
				'is_primary',
			]),
			'evidence' => $evidence,
			'commercial_angle' => $context['commercial_angle'],
			'capabilities' => $context['product']['capabilities'],
			'language' => $language,
			'channel' => 'EMAIL',
			'product_knowledge_version' =>
				SalesProductKnowledge::VERSION,
			'product_knowledge_hash' =>
				SalesProductKnowledge::hash(),
			'operator_confirmation' =>
				self::decode($operatorConfirmation),
		];
		$snapshot = [
			'company_id' => (int)($company['sales_company_id'] ?? 0),
			'contact_id' => (int)($contact['sales_contact_id'] ?? 0),
			'recipient_email' => mb_strtolower(trim(
				(string)($contact['email'] ?? '')
			)),
			'language' => $language,
			'channel' => 'EMAIL',
			'product_knowledge_version' =>
				SalesProductKnowledge::VERSION,
			'product_knowledge_hash' =>
				SalesProductKnowledge::hash(),
			'qualification_model_version' =>
				$company['qualification_model_version'] ?? null,
			'preliminary' => $evidence['preliminary'],
			'operator_confirmation' =>
				self::decode($operatorConfirmation),
			'material' => $material,
			'model' => $model,
			// How the draft was produced (ai|template_fallback)
			// and, when the deterministic fallback covered an
			// agent failure, its controlled category. Outside
			// the material hash: it never masks context change.
			'generation' => $generation,
			'generated_at' => gmdate('Y-m-d H:i:s'),
		];
		$snapshot['hash'] = self::snapshotHash($snapshot);
		return $snapshot;
	}

	private static function pick(array $row, array $keys): array
	{
		$out = [];
		foreach ($keys as $key) {
			$value = $row[$key] ?? null;
			if (is_string($value)
				&& in_array($key, [
					'research_evidence', 'research_sources',
					'manually_verified_fields',
					'qualification_snapshot',
					'qualification_breakdown',
					'channel_provenance',
				], true)) {
				$decoded = json_decode($value, true);
				$value = is_array($decoded) ? $decoded : $value;
			}
			$out[$key] = $value;
		}
		return $out;
	}

	public static function canonicalize(mixed $value): mixed
	{
		if (!is_array($value)) {
			return $value;
		}
		$isList = array_is_list($value);
		$out = [];
		foreach ($value as $key => $item) {
			$out[$key] = self::canonicalize($item);
		}
		if (!$isList) {
			ksort($out);
		}
		return $out;
	}

	/**
	 * Material snapshot hash. The operator confirmation is
	 * deliberately excluded: adding the explicit approval
	 * confirmation to an otherwise unchanged draft must
	 * not change the material hash, and a missing
	 * confirmation must never make a draft stale. The
	 * confirmation is bound separately by approvalHash().
	 */
	public static function snapshotHash(array $snapshot): string
	{
		$material = $snapshot['material'] ?? $snapshot;
		if (!isset($snapshot['material'])) {
			unset($material['hash'], $material['generated_at'],
				$material['model']);
		}
		unset($material['operator_confirmation']);
		return hash(
			'sha256',
			json_encode(self::canonicalize($material)) ?: ''
		);
	}

	/** Material context with the confirmation removed. */
	private static function materialWithoutConfirmation(
		array $snapshot
	): array {
		$material = is_array($snapshot['material'] ?? null)
			? $snapshot['material'] : [];
		unset($material['operator_confirmation']);
		return $material;
	}

	/**
	 * Material staleness only: identity/recipient changes
	 * and genuine material-context changes since the draft
	 * snapshot was taken. A missing operator confirmation
	 * is NOT staleness, and recipient ineligibility
	 * (suppression, do-not-contact, rejected, unverified
	 * channel) is reported separately by reviewState() as
	 * blocked reasons, never folded into staleness. The
	 * confirmation is excluded from the material comparison
	 * so confirming at approval cannot hide, or fabricate,
	 * a material change. Legacy snapshots whose stored hash
	 * still covered the confirmation compare equal here
	 * because the material arrays themselves are compared.
	 *
	 * @return string[]
	 */
	public static function staleReasons(
		array $snapshot,
		array $company,
		array $contact
	): array {
		if (empty($snapshot['material'])
			|| !is_array($snapshot['material'])) {
			return ['missing_snapshot'];
		}
		$reasons = [];
		if ((int)($snapshot['company_id'] ?? 0)
			!== (int)($company['sales_company_id'] ?? 0)) {
			$reasons[] = 'company_changed';
		}
		if ((int)($snapshot['contact_id'] ?? 0)
			!== (int)($contact['sales_contact_id'] ?? 0)) {
			$reasons[] = 'recipient_changed';
		}
		if ((string)($snapshot['recipient_email'] ?? '')
			!== mb_strtolower(trim(
				(string)($contact['email'] ?? '')
			))) {
			$reasons[] = 'recipient_email_changed';
		}
		$current = self::snapshot(
			$company,
			$contact,
			(string)($snapshot['language'] ?? 'en')
		);
		$oldMaterial = self::materialWithoutConfirmation(
			$snapshot
		);
		$currentMaterial =
			self::materialWithoutConfirmation($current);
		if (self::canonicalize($oldMaterial)
			!== self::canonicalize($currentMaterial)) {
			$reasons[] = 'material_context_changed';
			foreach ([
				'company' => 'research_or_identity_changed',
				'qualification' => 'qualification_changed',
				'contact' => 'contact_changed',
				'evidence' => 'evidence_changed',
				'capabilities' => 'product_knowledge_changed',
			] as $key => $reason) {
				if (self::canonicalize($oldMaterial[$key] ?? null)
					!== self::canonicalize(
						$currentMaterial[$key] ?? null
					)) {
					$reasons[] = $reason;
				}
			}
		}
		return array_values(array_unique($reasons));
	}

	/**
	 * Separated review state for one outreach draft:
	 * generation eligibility, recipient blocked reasons,
	 * material staleness and communication confirmation
	 * are independent dimensions and are never conflated.
	 * Approval always needs a fresh explicit confirmation
	 * in the approval action itself; a confirmation stored
	 * by an older generation flow does not approve a draft.
	 * Sending needs the stored confirmation (bound at
	 * approval) to still be valid for the exact recipient.
	 *
	 * @param string[]|null $suppressedEmails null = lookup
	 *        unverifiable, fail closed.
	 * @return array{state:string,generation_eligible:bool,
	 *   generation_reasons:string[],blocked_reasons:string[],
	 *   stale_reasons:string[],confirmation_valid:bool,
	 *   confirmation_required:bool,pending_approval:bool,
	 *   approved:bool,eligible_for_approval:bool,
	 *   eligible_for_send:bool}
	 */
	public static function reviewState(
		array $snapshot,
		array $company,
		array $contact,
		?array $suppressedEmails = [],
		string $status = 'PENDING_APPROVAL'
	): array {
		$status = strtoupper(trim($status));
		$generation = self::generationEligibility(
			$company,
			$contact,
			$suppressedEmails
		);
		// Approval/sending are blocked by recipient
		// restrictions only. Company lead prerequisites
		// gate (re)generation, not approval of an existing
		// draft; material changes since the snapshot are
		// reported as staleness below. The dimensions stay
		// separate, as in the generation/communication
		// split.
		$blocked = self::eligibility(
			$company,
			$contact,
			$suppressedEmails,
			false,
			null,
			false
		)['reasons'];
		$stale = self::staleReasons(
			$snapshot,
			$company,
			$contact
		);
		$confirmation = $snapshot['operator_confirmation']
			?? ($snapshot['material']['operator_confirmation']
				?? null);
		$confirmationValid = self::confirmationValid(
			$confirmation,
			$company,
			$contact
		);
		$approved = $status === 'APPROVED';
		$pending = in_array($status, [
			'PENDING_APPROVAL', 'DRAFT',
		], true);
		$confirmationRequired = $pending
			|| ($approved && !$confirmationValid);
		$state = 'pending_approval';
		if ($blocked !== []) {
			$state = 'blocked';
		} elseif ($stale !== []) {
			$state = 'stale';
		} elseif ($approved && $confirmationValid) {
			$state = 'approved';
		} elseif ($confirmationRequired) {
			$state = 'confirmation_required';
		} elseif ($approved) {
			$state = 'approved';
		}
		return [
			'state' => $state,
			'generation_eligible' => $generation['eligible'],
			'generation_reasons' => $generation['reasons'],
			'blocked_reasons' => $blocked,
			'stale_reasons' => $stale,
			'confirmation_valid' => $confirmationValid,
			'confirmation_required' => $confirmationRequired,
			'pending_approval' => $pending,
			'approved' => $approved,
			'eligible_for_approval' => $pending
				&& $blocked === [] && $stale === [],
			'eligible_for_send' => $approved
				&& $blocked === [] && $stale === []
				&& $confirmationValid,
		];
	}

	/** Exact approval binding hash. */
	public static function approvalHash(
		array $message,
		array $snapshot
	): string {
		$binding = [
			'company_id' => (int)($snapshot['company_id'] ?? 0),
			'contact_id' => (int)(
				$message['outreach_recipient_contact_id']
				?? $snapshot['contact_id'] ?? 0
			),
			'recipient_email' =>
				$snapshot['recipient_email'] ?? null,
			'channel' => $snapshot['channel'] ?? 'EMAIL',
			'subject' => trim((string)($message['subject'] ?? '')),
			'body' => trim((string)($message['message'] ?? '')),
			'snapshot_hash' => $snapshot['hash'] ?? null,
			'operator_confirmation' =>
				$snapshot['operator_confirmation'] ?? null,
		];
		// Phase 5C-1: a follow-up approval is also bound
		// to its exact sequence step and anchor message.
		// INITIAL hashes are unchanged (no follow_up key).
		if (is_array($snapshot['follow_up'] ?? null)) {
			$binding['follow_up'] = [
				'step' => (int)(
					$snapshot['follow_up']['step'] ?? 0
				),
				'anchor_message_id' => (int)(
					$snapshot['follow_up']
						['anchor_message_id'] ?? 0
				),
				'policy_version' =>
					$snapshot['follow_up']['policy_version']
					?? null,
			];
		}
		return hash(
			'sha256',
			json_encode(self::canonicalize($binding)) ?: ''
		);
	}

	private static function fold(string $text): string
	{
		$text = mb_strtolower(trim($text));
		$text = strtr($text, [
			'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o',
			'ú' => 'u', 'ü' => 'u', 'ñ' => 'n', 'å' => 'a',
			'ä' => 'a', 'ö' => 'o',
		]);
		return trim((string)preg_replace(
			'/[^a-z0-9]+/u',
			' ',
			$text
		));
	}

	/** @return string[] significant folded tokens */
	private static function tokens(string $text): array
	{
		$stop = array_flip([
			'the','and','for','with','from','that','this','your',
			'you','our','are','is','in','on','of','to','a','an',
			'de','la','el','los','las','un','una','para','con',
			'por','en','y','su','sus','es','al','del','que',
			'och','for','med','fran','att','det','den','en','ett',
			'i','pa','av','till','som','ar','er','ert','era',
			'allstockcontrol','hola','hello','hej','gracias',
			'thanks','tack','saludos','regards','vanliga',
			'halsningar','equipo','team','teamets','ofrece','offers','erbjuder','gestiona','manages','hanterar','tiene','has','har','fisico','physical','fysiskt','vimos','saw','sag','desde','fran','que','att','that','trabaja','arbetar','works','inom','opera','operates',
		]);
		$out = [];
		foreach (explode(' ', self::fold($text)) as $token) {
			if ($token === '' || isset($stop[$token])
				|| mb_strlen($token) < 3) {
				continue;
			}
			$out[$token] = true;
		}
		return array_keys($out);
	}

	private static function assertionSupported(
		string $assertion,
		string $supportText,
		string $kind,
		array $refs = []
	): bool {
		// Canonical product wording is grounded by definition;
		// check it before lexical matching against the English
		// capability description, which ES/SV wording cannot pass.
		if ($kind === 'product_capability') {
			foreach ($refs as $ref) {
				if (!str_starts_with((string)$ref, 'product:')) {
					continue;
				}
				$key = substr((string)$ref, 8);
				foreach (['es', 'en', 'sv'] as $lang) {
					if (self::fold($assertion) === self::fold(
						SalesProductKnowledge::capabilityText($key, $lang)
					)) {
						return true;
					}
				}
			}
			return false; // only canonical grounded wording
		}
		$assertionTokens = self::tokens($assertion);
		if ($assertionTokens === []) {
			return false;
		}
		$support = array_flip(self::tokens($supportText));
		// Conservative synonyms for capability wording only.
		$synonyms = [
			'inventario' => 'inventory', 'lager' => 'inventory',
			'existencias' => 'stock', 'lagerstatus' => 'stock',
			'sucursales' => 'branch', 'filialer' => 'branch',
			'almacenes' => 'warehouse', 'lagerlokaler' => 'warehouse',
			'movimientos' => 'movements', 'rorelser' => 'movements',
			'transferencias' => 'transfer', 'overforingar' => 'transfer',
			'alertas' => 'alerts', 'varningar' => 'alerts',
			'catalogo' => 'catalog', 'katalog' => 'catalog',
			'productos' => 'product', 'produkter' => 'product',
			'ubicaciones' => 'location', 'platser' => 'location',
			'tiempo' => 'time', 'realtid' => 'time',
			'real' => 'time', 'niveles' => 'levels',
			'nivaer' => 'levels', 'minimos' => 'minimum',
			'miniminivaer' => 'minimum', 'distribuye'=>'distributes','distribution'=>'distributes','distribucion'=>'distributes','distribuidor'=>'distributes','distribuidora'=>'distributes','distribuerar'=>'distributes','grossist'=>'wholesale','mayorista'=>'wholesale','repuestos'=>'parts','reservdelar'=>'parts','automotriz'=>'automotive','automotrices'=>'automotive','fordon'=>'automotive','almacen'=>'warehouse','lagerlokal'=>'warehouse','sucursal'=>'branch','filial'=>'branch','butik'=>'branch','tienda'=>'retail','detaljhandel'=>'retail','importador'=>'importer','importor'=>'importer','trabaja'=>'works','comercio'=>'retail','minorista'=>'retail','importacion'=>'importer','import'=>'importer','branches'=>'branch','mayor'=>'wholesale','grossistled'=>'wholesale','warehouses'=>'warehouse','locations'=>'location','ubicacion'=>'location','importing'=>'importer','opera'=>'operates','operates'=>'operates','arbetar'=>'works','vimos'=>'saw','sag'=>'saw','vende'=>'sells','venden'=>'sells','venta'=>'sells','ventas'=>'sells','saljer'=>'sells','forsaljning'=>'sells','vehiculos'=>'automotive','vehiculo'=>'automotive','piezas'=>'parts','accesorios'=>'accessories',
		];
		// Support tokens also count under their normalized
		// synonym form (e.g. evidence "distribution" supports
		// the paraphrase verb "distributes").
		foreach (array_keys($support) as $supportToken) {
			if (isset($synonyms[$supportToken])) {
				$support[$synonyms[$supportToken]] = true;
			}
		}
		$matched = 0;
		foreach ($assertionTokens as $token) {
			$normalized = $synonyms[$token] ?? $token;
			if (isset($support[$token])
				|| isset($support[$normalized])) {
				$matched++;
			}
		}
		// Complete assertion: every significant token must
		// be supported; lexical overlap alone is not enough.
		if ($matched !== count($assertionTokens)) return false;
		$neg = '/\\b(no|not|never|nunca|jamas|aldrig|inte|sin|utan)\\b/iu';
		if ((bool)preg_match($neg,$assertion) !== (bool)preg_match($neg,$supportText)) return false;
		// Reversed/materially reordered company claims:
		// supported token positions must not go backwards,
		// except constrained paraphrases (Vimos/We saw/Vi såg).
		if (!preg_match('/^(vimos|we saw|vi sag)\\b/iu', self::fold($assertion))) {
			$supportTokens=self::tokens($supportText); $pos=[];
			foreach($supportTokens as $i=>$t){$pos[$t]??=$i;$pos[$synonyms[$t]??$t]??=$i;}
			$last=-1; foreach($assertionTokens as $t){$n=$synonyms[$t]??$t;$cur=$pos[$t]??$pos[$n]??null; if($cur!==null && $cur<$last) return false; if($cur!==null)$last=$cur;}
		}
		return true;
	}

	/**
	 * Validate structured AI output. Every personalized
	 * assertion must appear verbatim in the message and be
	 * lexically supported by its referenced evidence or
	 * product capability. Unmapped factual sentences fail.
	 *
	 * @return array{valid:bool,errors:string[],claim_refs:array,assertions:array}
	 */
	public static function validateDraft(
		array $generated,
		array $context
	): array {
		$errors = self::validateContent(
			(string)($generated['subject'] ?? ''),
			(string)($generated['message'] ?? '')
		);
		$subject = trim((string)($generated['subject'] ?? ''));
		$message = trim((string)($generated['message'] ?? ''));
		$refsById = [];
		foreach (['confirmed', 'inferred'] as $bucket) {
			foreach ($context['evidence'][$bucket] ?? [] as $item) {
				$refsById[$item['ref']] = [
					'text' => (string)$item['text'],
					'bucket' => $bucket,
					'source_ids' => $item['source_ids'] ?? [],
				];
			}
		}
		foreach (($context['product']['capabilities'] ?? [])
			as $key => $description) {
			$refsById['product:' . $key] = [
				'text' => (string)$description,
				'bucket' => 'product',
				'source_ids' => [],
			];
		}
		$assertions = $generated['assertions'] ?? null;
		if (!is_array($assertions) || $assertions === []) {
			$errors[] = 'missing_assertions';
			$assertions = [];
		}
		$cleanAssertions = [];
		$cleanRefs = [];
		$normalizedMessage = self::fold($message);
		foreach ($assertions as $assertion) {
			if (!is_array($assertion)) {
				$errors[] = 'invalid_assertion';
				continue;
			}
			$text = trim((string)($assertion['text'] ?? ''));
			$kind = trim((string)($assertion['kind'] ?? ''));
			$refs = $assertion['refs'] ?? [];
			if ($text === '' || !is_array($refs) || $refs === []
				|| !in_array($kind, [
					'company_fact', 'product_capability',
					'opportunity',
				], true)) {
				$errors[] = 'invalid_assertion';
				continue;
			}
			if (!str_contains(
				$normalizedMessage,
				self::fold($text)
			)) {
				$errors[] = 'assertion_not_in_message';
			}
			$support = (string)($context['company']['name'] ?? '');
			foreach ($refs as $ref) {
				$ref = trim((string)$ref);
				if (!isset($refsById[$ref])) {
					$errors[] = 'unknown_claim_ref';
					continue;
				}
				$bucket = $refsById[$ref]['bucket'];
				if ($kind === 'company_fact'
					&& $bucket !== 'confirmed') {
					$errors[] = 'unverified_company_fact';
				}
				if ($kind === 'product_capability'
					&& $bucket !== 'product') {
					$errors[] = 'invalid_product_ref';
				}
				$support .= ' ' . $refsById[$ref]['text'];
				$cleanRefs[] = $ref;
			}
			if (!self::assertionSupported($text, $support, $kind, $refs)) {
				$errors[] = 'unsupported_assertion';
			}
			if ($kind === 'opportunity'
				&& !preg_match(
					'/(podr[ií]a|quiz[aá]s|tal vez|might|may|could|'
					. 'kanske|skulle kunna|potencial|potential)/iu',
					$text
				)) {
				$errors[] = 'opportunity_not_exploratory';
			}
			$cleanAssertions[] = [
				'text' => $text,
				'kind' => $kind,
				'refs' => array_values(array_unique(array_map(
					static fn ($r) => trim((string)$r),
					$refs
				))),
			];
		}
		// Legacy claim_refs, when present, must agree.
		foreach (($generated['claim_refs'] ?? []) as $ref) {
			if (!isset($refsById[trim((string)$ref)])) {
				$errors[] = 'unknown_claim_ref';
			}
		}
		if ($cleanRefs === []) {
			$errors[] = 'missing_claim_refs';
		}
		// Mandatory meaningful personalization: when usable
		// confirmed business evidence exists, the body must
		// carry at least one company-specific factual
		// assertion grounded in that evidence. A company
		// name in the subject, greeting or body alone does
		// not satisfy it. Without meaningful evidence the
		// draft is exploratory and no fact is fabricated.
		$meaningfulRefs = $context['commercial_angle']
			['meaningful_evidence_refs']
			?? array_map(
				static fn ($item) => $item['ref'],
				array_filter(
					self::rankedEvidence(
						$context['evidence'] ?? [],
						(string)($context['company']['name'] ?? ''),
						(string)($context['language'] ?? 'en')
					),
					static fn ($item) => $item['meaningful']
				)
			);
		if ($meaningfulRefs !== []) {
			$companyTokens = array_flip(self::tokens(
				(string)($context['company']['name'] ?? '')
			));
			$personalized = false;
			foreach ($cleanAssertions as $assertion) {
				if ($assertion['kind'] !== 'company_fact'
					|| array_intersect(
						$assertion['refs'],
						$meaningfulRefs
					) === []) {
					continue;
				}
				$specific = array_filter(
					self::tokens($assertion['text']),
					static fn ($t) => !isset($companyTokens[$t])
				);
				if (count($specific) >= 2) {
					$personalized = true;
				}
			}
			if (!$personalized) {
				$errors[] = 'missing_meaningful_personalization';
				// Meaningful evidence exists but none of it
				// can be rendered into a safe factual
				// statement: report the explicit
				// limitation instead of silently
				// downgrading to exploratory content.
				$limitation = $context['commercial_angle']
					['personalization_limitation'] ?? null;
				if (is_string($limitation)
					&& $limitation !== '') {
					$errors[] = $limitation;
				}
			}
		}
		$hasProduct = false;
		foreach ($cleanAssertions as $assertion) {
			if ($assertion['kind'] === 'product_capability') {
				$hasProduct = true;
			}
		}
		if (!$hasProduct) {
			$errors[] = 'missing_product_capability';
		}
		// Every sentence carrying factual/commercial terms
		// must be an assertion, greeting, CTA, opt-out or
		// signature. This is not blacklist-only validation.
		$assertionFolded = array_map(
			static fn ($a) => self::fold($a['text']),
			$cleanAssertions
		);
		$sentences = preg_split(
			'/(?<=[.!?])\s+|\n+/u',
			$message
		) ?: [];
		foreach ($sentences as $sentence) {
			$sentence = trim($sentence);
			if ($sentence === '') {
				continue;
			}
			$folded = self::fold($sentence);
			$mapped = false;
			foreach ($assertionFolded as $assertionText) {
				if (str_contains($folded, $assertionText)
					|| str_contains($assertionText, $folded)) {
					$mapped = true;
					break;
				}
			}
			if ($mapped) {
				continue;
			}
			// Deterministic follow-up reference (5C-1):
			// the exact previous subject/date quoted by
			// SalesFollowUpPolicy, and the final-step
			// closing. Anchored shapes only, so an edit
			// cannot smuggle a factual claim into the
			// reference sentence.
			if (preg_match(
				'/^(le escribo de nuevo en relaci[oó]n con '
				. 'mi correo anterior( del \d{4}-\d{2}-\d{2})?'
				. '( \(«[^»]{1,200}»\))? sobre '
				. 'allstockcontrol\.|i am writing again in '
				. 'relation to my previous email'
				. '( of \d{4}-\d{2}-\d{2})?'
				. '( \("[^"]{1,200}"\))? about '
				. 'allstockcontrol\.|jag skriver igen med '
				. 'anledning av mitt tidigare mejl'
				. '( den \d{4}-\d{2}-\d{2})?'
				. '( \("[^"]{1,200}"\))? om '
				. 'allstockcontrol\.|este es mi [uú]ltimo '
				. 'correo de seguimiento sobre este tema\.|'
				. 'this is my last follow-up email on this '
				. 'topic\.|detta är mitt sista '
				. 'uppföljningsmejl i detta ämne\.)$/iu',
				$sentence
			)) {
				continue;
			}
			$withoutBrand = str_ireplace(
				'AllStockControl', '', $sentence
			);
			if (preg_match(
				'/(hola|hello|hej|gracias|thanks|tack|saludos|'
				. 'regards|halsningar|allstockcontrol|'
				. 'opt.out|unsubscribe|dejar de recibir|'
				. 'avregistrera|vill inte ta emot|'
				. 'le gustaria|would you|skulle det|'
				. 'conversar|chat|prata|relevante|relevant|'
				. 'interesa|interesaria|interest|intressant|exploratoria|exploratory|utforskande|presentarle|presentera|introduce|'
				. 'escribo|writing|skriver|contacto|contact)/iu',
				$sentence
			) && !preg_match(
				'/(inventario|inventory|lager|stock|almacen|'
				. 'warehouse|sucursal|branch|distribu|'
				. 'producto|product|repuesto|catalog)/iu',
				$withoutBrand
			)) {
				continue;
			}
			if (preg_match(
				'/(inventario|inventory|lager|stock|almacen|'
				. 'warehouse|sucursal|branch|distribu|'
				. 'producto|product|repuesto|catalog|'
				. 'empresa|company|foretag|negocio|business)/iu',
				$withoutBrand
			)) {
				$errors[] = 'unmapped_factual_sentence';
			}
		}
		$subjectAllowed = array_flip(array_merge(self::tokens((string)($context['company']['name']??'')), ['allstockcontrol','para','for','inventario','inventory','lager','stock','conversacion','conversation','samtal','control','gestion','hantering','management','disponible','available','tillganglig','lagerkontroll']));
		foreach (self::tokens($subject) as $t) if (!isset($subjectAllowed[$t])) $errors[]='unsupported_subject_claim';
		$lang=(string)($context['language']??'en');
		$foreign=['es'=>'/(track inventory|would you|opt out|hello|distributes .* from a warehouse|registrerar lager)/iu','en'=>'/(hola|saludos|dejaremos de escribir|hej|vanliga halsningar|avregistrera|distribuye .* almacen)/iu','sv'=>'/(hello|would you|opt out|hola|saludos|dejaremos|distributes .* warehouse|distribuye)/iu'];
		if (isset($foreign[$lang]) && preg_match($foreign[$lang],$message)) $errors[]='mixed_language';
		return [
			'valid' => $errors === [],
			'errors' => array_values(array_unique($errors)),
			'claim_refs' => array_values(array_unique($cleanRefs)),
			'assertions' => $cleanAssertions,
		];
	}

	/** Content rules also applied to manual edits. */
	public static function validateContent(
		string $subject,
		string $message
	): array {
		$errors = [];
		$subject = trim($subject);
		$message = trim($message);
		if ($subject === '' || mb_strlen($subject) > 140) {
			$errors[] = 'invalid_subject';
		}
		if ($message === '' || mb_strlen($message) > 2500) {
			$errors[] = 'invalid_message';
		}
		if (count(preg_split('/\s+/u', $message) ?: []) > 220) {
			$errors[] = 'message_too_long';
		}
		foreach (self::FORBIDDEN_PATTERNS as $pattern) {
			if (preg_match($pattern, $subject . "\n" . $message)) {
				$errors[] = 'unsupported_or_invented_claim';
				break;
			}
		}
		if (preg_match('/\[[^\]]+\]|<[^>]+>/u', $message)) {
			$errors[] = 'placeholder_or_html';
		}
		if (self::looksLikeInjection($subject . "\n" . $message)) {
			$errors[] = 'prompt_injection_content';
		}
		// Low-pressure interest-based CTA only: proposing
		// or scheduling a call/meeting is not part of the
		// configured outreach strategy.
		if (preg_match(
			'/(conversaci[oó]n breve|brief conversation|kort samtal'
			. '|llamada|agendar|programar una|reuni[oó]n'
			. '|schedule a (call|meeting)|book a (call|meeting)'
			. '|boka (ett )?(samtal|m[oö]te)|ringa upp)/iu',
			$message
		)) {
			$errors[] = 'call_cta_not_allowed';
		}
		if (!preg_match(
			'/(opt.out|unsubscribe|no (quiero|deseo|desea|quiere) recibir'
			. '|dejar de recibir|dejaremos de escribir'
			. '|avregistrera|vill inte ta emot)/iu',
			$message
		)) {
			$errors[] = 'missing_opt_out';
		}
		return array_values(array_unique($errors));
	}

	/**
	 * Deterministic constrained-template fallback. Used
	 * only when AI output cannot be grounded; assertions
	 * quote verified evidence / product capability text.
	 * The opening personalizes from the highest-ranked
	 * meaningful evidence; without meaningful evidence the
	 * draft is explicitly exploratory and fabricates no
	 * company fact. CTA is interest-based, never a call.
	 */
	public static function templateDraft(array $context): array
	{
		$language = (string)($context['language'] ?? 'en');
		$lang = in_array($language, ['es', 'en', 'sv'], true)
			? $language : 'en';
		$companyNameForEvidence = trim((string)(
			$context['company']['name'] ?? ''
		));
		$contract = self::personalizationContract(
			$context['evidence'] ?? [],
			$companyNameForEvidence,
			$lang
		);
		$ranked = $contract['ranked'];
		$meaningful = array_values(array_filter(
			$ranked,
			static fn ($item) => $item['meaningful']
		));
		// Try every meaningful item in ranked order: the
		// first usable (safely renderable) one personalizes
		// the draft, not only the highest-ranked one.
		$top = null;
		foreach ($meaningful as $item) {
			if ($item['usable']) {
				$top = $item;
				break;
			}
		}
		$capabilities = $context['product']['capabilities'] ?? [];
		$angleKey = $context['commercial_angle']['product_ref'] ?? null;
		$productKey = is_string($angleKey)
			&& str_starts_with($angleKey, 'product:')
			? substr($angleKey, 8) : array_key_first($capabilities);
		if ($productKey === null
			|| !isset($capabilities[$productKey])) {
			$productKey = array_key_first($capabilities);
		}
		$companyName = trim((string)(
			$context['company']['name'] ?? ''
		));
		$contactName = $context['contact']['name'] ?? null;
		$department = $context['contact']['department'] ?? null;
		$assertions = [];
		$lines = [];
		$evidenceSentence = $top['renderable_sentence'] ?? null;
		$greeting = self::greeting(
			$lang, $contactName, $department
		);
		$lines[] = $greeting;
		if ($evidenceSentence !== null) {
			$lines[] = $evidenceSentence;
			$assertions[] = [
				'text' => $evidenceSentence,
				'kind' => 'company_fact',
				'refs' => [$top['ref']],
			];
		} else {
			$lines[] = [
				'es' => 'Le escribimos de forma exploratoria '
					. 'para presentarle AllStockControl.',
				'en' => 'We are writing on an exploratory '
					. 'basis to introduce AllStockControl.',
				'sv' => 'Vi skriver i utforskande syfte för '
					. 'att presentera AllStockControl.',
			][$lang];
		}
		if ($productKey !== null) {
			$text = SalesProductKnowledge::capabilityText(
				$productKey, $lang
			);
			$lines[] = $text;
			$assertions[] = [
				'text' => $text,
				'kind' => 'product_capability',
				'refs' => ['product:' . $productKey],
			];
		}
		$lines[] = [
			'es' => '¿Le interesaría recibir más información '
				. 'sobre cómo funciona?',
			'en' => 'Would you be interested in receiving '
				. 'more information about how it works?',
			'sv' => 'Skulle det vara intressant att få mer '
				. 'information om hur det fungerar?',
		][$lang];
		$lines[] = [
			'es' => "Saludos,\nEquipo de AllStockControl",
			'en' => "Regards,\nThe AllStockControl team",
			'sv' => "Vänliga hälsningar,\nTeamet på AllStockControl",
		][$lang];
		$lines[] = [
			'es' => 'Si no desea recibir estos correos, '
				. 'responda y dejaremos de escribir.',
			'en' => 'If you prefer to opt out, reply and '
				. 'we will unsubscribe you.',
			'sv' => 'Om ni inte vill ta emot dessa mejl, '
				. 'svara så avregistrerar vi er.',
		][$lang];
		$subject = [
			'es' => 'Control de inventario para ' . $companyName,
			'en' => 'Inventory control for ' . $companyName,
			'sv' => 'Lagerkontroll för ' . $companyName,
		][$lang];
		$refs = [];
		foreach ($assertions as $assertion) {
			$refs = array_merge($refs, $assertion['refs']);
		}
		return [
			'subject' => $subject,
			'message' => implode("\n\n", $lines),
			'model' => 'template-fallback-v2',
			'assertions' => $assertions,
			'claim_refs' => array_values(array_unique($refs)),
			'personalization' =>
				self::personalizationClassification(
					$context, $assertions
				),
			'personalization_limitation' =>
				$contract['limitation'],
			'usable_evidence_refs' =>
				$contract['usable_refs'],
		];
	}

	/** Named/departmental greeting; never invented identity. */
	private static function greeting(
		string $lang,
		?string $contactName,
		?string $department
	): string {
		$hello = ['es' => 'Hola', 'en' => 'Hello', 'sv' => 'Hej'][$lang];
		if ($contactName !== null
			&& trim($contactName) !== '') {
			return $hello . ' ' . trim($contactName) . ',';
		}
		$departments = [
			'sales' => ['es' => 'equipo de ventas',
				'en' => 'sales team',
				'sv' => 'försäljningsteamet'],
			'ventas' => ['es' => 'equipo de ventas',
				'en' => 'sales team',
				'sv' => 'försäljningsteamet'],
			'operations' => ['es' => 'equipo de operaciones',
				'en' => 'operations team',
				'sv' => 'driftteamet'],
			'operaciones' => ['es' => 'equipo de operaciones',
				'en' => 'operations team',
				'sv' => 'driftteamet'],
			'purchasing' => ['es' => 'equipo de compras',
				'en' => 'purchasing team',
				'sv' => 'inköpsteamet'],
			'compras' => ['es' => 'equipo de compras',
				'en' => 'purchasing team',
				'sv' => 'inköpsteamet'],
		];
		$key = self::fold((string)($department ?? ''));
		if (isset($departments[$key])) {
			return $hello . ' ' . $departments[$key][$lang] . ',';
		}
		return $hello . ',';
	}

	/**
	 * Company-specific opening composed only from traits
	 * present in the ranked evidence item. Returns null
	 * when no trait can be phrased in the draft language,
	 * so the caller falls back to exploratory wording
	 * instead of fabricating personalization.
	 */
	private static function evidenceSentence(
		array $item,
		string $companyName,
		string $lang
	): ?string {
		$text = self::fold((string)($item['text'] ?? ''));
		$has = static fn (string $pattern): bool =>
			(bool)preg_match($pattern, $text);
		// Negated evidence cannot be rendered as an
		// affirmative factual statement; preserve the
		// negation by refusing to phrase it here. Other
		// usable evidence is tried instead, and when
		// none exists the limitation is explicit.
		if ($has('/\b(no|not|never|nunca|jamas|aldrig|inte|sin|utan)\b/')) {
			return null;
		}
		$distribution = $has('/\b(distribu\w*)\b/');
		$wholesale = $has(
			'/\b(wholesale|mayorista|grossist)\b'
			. '|\bal por mayor\b|\bpor mayor\b/'
		);
		$sales = $has(
			'/\b(venta|ventas|vende|venden|sales|sell\w*'
			. '|forsaljning|saljer)\b/'
		);
		$autoParts = $has(
			'/\b(automotive|automotriz\w*|repuestos|reservdelar'
			. '|piezas|accesorios)\b/'
		);
		$vehicleParts = $autoParts && $has(
			'/\b(vehiculos|vehiculo|motor|automotive'
			. '|automotriz\w*|fordon)\b/'
		);
		$warehouse = $has('/\b(warehouse|almacen\w*|lagerlokal\w*)\b/');
		$branches = $has('/\b(branch\w*|sucursal\w*|filial\w*)\b/');
		$retail = $has('/\b(retail|minorista|detaljhandel|tienda|butik)\b/');
		$import = $has('/\b(import\w*)\b/');
		$catalog = $has('/\b(catalog\w*|catalogo|katalog|sku)\b/');
		$products = $has('/\b(products?|productos|produkter)\b/');
		$inventory = $has('/\b(inventory|inventario|lager|stock)\b/');
		$traits = [];
		if ($distribution) {
			$traits[] = [
				'es' => 'distribuye'
					. ($wholesale ? ' al por mayor' : '')
					. ($autoParts ? ' repuestos automotrices' : ''),
				'en' => 'distributes'
					. ($wholesale ? ' wholesale' : '')
					. ($autoParts ? ' automotive parts' : ''),
				'sv' => 'distribuerar'
					. ($wholesale ? ' i grossistled' : '')
					. ($autoParts ? ' reservdelar till fordon' : ''),
			][$lang];
		} elseif ($wholesale && $autoParts) {
			// Real production wording, e.g. Rodasi:
			// "venta al por mayor de repuestos, piezas y
			// accesorios de vehículos de motor" is
			// wholesale sales of vehicle parts, phrased
			// only with traits present in the evidence.
			$traits[] = [
				'es' => 'vende al por mayor repuestos'
					. ($vehicleParts
						? ' y accesorios de vehículos' : ''),
				'en' => 'sells wholesale automotive parts',
				'sv' => 'säljer reservdelar till fordon'
					. ' i grossistled',
			][$lang];
		} elseif ($sales && $autoParts) {
			$traits[] = [
				'es' => 'vende repuestos'
					. ($vehicleParts
						? ' y accesorios de vehículos' : ''),
				'en' => 'sells automotive parts',
				'sv' => 'säljer reservdelar till fordon',
			][$lang];
		} elseif ($autoParts) {
			$traits[] = [
				'es' => 'trabaja con repuestos'
					. ($vehicleParts ? ' de vehículos' : ''),
				'en' => 'works with automotive parts',
				'sv' => 'arbetar med reservdelar till fordon',
			][$lang];
		} elseif ($retail) {
			$traits[] = [
				'es' => 'trabaja en comercio minorista',
				'en' => 'works in retail',
				'sv' => 'arbetar inom detaljhandel',
			][$lang];
		} elseif ($import) {
			$traits[] = [
				'es' => 'trabaja en importación',
				'en' => 'works in importing',
				'sv' => 'arbetar med import',
			][$lang];
		} elseif ($catalog || $products) {
			$traits[] = [
				'es' => 'ofrece un catálogo de productos',
				'en' => 'offers a product catalog',
				'sv' => 'erbjuder en produktkatalog',
			][$lang];
		} elseif ($inventory) {
			$traits[] = [
				'es' => 'gestiona inventario físico',
				'en' => 'manages physical inventory',
				'sv' => 'hanterar fysiskt lager',
			][$lang];
		}
		if ($warehouse) {
			$traits[] = [
				'es' => 'opera desde un almacén',
				'en' => 'operates from a warehouse',
				'sv' => 'arbetar från en lagerlokal',
			][$lang];
		}
		if ($branches) {
			$traits[] = [
				'es' => 'tiene sucursales',
				'en' => 'has branches',
				'sv' => 'har filialer',
			][$lang];
		}
		if ($traits === []) {
			return null;
		}
		$prefix = [
			'es' => 'Vimos que ',
			'en' => 'We saw that ',
			'sv' => 'Vi såg att ',
		][$lang];
		$joiner = ['es' => ' y ', 'en' => ' and ', 'sv' => ' och '][$lang];
		return $prefix . $companyName . ' '
			. implode($joiner, $traits) . '.';
	}

}
