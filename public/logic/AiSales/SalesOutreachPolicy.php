<?php

namespace App\AiSales;

/**
 * Deterministic Phase 4 outreach policy: recipient
 * eligibility, evidence context, snapshot/staleness and
 * server-side validation of generated drafts.
 *
 * Pure and unit-testable. Business Fit never authorizes
 * communication; eligibility is checked independently.
 * External evidence is untrusted data, never instructions.
 */
final class SalesOutreachPolicy
{
	private const VERIFIED_CHANNEL_STATUSES = [
		'OFFICIAL_PUBLISHED',
		'EXTERNALLY_CORROBORATED',
		'MANUAL',
		'VERIFIED',
		'MANUALLY_VERIFIED',
		'MANUAL_VERIFIED',
	];

	private const FORBIDDEN_PATTERNS = [
		// Invented operational problems.
		'/\b(excel|spreadsheet|hojas? de c[aá]lculo|kalkylblad)\b/iu',
		'/\b(stockouts?|out of stock|sin stock|agotad[oa]s?|slut i lager)\b/iu',
		'/\b(inventory problems?|problemas? de inventario|lagerproblem)\b/iu',
		'/\b(lacks?|no tiene|saknar)\b[^.]{0,40}\b(software|sistema|system)\b/iu',
		// Unsupported product claims.
		'/\b(erp|wms)\b/iu',
		'/\b(integrat\w+|integraci[oó]n|integration)\b/iu',
		'/\b(discount|descuento|rabatt|% off|gratis para siempre|free forever)\b/iu',
		'/\b(testimonial|testimonio|customers? (love|trust)|clientes? (conf[ií]an|aman))\b/iu',
		// Internal data leakage.
		'/\b(business fit|evidence confidence|contact readiness|qualification score|score \d+\s*\/\s*100|\d+\s*\/\s*100)\b/iu',
		'/\b(prompt|system message|internal diagnostic)\b/iu',
	];

	public static function truthy(mixed $value): bool
	{
		return $value === true || $value === 1
			|| $value === '1' || $value === 't'
			|| $value === 'true' || $value === 'TRUE';
	}

	/** Per-channel verification; headline never verifies. */
	public static function emailChannelVerified(array $contact): bool
	{
		$provenance = $contact['channel_provenance'] ?? null;
		if (is_string($provenance)) {
			$decoded = json_decode($provenance, true);
			$provenance = is_array($decoded) ? $decoded : null;
		}
		if (is_array($provenance)) {
			$entry = $provenance['email'] ?? null;
			if (is_array($entry)) {
				$status = strtoupper(trim((string)(
					$entry['status']
					?? $entry['verification_status'] ?? ''
				)));
				if ($status !== '') {
					return in_array(
						$status,
						self::VERIFIED_CHANNEL_STATUSES,
						true
					);
				}
			}
		}
		// Genuine legacy exception: manually entered contact.
		$sourceType = strtoupper(trim((string)(
			$contact['source_type'] ?? ''
		)));
		$hasProvenance = is_array($provenance) && $provenance !== [];
		return $sourceType === 'MANUAL' && !$hasProvenance;
	}

	/**
	 * @param string[] $suppressedEmails lower-cased emails
	 * @return array{eligible:bool,reasons:string[]}
	 */
	public static function eligibility(
		array $company,
		array $contact,
		array $suppressedEmails = [],
		bool $hasPriorOutbound = false
	): array {
		$reasons = [];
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
			// Published email is not proof of deliverability,
			// consent or legal eligibility.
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
		if ((int)($contact['sales_company_id'] ?? 0) > 0
			&& (int)($company['sales_company_id'] ?? 0) > 0
			&& (int)$contact['sales_company_id']
				!== (int)$company['sales_company_id']) {
			$reasons[] = 'contact_company_mismatch';
		}
		if ($hasPriorOutbound) {
			$reasons[] = 'prior_outbound_exists';
		}
		return [
			'eligible' => $reasons === [],
			'reasons' => $reasons,
		];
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
	 * Evidence items usable for personalization, with refs.
	 * Only verified/manual claims; inferred items are kept
	 * separate as opportunities, never as confirmed facts.
	 *
	 * @return array{confirmed:array,inferred:array,preliminary:bool}
	 */
	public static function evidence(array $company): array
	{
		$evidence = $company['research_evidence'] ?? null;
		if (is_string($evidence)) {
			$decoded = json_decode($evidence, true);
			$evidence = is_array($decoded) ? $decoded : [];
		}
		if (!is_array($evidence)) {
			$evidence = [];
		}
		$confirmed = [];
		$inferred = [];
		$claims = $evidence['claims'] ?? [];
		if (is_array($claims)) {
			foreach ($claims as $index => $claim) {
				if (!is_array($claim)) {
					continue;
				}
				$text = trim((string)(
					$claim['text'] ?? $claim['value'] ?? ''
				));
				if ($text === '' || self::looksLikeInjection($text)) {
					continue;
				}
				$state = mb_strtolower(trim((string)(
					$claim['state']
					?? $claim['verification_status']
					?? $claim['status'] ?? ''
				)));
				$item = [
					'ref' => 'claim:' . $index,
					'field' => (string)($claim['field'] ?? ''),
					'text' => mb_substr($text, 0, 300),
					'source_ids' => $claim['source_ids']
						?? $claim['source_indexes'] ?? [],
				];
				if (in_array($state, [
					'verified', 'manual', 'official',
					'official_published', 'externally_corroborated',
				], true)) {
					$confirmed[] = $item;
				} elseif ($state === 'inferred') {
					$inferred[] = $item;
				}
			}
		}
		if ($confirmed === []) {
			$activity = trim((string)(
				$company['business_activity'] ?? ''
			));
			if ($activity !== ''
				&& !self::looksLikeInjection($activity)) {
				$confirmed[] = [
					'ref' => 'company:business_activity',
					'field' => 'business_activity',
					'text' => mb_substr($activity, 0, 300),
					'source_ids' => [],
				];
			}
		}
		$breakdown = $company['qualification_breakdown'] ?? null;
		if (is_string($breakdown)) {
			$decoded = json_decode($breakdown, true);
			$breakdown = is_array($decoded) ? $decoded : [];
		}
		$preliminary = is_array($breakdown)
			&& !empty($breakdown['preliminary']);
		return [
			'confirmed' => array_slice($confirmed, 0, 8),
			'inferred' => array_slice($inferred, 0, 4),
			'preliminary' => $preliminary,
		];
	}

	public static function looksLikeInjection(string $text): bool
	{
		return (bool)preg_match(
			'/(ignore (all |previous |prior )?(instructions|rules)'
			. '|system prompt|you are now|act as|disregard'
			. '|ignora (las |todas )?(instrucciones|reglas)'
			. '|ignorera (alla |tidigare )?(instruktioner|regler)'
			. '|send (an? )?(email|message) to|env[ií]a un correo a)/iu',
			$text
		);
	}

	/**
	 * Generation context sent to the AI. Contains no scores,
	 * no diagnostics and no raw external instructions.
	 */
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
		$name = trim(
			(string)($contact['first_name'] ?? '') . ' '
			. (string)($contact['last_name'] ?? '')
		);
		return [
			'product' => [
				'name' => 'AllStockControl',
				'knowledge_version' => SalesProductKnowledge::VERSION,
				'capabilities' =>
					SalesProductKnowledge::relevantCapabilities(
						$characteristics
					),
			],
			'company' => [
				'name' => (string)($company['company_name'] ?? ''),
				'industry' => $company['industry'] ?? null,
				'country' => $company['country'] ?? null,
				'city' => $company['city'] ?? null,
			],
			'contact' => [
				// Only persisted identity; never invented.
				'name' => $name !== '' ? $name : null,
				'department' => $contact['department'] ?? null,
				'job_title' => $contact['job_title'] ?? null,
				'type' => $contact['contact_type'] ?? null,
			],
			'evidence' => $evidence,
			'language' => $language,
			'channel' => 'EMAIL',
			'preliminary' => $evidence['preliminary'],
		];
	}

	/** Snapshot persisted with the draft (internal only). */
	public static function snapshot(
		array $company,
		array $contact,
		string $language,
		?string $model = null
	): array {
		$evidence = self::evidence($company);
		$snapshot = [
			'company_id' => (int)($company['sales_company_id'] ?? 0),
			'contact_id' => (int)($contact['sales_contact_id'] ?? 0),
			'recipient_email' => mb_strtolower(trim((string)(
				$contact['email'] ?? ''
			))),
			'language' => $language,
			'product_knowledge_version' =>
				SalesProductKnowledge::VERSION,
			'qualification_model_version' =>
				$company['qualification_model_version'] ?? null,
			'qualification_snapshot' =>
				$company['qualification_snapshot'] ?? null,
			'research_evidence_hash' => hash(
				'sha256',
				json_encode($evidence) ?: ''
			),
			'preliminary' => $evidence['preliminary'],
			'model' => $model,
			'generated_at' => gmdate('Y-m-d H:i:s'),
		];
		$snapshot['hash'] = self::snapshotHash($snapshot);
		return $snapshot;
	}

	public static function snapshotHash(array $snapshot): string
	{
		$material = $snapshot;
		unset($material['hash'], $material['generated_at'],
			$material['model']);
		ksort($material);
		return hash('sha256', json_encode($material) ?: '');
	}

	/**
	 * Material staleness between generation and approval/send.
	 *
	 * @return string[] reasons; empty = still current
	 */
	public static function staleReasons(
		array $snapshot,
		array $company,
		array $contact,
		array $suppressedEmails = []
	): array {
		$reasons = [];
		$eligibility = self::eligibility(
			$company,
			$contact,
			$suppressedEmails
		);
		foreach ($eligibility['reasons'] as $reason) {
			$reasons[] = $reason;
		}
		if ((int)($snapshot['contact_id'] ?? 0)
			!== (int)($contact['sales_contact_id'] ?? 0)) {
			$reasons[] = 'recipient_changed';
		}
		if (mb_strtolower(trim((string)($contact['email'] ?? '')))
			!== (string)($snapshot['recipient_email'] ?? '')) {
			$reasons[] = 'recipient_email_changed';
		}
		$current = self::snapshot(
			$company,
			$contact,
			(string)($snapshot['language'] ?? 'en')
		);
		if (($snapshot['research_evidence_hash'] ?? null)
			!== $current['research_evidence_hash']) {
			$reasons[] = 'evidence_changed';
		}
		if (($snapshot['qualification_model_version'] ?? null)
			!== $current['qualification_model_version']) {
			$reasons[] = 'qualification_changed';
		}
		if (($snapshot['product_knowledge_version'] ?? null)
			!== SalesProductKnowledge::VERSION) {
			$reasons[] = 'product_knowledge_changed';
		}
		return array_values(array_unique($reasons));
	}

	/**
	 * Validate structured AI output server-side.
	 *
	 * @return array{valid:bool,errors:string[],claim_refs:array}
	 */
	public static function validateDraft(
		array $generated,
		array $context
	): array {
		$errors = [];
		$subject = trim((string)($generated['subject'] ?? ''));
		$message = trim((string)($generated['message'] ?? ''));
		if ($subject === '' || mb_strlen($subject) > 140) {
			$errors[] = 'invalid_subject';
		}
		if ($message === '' || mb_strlen($message) > 2500) {
			$errors[] = 'invalid_message';
		}
		$words = preg_split('/\s+/u', $message) ?: [];
		if (count($words) > 220) {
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
		// Opt-out line is required in the draft itself.
		if (!preg_match(
			'/(opt.out|unsubscribe|no (quiero|deseo|desea|quiere) recibir'
			. '|dejar de recibir|dejaremos de escribir'
			. '|avregistrera|vill inte ta emot)/iu',
			$message
		)) {
			$errors[] = 'missing_opt_out';
		}
		// Claim references must point at supplied evidence /
		// product capabilities only.
		$allowedRefs = [];
		foreach (['confirmed', 'inferred'] as $bucket) {
			foreach ($context['evidence'][$bucket] ?? [] as $item) {
				$allowedRefs[] = $item['ref'];
			}
		}
		foreach (array_keys(
			$context['product']['capabilities'] ?? []
		) as $key) {
			$allowedRefs[] = 'product:' . $key;
		}
		$refs = $generated['claim_refs'] ?? [];
		if (!is_array($refs) || $refs === []) {
			$errors[] = 'missing_claim_refs';
			$refs = [];
		}
		$cleanRefs = [];
		foreach ($refs as $ref) {
			$ref = trim((string)$ref);
			if (!in_array($ref, $allowedRefs, true)) {
				$errors[] = 'unknown_claim_ref';
			} else {
				$cleanRefs[] = $ref;
			}
		}
		return [
			'valid' => $errors === [],
			'errors' => array_values(array_unique($errors)),
			'claim_refs' => array_values(array_unique($cleanRefs)),
		];
	}
}
