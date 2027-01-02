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
	 * Deterministic low-pressure follow-up draft.
	 *
	 * The body references the exact previous message
	 * (its subject and UTC send date), reuses only
	 * verified product knowledge and, when usable
	 * confirmed evidence exists, the same grounded
	 * company-fact sentence contract as the initial
	 * template fallback. Without meaningful evidence it
	 * stays explicitly exploratory. No invented facts,
	 * problems, discounts, prices, commitments or
	 * urgency; interest-based CTA and opt-out always.
	 *
	 * @param array $context SalesOutreachPolicy::context()
	 * @param array $anchor  exact previous outbound row
	 * @return array{subject:string,message:string,
	 *   model:string,assertions:array,claim_refs:string[]}
	 */
	public static function templateDraft(
		array $context,
		array $anchor,
		int $step
	): array {
		$language = (string)($context['language'] ?? 'en');
		$lang = in_array($language, ['es', 'en', 'sv'], true)
			? $language : 'en';
		// Start from the grounded initial template so
		// evidence, capability, CTA, signature and
		// opt-out keep one canonical wording, then swap
		// the opening for an exact follow-up reference.
		$base = SalesOutreachPolicy::templateDraft($context);
		$lines = explode("\n\n", (string)$base['message']);
		$reference = self::referenceSentence(
			$lang, $anchor, $step
		);
		// lines[0] greeting, lines[1] evidence or
		// exploratory opening. Insert the reference
		// right after the greeting.
		array_splice($lines, 1, 0, [$reference]);
		if ($step >= self::maxSteps()) {
			// Final step: say so plainly, with no
			// pressure. The sequence cap makes this
			// statement true inside this system.
			$closing = [
				'es' => 'Este es mi último correo de '
					. 'seguimiento sobre este tema.',
				'en' => 'This is my last follow-up '
					. 'email on this topic.',
				'sv' => 'Detta är mitt sista '
					. 'uppföljningsmejl i detta ämne.',
			][$lang];
			// Before the signature/opt-out block.
			array_splice($lines, -2, 0, [$closing]);
		}
		return [
			'subject' => (string)$base['subject'],
			'message' => implode("\n\n", $lines),
			'model' => self::TEMPLATE_MODEL,
			'assertions' => $base['assertions'],
			'claim_refs' => $base['claim_refs'],
			'personalization' =>
				$base['personalization'] ?? null,
			'personalization_limitation' =>
				$base['personalization_limitation'] ?? null,
		];
	}

	/**
	 * Exact reference to the previous message: subject
	 * verbatim and UTC send date. Both come from the
	 * persisted anchor row, never from the operator or
	 * the model.
	 */
	private static function referenceSentence(
		string $lang,
		array $anchor,
		int $step
	): string {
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
}
