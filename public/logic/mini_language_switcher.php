<?php
// Idiomas soportados y selección por query (?lang=en|es|sv)
$supported = ['en','es','sv'];

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$path = is_string($path) ? $path : '/';

$uri = trim($path, '/');
$pathParts = explode('/', $uri);

$uriLang = $pathParts[0] ?? '';

if (in_array($uriLang, $supported, true)) {
    $lang = $uriLang;
}
else if (isset($_GET['lang']) && in_array(strtolower($_GET['lang']), $supported, true)) {
    $lang = strtolower($_GET['lang']);
}
// 2️⃣ SI NO: detectar idioma del navegador
else {
    $browserLang = substr($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '', 0, 2);
    $browserLang = strtolower($browserLang);

	$lang = in_array($browserLang, $supported, true) ? $browserLang : 'en';
}

// Textos por idioma
$i18n = [
	'en' => [
		'title'       => 'Inventory management software for small businesses | AllStockControl',
		'meta_description' => 'Cloud-based inventory management software for small businesses. Track stock in real time, manage multiple locations, and control inventory movements from any device. Try AllStockControl free.',
		'features_h2' => 'Key Features',
		'pricing_h2'  => 'Pricing & Plans',
		'content_language' => 'en',

		// front header
		'nav_start'    => 'Start',
		'nav_features' => 'Features',
		'nav_pricing'  => 'Pricing',
		'nav_signup'   => 'Sign up',

		// JS toggle texts ✔ ADD THESE
		'toggle_signup' => 'Sign up',
		'toggle_login'  => 'Log In',

		// banner
		'home_main_h1'		 => 'Inventory management software for small businesses',
		'home_main_subtitle' => 'Manage stock, inventory movements, and product availability in real time without spreadsheets or complex systems.',
		'home_cta'			 => 'Try inventory software for free',
		'cta_note'			 => 'No credit card required · Cancel anytime',
		'signup_message'	 => 'Create your free account and start managing your company inventory easily and securely.',

		// catch container
		'excel_eyebrow' => 'Simple inventory management software',

		'excel_h2' => 'Still managing inventory with spreadsheets?',

		'excel_p1' => 'Spreadsheets can work for basic inventory tracking, but as your business grows, they often lead to outdated stock levels, manual errors, and time-consuming inventory updates.',

		'excel_p2' => 'AllStockControl is a simple inventory management system for small businesses that helps you replace Excel and manual stock tracking with real-time inventory control from any device.',

		'excel_cta' => 'Start managing your inventory',

		'cta_no_card' => 'No credit card required',
		'cta_cancel_anytime' => 'Cancel anytime',

		'excel_before_title' => 'Inventory with Excel',

		'excel_problem_1_title' => 'Outdated stock levels',
		'excel_problem_1_desc' => 'Spreadsheet inventory can quickly become outdated when stock moves throughout the day.',

		'excel_problem_2_title' => 'Manual inventory errors',
		'excel_problem_2_desc' => 'Manual stock entries and exits increase the risk of inventory errors.',

		'excel_problem_3_title' => 'Hard to scale',
		'excel_problem_3_desc' => 'Spreadsheets become harder to manage as your products, users, and locations grow.',

		'excel_li_1' => 'Know your real stock levels in real time',
		'excel_solution_1_desc' => 'Keep inventory levels accurate and updated as stock moves.',

		'excel_li_2' => 'Track stock entries and exits',
		'excel_solution_2_desc' => 'Track inventory movements and reduce manual stock errors.',

		'excel_li_3' => 'Manage inventory across users and locations',
		'excel_solution_3_desc' => 'Keep inventory organized across multiple users and business locations.',

		// descriptions container
		'desc_1_title' => 'Cloud-based inventory control from anywhere',
		'desc_1_text'  => 'AllStockControl is cloud-based inventory management software built for small businesses. Manage your stock in real time from your laptop, tablet, or phone—without spreadsheets or fixed locations.',

		'desc_2_title' => 'Keep your inventory organized and under control',
		'desc_2_text'  => 'Organize every product with clarity and accuracy. AllStockControl lets you track inventory entries, exits, and movements in real time—reducing errors, losses, and stock confusion.',

		'desc_3_title' => 'Track stock exits and deliveries accurately',
		'desc_3_text'  => 'Register every inventory exit before shipping or delivery. AllStockControl helps prevent order mistakes, keeps stock accurate, and ensures every delivery goes out correctly.',

		'desc_4_title' => 'Make confident decisions with full inventory control',
		'desc_4_text'  => 'With clear, up-to-date inventory data, AllStockControl helps you make confident business decisions. Reduce losses, avoid mistakes, and stay in control with ease.',

		// features section
		'features_title' => 'Inventory management features',

		'feature_plan_title' => 'Scalable plans for growing teams',
		'feature_plan_desc'  => 'Choose inventory management plans based on team size, number of branches, and product volume—so your inventory system grows with your business.',

		'feature_multibranch_title' => 'Multi-location inventory management',
		'feature_multibranch_desc'  => 'Manage inventory by branch or warehouse and keep accurate stock levels for every location in real time.',

		'feature_roles_title' => 'User roles and access control',
		'feature_roles_desc'  => 'Assign roles and permissions to admins and team members to keep inventory operations secure, organized, and controlled.',

		'feature_catalog_title' => 'Organized product catalog',
		'feature_catalog_desc'  => 'Manage products with images, descriptions, categories, and subcategories for faster and clearer inventory control.',

		'feature_search_title' => 'Fast search and smart filtering',
		'feature_search_desc'  => 'Find products instantly using fast search and smart filters—save time during daily inventory operations.',

		'feature_stock_title' => 'Real-time stock movements',
		'feature_stock_desc'  => 'Track inventory inputs, outputs, and adjustments in real time to maintain accurate stock levels at all times.',

		'feature_transfers_title' => 'Inter-branch inventory transfers',
		'feature_transfers_desc'  => 'Transfer stock between locations with full traceability—no missing items, no confusion, and total control.',

		'feature_min_stock_title' => 'Low-stock alerts and minimum thresholds',
		'feature_min_stock_desc'  => 'Set minimum stock levels and receive alerts before products run out—reduce losses and avoid delays.',

		'feature_cloud_title' => 'Cloud-based inventory management system',
		'feature_cloud_desc'  => 'Access your inventory from anywhere with a secure cloud-based system—on laptop, tablet, or phone.',

		'feature_responsive_title' => 'Responsive and easy-to-use interface',
		'feature_responsive_desc'  => 'A clean, fast, and intuitive interface designed for desktop and mobile—easy for your entire team to use.',

		// pricing section
		'pricing_title_main' => 'Flexible inventory management plans for small businesses',
		'pricing_subtitle'   => 'AllStockControl helps small businesses manage inventory in a simple, clear, and efficient way. Track stock movements, organize products, and generate reports from anywhere. Choose a flexible monthly plan with no long-term commitment and cancel anytime.',
		'pricing_employees_title' => 'Choose the number of employees',

		// login form
		'login_title'       => 'Start session here',
		'login_email_ph'    => 'Enter your email address',
		'login_email_title' => 'Enter a valid email',
		'login_password_ph' => 'Enter your password',
		'login_submit'      => 'Log in',

		// signup form
		'signup_title'        => 'Create your free account',
		'signup_subtitle'     => 'Start controlling your inventory in minutes',

		'signup_name_label'   => 'Name',
		'signup_name_ph'      => 'Enter your name',
		'signup_name_title'   => 'Enter a valid name',

		'signup_surname_label'=> 'Surname',
		'signup_surname_ph'   => 'Enter your surname',
		'signup_surname_title'=> 'Enter a valid surname',

		'signup_email_label'  => 'Email',
		'signup_email_ph'     => 'Enter your email address',
		'signup_email_title'  => 'Enter a valid email',

		'signup_password_label' => 'Password',
		'signup_password_ph'    => 'Create a secure password',

		'signup_repeat_label' => 'Repeat password',
		'signup_repeat_ph'    => 'Repeat your password',

		'signup_submit'       => 'Create account',
		'signup_have_account' => 'Already have an account?',

		// Pricing features
		'pricing_contact'      => 'Contact us for a custom plan',
		'pricing_per_month'    => 'per month in total',
		'pricing_includes'     => 'Includes:',
		'ai_sales_write_manual_reply'=>'Write manual reply','ai_sales_use_template'=>'Use reply template','ai_sales_generate_ai'=>'Generate with AI','ai_sales_reply_subject'=>'Subject','ai_sales_reply_body'=>'Message','ai_sales_reply_method'=>'Generation method','ai_sales_method_manual'=>'Manual','ai_sales_method_template'=>'Template','ai_sales_method_ai'=>'AI','ai_sales_reply_language'=>'Reply language','ai_sales_create_draft'=>'Create draft','ai_sales_approve'=>'Approve','ai_sales_edit'=>'Edit','ai_sales_regenerate'=>'Regenerate','ai_sales_discard'=>'Discard','ai_sales_save'=>'Save','ai_sales_send'=>'Send','ai_sales_stale_warning'=>'Warning: a newer inbound message exists. This draft is stale and cannot be approved or sent.','ai_sales_legacy_no_source'=>'Regeneration is unavailable for this legacy draft because it has no source message.','ai_sales_discard_confirm'=>'Discard this draft? History is kept.','ai_sales_regenerate_confirm'=>'Regenerate draft? Current content will be replaced and approval invalidated.','ai_sales_confirm_title'=>'Confirm action','ai_sales_evidence_required'=>'Evidence is required.','ai_sales_message_id'=>'Message-ID','ai_sales_send_attempted_at'=>'Send attempted','ai_sales_error'=>'Error','ai_sales_previous_error'=>'Previous error','ai_sales_resolve'=>'Resolve uncertain send','ai_sales_loading'=>'Working…','ai_sales_action_failed'=>'Action failed.','ai_sales_edit_conflict'=>'Edit conflict: the draft changed since you opened it.','ai_sales_retry_invalid_discarded'=>'Retry unavailable: the draft for this message was discarded.','ai_sales_approved'=>'Message approved','ai_sales_failed' => 'FAILED', 'ai_sales_attempts' => 'Attempts', 'ai_sales_message' => 'Message', 'ai_sales_retry' => 'Retry', 'ai_sales_retry_confirm' => 'Retry failed AI generation job?', 'ai_sales_connection_error' => 'Connection error.', 'ai_sales_invalid_response' => 'Invalid server response.', 'ai_sales_uncertain' => 'Uncertain send', 'ai_sales_confirm_sent' => 'Confirm sent', 'ai_sales_confirm_not_sent' => 'Confirm not sent', 'ai_sales_cancel' => 'Cancel', 'ai_sales_evidence' => 'Evidence (required)', 'ai_sales_operational' => 'Operational status', 'ai_sales_job_pending' => 'Generation pending', 'ai_sales_job_processing' => 'Generating draft', 'ai_sales_job_completed' => 'Draft generated', 'ai_sales_next_retry' => 'Next automatic retry', 'ai_sales_started_at' => 'Started', 'ai_sales_sending' => 'Sending', 'ai_sales_post_send_pending' => 'Sent, finalizing', 'ai_sales_generating_title'=>'Generating a new draft...', 'ai_sales_generating_text'=>'AI is working on your message','ai_sales_identity_fields'=>'Identity fields','ai_sales_field_verified_name'=>'Verified name','ai_sales_field_country'=>'Country','ai_sales_field_country_code'=>'Country code','ai_sales_field_city'=>'City','ai_sales_field_industry'=>'Industry','ai_sales_field_business_activity'=>'Business activity','ai_sales_field_language'=>'Language','ai_sales_field_description'=>'Description','ai_sales_state_verified'=>'Verified','ai_sales_state_inferred'=>'Inferred','ai_sales_state_unknown'=>'Unknown','ai_sales_strength_manual'=>'Manual','ai_sales_strength_official'=>'Official source','ai_sales_strength_external'=>'External source','ai_sales_strength_inferred'=>'Inferred','ai_sales_strength_unknown'=>'Unknown','ai_sales_correct_identity'=>'Correct identity manually','ai_sales_correct_identity_hint'=>'Corrected fields become manually verified and research will not overwrite them. Leave a field unchanged to keep it as is.','ai_sales_save_correction'=>'Save correction','ai_sales_saving'=>'Saving...','ai_sales_correction_failed'=>'Could not save the correction.','ai_sales_previous_evidence'=>'Previous verified evidence','ai_sales_latest_attempt'=>'Latest research attempt','ai_sales_latest_unknowns'=>'Still unknown after the latest attempt','ai_sales_attempted_at'=>'Attempted','ai_sales_manually_verified'=>'Manually verified','ai_sales_no_identity_changes'=>'No identity changes to save.','ai_sales_rerun_research'=>'Re-run research','ai_sales_retry_research'=>'Retry research','ai_sales_start_research'=>'Start research','ai_sales_researching'=>'Researching...','ai_sales_research_failed'=>'Company research could not be completed.','ai_sales_research_queued'=>'Research queued...','ai_sales_research_retrying'=>'Research will be retried automatically...','ai_sales_research_diagnostics'=>'Research diagnostics','ai_sales_research_job_failed'=>'Company research could not be completed. Please retry.','ai_sales_research_queue_failed'=>'Could not queue company research. Submit again to safely resume the same request.','ai_sales_research_connection_retry'=>'Connection interrupted. Retrying research status...','ai_sales_research_session_expired'=>'Your session has expired. Sign in again to resume checking the research.','ai_sales_company_information'=>'Company information','ai_sales_contacts'=>'Contacts','ai_sales_sales_opportunity'=>'Sales Opportunity','ai_sales_find_prospects'=>'Find prospects','ai_sales_search_company'=>'Search company','ai_sales_company_research'=>'Company Research','ai_sales_company_qualification'=>'Company Qualification','ai_sales_status_completed'=>'COMPLETED','ai_sales_status_researching'=>'RESEARCHING','ai_sales_status_failed'=>'FAILED','ai_sales_status_insufficient_evidence'=>'INSUFFICIENT EVIDENCE','ai_sales_status_pending'=>'PENDING','ai_sales_status_qualifying'=>'QUALIFYING','ai_sales_status_waiting'=>'WAITING','ai_sales_open_website'=>'Open website','ai_sales_open_source'=>'Open source','ai_sales_research_summary'=>'Summary','ai_sales_inventory_context'=>'Inventory context','ai_sales_research_findings'=>'Findings','ai_sales_sources_evidence'=>'Sources & evidence','ai_sales_corroborated'=>'corroborated','ai_sales_read_more'=>'Read more','ai_sales_read_less'=>'Read less','ai_sales_researched_at'=>'Researched','ai_sales_waiting_research'=>'Waiting for company research.','ai_sales_insufficient_evidence_message'=>'Not enough verified evidence was found to confirm this company\'s identity. Qualification was not run and any previous research was kept unchanged.','ai_sales_research_only_hint'=>'Research only — qualification, contacts and outreach will not run automatically.','ai_sales_previous_qualification'=>'Previous qualification','ai_sales_qualification_stale_badge'=>'STALE','ai_sales_qualification_stale'=>'Historical score — stale, not current.','ai_sales_qualification_not_rerun'=>'Qualification was not re-run because the latest research found insufficient verified evidence.','ai_sales_qualification_waiting_insufficient'=>'Research found insufficient verified evidence, so qualification was not run.','ai_sales_qualification_waiting_research'=>'Company research must be completed first.','ai_sales_qualification_waiting'=>'Waiting for automatic qualification.','ai_sales_qualification_failed'=>'Company qualification could not be completed.','ai_sales_retry_qualification'=>'Retry qualification','ai_sales_qualifying_company'=>'Qualifying company...','ai_sales_qualifying_text'=>'AI is evaluating the company as a potential AllStockControl prospect.','ai_sales_qualification_score'=>'Score','ai_sales_qualification_level'=>'Qualification','ai_sales_qualification_reason'=>'Reason','ai_sales_qualified_at'=>'Qualified','ai_sales_evidence_confidence'=>'Evidence confidence','ai_sales_contact_readiness'=>'Contact readiness','ai_sales_qualification_breakdown'=>'Scoring breakdown','ai_sales_qualification_evidence'=>'Evidence','ai_sales_qualification_points_of'=>'{points} of {max} points','ai_sales_qualification_model_version'=>'Model version','ai_sales_qualify_company'=>'Qualify','ai_sales_requalify_company'=>'Re-qualify','ai_sales_status_insufficient'=>'INSUFFICIENT','ai_sales_qualification_insufficient_message'=>'Not enough verified evidence to score this company reliably yet. This does not mean it is a poor fit.','ai_sales_qualification_dimension_business_fit'=>'Business fit','ai_sales_qualification_dimension_evidence_confidence'=>'Evidence confidence','ai_sales_qualification_dimension_contact_readiness'=>'Contact readiness','ai_sales_qualification_dimension_fit'=>'Business fit','ai_sales_qualification_dimension_confidence'=>'Evidence confidence','ai_sales_qualification_dimension_readiness'=>'Contact readiness','ai_sales_qualification_dimension_general'=>'General','ai_sales_qualification_criterion_own_inventory'=>'Own inventory','ai_sales_qualification_criterion_sku_complexity'=>'SKU complexity','ai_sales_qualification_criterion_warehouse_distribution'=>'Warehouse & distribution','ai_sales_qualification_criterion_icp_compatibility'=>'ICP compatibility','ai_sales_qualification_criterion_operational_needs'=>'Operational needs','ai_sales_qualification_criterion_multi_location'=>'Multiple locations','ai_sales_qualification_criterion_fit_cap'=>'Fit cap','ai_sales_qualification_criterion_identity_fields_verified'=>'Identity fields verified','ai_sales_qualification_criterion_official_sources'=>'Official sources','ai_sales_qualification_criterion_field_evidence_coverage'=>'Field evidence coverage','ai_sales_qualification_criterion_research_freshness'=>'Research freshness','ai_sales_qualification_criterion_corroboration'=>'Corroboration','ai_sales_qualification_criterion_conflict_penalty'=>'Conflict penalty','ai_sales_qualification_criterion_missing_activity_penalty'=>'Missing activity penalty','ai_sales_qualification_criterion_clamp_adjustment'=>'Score adjustment','ai_sales_qualification_verification_none'=>'No evidence','ai_sales_qualification_verification_verified'=>'Verified','ai_sales_qualification_verification_unverified'=>'Unverified','ai_sales_qualification_verification_not_verified'=>'Not verified','ai_sales_qualification_verification_partially_verified'=>'Partially verified','ai_sales_qualification_verification_inferred'=>'Inferred','ai_sales_qualification_verification_unknown'=>'Unknown','ai_sales_qualification_verification_official'=>'Official source','ai_sales_qualification_verification_official_published'=>'Officially published','ai_sales_qualification_verification_external'=>'External source','ai_sales_qualification_verification_externally_corroborated'=>'Externally corroborated','ai_sales_qualification_verification_manual'=>'Manual','ai_sales_qualification_verification_rejected'=>'Rejected','ai_sales_qualification_verification_corroborated'=>'Corroborated','ai_sales_qualification_stale_failed'=>'Qualification was not re-run because the latest research did not complete.','ai_sales_qualification_stale_newer'=>'A newer research run superseded this qualification.','ai_sales_qualification_stale_contacts'=>'Contact information changed since this qualification.','ai_sales_qualification_stale_identity'=>'Company identity changed since this qualification.','ai_sales_qualification_stale_model'=>'The qualification model changed since this score.','ai_sales_qualification_stale_legacy'=>'This historical score predates evidence-based qualification.','ai_sales_qualification_stale_inputs'=>'Qualification inputs changed since this score.','ai_sales_prospect_intro'=>'Search for companies that could benefit from AllStockControl.','ai_sales_ai_prospecting'=>'AI Prospecting','ai_sales_market_label'=>'Market','ai_sales_country_placeholder'=>'Dominican Republic','ai_sales_city_placeholder'=>'Santo Domingo','ai_sales_industry_placeholder'=>'Logistics','ai_sales_results_label'=>'Results','ai_sales_optional_suggestion'=>'Optional company suggestion','ai_sales_optional_suggestion_hint'=>'Suggest a company that should also be checked independently.','ai_sales_company_name_label'=>'Company name','ai_sales_website_label'=>'Website','ai_sales_search_prospects'=>'Search prospects','ai_sales_select_company_hint'=>'Select a company to view its sales information.','ai_sales_could_not_search_prospects'=>'Could not search prospects.','ai_sales_searching'=>'Searching...','ai_sales_discovery_connection_retry'=>'Connection interrupted. Retrying prospect search status...','ai_sales_discovery_session_expired'=>'Your session has expired. Sign in again to resume the prospect search.','ai_sales_discovery_status_failed'=>'Could not check prospect search.','ai_sales_discovery_invalid_response'=>'Invalid company discovery response.','ai_sales_discovery_failed'=>'Prospect discovery failed. Please try a new search.','ai_sales_discovery_processing'=>'AI is searching and analyzing companies...','ai_sales_discovery_queued'=>'Prospect search queued...','ai_sales_unknown_error'=>'Unknown error.','ai_sales_discovery_queue_connection_failed'=>'Connection failed while queueing prospect search. Submit again to safely resume the same request.','ai_sales_discovery_queue_failed'=>'Could not queue prospect search.','ai_sales_discovery_queue_failed_http'=>'Could not queue prospect search (HTTP {status}). Submit again to safely resume the same request.','ai_sales_country_industry_required'=>'Country and industry are required.','ai_sales_no_prospects_found'=>'No prospects found','ai_sales_no_prospects_hint'=>'Try changing the country, city or industry.','ai_sales_prospects_found'=>'Prospects found','ai_sales_companies_found'=>'{count} companies found.','ai_sales_results_count'=>'{count} results','ai_sales_unknown_company'=>'Unknown company','ai_sales_suggested'=>'Suggested','ai_sales_source_label'=>'Source','ai_sales_add_prospect'=>'Add prospect','ai_sales_adding'=>'Adding...','ai_sales_could_not_add_prospect'=>'Could not add prospect.','ai_sales_added'=>'Added','ai_sales_already_added'=>'Already added','ai_sales_added_research_failed'=>'Added · Research failed','ai_sales_qualifying'=>'Qualifying...','ai_sales_could_not_search_contacts'=>'Could not search company contacts.','ai_sales_could_not_load_contacts'=>'Could not load sales contacts.','ai_sales_invalid_contacts_response'=>'Invalid sales contacts response.','ai_sales_could_not_qualify_company'=>'Could not qualify company.','ai_sales_could_not_research_company'=>'Could not research company.','ai_sales_server_http_error'=>'Server returned HTTP {status} instead of JSON.','ai_sales_research_deferred'=>'Research completed, but these stages were deferred to stay within the time budget: {stages}. They were not marked failed and can be retried from their cards.','ai_sales_processing_alt'=>'Processing','ai_sales_no_description'=>'No description available.','ai_sales_loading_contacts'=>'Loading contacts...','ai_sales_loading_opportunity'=>'Loading sales opportunity...','ai_sales_no_opportunity'=>'No sales opportunity found.','ai_sales_stage_label'=>'Stage','ai_sales_next_action'=>'Next action','ai_sales_last_contact'=>'Last contact','ai_sales_score_reason'=>'Score reason','ai_sales_ai_summary'=>'AI Summary','ai_sales_error_loading_opportunity'=>'Error loading sales opportunity.','ai_sales_loading_conversations'=>'Loading conversations...','ai_sales_conversations'=>'Conversations','ai_sales_no_conversations'=>'No conversations found.','ai_sales_started_label'=>'Started','ai_sales_mark_as_unread'=>'Mark as unread','ai_sales_read_update_failed'=>'Read update failed.','ai_sales_error_loading_conversations'=>'Error loading conversations.','ai_sales_loading_messages'=>'Loading messages...','ai_sales_messages'=>'Messages','ai_sales_no_messages'=>'No messages found.','ai_sales_contact_label'=>'CONTACT','ai_sales_unknown_sender'=>'Unknown','ai_sales_ai_generated'=>'AI generated','ai_sales_message_sent'=>'Message sent','ai_sales_generate_ai_reply'=>'Generate AI reply','ai_sales_generating'=>'Generating...','ai_sales_could_not_generate_reply'=>'Could not generate AI sales reply.','ai_sales_error_generating_reply'=>'Error generating AI sales reply.','ai_sales_approving'=>'Approving...','ai_sales_could_not_approve'=>'Could not approve message.','ai_sales_error_approving'=>'Error approving sales message.','ai_sales_sending_label'=>'Sending...','ai_sales_could_not_send'=>'Could not send message.','ai_sales_error_sending'=>'Error sending sales message.','ai_sales_error_loading_messages'=>'Error loading messages.','ai_sales_searching_additional_contacts'=>'Searching for additional contacts...','ai_sales_unknown_contact'=>'Unknown contact','ai_sales_primary_contact'=>'Primary contact','ai_sales_contact_qualification_first'=>'Company qualification must be completed first.','ai_sales_contact_identity_first'=>'Company identity or official website information is required first.','ai_sales_searching_contacts'=>'Searching for contacts...','ai_sales_searching_contacts_hint'=>'AI is looking for relevant company contacts.','ai_sales_contact_search_failed'=>'Contact search could not be completed.','ai_sales_retry_contact_search'=>'Retry contact search','ai_sales_no_contacts_found_msg'=>'No verified relevant contacts were found.','ai_sales_searched_label'=>'Searched','ai_sales_contact_skipped_low'=>'Automatic contact search was skipped because the company received a LOW qualification.','ai_sales_waiting_contact_search'=>'Waiting for automatic contact search.','ai_sales_error_loading_contacts'=>'Error loading contacts.','ai_sales_unknown_industry'=>'Unknown industry','ai_sales_no_sales_companies'=>'No sales companies found.','ai_sales_error_loading_companies'=>'Error loading sales companies.','ai_sales_could_not_mark_read'=>'Could not mark company as read.','ai_sales_market_latam'=>'LATAM','ai_sales_market_sweden'=>'SWEDEN','ai_sales_market_other'=>'OTHER','ai_sales_market_europe'=>'EUROPE','ai_sales_language_automatic'=>'Automatic','ai_sales_language_english'=>'English','ai_sales_language_spanish'=>'Spanish','ai_sales_language_swedish'=>'Swedish','ai_sales_language_en'=>'English','ai_sales_language_es'=>'Spanish','ai_sales_language_sv'=>'Swedish','ai_sales_lead_stage_new'=>'NEW','ai_sales_lead_stage_contacted'=>'CONTACTED','ai_sales_lead_stage_replied'=>'REPLIED','ai_sales_lead_stage_interested'=>'INTERESTED','ai_sales_lead_stage_negotiation'=>'NEGOTIATION','ai_sales_lead_stage_demo'=>'DEMO','ai_sales_lead_stage_won'=>'WON','ai_sales_lead_stage_lost'=>'LOST','ai_sales_lead_stage_closed'=>'CLOSED','ai_sales_lead_stage_open'=>'OPEN','ai_sales_lead_stage_waiting_reply'=>'WAITING REPLY','ai_sales_lead_stage_qualified'=>'QUALIFIED','ai_sales_lead_stage_pending'=>'PENDING','ai_sales_lead_source_discovery'=>'DISCOVERY','ai_sales_lead_source_manual'=>'MANUAL','ai_sales_lead_source_suggested'=>'SUGGESTED','ai_sales_lead_source_ai_discovery'=>'AI DISCOVERY','ai_sales_lead_source_web'=>'WEB','ai_sales_lead_source_unknown'=>'UNKNOWN','ai_sales_source_type_discovery'=>'DISCOVERY','ai_sales_source_type_manual'=>'MANUAL','ai_sales_source_type_suggested'=>'SUGGESTED','ai_sales_source_type_ai_discovery'=>'AI DISCOVERY','ai_sales_source_type_web'=>'WEB','ai_sales_source_type_official_website'=>'OFFICIAL WEBSITE','ai_sales_source_type_company_website'=>'COMPANY WEBSITE','ai_sales_source_type_directory'=>'DIRECTORY','ai_sales_source_type_registry'=>'REGISTRY','ai_sales_source_type_search_result'=>'SEARCH RESULT','ai_sales_source_type_official_search_result'=>'OFFICIAL SEARCH RESULT','ai_sales_source_type_external_search_result'=>'EXTERNAL SEARCH RESULT','ai_sales_source_type_external'=>'EXTERNAL','ai_sales_source_type_social'=>'SOCIAL','ai_sales_source_type_linkedin'=>'LinkedIn','ai_sales_source_type_unknown'=>'UNKNOWN','ai_sales_contact_status_waiting'=>'WAITING','ai_sales_contact_status_searching'=>'SEARCHING','ai_sales_contact_status_failed'=>'FAILED','ai_sales_contact_status_not_found'=>'NOT FOUND','ai_sales_contact_status_skipped'=>'SKIPPED','ai_sales_contact_status_pending'=>'PENDING','ai_sales_contact_status_completed'=>'COMPLETED','ai_sales_contact_status_found'=>'FOUND','ai_sales_conversation_status_open'=>'OPEN','ai_sales_conversation_status_closed'=>'CLOSED','ai_sales_conversation_status_pending'=>'PENDING','ai_sales_conversation_status_waiting_reply'=>'WAITING REPLY','ai_sales_conversation_status_replied'=>'REPLIED','ai_sales_conversation_status_new'=>'NEW','ai_sales_channel_email'=>'EMAIL','ai_sales_channel_web'=>'WEB','ai_sales_channel_phone'=>'PHONE','ai_sales_channel_whatsapp'=>'WhatsApp','ai_sales_channel_linkedin'=>'LinkedIn','ai_sales_message_status_draft'=>'DRAFT','ai_sales_message_status_pending_approval'=>'PENDING APPROVAL','ai_sales_message_status_approved'=>'APPROVED','ai_sales_message_status_sent'=>'SENT','ai_sales_message_status_delivered'=>'DELIVERED','ai_sales_message_status_received'=>'RECEIVED','ai_sales_message_status_failed'=>'FAILED','ai_sales_message_status_sending'=>'SENDING','ai_sales_message_status_send_uncertain'=>'SEND UNCERTAIN','ai_sales_message_status_processing'=>'PROCESSING','ai_sales_message_status_pending'=>'PENDING','ai_sales_direction_inbound'=>'INBOUND','ai_sales_direction_outbound'=>'OUTBOUND','ai_sales_sender_type_ai'=>'AI','ai_sales_sender_type_contact'=>'CONTACT','ai_sales_sender_type_system'=>'SYSTEM','ai_sales_sender_type_user'=>'USER','ai_sales_sender_type_unknown'=>'UNKNOWN','ai_sales_qualification_preliminary'=>'Preliminary qualification','ai_sales_qualification_preliminary_message'=>'This assessment is preliminary: the available evidence is limited and the score may change after new research.','ai_sales_qualification_points_exceed_maximum'=>'exceeds maximum','ai_sales_qualification_breakdown_integrity_warning'=>'The stored scoring breakdown contains inconsistent contributions; re-qualify to regenerate it.','ai_sales_qualification_history'=>'Qualification history','ai_sales_qualification_history_loading'=>'Loading history...','ai_sales_qualification_history_empty'=>'No qualification history recorded yet.','ai_sales_qualification_history_failed'=>'Could not load qualification history.','ai_sales_qualification_history_current'=>'Current','ai_sales_qualification_history_historical'=>'Historical','ai_sales_outreach_title'=>'Initial outreach','ai_sales_outreach_generate'=>'Generate initial outreach','ai_sales_outreach_queued'=>'Outreach generation queued...','ai_sales_outreach_processing'=>'Generating outreach draft...','ai_sales_outreach_completed'=>'Outreach draft ready for review.','ai_sales_outreach_failed'=>'Outreach generation failed.','ai_sales_outreach_ineligible'=>'Recipient is not eligible for outreach.','ai_sales_outreach_language'=>'Outreach language','ai_sales_outreach_evidence_refs'=>'Evidence references','ai_sales_outreach_recipient'=>'Recipient','ai_sales_outreach_channel'=>'Channel','ai_sales_outreach_angle'=>'Commercial angle','ai_sales_outreach_product_refs'=>'Product references','ai_sales_outreach_confirm_eligibility'=>'I confirm this recipient may be contacted by email for this outreach','ai_sales_outreach_subject'=>'Subject','ai_sales_outreach_stale_reasons'=>'Eligibility / staleness','ai_sales_outreach_approve_exact'=>'Approve reviewed recipient, subject and content','ai_sales_outreach_send_exact'=>'Send approved email','ai_sales_outreach_regen_queued'=>'Regeneration queued; current draft is preserved until it succeeds.','ai_sales_outreach_register_opt_out'=>'Register opt-out / do not contact','ai_sales_outreach_opt_out_confirm'=>'Register opt-out? This blocks generation, approval and sending.','ai_sales_outreach_opt_out_registered'=>'Opt-out registered','ai_sales_outreach_generation_eligible'=>'Eligible to generate a draft','ai_sales_outreach_generation_blocked'=>'Not eligible to generate a draft','ai_sales_outreach_draft_note'=>'Generating a draft does not authorize sending. Communication eligibility is confirmed explicitly when the draft is approved.','ai_sales_outreach_confirmation_required'=>'Communication confirmation required','ai_sales_outreach_confirmation_confirmed'=>'Communication confirmed for this recipient','ai_sales_outreach_pending_approval'=>'Pending approval','ai_sales_outreach_state_approved'=>'Approved','ai_sales_outreach_state_stale'=>'Stale: context changed, regenerate','ai_sales_outreach_blocked_reasons'=>'Recipient blocked','ai_sales_outreach_reason_do_not_contact'=>'do not contact','ai_sales_outreach_reason_rejected_contact'=>'rejected contact','ai_sales_outreach_reason_suppressed_opt_out'=>'opted out / suppressed','ai_sales_outreach_reason_suppression_unverifiable'=>'suppression could not be verified','ai_sales_outreach_reason_unverified_email_channel'=>'email channel not verified','ai_sales_outreach_reason_missing_or_invalid_email'=>'missing or invalid email','ai_sales_outreach_reason_contact_company_mismatch'=>'contact does not belong to this company','ai_sales_outreach_reason_prior_outbound_exists'=>'prior outreach already exists','ai_sales_outreach_reason_material_context_changed'=>'material context changed','ai_sales_outreach_reason_missing_snapshot'=>'missing outreach snapshot, regenerate','ai_sales_outreach_reason_qualification_not_completed'=>'complete company qualification first','ai_sales_outreach_reason_qualification_level_insufficient'=>'qualification level must be MEDIUM or HIGH','ai_sales_outreach_reason_contact_search_not_completed'=>'complete contact search first','ai_sales_outreach_reason_qualification_reason_missing'=>'qualification reason is missing, requalify the company','ai_sales_outreach_reason_qualification_score_invalid'=>'qualification score is invalid, requalify the company','ai_sales_follow_up_title'=>'Commercial follow-up','ai_sales_follow_up_schedule'=>'Schedule follow-up','ai_sales_follow_up_cancel'=>'Cancel follow-up','ai_sales_follow_up_cancel_confirm'=>'Cancel this follow-up? Its draft will no longer be approvable or sendable. History is kept.','ai_sales_follow_up_step'=>'Step','ai_sales_follow_up_due'=>'Due','ai_sales_follow_up_state_scheduled'=>'Scheduled','ai_sales_follow_up_state_due'=>'Due, waiting for draft preparation','ai_sales_follow_up_state_processing'=>'Preparing draft','ai_sales_follow_up_state_draft_prepared'=>'Draft prepared for review','ai_sales_follow_up_state_cancelled'=>'Cancelled','ai_sales_follow_up_state_failed'=>'Failed','ai_sales_follow_up_review_draft'=>'Review draft below','ai_sales_follow_up_reason'=>'Reason','ai_sales_follow_up_note'=>'Follow-ups only prepare a draft for your review. Nothing is approved or sent automatically.','ai_sales_follow_up_reason_commercial_reply_received'=>'a commercial reply was received','ai_sales_follow_up_reason_inbound_pending_review'=>'an inbound message needs operator review','ai_sales_follow_up_reason_opt_out_hold'=>'opt-out pending review','ai_sales_follow_up_reason_communication_hold'=>'communication hold pending review','ai_sales_follow_up_reason_hard_bounce_hold'=>'hard bounce pending review','ai_sales_follow_up_reason_soft_bounce_hold'=>'soft bounce not resolved','ai_sales_follow_up_reason_suppressed_opt_out'=>'recipient suppressed / opted out','ai_sales_follow_up_reason_do_not_contact'=>'do not contact','ai_sales_follow_up_reason_conversation_closed'=>'conversation closed','ai_sales_follow_up_reason_identity_changed'=>'recipient identity changed','ai_sales_follow_up_reason_lead_ineligible'=>'lead no longer eligible','ai_sales_follow_up_reason_anchor_not_sent'=>'previous message was not sent','ai_sales_follow_up_reason_anchor_evidence_missing'=>'no delivery evidence for the previous message','ai_sales_follow_up_reason_send_uncertain_unresolved'=>'an uncertain send is unresolved','ai_sales_follow_up_reason_active_draft_conflict'=>'another draft is active','ai_sales_follow_up_reason_active_job_conflict'=>'another job is active','ai_sales_follow_up_reason_max_steps_reached'=>'maximum follow-ups reached','ai_sales_follow_up_reason_interval_not_elapsed'=>'interval has not elapsed yet','ai_sales_follow_up_reason_operator_cancelled'=>'cancelled by the operator','ai_sales_follow_up_reason_recipient_ineligible'=>'recipient not eligible','ai_sales_follow_up_reason_eligibility_unverifiable'=>'eligibility could not be verified','ai_sales_follow_up_reason_draft_discarded'=>'borrador descartado','ai_sales_follow_up_reason_follow_up_job_missing'=>'falta el trabajo de seguimiento asociado','ai_sales_follow_up_reason_follow_up_job_inconsistent'=>'el trabajo de seguimiento asociado es inconsistente','ai_sales_follow_up_reason_recipient_mismatch'=>'el destinatario no coincide con el registrado','ai_sales_follow_up_reason_draft_not_prepared'=>'el borrador no está preparado','ai_sales_follow_up_reason_follow_up_reference_mismatch'=>'la referencia al correo anterior no coincide','ai_sales_follow_up_reason_already_sent'=>'ya fue enviado',
		'ai_sales_outreach_generation_method'=>'Generation','ai_sales_outreach_method_ai'=>'AI-generated','ai_sales_outreach_method_fallback'=>'Deterministic fallback','ai_sales_outreach_model'=>'Model','ai_sales_outreach_failure_category'=>'Failure category','ai_sales_outreach_correlation_id'=>'Correlation ID','ai_sales_outreach_personalization'=>'Personalization','ai_sales_outreach_personalized'=>'Personalized with company evidence','ai_sales_outreach_generic_grounded'=>'Grounded but generic','ai_sales_outreach_exploratory'=>'Exploratory (insufficient evidence)','ai_sales_outreach_assertions'=>'Assertions','ai_sales_outreach_preliminary'=>'preliminary','ai_sales_outreach_evidence_used'=>'Evidence used','ai_sales_outreach_approval_blocked'=>'Approval blocked: confirm communication eligibility for this recipient first, then approve.','ai_sales_outreach_kind_company_fact'=>'Company fact','ai_sales_outreach_kind_product_capability'=>'Product capability','ai_sales_outreach_kind_opportunity'=>'Opportunity',
		'ai_sales_inbound_review_title'=>'Inbound review','ai_sales_inbound_review_empty'=>'No inbound events pending review.','ai_sales_inbound_review_failed'=>'Could not load inbound events.','ai_sales_inbound_class_commercial_reply'=>'Commercial reply','ai_sales_inbound_class_opt_out'=>'Opt-out','ai_sales_inbound_class_out_of_office'=>'Out of office','ai_sales_inbound_class_auto_reply'=>'Auto-reply','ai_sales_inbound_class_hard_bounce'=>'Hard bounce','ai_sales_inbound_class_soft_bounce'=>'Soft bounce','ai_sales_inbound_class_ambiguous'=>'Ambiguous','ai_sales_inbound_class_unclassified'=>'Unclassified','ai_sales_inbound_action_confirm_opt_out'=>'Confirm opt-out (suppress)','ai_sales_inbound_action_release_hold'=>'Release hold','ai_sales_inbound_action_dismiss'=>'Dismiss','ai_sales_inbound_action_override'=>'Override classification','ai_sales_inbound_override_reason_prompt'=>'Reason for classification override (required)','ai_sales_inbound_action_failed'=>'Action failed.','ai_sales_inbound_from'=>'From','ai_sales_inbound_affected_recipient'=>'Affected recipient','ai_sales_inbound_blocking_email'=>'Blocked email','ai_sales_inbound_hold_status'=>'Hold','ai_sales_inbound_blocking_events'=>'Blocking events','ai_sales_inbound_evidence'=>'Evidence','ai_sales_inbound_action_confirm_suppression'=>'Confirm suppression','ai_sales_inbound_action_confirm_hard_bounce'=>'Confirm hard bounce (suppress)',
		// Phase 2 contact discovery + qualification status.
		'ai_sales_status_processing' => 'PROCESSING',
		'ai_sales_contact_type_named' => 'Named contact',
		'ai_sales_contact_department_inventory_warehouse' => 'Inventory / Warehouse',
		'ai_sales_contact_department_purchasing' => 'Purchasing',
		'ai_sales_contact_department_logistics' => 'Logistics',
		'ai_sales_contact_department_operations' => 'Operations',
		'ai_sales_contact_department_management' => 'Management',
		'ai_sales_contact_department_sales' => 'Sales',
		'ai_sales_contact_department_support' => 'Support',
		'ai_sales_contact_department_generic' => 'General',
		'ai_sales_contact_department_other' => 'Other',
		'ai_sales_contact_type_department' => 'Department',
		'ai_sales_contact_type_generic' => 'Generic contact',
		'ai_sales_contact_type_phone' => 'Phone',
		'ai_sales_contact_type_whatsapp' => 'WhatsApp',
		'ai_sales_contact_type_form' => 'Contact form',
		'ai_sales_contact_verification_official_published' => 'Official published',
		'ai_sales_contact_verification_externally_corroborated' => 'Externally corroborated',
		'ai_sales_contact_verification_unverified' => 'Unverified',
		'ai_sales_contact_verification_manual' => 'Manual',
		'ai_sales_contact_verification_verified' => 'Verified','ai_sales_contact_verification_inferred' => 'Inferred','ai_sales_contact_verification_rejected' => 'Rejected','ai_sales_contact_type_email' => 'Email','ai_sales_contact_type_linkedin' => 'LinkedIn',
		'ai_sales_find_contacts' => 'Find contacts',
		'ai_sales_rerun_contact_discovery' => 'Re-run contact discovery',
		'ai_sales_retry_contact_discovery' => 'Retry contact discovery',
		'ai_sales_contact_discovery_queued' => 'Contact discovery queued...',
		'ai_sales_contact_discovery_retrying' => 'Contact discovery will be retried automatically...',
		'ai_sales_contact_discovery_completed' => 'Contact discovery completed.',
		'ai_sales_contact_discovery_no_contacts' => 'No new verified contacts were found.',
		'ai_sales_contact_discovery_failed' => 'Contact discovery could not be completed.',
		'ai_sales_contact_discovery_hint' => 'Looking for verified public contact channels. No message will be sent.',
		'ai_sales_contact_discovery_diagnostics' => 'Contact discovery diagnostics',
		'ai_sales_contact_discovery_connection_retry' => 'Connection interrupted. Retrying contact discovery status...',
		'ai_sales_contact_discovery_session_expired' => 'Your session has expired. Sign in again to resume checking contact discovery.',
		'ai_sales_contact_discovery_queue_failed' => 'Could not queue contact discovery. Submit again to safely resume the same request.',
		'ai_sales_contact_status_queued' => 'QUEUED',
		'ai_sales_contact_status_processing' => 'PROCESSING',
		'ai_sales_contact_status_retrying' => 'RETRYING',
		'ai_sales_contact_status_no_contacts' => 'NO CONTACTS',
		'ai_sales_contacts_empty' => 'No contacts yet',
		'ai_sales_contacts_empty_hint' => 'Run contact discovery to look for verified public contact channels.',
		'ai_sales_contact_email' => 'Email',
		'ai_sales_contact_phone' => 'Phone',
		'ai_sales_contact_whatsapp' => 'WhatsApp',
		'ai_sales_contact_form' => 'Contact form',
		'ai_sales_open_contact_form' => 'Open contact form',
		'ai_sales_contact_discovered_at' => 'Discovered',
		'ai_sales_contact_relevance' => 'Relevance',
		'ai_sales_contact_confidence' => 'Confidence',
		'ai_sales_contact_evidence' => 'Evidence',
		// Company Research diagnostics: localized user
		// messages; raw codes stay in expanded details.
		'ai_sales_level_high' => 'HIGH',
		'ai_sales_source_official_website' => 'official website',
		'ai_sales_source_external' => 'external source',
		'ai_sales_source_social' => 'social profile',
		'ai_sales_page_homepage' => 'homepage',
		'ai_sales_page_about' => 'about',
		'ai_sales_page_contact' => 'contact',
		'ai_sales_page_catalogue' => 'catalogue',
		'ai_sales_page_other' => 'page',
		'ai_sales_level_medium' => 'MEDIUM',
		'ai_sales_level_low' => 'LOW',
		'ai_sales_diag_insufficient_evidence' => 'Not enough verified evidence was found to confirm this company\'s identity.',
		'ai_sales_diag_no_official_website' => 'No official company website could be confirmed.',
		'ai_sales_diag_official_website_unreachable' => 'The official company website could not be reached.',
		'ai_sales_diag_identity_not_corroborated' => 'The company identity could not be corroborated by independent sources.',
		'ai_sales_diag_conflicting_identity' => 'Sources disagree about this company\'s identity.',
		'ai_sales_diag_research_timeout' => 'The research took too long and timed out. It will be retried automatically.',
		'ai_sales_diag_provider_unavailable' => 'The research provider was unavailable. It will be retried automatically.',
		'ai_sales_diag_provider_error' => 'The research provider returned an error.',
		'ai_sales_diag_invalid_provider_response' => 'The research provider returned an unreadable response.',
		'ai_sales_diag_company_busy' => 'Another research or downstream stage is already running for this company.',
		'ai_sales_diag_worker_interrupted' => 'The research worker was interrupted before finishing. The job was recovered for retry.',
		'ai_sales_diag_company_not_found' => 'The company no longer exists.',
		'ai_sales_diag_invalid_company' => 'The company data is not valid for research.',
		'ai_sales_diag_total_timeout' => 'The research ran out of its time budget before enough evidence was verified.',
		'ai_sales_diag_evidence_timeout' => 'Evidence retrieval ran out of its time budget.',
		'ai_sales_diag_no_evidence' => 'No usable evidence was retrieved for this company.',
		'ai_sales_diag_no_accepted_evidence' => 'Retrieved evidence did not pass verification for this company.',
		'ai_sales_diag_transient_research_failure' => 'Company research was interrupted by a temporary problem. It will be retried automatically.',
		'ai_sales_diag_transient_research_failed' => 'Company research was interrupted by a temporary problem and could not be completed. Please retry.',
		'ai_sales_diag_official_retrieval_timeout' => 'Retrieving the official company website timed out.',
		'ai_sales_diag_official_retrieval_failed' => 'The official company website could not be retrieved.',
		'ai_sales_diag_external_search_timeout' => 'Searching for corroborating sources timed out.',
		'ai_sales_diag_external_search_failed' => 'Searching for corroborating sources failed.',
		'ai_sales_diag_evidence_budget_exhausted' => 'Evidence retrieval ran out of its time budget.',
		'ai_sales_diag_total_budget_exhausted' => 'The research ran out of its time budget before enough evidence was verified.',
		'ai_sales_diag_connection_failed' => 'A source could not be reached.',
		'ai_sales_diag_dns_resolution_failed' => 'A source address could not be resolved.',
		'ai_sales_diag_dns_timeout' => 'Resolving a source address timed out.',
		'ai_sales_diag_request_timeout' => 'Retrieving a source timed out.',
		'ai_sales_diag_name_mismatch' => 'The name found in the evidence does not match this company.',
		'ai_sales_diag_analysis_rejected' => 'The analysis result did not pass verification and was discarded.',
		'ai_sales_diag_ai_provider_failed' => 'The AI provider failed during the analysis.',
		'ai_sales_diag_insufficient_page_text' => 'A retrieved page contained too little usable text.',
		'ai_sales_diag_official_content_parked' => 'The official website appears parked or placeholder, so it is not company evidence.',
		'ai_sales_diag_official_content_unrelated' => 'Official content was retrieved but could not be related to this company.',
		'ai_sales_diag_official_text_too_thin' => 'Official content was retrieved but contained too little relevant text to research the company.',
		'ai_sales_diag_official_snippet_too_thin' => 'Official search snippets contained too little relevant text to research the company.',
		'ai_sales_diag_external_uncorroborated_only' => 'Only uncorroborated external evidence was found; identity could not be established safely.',
		'ai_sales_diag_robots_disallowed' => 'The website\'s robots rules do not allow reading the needed pages.',
		'ai_sales_diag_robots_crawl_delay_exceeds_budget' => 'The website asks crawlers to wait longer than the research time budget allows.',
		'ai_sales_diag_unsupported_content_type' => 'A source returned a content type that cannot be read as evidence.',
		'ai_sales_diag_budget_exceeded' => 'The research exceeded its size or time budget.',
		'ai_sales_diag_tls_failed' => 'The secure connection to a source failed (TLS/certificate).',
		'ai_sales_diag_invalid_http_response' => 'A source returned an invalid response.',
		'ai_sales_diag_truncated_response' => 'A source response was cut off before it finished.',
		'ai_sales_diag_response_too_large' => 'A source response was too large to read safely.',
		'ai_sales_diag_http_status' => 'A source answered with HTTP status {status}.',
		'ai_sales_diag_blocked_source' => 'A source address was blocked for safety reasons.',
		'ai_sales_diag_redirect_problem' => 'A source redirected in a way that could not be followed safely.',
		'ai_sales_diag_unsupported_content' => 'A source uses a format or encoding that cannot be read.',
		'ai_sales_diag_invalid_address' => 'A source address is not valid for research.',
		'ai_sales_diag_generic' => 'Part of the research could not be completed. See the technical details.',
		'ai_sales_diag_technical_details' => 'Technical details',
		'ai_sales_diag_stage_retrieved' => 'retrieved {count}',
		'ai_sales_diag_stage_rejected' => 'rejected {count}',
		'ai_sales_diag_stage_duration' => 'duration {duration}',
		'ai_sales_diag_value_yes' => 'yes',
		'ai_sales_diag_value_no' => 'no',
		'ai_sales_stage_dns' => 'Address lookup (DNS)',
		'ai_sales_stage_ssrf_validation' => 'Address safety check',
		'ai_sales_stage_tls' => 'Secure connection (TLS)',
		'ai_sales_stage_robots' => 'Robots rules',
		'ai_sales_stage_redirects' => 'Redirects',
		'ai_sales_stage_http' => 'Page download (HTTP)',
		'ai_sales_stage_parsing' => 'Page reading',
		'ai_sales_stage_extraction' => 'Text extraction',
		'ai_sales_stage_evidence_validation' => 'Evidence verification',
		'ai_sales_stage_ai' => 'AI analysis',
		'ai_sales_stage_budget' => 'Time budget',
		'ai_sales_stage_evidence' => 'Evidence retrieval',
		'ai_sales_stage_status_ok' => 'completed',
		'ai_sales_stage_status_partial' => 'partially completed',
		'ai_sales_stage_status_timeout' => 'timed out',
		'ai_sales_stage_status_failed' => 'failed',
		'ai_sales_stage_status_rejected' => 'rejected',
		'ai_sales_stage_status_skipped' => 'skipped',
		'ai_sales_detail_retrieved_count' => 'Pages retrieved',
		'ai_sales_detail_accepted_evidence_count' => 'Accepted evidence',
		'ai_sales_detail_rejected_count' => 'Rejected pages',
		'ai_sales_detail_accepted_source_count' => 'Accepted sources',
		'ai_sales_detail_rejected_source_count' => 'Rejected sources',
		'ai_sales_detail_verified_claim_count' => 'Verified findings',
		'ai_sales_detail_inferred_claim_count' => 'Inferred findings',
		'ai_sales_detail_unknown_claim_count' => 'Unknown findings',
		'ai_sales_detail_rejected_claim_count' => 'Rejected findings',
		'ai_sales_detail_rejected_field_count' => 'Rejected fields',
		'ai_sales_detail_dropped_claim_count' => 'Dropped findings',
		'ai_sales_detail_remapped_claim_count' => 'Remapped findings',
		'ai_sales_detail_event_count' => 'Diagnostic events',
		'ai_sales_detail_byte_count' => 'Bytes read',
		'ai_sales_detail_elapsed_ms' => 'Total duration',
		'ai_sales_detail_duration_ms' => 'Duration',
		'ai_sales_detail_evidence_elapsed_ms' => 'Evidence retrieval duration',
		'ai_sales_detail_ai_elapsed_ms' => 'AI analysis duration',
		'ai_sales_detail_evidence_budget_seconds' => 'Evidence time budget (s)',
		'ai_sales_detail_total_budget_seconds' => 'Total time budget (s)',
		'ai_sales_detail_ai_budget_seconds' => 'AI time budget (s)',
		'ai_sales_detail_ai_started' => 'AI analysis started',
		'ai_sales_detail_ai_status' => 'AI analysis status','ai_sales_detail_official_pages_retrieved'=>'Official pages retrieved','ai_sales_detail_official_contacts_found'=>'Official contacts found','ai_sales_detail_official_retrieval_failures'=>'Official retrieval failures','ai_sales_detail_evidence_urls_total'=>'Evidence URLs','ai_sales_detail_evidence_urls_official'=>'Official evidence URLs','ai_sales_detail_evidence_urls_ignored'=>'Ignored evidence URLs','ai_sales_detail_external_search_results'=>'External search results','ai_sales_detail_external_contacts_found'=>'External contacts found','ai_sales_detail_external_skipped'=>'External search skipped','ai_sales_detail_ai_used'=>'AI used','ai_sales_detail_rejected_external_fields'=>'Rejected external fields',
		'ai_sales_detail_failure_class' => 'Failure type',
		'ai_sales_detail_failure_code' => 'Failure reason',
		'ai_sales_detail_gate_code' => 'Evidence gate reason',
		'ai_sales_detail_code' => 'Reason',
		'ai_sales_detail_execution_profile' => 'Execution profile',
		'ai_sales_failure_class_transient' => 'Temporary — will be retried',
		'ai_sales_failure_class_permanent' => 'Permanent',
		'ai_sales_failure_class_genuine_insufficient_evidence' => 'Genuinely insufficient evidence',
		'ai_sales_ai_status_not_started' => 'not started',
		'ai_sales_ai_status_skipped' => 'skipped',
		'ai_sales_ai_status_failed' => 'failed',
		'ai_sales_ai_status_completed' => 'completed',
		'ai_sales_ai_status_running' => 'running',
		'ai_sales_unknown_verified_name' => 'The verified company name could not be established from the evidence.',
		'ai_sales_unknown_verified_country' => 'The verified country could not be established from the evidence.',
		'ai_sales_unknown_verified_city' => 'The verified city could not be established from the evidence.',
		'ai_sales_unknown_verified_activity' => 'The verified activity could not be established from the evidence.',
		'ai_sales_unknown_claims_removed' => 'Some proposed findings could not be verified from the evidence and were removed.',
		'ai_sales_unknown_research_timeout' => 'Research timed out before the analysis could be completed.',
		'pricing_max_members'  => 'Max users',
		'pricing_max_admins'   => 'Max admins',
		'pricing_max_branches' => 'Max branches',
		'pricing_max_products' => 'Max products',
		'pricing_as_agreed'    => 'As agreed',
		'pricing_shipping'     => 'Shipment tracking service',
		'pricing_priority'     => 'Priority support',

		// footer
		'footer_rights'        => 'All rights reserved.',
		'footer_contact_title' => 'Contact us',
		'footer_name'          => 'Your name',
		'footer_email'         => 'Your email',
		'footer_message'       => 'Your message',
		'footer_send'          => 'Send',

		// Privacy & GDPR
		'gdpr_title' 		  => 'GDPR-policy',
		'terms_title' 		  => 'Terms of Use',

		// signup checks
		'signup_terms_prefix' => 'I accept the',
		'signup_terms_link'   => 'terms and conditions',
		'signup_terms_suffix' => 'of use of AllStockControl',
		'signup_privacy_text' => 'for personal data processing. GDPR (EU) and applicable laws apply.',

		// footer seo links
		'footer_seo_title'        => 'Inventory Management Solutions',
		// 'footer_seo_inventory'   => 'Inventory management software',
		'footer_seo_smallbiz'    => 'Inventory software for small businesses',
		'footer_seo_cloud'       => 'Cloud-based inventory system',
		'footer_seo_multilocation'=> 'Multi-location stock control',
		'footer_seo_pricing'     => 'Inventory software pricing',

		// IN LOGs page
		// Header:
		'header_products' => 'Products',
		'header_storage' => 'Storage',
		'header_customers' => 'Customers',
		'header_shipping' => 'Shipping',
		'header_sales' => 'Sales',
		'header_payments' => 'Payments',
		'header_Reports' => 'Reports',
		'header_settings' => 'Settings',
		'header_system_admin' => 'System Administration',
		'header_logout' => 'Log out',

		// profile page
		'profile_greeting' => 'Hello, ',
		'user_fallback_name' => 'User',

		// info box
		'welcome_title' => 'Welcome to',
		'welcome_desc' => 'You now have full access to our stock management platform, giving you complete control over inventory tracking and optimization. Where will efficiency take your business today?',

		//small boxes
		'smallbox_my_info' => 'My info',
		'smallbox_selected_pack' => 'Selected Pack',
		'smallbox_company_data' => 'Company data',
		'smallbox_spot' => 'Spot',

		'smallbox_members' => 'Members',
		'smallbox_products_limit' => 'Products limit',

		'smallbox_name' => 'Name',

		//small box buttons
		'edit_my_data' => 'Update info',
		'subscription' => 'Subscription',
		'add_members' => 'Add members',
		'manage_companies' => 'Manage companies',
		'complete_company_profile' => 'Complete company profile',

		// content titles
		'user_list' => 'User List',
		'products_list' => 'Products List',
		'storage_list' => 'Storage List',
		'customers_list' => 'Customers List',
		'sales_list' => 'Sales List',
		'payments_list' => 'Payments List',
		'notifications' => 'Notifications',

		// Forms
		'edit_profile_title' => 'Edit my profile',
		'upgrade_your_plan' => 'Upgrade your plan',
		'select_a_subscription_pack' => 'Select a subscription pack',
		'add_edit_company_title' => 'Add or Edit Company or Affiliate',
		'add_member_title' => 'Add a new member to your company',
		'edit_member_title' => 'Edit member information',
		'company_info' => 'Company info',
		'add_product_title' => 'Add a new product',
		'product_form_simple_intro' => 'Add a new product to your inventory. Fill in the required fields and click "Save" to add the product to your stock list.',
		'show_advanced_options' => 'Show advanced options',
		'hide_advanced_options' => 'Hide advanced options',
		'add_category_or_subcategory' => 'Add a new category or subcategory',
		'product_options' => 'Product options',
		'edit_product_title' => 'Edit Product',
		'delete_product_title' => 'Delete Product',
		'storage_options' => 'Storage options',
		'add_or_edit_slot' => 'Add or edit slot',
		'add_or_edit_storage' => 'Add or edit storage',
		'slot_options' => 'Slot options',
		'add_customer_title' => 'Add a new customer',
		'customer_data' => 'Customer data',
		'customer_reference' => 'Customer reference',
		'customer_options' => 'Customer options',
		'edit_customer_title' => 'Edit Customer',
		'delete_customer_title' => 'Delete Customer',
		'create_sale_title' => 'Create a new sale',
		'method_of_payment' => 'Method of payment',
		'sale_options' => 'Sale options',
		'edit_sale_title' => 'Edit Sale',
		'delete_sale_title' => 'Delete Sale',
		'crete_payment_title' => 'Create a new payment',
		'payment_options' => 'Payment options',

		'estimated_cost' => 'Estimated cost',
		'select_extra_service' => 'Select extra service',
		'confirm_delete_product' => 'Are you sure you want to delete this product?',
		'confirm_delete_customer' => 'Are you sure you want to delete this customer?',
		'confirm_delete_sale' => 'Are you sure you want to delete this sale and all associated data?',
		'confirm_delete_payment' => 'Are you sure you want to delete this payment?',

		'form_drop_image' => 'Drop image here or click to select',
		'form_name' => 'Name',
		'form_surname' => 'Surname',
		'form_birthday' => 'Birthdate',
		'form_country_code' => 'Country Code',
		'form_user_role' => 'User Role',
		'select_document_type' => 'Select document type',

		'company_name' => 'Company Name',
		'organization_no' => 'Organization No.',
		'company_address' => 'Company Address',
		'company_country_code' => 'Country Code',
		'company_phone' => 'Company Phone',

		'slot_name' => 'Slot name',
		'current_capacity' => 'Current capacity',
		'max_capacity' => 'Max capacity',

		'customer_type' => 'Customer type',
		'document_type' => 'Document type',
		'document_no' => 'Document No.',
		'references_1' => 'Reference 1',
		'references_1_phone' => 'Reference 1 Phone',
		'references_2' => 'Reference 2',
		'references_2_phone' => 'Reference 2 Phone',

		'person_who_pays' => 'Person who pays',

		'product_search' => 'Search products',
		'storage_or_product_no' => 'Storage/Product No.',
		'search_slot' => 'Search slot',
		'search_customer' => 'Search customer',
		'search_sale' => 'Search sale',
		'search_payment' => 'Search payment',
		'search_messages' => 'Search Messages',
		'select_a_notification' => 'Select a notification',

		'enter_name_or_document' => 'Enter name or document no.',
		'enter_product_name' => 'Enter product name',
		'mark_category' => 'Mark / Category',
		'model' => 'Model',
		'sub_model' => 'Sub/Model',
		'message' => 'Message',

		// Onboarding Guide
		'get_your_inventory_ready' => 'Get your inventory ready',

		'track_your_progress' => 'Track your progress',
		'company_setup' => 'Complete your company profile',
		'create_first_product' => 'Create your first product',
		'add_first_customer' => 'Add your first customer',
		'record_your_first_sale' => 'Record your first sale',

		'first_company_reward_eyebrow' => 'Company profile completed.',
		'first_company_reward_title' => 'Your company is ready!',
		'first_company_reward_description' => 'Great! Your company profile is now set up. You\'re one step closer to getting your inventory ready.',

		'track_desc' => 'Here you can see the steps needed to set up your inventory.',
		'first_product_desc' => 'Start by adding a product to your inventory. It takes less than a minute.',
		'first_customer_desc' => 'Create your first customer profile to manage and track your sales more easily.',
		'first_sale_desc' => 'Record your first sale and see how your inventory updates in real time.',

		'first_client_reward_eyebrow' => 'First customer added.',
		'first_client_reward_title' => 'Your first customer is ready!',
		'first_client_reward_description' => 'Great! You\'ve added your first customer. You can now use their profile when recording sales.',
		'view_my_customer' => 'View my customer',
		'create_another_customer' => 'Create another customer',

		'first_sale_reward_eyebrow' => 'First sale recorded.',
		'first_sale_reward_title' => 'You made your first sale!',
		'first_sale_reward_description' => 'Great! You\'ve recorded your first sale and your inventory has been updated. Your setup is now complete.',
		'view_my_sale' => 'View my sale',
		'go_to_dashboard' => 'Go to dashboard',

		'next' => 'Next',
		'back' => 'Back',
		'done' => 'Done',

		// Onboarding Guide - Tooltips
		'welcome_to_allstockcontrol' => 'Welcome to AllStockControl!',
		'start_your_inventory' => 'Start your inventory journey',
		'welcome_first_product_description' => 'Let\'s get started by creating your first product. This will help you understand how to manage your inventory effectively.',
		'create_first_product_help' => 'Click here to create your first product and start managing your inventory.',
		'create_my_first_product' => 'Create my first product',
		'explore_dashboard_first' => 'Explore the dashboard first',

		'first_product_reward_eyebrow' => 'First product created.',
		'first_product_reward_title' => 'Your first milestone is complete!',
		'first_product_reward_description' => 'Great job! You\'ve completed your first inventory milestone. Here\'s a small reward to celebrate.',
		'view_my_product' => 'View my product',
		'create_another_product' => 'Create another product',

		// Payment
		'non_payment_message' => 'This subscription is currently inactive for non-payment!',
		'non_payment_message_reactivate' => 'Your subscription has been deactivated due to non-payment. If you wish to continue using the AllStockControl stock control system, please check payment details and reactivate your subscription.',

		'your_free_trial_has_expired' => 'Your 30-day trial package has expired!',
		'trial_expired_desc' => 'Your 30-day trial package has expired. If you wish to continue using the AllStockControl stock control system, please choose one of our subscription packages that best suits your needs.',
		'trial_expired_warning' => 'If you do not upgrade your package, all data saved up to this point will be deleted within 14 days.',

		// Products
		'single_unit' => 'Single unit',
		'multi_pack' => 'Multi-pack',
		'product_name' => 'Product name',
		'hs_code' => 'Tariff fraction (HS Code)',
		'type' => 'Type',
		'qty' => 'Qty.',
		'stock' => 'Stock',
		'export' => 'Export',
		'units' => 'Units',
		'weight_unit' => 'weight / unit',
		'total_weight' => 'Total weight',
		'year' => 'Year',
		'currency' => 'Currency',
		'price' => 'Price',
		'purpose' => 'Purpose',

		'uncategorized' => 'Uncategorized',
		'no_model' => 'No model assigned',
		'no_submodel' => 'No sub/model assigned',

		// Buttons
		'cancel' => 'Cancel',
		'update' => 'Update',
		'upgrade' => 'Upgrade',
		'create_affiliate' => 'Create Affiliate',
		'ok' => 'Ok',
		'confirm' => 'Confirm',
		'create' => 'Create',
		'delete_account' => 'Delete Account',
		'create_product' => 'Create Product',
		'create_category' => 'Create Category',
		'new_mark' => 'New Mark',
		'new_model' => 'New Model',
		'new_submodel' => 'New Sub/Model',
		'request_product' => 'Request product',
		'edit_product' => 'Edit Product',
		'delete_product' => 'Delete Product',
		'storage_menu' => 'Storage Menu',
		'manage_slots' => 'Manage Slots',
		'manage_storage' => 'Manage Storage',
		'create_slot' => 'Create Slot',
		'add_storage' => 'Add Storage',
		'select_slot' => 'Select a slot',
		'save_changes' => 'Save changes',
		'delete_slot' => 'Delete Slot',
		'create_customer' => 'Create Customer',
		'edit_customer' => 'Edit Customer',
		'delete_customer' => 'Delete Customer',
		'create_sale' => 'Create Sale',
		'reactivate_subscription' => 'Reactivate Subscription',
		'upgrade_package' => 'Upgrade your Package',
		'edit_sale' => 'Edit Sale',
		'more_information' => 'More Information',
		'delete_sale' => 'Delete Sale',
		'make_payment' => 'Make a Payment',
		'edit_payment' => 'Edit Payment',
		'delete_payment' => 'Delete Payment',
		'send' => 'Send',

		// Global arrays
		'package_descriptions' => [
			'try_pack' => 'Try our inventory management software for free for 30 days. No credit card required.',
			'starter_pack' => 'Ideal for freelancers and very small businesses starting with inventory control.',
			'basic_pack' => 'Perfect for small shops that need better control of products and stock movements.',
			'business_pack' => 'Designed for growing businesses managing inventory across multiple locations.',
			'growth_pack' => 'For businesses scaling operations with multiple locations and teams.',
			'scale_pack' => 'Built for large operations that require performance, control, and scalability.',
			'enterprise_pack' => 'Custom inventory solution for large organizations. Contact us for a tailored plan.'
		],

		'document_types' => [
			'national_id_cedula' => 'National ID / Cedula',
			'passport' => 'Passport',
			'driver_license' => 'Driver License',
			'social_security_card' => 'Social Security Card',
			'tax_id' => 'Tax ID',
			'other' => 'Other',
		],

		'general_status' => [
			'active' => 'Active',
			'inactive' => 'Inactive'
		],

		'customer_types' => [
			'regular' => 'Regular',
			'vip' => 'VIP',
			'wholesale' => 'Wholesale',
			'retail' => 'Retail',
			'online' => 'Online',
			'other' => 'Other',
		],

		// messages
		'no_marks_found' => 'No marks found',
		'no_models_found' => 'No models found for this brand',
		'no_submodels_found' => 'No sub/models found for this model',
		'no_results_yet' => 'No results yet',
		'product_found' => 'Product found',
		'no_product_found' => 'No product found',
		'no_slots_found' => 'No slots found.',
		'slot_info' => 'Slot info',

		// Global
		'company' => 'Company',
		'product' => 'Product',
		'customer' => 'Customer',
		'order' => 'Order',
		'phone' => 'Phone',
		'loading' => 'Loading...',
		'branches' => 'Branches',
		'memmbers' => 'Memmbers',
		'description' => 'Description',
		'address' => 'Address',
		'birthdate' => 'Birthdate',
		'quantity' => 'Quantity',
		'min_quantity' => 'Min quantity',
		'password' => 'Password',
		'status' => 'Status',
		'close' => 'Close',
		'continue' => 'Continue',

		'initial' => 'Initial',
		'delivery_date' => 'Delivery date',
		'remaining' => 'Remaining',
		'interest' => 'Interest',
		'installments_month' => 'Inst./month',
		'payment_date' => 'Payment date',
		'due' => 'Due',
		'price_sum' => 'Price sum',
		'interest_type' => 'Rate of interest',
		'select_interest_rate' => 'Select interest rate',
		'fixed' => 'Fixed interest',
		'reducing_balance' => 'Interest on a decreasing balance',
		'total_interest' => 'Total interest',
		'percent' => 'Percent',
		'amount' => 'Amount',
		'principal' => 'Principal',
		'installment' => 'Installment',
		'payment_no' => 'Payment No.',

		'from' => 'From',
		'to' => 'To',
		'date' => 'Date',

		'handled' => 'Handled',
	],
	'es' => [
		'title'       => 'Sistema de control de stock e inventario para pequeñas empresas | AllStockControl',
		'meta_description' => 'Sistema de control de stock e inventario en la nube para pequeñas empresas. Controla stock en tiempo real, entradas, salidas y sucursales desde cualquier dispositivo. Pruébalo gratis.',
		'features_h2' => 'Funciones clave',
		'pricing_h2'  => 'Precios y planes',
		'content_language' => 'es',

		// front header
		'nav_start'    => 'Inicio',
		'nav_features' => 'Funciones',
		'nav_pricing'  => 'Precios',
		'nav_signup'   => 'Regístrate',

		// JS toggle texts ✔ ADD THESE
		'toggle_signup' => 'Regístrate',
		'toggle_login'  => 'Iniciar sesión',

		// banner
		'home_main_h1'		 => 'Sistema de control de stock e inventario para pequeñas empresas',
		'home_main_subtitle' => 'Gestiona tu stock e inventario en tiempo real, sin Excel y sin sistemas complicados. Controla entradas, salidas y movimientos desde cualquier dispositivo.',
		'home_cta'			 => 'Probar el software de inventario gratis',
		'cta_note'			 => 'No se requiere tarjeta de crédito · Cancela cuando quieras',
		'signup_message'	 => 'Crea tu cuenta gratis y empieza a controlar el inventario de tu empresa de forma simple y segura.',
	
		// catch container
		'excel_eyebrow' => 'Software de gestión de inventario',

		'excel_h2' => '¿Sigues controlando tu inventario con Excel?',

		'excel_p1' => 'Las hojas de cálculo pueden funcionar para un control de inventario básico, pero a medida que tu empresa crece suelen generar niveles de stock desactualizados, errores manuales y más tiempo dedicado a actualizar el inventario.',

		'excel_p2' => 'AllStockControl es un sistema de gestión de inventario para pequeñas empresas que te ayuda a sustituir Excel y el control manual por un inventario en tiempo real, accesible desde cualquier dispositivo.',

		'excel_cta' => 'Empieza a gestionar tu inventario',

		'cta_no_card' => 'Sin tarjeta de crédito',
		'cta_cancel_anytime' => 'Cancela cuando quieras',

		'excel_before_title' => 'Inventario con Excel',

		'excel_problem_1_title' => 'Stock desactualizado',
		'excel_problem_1_desc' => 'El inventario en hojas de cálculo puede quedar desactualizado rápidamente cuando se producen movimientos de stock.',

		'excel_problem_2_title' => 'Errores manuales de inventario',
		'excel_problem_2_desc' => 'Registrar manualmente las entradas y salidas de stock aumenta el riesgo de errores.',

		'excel_problem_3_title' => 'Difícil de escalar',
		'excel_problem_3_desc' => 'Las hojas de cálculo se vuelven más difíciles de gestionar cuando aumentan tus productos, usuarios y sucursales.',

		'excel_li_1' => 'Conoce tu stock real en tiempo real',
		'excel_solution_1_desc' => 'Mantén los niveles de inventario actualizados y precisos a medida que se mueve el stock.',

		'excel_li_2' => 'Controla entradas y salidas de stock',
		'excel_solution_2_desc' => 'Registra los movimientos de inventario y reduce los errores manuales.',

		'excel_li_3' => 'Gestiona el inventario entre usuarios y sucursales',
		'excel_solution_3_desc' => 'Mantén organizado el inventario entre múltiples usuarios y ubicaciones.',


		// descriptions container
		'desc_1_title' => 'Control de inventario en la nube, desde cualquier lugar',
		'desc_1_text'  => 'AllStockControl es un software de control de inventario en la nube diseñado para pequeñas empresas. Gestiona tu stock en tiempo real desde tu computadora, tablet o celular, sin depender de Excel ni de un lugar físico.',

		'desc_2_title' => 'Mantén tu inventario organizado y bajo control',
		'desc_2_text'  => 'Organiza cada producto con precisión y claridad. AllStockControl te permite registrar entradas, salidas y movimientos de inventario en tiempo real, reduciendo errores, pérdidas y desorden en tu stock.',
		
		'desc_3_title' => 'Controla salidas de stock y entregas sin errores',
		'desc_3_text'  => 'Registra cada salida de inventario antes de despachar o entregar pedidos. AllStockControl ayuda a evitar errores en envíos, mantiene el stock actualizado y asegura entregas correctas.',

		'desc_4_title' => 'Toma decisiones con información clara y confiable',
		'desc_4_text'  => 'Con datos de inventario siempre actualizados, AllStockControl te permite tomar decisiones seguras. Reduce pérdidas, evita errores y mantén el control total de tu negocio.',

		// features section
		'features_title' => 'Funciones del software de control de inventario',

		'feature_plan_title' => 'Planes escalables según el tamaño de tu equipo',
		'feature_plan_desc'  => 'Elige planes de control de inventario según la cantidad de usuarios, sucursales y productos. Tu sistema de inventario crece junto a tu empresa.',

		'feature_multibranch_title' => 'Inventario por sucursal o almacén',
		'feature_multibranch_desc'  => 'Gestiona y separa el stock por ubicación y mantén niveles de inventario precisos en cada sucursal o almacén en tiempo real.',

		'feature_roles_title' => 'Usuarios, roles y permisos',
		'feature_roles_desc'  => 'Asigna roles y permisos a administradores y empleados para operar el inventario con seguridad, orden y control.',

		'feature_catalog_title' => 'Catálogo de productos organizado',
		'feature_catalog_desc'  => 'Gestiona productos con imágenes, descripciones, categorías y subcategorías para un control de inventario más rápido y claro.',

		'feature_search_title' => 'Búsqueda y filtros rápidos',
		'feature_search_desc'  => 'Encuentra productos al instante con búsqueda rápida y filtros inteligentes, ahorrando tiempo en la operación diaria.',

		'feature_stock_title' => 'Movimientos de stock en tiempo real',
		'feature_stock_desc'  => 'Registra entradas, salidas y ajustes de inventario en tiempo real para mantener el stock siempre actualizado.',

		'feature_transfers_title' => 'Transferencias entre sucursales',
		'feature_transfers_desc'  => 'Mueve mercancía entre ubicaciones con trazabilidad completa, sin pérdidas ni confusión en el control del stock.',

		'feature_min_stock_title' => 'Stock mínimo y alertas automáticas',
		'feature_min_stock_desc'  => 'Define niveles mínimos de stock y recibe alertas antes de quedarte sin productos, evitando pérdidas y retrasos.',

		'feature_cloud_title' => 'Software de control de inventario en la nube',
		'feature_cloud_desc'  => 'Accede a tu inventario desde cualquier lugar con un sistema seguro en la nube, desde tu laptop, tablet o celular.',

		'feature_responsive_title' => 'Interfaz responsive y fácil de usar',
		'feature_responsive_desc'  => 'Interfaz rápida, clara y optimizada para computadoras y dispositivos móviles, fácil de usar para todo tu equipo.',

		// pricing section
		'pricing_title_main' => 'Planes flexibles de control de inventario para pequeñas empresas',
		'pricing_subtitle'   => 'AllStockControl ayuda a pequeñas empresas a gestionar su inventario de forma simple, clara y eficiente. Controla entradas y salidas de stock, organiza tus productos y genera reportes desde cualquier lugar. Elige un plan mensual flexible, sin contratos largos y con cancelación en cualquier momento.',
		'pricing_employees_title' => 'Selecciona la cantidad de empleados',

		// login form
		'login_title'       => 'Inicia sesión aquí',
		'login_email_ph'    => 'Introduce tu correo electrónico',
		'login_email_title' => 'Introduce un correo válido',
		'login_password_ph' => 'Introduce tu contraseña',
		'login_submit'      => 'Iniciar sesión',

		// signup form
		'signup_title'        => 'Crea tu cuenta gratis',
		'signup_subtitle'     => 'Empieza a controlar tu inventario en minutos',

		'signup_name_label'   => 'Nombre',
		'signup_name_ph'      => 'Introduce tu nombre',
		'signup_name_title'   => 'Introduce un nombre válido',

		'signup_surname_label'=> 'Apellido',
		'signup_surname_ph'   => 'Introduce tu apellido',
		'signup_surname_title'=> 'Introduce un apellido válido',

		'signup_email_label'  => 'Correo electrónico',
		'signup_email_ph'     => 'Introduce tu correo electrónico',
		'signup_email_title'  => 'Introduce un correo válido',

		'signup_password_label' => 'Contraseña',
		'signup_password_ph'    => 'Crea una contraseña segura',

		'signup_repeat_label' => 'Repetir contraseña',
		'signup_repeat_ph'    => 'Repite tu contraseña',

		'signup_submit'       => 'Crear cuenta',
		'signup_have_account' => '¿Ya tienes una cuenta?',

		// Pricing features
		'pricing_contact'        => 'Contáctanos para un plan a medida',
		'pricing_per_month'      => 'por mes en total',
		'pricing_includes'       => 'Incluye:',
		'ai_sales_write_manual_reply'=>'Escribir respuesta manual','ai_sales_use_template'=>'Usar plantilla de respuesta','ai_sales_generate_ai'=>'Generar con IA','ai_sales_reply_subject'=>'Asunto','ai_sales_reply_body'=>'Mensaje','ai_sales_reply_method'=>'Método de generación','ai_sales_method_manual'=>'Manual','ai_sales_method_template'=>'Plantilla','ai_sales_method_ai'=>'IA','ai_sales_reply_language'=>'Idioma de respuesta','ai_sales_create_draft'=>'Crear borrador','ai_sales_approve'=>'Aprobar','ai_sales_edit'=>'Editar','ai_sales_regenerate'=>'Regenerar','ai_sales_discard'=>'Descartar','ai_sales_save'=>'Guardar','ai_sales_send'=>'Enviar','ai_sales_stale_warning'=>'Aviso: existe un mensaje entrante más nuevo. Este borrador está obsoleto y no puede aprobarse ni enviarse.','ai_sales_legacy_no_source'=>'La regeneración no está disponible para este borrador heredado porque no tiene mensaje origen.','ai_sales_discard_confirm'=>'¿Descartar este borrador? Se conserva el historial.','ai_sales_regenerate_confirm'=>'¿Regenerar el borrador? Se reemplazará el contenido y se invalidará la aprobación.','ai_sales_confirm_title'=>'Confirmar acción','ai_sales_evidence_required'=>'La evidencia es obligatoria.','ai_sales_message_id'=>'Message-ID','ai_sales_send_attempted_at'=>'Intento de envío','ai_sales_error'=>'Error','ai_sales_previous_error'=>'Error anterior','ai_sales_resolve'=>'Resolver envío incierto','ai_sales_loading'=>'Procesando…','ai_sales_action_failed'=>'La acción falló.','ai_sales_edit_conflict'=>'Conflicto de edición: el borrador cambió desde que lo abriste.','ai_sales_retry_invalid_discarded'=>'Reintento no disponible: el borrador de este mensaje fue descartado.','ai_sales_approved'=>'Mensaje aprobado','ai_sales_failed' => 'FALLIDO', 'ai_sales_attempts' => 'Intentos', 'ai_sales_message' => 'Mensaje', 'ai_sales_retry' => 'Reintentar', 'ai_sales_retry_confirm' => '¿Reintentar el trabajo fallido de generación IA?', 'ai_sales_connection_error' => 'Error de conexión.', 'ai_sales_invalid_response' => 'Respuesta inválida del servidor.', 'ai_sales_uncertain' => 'Envío incierto', 'ai_sales_confirm_sent' => 'Confirmar enviado', 'ai_sales_confirm_not_sent' => 'Confirmar no enviado', 'ai_sales_cancel' => 'Cancelar', 'ai_sales_evidence' => 'Evidencia (obligatoria)', 'ai_sales_operational' => 'Estado operativo', 'ai_sales_job_pending' => 'Generación pendiente', 'ai_sales_job_processing' => 'Generando borrador', 'ai_sales_job_completed' => 'Borrador generado', 'ai_sales_next_retry' => 'Próximo reintento automático', 'ai_sales_started_at' => 'Inicio', 'ai_sales_sending' => 'Enviando', 'ai_sales_post_send_pending' => 'Enviado, finalizando', 'ai_sales_generating_title'=>'Generando un nuevo borrador...', 'ai_sales_generating_text'=>'La IA está trabajando en tu mensaje','ai_sales_identity_fields'=>'Campos de identidad','ai_sales_field_verified_name'=>'Nombre verificado','ai_sales_field_country'=>'País','ai_sales_field_country_code'=>'Código de país','ai_sales_field_city'=>'Ciudad','ai_sales_field_industry'=>'Sector','ai_sales_field_business_activity'=>'Actividad','ai_sales_field_language'=>'Idioma','ai_sales_field_description'=>'Descripción','ai_sales_state_verified'=>'Verificado','ai_sales_state_inferred'=>'Inferido','ai_sales_state_unknown'=>'Desconocido','ai_sales_strength_manual'=>'Manual','ai_sales_strength_official'=>'Fuente oficial','ai_sales_strength_external'=>'Fuente externa','ai_sales_strength_inferred'=>'Inferido','ai_sales_strength_unknown'=>'Desconocido','ai_sales_correct_identity'=>'Corregir identidad manualmente','ai_sales_correct_identity_hint'=>'Los campos corregidos quedan verificados manualmente y la investigación no los sobrescribirá. Deja un campo sin cambios para mantenerlo.','ai_sales_save_correction'=>'Guardar corrección','ai_sales_saving'=>'Guardando...','ai_sales_correction_failed'=>'No se pudo guardar la corrección.','ai_sales_previous_evidence'=>'Evidencia verificada anterior','ai_sales_latest_attempt'=>'Último intento de investigación','ai_sales_latest_unknowns'=>'Sigue sin confirmarse tras el último intento','ai_sales_attempted_at'=>'Intento','ai_sales_manually_verified'=>'Verificado manualmente','ai_sales_no_identity_changes'=>'No hay cambios de identidad que guardar.','ai_sales_rerun_research'=>'Volver a investigar','ai_sales_retry_research'=>'Reintentar investigación','ai_sales_start_research'=>'Iniciar investigación','ai_sales_researching'=>'Investigando...','ai_sales_research_failed'=>'No se pudo completar la investigación de la empresa.','ai_sales_research_queued'=>'Investigación en cola...','ai_sales_research_retrying'=>'La investigación se reintentará automáticamente...','ai_sales_research_diagnostics'=>'Diagnóstico de la investigación','ai_sales_research_job_failed'=>'No se pudo completar la investigación de la empresa. Inténtalo de nuevo.','ai_sales_research_queue_failed'=>'No se pudo poner la investigación en cola. Envía de nuevo para reanudar la misma solicitud de forma segura.','ai_sales_research_connection_retry'=>'Conexión interrumpida. Reintentando el estado de la investigación...','ai_sales_research_session_expired'=>'Tu sesión ha expirado. Inicia sesión de nuevo para seguir comprobando la investigación.','ai_sales_company_information'=>'Información de la empresa','ai_sales_contacts'=>'Contactos','ai_sales_sales_opportunity'=>'Oportunidad de venta','ai_sales_find_prospects'=>'Buscar prospectos','ai_sales_search_company'=>'Buscar empresa','ai_sales_company_research'=>'Investigación de la empresa','ai_sales_company_qualification'=>'Calificación de la empresa','ai_sales_status_completed'=>'COMPLETADA','ai_sales_status_researching'=>'INVESTIGANDO','ai_sales_status_failed'=>'FALLIDA','ai_sales_status_insufficient_evidence'=>'EVIDENCIA INSUFICIENTE','ai_sales_status_pending'=>'PENDIENTE','ai_sales_status_qualifying'=>'CALIFICANDO','ai_sales_status_waiting'=>'EN ESPERA','ai_sales_open_website'=>'Abrir sitio web','ai_sales_open_source'=>'Abrir fuente','ai_sales_research_summary'=>'Resumen','ai_sales_inventory_context'=>'Contexto de inventario','ai_sales_research_findings'=>'Hallazgos','ai_sales_sources_evidence'=>'Fuentes y evidencia','ai_sales_corroborated'=>'corroborado','ai_sales_read_more'=>'Leer más','ai_sales_read_less'=>'Leer menos','ai_sales_researched_at'=>'Investigado el','ai_sales_waiting_research'=>'Esperando la investigación de la empresa.','ai_sales_insufficient_evidence_message'=>'No se encontró suficiente evidencia verificada para confirmar la identidad de esta empresa. La calificación no se ejecutó y la investigación anterior se conservó sin cambios.','ai_sales_research_only_hint'=>'Solo investigación: la calificación, los contactos y el outreach no se ejecutarán automáticamente.','ai_sales_previous_qualification'=>'Calificación anterior','ai_sales_qualification_stale_badge'=>'OBSOLETA','ai_sales_qualification_stale'=>'Puntuación histórica: obsoleta, no es la actual.','ai_sales_qualification_not_rerun'=>'La calificación no se volvió a ejecutar porque la última investigación encontró evidencia verificada insuficiente.','ai_sales_qualification_waiting_insufficient'=>'La investigación encontró evidencia verificada insuficiente, así que la calificación no se ejecutó.','ai_sales_qualification_waiting_research'=>'Primero debe completarse la investigación de la empresa.','ai_sales_qualification_waiting'=>'Esperando la calificación automática.','ai_sales_qualification_failed'=>'No se pudo completar la calificación de la empresa.','ai_sales_retry_qualification'=>'Reintentar calificación','ai_sales_qualifying_company'=>'Calificando la empresa...','ai_sales_qualifying_text'=>'La IA está evaluando la empresa como posible prospecto de AllStockControl.','ai_sales_qualification_score'=>'Puntuación','ai_sales_qualification_level'=>'Calificación','ai_sales_qualification_reason'=>'Motivo','ai_sales_qualified_at'=>'Calificado el','ai_sales_evidence_confidence'=>'Confianza de la evidencia','ai_sales_contact_readiness'=>'Preparación de contacto','ai_sales_qualification_breakdown'=>'Desglose de puntuación','ai_sales_qualification_evidence'=>'Evidencia','ai_sales_qualification_points_of'=>'{points} de {max} puntos','ai_sales_qualification_model_version'=>'Versión del modelo','ai_sales_qualify_company'=>'Calificar','ai_sales_requalify_company'=>'Volver a calificar','ai_sales_status_insufficient'=>'INSUFICIENTE','ai_sales_qualification_insufficient_message'=>'Aún no hay suficiente evidencia verificada para puntuar esta empresa de forma fiable. Esto no significa que sea un mal prospecto.','ai_sales_qualification_dimension_business_fit'=>'Ajuste de negocio','ai_sales_qualification_dimension_evidence_confidence'=>'Confianza de la evidencia','ai_sales_qualification_dimension_contact_readiness'=>'Preparación de contacto','ai_sales_qualification_dimension_fit'=>'Ajuste de negocio','ai_sales_qualification_dimension_confidence'=>'Confianza de la evidencia','ai_sales_qualification_dimension_readiness'=>'Preparación de contacto','ai_sales_qualification_dimension_general'=>'General','ai_sales_qualification_criterion_own_inventory'=>'Inventario propio','ai_sales_qualification_criterion_sku_complexity'=>'Complejidad de SKU','ai_sales_qualification_criterion_warehouse_distribution'=>'Almacén y distribución','ai_sales_qualification_criterion_icp_compatibility'=>'Compatibilidad con el perfil ideal','ai_sales_qualification_criterion_operational_needs'=>'Necesidades operativas','ai_sales_qualification_criterion_multi_location'=>'Múltiples sucursales','ai_sales_qualification_criterion_fit_cap'=>'Tope de ajuste','ai_sales_qualification_criterion_identity_fields_verified'=>'Campos de identidad verificados','ai_sales_qualification_criterion_official_sources'=>'Fuentes oficiales','ai_sales_qualification_criterion_field_evidence_coverage'=>'Cobertura de evidencia por campo','ai_sales_qualification_criterion_research_freshness'=>'Actualidad de la investigación','ai_sales_qualification_criterion_corroboration'=>'Corroboración','ai_sales_qualification_criterion_conflict_penalty'=>'Penalización por conflictos','ai_sales_qualification_criterion_missing_activity_penalty'=>'Penalización por actividad ausente','ai_sales_qualification_criterion_clamp_adjustment'=>'Ajuste de puntuación','ai_sales_qualification_verification_none'=>'Sin evidencia','ai_sales_qualification_verification_verified'=>'Verificado','ai_sales_qualification_verification_unverified'=>'Sin verificar','ai_sales_qualification_verification_not_verified'=>'No verificado','ai_sales_qualification_verification_partially_verified'=>'Parcialmente verificado','ai_sales_qualification_verification_inferred'=>'Inferido','ai_sales_qualification_verification_unknown'=>'Desconocido','ai_sales_qualification_verification_official'=>'Fuente oficial','ai_sales_qualification_verification_official_published'=>'Publicado oficialmente','ai_sales_qualification_verification_external'=>'Fuente externa','ai_sales_qualification_verification_externally_corroborated'=>'Corroborado externamente','ai_sales_qualification_verification_manual'=>'Manual','ai_sales_qualification_verification_rejected'=>'Rechazado','ai_sales_qualification_verification_corroborated'=>'Corroborado','ai_sales_qualification_stale_failed'=>'La calificación no se volvió a ejecutar porque la última investigación no se completó.','ai_sales_qualification_stale_newer'=>'Una investigación más reciente reemplazó esta calificación.','ai_sales_qualification_stale_contacts'=>'La información de contacto cambió desde esta calificación.','ai_sales_qualification_stale_identity'=>'La identidad de la empresa cambió desde esta calificación.','ai_sales_qualification_stale_model'=>'El modelo de calificación cambió desde esta puntuación.','ai_sales_qualification_stale_legacy'=>'Esta puntuación histórica es anterior a la calificación basada en evidencia.','ai_sales_qualification_stale_inputs'=>'Los datos de calificación cambiaron desde esta puntuación.','ai_sales_prospect_intro'=>'Busca empresas que podrían beneficiarse de AllStockControl.','ai_sales_ai_prospecting'=>'Prospección con IA','ai_sales_market_label'=>'Mercado','ai_sales_country_placeholder'=>'República Dominicana','ai_sales_city_placeholder'=>'Santo Domingo','ai_sales_industry_placeholder'=>'Logística','ai_sales_results_label'=>'Resultados','ai_sales_optional_suggestion'=>'Sugerencia de empresa opcional','ai_sales_optional_suggestion_hint'=>'Sugiere una empresa que también deba comprobarse de forma independiente.','ai_sales_company_name_label'=>'Nombre de la empresa','ai_sales_website_label'=>'Sitio web','ai_sales_search_prospects'=>'Buscar prospectos','ai_sales_select_company_hint'=>'Selecciona una empresa para ver su información de ventas.','ai_sales_could_not_search_prospects'=>'No se pudieron buscar prospectos.','ai_sales_searching'=>'Buscando...','ai_sales_discovery_connection_retry'=>'Conexión interrumpida. Reintentando el estado de la búsqueda de prospectos...','ai_sales_discovery_session_expired'=>'Tu sesión ha expirado. Inicia sesión de nuevo para reanudar la búsqueda de prospectos.','ai_sales_discovery_status_failed'=>'No se pudo comprobar la búsqueda de prospectos.','ai_sales_discovery_invalid_response'=>'Respuesta no válida de la búsqueda de empresas.','ai_sales_discovery_failed'=>'La búsqueda de prospectos falló. Intenta una nueva búsqueda.','ai_sales_discovery_processing'=>'La IA está buscando y analizando empresas...','ai_sales_discovery_queued'=>'Búsqueda de prospectos en cola...','ai_sales_unknown_error'=>'Error desconocido.','ai_sales_discovery_queue_connection_failed'=>'La conexión falló al poner en cola la búsqueda de prospectos. Envía de nuevo para reanudar la misma solicitud de forma segura.','ai_sales_discovery_queue_failed'=>'No se pudo poner en cola la búsqueda de prospectos.','ai_sales_discovery_queue_failed_http'=>'No se pudo poner en cola la búsqueda de prospectos (HTTP {status}). Envía de nuevo para reanudar la misma solicitud de forma segura.','ai_sales_country_industry_required'=>'El país y el sector son obligatorios.','ai_sales_no_prospects_found'=>'No se encontraron prospectos','ai_sales_no_prospects_hint'=>'Prueba a cambiar el país, la ciudad o el sector.','ai_sales_prospects_found'=>'Prospectos encontrados','ai_sales_companies_found'=>'{count} empresas encontradas.','ai_sales_results_count'=>'{count} resultados','ai_sales_unknown_company'=>'Empresa desconocida','ai_sales_suggested'=>'Sugerida','ai_sales_source_label'=>'Fuente','ai_sales_add_prospect'=>'Añadir prospecto','ai_sales_adding'=>'Añadiendo...','ai_sales_could_not_add_prospect'=>'No se pudo añadir el prospecto.','ai_sales_added'=>'Añadido','ai_sales_already_added'=>'Ya añadido','ai_sales_added_research_failed'=>'Añadido · La investigación falló','ai_sales_qualifying'=>'Calificando...','ai_sales_could_not_search_contacts'=>'No se pudieron buscar los contactos de la empresa.','ai_sales_could_not_load_contacts'=>'No se pudieron cargar los contactos de ventas.','ai_sales_invalid_contacts_response'=>'Respuesta no válida de contactos de ventas.','ai_sales_could_not_qualify_company'=>'No se pudo calificar la empresa.','ai_sales_could_not_research_company'=>'No se pudo investigar la empresa.','ai_sales_server_http_error'=>'El servidor devolvió HTTP {status} en lugar de JSON.','ai_sales_research_deferred'=>'La investigación se completó, pero estas etapas se aplazaron para respetar el tiempo disponible: {stages}. No se marcaron como fallidas y pueden reintentarse desde sus tarjetas.','ai_sales_processing_alt'=>'Procesando','ai_sales_no_description'=>'Sin descripción disponible.','ai_sales_loading_contacts'=>'Cargando contactos...','ai_sales_loading_opportunity'=>'Cargando oportunidad de venta...','ai_sales_no_opportunity'=>'No se encontró ninguna oportunidad de venta.','ai_sales_stage_label'=>'Etapa','ai_sales_next_action'=>'Próxima acción','ai_sales_last_contact'=>'Último contacto','ai_sales_score_reason'=>'Motivo de la puntuación','ai_sales_ai_summary'=>'Resumen de IA','ai_sales_error_loading_opportunity'=>'Error al cargar la oportunidad de venta.','ai_sales_loading_conversations'=>'Cargando conversaciones...','ai_sales_conversations'=>'Conversaciones','ai_sales_no_conversations'=>'No se encontraron conversaciones.','ai_sales_started_label'=>'Iniciada','ai_sales_mark_as_unread'=>'Marcar como no leída','ai_sales_read_update_failed'=>'No se pudo actualizar el estado de lectura.','ai_sales_error_loading_conversations'=>'Error al cargar las conversaciones.','ai_sales_loading_messages'=>'Cargando mensajes...','ai_sales_messages'=>'Mensajes','ai_sales_no_messages'=>'No se encontraron mensajes.','ai_sales_contact_label'=>'CONTACTO','ai_sales_unknown_sender'=>'Desconocido','ai_sales_ai_generated'=>'Generado por IA','ai_sales_message_sent'=>'Mensaje enviado','ai_sales_generate_ai_reply'=>'Generar respuesta con IA','ai_sales_generating'=>'Generando...','ai_sales_could_not_generate_reply'=>'No se pudo generar la respuesta de ventas con IA.','ai_sales_error_generating_reply'=>'Error al generar la respuesta de ventas con IA.','ai_sales_approving'=>'Aprobando...','ai_sales_could_not_approve'=>'No se pudo aprobar el mensaje.','ai_sales_error_approving'=>'Error al aprobar el mensaje de ventas.','ai_sales_sending_label'=>'Enviando...','ai_sales_could_not_send'=>'No se pudo enviar el mensaje.','ai_sales_error_sending'=>'Error al enviar el mensaje de ventas.','ai_sales_error_loading_messages'=>'Error al cargar los mensajes.','ai_sales_searching_additional_contacts'=>'Buscando contactos adicionales...','ai_sales_unknown_contact'=>'Contacto desconocido','ai_sales_primary_contact'=>'Contacto principal','ai_sales_contact_qualification_first'=>'Primero debe completarse la calificación de la empresa.','ai_sales_contact_identity_first'=>'Primero se requiere la identidad de la empresa o su sitio web oficial.','ai_sales_searching_contacts'=>'Buscando contactos...','ai_sales_searching_contacts_hint'=>'La IA está buscando contactos relevantes de la empresa.','ai_sales_contact_search_failed'=>'La búsqueda de contactos no pudo completarse.','ai_sales_retry_contact_search'=>'Reintentar búsqueda de contactos','ai_sales_no_contacts_found_msg'=>'No se encontraron contactos relevantes verificados.','ai_sales_searched_label'=>'Buscado el','ai_sales_contact_skipped_low'=>'La búsqueda automática de contactos se omitió porque la empresa recibió una calificación BAJA.','ai_sales_waiting_contact_search'=>'Esperando la búsqueda automática de contactos.','ai_sales_error_loading_contacts'=>'Error al cargar los contactos.','ai_sales_unknown_industry'=>'Sector desconocido','ai_sales_no_sales_companies'=>'No se encontraron empresas de ventas.','ai_sales_error_loading_companies'=>'Error al cargar las empresas de ventas.','ai_sales_could_not_mark_read'=>'No se pudo marcar la empresa como leída.','ai_sales_market_latam'=>'LATAM','ai_sales_market_sweden'=>'SUECIA','ai_sales_market_other'=>'OTRO','ai_sales_market_europe'=>'EUROPA','ai_sales_language_automatic'=>'Automático','ai_sales_language_english'=>'Inglés','ai_sales_language_spanish'=>'Español','ai_sales_language_swedish'=>'Sueco','ai_sales_language_en'=>'Inglés','ai_sales_language_es'=>'Español','ai_sales_language_sv'=>'Sueco','ai_sales_lead_stage_new'=>'NUEVO','ai_sales_lead_stage_contacted'=>'CONTACTADO','ai_sales_lead_stage_replied'=>'RESPONDIÓ','ai_sales_lead_stage_interested'=>'INTERESADO','ai_sales_lead_stage_negotiation'=>'NEGOCIACIÓN','ai_sales_lead_stage_demo'=>'DEMO','ai_sales_lead_stage_won'=>'GANADO','ai_sales_lead_stage_lost'=>'PERDIDO','ai_sales_lead_stage_closed'=>'CERRADO','ai_sales_lead_stage_open'=>'ABIERTO','ai_sales_lead_stage_waiting_reply'=>'ESPERANDO RESPUESTA','ai_sales_lead_stage_qualified'=>'CALIFICADO','ai_sales_lead_stage_pending'=>'PENDIENTE','ai_sales_lead_source_discovery'=>'DESCUBRIMIENTO','ai_sales_lead_source_manual'=>'MANUAL','ai_sales_lead_source_suggested'=>'SUGERIDO','ai_sales_lead_source_ai_discovery'=>'DESCUBRIMIENTO IA','ai_sales_lead_source_web'=>'WEB','ai_sales_lead_source_unknown'=>'DESCONOCIDO','ai_sales_source_type_discovery'=>'DESCUBRIMIENTO','ai_sales_source_type_manual'=>'MANUAL','ai_sales_source_type_suggested'=>'SUGERIDO','ai_sales_source_type_ai_discovery'=>'DESCUBRIMIENTO IA','ai_sales_source_type_web'=>'WEB','ai_sales_source_type_official_website'=>'SITIO OFICIAL','ai_sales_source_type_company_website'=>'SITIO WEB DE LA EMPRESA','ai_sales_source_type_directory'=>'DIRECTORIO','ai_sales_source_type_registry'=>'REGISTRO','ai_sales_source_type_search_result'=>'RESULTADO DE BÚSQUEDA','ai_sales_source_type_official_search_result'=>'RESULTADO OFICIAL DE BÚSQUEDA','ai_sales_source_type_external_search_result'=>'RESULTADO EXTERNO DE BÚSQUEDA','ai_sales_source_type_external'=>'EXTERNO','ai_sales_source_type_social'=>'SOCIAL','ai_sales_source_type_linkedin'=>'LinkedIn','ai_sales_source_type_unknown'=>'DESCONOCIDO','ai_sales_contact_status_waiting'=>'EN ESPERA','ai_sales_contact_status_searching'=>'BUSCANDO','ai_sales_contact_status_failed'=>'FALLIDA','ai_sales_contact_status_not_found'=>'NO ENCONTRADO','ai_sales_contact_status_skipped'=>'OMITIDA','ai_sales_contact_status_pending'=>'PENDIENTE','ai_sales_contact_status_completed'=>'COMPLETADA','ai_sales_contact_status_found'=>'ENCONTRADO','ai_sales_conversation_status_open'=>'ABIERTA','ai_sales_conversation_status_closed'=>'CERRADA','ai_sales_conversation_status_pending'=>'PENDIENTE','ai_sales_conversation_status_waiting_reply'=>'ESPERANDO RESPUESTA','ai_sales_conversation_status_replied'=>'RESPONDIÓ','ai_sales_conversation_status_new'=>'NUEVA','ai_sales_channel_email'=>'CORREO','ai_sales_channel_web'=>'WEB','ai_sales_channel_phone'=>'TELÉFONO','ai_sales_channel_whatsapp'=>'WhatsApp','ai_sales_channel_linkedin'=>'LinkedIn','ai_sales_message_status_draft'=>'BORRADOR','ai_sales_message_status_pending_approval'=>'PENDIENTE DE APROBACIÓN','ai_sales_message_status_approved'=>'APROBADO','ai_sales_message_status_sent'=>'ENVIADO','ai_sales_message_status_delivered'=>'ENTREGADO','ai_sales_message_status_received'=>'RECIBIDO','ai_sales_message_status_failed'=>'FALLIDO','ai_sales_message_status_sending'=>'ENVIANDO','ai_sales_message_status_send_uncertain'=>'ENVÍO INCIERTO','ai_sales_message_status_processing'=>'PROCESANDO','ai_sales_message_status_pending'=>'PENDIENTE','ai_sales_direction_inbound'=>'ENTRANTE','ai_sales_direction_outbound'=>'SALIENTE','ai_sales_sender_type_ai'=>'IA','ai_sales_sender_type_contact'=>'CONTACTO','ai_sales_sender_type_system'=>'SISTEMA','ai_sales_sender_type_user'=>'USUARIO','ai_sales_sender_type_unknown'=>'DESCONOCIDO','ai_sales_qualification_preliminary'=>'Calificación preliminar','ai_sales_qualification_preliminary_message'=>'Esta evaluación es preliminar: la evidencia disponible es limitada y la puntuación puede cambiar tras una nueva investigación.','ai_sales_qualification_points_exceed_maximum'=>'supera el máximo','ai_sales_qualification_breakdown_integrity_warning'=>'El desglose de puntuación guardado contiene contribuciones inconsistentes; vuelve a calificar para regenerarlo.','ai_sales_qualification_history'=>'Historial de calificación','ai_sales_qualification_history_loading'=>'Cargando historial...','ai_sales_qualification_history_empty'=>'Aún no hay historial de calificación registrado.','ai_sales_qualification_history_failed'=>'No se pudo cargar el historial de calificación.','ai_sales_qualification_history_current'=>'Actual','ai_sales_qualification_history_historical'=>'Histórica','ai_sales_outreach_title'=>'Outreach inicial','ai_sales_outreach_generate'=>'Generar outreach inicial','ai_sales_outreach_queued'=>'Generación de outreach en cola...','ai_sales_outreach_processing'=>'Generando borrador de outreach...','ai_sales_outreach_completed'=>'Borrador de outreach listo para revisión.','ai_sales_outreach_failed'=>'La generación de outreach falló.','ai_sales_outreach_ineligible'=>'El destinatario no es elegible para outreach.','ai_sales_outreach_language'=>'Idioma del outreach','ai_sales_outreach_evidence_refs'=>'Referencias de evidencia','ai_sales_outreach_recipient'=>'Destinatario','ai_sales_outreach_channel'=>'Canal','ai_sales_outreach_angle'=>'Ángulo comercial','ai_sales_outreach_product_refs'=>'Referencias de producto','ai_sales_outreach_confirm_eligibility'=>'Confirmo que se puede contactar a este destinatario por correo para este outreach','ai_sales_outreach_subject'=>'Asunto','ai_sales_outreach_stale_reasons'=>'Elegibilidad / vigencia','ai_sales_outreach_approve_exact'=>'Aprobar destinatario, asunto y contenido revisados','ai_sales_outreach_send_exact'=>'Enviar correo aprobado','ai_sales_outreach_regen_queued'=>'Regeneración en cola; el borrador actual se conserva hasta que tenga éxito.','ai_sales_outreach_register_opt_out'=>'Registrar baja / no contactar','ai_sales_outreach_opt_out_confirm'=>'¿Registrar la baja? Bloquea generación, aprobación y envío.','ai_sales_outreach_opt_out_registered'=>'Baja registrada','ai_sales_outreach_generation_eligible'=>'Elegible para generar un borrador','ai_sales_outreach_generation_blocked'=>'No elegible para generar un borrador','ai_sales_outreach_draft_note'=>'Generar un borrador no autoriza el envío. La elegibilidad de comunicación se confirma explícitamente al aprobar el borrador.','ai_sales_outreach_confirmation_required'=>'Confirmación de comunicación requerida','ai_sales_outreach_confirmation_confirmed'=>'Comunicación confirmada para este destinatario','ai_sales_outreach_pending_approval'=>'Pendiente de aprobación','ai_sales_outreach_state_approved'=>'Aprobado','ai_sales_outreach_state_stale'=>'Obsoleto: el contexto cambió, regenerar','ai_sales_outreach_blocked_reasons'=>'Destinatario bloqueado','ai_sales_outreach_reason_do_not_contact'=>'no contactar','ai_sales_outreach_reason_rejected_contact'=>'contacto rechazado','ai_sales_outreach_reason_suppressed_opt_out'=>'baja / suprimido','ai_sales_outreach_reason_suppression_unverifiable'=>'no se pudo verificar la supresión','ai_sales_outreach_reason_unverified_email_channel'=>'canal de correo no verificado','ai_sales_outreach_reason_missing_or_invalid_email'=>'correo ausente o inválido','ai_sales_outreach_reason_contact_company_mismatch'=>'el contacto no pertenece a esta empresa','ai_sales_outreach_reason_prior_outbound_exists'=>'ya existe un outreach previo','ai_sales_outreach_reason_material_context_changed'=>'el contexto material cambió','ai_sales_outreach_reason_missing_snapshot'=>'falta el snapshot de outreach, regenerar','ai_sales_outreach_reason_qualification_not_completed'=>'completa primero la calificación de la empresa','ai_sales_outreach_reason_qualification_level_insufficient'=>'el nivel de calificación debe ser MEDIUM o HIGH','ai_sales_outreach_reason_contact_search_not_completed'=>'completa primero la búsqueda de contactos','ai_sales_outreach_reason_qualification_reason_missing'=>'falta la razón de calificación, recalifica la empresa','ai_sales_outreach_reason_qualification_score_invalid'=>'la puntuación de calificación no es válida, recalifica la empresa','ai_sales_follow_up_title'=>'Seguimiento comercial','ai_sales_follow_up_schedule'=>'Programar seguimiento','ai_sales_follow_up_cancel'=>'Cancelar seguimiento','ai_sales_follow_up_cancel_confirm'=>'¿Cancelar este seguimiento? Su borrador ya no podrá aprobarse ni enviarse. El historial se conserva.','ai_sales_follow_up_step'=>'Paso','ai_sales_follow_up_due'=>'Vence','ai_sales_follow_up_state_scheduled'=>'Programado','ai_sales_follow_up_state_due'=>'Vencido, esperando preparación del borrador','ai_sales_follow_up_state_processing'=>'Preparando borrador','ai_sales_follow_up_state_draft_prepared'=>'Borrador preparado para revisión','ai_sales_follow_up_state_cancelled'=>'Cancelado','ai_sales_follow_up_state_failed'=>'Falló','ai_sales_follow_up_review_draft'=>'Revisa el borrador abajo','ai_sales_follow_up_reason'=>'Motivo','ai_sales_follow_up_note'=>'El seguimiento solo prepara un borrador para tu revisión. Nada se aprueba ni se envía automáticamente.','ai_sales_follow_up_reason_commercial_reply_received'=>'se recibió una respuesta comercial','ai_sales_follow_up_reason_inbound_pending_review'=>'un correo entrante requiere revisión del operador','ai_sales_follow_up_reason_opt_out_hold'=>'baja pendiente de revisión','ai_sales_follow_up_reason_communication_hold'=>'bloqueo de comunicación pendiente de revisión','ai_sales_follow_up_reason_hard_bounce_hold'=>'rebote duro pendiente de revisión','ai_sales_follow_up_reason_soft_bounce_hold'=>'rebote blando sin resolver','ai_sales_follow_up_reason_suppressed_opt_out'=>'destinatario suprimido / dado de baja','ai_sales_follow_up_reason_do_not_contact'=>'no contactar','ai_sales_follow_up_reason_conversation_closed'=>'conversación cerrada','ai_sales_follow_up_reason_identity_changed'=>'la identidad del destinatario cambió','ai_sales_follow_up_reason_lead_ineligible'=>'el lead ya no es elegible','ai_sales_follow_up_reason_anchor_not_sent'=>'el mensaje anterior no se envió','ai_sales_follow_up_reason_anchor_evidence_missing'=>'sin evidencia de entrega del mensaje anterior','ai_sales_follow_up_reason_send_uncertain_unresolved'=>'hay un envío incierto sin resolver','ai_sales_follow_up_reason_active_draft_conflict'=>'hay otro borrador activo','ai_sales_follow_up_reason_active_job_conflict'=>'hay otro trabajo activo','ai_sales_follow_up_reason_max_steps_reached'=>'máximo de seguimientos alcanzado','ai_sales_follow_up_reason_interval_not_elapsed'=>'el intervalo aún no se cumplió','ai_sales_follow_up_reason_operator_cancelled'=>'cancelado por el operador','ai_sales_follow_up_reason_recipient_ineligible'=>'destinatario no elegible','ai_sales_follow_up_reason_eligibility_unverifiable'=>'no se pudo verificar la elegibilidad','ai_sales_follow_up_reason_draft_discarded'=>'draft discarded','ai_sales_follow_up_reason_follow_up_job_missing'=>'associated follow-up job is missing','ai_sales_follow_up_reason_follow_up_job_inconsistent'=>'associated follow-up job is inconsistent','ai_sales_follow_up_reason_recipient_mismatch'=>'recipient does not match the recorded recipient','ai_sales_follow_up_reason_draft_not_prepared'=>'draft is not prepared','ai_sales_follow_up_reason_follow_up_reference_mismatch'=>'previous-email reference does not match','ai_sales_follow_up_reason_already_sent'=>'already sent',
		'ai_sales_outreach_generation_method'=>'Generación','ai_sales_outreach_method_ai'=>'Generado con IA','ai_sales_outreach_method_fallback'=>'Fallback determinista','ai_sales_outreach_model'=>'Modelo','ai_sales_outreach_failure_category'=>'Categoría de fallo','ai_sales_outreach_correlation_id'=>'ID de correlación','ai_sales_outreach_personalization'=>'Personalización','ai_sales_outreach_personalized'=>'Personalizado con evidencia de la empresa','ai_sales_outreach_generic_grounded'=>'Fundamentado pero genérico','ai_sales_outreach_exploratory'=>'Exploratorio (evidencia insuficiente)','ai_sales_outreach_assertions'=>'Afirmaciones','ai_sales_outreach_preliminary'=>'preliminar','ai_sales_outreach_evidence_used'=>'Evidencia usada','ai_sales_outreach_approval_blocked'=>'Aprobación bloqueada: confirma primero la elegibilidad de comunicación de este destinatario y luego aprueba.','ai_sales_outreach_kind_company_fact'=>'Hecho de la empresa','ai_sales_outreach_kind_product_capability'=>'Capacidad del producto','ai_sales_outreach_kind_opportunity'=>'Oportunidad',
		'ai_sales_inbound_review_title'=>'Revisión de correos entrantes','ai_sales_inbound_review_empty'=>'Sin correos entrantes pendientes de revisión.','ai_sales_inbound_review_failed'=>'No se pudieron cargar los correos entrantes.','ai_sales_inbound_class_commercial_reply'=>'Respuesta comercial','ai_sales_inbound_class_opt_out'=>'Baja (opt-out)','ai_sales_inbound_class_out_of_office'=>'Fuera de la oficina','ai_sales_inbound_class_auto_reply'=>'Respuesta automática','ai_sales_inbound_class_hard_bounce'=>'Rebote duro','ai_sales_inbound_class_soft_bounce'=>'Rebote blando','ai_sales_inbound_class_ambiguous'=>'Ambiguo','ai_sales_inbound_class_unclassified'=>'Sin clasificar','ai_sales_inbound_action_confirm_opt_out'=>'Confirmar baja (suprimir)','ai_sales_inbound_action_release_hold'=>'Liberar bloqueo','ai_sales_inbound_action_dismiss'=>'Descartar','ai_sales_inbound_action_override'=>'Corregir clasificación','ai_sales_inbound_override_reason_prompt'=>'Motivo de la corrección (obligatorio)','ai_sales_inbound_action_failed'=>'La acción falló.','ai_sales_inbound_from'=>'De','ai_sales_inbound_affected_recipient'=>'Destinatario afectado','ai_sales_inbound_blocking_email'=>'Correo bloqueado','ai_sales_inbound_hold_status'=>'Bloqueo','ai_sales_inbound_blocking_events'=>'Eventos bloqueantes','ai_sales_inbound_evidence'=>'Evidencia','ai_sales_inbound_action_confirm_suppression'=>'Confirmar supresión','ai_sales_inbound_action_confirm_hard_bounce'=>'Confirmar rebote duro (suprimir)',
		// Fase 2: búsqueda de contactos + estado de calificación.
		'ai_sales_status_processing' => 'PROCESANDO',
		'ai_sales_contact_type_named' => 'Contacto con nombre',
		'ai_sales_contact_department_inventory_warehouse' => 'Inventario / Almacén',
		'ai_sales_contact_department_purchasing' => 'Compras',
		'ai_sales_contact_department_logistics' => 'Logística',
		'ai_sales_contact_department_operations' => 'Operaciones',
		'ai_sales_contact_department_management' => 'Dirección',
		'ai_sales_contact_department_sales' => 'Ventas',
		'ai_sales_contact_department_support' => 'Soporte',
		'ai_sales_contact_department_generic' => 'General',
		'ai_sales_contact_department_other' => 'Otro',
		'ai_sales_contact_type_department' => 'Departamento',
		'ai_sales_contact_type_generic' => 'Contacto genérico',
		'ai_sales_contact_type_phone' => 'Teléfono',
		'ai_sales_contact_type_whatsapp' => 'WhatsApp',
		'ai_sales_contact_type_form' => 'Formulario de contacto',
		'ai_sales_contact_verification_official_published' => 'Publicado oficial',
		'ai_sales_contact_verification_externally_corroborated' => 'Corroborado externamente',
		'ai_sales_contact_verification_unverified' => 'Sin verificar',
		'ai_sales_contact_verification_manual' => 'Manual',
		'ai_sales_contact_verification_verified' => 'Verificado','ai_sales_contact_verification_inferred' => 'Inferido','ai_sales_contact_verification_rejected' => 'Rechazado','ai_sales_contact_type_email' => 'Correo','ai_sales_contact_type_linkedin' => 'LinkedIn',
		'ai_sales_find_contacts' => 'Buscar contactos',
		'ai_sales_rerun_contact_discovery' => 'Volver a buscar contactos',
		'ai_sales_retry_contact_discovery' => 'Reintentar búsqueda de contactos',
		'ai_sales_contact_discovery_queued' => 'Búsqueda de contactos en cola...',
		'ai_sales_contact_discovery_retrying' => 'La búsqueda de contactos se reintentará automáticamente...',
		'ai_sales_contact_discovery_completed' => 'Búsqueda de contactos completada.',
		'ai_sales_contact_discovery_no_contacts' => 'No se encontraron contactos verificados nuevos.',
		'ai_sales_contact_discovery_failed' => 'La búsqueda de contactos no pudo completarse.',
		'ai_sales_contact_discovery_hint' => 'Buscando canales de contacto públicos verificados. No se enviará ningún mensaje.',
		'ai_sales_contact_discovery_diagnostics' => 'Diagnóstico de búsqueda de contactos',
		'ai_sales_contact_discovery_connection_retry' => 'Conexión interrumpida. Reintentando el estado de la búsqueda de contactos...',
		'ai_sales_contact_discovery_session_expired' => 'Tu sesión ha expirado. Inicia sesión de nuevo para seguir comprobando la búsqueda de contactos.',
		'ai_sales_contact_discovery_queue_failed' => 'No se pudo poner en cola la búsqueda de contactos. Envía de nuevo para reanudar la misma solicitud de forma segura.',
		'ai_sales_contact_status_queued' => 'EN COLA',
		'ai_sales_contact_status_processing' => 'PROCESANDO',
		'ai_sales_contact_status_retrying' => 'REINTENTANDO',
		'ai_sales_contact_status_no_contacts' => 'SIN CONTACTOS',
		'ai_sales_contacts_empty' => 'Aún no hay contactos',
		'ai_sales_contacts_empty_hint' => 'Ejecuta la búsqueda de contactos para buscar canales de contacto públicos verificados.',
		'ai_sales_contact_email' => 'Correo',
		'ai_sales_contact_phone' => 'Teléfono',
		'ai_sales_contact_whatsapp' => 'WhatsApp',
		'ai_sales_contact_form' => 'Formulario de contacto',
		'ai_sales_open_contact_form' => 'Abrir formulario de contacto',
		'ai_sales_contact_discovered_at' => 'Descubierto',
		'ai_sales_contact_relevance' => 'Relevancia',
		'ai_sales_contact_confidence' => 'Confianza',
		'ai_sales_contact_evidence' => 'Evidencia',
		// Company Research diagnostics: localized user
		// messages; raw codes stay in expanded details.
		'ai_sales_level_high' => 'ALTA',
		'ai_sales_source_official_website' => 'sitio oficial',
		'ai_sales_source_external' => 'fuente externa',
		'ai_sales_source_social' => 'perfil social',
		'ai_sales_page_homepage' => 'inicio',
		'ai_sales_page_about' => 'nosotros',
		'ai_sales_page_contact' => 'contacto',
		'ai_sales_page_catalogue' => 'catálogo',
		'ai_sales_page_other' => 'página',
		'ai_sales_level_medium' => 'MEDIA',
		'ai_sales_level_low' => 'BAJA',
		'ai_sales_diag_insufficient_evidence' => 'No se encontró suficiente evidencia verificada para confirmar la identidad de esta empresa.',
		'ai_sales_diag_no_official_website' => 'No se pudo confirmar un sitio web oficial de la empresa.',
		'ai_sales_diag_official_website_unreachable' => 'No se pudo acceder al sitio web oficial de la empresa.',
		'ai_sales_diag_identity_not_corroborated' => 'La identidad de la empresa no pudo corroborarse con fuentes independientes.',
		'ai_sales_diag_conflicting_identity' => 'Las fuentes no coinciden sobre la identidad de esta empresa.',
		'ai_sales_diag_research_timeout' => 'La investigación tardó demasiado y venció el tiempo. Se reintentará automáticamente.',
		'ai_sales_diag_provider_unavailable' => 'El proveedor de investigación no estaba disponible. Se reintentará automáticamente.',
		'ai_sales_diag_provider_error' => 'El proveedor de investigación devolvió un error.',
		'ai_sales_diag_invalid_provider_response' => 'El proveedor de investigación devolvió una respuesta ilegible.',
		'ai_sales_diag_company_busy' => 'Ya hay otra investigación o etapa en curso para esta empresa.',
		'ai_sales_diag_worker_interrupted' => 'El proceso de investigación se interrumpió antes de terminar. El trabajo se recuperó para reintentarlo.',
		'ai_sales_diag_company_not_found' => 'La empresa ya no existe.',
		'ai_sales_diag_invalid_company' => 'Los datos de la empresa no son válidos para la investigación.',
		'ai_sales_diag_total_timeout' => 'La investigación agotó su tiempo antes de verificar suficiente evidencia.',
		'ai_sales_diag_evidence_timeout' => 'La recuperación de evidencia agotó su tiempo.',
		'ai_sales_diag_no_evidence' => 'No se recuperó evidencia utilizable para esta empresa.',
		'ai_sales_diag_no_accepted_evidence' => 'La evidencia recuperada no superó la verificación para esta empresa.',
		'ai_sales_diag_transient_research_failure' => 'La investigación se interrumpió por un problema temporal. Se reintentará automáticamente.',
		'ai_sales_diag_transient_research_failed' => 'La investigación se interrumpió por un problema temporal y no pudo completarse. Inténtalo de nuevo.',
		'ai_sales_diag_official_retrieval_timeout' => 'La recuperación del sitio web oficial agotó el tiempo de espera.',
		'ai_sales_diag_official_retrieval_failed' => 'No se pudo recuperar el sitio web oficial de la empresa.',
		'ai_sales_diag_external_search_timeout' => 'La búsqueda de fuentes de corroboración agotó el tiempo de espera.',
		'ai_sales_diag_external_search_failed' => 'La búsqueda de fuentes de corroboración falló.',
		'ai_sales_diag_evidence_budget_exhausted' => 'La recuperación de evidencia agotó su tiempo.',
		'ai_sales_diag_total_budget_exhausted' => 'La investigación agotó su tiempo antes de verificar suficiente evidencia.',
		'ai_sales_diag_connection_failed' => 'No se pudo acceder a una fuente.',
		'ai_sales_diag_dns_resolution_failed' => 'No se pudo resolver la dirección de una fuente.',
		'ai_sales_diag_dns_timeout' => 'La resolución de la dirección de una fuente agotó el tiempo de espera.',
		'ai_sales_diag_request_timeout' => 'La recuperación de una fuente agotó el tiempo de espera.',
		'ai_sales_diag_name_mismatch' => 'El nombre encontrado en la evidencia no coincide con esta empresa.',
		'ai_sales_diag_analysis_rejected' => 'El resultado del análisis no superó la verificación y se descartó.',
		'ai_sales_diag_ai_provider_failed' => 'El proveedor de IA falló durante el análisis.',
		'ai_sales_diag_insufficient_page_text' => 'Una página recuperada contenía demasiado poco texto utilizable.',
		'ai_sales_diag_official_content_parked' => 'El sitio web oficial parece aparcado o de relleno, así que no es evidencia de la empresa.',
		'ai_sales_diag_official_content_unrelated' => 'Se recuperó contenido oficial, pero no pudo relacionarse con esta empresa.',
		'ai_sales_diag_official_text_too_thin' => 'Se recuperó contenido oficial, pero contenía demasiado poco texto relevante para investigar la empresa.',
		'ai_sales_diag_official_snippet_too_thin' => 'Los fragmentos de búsqueda oficiales contenían demasiado poco texto relevante para investigar la empresa.',
		'ai_sales_diag_external_uncorroborated_only' => 'Solo se encontró evidencia externa sin corroborar; la identidad no pudo establecerse con seguridad.',
		'ai_sales_diag_robots_disallowed' => 'Las reglas robots del sitio web no permiten leer las páginas necesarias.',
		'ai_sales_diag_robots_crawl_delay_exceeds_budget' => 'El sitio web pide a los rastreadores esperar más de lo que permite el tiempo de investigación.',
		'ai_sales_diag_unsupported_content_type' => 'Una fuente devolvió un tipo de contenido que no puede leerse como evidencia.',
		'ai_sales_diag_budget_exceeded' => 'La investigación superó su límite de tamaño o de tiempo.',
		'ai_sales_diag_tls_failed' => 'La conexión segura con una fuente falló (TLS/certificado).',
		'ai_sales_diag_invalid_http_response' => 'Una fuente devolvió una respuesta no válida.',
		'ai_sales_diag_truncated_response' => 'La respuesta de una fuente se cortó antes de terminar.',
		'ai_sales_diag_response_too_large' => 'La respuesta de una fuente era demasiado grande para leerla con seguridad.',
		'ai_sales_diag_http_status' => 'Una fuente respondió con el estado HTTP {status}.',
		'ai_sales_diag_blocked_source' => 'La dirección de una fuente se bloqueó por motivos de seguridad.',
		'ai_sales_diag_redirect_problem' => 'Una fuente redirigió de una forma que no pudo seguirse con seguridad.',
		'ai_sales_diag_unsupported_content' => 'Una fuente usa un formato o codificación que no puede leerse.',
		'ai_sales_diag_invalid_address' => 'La dirección de una fuente no es válida para la investigación.',
		'ai_sales_diag_generic' => 'Parte de la investigación no pudo completarse. Consulta los detalles técnicos.',
		'ai_sales_diag_technical_details' => 'Detalles técnicos',
		'ai_sales_diag_stage_retrieved' => 'recuperados {count}',
		'ai_sales_diag_stage_rejected' => 'rechazados {count}',
		'ai_sales_diag_stage_duration' => 'duración {duration}',
		'ai_sales_diag_value_yes' => 'sí',
		'ai_sales_diag_value_no' => 'no',
		'ai_sales_stage_dns' => 'Resolución de dirección (DNS)',
		'ai_sales_stage_ssrf_validation' => 'Comprobación de seguridad de la dirección',
		'ai_sales_stage_tls' => 'Conexión segura (TLS)',
		'ai_sales_stage_robots' => 'Reglas robots',
		'ai_sales_stage_redirects' => 'Redirecciones',
		'ai_sales_stage_http' => 'Descarga de páginas (HTTP)',
		'ai_sales_stage_parsing' => 'Lectura de páginas',
		'ai_sales_stage_extraction' => 'Extracción de texto',
		'ai_sales_stage_evidence_validation' => 'Verificación de evidencia',
		'ai_sales_stage_ai' => 'Análisis con IA',
		'ai_sales_stage_budget' => 'Presupuesto de tiempo',
		'ai_sales_stage_evidence' => 'Recuperación de evidencia',
		'ai_sales_stage_status_ok' => 'completado',
		'ai_sales_stage_status_partial' => 'completado parcialmente',
		'ai_sales_stage_status_timeout' => 'tiempo agotado',
		'ai_sales_stage_status_failed' => 'falló',
		'ai_sales_stage_status_rejected' => 'rechazado',
		'ai_sales_stage_status_skipped' => 'omitido',
		'ai_sales_detail_retrieved_count' => 'Páginas recuperadas',
		'ai_sales_detail_accepted_evidence_count' => 'Evidencia aceptada',
		'ai_sales_detail_rejected_count' => 'Páginas rechazadas',
		'ai_sales_detail_accepted_source_count' => 'Fuentes aceptadas',
		'ai_sales_detail_rejected_source_count' => 'Fuentes rechazadas',
		'ai_sales_detail_verified_claim_count' => 'Hallazgos verificados',
		'ai_sales_detail_inferred_claim_count' => 'Hallazgos inferidos',
		'ai_sales_detail_unknown_claim_count' => 'Hallazgos desconocidos',
		'ai_sales_detail_rejected_claim_count' => 'Hallazgos rechazados',
		'ai_sales_detail_rejected_field_count' => 'Campos rechazados',
		'ai_sales_detail_dropped_claim_count' => 'Hallazgos descartados',
		'ai_sales_detail_remapped_claim_count' => 'Hallazgos reasignados',
		'ai_sales_detail_event_count' => 'Eventos de diagnóstico',
		'ai_sales_detail_byte_count' => 'Bytes leídos',
		'ai_sales_detail_elapsed_ms' => 'Duración total',
		'ai_sales_detail_duration_ms' => 'Duración',
		'ai_sales_detail_evidence_elapsed_ms' => 'Duración de la recuperación de evidencia',
		'ai_sales_detail_ai_elapsed_ms' => 'Duración del análisis con IA',
		'ai_sales_detail_evidence_budget_seconds' => 'Tiempo para evidencia (s)',
		'ai_sales_detail_total_budget_seconds' => 'Tiempo total (s)',
		'ai_sales_detail_ai_budget_seconds' => 'Tiempo para IA (s)',
		'ai_sales_detail_ai_started' => 'Análisis con IA iniciado',
		'ai_sales_detail_ai_status' => 'Estado del análisis con IA','ai_sales_detail_official_pages_retrieved'=>'Páginas oficiales obtenidas','ai_sales_detail_official_contacts_found'=>'Contactos oficiales encontrados','ai_sales_detail_official_retrieval_failures'=>'Fallos al obtener páginas oficiales','ai_sales_detail_evidence_urls_total'=>'URL de evidencia','ai_sales_detail_evidence_urls_official'=>'URL oficiales de evidencia','ai_sales_detail_evidence_urls_ignored'=>'URL de evidencia ignoradas','ai_sales_detail_external_search_results'=>'Resultados externos de búsqueda','ai_sales_detail_external_contacts_found'=>'Contactos externos encontrados','ai_sales_detail_external_skipped'=>'Búsqueda externa omitida','ai_sales_detail_ai_used'=>'IA utilizada','ai_sales_detail_rejected_external_fields'=>'Campos externos rechazados',
		'ai_sales_detail_failure_class' => 'Tipo de fallo',
		'ai_sales_detail_failure_code' => 'Motivo del fallo',
		'ai_sales_detail_gate_code' => 'Motivo de la puerta de evidencia',
		'ai_sales_detail_code' => 'Motivo',
		'ai_sales_detail_execution_profile' => 'Perfil de ejecución',
		'ai_sales_failure_class_transient' => 'Temporal: se reintentará',
		'ai_sales_failure_class_permanent' => 'Permanente',
		'ai_sales_failure_class_genuine_insufficient_evidence' => 'Evidencia realmente insuficiente',
		'ai_sales_ai_status_not_started' => 'no iniciado',
		'ai_sales_ai_status_skipped' => 'omitido',
		'ai_sales_ai_status_failed' => 'falló',
		'ai_sales_ai_status_completed' => 'completado',
		'ai_sales_ai_status_running' => 'en curso',
		'ai_sales_unknown_verified_name' => 'El nombre verificado de la empresa no pudo establecerse a partir de la evidencia.',
		'ai_sales_unknown_verified_country' => 'El país verificado no pudo establecerse a partir de la evidencia.',
		'ai_sales_unknown_verified_city' => 'La ciudad verificada no pudo establecerse a partir de la evidencia.',
		'ai_sales_unknown_verified_activity' => 'La actividad verificada no pudo establecerse a partir de la evidencia.',
		'ai_sales_unknown_claims_removed' => 'Algunos hallazgos propuestos no pudieron verificarse con la evidencia y se eliminaron.',
		'ai_sales_unknown_research_timeout' => 'La investigación agotó el tiempo antes de completar el análisis.',
		'pricing_max_members'    => 'Máx. usuarios',
		'pricing_max_admins'     => 'Máx. administradores',
		'pricing_max_branches'   => 'Máx. sucursales',
		'pricing_max_products'   => 'Máx. productos',
		'pricing_as_agreed'      => 'Según acuerdo',
		'pricing_shipping'       => 'Servicio de seguimiento de envíos',
		'pricing_priority'       => 'Soporte prioritario',

		// footer
		'footer_rights'        => 'Todos los derechos reservados.',
		'footer_contact_title' => 'Contáctanos',
		'footer_name'          => 'Tu nombre',
		'footer_email'         => 'Tu correo electrónico',
		'footer_message'       => 'Tu mensaje',
		'footer_send'          => 'Enviar',

		// Privacy & GDPR
		'gdpr_title' 		  => 'Política del RGPD / DPA',
		'terms_title' 		  => 'Términos de uso',

		// signup checks
		'signup_terms_prefix' => 'Acepto las',
		'signup_terms_link'   => 'condiciones y términos',
		'signup_terms_suffix' => 'de uso de AllStockControl',
		'signup_privacy_text' => 'para el tratamiento de datos personales. Se aplica el RGPD (UE) y las leyes aplicables.',

		// footer seo links
		'footer_seo_title'        => 'Soluciones de control de inventario',
		// 'footer_seo_inventory'   => 'Software de control de inventario',
		'footer_seo_smallbiz'    => 'Software de inventario para pequeñas empresas',
		'footer_seo_cloud'       => 'Sistema de inventario en la nube',
		'footer_seo_multilocation'=> 'Control de stock multi-sucursal',
		'footer_seo_pricing'     => 'Precios del software de inventario',

		// IN LOGs page
		// Header:
		'header_products' => 'Productos',
		'header_storage' => 'Almacenamiento',
		'header_customers' => 'Clientes',
		'header_shipping' => 'Envíos',
		'header_sales' => 'Ventas',
		'header_payments' => 'Pagos',
		'header_Reports' => 'Informes',
		'header_settings' => 'Configuración',
		'header_system_admin' => 'Administración del sistema',
		'header_logout' => 'Cerrar sesión',

		// profile page
		'profile_greeting' => 'Hola, ',
		'user_fallback_name' => 'Usuario',

		// info box
		'welcome_title' => 'Bienvenido a',
		'welcome_desc' => 'Ahora tienes acceso completo a nuestra plataforma de control de inventario, dándote el control total sobre el seguimiento y la optimización de tu stock. ¿A dónde llevará la eficiencia tu negocio hoy?',

		//small boxes
		'smallbox_my_info' => 'Mi información',
		'smallbox_selected_pack' => 'Pack seleccionado',
		'smallbox_company_data' => 'Datos de la empresa',
		'smallbox_spot' => 'Spot',

		'smallbox_members' => 'Miembros',
		'smallbox_products_limit' => 'Límite de prod',

		'smallbox_name' => 'Nombre',

		//small box buttons
		'edit_my_data' => 'Actualizar información',
		'subscription' => 'Suscripción',
		'add_members' => 'Agregar miembros',
		'manage_companies' => 'Administrar empresas',
		'complete_company_profile' => 'Completar perfil de empresa',

		// content titles
		'user_list' => 'Lista de usuarios',
		'products_list' => 'Lista de productos',
		'storage_list' => 'Lista de almacenamiento',
		'customers_list' => 'Lista de clientes',
		'sales_list' => 'Lista de ventas',
		'payments_list' => 'Lista de pagos',
		'notifications' => 'Notificaciones',

		// Forms
		'edit_profile_title' => 'Editar mi perfil',
		'upgrade_your_plan' => 'Actualizar tu plan',
		'select_a_subscription_pack' => 'Selecciona un pack de suscripción',
		'add_edit_company_title' => 'Agregar o editar empresa o afiliado',
		'add_member_title' => 'Agregar un nuevo miembro a tu empresa',
		'edit_member_title' => 'Editar información del miembro',
		'company_info' => 'Información de la empresa',
		'add_product_title' => 'Agregar un nuevo producto',
		'product_form_simple_intro' => 'Agrega un nuevo producto a tu inventario. Completa los campos requeridos y haz clic en "Guardar" para agregar el producto a tu lista de stock.',
		'show_advanced_options' => 'Mostrar opciones avanzadas',
		'hide_advanced_options' => 'Ocultar opciones avanzadas',
		'add_category_or_subcategory' => 'Agregar una nueva categoría o subcategoría',
		'product_options' => 'Opciones del producto',
		'edit_product_title' => 'Editar producto',
		'delete_product_title' => 'Eliminar producto',
		'storage_options' => 'Opciones de almacenamiento',
		'add_or_edit_slot' => 'Agregar o editar slot',
		'add_or_edit_storage' => 'Agregar o editar almacenamiento',
		'slot_options' => 'Opciones del slot',
		'add_customer_title' => 'Agregar un nuevo cliente',
		'customer_data' => 'Datos del cliente',
		'customer_reference' => 'Referencia del cliente',
		'customer_options' => 'Opciones del cliente',
		'edit_customer_title' => 'Editar cliente',
		'delete_customer_title' => 'Eliminar cliente',
		'create_sale_title' => 'Crear una nueva venta',
		'method_of_payment' => 'Método de pago',
		'sale_options' => 'Opciones de la venta',
		'edit_sale_title' => 'Editar venta',
		'delete_sale_title' => 'Eliminar venta',
		'crete_payment_title' => 'Crear un nuevo pago',
		'payment_options' => 'Opciones en pago',

		'estimated_cost' => 'Costo estimado',
		'select_extra_service' => 'Seleccionar servicio adicional',
		'confirm_delete_product' => '¿Estás seguro de que quieres eliminar este producto?',
		'confirm_delete_customer' => '¿Estás seguro de que quieres eliminar este cliente?',
		'confirm_delete_sale' => '¿Estás seguro de que quieres eliminar esta venta y todos los datos asociados?',
		'confirm_delete_payment' => '¿Estás seguro de que quieres eliminar este pago?',

		'form_drop_image' => 'Suelta la imagen aquí o haz clic para seleccionar',
		'form_name' => 'Nombre',
		'form_surname' => 'Apellido',
		'form_birthday' => 'Fecha de nacimiento',
		'form_country_code' => 'Código de país',
		'form_user_role' => 'Rol del usuario',
		'select_document_type' => 'Selecciona un tipo de documento',

		'company_name' => 'Nombre de la empresa',
		'organization_no' => 'Número de organización',
		'company_address' => 'Dirección de la empresa',
		'company_country_code' => 'Código de país',
		'company_phone' => 'Teléfono de la empresa',

		'slot_name' => 'Nombre del slot',
		'current_capacity' => 'Capacidad actual',
		'max_capacity' => 'Capacidad máxima',

		'customer_type' => 'Tipo de cliente',
		'document_type' => 'Tipo de documento',
		'document_no' => 'Número de documento',
		'references_1' => 'Referencia 1',
		'references_1_phone' => 'Teléfono de referencia 1',
		'references_2' => 'Referencia 2',
		'references_2_phone' => 'Teléfono de referencia 2',

		'person_who_pays' => 'Persona que paga',

		'product_search' => 'Buscar productos',
		'storage_or_product_no' => 'Número de almacenamiento/producto',
		'search_slot' => 'Buscar slot',
		'search_customer' => 'Buscar cliente',
		'search_sale' => 'Buscar venta',
		'search_payment' => 'Buscar pago',
		'search_messages' => 'Buscar Mensages',
		'select_a_notification' => 'Seleccione una notificacion',

		'enter_name_or_document' => 'Ingresa nombre o número de documento',
		'enter_product_name' => 'Ingresa nombre del producto',
		'mark_category' => 'Marcar / Categoría',
		'model' => 'Modelo',
		'sub_model' => 'Sub/Modelo',
		'message' => 'Mensaje',

		// Onboarding Guide
		'get_your_inventory_ready' => 'Prepara tu inventario',

		'track_your_progress' => 'Sigue tu progreso',
		'company_setup' => 'Completa tu perfil de empresa',
		'create_first_product' => 'Crea tu primer producto',
		'add_first_customer' => 'Agrega tu primer cliente',
		'record_your_first_sale' => 'Registra tu primera venta',

		'first_company_reward_eyebrow' => 'Perfil de empresa completado.',
		'first_company_reward_title' => '¡Tu empresa está lista!',
		'first_company_reward_description' => '¡Excelente! El perfil de tu empresa ya está configurado. Estás un paso más cerca de tener tu inventario listo.',

		'track_desc' => 'Aquí puedes ver los pasos necesarios para configurar tu inventario.',
		'first_product_desc' => 'Comienza agregando un producto a tu inventario. Toma menos de un minuto.',
		'first_customer_desc' => 'Crea el perfil de tu primer cliente para gestionar y dar seguimiento a tus ventas más fácilmente.',
		'first_sale_desc' => 'Registra tu primera venta y observa cómo tu inventario se actualiza en tiempo real.',

		'first_client_reward_eyebrow' => 'Primer cliente agregado.',
		'first_client_reward_title' => '¡Tu primer cliente está listo!',
		'first_client_reward_description' => '¡Excelente! Has agregado tu primer cliente. Ahora puedes usar su perfil al registrar ventas.',
		'view_my_customer' => 'Ver mi cliente',
		'create_another_customer' => 'Crear otro cliente',

		'first_sale_reward_eyebrow' => 'Primera venta registrada.',
		'first_sale_reward_title' => '¡Realizaste tu primera venta!',
		'first_sale_reward_description' => '¡Excelente! Has registrado tu primera venta y tu inventario se ha actualizado. La configuración inicial ya está completa.',
		'view_my_sale' => 'Ver mi venta',
		'go_to_dashboard' => 'Ir al panel',

		'next' => 'Siguiente',
		'back' => 'Atrás',
		'done' => 'Hecho',

		// Onboarding Guide - Tooltips
		'welcome_to_allstockcontrol' => '¡Bienvenido a AllStockControl!',
		'start_your_inventory' => '¡Comienza tu viaje de inventario!',
		'welcome_first_product_description' => 'Comencemos creando tu primer producto. Esto te ayudará a entender cómo gestionar tu inventario de manera efectiva.',
		'create_first_product_help' => 'Haz clic aquí para crear tu primer producto y comenzar a gestionar tu inventario.',
		'create_my_first_product' => 'Crear mi primer producto',
		'explore_dashboard_first' => 'Explorar el tablero primero',

		'first_product_reward_eyebrow' => 'Primer producto creado.',
		'first_product_reward_title' => '¡Tu primer hito está completo!',
		'first_product_reward_description' => '¡Buen trabajo! Has completado tu primer hito de inventario. Aquí tienes una pequeña recompensa para celebrar.',
		'view_my_product' => 'Ver mi producto',
		'create_another_product' => 'Crear otro producto',

		// Payment
		'non_payment_message' => '¡Esta suscripción está actualmente inactiva por falta de pago!',
		'non_payment_message_reactivate' => 'Tu suscripción ha sido desactivada debido a la falta de pago. Si deseas continuar utilizando el sistema de control de stock de AllStockControl, por favor revisa los detalles de pago y reactiva tu suscripción.',

		'your_free_trial_has_expired' => '¡Tu paquete de prueba gratuita de 30 días ha expirado!',
		'trial_expired_desc' => 'Tu paquete de prueba gratuita de 30 días ha expirado. Si deseas continuar utilizando el sistema de control de stock de AllStockControl, por favor elige uno de nuestros paquetes de suscripción que mejor se adapte a tus necesidades.',
		'trial_expired_warning' => 'Si no actualizas tu paquete, todos los datos guardados hasta este punto serán eliminados dentro de 14 días.',

		// Products
		'single_unit' => 'Unidad simple',
		'multi_pack' => 'Multi-pack',
		'product_name' => 'Nombre del producto',
		'hs_code' => 'Fracción arancelaria (HS Code)',
		'type' => 'Tipo',
		'qty' => 'Cant.',
		'stock' => 'Stock',
		'export' => 'Exportar',
		'units' => 'Unidades',
		'weight_unit' => 'peso / unidad',
		'total_weight' => 'Peso total',
		'year' => 'Año',
		'currency' => 'Moneda',
		'price' => 'Precio',
		'purpose' => 'Propósito',

		'uncategorized' => 'Sin categoría',
		'no_model' => 'Sin modelo asignado',
		'no_submodel' => 'Sin sub/modelo asignado',

		// Buttons
		'cancel' => 'Cancelar',
		'update' => 'Actualizar',
		'upgrade' => 'Mejorar plan',
		'create_affiliate' => 'Crear afiliado',
		'ok' => 'Aceptar',
		'confirm' => 'Confirmar',
		'create' => 'Crear',
		'delete_account' => 'Eliminar cuenta',
		'create_product' => 'Crear producto',
		'create_category' => 'Crear categoría',
		'new_mark' => 'Nueva marca',
		'new_model' => 'Nuevo modelo',
		'new_submodel' => 'Nuevo sub/modelo',
		'request_product' => 'Solicitar producto',
		'edit_product' => 'Editar producto',
		'delete_product' => 'Eliminar producto',
		'storage_menu' => 'Menú de almacenamiento',
		'manage_slots' => 'Gestionar slots',
		'manage_storage' => 'Gestionar almacenamiento',
		'create_slot' => 'Crear slot',
		'add_storage' => 'Agregar almacenamiento',
		'select_slot' => 'Selecciona un slot',
		'save_changes' => 'Guardar cambios',
		'delete_slot' => 'Eliminar slot',
		'create_customer' => 'Crear cliente',
		'edit_customer' => 'Editar cliente',
		'delete_customer' => 'Eliminar cliente',
		'create_sale' => 'Crear venta',
		'reactivate_subscription' => 'Reactivar suscripción',
		'upgrade_package' => 'Actualizar tu paquete',
		'edit_sale' => 'Editar venta',
		'more_information' => 'Más información',
		'delete_sale' => 'Eliminar venta',
		'make_payment' => 'Realizar un pago',
		'edit_payment' => 'Editar pago',
		'delete_payment' => 'Eliminar pago',
		'send' => 'Enviar',

		// Global arrays
		'package_descriptions' => [
			'try_pack' => 'Prueba nuestro software de gestión de inventario gratis por 30 días. No se requiere tarjeta de crédito.',
			'starter_pack' => 'Ideal para freelancers y negocios muy pequeños que comienzan con el control de inventario.',
			'basic_pack' => 'Perfecto para pequeñas tiendas que necesitan un mejor control de productos y movimientos de stock.',
			'business_pack' => 'Diseñado para negocios en crecimiento que gestionan inventario en múltiples ubicaciones.',
			'growth_pack' => 'Para negocios que escalan operaciones con múltiples ubicaciones y equipos.',
			'scale_pack' => 'Construido para operaciones grandes que requieren rendimiento, control y escalabilidad.',
			'enterprise_pack' => 'Solución de inventario personalizada para grandes organizaciones. Contáctanos para un plan a medida.'
		],

		'document_types' => [
			'national_id_cedula' => 'Identificación nacional / Cédula',
			'passport' => 'Pasaporte',
			'driver_license' => 'Licencia de conducir',
			'social_security_card' => 'Tarjeta de seguridad social',
			'tax_id' => 'Identificación fiscal',
			'other' => 'Otro',
		],

		'general_status' => [
			'active' => 'Activo',
			'inactive' => 'Inactivo'
		],

		'customer_types' => [
			'regular' => 'Regular',
			'vip' => 'VIP',
			'wholesale' => 'Mayorista',
			'retail' => 'Minorista',
			'online' => 'En línea',
			'other' => 'Otro',
		],

		// messages
		'no_marks_found' => 'No se encontraron marcas',
		'no_models_found' => 'No se encontraron modelos para esta marca',
		'no_submodels_found' => 'No se encontraron sub/modelos para este modelo',
		'no_results_yet' => 'Aún no hay resultados',
		'product_found' => 'Producto encontrado',
		'no_product_found' => 'No se encontró ningún producto',
		'no_slots_found' => 'No se encontraron slots.',
		'slot_info' => 'Información del slot',

		// Global
		'company' => 'Compañia',
		'product' => 'Producto',
		'customer' => 'Cliente',
		'order' => 'Orden',
		'phone' => 'Teléfono',
		'loading' => 'Cargando...',
		'branches' => 'Sucursales',
		'memmbers' => 'Miembros',
		'description' => 'Descripción',
		'address' => 'Dirección',
		'birthdate' => 'Fecha de nacimiento',
		'quantity' => 'Cantidad',
		'min_quantity' => 'Cantidad mínima',
		'password' => 'Contraseña',
		'status' => 'Estado',
		'close' => 'Cerrar',
		'continue' => 'Continuar',

		'initial' => 'Inicial',
		'delivery_date' => 'Fecha de entrega',
		'remaining' => 'Restante',
		'interest' => 'Interés',
		'installments_month' => 'Cuotas/mes',
		'payment_date' => 'Fecha de pago',
		'due' => 'Restante',
		'price_sum' => 'Suma de precios',
		'interest_type' => 'Tipo de interés',
		'select_interest_rate' => 'Seleccione la tasa de interés',
		'fixed' => 'Interés fijo',
		'reducing_balance' => 'Interés en saldo decreciente',
		'total_interest' => 'Interés total',
		'percent' => 'Porcentaje',
		'amount' => 'Monto',
		'principal' => 'Principal',
		'installment' => 'Cuota',
		'payment_no' => 'Pago No.',

		'from' => 'Desde',
		'to' => 'Hasta',
		'date' => 'Fecha',

		'handled' => 'Manejado',
	],
	'sv' => [
		'title'       => 'Lagerprogram och lagerkontroll för småföretag | AllStockControl',
		'meta_description' => 'Enkelt lagerprogram för småföretag. Följ lagersaldo i realtid, hantera flera platser och få full lagerkontroll. Testa gratis – inget kreditkort krävs.',
		'features_h2' => 'Viktigaste funktionerna',
		'pricing_h2'  => 'Priser och paket',
		'content_language' => 'sv',

		// front header
		'nav_start'    => 'Start',
		'nav_features' => 'Funktioner',
		'nav_pricing'  => 'Priser',
		'nav_signup'   => 'Registrera dig',

		// JS toggle texts ✔ ADD THESE
		'toggle_signup' => 'Registrera dig',
		'toggle_login'  => 'Logga in',

		// banner
		'home_main_h1'		 => 'Lagerprogram och lagerkontroll för småföretag',
		'home_main_subtitle' => 'Hantera lager, lagersaldo och lagertransaktioner i realtid utan kalkylblad eller krångliga system. Full kontroll från valfri enhet.',
		'home_cta'			 => 'Testa lagerhanteringssystemet gratis',
		'cta_note'			 => 'Inget kreditkort krävs · Avsluta när som helst',
		'signup_message'	 => 'Skapa ett gratis konto och börja kontrollera företagets lager enkelt och säkert.',

		// catch container
		'excel_eyebrow' => 'Enkelt lagerprogram för småföretag',

		'excel_h2' => 'Använder du fortfarande Excel för att hålla koll på lagret?',

		'excel_p1' => 'Kalkylblad kan fungera för enkel lagerkontroll, men när företaget växer leder de ofta till felaktigt lagersaldo, manuella misstag och onödigt extraarbete.',

		'excel_p2' => 'AllStockControl är ett enkelt lagerhanteringssystem för småföretag som hjälper dig att gå från Excel och manuell lagerhantering till lagerkontroll i realtid, tillgänglig från valfri enhet.',

		'excel_cta' => 'Börja hantera ditt lager enklare',

		'cta_no_card' => 'Inget kreditkort krävs',
		'cta_cancel_anytime' => 'Avsluta när du vill',

		'excel_before_title' => 'Lagerhantering med Excel',

		'excel_problem_1_title' => 'Felaktigt lagersaldo',
		'excel_problem_1_desc' => 'Lagersaldot i kalkylblad kan snabbt bli inaktuellt när varor rör sig in och ut ur lagret.',

		'excel_problem_2_title' => 'Manuella lagerfel',
		'excel_problem_2_desc' => 'Manuell registrering av in- och utleveranser ökar risken för fel i lagret.',

		'excel_problem_3_title' => 'Svårt att skala',
		'excel_problem_3_desc' => 'Kalkylblad blir svårare att hantera när antalet produkter, användare och platser växer.',

		'excel_li_1' => 'Se ditt verkliga lagersaldo i realtid',
		'excel_solution_1_desc' => 'Håll lagersaldot uppdaterat när varor rör sig in och ut ur lagret.',

		'excel_li_2' => 'Hantera in- och utleveranser',
		'excel_solution_2_desc' => 'Registrera lagerrörelser och minska manuella fel.',

		'excel_li_3' => 'Hantera lager mellan användare och platser',
		'excel_solution_3_desc' => 'Håll lagret organiserat mellan flera användare och platser.',


		// descriptions container
		'desc_1_title' => 'Molnbaserad lagerkontroll – var du än är',
		'desc_1_text'  => 'AllStockControl är ett molnbaserat lagerhanteringssystem för småföretag. Hantera ditt lager i realtid från dator, surfplatta eller mobil – utan kalkylblad eller fasta platser.',

		'desc_2_title' => 'Håll lagret organiserat och under full kontroll',
		'desc_2_text'  => 'Organisera varje produkt med tydlighet och precision. AllStockControl gör det enkelt att registrera in- och utleveranser samt lagerförflyttningar i realtid.',

		'desc_3_title' => 'Kontrollera utleveranser och leveranser utan fel',
		'desc_3_text'  => 'Registrera varje varuutgång innan leverans. AllStockControl hjälper dig att undvika fel i order, hålla lagret uppdaterat och säkerställa korrekta leveranser.',

		'desc_4_title' => 'Fatta trygga beslut med full lagerkontroll',
		'desc_4_text'  => 'Med uppdaterad lagerinformation i realtid ger AllStockControl dig trygghet i beslutsfattandet. Undvik fel, minska förluster och behåll full kontroll.',

		// features section
		'features_title' => 'Funktioner för lagerhantering',

		'feature_plan_title' => 'Skalbara planer för växande team',
		'feature_plan_desc'  => 'Välj lagerhanteringsplaner baserat på antal användare, filialer och produkter. Systemet växer i takt med ditt företag.',

		'feature_multibranch_title' => 'Lager per filial eller lagerplats',
		'feature_multibranch_desc'  => 'Hantera och separera lagersaldo per plats och håll korrekta lagernivåer i varje filial i realtid.',

		'feature_roles_title' => 'Användarroller och behörigheter',
		'feature_roles_desc'  => 'Tilldela roller och behörigheter till administratörer och teammedlemmar för säker, strukturerad och kontrollerad lagerhantering.',

		'feature_catalog_title' => 'Organiserad produktkatalog',
		'feature_catalog_desc'  => 'Organisera produkter med bilder, beskrivningar, kategorier och underkategorier för snabbare och tydligare lagerkontroll.',

		'feature_search_title' => 'Snabb sökning och smart filtrering',
		'feature_search_desc'  => 'Hitta produkter direkt med snabb sökning och smarta filter och spara tid i det dagliga arbetet.',

		'feature_stock_title' => 'Undvik dålig lagerkontroll',
		'feature_stock_desc'  => 'Registrera inleveranser, utleveranser och justeringar i realtid för att minska felaktiga lagersaldon, missade försäljningar och onödiga inköp.',

		'feature_transfers_title' => 'Överföringar mellan filialer',
		'feature_transfers_desc'  => 'Flytta lager mellan platser med full spårbarhet, utan borttappade varor eller oklarheter.',

		'feature_min_stock_title' => 'Miniminivåer och lagerlarm',
		'feature_min_stock_desc'  => 'Sätt miniminivåer och få varningar innan varor tar slut. Ett enkelt sätt att undvika dålig lagerkontroll, förluster och förseningar.',

		'feature_cloud_title' => 'Molnbaserat lagerhanteringssystem',
		'feature_cloud_desc'  => 'Kom åt ditt lager var som helst via ett säkert molnbaserat system, från dator, surfplatta eller mobil.',

		'feature_responsive_title' => 'Responsivt och lättanvänt gränssnitt',
		'feature_responsive_desc'  => 'Ett snabbt, tydligt och mobilvänligt gränssnitt anpassat för både desktop och mobil, enkelt för hela teamet.',
	
		// pricing section
		'pricing_title_main' => 'Flexibla lagerhanteringsplaner för småföretag',
		'pricing_subtitle'   => 'AllStockControl hjälper småföretag att hantera sitt lager på ett enkelt, tydligt och effektivt sätt. Följ lagertransaktioner, organisera produkter och skapa rapporter var du än är. Välj ett flexibelt månadsabonnemang utan bindningstid.',
		'pricing_employees_title' => 'Välj antal anställda',

		// login form
		'login_title'       => 'Logga in här',
		'login_email_ph'    => 'Ange din e-postadress',
		'login_email_title' => 'Ange en giltig e-post',
		'login_password_ph' => 'Ange ditt lösenord',
		'login_submit'      => 'Logga in',

		// signup form
		'signup_title'        => 'Skapa ett gratis konto',
		'signup_subtitle'     => 'Börja kontrollera ditt lager på några minuter',

		'signup_name_label'   => 'Förnamn',
		'signup_name_ph'      => 'Ange ditt namn',
		'signup_name_title'   => 'Ange ett giltigt namn',

		'signup_surname_label'=> 'Efternamn',
		'signup_surname_ph'   => 'Ange ditt efternamn',
		'signup_surname_title'=> 'Ange ett giltigt efternamn',

		'signup_email_label'  => 'E-post',
		'signup_email_ph'     => 'Ange din e-postadress',
		'signup_email_title'  => 'Ange en giltig e-post',

		'signup_password_label' => 'Lösenord',
		'signup_password_ph'    => 'Skapa ett säkert lösenord',

		'signup_repeat_label' => 'Upprepa lösenord',
		'signup_repeat_ph'    => 'Upprepa ditt lösenord',

		'signup_submit'       => 'Skapa konto',
		'signup_have_account' => 'Har du redan ett konto?',

		// Pricing features
		'pricing_contact'      => 'Kontakta oss för ett skräddarsytt paket',
		'pricing_per_month'    => 'per månad totalt',
		'pricing_includes'     => 'Ingår:',
		'ai_sales_write_manual_reply'=>'Skriv manuellt svar','ai_sales_use_template'=>'Använd svarsmall','ai_sales_generate_ai'=>'Generera med AI','ai_sales_reply_subject'=>'Ämne','ai_sales_reply_body'=>'Meddelande','ai_sales_reply_method'=>'Genereringsmetod','ai_sales_method_manual'=>'Manuell','ai_sales_method_template'=>'Mall','ai_sales_method_ai'=>'AI','ai_sales_reply_language'=>'Svarspråk','ai_sales_create_draft'=>'Skapa utkast','ai_sales_approve'=>'Godkänn','ai_sales_edit'=>'Redigera','ai_sales_regenerate'=>'Generera igen','ai_sales_discard'=>'Kassera','ai_sales_save'=>'Spara','ai_sales_send'=>'Skicka','ai_sales_stale_warning'=>'Varning: ett nyare inkommande meddelande finns. Utkastet är föråldrat och kan inte godkännas eller skickas.','ai_sales_legacy_no_source'=>'Regenerering är inte tillgänglig för detta äldre utkast eftersom det saknar källmeddelande.','ai_sales_discard_confirm'=>'Kassera utkastet? Historiken behålls.','ai_sales_regenerate_confirm'=>'Generera utkastet igen? Innehållet ersätts och godkännandet ogiltigförklaras.','ai_sales_confirm_title'=>'Bekräfta åtgärd','ai_sales_evidence_required'=>'Bevis krävs.','ai_sales_message_id'=>'Message-ID','ai_sales_send_attempted_at'=>'Sändningsförsök','ai_sales_error'=>'Fel','ai_sales_previous_error'=>'Tidigare fel','ai_sales_resolve'=>'Lös osäker sändning','ai_sales_loading'=>'Bearbetar…','ai_sales_action_failed'=>'Åtgärden misslyckades.','ai_sales_edit_conflict'=>'Redigeringskonflikt: utkastet ändrades sedan du öppnade det.','ai_sales_retry_invalid_discarded'=>'Försök igen otillgängligt: utkastet för detta meddelande kasserades.','ai_sales_approved'=>'Meddelande godkänt','ai_sales_failed' => 'MISSLYCKAD', 'ai_sales_attempts' => 'Försök', 'ai_sales_message' => 'Meddelande', 'ai_sales_retry' => 'Försök igen', 'ai_sales_retry_confirm' => 'Försök igen med det misslyckade AI-jobbet?', 'ai_sales_connection_error' => 'Anslutningsfel.', 'ai_sales_invalid_response' => 'Ogiltigt serversvar.', 'ai_sales_uncertain' => 'Osäker sändning', 'ai_sales_confirm_sent' => 'Bekräfta skickat', 'ai_sales_confirm_not_sent' => 'Bekräfta inte skickat', 'ai_sales_cancel' => 'Avbryt', 'ai_sales_evidence' => 'Bevis (obligatoriskt)', 'ai_sales_operational' => 'Operativ status', 'ai_sales_job_pending' => 'Generering väntar', 'ai_sales_job_processing' => 'Genererar utkast', 'ai_sales_job_completed' => 'Utkast genererat', 'ai_sales_next_retry' => 'Nästa automatiska försök', 'ai_sales_started_at' => 'Startad', 'ai_sales_sending' => 'Skickar', 'ai_sales_post_send_pending' => 'Skickat, slutförs', 'ai_sales_generating_title'=>'Genererar nytt utkast...', 'ai_sales_generating_text'=>'AI arbetar med ditt meddelande','ai_sales_identity_fields'=>'Identitetsfält','ai_sales_field_verified_name'=>'Verifierat namn','ai_sales_field_country'=>'Land','ai_sales_field_country_code'=>'Landskod','ai_sales_field_city'=>'Stad','ai_sales_field_industry'=>'Bransch','ai_sales_field_business_activity'=>'Verksamhet','ai_sales_field_language'=>'Språk','ai_sales_field_description'=>'Beskrivning','ai_sales_state_verified'=>'Verifierad','ai_sales_state_inferred'=>'Slutledd','ai_sales_state_unknown'=>'Okänd','ai_sales_strength_manual'=>'Manuell','ai_sales_strength_official'=>'Officiell källa','ai_sales_strength_external'=>'Extern källa','ai_sales_strength_inferred'=>'Slutledd','ai_sales_strength_unknown'=>'Okänd','ai_sales_correct_identity'=>'Korrigera identitet manuellt','ai_sales_correct_identity_hint'=>'Korrigerade fält blir manuellt verifierade och undersökningen skriver inte över dem. Lämna ett fält oförändrat för att behålla det.','ai_sales_save_correction'=>'Spara korrigering','ai_sales_saving'=>'Sparar...','ai_sales_correction_failed'=>'Det gick inte att spara korrigeringen.','ai_sales_previous_evidence'=>'Tidigare verifierad evidens','ai_sales_latest_attempt'=>'Senaste undersökningsförsök','ai_sales_latest_unknowns'=>'Fortfarande obekräftat efter senaste försöket','ai_sales_attempted_at'=>'Försök','ai_sales_manually_verified'=>'Manuellt verifierad','ai_sales_no_identity_changes'=>'Inga identitetsändringar att spara.','ai_sales_rerun_research'=>'Undersök igen','ai_sales_retry_research'=>'Försök undersöka igen','ai_sales_start_research'=>'Starta undersökning','ai_sales_researching'=>'Undersöker...','ai_sales_research_failed'=>'Företagsundersökningen kunde inte slutföras.','ai_sales_research_queued'=>'Undersökning i kö...','ai_sales_research_retrying'=>'Undersökningen försöks igen automatiskt...','ai_sales_research_diagnostics'=>'Undersökningsdiagnostik','ai_sales_research_job_failed'=>'Företagsundersökningen kunde inte slutföras. Försök igen.','ai_sales_research_queue_failed'=>'Det gick inte att köa företagsundersökningen. Skicka igen för att säkert återuppta samma begäran.','ai_sales_research_connection_retry'=>'Anslutningen avbröts. Försöker igen med undersökningsstatus...','ai_sales_research_session_expired'=>'Din session har gått ut. Logga in igen för att fortsätta kontrollera undersökningen.','ai_sales_company_information'=>'Företagsinformation','ai_sales_contacts'=>'Kontakter','ai_sales_sales_opportunity'=>'Säljmöjlighet','ai_sales_find_prospects'=>'Hitta prospekt','ai_sales_search_company'=>'Sök företag','ai_sales_company_research'=>'Företagsundersökning','ai_sales_company_qualification'=>'Företagskvalificering','ai_sales_status_completed'=>'KLAR','ai_sales_status_researching'=>'UNDERSÖKER','ai_sales_status_failed'=>'MISSLYCKAD','ai_sales_status_insufficient_evidence'=>'OTILLRÄCKLIG EVIDENS','ai_sales_status_pending'=>'VÄNTAR','ai_sales_status_qualifying'=>'KVALIFICERAR','ai_sales_status_waiting'=>'VÄNTAR','ai_sales_open_website'=>'Öppna webbplats','ai_sales_open_source'=>'Öppna källa','ai_sales_research_summary'=>'Sammanfattning','ai_sales_inventory_context'=>'Lagerkontext','ai_sales_research_findings'=>'Resultat','ai_sales_sources_evidence'=>'Källor & evidens','ai_sales_corroborated'=>'bekräftad','ai_sales_read_more'=>'Läs mer','ai_sales_read_less'=>'Läs mindre','ai_sales_researched_at'=>'Undersökt','ai_sales_waiting_research'=>'Väntar på företagsundersökningen.','ai_sales_insufficient_evidence_message'=>'Det hittades inte tillräcklig verifierad evidens för att bekräfta företagets identitet. Kvalificeringen kördes inte och tidigare undersökning behölls oförändrad.','ai_sales_research_only_hint'=>'Endast undersökning — kvalificering, kontakter och outreach körs inte automatiskt.','ai_sales_previous_qualification'=>'Tidigare kvalificering','ai_sales_qualification_stale_badge'=>'FÖRÅLDRAD','ai_sales_qualification_stale'=>'Historisk poäng — föråldrad, inte aktuell.','ai_sales_qualification_not_rerun'=>'Kvalificeringen kördes inte igen eftersom den senaste undersökningen hittade otillräcklig verifierad evidens.','ai_sales_qualification_waiting_insufficient'=>'Undersökningen hittade otillräcklig verifierad evidens, så kvalificeringen kördes inte.','ai_sales_qualification_waiting_research'=>'Företagsundersökningen måste slutföras först.','ai_sales_qualification_waiting'=>'Väntar på automatisk kvalificering.','ai_sales_qualification_failed'=>'Företagskvalificeringen kunde inte slutföras.','ai_sales_retry_qualification'=>'Försök kvalificera igen','ai_sales_qualifying_company'=>'Kvalificerar företaget...','ai_sales_qualifying_text'=>'AI utvärderar företaget som en möjlig AllStockControl-prospekt.','ai_sales_qualification_score'=>'Poäng','ai_sales_qualification_level'=>'Kvalificering','ai_sales_qualification_reason'=>'Motivering','ai_sales_qualified_at'=>'Kvalificerad','ai_sales_evidence_confidence'=>'Evidenssäkerhet','ai_sales_contact_readiness'=>'Kontaktberedskap','ai_sales_qualification_breakdown'=>'Poängfördelning','ai_sales_qualification_evidence'=>'Evidens','ai_sales_qualification_points_of'=>'{points} av {max} poäng','ai_sales_qualification_model_version'=>'Modellversion','ai_sales_qualify_company'=>'Kvalificera','ai_sales_requalify_company'=>'Kvalificera igen','ai_sales_status_insufficient'=>'OTILLRÄCKLIG','ai_sales_qualification_insufficient_message'=>'Det finns ännu inte tillräckligt med verifierad evidens för att poängsätta företaget på ett tillförlitligt sätt. Det betyder inte att det är en dålig matchning.','ai_sales_qualification_dimension_business_fit'=>'Affärsmatchning','ai_sales_qualification_dimension_evidence_confidence'=>'Evidenssäkerhet','ai_sales_qualification_dimension_contact_readiness'=>'Kontaktberedskap','ai_sales_qualification_dimension_fit'=>'Affärsmatchning','ai_sales_qualification_dimension_confidence'=>'Evidenssäkerhet','ai_sales_qualification_dimension_readiness'=>'Kontaktberedskap','ai_sales_qualification_dimension_general'=>'Allmänt','ai_sales_qualification_criterion_own_inventory'=>'Eget lager','ai_sales_qualification_criterion_sku_complexity'=>'SKU-komplexitet','ai_sales_qualification_criterion_warehouse_distribution'=>'Lager & distribution','ai_sales_qualification_criterion_icp_compatibility'=>'ICP-kompatibilitet','ai_sales_qualification_criterion_operational_needs'=>'Operativa behov','ai_sales_qualification_criterion_multi_location'=>'Flera platser','ai_sales_qualification_criterion_fit_cap'=>'Matchningstak','ai_sales_qualification_criterion_identity_fields_verified'=>'Verifierade identitetsfält','ai_sales_qualification_criterion_official_sources'=>'Officiella källor','ai_sales_qualification_criterion_field_evidence_coverage'=>'Evidens per fält','ai_sales_qualification_criterion_research_freshness'=>'Undersökningens aktualitet','ai_sales_qualification_criterion_corroboration'=>'Styrkande','ai_sales_qualification_criterion_conflict_penalty'=>'Konfliktavdrag','ai_sales_qualification_criterion_missing_activity_penalty'=>'Avdrag för saknad aktivitet','ai_sales_qualification_criterion_clamp_adjustment'=>'Poängjustering','ai_sales_qualification_verification_none'=>'Ingen evidens','ai_sales_qualification_verification_verified'=>'Verifierad','ai_sales_qualification_verification_unverified'=>'Overifierad','ai_sales_qualification_verification_not_verified'=>'Inte verifierad','ai_sales_qualification_verification_partially_verified'=>'Delvis verifierad','ai_sales_qualification_verification_inferred'=>'Härledd','ai_sales_qualification_verification_unknown'=>'Okänd','ai_sales_qualification_verification_official'=>'Officiell källa','ai_sales_qualification_verification_official_published'=>'Officiellt publicerad','ai_sales_qualification_verification_external'=>'Extern källa','ai_sales_qualification_verification_externally_corroborated'=>'Externt styrkt','ai_sales_qualification_verification_manual'=>'Manuell','ai_sales_qualification_verification_rejected'=>'Avvisad','ai_sales_qualification_verification_corroborated'=>'Styrkt','ai_sales_qualification_stale_failed'=>'Kvalificeringen kördes inte igen eftersom den senaste undersökningen inte slutfördes.','ai_sales_qualification_stale_newer'=>'En nyare undersökning ersatte denna kvalificering.','ai_sales_qualification_stale_contacts'=>'Kontaktinformationen har ändrats sedan denna kvalificering.','ai_sales_qualification_stale_identity'=>'Företagets identitet har ändrats sedan denna kvalificering.','ai_sales_qualification_stale_model'=>'Kvalificeringsmodellen har ändrats sedan denna poäng.','ai_sales_qualification_stale_legacy'=>'Denna historiska poäng föregår evidensbaserad kvalificering.','ai_sales_qualification_stale_inputs'=>'Kvalificeringsunderlaget har ändrats sedan denna poäng.','ai_sales_prospect_intro'=>'Sök efter företag som kan ha nytta av AllStockControl.','ai_sales_ai_prospecting'=>'AI-prospektering','ai_sales_market_label'=>'Marknad','ai_sales_country_placeholder'=>'Dominikanska republiken','ai_sales_city_placeholder'=>'Santo Domingo','ai_sales_industry_placeholder'=>'Logistik','ai_sales_results_label'=>'Resultat','ai_sales_optional_suggestion'=>'Valfritt företagsförslag','ai_sales_optional_suggestion_hint'=>'Föreslå ett företag som också bör kontrolleras separat.','ai_sales_company_name_label'=>'Företagsnamn','ai_sales_website_label'=>'Webbplats','ai_sales_search_prospects'=>'Sök prospekt','ai_sales_select_company_hint'=>'Välj ett företag för att se dess försäljningsinformation.','ai_sales_could_not_search_prospects'=>'Det gick inte att söka prospekt.','ai_sales_searching'=>'Söker...','ai_sales_discovery_connection_retry'=>'Anslutningen avbröts. Försöker igen med prospektsökningens status...','ai_sales_discovery_session_expired'=>'Din session har gått ut. Logga in igen för att återuppta prospektsökningen.','ai_sales_discovery_status_failed'=>'Det gick inte att kontrollera prospektsökningen.','ai_sales_discovery_invalid_response'=>'Ogiltigt svar från företagssökningen.','ai_sales_discovery_failed'=>'Prospektsökningen misslyckades. Försök med en ny sökning.','ai_sales_discovery_processing'=>'AI söker och analyserar företag...','ai_sales_discovery_queued'=>'Prospektsökning i kö...','ai_sales_unknown_error'=>'Okänt fel.','ai_sales_discovery_queue_connection_failed'=>'Anslutningen misslyckades när prospektsökningen köades. Skicka igen för att säkert återuppta samma begäran.','ai_sales_discovery_queue_failed'=>'Det gick inte att köa prospektsökningen.','ai_sales_discovery_queue_failed_http'=>'Det gick inte att köa prospektsökningen (HTTP {status}). Skicka igen för att säkert återuppta samma begäran.','ai_sales_country_industry_required'=>'Land och bransch krävs.','ai_sales_no_prospects_found'=>'Inga prospekt hittades','ai_sales_no_prospects_hint'=>'Försök att ändra land, stad eller bransch.','ai_sales_prospects_found'=>'Prospekt hittades','ai_sales_companies_found'=>'{count} företag hittades.','ai_sales_results_count'=>'{count} resultat','ai_sales_unknown_company'=>'Okänt företag','ai_sales_suggested'=>'Föreslagen','ai_sales_source_label'=>'Källa','ai_sales_add_prospect'=>'Lägg till prospekt','ai_sales_adding'=>'Lägger till...','ai_sales_could_not_add_prospect'=>'Det gick inte att lägga till prospektet.','ai_sales_added'=>'Tillagd','ai_sales_already_added'=>'Redan tillagd','ai_sales_added_research_failed'=>'Tillagd · Undersökningen misslyckades','ai_sales_qualifying'=>'Kvalificerar...','ai_sales_could_not_search_contacts'=>'Det gick inte att söka företagskontakter.','ai_sales_could_not_load_contacts'=>'Det gick inte att läsa in säljkontakter.','ai_sales_invalid_contacts_response'=>'Ogiltigt svar för säljkontakter.','ai_sales_could_not_qualify_company'=>'Det gick inte att kvalificera företaget.','ai_sales_could_not_research_company'=>'Det gick inte att undersöka företaget.','ai_sales_server_http_error'=>'Servern returnerade HTTP {status} i stället för JSON.','ai_sales_research_deferred'=>'Undersökningen slutfördes, men dessa steg sköts upp för att hålla tidsbudgeten: {stages}. De markerades inte som misslyckade och kan försökas igen från sina kort.','ai_sales_processing_alt'=>'Bearbetar','ai_sales_no_description'=>'Ingen beskrivning tillgänglig.','ai_sales_loading_contacts'=>'Läser in kontakter...','ai_sales_loading_opportunity'=>'Läser in säljmöjlighet...','ai_sales_no_opportunity'=>'Ingen säljmöjlighet hittades.','ai_sales_stage_label'=>'Steg','ai_sales_next_action'=>'Nästa åtgärd','ai_sales_last_contact'=>'Senaste kontakt','ai_sales_score_reason'=>'Orsak till poäng','ai_sales_ai_summary'=>'AI-sammanfattning','ai_sales_error_loading_opportunity'=>'Fel vid inläsning av säljmöjlighet.','ai_sales_loading_conversations'=>'Läser in konversationer...','ai_sales_conversations'=>'Konversationer','ai_sales_no_conversations'=>'Inga konversationer hittades.','ai_sales_started_label'=>'Startad','ai_sales_mark_as_unread'=>'Markera som oläst','ai_sales_read_update_failed'=>'Det gick inte att uppdatera lässtatus.','ai_sales_error_loading_conversations'=>'Fel vid inläsning av konversationer.','ai_sales_loading_messages'=>'Läser in meddelanden...','ai_sales_messages'=>'Meddelanden','ai_sales_no_messages'=>'Inga meddelanden hittades.','ai_sales_contact_label'=>'KONTAKT','ai_sales_unknown_sender'=>'Okänd','ai_sales_ai_generated'=>'AI-genererat','ai_sales_message_sent'=>'Meddelande skickat','ai_sales_generate_ai_reply'=>'Generera AI-svar','ai_sales_generating'=>'Genererar...','ai_sales_could_not_generate_reply'=>'Det gick inte att generera AI-säljvaret.','ai_sales_error_generating_reply'=>'Fel vid generering av AI-säljvaret.','ai_sales_approving'=>'Godkänner...','ai_sales_could_not_approve'=>'Det gick inte att godkänna meddelandet.','ai_sales_error_approving'=>'Fel vid godkännande av säljmeddelandet.','ai_sales_sending_label'=>'Skickar...','ai_sales_could_not_send'=>'Det gick inte att skicka meddelandet.','ai_sales_error_sending'=>'Fel vid sändning av säljmeddelandet.','ai_sales_error_loading_messages'=>'Fel vid inläsning av meddelanden.','ai_sales_searching_additional_contacts'=>'Söker efter fler kontakter...','ai_sales_unknown_contact'=>'Okänd kontakt','ai_sales_primary_contact'=>'Primär kontakt','ai_sales_contact_qualification_first'=>'Företagskvalificeringen måste slutföras först.','ai_sales_contact_identity_first'=>'Företagets identitet eller officiella webbplats krävs först.','ai_sales_searching_contacts'=>'Söker kontakter...','ai_sales_searching_contacts_hint'=>'AI letar efter relevanta företagskontakter.','ai_sales_contact_search_failed'=>'Kontaktsökningen kunde inte slutföras.','ai_sales_retry_contact_search'=>'Försök kontaktsökningen igen','ai_sales_no_contacts_found_msg'=>'Inga verifierade relevanta kontakter hittades.','ai_sales_searched_label'=>'Sökt','ai_sales_contact_skipped_low'=>'Den automatiska kontaktsökningen hoppades över eftersom företaget fick kvalificeringen LÅG.','ai_sales_waiting_contact_search'=>'Väntar på automatisk kontaktsökning.','ai_sales_error_loading_contacts'=>'Fel vid inläsning av kontakter.','ai_sales_unknown_industry'=>'Okänd bransch','ai_sales_no_sales_companies'=>'Inga säljföretag hittades.','ai_sales_error_loading_companies'=>'Fel vid inläsning av säljföretag.','ai_sales_could_not_mark_read'=>'Det gick inte att markera företaget som läst.','ai_sales_market_latam'=>'LATAM','ai_sales_market_sweden'=>'SVERIGE','ai_sales_market_other'=>'ANNAT','ai_sales_market_europe'=>'EUROPA','ai_sales_language_automatic'=>'Automatiskt','ai_sales_language_english'=>'Engelska','ai_sales_language_spanish'=>'Spanska','ai_sales_language_swedish'=>'Svenska','ai_sales_language_en'=>'Engelska','ai_sales_language_es'=>'Spanska','ai_sales_language_sv'=>'Svenska','ai_sales_lead_stage_new'=>'NY','ai_sales_lead_stage_contacted'=>'KONTAKTAD','ai_sales_lead_stage_replied'=>'SVARADE','ai_sales_lead_stage_interested'=>'INTRESSERAD','ai_sales_lead_stage_negotiation'=>'FÖRHANDLING','ai_sales_lead_stage_demo'=>'DEMO','ai_sales_lead_stage_won'=>'VUNNEN','ai_sales_lead_stage_lost'=>'FÖRLORAD','ai_sales_lead_stage_closed'=>'STÄNGD','ai_sales_lead_stage_open'=>'ÖPPEN','ai_sales_lead_stage_waiting_reply'=>'VÄNTAR PÅ SVAR','ai_sales_lead_stage_qualified'=>'KVALIFICERAD','ai_sales_lead_stage_pending'=>'VÄNTAR','ai_sales_lead_source_discovery'=>'UPPTÄCKT','ai_sales_lead_source_manual'=>'MANUELL','ai_sales_lead_source_suggested'=>'FÖRESLAGEN','ai_sales_lead_source_ai_discovery'=>'AI-UPPTÄCKT','ai_sales_lead_source_web'=>'WEBB','ai_sales_lead_source_unknown'=>'OKÄND','ai_sales_source_type_discovery'=>'UPPTÄCKT','ai_sales_source_type_manual'=>'MANUELL','ai_sales_source_type_suggested'=>'FÖRESLAGEN','ai_sales_source_type_ai_discovery'=>'AI-UPPTÄCKT','ai_sales_source_type_web'=>'WEBB','ai_sales_source_type_official_website'=>'OFFICIELL WEBBPLATS','ai_sales_source_type_company_website'=>'FÖRETAGETS WEBBPLATS','ai_sales_source_type_directory'=>'KATALOG','ai_sales_source_type_registry'=>'REGISTER','ai_sales_source_type_search_result'=>'SÖKRESULTAT','ai_sales_source_type_official_search_result'=>'OFFICIELLT SÖKRESULTAT','ai_sales_source_type_external_search_result'=>'EXTERNT SÖKRESULTAT','ai_sales_source_type_external'=>'EXTERN','ai_sales_source_type_social'=>'SOCIAL','ai_sales_source_type_linkedin'=>'LinkedIn','ai_sales_source_type_unknown'=>'OKÄND','ai_sales_contact_status_waiting'=>'VÄNTAR','ai_sales_contact_status_searching'=>'SÖKER','ai_sales_contact_status_failed'=>'MISSLYCKAD','ai_sales_contact_status_not_found'=>'EJ HITTAD','ai_sales_contact_status_skipped'=>'ÖVERHOPPAD','ai_sales_contact_status_pending'=>'VÄNTAR','ai_sales_contact_status_completed'=>'KLAR','ai_sales_contact_status_found'=>'HITTAD','ai_sales_conversation_status_open'=>'ÖPPEN','ai_sales_conversation_status_closed'=>'STÄNGD','ai_sales_conversation_status_pending'=>'VÄNTAR','ai_sales_conversation_status_waiting_reply'=>'VÄNTAR PÅ SVAR','ai_sales_conversation_status_replied'=>'SVARADE','ai_sales_conversation_status_new'=>'NY','ai_sales_channel_email'=>'E-POST','ai_sales_channel_web'=>'WEBB','ai_sales_channel_phone'=>'TELEFON','ai_sales_channel_whatsapp'=>'WhatsApp','ai_sales_channel_linkedin'=>'LinkedIn','ai_sales_message_status_draft'=>'UTKAST','ai_sales_message_status_pending_approval'=>'VÄNTAR PÅ GODKÄNNANDE','ai_sales_message_status_approved'=>'GODKÄNT','ai_sales_message_status_sent'=>'SKICKAT','ai_sales_message_status_delivered'=>'LEVERERAT','ai_sales_message_status_received'=>'MOTTAGET','ai_sales_message_status_failed'=>'MISSLYCKAT','ai_sales_message_status_sending'=>'SKICKAR','ai_sales_message_status_send_uncertain'=>'OSÄKER SÄNDNING','ai_sales_message_status_processing'=>'BEARBETAR','ai_sales_message_status_pending'=>'VÄNTAR','ai_sales_direction_inbound'=>'INKOMMANDE','ai_sales_direction_outbound'=>'UTGÅENDE','ai_sales_sender_type_ai'=>'AI','ai_sales_sender_type_contact'=>'KONTAKT','ai_sales_sender_type_system'=>'SYSTEM','ai_sales_sender_type_user'=>'ANVÄNDARE','ai_sales_sender_type_unknown'=>'OKÄND','ai_sales_qualification_preliminary'=>'Preliminär kvalificering','ai_sales_qualification_preliminary_message'=>'Denna bedömning är preliminär: den tillgängliga evidensen är begränsad och poängen kan ändras efter ny undersökning.','ai_sales_qualification_points_exceed_maximum'=>'överstiger max','ai_sales_qualification_breakdown_integrity_warning'=>'Den sparade poängfördelningen innehåller inkonsekventa bidrag; kvalificera igen för att återskapa den.','ai_sales_qualification_history'=>'Kvalificeringshistorik','ai_sales_qualification_history_loading'=>'Laddar historik...','ai_sales_qualification_history_empty'=>'Ingen kvalificeringshistorik registrerad ännu.','ai_sales_qualification_history_failed'=>'Kunde inte ladda kvalificeringshistoriken.','ai_sales_qualification_history_current'=>'Aktuell','ai_sales_qualification_history_historical'=>'Historisk','ai_sales_outreach_title'=>'Första outreach','ai_sales_outreach_generate'=>'Generera första outreach','ai_sales_outreach_queued'=>'Outreach-generering i kö...','ai_sales_outreach_processing'=>'Genererar outreach-utkast...','ai_sales_outreach_completed'=>'Outreach-utkast klart för granskning.','ai_sales_outreach_failed'=>'Outreach-genereringen misslyckades.','ai_sales_outreach_ineligible'=>'Mottagaren är inte berättigad till outreach.','ai_sales_outreach_language'=>'Outreach-språk','ai_sales_outreach_evidence_refs'=>'Evidensreferenser','ai_sales_outreach_recipient'=>'Mottagare','ai_sales_outreach_channel'=>'Kanal','ai_sales_outreach_angle'=>'Kommersiell vinkel','ai_sales_outreach_product_refs'=>'Produktreferenser','ai_sales_outreach_confirm_eligibility'=>'Jag bekräftar att denna mottagare får kontaktas via e-post för denna outreach','ai_sales_outreach_subject'=>'Ämne','ai_sales_outreach_stale_reasons'=>'Berättigande / aktualitet','ai_sales_outreach_approve_exact'=>'Godkänn granskad mottagare, ämne och innehåll','ai_sales_outreach_send_exact'=>'Skicka godkänt mejl','ai_sales_outreach_regen_queued'=>'Regenerering i kö; nuvarande utkast bevaras tills den lyckas.','ai_sales_outreach_register_opt_out'=>'Registrera avregistrering / kontakta inte','ai_sales_outreach_opt_out_confirm'=>'Registrera avregistrering? Detta blockerar generering, godkännande och sändning.','ai_sales_outreach_opt_out_registered'=>'Avregistrering registrerad','ai_sales_outreach_generation_eligible'=>'Berättigad att generera ett utkast','ai_sales_outreach_generation_blocked'=>'Inte berättigad att generera ett utkast','ai_sales_outreach_draft_note'=>'Att generera ett utkast ger inte tillstånd att skicka. Kommunikationsberättigande bekräftas uttryckligen när utkastet godkänns.','ai_sales_outreach_confirmation_required'=>'Kommunikationsbekräftelse krävs','ai_sales_outreach_confirmation_confirmed'=>'Kommunikation bekräftad för denna mottagare','ai_sales_outreach_pending_approval'=>'Väntar på godkännande','ai_sales_outreach_state_approved'=>'Godkänt','ai_sales_outreach_state_stale'=>'Inaktuellt: kontexten ändrades, generera om','ai_sales_outreach_blocked_reasons'=>'Mottagaren blockerad','ai_sales_outreach_reason_do_not_contact'=>'kontakta inte','ai_sales_outreach_reason_rejected_contact'=>'avvisad kontakt','ai_sales_outreach_reason_suppressed_opt_out'=>'avregistrerad / undertryckt','ai_sales_outreach_reason_suppression_unverifiable'=>'undertryckning kunde inte verifieras','ai_sales_outreach_reason_unverified_email_channel'=>'e-postkanalen är inte verifierad','ai_sales_outreach_reason_missing_or_invalid_email'=>'e-post saknas eller är ogiltig','ai_sales_outreach_reason_contact_company_mismatch'=>'kontakten tillhör inte detta företag','ai_sales_outreach_reason_prior_outbound_exists'=>'tidigare outreach finns redan','ai_sales_outreach_reason_material_context_changed'=>'den materiella kontexten ändrades','ai_sales_outreach_reason_missing_snapshot'=>'outreach-snapshot saknas, generera om','ai_sales_outreach_reason_qualification_not_completed'=>'slutför företagskvalificeringen först','ai_sales_outreach_reason_qualification_level_insufficient'=>'kvalificeringsnivån måste vara MEDIUM eller HIGH','ai_sales_outreach_reason_contact_search_not_completed'=>'slutför kontaktsökningen först','ai_sales_outreach_reason_qualification_reason_missing'=>'kvalificeringsorsak saknas, kvalificera företaget igen','ai_sales_outreach_reason_qualification_score_invalid'=>'kvalificeringspoängen är ogiltig, kvalificera företaget igen','ai_sales_follow_up_title'=>'Kommersiell uppföljning','ai_sales_follow_up_schedule'=>'Schemalägg uppföljning','ai_sales_follow_up_cancel'=>'Avbryt uppföljning','ai_sales_follow_up_cancel_confirm'=>'Avbryta denna uppföljning? Utkastet kan då inte längre godkännas eller skickas. Historiken behålls.','ai_sales_follow_up_step'=>'Steg','ai_sales_follow_up_due'=>'Förfaller','ai_sales_follow_up_state_scheduled'=>'Schemalagd','ai_sales_follow_up_state_due'=>'Förfallen, väntar på utkast','ai_sales_follow_up_state_processing'=>'Förbereder utkast','ai_sales_follow_up_state_draft_prepared'=>'Utkast förberett för granskning','ai_sales_follow_up_state_cancelled'=>'Avbruten','ai_sales_follow_up_state_failed'=>'Misslyckades','ai_sales_follow_up_review_draft'=>'Granska utkastet nedan','ai_sales_follow_up_reason'=>'Orsak','ai_sales_follow_up_note'=>'Uppföljningen förbereder bara ett utkast för din granskning. Inget godkänns eller skickas automatiskt.','ai_sales_follow_up_reason_commercial_reply_received'=>'ett kommersiellt svar togs emot','ai_sales_follow_up_reason_inbound_pending_review'=>'ett inkommande mejl kräver operatörsgranskning','ai_sales_follow_up_reason_opt_out_hold'=>'avregistrering väntar på granskning','ai_sales_follow_up_reason_communication_hold'=>'kommunikationsspärr väntar på granskning','ai_sales_follow_up_reason_hard_bounce_hold'=>'hård studs väntar på granskning','ai_sales_follow_up_reason_soft_bounce_hold'=>'mjuk studs är olöst','ai_sales_follow_up_reason_suppressed_opt_out'=>'mottagaren är undertryckt / avregistrerad','ai_sales_follow_up_reason_do_not_contact'=>'kontakta inte','ai_sales_follow_up_reason_conversation_closed'=>'konversationen är stängd','ai_sales_follow_up_reason_identity_changed'=>'mottagarens identitet ändrades','ai_sales_follow_up_reason_lead_ineligible'=>'leadet är inte längre berättigat','ai_sales_follow_up_reason_anchor_not_sent'=>'föregående meddelande skickades inte','ai_sales_follow_up_reason_anchor_evidence_missing'=>'ingen leveransbevis för föregående meddelande','ai_sales_follow_up_reason_send_uncertain_unresolved'=>'en osäker sändning är olöst','ai_sales_follow_up_reason_active_draft_conflict'=>'ett annat utkast är aktivt','ai_sales_follow_up_reason_active_job_conflict'=>'ett annat jobb är aktivt','ai_sales_follow_up_reason_max_steps_reached'=>'maximalt antal uppföljningar nått','ai_sales_follow_up_reason_interval_not_elapsed'=>'intervallet har inte passerat ännu','ai_sales_follow_up_reason_operator_cancelled'=>'avbruten av operatören','ai_sales_follow_up_reason_recipient_ineligible'=>'mottagaren är inte berättigad','ai_sales_follow_up_reason_eligibility_unverifiable'=>'berättigandet kunde inte verifieras','ai_sales_follow_up_reason_draft_discarded'=>'utkastet kasserades','ai_sales_follow_up_reason_follow_up_job_missing'=>'det kopplade uppföljningsjobbet saknas','ai_sales_follow_up_reason_follow_up_job_inconsistent'=>'det kopplade uppföljningsjobbet är inkonsekvent','ai_sales_follow_up_reason_recipient_mismatch'=>'mottagaren matchar inte den registrerade mottagaren','ai_sales_follow_up_reason_draft_not_prepared'=>'utkastet är inte förberett','ai_sales_follow_up_reason_follow_up_reference_mismatch'=>'referensen till det tidigare mejlet matchar inte','ai_sales_follow_up_reason_already_sent'=>'redan skickat',
		'ai_sales_outreach_generation_method'=>'Generering','ai_sales_outreach_method_ai'=>'AI-genererat','ai_sales_outreach_method_fallback'=>'Deterministisk reservmall','ai_sales_outreach_model'=>'Modell','ai_sales_outreach_failure_category'=>'Felkategori','ai_sales_outreach_correlation_id'=>'Korrelations-ID','ai_sales_outreach_personalization'=>'Personalisering','ai_sales_outreach_personalized'=>'Personaliserat med företagsevidens','ai_sales_outreach_generic_grounded'=>'Grundat men generiskt','ai_sales_outreach_exploratory'=>'Utforskande (otillräcklig evidens)','ai_sales_outreach_assertions'=>'Påståenden','ai_sales_outreach_preliminary'=>'preliminärt','ai_sales_outreach_evidence_used'=>'Använd evidens','ai_sales_outreach_approval_blocked'=>'Godkännande blockerat: bekräfta först kommunikationsbehörigheten för mottagaren och godkänn sedan.','ai_sales_outreach_kind_company_fact'=>'Företagsfakta','ai_sales_outreach_kind_product_capability'=>'Produktförmåga','ai_sales_outreach_kind_opportunity'=>'Möjlighet',
		'ai_sales_inbound_review_title'=>'Granskning av inkommande e-post','ai_sales_inbound_review_empty'=>'Ingen inkommande e-post väntar på granskning.','ai_sales_inbound_review_failed'=>'Kunde inte ladda inkommande e-post.','ai_sales_inbound_class_commercial_reply'=>'Kommersiellt svar','ai_sales_inbound_class_opt_out'=>'Avregistrering','ai_sales_inbound_class_out_of_office'=>'Frånvarande','ai_sales_inbound_class_auto_reply'=>'Automatiskt svar','ai_sales_inbound_class_hard_bounce'=>'Hård studs','ai_sales_inbound_class_soft_bounce'=>'Mjuk studs','ai_sales_inbound_class_ambiguous'=>'Tvetydig','ai_sales_inbound_class_unclassified'=>'Oklassificerad','ai_sales_inbound_action_confirm_opt_out'=>'Bekräfta avregistrering (undertryck)','ai_sales_inbound_action_release_hold'=>'Släpp blockering','ai_sales_inbound_action_dismiss'=>'Avfärda','ai_sales_inbound_action_override'=>'Korrigera klassificering','ai_sales_inbound_override_reason_prompt'=>'Skäl för korrigering (obligatoriskt)','ai_sales_inbound_action_failed'=>'Åtgärden misslyckades.','ai_sales_inbound_from'=>'Från','ai_sales_inbound_affected_recipient'=>'Berörd mottagare','ai_sales_inbound_blocking_email'=>'Blockerad e-post','ai_sales_inbound_hold_status'=>'Blockering','ai_sales_inbound_blocking_events'=>'Blockerande händelser','ai_sales_inbound_evidence'=>'Bevis','ai_sales_inbound_action_confirm_suppression'=>'Bekräfta undertryckning','ai_sales_inbound_action_confirm_hard_bounce'=>'Bekräfta hård studs (undertryck)',
		// Fas 2: kontaktsökning + kvalificeringsstatus.
		'ai_sales_status_processing' => 'BEARBETAR',
		'ai_sales_contact_type_named' => 'Namngiven kontakt',
		'ai_sales_contact_department_inventory_warehouse' => 'Lager / Inventering',
		'ai_sales_contact_department_purchasing' => 'Inköp',
		'ai_sales_contact_department_logistics' => 'Logistik',
		'ai_sales_contact_department_operations' => 'Verksamhet',
		'ai_sales_contact_department_management' => 'Ledning',
		'ai_sales_contact_department_sales' => 'Försäljning',
		'ai_sales_contact_department_support' => 'Support',
		'ai_sales_contact_department_generic' => 'Allmän',
		'ai_sales_contact_department_other' => 'Övrigt',
		'ai_sales_contact_type_department' => 'Avdelning',
		'ai_sales_contact_type_generic' => 'Generell kontakt',
		'ai_sales_contact_type_phone' => 'Telefon',
		'ai_sales_contact_type_whatsapp' => 'WhatsApp',
		'ai_sales_contact_type_form' => 'Kontaktformulär',
		'ai_sales_contact_verification_official_published' => 'Officiellt publicerad',
		'ai_sales_contact_verification_externally_corroborated' => 'Externt bekräftad',
		'ai_sales_contact_verification_unverified' => 'Overifierad',
		'ai_sales_contact_verification_manual' => 'Manuell',
		'ai_sales_contact_verification_verified' => 'Verifierad','ai_sales_contact_verification_inferred' => 'Slutledd','ai_sales_contact_verification_rejected' => 'Avvisad','ai_sales_contact_type_email' => 'E-post','ai_sales_contact_type_linkedin' => 'LinkedIn',
		'ai_sales_find_contacts' => 'Hitta kontakter',
		'ai_sales_rerun_contact_discovery' => 'Kör kontaktsökningen igen',
		'ai_sales_retry_contact_discovery' => 'Försök kontaktsökningen igen',
		'ai_sales_contact_discovery_queued' => 'Kontaktsökningen köad...',
		'ai_sales_contact_discovery_retrying' => 'Kontaktsökningen försöks automatiskt igen...',
		'ai_sales_contact_discovery_completed' => 'Kontaktsökningen slutförd.',
		'ai_sales_contact_discovery_no_contacts' => 'Inga nya verifierade kontakter hittades.',
		'ai_sales_contact_discovery_failed' => 'Kontaktsökningen kunde inte slutföras.',
		'ai_sales_contact_discovery_hint' => 'Letar efter verifierade offentliga kontaktkanaler. Inget meddelande skickas.',
		'ai_sales_contact_discovery_diagnostics' => 'Diagnostik för kontaktsökning',
		'ai_sales_contact_discovery_connection_retry' => 'Anslutningen avbröts. Försöker hämta kontaktsökningens status igen...',
		'ai_sales_contact_discovery_session_expired' => 'Din session har gått ut. Logga in igen för att fortsätta kontrollera kontaktsökningen.',
		'ai_sales_contact_discovery_queue_failed' => 'Kontaktsökningen kunde inte köas. Skicka igen för att säkert återuppta samma begäran.',
		'ai_sales_contact_status_queued' => 'KÖAD',
		'ai_sales_contact_status_processing' => 'BEARBETAR',
		'ai_sales_contact_status_retrying' => 'FÖRSÖKER IGEN',
		'ai_sales_contact_status_no_contacts' => 'INGA KONTAKTER',
		'ai_sales_contacts_empty' => 'Inga kontakter ännu',
		'ai_sales_contacts_empty_hint' => 'Kör kontaktsökningen för att leta efter verifierade offentliga kontaktkanaler.',
		'ai_sales_contact_email' => 'E-post',
		'ai_sales_contact_phone' => 'Telefon',
		'ai_sales_contact_whatsapp' => 'WhatsApp',
		'ai_sales_contact_form' => 'Kontaktformulär',
		'ai_sales_open_contact_form' => 'Öppna kontaktformulär',
		'ai_sales_contact_discovered_at' => 'Upptäckt',
		'ai_sales_contact_relevance' => 'Relevans',
		'ai_sales_contact_confidence' => 'Tillförlitlighet',
		'ai_sales_contact_evidence' => 'Bevis',
		// Company Research diagnostics: localized user
		// messages; raw codes stay in expanded details.
		'ai_sales_level_high' => 'HÖG',
		'ai_sales_source_official_website' => 'officiell webbplats',
		'ai_sales_source_external' => 'extern källa',
		'ai_sales_source_social' => 'social profil',
		'ai_sales_page_homepage' => 'startsida',
		'ai_sales_page_about' => 'om oss',
		'ai_sales_page_contact' => 'kontakt',
		'ai_sales_page_catalogue' => 'katalog',
		'ai_sales_page_other' => 'sida',
		'ai_sales_level_medium' => 'MEDEL',
		'ai_sales_level_low' => 'LÅG',
		'ai_sales_diag_insufficient_evidence' => 'Det hittades inte tillräcklig verifierad evidens för att bekräfta företagets identitet.',
		'ai_sales_diag_no_official_website' => 'Ingen officiell webbplats för företaget kunde bekräftas.',
		'ai_sales_diag_official_website_unreachable' => 'Det gick inte att nå företagets officiella webbplats.',
		'ai_sales_diag_identity_not_corroborated' => 'Företagets identitet kunde inte bekräftas av oberoende källor.',
		'ai_sales_diag_conflicting_identity' => 'Källorna är oense om företagets identitet.',
		'ai_sales_diag_research_timeout' => 'Undersökningen tog för lång tid och tidsgränsen nåddes. Den försöks igen automatiskt.',
		'ai_sales_diag_provider_unavailable' => 'Undersökningsleverantören var otillgänglig. Den försöks igen automatiskt.',
		'ai_sales_diag_provider_error' => 'Undersökningsleverantören returnerade ett fel.',
		'ai_sales_diag_invalid_provider_response' => 'Undersökningsleverantören returnerade ett oläsligt svar.',
		'ai_sales_diag_company_busy' => 'En annan undersökning eller efterföljande steg körs redan för detta företag.',
		'ai_sales_diag_worker_interrupted' => 'Undersökningsprocessen avbröts innan den slutfördes. Jobbet återställdes för nytt försök.',
		'ai_sales_diag_company_not_found' => 'Företaget finns inte längre.',
		'ai_sales_diag_invalid_company' => 'Företagsuppgifterna är inte giltiga för undersökning.',
		'ai_sales_diag_total_timeout' => 'Undersökningen fick slut på tid innan tillräcklig evidens verifierades.',
		'ai_sales_diag_evidence_timeout' => 'Hämtningen av evidens fick slut på tid.',
		'ai_sales_diag_no_evidence' => 'Ingen användbar evidens hämtades för detta företag.',
		'ai_sales_diag_no_accepted_evidence' => 'Den hämtade evidensen klarade inte verifieringen för detta företag.',
		'ai_sales_diag_transient_research_failure' => 'Företagsundersökningen avbröts av ett tillfälligt problem. Den försöks igen automatiskt.',
		'ai_sales_diag_transient_research_failed' => 'Företagsundersökningen avbröts av ett tillfälligt problem och kunde inte slutföras. Försök igen.',
		'ai_sales_diag_official_retrieval_timeout' => 'Hämtningen av den officiella webbplatsen tog för lång tid.',
		'ai_sales_diag_official_retrieval_failed' => 'Företagets officiella webbplats kunde inte hämtas.',
		'ai_sales_diag_external_search_timeout' => 'Sökningen efter bekräftande källor tog för lång tid.',
		'ai_sales_diag_external_search_failed' => 'Sökningen efter bekräftande källor misslyckades.',
		'ai_sales_diag_evidence_budget_exhausted' => 'Hämtningen av evidens fick slut på tid.',
		'ai_sales_diag_total_budget_exhausted' => 'Undersökningen fick slut på tid innan tillräcklig evidens verifierades.',
		'ai_sales_diag_connection_failed' => 'En källa kunde inte nås.',
		'ai_sales_diag_dns_resolution_failed' => 'En källadress kunde inte lösas upp.',
		'ai_sales_diag_dns_timeout' => 'Upplösningen av en källadress tog för lång tid.',
		'ai_sales_diag_request_timeout' => 'Hämtningen av en källa tog för lång tid.',
		'ai_sales_diag_name_mismatch' => 'Namnet i evidensen matchar inte detta företag.',
		'ai_sales_diag_analysis_rejected' => 'Analysresultatet klarade inte verifieringen och kastades.',
		'ai_sales_diag_ai_provider_failed' => 'AI-leverantören misslyckades under analysen.',
		'ai_sales_diag_insufficient_page_text' => 'En hämtad sida innehöll för lite användbar text.',
		'ai_sales_diag_official_content_parked' => 'Den officiella webbplatsen verkar parkerad eller en platshållare och är därför inte företagsevidens.',
		'ai_sales_diag_official_content_unrelated' => 'Officiellt innehåll hämtades men kunde inte kopplas till detta företag.',
		'ai_sales_diag_official_text_too_thin' => 'Officiellt innehåll hämtades men innehöll för lite relevant text för att undersöka företaget.',
		'ai_sales_diag_official_snippet_too_thin' => 'Officiella sökutdrag innehöll för lite relevant text för att undersöka företaget.',
		'ai_sales_diag_external_uncorroborated_only' => 'Endast obekräftad extern evidens hittades; identiteten kunde inte fastställas säkert.',
		'ai_sales_diag_robots_disallowed' => 'Webbplatsens robots-regler tillåter inte läsning av de sidor som behövs.',
		'ai_sales_diag_robots_crawl_delay_exceeds_budget' => 'Webbplatsen ber sökmotorer vänta längre än undersökningens tidsbudget tillåter.',
		'ai_sales_diag_unsupported_content_type' => 'En källa returnerade en innehållstyp som inte kan läsas som evidens.',
		'ai_sales_diag_budget_exceeded' => 'Undersökningen överskred sin storleks- eller tidsbudget.',
		'ai_sales_diag_tls_failed' => 'Den säkra anslutningen till en källa misslyckades (TLS/certifikat).',
		'ai_sales_diag_invalid_http_response' => 'En källa returnerade ett ogiltigt svar.',
		'ai_sales_diag_truncated_response' => 'Ett källsvar avbröts innan det slutfördes.',
		'ai_sales_diag_response_too_large' => 'Ett källsvar var för stort för att läsas säkert.',
		'ai_sales_diag_http_status' => 'En källa svarade med HTTP-status {status}.',
		'ai_sales_diag_blocked_source' => 'En källadress blockerades av säkerhetsskäl.',
		'ai_sales_diag_redirect_problem' => 'En källa omdirigerade på ett sätt som inte kunde följas säkert.',
		'ai_sales_diag_unsupported_content' => 'En källa använder ett format eller en kodning som inte kan läsas.',
		'ai_sales_diag_invalid_address' => 'En källadress är inte giltig för undersökning.',
		'ai_sales_diag_generic' => 'En del av undersökningen kunde inte slutföras. Se de tekniska detaljerna.',
		'ai_sales_diag_technical_details' => 'Tekniska detaljer',
		'ai_sales_diag_stage_retrieved' => 'hämtade {count}',
		'ai_sales_diag_stage_rejected' => 'avvisade {count}',
		'ai_sales_diag_stage_duration' => 'varaktighet {duration}',
		'ai_sales_diag_value_yes' => 'ja',
		'ai_sales_diag_value_no' => 'nej',
		'ai_sales_stage_dns' => 'Adressuppslag (DNS)',
		'ai_sales_stage_ssrf_validation' => 'Säkerhetskontroll av adress',
		'ai_sales_stage_tls' => 'Säker anslutning (TLS)',
		'ai_sales_stage_robots' => 'Robots-regler',
		'ai_sales_stage_redirects' => 'Omdirigeringar',
		'ai_sales_stage_http' => 'Sidnedladdning (HTTP)',
		'ai_sales_stage_parsing' => 'Sidtolkning',
		'ai_sales_stage_extraction' => 'Textextraktion',
		'ai_sales_stage_evidence_validation' => 'Evidensverifiering',
		'ai_sales_stage_ai' => 'AI-analys',
		'ai_sales_stage_budget' => 'Tidsbudget',
		'ai_sales_stage_evidence' => 'Evidenshämtning',
		'ai_sales_stage_status_ok' => 'klar',
		'ai_sales_stage_status_partial' => 'delvis klar',
		'ai_sales_stage_status_timeout' => 'tidsgräns nådd',
		'ai_sales_stage_status_failed' => 'misslyckades',
		'ai_sales_stage_status_rejected' => 'avvisad',
		'ai_sales_stage_status_skipped' => 'hoppades över',
		'ai_sales_detail_retrieved_count' => 'Hämtade sidor',
		'ai_sales_detail_accepted_evidence_count' => 'Accepterad evidens',
		'ai_sales_detail_rejected_count' => 'Avvisade sidor',
		'ai_sales_detail_accepted_source_count' => 'Accepterade källor',
		'ai_sales_detail_rejected_source_count' => 'Avvisade källor',
		'ai_sales_detail_verified_claim_count' => 'Verifierade resultat',
		'ai_sales_detail_inferred_claim_count' => 'Slutledda resultat',
		'ai_sales_detail_unknown_claim_count' => 'Okända resultat',
		'ai_sales_detail_rejected_claim_count' => 'Avvisade resultat',
		'ai_sales_detail_rejected_field_count' => 'Avvisade fält',
		'ai_sales_detail_dropped_claim_count' => 'Borttagna resultat',
		'ai_sales_detail_remapped_claim_count' => 'Ommappade resultat',
		'ai_sales_detail_event_count' => 'Diagnostikhändelser',
		'ai_sales_detail_byte_count' => 'Lästa byte',
		'ai_sales_detail_elapsed_ms' => 'Total varaktighet',
		'ai_sales_detail_duration_ms' => 'Varaktighet',
		'ai_sales_detail_evidence_elapsed_ms' => 'Varaktighet för evidenshämtning',
		'ai_sales_detail_ai_elapsed_ms' => 'Varaktighet för AI-analys',
		'ai_sales_detail_evidence_budget_seconds' => 'Tidsbudget för evidens (s)',
		'ai_sales_detail_total_budget_seconds' => 'Total tidsbudget (s)',
		'ai_sales_detail_ai_budget_seconds' => 'Tidsbudget för AI (s)',
		'ai_sales_detail_ai_started' => 'AI-analys startad',
		'ai_sales_detail_ai_status' => 'Status för AI-analys','ai_sales_detail_official_pages_retrieved'=>'Officiella sidor hämtade','ai_sales_detail_official_contacts_found'=>'Officiella kontakter hittade','ai_sales_detail_official_retrieval_failures'=>'Misslyckade officiella hämtningar','ai_sales_detail_evidence_urls_total'=>'Bevis-URL:er','ai_sales_detail_evidence_urls_official'=>'Officiella bevis-URL:er','ai_sales_detail_evidence_urls_ignored'=>'Ignorerade bevis-URL:er','ai_sales_detail_external_search_results'=>'Externa sökresultat','ai_sales_detail_external_contacts_found'=>'Externa kontakter hittade','ai_sales_detail_external_skipped'=>'Extern sökning överhoppad','ai_sales_detail_ai_used'=>'AI använd','ai_sales_detail_rejected_external_fields'=>'Avvisade externa fält',
		'ai_sales_detail_failure_class' => 'Feltyp',
		'ai_sales_detail_failure_code' => 'Felorsak',
		'ai_sales_detail_gate_code' => 'Orsak vid evidensgrinden',
		'ai_sales_detail_code' => 'Orsak',
		'ai_sales_detail_execution_profile' => 'Körningsprofil',
		'ai_sales_failure_class_transient' => 'Tillfälligt — försöks igen',
		'ai_sales_failure_class_permanent' => 'Permanent',
		'ai_sales_failure_class_genuine_insufficient_evidence' => 'Verkligt otillräcklig evidens',
		'ai_sales_ai_status_not_started' => 'inte startad',
		'ai_sales_ai_status_skipped' => 'hoppades över',
		'ai_sales_ai_status_failed' => 'misslyckades',
		'ai_sales_ai_status_completed' => 'klar',
		'ai_sales_ai_status_running' => 'körs',
		'ai_sales_unknown_verified_name' => 'Det verifierade företagsnamnet kunde inte fastställas från evidensen.',
		'ai_sales_unknown_verified_country' => 'Det verifierade landet kunde inte fastställas från evidensen.',
		'ai_sales_unknown_verified_city' => 'Den verifierade staden kunde inte fastställas från evidensen.',
		'ai_sales_unknown_verified_activity' => 'Den verifierade verksamheten kunde inte fastställas från evidensen.',
		'ai_sales_unknown_claims_removed' => 'Vissa föreslagna resultat kunde inte verifieras från evidensen och togs bort.',
		'ai_sales_unknown_research_timeout' => 'Undersökningen nådde tidsgränsen innan analysen kunde slutföras.',
		'pricing_max_members'  => 'Max användare',
		'pricing_max_admins'   => 'Max administratörer',
		'pricing_max_branches' => 'Max filialer',
		'pricing_max_products' => 'Max produkter',
		'pricing_as_agreed'    => 'Enligt överenskommelse',
		'pricing_shipping'     => 'Spårning av leveranser',
		'pricing_priority'     => 'Prioriterad support',

		// footer
		'footer_rights'        => 'Alla rättigheter förbehållna.',
		'footer_contact_title' => 'Kontakta oss',
		'footer_name'          => 'Ditt namn',
		'footer_email'         => 'Din e-postadress',
		'footer_message'       => 'Ditt meddelande',
		'footer_send'          => 'Skicka',

		// Privacy & GDPR 
		'gdpr_title' 		  => 'Integritetspolicy / GDPR',
		'terms_title' 		  => 'Användarvillkor',

		// signup checks
		'signup_terms_prefix' => 'Jag accepterar',
		'signup_terms_link'   => 'användarvillkoren',
		'signup_terms_suffix' => 'för användning av AllStockControl',
		'signup_privacy_text' => 'för behandling av personuppgifter. GDPR (EU) och tillämpliga lagar gäller.',

		// footer seo links
		'footer_seo_title'        => 'Lagerhanteringslösningar',
		// 'footer_seo_inventory'   => 'Lagerhanteringssystem',
		'footer_seo_smallbiz'    => 'Lagerhantering för småföretag',
		'footer_seo_cloud'       => 'Molnbaserat lagerhanteringssystem',
		'footer_seo_multilocation'=> 'Lagerhantering för flera platser',
		'footer_seo_pricing'     => 'Priser för lagerhanteringssystem',

		// IN LOGs page
		// Header:
		'header_products' => 'Produkter',
		'header_storage' => 'Lager',
		'header_customers' => 'Kunder',
		'header_shipping' => 'Leveranser',
		'header_sales' => 'Försäljning',
		'header_payments' => 'Betalningar',
		'header_Reports' => 'Rapporter',
		'header_settings' => 'Inställningar',
		'header_system_admin' => 'Systemadministration',
		'header_logout' => 'Logga ut',

		// PROFILE PAGE
		'profile_greeting' => 'Hej, ',
		'user_fallback_name' => 'Användare',

		// info box
		'welcome_title' => 'Välkommen till',
		'welcome_desc' => 'Du har nu full tillgång till vår plattform för lagerhantering, vilket ger dig total kontroll över spårning och optimering av ditt lager. Vart tar effektiviteten ditt företag idag?',

		//small boxes
		'smallbox_my_info' => 'Min information',
		'smallbox_selected_pack' => 'Valt paket',
		'smallbox_company_data' => 'Företagsdata',
		'smallbox_spot' => 'Spot',

		'smallbox_members' => 'Medlemmar',
		'smallbox_products_limit' => 'Produktgräns',

		'smallbox_name' => 'Namn',

		//small box buttons
		'edit_my_data' => 'Uppdatera information',
		'subscription' => 'Prenumeration',
		'add_members' => 'Lägg till medlemmar',
		'manage_companies' => 'Hantera företag',
		'complete_company_profile' => 'Slutför företagsprofil',

		// content titles
		'user_list' => 'Användarlista',
		'products_list' => 'Produktlista',
		'storage_list' => 'Lagerlista',
		'customers_list' => 'Kundlista',
		'sales_list' => 'Försäljningslista',
		'payments_list' => 'Betalningslista',
		'notifications' => 'Notiser',

		// Forms
		'edit_profile_title' => 'Redigera min profil',
		'upgrade_your_plan' => 'Uppgradera ditt plan',
		'select_a_subscription_pack' => 'Välj ett prenumerationspaket',
		'add_edit_company_title' => 'Lägg till eller redigera företag eller filial',
		'add_member_title' => 'Lägg till en ny medlem i ditt företag',
		'edit_member_title' => 'Redigera medlemsinformation',
		'company_info' => 'Företagsinformation',
		'add_product_title' => 'Lägg till en ny produkt',
		'product_form_simple_intro' => 'Lägg till en ny produkt i ditt lager. Fyll i de obligatoriska fälten och klicka på "Spara" för att lägga till produkten i din lagersaldo.',
		'show_advanced_options' => 'Visa avancerade alternativ',
		'hide_advanced_options' => 'Dölj avancerade alternativ',
		'add_category_or_subcategory' => 'Lägg till en ny kategori eller underkategori',
		'product_options' => 'Produktalternativ',
		'edit_product_title' => 'Redigera produkt',
		'delete_product_title' => 'Radera produkt',
		'storage_options' => 'Lageralternativ',
		'add_or_edit_slot' => 'Lägg till eller redigera slot',
		'add_or_edit_storage' => 'Lägg till eller redigera lager',
		'slot_options' => 'Slot-alternativ',
		'add_customer_title' => 'Lägg till en ny kund',
		'customer_data' => 'Kunddata',
		'customer_reference' => 'Kundreferens',
		'customer_options' => 'Kundalternativ',
		'edit_customer_title' => 'Redigera kund',
		'delete_customer_title' => 'Radera kund',
		'create_sale_title' => 'Skapa en ny försäljning',
		'method_of_payment' => 'Betalningsmetod',
		'sale_options' => 'Försäljningsalternativ',
		'edit_sale_title' => 'Redigera försäljning',
		'delete_sale_title' => 'Radera försäljning',
		'crete_payment_title' => 'Skapa en ny betalning',
		'payment_options' => 'Betalningsalternativ',

		'estimated_cost' => 'Beräknad kostnad',
		'select_extra_service' => 'Välj extra tjänst',
		'confirm_delete_product' => 'Är du säker på att du vill radera den här produkten?',
		'confirm_delete_customer' => 'Är du säker på att du vill radera den här kunden?',
		'confirm_delete_sale' => 'Är du säker på att du vill radera den här försäljningen och all associerad data?',
		'confirm_delete_payment' => 'Är du säker på att du vill radera den här betalningen?',

		'form_drop_image' => 'Släpp bilden här eller klicka för att välja',
		'form_name' => 'Namn',
		'form_surname' => 'Efternamn',
		'form_birthday' => 'Födelsedatum',
		'form_country_code' => 'Landskod',
		'form_user_role' => 'Användarroll',
		'select_document_type' => 'Välj dokumenttyp',

		'company_name' => 'Företagsnamn',
		'organization_no' => 'Organisationsnummer',
		'company_address' => 'Företagsadress',
		'company_country_code' => 'Landskod',
		'company_phone' => 'Företagstelefon',

		'slot_name' => 'Slot namn',
		'current_capacity' => 'Nuvarande kapacitet',
		'max_capacity' => 'Max kapacitet',

		'customer_type' => 'Kundtyp',
		'document_type' => 'Dokumenttyp',
		'document_no' => 'Dokumentnummer',
		'references_1' => 'Referens 1',
		'references_1_phone' => 'Referens 1 telefon',
		'references_2' => 'Referens 2',
		'references_2_phone' => 'Referens 2 telefon',

		'person_who_pays' => 'Person som betalar',

		'product_search' => 'Sök produkter',
		'storage_or_product_no' => 'Lager-/produktnummer',
		'search_slot' => 'Sök slot',
		'search_customer' => 'Sök kund',
		'search_sale' => 'Sök försäljning',
		'search_payment' => 'Sök betalning',
		'search_messages' => 'Sök Meddelanden',
		'select_a_notification' => 'Välj en avisering',

		'enter_name_or_document' => 'Ange namn eller dokumentnummer',
		'enter_product_name' => 'Ange produktnamn',
		'mark_category' => 'Märk / Kategori',
		'model' => 'Modell',
		'sub_model' => 'Sub/Modell',
		'message' => 'Meddelande',

		// Onboarding Guide
		'get_your_inventory_ready' => 'Förbered ditt lager',

		'track_your_progress' => 'Följ din utveckling',
		'company_setup' => 'Slutför din företagsprofil',
		'create_first_product' => 'Skapa din första produkt',
		'add_first_customer' => 'Lägg till din första kund',
		'record_your_first_sale' => 'Registrera din första försäljning',

		'first_company_reward_eyebrow' => 'Företagsprofilen är klar.',
		'first_company_reward_title' => 'Ditt företag är redo!',
		'first_company_reward_description' => 'Toppen! Din företagsprofil är nu konfigurerad. Du är ett steg närmare att ha ditt lager redo.',

		'track_desc' => 'Här kan du se stegen som behövs för att konfigurera ditt lager.',
		'first_product_desc' => 'Börja med att lägga till en produkt i ditt lager. Det tar mindre än en minut.',
		'first_customer_desc' => 'Skapa din första kundprofil för att enklare hantera och följa dina försäljningar.',
		'first_sale_desc' => 'Registrera din första försäljning och se hur ditt lager uppdateras i realtid.',

		'first_client_reward_eyebrow' => 'Första kunden tillagd.',
		'first_client_reward_title' => 'Din första kund är klar!',
		'first_client_reward_description' => 'Toppen! Du har lagt till din första kund. Nu kan du använda kundprofilen när du registrerar försäljningar.',
		'view_my_customer' => 'Visa min kund',
		'create_another_customer' => 'Skapa en ny kund',

		'first_sale_reward_eyebrow' => 'Första försäljningen registrerad.',
		'first_sale_reward_title' => 'Du har gjort din första försäljning!',
		'first_sale_reward_description' => 'Toppen! Du har registrerat din första försäljning och ditt lager har uppdaterats. Den första konfigurationen är nu klar.',
		'view_my_sale' => 'Visa min försäljning',
		'go_to_dashboard' => 'Gå till översikten',

		'next' => 'Nästa',
		'back' => 'Tillbaka',
		'done' => 'Klart',

		// Onboarding Guide - Tooltips
		'welcome_to_allstockcontrol' => 'Välkommen till AllStockControl!',
		'start_your_inventory' => 'Börja ditt lageräventyr!',
		'welcome_first_product_description' => 'Låt oss börja med att skapa din första produkt. Detta hjälper dig att förstå hur du effektivt hanterar ditt lager.',
		'create_first_product_help' => 'Klicka här för att skapa din första produkt och börja hantera ditt lager.',
		'create_my_first_product' => 'Skapa min första produkt',
		'explore_dashboard_first' => 'Utforska instrumentpanelen först',

		'first_product_reward_eyebrow' => 'Första produkten skapad!',
		'first_product_reward_title' => 'Din första framgång!',
		'first_product_reward_description' => 'Bra jobbat! Du har slutfört ditt första lagerhinder. Här är en liten belöning för att fira.',
		'view_my_product' => 'Visa min produkt',
		'create_another_product' => 'Skapa en annan produkt',

		// Payment
		'non_payment_message' => 'Denna prenumeration är för närvarande inaktiv på grund av utebliven betalning!',
		'non_payment_message_reactivate' => 'Din prenumeration har inaktiverats på grund av utebliven betalning. Om du vill fortsätta använda AllStockControls lagerhanteringssystem, vänligen granska dina betalningsuppgifter och återaktivera din prenumeration.',

		'your_free_trial_has_expired' => 'Din 30-dagars gratis provperiod har gått ut!',
		'trial_expired_desc' => 'Din 30-dagars gratis provperiod har gått ut. Om du vill fortsätta använda AllStockControls lagerhanteringssystem, vänligen välj ett av våra prenumerationspaket som bäst passar dina behov.',
		'trial_expired_warning' => 'Om du inte uppgraderar ditt paket kommer all data som sparats hittills att raderas inom 14 dagar.',

		// Products
		'single_unit' => 'Enkel enhet',
		'multi_pack' => 'Multi-pack',
		'product_name' => 'Produktnamn',
		'hs_code' => 'HS-kod',
		'type' => 'Typ',
		'qty' => 'Ant.',
		'stock' => 'Lager',
		'export' => 'Exportera',
		'units' => 'Enheter',
		'weight_unit' => 'vikt / enhet',
		'total_weight' => 'Total vikt',
		'year' => 'År',
		'price' => 'Pris',
		'purpose' => 'Syfte',

		'uncategorized' => 'Okategoriserad',
		'no_model' => 'Ingen modell tilldelad',
		'no_submodel' => 'Ingen sub/modell tilldelad',

		// Buttons
		'cancel' => 'Avbryt',
		'update' => 'Uppdatera',
		'upgrade' => 'Uppgradera',
		'create_affiliate' => 'Skapa filial',
		'ok' => 'Ok',
		'confirm' => 'Bekräfta',
		'create' => 'Skapa',
		'delete_account' => 'Radera konto',
		'create_product' => 'Skapa produkt',
		'create_category' => 'Skapa kategori',
		'new_mark' => 'Ny mark',
		'new_model' => 'Ny modell',
		'new_submodel' => 'Ny sub/modell',
		'request_product' => 'Begär produkt',
		'edit_product' => 'Redigera produkt',
		'delete_product' => 'Radera produkt',
		'storage_menu' => 'Lager meny',
		'manage_slots' => 'Hantera slots',
		'manage_storage' => 'Hantera lager',
		'create_slot' => 'Skapa slot',
		'add_storage' => 'Lägg till lager',
		'select_slot' => 'Välj en slot',
		'save_changes' => 'Spara ändringar',
		'delete_slot' => 'Radera slot',
		'create_customer' => 'Skapa kund',
		'edit_customer' => 'Redigera kund',
		'delete_customer' => 'Radera kund',
		'create_sale' => 'Skapa försäljning',
		'reactivate_subscription' => 'Reaktivera prenumeration',
		'upgrade_package' => 'Uppgradera ditt paket',
		'edit_sale' => 'Redigera försäljning',
		'more_information' => 'Mer information',
		'delete_sale' => 'Radera försäljning',
		'make_payment' => 'Gör en betalning',
		'edit_payment' => 'Redigera betalning',
		'delete_payment' => 'Radera betalning',
		'send' => 'Skicka',

		// Global arrays
		'package_descriptions' => [
			'try_pack' => 'Prova vårt lagerhanteringsprogram gratis i 30 dagar. Inget kreditkort krävs.',
			'starter_pack' => 'Perfekt för frilansare och mycket små företag som börjar med lagerkontroll.',
			'basic_pack' => 'Idealisk för små butiker som behöver bättre kontroll över produkter och lagertransaktioner.',
			'business_pack' => 'Designad för växande företag som hanterar lager på flera platser.',
			'growth_pack' => 'För företag som skalar upp verksamheten med flera platser och team.',
			'scale_pack' => 'Byggt för stora operationer som kräver prestanda, kontroll och skalbarhet.',
			'enterprise_pack' => 'Skräddarsydd lagerlösning för stora organisationer. Kontakta oss för en anpassad plan.'
		],

		'document_types' => [
			'national_id_cedula' => 'National ID / Cédula',
			'passport' => 'Pass',
			'driver_license' => 'Körkort',
			'social_security_card' => 'Socialförsäkringskort',
			'tax_id' => 'Skatte-ID',
			'other' => 'Annat',
		],

		'general_status' => [
			'active' => 'Aktiv',
			'inactive' => 'Inaktiv'
		],

		'customer_types' => [
			'regular' => 'Vanlig',
			'vip' => 'VIP',
			'wholesale' => 'Grossist',
			'retail' => 'Detaljhandel',
			'online' => 'Online',
			'other' => 'Annat',
		],

		// messages
		'no_marks_found' => 'Inga märken hittades',
		'no_models_found' => 'Inga modeller hittades för detta märke',
		'no_submodels_found' => 'Inga sub/modeller hittades för denna modell',
		'no_results_yet' => 'Inga resultat än',
		'product_found' => 'Produkt hittad',
		'no_product_found' => 'Ingen produkt hittades',
		'no_slots_found' => 'Inga slots hittades.',
		'slot_info' => 'Slot information',

		// Global
		'company' => 'Företag',
		'product' => 'Produkt',
		'customer' => 'Kund',
		'order' => 'Order',
		'phone' => 'Telefon',
		'loading' => 'Laddar...',
		'branches' => 'Filialer',
		'memmbers' => 'Medlemmar',
		'description' => 'Beskrivning',
		'address' => 'Adress',
		'birthdate' => 'Födelsedatum',
		'quantity' => 'Kvantitet',
		'min_quantity' => 'Minimikvantitet',
		'currency' => 'Valuta',
		'password' => 'Lösenord',
		'status' => 'Status',
		'close' => 'Stäng',
		'continue' => 'Fortsätt',

		'initial' => 'Initial',
		'delivery_date' => 'Leveransdatum',
		'remaining' => 'Kvar',
		'interest' => 'Ränta',
		'installments_month' => 'Installment/månad',
		'payment_date' => 'Betalningsdatum',
		'due' => 'Kvar',
		'price_sum' => 'Prissumma',
		'interest_type' => 'Räntesats',
		'select_interest_rate' => 'Välj räntesatsen',
		'fixed' => 'Fast ränta',
		'reducing_balance' => 'Ränta på ett minskande saldo',
		'total_interest' => 'Total ränta',
		'percent' => 'Procent',
		'amount' => 'Belopp',
		'principal' => 'Principal',
		'installment' => 'Avgift',
		'payment_no' => 'Betalningsnummer',

		'from' => 'Från',
		'to' => 'Till',
		'date' => 'Datum',

		'handled' => 'Hanterad',
	],
];

$t = $i18n[$lang] ?? $i18n['en'];

$GLOBALS['lang'] = $lang;
$GLOBALS['t'] = $t;
$GLOBALS['i18n'] = $i18n;

// Helper para construir URLs con ?lang=…
if (!function_exists('url_with_lang')) {
	function url_with_lang(string $targetLang): string {
		$supported = ['en', 'es', 'sv'];

		$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
		$host   = $_SERVER['HTTP_HOST'] ?? 'localhost';

		$rawPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
		$rawPath = is_string($rawPath) ? $rawPath : '/';

		$parts = explode('/', trim($rawPath, '/'));

		// Quitar idioma actual si existe
		if (in_array($parts[0] ?? '', $supported, true)) {
			array_shift($parts);
		}

		// Si la ruta viene como profile.php, convertirla en profile
		if (!empty($parts)) {
			$lastIndex = count($parts) - 1;
			$parts[$lastIndex] = preg_replace('/\.php$/', '', $parts[$lastIndex]);
		}

		$rest = implode('/', $parts);

		return $scheme . '://' . $host . '/' . $targetLang . ($rest !== '' ? '/' . $rest : '');
	}
}

if (!function_exists('localized_url')) {
	function localized_url(string $page, ?string $targetLang = null): string {
		global $lang;

		$supported = ['en', 'es', 'sv'];

		$targetLang = $targetLang ?? $lang;

		if (!in_array($targetLang, $supported, true)) {
			$targetLang = 'en';
		}

		$page = trim($page, '/');
		$page = preg_replace('/\.php$/', '', $page);

		return '/' . $targetLang . '/' . $page;
	}
}

if (!function_exists('tr')) {
	function tr(string $key, string $fallback = ''): string {
		if (!isset($GLOBALS['t']) || !is_array($GLOBALS['t'])) {
			$lang = $GLOBALS['lang'] ?? 'en';
			$i18n = $GLOBALS['i18n'] ?? [];

			if (isset($i18n[$lang]) && is_array($i18n[$lang])) {
				$GLOBALS['t'] = $i18n[$lang];
			}
		}

		return $GLOBALS['t'][$key] ?? $fallback;
	}
}

if (!function_exists('tr_nested')) {
	function tr_nested(string $group, string $key, string $fallback = ''): string {
		$t = $GLOBALS['t'] ?? [];

		$value = $t[$group][$key] ?? $fallback;

		return is_string($value) ? $value : $fallback;
	}
}
?>