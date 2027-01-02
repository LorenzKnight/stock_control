<?php

namespace App\AiSales;

/**
 * Canonical deterministic commercial follow-up policy
 * (Phase 5C-1). This is the single source for the
 * sequence limits, intervals, cancellation reason codes
 * and the low-pressure ES/EN/SV templates. No AI is
 * involved: a due follow-up only ever prepares an
 * editable PENDING_APPROVAL draft; approval and sending
 * always require the explicit human actions that
 * already exist for outreach.
 *
 * Intervals are calendar days counted from the real
 * successful outbound send (sent_at with SMTP
 * acceptance evidence), never from draft creation,
 * approval or the scheduled time. All arithmetic is
 * UTC: anchor timestamps are interpreted as UTC, which
 * matches how completeSend() persists sent_at /
 * smtp_accepted_at on the production host, and due_at
 * is stored as TIMESTAMPTZ.
 */
final class SalesFollowUpPolicy
{
	public const VERSION = 'follow-up-v1';

	/** Maximum follow-ups per sequence. */
	public const MAX_STEPS = 2;

	/** Calendar days from the initial send to step 1. */
	public const FIRST_INTERVAL_DAYS = 5;

	/** Calendar days from a sent follow-up to the next. */
	public const NEXT_INTERVAL_DAYS = 7;

	/** Template model marker persisted on the draft. */
	public const TEMPLATE_MODEL = 'follow-up-template-v1';

	/**
	 * Cancellation / ineligibility reason codes. These
	 * are stable machine codes persisted on the job and
	 * localized in the frontend; never free text.
	 *
	 * @var string[]
	 */
	public const REASONS = [
		'commercial_reply_received',
		'inbound_pending_review',
		'opt_out_hold',
		'communication_hold',
		'hard_bounce_hold',
		'soft_bounce_hold',
		'suppressed_opt_out',
		'do_not_contact',
		'conversation_closed',
		'identity_changed',
		'lead_ineligible',
		'anchor_not_sent',
		'anchor_evidence_missing',
		'send_uncertain_unresolved',
		'active_draft_conflict',
		'active_job_conflict',
		'max_steps_reached',
		'interval_not_elapsed',
		'operator_cancelled',
		'recipient_ineligible',
		'eligibility_unverifiable',
		'draft_discarded',
		'follow_up_job_missing',
		'follow_up_job_inconsistent',
		'recipient_mismatch',
		'draft_not_prepared',
		'follow_up_reference_mismatch',
		'already_sent',
	];

	/**
	 * Configurable policy values. Environment overrides
	 * are read here only, validated fail-closed to the
	 * defaults, so no interval or limit is hardcoded
	 * anywhere else.
	 *
	 * @return array{max_steps:int,first_interval_days:int,
	 *   next_interval_days:int,version:string}
	 */
	public static function config(): array
	{
		$int = static function (
			string $name,
			int $default,
			int $min,
			int $max
		): int {
			$value = $_ENV[$name] ?? getenv($name);
			if (!is_scalar($value)
				|| $value === ''
				|| !is_numeric($value)) {
				return $default;
			}
			$value = (int)$value;
			return ($value >= $min && $value <= $max)
				? $value : $default;
		};
		return [
			'max_steps' => $int(
				'AI_SALES_FOLLOW_UP_MAX_STEPS',
				self::MAX_STEPS, 1, 5
			),
			'first_interval_days' => $int(
				'AI_SALES_FOLLOW_UP_FIRST_DAYS',
				self::FIRST_INTERVAL_DAYS, 1, 90
			),
			'next_interval_days' => $int(
				'AI_SALES_FOLLOW_UP_NEXT_DAYS',
				self::NEXT_INTERVAL_DAYS, 1, 90
			),
			'version' => self::VERSION,
		];
	}

	public static function intervalDaysForStep(int $step): int
	{
		$config = self::config();
		return $step <= 1
			? $config['first_interval_days']
			: $config['next_interval_days'];
	}

	public static function maxSteps(): int
	{
		return self::config()['max_steps'];
	}

	/**
	 * Due instant (UTC) for a step anchored on a real
	 * successful send. Returns null when the anchor
	 * timestamp is missing or unparseable: an unknown
	 * send time is never replaced by an estimate.
	 */
	public static function dueAt(
		int $step,
		?string $anchorSentAtUtc
	): ?\DateTimeImmutable {
		$anchor = self::parseUtc($anchorSentAtUtc);
		if ($anchor === null || $step < 1) {
			return null;
		}
		return $anchor->modify(
			'+' . self::intervalDaysForStep($step) . ' days'
		);
	}

	public static function parseUtc(
		?string $value
	): ?\DateTimeImmutable {
		if ($value === null || trim($value) === '') {
			return null;
		}
		try {
			$parsed = new \DateTimeImmutable(
				trim($value),
				new \DateTimeZone('UTC')
			);
		} catch (\Throwable $e) {
			return null;
		}
		return $parsed->setTimezone(
			new \DateTimeZone('UTC')
		);
	}

	/**
	 * Delivery evidence for an anchor outbound message.
	 * Status alone is never enough: a legacy SENT row
	 * written without SMTP acceptance (markAsSent on
	 * non-email channels, manual status edits) must
	 * never schedule a follow-up. An approved but
	 * unsent draft is not an attempt either.
	 */
	public static function anchorHasDeliveryEvidence(
		array $anchor
	): bool {
		return ($anchor['direction'] ?? '') === 'OUTBOUND'
			&& in_array(
				$anchor['status'] ?? '',
				['SENT', 'DELIVERED'],
				true
			)
			&& trim((string)(
				$anchor['provider_message_id'] ?? ''
			)) !== ''
			&& self::parseUtc(
				$anchor['sent_at'] ?? null
			) !== null
			&& self::parseUtc(
				$anchor['smtp_accepted_at'] ?? null
			) !== null;
	}

	/**
	 * Step an anchor can schedule next, or null when the
	 * anchor kind/step cannot anchor a follow-up. The
	 * initial outreach anchors step 1; a sent follow-up
	 * step N anchors step N+1 within the policy maximum.
	 */
	public static function nextStepForAnchor(
		array $anchor
	): ?int {
		$kind = (string)($anchor['outreach_kind'] ?? '');
		if ($kind === 'INITIAL') {
			return 1;
		}
		if ($kind === 'FOLLOW_UP') {
			$step = (int)($anchor['follow_up_step'] ?? 0);
			if ($step >= 1 && $step < self::maxSteps()) {
				return $step + 1;
			}
		}
		return null;
	}

	/**
	 * Deterministic low-pressure follow-up draft,
	 * generated independently of the INITIAL template
	 * (SalesOutreachPolicy::templateDraft() is never
	 * reused here: its meaningful-personalization
	 * contract is an initial-outreach rule and made
	 * follow-up generation inherit the Phase 4
	 * missing_meaningful_personalization failure for
	 * companies whose confirmed evidence cannot be
	 * rendered as a safe factual sentence).
	 *
	 * Composition, always brief and in one language:
	 * greeting, exact reference to the previous email
	 * (UTC date + verbatim subject from the persisted
	 * anchor), one verified product capability connected
	 * to the commercial angle, a company-fact sentence
	 * only when confirmed evidence is safely renderable,
	 * low-pressure interest CTA, final-step closing only
	 * on the final step, signature and opt-out. There is
	 * no repeated exploratory introduction and no
	 * fabricated fact, problem, price, discount,
	 * commitment, urgency or placeholder. When meaningful
	 * evidence exists but none of it is safely
	 * renderable, no company fact is invented: the exact
	 * previous-email reference carries the continuity
	 * and the limitation is reported explicitly instead
	 * of failing generation or silently downgrading.
	 *
	 * @param array $context SalesOutreachPolicy::context()
	 * @param array $anchor  exact previous outbound row
	 * @return array{subject:string,message:string,
	 *   model:string,assertions:array,claim_refs:string[],
	 *   personalization:string,
	 *   personalization_limitation:?string}
	 */
	public static function templateDraft(
		array $context,
		array $anchor,
		int $step
	): array {
		$lang = self::language($context);
		$companyName = trim((string)(
			$context['company']['name'] ?? ''
		));
		$contract = SalesOutreachPolicy
			::personalizationContract(
				$context['evidence'] ?? [],
				$companyName,
				$lang
			);
		$assertions = [];
		$lines = [self::greeting($context, $lang)];
		$lines[] = self::referenceSentence(
			$lang, $anchor, $step
		);
		// Company fact only from safely renderable
		// confirmed evidence, highest-ranked usable first.
		$companyFact = null;
		foreach ($contract['ranked'] as $item) {
			if (!empty($item['meaningful'])
				&& !empty($item['usable'])
				&& ($item['renderable_sentence'] ?? null)
					!== null) {
				$companyFact = $item;
				break;
			}
		}
		if ($companyFact !== null) {
			$sentence = (string)
				$companyFact['renderable_sentence'];
			$lines[] = $sentence;
			$assertions[] = [
				'text' => $sentence,
				'kind' => 'company_fact',
				'refs' => [$companyFact['ref']],
			];
		}
		$productKey = self::productKey($context);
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
			'es' => '¿Le interesaría recibir más '
				. 'información sobre cómo funciona?',
			'en' => 'Would you be interested in '
				. 'receiving more information about '
				. 'how it works?',
			'sv' => 'Skulle det vara intressant att få '
				. 'mer information om hur det fungerar?',
		][$lang];
		if ($step >= self::maxSteps()) {
			// Final step: say so plainly, with no
			// pressure. The sequence cap makes this
			// statement true inside this system.
			$lines[] = self::finalSentence($lang);
		}
		$lines[] = [
			'es' => "Saludos,\nEquipo de AllStockControl",
			'en' => "Regards,\nThe AllStockControl team",
			'sv' => "Vänliga hälsningar,\n"
				. 'Teamet på AllStockControl',
		][$lang];
		$lines[] = [
			'es' => 'Si no desea recibir estos correos, '
				. 'responda y dejaremos de escribir.',
			'en' => 'If you prefer to opt out, reply '
				. 'and we will unsubscribe you.',
			'sv' => 'Om ni inte vill ta emot dessa '
				. 'mejl, svara så avregistrerar vi er.',
		][$lang];
		$refs = [];
		foreach ($assertions as $assertion) {
			$refs = array_merge($refs, $assertion['refs']);
		}
		return [
			'subject' => [
				'es' => 'Control de inventario para '
					. $companyName,
				'en' => 'Inventory control for '
					. $companyName,
				'sv' => 'Lagerkontroll för ' . $companyName,
			][$lang],
			'message' => implode("\n\n", $lines),
			'model' => self::TEMPLATE_MODEL,
			'assertions' => $assertions,
			'claim_refs' => array_values(
				array_unique($refs)
			),
			'personalization' => $companyFact !== null
				? 'personalized'
				: 'follow_up_reference',
			'personalization_limitation' =>
				$contract['limitation'],
			'usable_evidence_refs' =>
				$contract['usable_refs'],
		];
	}

	/**
	 * Follow-up grounding validation, bound to the exact
	 * persisted anchor. This is deliberately separate
	 * from the INITIAL validator: the previous-email
	 * reference must match this anchor's UTC date and
	 * verbatim subject (a fabricated date/subject, or a
	 * reference in another language/shape, fails), the
	 * final-step closing must be present exactly on the
	 * final step and absent otherwise, product wording
	 * must be canonical verified knowledge, and a
	 * company fact may only be a safely renderable
	 * confirmed-evidence sentence. Meaningful but
	 * unrenderable evidence does not fail follow-up
	 * validation (that INITIAL rule stays untouched for
	 * INITIAL drafts); when usable evidence exists, a
	 * grounded company fact is required. INITIAL drafts
	 * get no exemption from this shape: the INITIAL
	 * validator rejects follow-up reference sentences.
	 *
	 * @return array{valid:bool,errors:string[],
	 *   claim_refs:string[],assertions:array}
	 */
	public static function validateDraft(
		array $draft,
		array $context,
		array $anchor,
		int $step
	): array {
		$lang = self::language($context);
		$subject = trim((string)($draft['subject'] ?? ''));
		$message = trim((string)($draft['message'] ?? ''));
		$errors = SalesOutreachPolicy::validateContent(
			$subject, $message
		);
		// Exact anchor reference, exactly once.
		$reference = self::referenceSentence(
			$lang, $anchor, $step
		);
		if (substr_count($message, $reference) !== 1) {
			$errors[] = 'follow_up_reference_mismatch';
		}
		// Any other reference-shaped sentence (another
		// date, subject or language) is fabricated. The
		// exact reference is removed first so a subject
		// containing a period cannot fragment it.
		$withoutExact = str_replace(
			$reference, '', $message
		);
		foreach (self::sentences($withoutExact) as $sentence) {
			if (self::isReferenceShape($sentence)) {
				$errors[] =
					'follow_up_reference_mismatch';
			}
		}
		// Final-step closing exactly on the final step.
		$final = self::finalSentence($lang);
		$isFinal = $step >= self::maxSteps();
		if ($isFinal
			&& substr_count($message, $final) !== 1) {
			$errors[] = 'follow_up_reference_mismatch';
		}
		if (!$isFinal && str_contains($message, $final)) {
			$errors[] = 'follow_up_reference_mismatch';
		}
		foreach (self::sentences(
			str_replace($final, '', $message)
		) as $sentence) {
			if (self::isFinalShape($sentence)) {
				$errors[] =
					'follow_up_reference_mismatch';
			}
		}
		// No repeated exploratory introduction.
		if (preg_match(
			'/(de forma exploratoria|exploratory basis|'
			. 'utforskande syfte)/iu',
			$message
		)) {
			$errors[] = 'follow_up_exploratory_intro';
		}
		// Assertions: canonical product capability always;
		// company fact only when safely renderable, and
		// required when usable evidence exists.
		$companyName = trim((string)(
			$context['company']['name'] ?? ''
		));
		$contract = SalesOutreachPolicy
			::personalizationContract(
				$context['evidence'] ?? [],
				$companyName,
				$lang
			);
		$renderable = [];
		foreach ($contract['ranked'] as $item) {
			if (!empty($item['meaningful'])
				&& !empty($item['usable'])
				&& ($item['renderable_sentence'] ?? null)
					!== null) {
				$renderable[(string)$item['ref']] =
					(string)$item['renderable_sentence'];
			}
		}
		$assertions = $draft['assertions'] ?? null;
		if (!is_array($assertions) || $assertions === []) {
			$errors[] = 'missing_assertions';
			$assertions = [];
		}
		$clean = [];
		$cleanRefs = [];
		$hasProduct = false;
		$hasCompanyFact = false;
		$capabilities = $context['product']
			['capabilities'] ?? [];
		foreach ($assertions as $assertion) {
			if (!is_array($assertion)) {
				$errors[] = 'invalid_assertion';
				continue;
			}
			$text = trim((string)($assertion['text'] ?? ''));
			$kind = trim((string)($assertion['kind'] ?? ''));
			$refs = $assertion['refs'] ?? [];
			if ($text === '' || !is_array($refs)
				|| $refs === []) {
				$errors[] = 'invalid_assertion';
				continue;
			}
			if (!str_contains($message, $text)) {
				$errors[] = 'assertion_not_in_message';
			}
			if ($kind === 'product_capability') {
				$ok = false;
				foreach ($refs as $ref) {
					$ref = trim((string)$ref);
					if (str_starts_with($ref, 'product:')
						&& isset($capabilities[
							substr($ref, 8)
						])
						&& $text === SalesProductKnowledge
							::capabilityText(
								substr($ref, 8), $lang
							)) {
						$ok = true;
						$cleanRefs[] = $ref;
					}
				}
				if (!$ok) {
					$errors[] = 'unsupported_assertion';
				} else {
					$hasProduct = true;
				}
			} elseif ($kind === 'company_fact') {
				$ok = false;
				foreach ($refs as $ref) {
					$ref = trim((string)$ref);
					if (($renderable[$ref] ?? null)
						=== $text) {
						$ok = true;
						$cleanRefs[] = $ref;
					}
				}
				if (!$ok) {
					$errors[] = 'unsupported_assertion';
				} else {
					$hasCompanyFact = true;
				}
			} else {
				$errors[] = 'invalid_assertion';
				continue;
			}
			$clean[] = [
				'text' => $text,
				'kind' => $kind,
				'refs' => array_values(array_unique(
					array_map(
						static fn ($r) => trim((string)$r),
						$refs
					)
				)),
			];
		}
		if (!$hasProduct) {
			$errors[] = 'missing_product_capability';
		}
		if ($renderable !== [] && !$hasCompanyFact) {
			$errors[] = 'missing_meaningful_personalization';
		}
		// Unmapped factual sentences fail: every sentence
		// must be the exact reference/final closing, an
		// assertion, greeting, CTA, signature or opt-out.
		$remainder = str_replace(
			array_merge(
				[$reference, $final],
				array_map(
					static fn ($a) => $a['text'], $clean
				)
			),
			'',
			$message
		);
		foreach (self::sentences($remainder) as $sentence) {
			$withoutBrand = str_ireplace(
				'AllStockControl', '', $sentence
			);
			if (preg_match(
				'/(hola|hello|hej|gracias|thanks|tack|'
				. 'saludos|regards|halsningar|'
				. 'allstockcontrol|opt.out|unsubscribe|'
				. 'dejaremos de escribir|avregistrera|'
				. 'vill inte ta emot|interesaria|'
				. 'would you be interested|'
				. 'skulle det vara intressant)/iu',
				$sentence
			) && !preg_match(
				'/(inventario|inventory|lager|stock|'
				. 'almacen|warehouse|sucursal|branch|'
				. 'distribu|producto|product|repuesto|'
				. 'catalog)/iu',
				$withoutBrand
			)) {
				continue;
			}
			if (preg_match(
				'/(inventario|inventory|lager|stock|'
				. 'almacen|warehouse|sucursal|branch|'
				. 'distribu|producto|product|repuesto|'
				. 'catalog|empresa|company|foretag|'
				. 'negocio|business)/iu',
				$withoutBrand
			)) {
				$errors[] = 'unmapped_factual_sentence';
			}
		}
		// Subject may only carry the company name and
		// generic inventory wording (same bar as INITIAL).
		$allowed = array_flip(array_merge(
			self::tokens($companyName),
			['allstockcontrol', 'para', 'for',
			 'inventario', 'inventory', 'lager', 'stock',
			 'control', 'gestion', 'hantering',
			 'management', 'lagerkontroll']
		));
		foreach (self::tokens($subject) as $token) {
			if (!isset($allowed[$token])) {
				$errors[] = 'unsupported_subject_claim';
			}
		}
		$foreign = [
			'es' => '/(track inventory|would you|opt out|'
				. 'hello|registrerar lager)/iu',
			'en' => '/(hola|saludos|dejaremos de escribir|'
				. 'hej|vanliga halsningar|avregistrera)/iu',
			'sv' => '/(hello|would you|opt out|hola|'
				. 'saludos|dejaremos)/iu',
		];
		if (preg_match($foreign[$lang], $message)) {
			$errors[] = 'mixed_language';
		}
		return [
			'valid' => $errors === [],
			'errors' => array_values(array_unique($errors)),
			'claim_refs' => array_values(
				array_unique($cleanRefs)
			),
			'assertions' => $clean,
		];
	}

	/** Exact reference sentence for an anchor (public
	 *  so gates/tests bind to the same wording). */
	public static function referenceSentence(
		string $lang,
		array $anchor,
		int $step
	): string {
		$lang = in_array($lang, ['es', 'en', 'sv'], true)
			? $lang : 'en';
		$subject = trim((string)($anchor['subject'] ?? ''));
		$sentAt = self::parseUtc($anchor['sent_at'] ?? null);
		$date = $sentAt !== null
			? $sentAt->format('Y-m-d') : '';
		if ($lang === 'es') {
			return 'Le escribo de nuevo en relación con '
				. 'mi correo anterior'
				. ($date !== '' ? ' del ' . $date : '')
				. ($subject !== ''
					? ' («' . $subject . '»)'
					: '')
				. ' sobre AllStockControl.';
		}
		if ($lang === 'sv') {
			return 'Jag skriver igen med anledning av '
				. 'mitt tidigare mejl'
				. ($date !== '' ? ' den ' . $date : '')
				. ($subject !== ''
					? ' ("' . $subject . '")'
					: '')
				. ' om AllStockControl.';
		}
		return 'I am writing again in relation to my '
			. 'previous email'
			. ($date !== '' ? ' of ' . $date : '')
			. ($subject !== ''
				? ' ("' . $subject . '")'
				: '')
			. ' about AllStockControl.';
	}

	public static function finalSentence(string $lang): string
	{
		$lang = in_array($lang, ['es', 'en', 'sv'], true)
			? $lang : 'en';
		return [
			'es' => 'Este es mi último correo de '
				. 'seguimiento sobre este tema.',
			'en' => 'This is my last follow-up '
				. 'email on this topic.',
			'sv' => 'Detta är mitt sista '
				. 'uppföljningsmejl i detta ämne.',
		][$lang];
	}

	/** Reference-shaped sentence in any language. */
	public static function isReferenceShape(
		string $sentence
	): bool {
		return (bool)preg_match(
			'/^(le escribo de nuevo en relaci[oó]n con '
			. 'mi correo anterior|i am writing again in '
			. 'relation to my previous email|'
			. 'jag skriver igen med anledning av '
			. 'mitt tidigare mejl)\b/iu',
			trim($sentence)
		);
	}

	public static function isFinalShape(
		string $sentence
	): bool {
		return (bool)preg_match(
			'/^(este es mi [uú]ltimo correo de '
			. 'seguimiento|this is my last follow-up '
			. 'email|detta är mitt sista '
			. 'uppföljningsmejl)\b/iu',
			trim($sentence)
		);
	}

	private static function language(array $context): string
	{
		$language = (string)($context['language'] ?? 'en');
		return in_array($language, ['es', 'en', 'sv'], true)
			? $language : 'en';
	}

	private static function productKey(array $context): ?string
	{
		$capabilities = $context['product']
			['capabilities'] ?? [];
		$angle = $context['commercial_angle']
			['product_ref'] ?? null;
		$key = is_string($angle)
			&& str_starts_with($angle, 'product:')
			? substr($angle, 8) : null;
		if ($key === null || !isset($capabilities[$key])) {
			$key = array_key_first($capabilities);
		}
		return is_string($key) ? $key : null;
	}

	/** Named/departmental greeting from verified
	 *  contact identity only; never invented. */
	private static function greeting(
		array $context,
		string $lang
	): string {
		$hello = ['es' => 'Hola', 'en' => 'Hello',
			'sv' => 'Hej'][$lang];
		$name = $context['contact']['name'] ?? null;
		if ($name !== null && trim((string)$name) !== '') {
			return $hello . ' ' . trim((string)$name) . ',';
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
			'operaciones' => [
				'es' => 'equipo de operaciones',
				'en' => 'operations team',
				'sv' => 'driftteamet'],
			'purchasing' => ['es' => 'equipo de compras',
				'en' => 'purchasing team',
				'sv' => 'inköpsteamet'],
			'compras' => ['es' => 'equipo de compras',
				'en' => 'purchasing team',
				'sv' => 'inköpsteamet'],
		];
		$key = mb_strtolower(trim((string)(
			$context['contact']['department'] ?? ''
		)));
		if (isset($departments[$key])) {
			return $hello . ' '
				. $departments[$key][$lang] . ',';
		}
		return $hello . ',';
	}

	/** @return string[] */
	private static function sentences(string $message): array
	{
		$parts = preg_split(
			'/(?<=[.!?])\s+|\n+/u', $message
		) ?: [];
		$out = [];
		foreach ($parts as $part) {
			$part = trim($part);
			if ($part !== '') {
				$out[] = $part;
			}
		}
		return $out;
	}

	/** @return string[] folded significant tokens */
	private static function tokens(string $text): array
	{
		$folded = mb_strtolower(trim($text));
		$folded = strtr($folded, [
			'á' => 'a', 'é' => 'e', 'í' => 'i',
			'ó' => 'o', 'ú' => 'u', 'ü' => 'u',
			'ñ' => 'n', 'å' => 'a', 'ä' => 'a',
			'ö' => 'o',
		]);
		$folded = trim((string)preg_replace(
			'/[^a-z0-9]+/u', ' ', $folded
		));
		$out = [];
		foreach (explode(' ', $folded) as $token) {
			if ($token !== '' && mb_strlen($token) >= 3) {
				$out[$token] = true;
			}
		}
		return array_keys($out);
	}
}
