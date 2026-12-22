// Functional render + async tests for Phase 2 UI:
// verified Contacts (type indicator, verification badge,
// validated mailto/tel/wa.me/form links, escaping, empty
// and queued/processing/retrying/completed/no-contacts/
// failed states, user-bound idempotent enqueue + polling)
// and the Company Qualification screenshot card
// (COMPLETED/STALE/PROCESSING/FAILED/PENDING status
// colors, HIGH/MEDIUM/LOW level badges, score /100,
// reason panel, muted timestamp).
const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const elements = {};
function el(id) {
	if (!elements[id]) {
		elements[id] = {
			id,
			value: '',
			disabled: false,
			textContent: '',
			innerHTML: '',
			isConnected: true,
			style: {},
			dataset: {},
			classList: {
				toggle() {},
				add() {},
				remove() {}
			},
			setAttribute() {},
			querySelectorAll: () => [],
			querySelector: () => null,
			addEventListener() {},
			appendChild() {}
		};
	}
	return elements[id];
}

const contactButtonLabel = { textContent: 'Find contacts' };
const contactButton = el('contact-button');
contactButton.querySelector = selector =>
	String(selector).includes('data-contact-button-label')
		? contactButtonLabel
		: null;

const jsonResponse = (status, body) => ({
	ok: status >= 200 && status < 300,
	status,
	json: async () => body,
	text: async () => JSON.stringify(body)
});

let fetchImpl = async () => jsonResponse(200, {
	success: true,
	data: [],
	translations: {}
});

const storage = new Map();
const context = {
	console,
	setTimeout,
	clearTimeout,
	AbortController,
	URLSearchParams,
	URL,
	alert: () => {},
	__AI_SALES_POLL_MS: 1,
	__AI_SALES_FETCH_TIMEOUT_MS: 50,
	sessionStorage: {
		getItem: key => storage.get(key) || null,
		setItem: (key, value) => storage.set(key, value),
		removeItem: key => storage.delete(key)
	},
	crypto: {
		randomUUID: () =>
			'12345678-1234-1234-1234-123456789abc'
	},
	fetch: async (...args) => fetchImpl(...args),
	CustomEvent: class {},
	FormData: class { append() {} }
};
context.window = context;
context.addEventListener = () => {};
context.document = {
	getElementById: el,
	createElement: () => ({
		style: {},
		dataset: {},
		className: '',
		innerHTML: '',
		remove() {},
		addEventListener() {},
		querySelector: () => null,
		querySelectorAll: () => []
	}),
	head: { appendChild() {} },
	addEventListener() {},
	dispatchEvent() {},
	querySelector: selector =>
		String(selector).includes('data-find-contacts-company-id')
			? contactButton
			: null,
	querySelectorAll: () => []
};
vm.createContext(context);
vm.runInContext(
	fs.readFileSync(
		path.join(
			__dirname,
			'../../public/js/sys-admin/aiSales.js'
		),
		'utf8'
	),
	context
);

(async () => {
	await context.loadAiSales();
	const renderSection = context.__aiSalesRenderContacts;
	const renderContact = context.__aiSalesRenderSalesContact;
	const renderQualification =
		context.__aiSalesRenderCompanyQualification;
	const discovery = context.__aiSalesContactDiscovery;
	assert.strictEqual(typeof renderSection, 'function');
	assert.strictEqual(typeof renderContact, 'function');
	assert.strictEqual(typeof discovery.submit, 'function');

	const company = {
		sales_company_id: 78,
		company_name: 'Onelux',
		website: 'https://oneluxcar.com',
		research_status: 'COMPLETED',
		qualification_status: 'COMPLETED',
		qualification_score: 88,
		qualification_level: 'HIGH',
		qualification_reason: 'Strong inventory fit.',
		qualified_at: '2026-12-22 09:00:00',
		contact_search_status: 'COMPLETED',
		contact_searched_at: '2026-12-22 10:00:00',
		research_view_model: {
			fields: [],
			claims: { verified: [], inferred: [], unknown: [] },
			sources: [],
			latest_attempt: null,
			qualification: {
				score: 88,
				stale: false,
				latest_research_at: null
			},
			diagnostics: []
		}
	};

	// ---- Generic verified corporate contact ----
	const generic = renderContact({
		contact_type: 'GENERIC',
		department: 'Sales',
		email: 'ventas@onelux.example.com',
		verification_status: 'OFFICIAL_PUBLISHED',
		relevance_score: 82,
		confidence_score: 0.9,
		evidence: 'Published on the official contact page.',
		source_url: 'https://onelux.example.com/contact',
		source_type: 'official_website',
		discovered_at: '2026-12-22 10:05:00',
		is_primary: true
	});
	assert(generic.includes('data-contact-type="generic"'));
	assert(generic.includes('ai-sales-contact-type--generic'));
	assert(generic.includes('Generic contact'));
	assert(generic.includes(
		'ai-sales-contact-verification--official_published'
	));
	assert(generic.includes('Official published'));
	assert(generic.includes(
		'href="mailto:ventas@onelux.example.com"'
	));
	assert(generic.includes('Relevance'));
	assert(generic.includes('82 / 100'));
	assert(generic.includes('Confidence'));
	assert(generic.includes('90 / 100'));
	assert(generic.includes('official contact page'));
	assert(generic.includes(
		'href="https://onelux.example.com/contact"'
	));
	assert(generic.includes('rel="noopener noreferrer"'));
	assert(generic.includes('Discovered'));
	assert(generic.includes('2026-12-22 10:05:00'));
	assert(generic.includes('Primary contact'));

	// ---- Named contact, externally corroborated ----
	const named = renderContact({
		contact_type: 'NAMED',
		name: 'Ana Pérez',
		job_title: 'Operations Manager',
		department: 'Operations',
		email: 'ana@onelux.example.com',
		phone: '+1 (809) 555-0134',
		verification_status: 'EXTERNALLY_CORROBORATED',
		source_url: 'https://registry.example.com/onelux'
	});
	assert(named.includes('data-contact-type="named"'));
	assert(named.includes('Named contact'));
	assert(named.includes('Ana Pérez'));
	assert(named.includes('Operations Manager · Operations'));
	assert(named.includes(
		'ai-sales-contact-verification--externally_corroborated'
	));
	assert(named.includes('Externally corroborated'));
	assert(named.includes('href="tel:+18095550134"'));

	// ---- WhatsApp + contact form channels ----
	const whatsapp = renderContact({
		contact_type: 'WHATSAPP',
		department: 'Support',
		whatsapp: '+1 809 555 0199',
		verification_status: 'OFFICIAL_PUBLISHED'
	});
	assert(whatsapp.includes('data-contact-type="whatsapp"'));
	assert(whatsapp.includes('href="https://wa.me/18095550199"'));
	assert(whatsapp.includes('rel="noopener noreferrer"'));

	const form = renderContact({
		contact_type: 'FORM',
		contact_form_url: 'https://onelux.example.com/contacto',
		verification_status: 'MANUAL'
	});
	assert(form.includes('data-contact-type="form"'));
	assert(form.includes('Contact form'));
	assert(form.includes('Open contact form'));
	assert(form.includes(
		'href="https://onelux.example.com/contacto"'
	));
	assert(form.includes('target="_blank"'));
	assert(form.includes('rel="noopener noreferrer"'));
	assert(form.includes(
		'ai-sales-contact-verification--manual'
	));

	// ---- Unverified badge + untrusted fields escaped ----
	const unverified = renderContact({
		contact_type: 'DEPARTMENT',
		department: '<script>alert(1)</script>',
		email: 'not-an-email@@x',
		phone: 'call-me-maybe',
		contact_form_url: 'javascript:alert(1)',
		source_url: 'javascript:alert(2)',
		verification_status: 'UNVERIFIED',
		evidence: '<img src=x onerror=alert(3)>'
	});
	assert(unverified.includes('data-contact-type="department"'));
	assert(unverified.includes(
		'ai-sales-contact-verification--unverified'
	));
	assert(unverified.includes('Unverified'));
	assert(!unverified.includes('<script>alert(1)</script>'));
	assert(unverified.includes('&lt;script&gt;'));
	assert(!unverified.includes('href="mailto:'));
	assert(!unverified.includes('href="tel:'));
	assert(!unverified.includes('href="javascript:'));
	assert(!unverified.includes('<img src=x'));

	// ---- Section: list + re-run button ----
	const listHtml = renderSection(company, [
		{ contact_type: 'GENERIC', email: 'a@b.example.com' }
	]);
	assert(listHtml.includes('ai-sales-contacts-header'));
	assert(listHtml.includes('ai-sales-contact-status--completed'));
	assert(listHtml.includes('Re-run contact discovery'));
	assert(listHtml.includes('data-find-contacts-company-id="78"'));
	assert(listHtml.includes('ai-sales-contact-list'));

	// ---- Empty states ----
	const empty = renderSection(
		{ ...company, contact_search_status: 'NOT_FOUND' },
		[]
	);
	assert(empty.includes('data-contacts-empty="none"'));
	assert(empty.includes('No contacts yet'));
	assert(empty.includes(
		'No verified relevant contacts were found.'
	));
	assert(empty.includes('ai-sales-contact-status--no-contacts'));
	assert(empty.includes('Re-run contact discovery'));

	const notRun = renderSection(
		{ ...company, contact_search_status: 'PENDING' },
		[]
	);
	assert(notRun.includes('Find contacts'));
	assert(notRun.includes('No contacts yet'));

	// Manual discovery precedes qualification: an
	// unqualified / STALE / LOW prospect with identity
	// still gets the Find contacts action.
	for (const variant of [
		{ qualification_status: 'PENDING' },
		{
			qualification_status: 'COMPLETED',
			qualification_level: 'LOW',
			contact_search_status: 'SKIPPED'
		}
	]) {
		const eligible = renderSection(
			{
				...company,
				...variant,
				contact_search_status:
					variant.contact_search_status
					|| 'PENDING'
			},
			[]
		);
		assert(eligible.includes(
			'data-find-contacts-company-id="78"'
		));
		assert(!eligible.includes(
			'Company qualification must be completed first.'
		));
	}

	const waiting = renderSection(
		{
			sales_company_id: 79,
			company_name: 'Acme',
			qualification_status: 'PENDING',
			contact_search_status: 'PENDING'
		},
		[]
	);
	assert(waiting.includes('data-contacts-empty="waiting"'));
	assert(waiting.includes(
		'Company identity or official website '
		+ 'information is required first.'
	));
	assert(!waiting.includes('data-find-contacts-company-id'));

	// ---- Async job states in the section ----
	const processing = renderSection(company, [], {
		job: { job_id: 9, status: 'PROCESSING', attempts: 1 }
	});
	assert(processing.includes('data-contact-progress="processing"'));
	assert(processing.includes('Searching for contacts...'));
	assert(processing.includes('disabled'));
	assert(processing.includes(
		'ai-sales-contact-status--processing'
	));

	const queued = renderSection(company, [], {
		job: { job_id: 9, status: 'PENDING', attempts: 0 }
	});
	assert(queued.includes('data-contact-progress="queued"'));
	assert(queued.includes('Contact discovery queued...'));

	const retrying = renderSection(company, [], {
		job: { job_id: 9, status: 'PENDING', attempts: 2 }
	});
	assert(retrying.includes('data-contact-progress="retrying"'));
	assert(retrying.includes('retried automatically'));

	const noContacts = renderSection(company, [], {
		job: {
			job_id: 9,
			status: 'COMPLETED',
			outcome: 'NO_CONTACTS'
		}
	});
	assert(noContacts.includes('No contacts yet'));
	assert(noContacts.includes(
		'ai-sales-contact-status--no-contacts'
	));
	assert(!noContacts.includes('data-contact-progress'));

	const failed = renderSection(company, [], {
		job: {
			job_id: 9,
			status: 'FAILED',
			error: 'Worker <b>down</b>'
		}
	});
	assert(failed.includes('ai-sales-contact-status--failed'));
	assert(failed.includes('Retry contact discovery'));
	assert(!failed.includes('Worker <b>down</b>'));
	assert(failed.includes('Worker &lt;b&gt;down&lt;/b&gt;'));

	// ---- Qualification card states + levels ----
	for (const [level, score] of [
		['HIGH', 88],
		['MEDIUM', 55],
		['LOW', 20]
	]) {
		const html = renderQualification({
			...company,
			qualification_level: level,
			qualification_score: score
		});
		assert(html.includes('data-qualification-status="completed"'));
		assert(html.includes(
			'ai-sales-qualification-status--completed'
		));
		assert(html.includes('COMPLETED'));
		assert(html.includes(
			`ai-sales-qualification-level-badge--${level.toLowerCase()}`
		));
		assert(html.includes(level));
		assert(html.includes(`<strong>${score}<small> / 100</small></strong>`));
		assert(html.includes('ai-sales-qualification-summary'));
		assert(html.includes('ai-sales-qualification-reason'));
		assert(html.includes('Strong inventory fit.'));
		assert(html.includes('ai-sales-qualification-date'));
		assert(html.includes('2026-12-22 09:00:00'));
		assert(!html.includes('bubble-success'));
	}

	const stale = renderQualification({
		...company,
		research_status: 'INSUFFICIENT_EVIDENCE',
		research_view_model: {
			...company.research_view_model,
			qualification: {
				score: 88,
				stale: true,
				latest_research_at: '2026-12-22 11:00:00'
			}
		}
	});
	assert(stale.includes('data-qualification-status="stale"'));
	assert(stale.includes('ai-sales-qualification-status--stale'));
	assert(stale.includes('STALE'));
	assert(stale.includes('Previous qualification'));
	assert(stale.includes('stale, not current'));
	assert(stale.includes(
		'ai-sales-qualification-level-badge--high'
	));
	assert(!stale.includes('bubble-success'));
	assert(!stale.includes('WAITING'));

	for (const status of ['QUALIFYING', 'PROCESSING']) {
		const html = renderQualification({
			...company,
			qualification_status: status
		});
		assert(html.includes(
			'data-qualification-status="processing"'
		));
		assert(html.includes(
			'ai-sales-qualification-status--processing'
		));
		assert(html.includes('data-qualification-progress="processing"'));
	}

	const qualFailed = renderQualification({
		...company,
		qualification_status: 'FAILED',
		qualification_score: null,
		qualification_level: null
	});
	assert(qualFailed.includes('data-qualification-status="failed"'));
	assert(qualFailed.includes(
		'ai-sales-qualification-status--failed'
	));
	assert(qualFailed.includes('FAILED'));
	assert(qualFailed.includes('data-qualify-company-id="78"'));

	const qualPending = renderQualification({
		...company,
		qualification_status: 'PENDING',
		qualification_score: null,
		qualification_level: null
	});
	assert(qualPending.includes('data-qualification-status="pending"'));
	assert(qualPending.includes(
		'ai-sales-qualification-status--pending'
	));
	assert(qualPending.includes('PENDING'));

	const qualWaiting = renderQualification({
		...company,
		research_status: 'PENDING',
		qualification_status: 'PENDING',
		qualification_score: null,
		qualification_level: null
	});
	assert(qualWaiting.includes('data-qualification-status="waiting"'));
	assert(qualWaiting.includes(
		'ai-sales-qualification-status--waiting'
	));
	assert(qualWaiting.includes('WAITING'));

	// ---- Async enqueue + polling (user-bound, idempotent) ----
	const calls = [];
	let pollCount = 0;
	fetchImpl = async (url, options = {}) => {
		calls.push({ url: String(url), options });
		if (String(url).includes('current_user=1')) {
			assert(String(url).includes(
				'get_sales_contact_discovery_status.php'
			));
			return jsonResponse(200, {
				success: true,
				data: { user_id: 7 }
			});
		}
		if (String(url).includes('find_sales_contacts.php')) {
			const body = JSON.parse(options.body);
			assert.strictEqual(body.sales_company_id, 78);
			assert.strictEqual(body.expected_user_id, 7);
			assert(body.idempotency_key.startsWith('contacts-'));
			return jsonResponse(202, {
				success: true,
				data: { job_id: 55, user_id: 7, status: 'PENDING' }
			});
		}
		if (String(url).includes('job_id=55')) {
			pollCount++;
			if (pollCount === 1) {
				return jsonResponse(200, {
					success: true,
					data: {
						job_id: 55,
						user_id: 7,
						status: 'PROCESSING',
						attempts: 1
					}
				});
			}
			return jsonResponse(200, {
				success: true,
				data: {
					job_id: 55,
					user_id: 7,
					status: 'FAILED',
					attempts: 1,
					error: 'Discovery worker failed.'
				}
			});
		}
		return jsonResponse(200, {
			success: true,
			data: [],
			translations: {}
		});
	};
	await discovery.submit(78);
	assert.strictEqual(pollCount, 2);
	assert(calls.some(call =>
		call.url.includes('current_user=1')));
	const saved = JSON.parse(
		storage.get('aiSalesContactDiscoveryJobs')
	)['78'];
	assert.strictEqual(saved.userId, 7);
	assert.strictEqual(saved.jobId, 55);
	assert.strictEqual(saved.failed, true);
	assert(saved.requestKey.startsWith('contacts-'));
	const panel = el('ai-sales-contact-discovery-status');
	assert(panel.innerHTML.includes('Discovery worker failed.'));
	assert.strictEqual(
		contactButtonLabel.textContent,
		'Retry contact discovery'
	);
	assert.strictEqual(contactButton.disabled, false);

	console.log('AiSalesContactDiscoveryTest: OK');
})().catch(error => {
	console.error(error);
	process.exit(1);
});
