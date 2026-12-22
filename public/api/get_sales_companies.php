<?php
use App\AiSales\SalesCompanyRepository;
use App\AiSales\SalesCompanyService;

require_once('../logic/stock_be.php');
require_once('../logic/mini_language_switcher.php');

header("Content-Type: application/json");

$response = [
	"success" => false,
	"message" => "No sales companies found.",
	"data" => []
];

try {
	$search = trim($_GET["search"] ?? '');

	$repository = new SalesCompanyRepository();

	$service = new SalesCompanyService(
		$repository
	);

	$companies = $service->getCompanies(
		$search
	);

	$response = [
		"success" => true,
		"message" => empty($companies)
			? "No sales companies found."
			: "Sales companies loaded.",
		"data" => $companies,
		"translations" => [
		"identity_fields" => tr("ai_sales_identity_fields", "identity_fields"),
		"field_verified_name" => tr("ai_sales_field_verified_name", "field_verified_name"),
		"field_country" => tr("ai_sales_field_country", "field_country"),
		"field_country_code" => tr("ai_sales_field_country_code", "field_country_code"),
		"field_city" => tr("ai_sales_field_city", "field_city"),
		"field_industry" => tr("ai_sales_field_industry", "field_industry"),
		"field_business_activity" => tr("ai_sales_field_business_activity", "field_business_activity"),
		"field_language" => tr("ai_sales_field_language", "field_language"),
		"field_description" => tr("ai_sales_field_description", "field_description"),
		"state_verified" => tr("ai_sales_state_verified", "state_verified"),
		"state_inferred" => tr("ai_sales_state_inferred", "state_inferred"),
		"state_unknown" => tr("ai_sales_state_unknown", "state_unknown"),
		"strength_manual" => tr("ai_sales_strength_manual", "strength_manual"),
		"strength_official" => tr("ai_sales_strength_official", "strength_official"),
		"strength_external" => tr("ai_sales_strength_external", "strength_external"),
		"strength_inferred" => tr("ai_sales_strength_inferred", "strength_inferred"),
		"strength_unknown" => tr("ai_sales_strength_unknown", "strength_unknown"),
		"correct_identity" => tr("ai_sales_correct_identity", "correct_identity"),
		"correct_identity_hint" => tr("ai_sales_correct_identity_hint", "correct_identity_hint"),
		"save_correction" => tr("ai_sales_save_correction", "save_correction"),
		"saving" => tr("ai_sales_saving", "saving"),
		"correction_failed" => tr("ai_sales_correction_failed", "correction_failed"),
		"previous_evidence" => tr("ai_sales_previous_evidence", "previous_evidence"),
		"latest_attempt" => tr("ai_sales_latest_attempt", "latest_attempt"),
		"latest_unknowns" => tr("ai_sales_latest_unknowns", "latest_unknowns"),
		"attempted_at" => tr("ai_sales_attempted_at", "attempted_at"),
		"manually_verified" => tr("ai_sales_manually_verified", "manually_verified"),
		"no_identity_changes" => tr("ai_sales_no_identity_changes", "no_identity_changes"),
		"rerun_research" => tr("ai_sales_rerun_research", "rerun_research"),
		"retry_research" => tr("ai_sales_retry_research", "retry_research"),
		"start_research" => tr("ai_sales_start_research", "start_research"),
		"researching" => tr("ai_sales_researching", "researching"),
		"research_failed" => tr("ai_sales_research_failed", "research_failed"),
		"research_queued" => tr("ai_sales_research_queued", "research_queued"),
		"research_retrying" => tr("ai_sales_research_retrying", "research_retrying"),
		"research_diagnostics" => tr("ai_sales_research_diagnostics", "research_diagnostics"),
		"research_job_failed" => tr("ai_sales_research_job_failed", "research_job_failed"),
		"research_queue_failed" => tr("ai_sales_research_queue_failed", "research_queue_failed"),
		"research_connection_retry" => tr("ai_sales_research_connection_retry", "research_connection_retry"),
		"research_session_expired" => tr("ai_sales_research_session_expired", "research_session_expired"),
		"company_research" => tr("ai_sales_company_research", "company_research"),
		"company_qualification" => tr("ai_sales_company_qualification", "company_qualification"),
		"status_completed" => tr("ai_sales_status_completed", "status_completed"),
		"status_researching" => tr("ai_sales_status_researching", "status_researching"),
		"status_failed" => tr("ai_sales_status_failed", "status_failed"),
		"status_insufficient_evidence" => tr("ai_sales_status_insufficient_evidence", "status_insufficient_evidence"),
		"status_pending" => tr("ai_sales_status_pending", "status_pending"),
		"status_qualifying" => tr("ai_sales_status_qualifying", "status_qualifying"),
		"status_waiting" => tr("ai_sales_status_waiting", "status_waiting"),
		"open_website" => tr("ai_sales_open_website", "open_website"),
		"open_source" => tr("ai_sales_open_source", "open_source"),
		"research_summary" => tr("ai_sales_research_summary", "research_summary"),
		"inventory_context" => tr("ai_sales_inventory_context", "inventory_context"),
		"research_findings" => tr("ai_sales_research_findings", "research_findings"),
		"sources_evidence" => tr("ai_sales_sources_evidence", "sources_evidence"),
		"corroborated" => tr("ai_sales_corroborated", "corroborated"),
		"read_more" => tr("ai_sales_read_more", "read_more"),
		"read_less" => tr("ai_sales_read_less", "read_less"),
		"researched_at" => tr("ai_sales_researched_at", "researched_at"),
		"waiting_research" => tr("ai_sales_waiting_research", "waiting_research"),
		"insufficient_evidence_message" => tr("ai_sales_insufficient_evidence_message", "insufficient_evidence_message"),
		"research_only_hint" => tr("ai_sales_research_only_hint", "research_only_hint"),
		"previous_qualification" => tr("ai_sales_previous_qualification", "previous_qualification"),
		"qualification_stale_badge" => tr("ai_sales_qualification_stale_badge", "qualification_stale_badge"),
		"qualification_stale" => tr("ai_sales_qualification_stale", "qualification_stale"),
		"qualification_not_rerun" => tr("ai_sales_qualification_not_rerun", "qualification_not_rerun"),
		"qualification_waiting_insufficient" => tr("ai_sales_qualification_waiting_insufficient", "qualification_waiting_insufficient"),
		"qualification_waiting_research" => tr("ai_sales_qualification_waiting_research", "qualification_waiting_research"),
		"qualification_waiting" => tr("ai_sales_qualification_waiting", "qualification_waiting"),
		"qualification_failed" => tr("ai_sales_qualification_failed", "qualification_failed"),
		"retry_qualification" => tr("ai_sales_retry_qualification", "retry_qualification"),
		"qualifying_company" => tr("ai_sales_qualifying_company", "qualifying_company"),
		"qualifying_text" => tr("ai_sales_qualifying_text", "qualifying_text"),
		"qualification_score" => tr("ai_sales_qualification_score", "qualification_score"),
		"qualification_level" => tr("ai_sales_qualification_level", "qualification_level"),
		"qualification_reason" => tr("ai_sales_qualification_reason", "qualification_reason"),
		"qualified_at" => tr("ai_sales_qualified_at", "qualified_at"),
		"cancel" => tr("ai_sales_cancel", "cancel")
		]
	];

} catch (Throwable $e) {
	$response["message"] = $e->getMessage();
}

echo json_encode($response);
exit;