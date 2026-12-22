<?php

use PHPUnit\Framework\TestCase;

/**
 * UI contract for the Company Research card: every
 * translation key the card asks for must exist in EN, ES
 * and SV and must be delivered by get_sales_companies.php,
 * so no language silently falls back to English.
 */
final class AiSalesResearchUiTranslationsTest extends TestCase
{
	public function testResearchCardKeysAreTranslatedAndDelivered(): void
	{
		$root = dirname(__DIR__, 2);
		$js = file_get_contents(
			$root . '/public/js/sys-admin/aiSales.js'
		);
		$switcher = file_get_contents(
			$root . '/public/logic/mini_language_switcher.php'
		);
		$api = file_get_contents(
			$root . '/public/api/get_sales_companies.php'
		);
		$this->assertIsString($js);
		$this->assertIsString($switcher);
		$this->assertIsString($api);

		preg_match_all(
			"/researchTr\\(\\s*'([a-z_]+)'/",
			$js,
			$matches
		);
		$keys = array_values(array_filter(array_unique($matches[1]), fn ($k) => !str_ends_with($k, '_')));

		// Dynamic keys: field_*, state_* and strength_*.
		foreach (
			[
				'verified_name',
				'country',
				'country_code',
				'city',
				'industry',
				'business_activity',
				'language',
				'description',
			] as $field
		) {
			$keys[] = 'field_' . $field;
		}
		foreach (['verified', 'inferred', 'unknown'] as $state) {
			$keys[] = 'state_' . $state;
		}
		foreach (
			['manual', 'official', 'external', 'inferred', 'unknown']
			as $strength
		) {
			$keys[] = 'strength_' . $strength;
		}

		// Dynamic diagnostic/stage/detail/unknown keys
		// built in aiSales.js (diag_*, stage_*, detail_*,
		// failure_class_*, ai_status_*, unknown_*).
		foreach (
			[
				'level_high','source_official_website','source_external','source_social','page_homepage','page_about','page_contact','page_catalogue','page_other',
				'level_medium',
				'level_low',
				'diag_insufficient_evidence',
				'diag_no_official_website',
				'diag_official_website_unreachable',
				'diag_identity_not_corroborated',
				'diag_conflicting_identity',
				'diag_research_timeout',
				'diag_provider_unavailable',
				'diag_provider_error',
				'diag_invalid_provider_response',
				'diag_company_busy',
				'diag_worker_interrupted',
				'diag_company_not_found',
				'diag_invalid_company',
				'diag_total_timeout',
				'diag_evidence_timeout',
				'diag_no_evidence',
				'diag_no_accepted_evidence',
				'diag_transient_research_failure',
				'diag_transient_research_failed',
				'diag_official_retrieval_timeout',
				'diag_official_retrieval_failed',
				'diag_external_search_timeout',
				'diag_external_search_failed',
				'diag_evidence_budget_exhausted',
				'diag_total_budget_exhausted',
				'diag_connection_failed',
				'diag_dns_resolution_failed',
				'diag_dns_timeout',
				'diag_request_timeout',
				'diag_name_mismatch',
				'diag_analysis_rejected',
				'diag_ai_provider_failed',
				'diag_insufficient_page_text',
				'diag_official_content_parked',
				'diag_official_content_unrelated',
				'diag_official_text_too_thin',
				'diag_official_snippet_too_thin',
				'diag_external_uncorroborated_only',
				'diag_robots_disallowed',
				'diag_robots_crawl_delay_exceeds_budget',
				'diag_unsupported_content_type',
				'diag_budget_exceeded',
				'diag_tls_failed',
				'diag_invalid_http_response',
				'diag_truncated_response',
				'diag_response_too_large',
				'diag_http_status',
				'diag_blocked_source',
				'diag_redirect_problem',
				'diag_unsupported_content',
				'diag_invalid_address',
				'diag_generic',
				'diag_technical_details',
				'diag_stage_retrieved',
				'diag_stage_rejected',
				'diag_stage_duration',
				'diag_value_yes',
				'diag_value_no',
				'stage_dns',
				'stage_ssrf_validation',
				'stage_tls',
				'stage_robots',
				'stage_redirects',
				'stage_http',
				'stage_parsing',
				'stage_extraction',
				'stage_evidence_validation',
				'stage_ai',
				'stage_budget',
				'stage_evidence',
				'stage_status_ok',
				'stage_status_partial',
				'stage_status_timeout',
				'stage_status_failed',
				'stage_status_rejected',
				'stage_status_skipped',
				'detail_retrieved_count',
				'detail_accepted_evidence_count',
				'detail_rejected_count',
				'detail_accepted_source_count',
				'detail_rejected_source_count',
				'detail_verified_claim_count',
				'detail_inferred_claim_count',
				'detail_unknown_claim_count',
				'detail_rejected_claim_count',
				'detail_rejected_field_count',
				'detail_dropped_claim_count',
				'detail_remapped_claim_count',
				'detail_event_count',
				'detail_byte_count',
				'detail_elapsed_ms',
				'detail_duration_ms',
				'detail_evidence_elapsed_ms',
				'detail_ai_elapsed_ms',
				'detail_evidence_budget_seconds',
				'detail_total_budget_seconds',
				'detail_ai_budget_seconds',
				'detail_ai_started',
				'detail_ai_status',
				'detail_failure_class',
				'detail_failure_code',
				'detail_gate_code',
				'detail_code',
				'detail_execution_profile',
				'failure_class_transient',
				'failure_class_permanent',
				'failure_class_genuine_insufficient_evidence',
				'ai_status_not_started',
				'ai_status_skipped',
				'ai_status_failed',
				'ai_status_completed',
				'ai_status_running',
				'unknown_verified_name',
				'unknown_verified_country',
				'unknown_verified_city',
				'unknown_verified_activity',
				'unknown_claims_removed',
				'unknown_research_timeout',
				'market_label',
				'market_latam',
				'market_sweden',
				'market_other',
				'market_europe',
				'language_automatic',
				'language_english',
				'language_spanish',
				'language_swedish',
				'language_en',
				'language_es',
				'language_sv',
				'lead_stage_new',
				'lead_stage_contacted',
				'lead_stage_replied',
				'lead_stage_interested',
				'lead_stage_negotiation',
				'lead_stage_demo',
				'lead_stage_won',
				'lead_stage_lost',
				'lead_stage_closed',
				'lead_stage_open',
				'lead_stage_waiting_reply',
				'lead_stage_qualified',
				'lead_stage_pending',
				'lead_source_discovery',
				'lead_source_manual',
				'lead_source_suggested',
				'lead_source_ai_discovery',
				'lead_source_web',
				'lead_source_unknown',
				'source_type_discovery',
				'source_type_manual',
				'source_type_suggested',
				'source_type_ai_discovery',
				'source_type_web',
				'source_type_official_website',
				'source_type_external',
				'source_type_social',
				'source_type_linkedin',
				'source_type_unknown',
				'contact_status_waiting',
				'contact_status_searching',
				'contact_status_failed',
				'contact_status_not_found',
				'contact_status_skipped',
				'contact_status_pending',
				'contact_status_completed',
				'contact_status_found',
				'conversation_status_open',
				'conversation_status_closed',
				'conversation_status_pending',
				'conversation_status_waiting_reply',
				'conversation_status_replied',
				'conversation_status_new',
				'channel_email',
				'channel_web',
				'channel_phone',
				'channel_whatsapp',
				'channel_linkedin',
				'message_status_draft',
				'message_status_pending_approval',
				'message_status_approved',
				'message_status_sent',
				'message_status_delivered',
				'message_status_received',
				'message_status_failed',
				'message_status_sending',
				'message_status_send_uncertain',
				'message_status_processing',
				'message_status_pending',
				'direction_inbound',
				'direction_outbound',
				'sender_type_ai',
				'sender_type_contact',
				'sender_type_system',
				'sender_type_user',
				'sender_type_unknown',
			] as $dynamicKey
		) {
			$keys[] = $dynamicKey;
		}

		$this->assertNotEmpty($keys);
		foreach (array_unique($keys) as $key) {
			$this->assertGreaterThanOrEqual(
				3,
				substr_count($switcher, "'ai_sales_{$key}'"),
				"ai_sales_{$key} must exist in EN, ES and SV"
			);
			$this->assertStringContainsString(
				"\"{$key}\" => tr(\"ai_sales_{$key}\"",
				$api,
				"{$key} must be delivered to the research card"
			);
		}
	}

	public function testSendAttemptedAtIsNotDuplicated(): void
	{
		$root = dirname(__DIR__, 2);
		$switcher = file_get_contents(
			$root . '/public/logic/mini_language_switcher.php'
		);
		$messages = file_get_contents(
			$root . '/public/api/get_sales_messages.php'
		);
		$this->assertIsString($switcher);
		$this->assertIsString($messages);
		// One research "Attempted" and one send
		// "Send attempted" per language (EN/ES/SV):
		// no duplicate key silently overwriting.
		$this->assertSame(
			3,
			substr_count($switcher, "'ai_sales_attempted_at'")
		);
		$this->assertSame(
			3,
			substr_count(
				$switcher,
				"'ai_sales_send_attempted_at'"
			)
		);
		$this->assertStringContainsString(
			'tr("ai_sales_send_attempted_at", "Send attempted")',
			$messages
		);
	}
}
