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
}
