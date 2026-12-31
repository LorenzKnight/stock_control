// Outreach panel contract: recipient selection, generation
// eligibility without any communication confirmation,
// channel/language, async polling hooks and escaped
// rendering. Confirmation lives only in draft approval.
// Loads the real aiSales.js.
const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');
const elements = {};
function el(id) {
	if (!elements[id]) {
		elements[id] = {
			id, value: '', disabled: false, textContent: '',
			innerHTML: '', isConnected: true, style: {},
			dataset: {},
			classList: {toggle() {}, add() {}, remove() {}},
			setAttribute() {},
			querySelectorAll: () => [],
			querySelector: () => null,
			addEventListener() {}, appendChild() {}
		};
	}
	return elements[id];
}
const storage = new Map();
const context = {
	console, setTimeout, clearTimeout, AbortController,
	URLSearchParams, URL, alert: () => {},
	sessionStorage: {
		getItem: k => storage.get(k) || null,
		setItem: (k, v) => storage.set(k, v),
		removeItem: k => storage.delete(k)
	},
	crypto: {randomUUID: () => '12345678-1234-1234-1234-123456789abc'},
	fetch: async () => ({
		ok: true, status: 200,
		json: async () => ({success: true, data: [], translations: {}}),
		text: async () => '{}'
	}),
	CustomEvent: class {},
	FormData: class { append() {} }
};
context.window = context;
context.addEventListener = () => {};
context.document = {
	getElementById: el,
	createElement: () => ({
		style: {}, dataset: {}, className: '', innerHTML: '',
		remove() {}, addEventListener() {},
		querySelector: () => null, querySelectorAll: () => []
	}),
	head: {appendChild() {}},
	addEventListener() {}, dispatchEvent() {},
	querySelector: () => null, querySelectorAll: () => []
};
vm.createContext(context);
vm.runInContext(
	fs.readFileSync(path.join(
		__dirname, '../../public/js/sys-admin/aiSales.js'
	), 'utf8'),
	context
);
const html = context.aiSalesOutreachPanelHtml(42);
assert(html.includes('ai-sales-outreach-recipient'));
assert(html.includes('ai-sales-outreach-language'));
assert(html.includes('EMAIL'));
// Generation panel carries no confirmation checkbox and
// Generate starts disabled until eligibility is known.
assert(!html.includes('ai-sales-outreach-confirm-checkbox'));
assert(html.includes('ai-sales-outreach-generation-state'));
assert(/generate-outreach-btn"[^>]*disabled/.test(html));
// Separated review states render independently.
const states = context.aiSalesOutreachReviewStatesHtml({
	generation_eligible: true, blocked_reasons: [],
	confirmation_required: true, confirmation_valid: false,
	pending_approval: true, approved: false,
	stale_reasons: []
}, 'PENDING_APPROVAL', {}, v => String(v));
assert(states.includes('Eligible to generate a draft'));
assert(states.includes('Communication confirmation required'));
assert(states.includes('Pending approval'));
assert(!states.includes('Stale'));
const blocked = context.aiSalesOutreachReviewStatesHtml({
	generation_eligible: false,
	blocked_reasons: ['suppressed_opt_out'],
	confirmation_required: false, confirmation_valid: true,
	pending_approval: false, approved: true,
	stale_reasons: ['material_context_changed']
}, 'APPROVED', {}, v => String(v));
assert(blocked.includes('suppressed_opt_out'));
assert(blocked.includes('Approved'));
assert(blocked.includes('material_context_changed'));
// Company prerequisites gate generation with their own
// reasons, separate from recipient blocked reasons.
const prerequisiteBlocked = context.aiSalesOutreachReviewStatesHtml({
	generation_eligible: false,
	generation_reasons: ['qualification_not_completed'],
	blocked_reasons: [],
	confirmation_required: true, confirmation_valid: false,
	pending_approval: true, approved: false,
	stale_reasons: []
}, 'PENDING_APPROVAL', {
	outreach_reason_qualification_not_completed:
		'complete company qualification first'
}, v => String(v));
assert(prerequisiteBlocked.includes(
	'complete company qualification first'
));
assert(prerequisiteBlocked.includes('Pending approval'));
assert.strictEqual(typeof context.__aiSalesPollOutreachJob, 'function');
const source = fs.readFileSync(path.join(
	__dirname, '../../public/js/sys-admin/aiSales.js'
), 'utf8');
// Confirmation is sent only by the approval action.
assert.strictEqual(
	(source.match(/operator_confirmed_eligibility/g) || [])
		.length,
	1
);
assert(!source.includes('Operator confirmation is required.'));
assert(source.includes('outreach_review'));
assert(source.includes('ai-sales-draft-subject-editor'));
assert(source.includes('regenerate_outreach'));
assert(source.includes('register-sales-suppression') || source.includes('register_sales_suppression.php'));
assert(source.includes('register-suppression-btn'));
// Generation diagnostics render method/model/failure/
// personalization, localized, with generic labeled.
const diag = context.aiSalesOutreachDiagnosticsHtml({
	generation: {
		method: 'template_fallback', model: 'template-fallback-v2',
		failure_category: 'provider_rate_limited',
		correlation_id: 'abc123', personalization: 'personalized',
		evidence_refs_used: ['claim:0', 'product:multi_location']
	}
}, {
	outreach_method_fallback: 'Fallback determinista',
	outreach_personalized: 'Personalizado con evidencia'
}, v => String(v));
assert(diag.includes('Fallback determinista'));
assert(diag.includes('template-fallback-v2'));
assert(diag.includes('provider_rate_limited'));
assert(diag.includes('abc123'));
assert(diag.includes('Personalizado con evidencia'));
assert(diag.includes('product:multi_location'));
// Selection recovery + inline approval error contracts.
assert(source.includes('aiSalesSelectedCompanyId'));
assert(source.includes('ai-sales-approval-error'));
assert(source.includes('outreach_approval_blocked'));
assert(source.includes('refreshAiSalesCurrentCompany'));
console.log('AiSalesOutreachTest OK');
// CI retrigger after syntax-check timeout (no behavior change).
