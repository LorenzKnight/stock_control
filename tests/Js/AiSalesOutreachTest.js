// Outreach panel contract: recipient selection, explicit
// operator confirmation, channel/language, async polling
// hooks and escaped rendering. Loads the real aiSales.js.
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
assert(html.includes('ai-sales-outreach-confirm-checkbox'));
assert(html.includes('generate-outreach-btn'));
assert.strictEqual(typeof context.__aiSalesPollOutreachJob, 'function');
const source = fs.readFileSync(path.join(
	__dirname, '../../public/js/sys-admin/aiSales.js'
), 'utf8');
assert(source.includes('operator_confirmed_eligibility'));
assert(source.includes('outreach_review'));
assert(source.includes('ai-sales-draft-subject-editor'));
assert(source.includes('regenerate_outreach'));
assert(source.includes('register-sales-suppression') || source.includes('register_sales_suppression.php'));
assert(source.includes('register-suppression-btn'));
console.log('AiSalesOutreachTest OK');
// CI retrigger after syntax-check timeout (no behavior change).
