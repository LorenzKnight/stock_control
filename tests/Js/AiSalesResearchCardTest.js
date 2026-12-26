// Functional render tests for the redesigned Company
// Research card: completed / insufficient / failed states,
// the single queued-processing-retrying progress indicator,
// de-duplicated warnings/sources/claims, verified-only
// green, collapsible diagnostics, previous-vs-latest
// separation and the historical/stale qualification score.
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

const researchButton = el('research-button');
researchButton.textContent = 'Retry research';

let fetchImpl = async () => ({
	ok: true,
	status: 200,
	json: async () => ({
		success: true,
		data: [],
		translations: {}
	}),
	text: async () => '{}'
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
		String(selector).includes('data-research-company-id')
			? researchButton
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

const occurrences = (haystack, needle) =>
	haystack.split(needle).length - 1;

const baseCompany = {
	sales_company_id: 78,
	company_name: 'Onelux',
	verified_name: 'Onelux, S.R.L.',
	website: 'https://www.onelux.example.com/about',
	country: 'Dominican Republic',
	country_code: 'DO',
	city: 'Santo Domingo',
	industry: 'Auto parts',
	business_activity: 'Wholesale auto parts distribution',
	language: 'es',
	description: 'Auto parts wholesaler.',
	manually_verified_fields: '["city"]',
	research_view_model:{fields:[{field:'verified_name',value:'Onelux, S.R.L.',state:'verified',strength:'official',source_ids:['src-1']},{field:'country',value:'Dominican Republic',state:'verified',strength:'external',source_ids:[]},{field:'city',value:'Santo Domingo',state:'verified',strength:'manual',source_ids:[]},{field:'industry',value:'Auto parts',state:'inferred',strength:'inferred',source_ids:[]},{field:'language',value:null,state:'unknown',strength:'unknown',source_ids:[]}],claims:{verified:[{field:'verified_name',text:'Onelux, S.R.L.',status:'verified',strength:'official',source_ids:['src-1'],attempt:'last_successful'}],inferred:[{field:'industry',text:'Sells to workshops',status:'inferred',strength:'inferred',source_ids:[],attempt:'last_successful'}],unknown:[{field:'general',text:'Exact branch count',status:'unknown',strength:'unknown',source_ids:[],attempt:'last_successful'}]},sources:[{id:'src-1',url:'https://onelux.example.com/about',title:'About Onelux',source_type:'official_website',page_kind:'about',corroborated:true},{id:'src-2',url:'https://registry.example.com/onelux',title:null,source_type:null,page_kind:null,corroborated:null}],latest_attempt:null,qualification:{score:null,stale:false,latest_research_at:null},diagnostics:[]},
	research_summary:
		'Onelux distributes auto parts to workshops ' +
		'across the Dominican Republic.',
	research_inventory_context:
		'Multi-branch stock makes inventory control relevant.',
	researched_at: '2026-12-21 10:00:00',
	research_sources: JSON.stringify([
		'https://onelux.example.com/about',
		'https://onelux.example.com/about',
		'https://registry.example.com/onelux'
	]),
	research_evidence: JSON.stringify({
		claims: [
			{
				field: 'verified_name',
				text: 'Onelux, S.R.L.',
				status: 'verified',
				source_urls: [
					'https://onelux.example.com/about'
				]
			},
			{
				field: 'verified_name',
				text: 'Onelux, S.R.L.',
				status: 'verified',
				source_urls: [
					'https://onelux.example.com/about'
				]
			},
			{
				field: 'industry',
				text: 'Sells to workshops',
				status: 'inferred',
				source_urls: []
			},
			{
				field: '',
				text: 'Exact branch count',
				status: 'unknown',
				source_urls: []
			}
		],
		unknowns: ['Exact branch count'],
		evidence: [
			{
				index: 0,
				url: 'https://onelux.example.com/about',
				source_type: 'official_website',
				title: 'About Onelux',
				page_kind: 'about',
				corroborated: true
			}
		],
		identity_fields: [
			{
				field: 'verified_name',
				value: 'Onelux, S.R.L.',
				state: 'verified',
				strength: 'official',
				source_urls: [
					'https://onelux.example.com/about'
				]
			},
			{
				field: 'country',
				value: 'Dominican Republic',
				state: 'verified',
				strength: 'external',
				source_urls: []
			},
			{
				field: 'industry',
				value: 'Auto parts',
				state: 'inferred',
				strength: 'inferred',
				source_urls: []
			},
			{
				field: 'language',
				value: null,
				state: 'unknown',
				strength: 'unknown',
				source_urls: []
			}
		],
		diagnostics: {
			reasons: [
				{
					code: 'slow_official_site',
					message: 'Official site was slow.'
				},
				{
					code: 'slow_official_site',
					message: 'Official site was slow.'
				}
			],
			retrieved_count: 9,
			duration_ms: 45200,
			failure_code: 'official_website_timeout',
			retryable: true,
			stages: [
				{
					stage: 'evidence',
					status: 'partial',
					retrieved_count: 9,
					rejected_count: 2,
					duration_ms: 12000,
					codes: ['timeout', 'timeout']
				}
			]
		}
	})
};

(async () => {
	await context.loadAiSales();
	const render = context.__aiSalesRenderCompanyResearch;
	const renderQualification =
		context.__aiSalesRenderCompanyQualification;
	const job = context.__aiSalesResearchJob;
	assert.strictEqual(typeof render, 'function');
	assert.strictEqual(typeof renderQualification, 'function');
	assert.strictEqual(typeof job.progressHtml, 'function');

	// ---- Completed ----
	const completed = render({
		...baseCompany,
		research_status: 'COMPLETED'
	});
	// Compact header: icon, name once as heading, website
	// domain link, status pill (blue, green is verified-only).
	assert(completed.includes('ai-sales-research-header-icon'));
	assert(completed.includes('Onelux, S.R.L.'));
	assert(completed.includes('onelux.example.com'));
	assert(completed.includes('COMPLETED'));
	assert(!completed.includes('bubble-success'));
	assert(completed.includes('Verified · Official'));
	// Readable lead + inventory context.
	assert(completed.includes('distributes auto parts'));
	assert(completed.includes('Inventory context'));
	assert(completed.includes('aria-expanded="false"'));
	// Identity grid with per-state indicators; duplicate
	// state/strength labels are suppressed.
	assert(
		completed.includes('ai-sales-research-identity-grid')
	);
	assert(completed.includes('is-verified'));
	assert(completed.includes('is-inferred'));
	assert(completed.includes('is-unknown'));
	assert(!completed.includes('Inferred · Inferred'));
	assert(!completed.includes('Unknown · Unknown'));
	assert(completed.includes('Manual'));
	// Claims and unknowns de-duplicated.
	assert.strictEqual(
		occurrences(completed, 'Exact branch count'),
		1
	);
	assert.strictEqual(
		occurrences(
			completed,
			'<span class="ai-sales-research-claim-field">'
		),
		2,
		'duplicate verified claim rendered once'
	);
	// Sources & evidence merged and de-duplicated by URL.
	assert(completed.includes('Sources &amp; evidence') ||
		completed.includes('Sources & evidence'));
	assert(completed.includes('About Onelux'));
	assert(completed.includes('corroborated'));
	assert.strictEqual(
		occurrences(
			completed,
			'href="https://registry.example.com/onelux"'
		),
		1
	);
	// Diagnostics collapsed, warnings de-duplicated,
	// counters/durations/failures inside, retryable hidden.
	assert(completed.includes('<details'));
	assert(!completed.includes('<details open'));
	assert(completed.includes('Research diagnostics'));
	assert.strictEqual(
		occurrences(completed, 'Official site was slow.'),
		1
	);
	assert(completed.includes('retrieved_count: 9'));
	assert(completed.includes('duration_ms: 45200 (45.2 s)'));
	// Unknown diagnostic code: localized generic message
	// as the reason; raw code + server sentence only in
	// the expanded technical details.
	assert(
		completed.includes(
			'Part of the research could not be completed.'
		)
	);
	assert(completed.includes('Technical details'));
	assert(
		completed.includes(
			'<span class="ai-sales-research-code">' +
				'slow_official_site</span>'
		)
	);
	assert(
		completed.includes(
			'<span class="ai-sales-research-code">' +
				'official_website_timeout</span>'
		)
	);
	assert(
		!completed.includes(
			'failure_code: official_website_timeout'
		)
	);
	assert(!completed.includes('retryable'));
	// Icons carry explicit size attributes so a stale
	// stylesheet cannot render them at SVG default size.
	assert(
		completed.includes(
			'class="ai-sales-research-icon" ' +
				'width="18" height="18"'
		)
	);
	assert(!/<svg(?![^>]*\bwidth=)/.test(completed));
	// Primary re-run (research-only) + secondary outlined
	// manual correction; accessible toggle/form wiring.
	assert(completed.includes('Re-run research'));
	assert(completed.includes('data-research-only="1"'));
	assert(
		completed.includes('ai-sales-research-btn--primary')
	);
	assert(
		completed.includes('ai-sales-research-btn--secondary')
	);
	assert(completed.includes('Correct identity manually'));
	assert(completed.includes('aria-controls='));
	assert(
		completed.includes(
			'id="ai-sales-identity-correction-form"'
		)
	);
	assert(completed.includes('for="ai-sales-identity-city"'));
	assert(!completed.includes('disabled'));

	// Escaping: untrusted name/website never break out.
	const escaped = render({
		...baseCompany,
		company_name: '<script>alert(1)</script>',
		verified_name: '',
		website: 'javascript:alert(1)',
		research_status: 'COMPLETED'
	});
	assert(!escaped.includes('<script>alert(1)</script>'));
	assert(!escaped.includes('href="javascript:'));

	// ---- Insufficient: previous vs latest separated ----
	const insufficientCompany = {
		...baseCompany,
		research_status: 'INSUFFICIENT_EVIDENCE',
		qualification_status: 'COMPLETED',
		qualification_score: 88,
		qualification_level: 'HIGH',
		qualified_at: '2026-12-20 09:00:00',
		research_view_model: {
			...baseCompany.research_view_model,
			claims: {...baseCompany.research_view_model.claims, unknown: []},
			latest_attempt: {status:'INSUFFICIENT_EVIDENCE',succeeded:false,attempted_at:'2026-12-22 07:30:00',fields:[],claims:{verified:[],inferred:[],unknown:[]},unknowns:['Exact branch count','Legal identity not reconfirmed']},
			qualification: {score:88,stale:true,latest_research_at:'2026-12-22 07:30:00'}
		},
		research_evidence: JSON.stringify({
			...JSON.parse(baseCompany.research_evidence),
			diagnostics: undefined,
			latest_attempt: {
				outcome: 'INSUFFICIENT_EVIDENCE',
				unknowns: [
					'Exact branch count',
					'Legal identity not reconfirmed',
					'Legal identity not reconfirmed'
				],
				attempted_at: '2026-12-22 07:30:00',
				diagnostics: {
					reasons: [
						{
							code: 'insufficient_evidence',
							message:
								'Not enough verified evidence was found.'
						},
						{
							code: 'insufficient_evidence',
							message:
								'Not enough verified evidence was found.'
						}
					],
					retrieved_count: 4,
					duration_ms: 30000
				}
			}
		})
	};
	const insufficient = render(insufficientCompany);
	assert(insufficient.includes('INSUFFICIENT EVIDENCE'));
	assert(insufficient.includes('bubble-warning'));
	assert(insufficient.includes('Previous verified evidence'));
	assert(insufficient.includes('Latest research attempt'));
	assert(
		insufficient.indexOf('Previous verified evidence') <
			insufficient.indexOf('Latest research attempt'),
		'previous research precedes the latest attempt'
	);
	// Shared unknown shown once (in the latest attempt).
	assert.strictEqual(
		occurrences(insufficient, 'Exact branch count'),
		1
	);
	assert.strictEqual(
		occurrences(
			insufficient,
			'Legal identity not reconfirmed'
		),
		1
	);
	assert.strictEqual(
		occurrences(
			insufficient,
			'Not enough verified evidence was found.'
		),
		1,
		'duplicate diagnostic warning de-duplicated'
	);
	assert(insufficient.includes('retrieved_count: 4'));
	assert(insufficient.includes('Retry research'));
	assert(insufficient.includes('data-research-only="1"'));

	// Previous qualification score: visible, historical and
	// stale, never current/green, even at HIGH.
	const staleQualification =
		renderQualification(insufficientCompany);
	assert(staleQualification.includes('Previous qualification'));
	assert(staleQualification.includes('88'));
	assert(staleQualification.includes('HIGH'));
	assert(staleQualification.includes('STALE'));
	assert(
		staleQualification.includes('stale, not current')
	);
	assert(!staleQualification.includes('bubble-success'));
	assert(!staleQualification.includes('WAITING'));

	// Insufficient without a previous score still waits.
	const waitingQualification = renderQualification({
		...insufficientCompany,
		qualification_score: null,
		qualification_level: null,
		research_view_model: {
			...insufficientCompany.research_view_model,
			qualification: {
				score: null, stale: false,
				stale_reason_code: null, historical: null,
				latest_attempt: null,
				latest_research_at: '2026-12-22 07:30:00'
			}
		}
	});
	assert(waitingQualification.includes('WAITING'));
	assert(
		waitingQualification.includes('qualification was not run')
	);

	// Completed qualification: HIGH is blue, not green.
	const completedQualification = renderQualification({
		...baseCompany,
		research_status: 'COMPLETED',
		qualification_status: 'COMPLETED',
		qualification_score: 88,
		qualification_level: 'HIGH',
		qualification_reason: 'Strong fit.'
	});
	assert(completedQualification.includes('88'));
	assert(!completedQualification.includes('bubble-success'));

	// ---- Failed ----
	const failed = render({
		...baseCompany,
		research_status: 'FAILED'
	});
	assert(failed.includes('FAILED'));
	assert(failed.includes('bubble-danger'));
	assert(
		failed.includes(
			'Company research could not be completed.'
		)
	);
	assert(failed.includes('Retry research'));
	assert(failed.includes('data-research-only="1"'));
	assert(failed.includes('Correct identity manually'));

	// ---- Pending / researching ----
	const pending = render({
		...baseCompany,
		research_status: 'PENDING'
	});
	assert(pending.includes('Start research'));
	assert(!pending.includes('data-research-only'));

	const researching = render({
		...baseCompany,
		research_status: 'RESEARCHING'
	});
	assert(
		researching.includes('data-research-progress="processing"')
	);
	assert(researching.includes('Researching...'));
	assert(researching.includes('disabled'));
	assert.strictEqual(
		occurrences(researching, 'Researching...'),
		1,
		'single progress label, button does not repeat it'
	);

	// ---- Queued / processing / retrying progress ----
	for (const [state, label] of [
		['queued', 'Research queued...'],
		['processing', 'Researching...'],
		['retrying', 'Research will be retried automatically...']
	]) {
		const html = job.progressHtml(state, label);
		assert(
			html.includes(`data-research-progress="${state}"`)
		);
		assert(html.includes(label));
		assert(html.includes('role="status"'));
		assert(html.includes('aria-live="polite"'));
		assert(html.includes('Research only'));
		assert.strictEqual(occurrences(html, label), 1);
	}

	// Polling drives the single indicator through queued ->
	// retrying -> processing -> failed, and the busy button
	// keeps its action label instead of duplicating status.
	const panel = () =>
		el('ai-sales-research-job-status').innerHTML;
	const seenProgress = [];
	let statusCalls = 0;
	fetchImpl = async url => {
		const target = String(url);
		if (target.includes('get_sales_research_status.php')) {
			// Snapshot the indicator shown for the previous
			// poll response before answering the next one.
			const shown = panel().match(
				/data-research-progress="(\w+)"/
			);
			if (
				shown &&
				seenProgress[seenProgress.length - 1] !== shown[1]
			) {
				seenProgress.push(shown[1]);
			}
			statusCalls++;
			const jobStates = [
				{ status: 'PENDING', attempts: 0 },
				{ status: 'PENDING', attempts: 1 },
				{ status: 'PROCESSING', attempts: 1 },
				{
					status: 'FAILED',
					attempts: 2,
					error: 'Research failed.',
					diagnostics: { retrieved_count: 2 }
				}
			];
			const state =
				jobStates[
					Math.min(statusCalls - 1, jobStates.length - 1)
				];
			return {
				ok: true,
				status: 200,
				json: async () => ({
					success: true,
					data: { job_id: 5, user_id: 7, ...state }
				}),
				text: async () => '{}'
			};
		}
		return {
			ok: true,
			status: 200,
			json: async () => ({
				success: true,
				data: [],
				translations: {}
			}),
			text: async () => '{}'
		};
	};
	await job.poll(78, 5);
	assert.deepStrictEqual(seenProgress, [
		'queued',
		'retrying',
		'processing'
	]);
	assert(panel().includes('Research failed.'));
	assert(panel().includes('role="alert"'));
	assert(panel().includes('retrieved_count: 2'));
	assert.strictEqual(researchButton.disabled, false);
	assert.strictEqual(
		researchButton.textContent,
		'Retry research'
	);

	// ---- ES diagnostics: no mixed-language UI ----
	context.__aiSalesResearchTranslations = {
		research_diagnostics: 'Diagnóstico de la investigación',
		diag_technical_details: 'Detalles técnicos',
		diag_name_mismatch:
			'El nombre encontrado en la evidencia no ' +
			'coincide con esta empresa.',
		diag_http_status:
			'Una fuente respondió con el estado HTTP {status}.',
		diag_generic:
			'Parte de la investigación no pudo completarse. ' +
			'Consulta los detalles técnicos.',
		detail_retrieved_count: 'Páginas recuperadas',
		stage_evidence_validation: 'Verificación de evidencia',
		stage_status_rejected: 'rechazado',
		diag_stage_retrieved: 'recuperados {count}',
		diag_stage_rejected: 'rechazados {count}',
		unknown_verified_country:
			'El país verificado no pudo establecerse a ' +
			'partir de la evidencia.'
	};
	const spanish = render({
		...baseCompany,
		research_status: 'INSUFFICIENT_EVIDENCE',
		research_view_model: {
			...baseCompany.research_view_model,
			claims: {verified:[],inferred:[],unknown:[{field:'country',text:'Verified country could not be established from the evidence.',status:'unknown',strength:'unknown',source_ids:[],attempt:'last_successful'}]},
			latest_attempt: null
		},
		research_evidence: JSON.stringify({
			unknowns: [
				'Verified country could not be established ' +
					'from the evidence.'
			],
			diagnostics: {
				reasons: [
					{
						code: 'name_mismatch',
						message:
							'The name found in the evidence ' +
							'does not match this company.'
					},
					{
						code: 'http_503',
						message: 'HTTP 503 from source.'
					}
				],
				retrieved_count: 3,
				stages: [
					{
						stage: 'evidence_validation',
						status: 'rejected',
						retrieved_count: 3,
						rejected_count: 3,
						codes: ['name_mismatch']
					}
				]
			}
		})
	});
	assert(spanish.includes('Diagnóstico de la investigación'));
	assert(
		spanish.includes(
			'El nombre encontrado en la evidencia no coincide'
		)
	);
	// English server sentence for a known code is replaced,
	// not shown next to the Spanish message.
	assert(
		!spanish.includes(
			'The name found in the evidence does not match'
		)
	);
	assert(
		spanish.includes(
			'Una fuente respondió con el estado HTTP 503.'
		)
	);
	assert(spanish.includes('Detalles técnicos'));
	assert(
		spanish.includes(
			'<span class="ai-sales-research-code">' +
				'name_mismatch</span>'
		)
	);
	assert(spanish.includes('Páginas recuperadas: 3'));
	assert(
		spanish.includes(
			'Verificación de evidencia: rechazado · ' +
				'recuperados 3 · rechazados 3'
		)
	);
	assert(
		spanish.includes(
			'El país verificado no pudo establecerse'
		)
	);
	assert(
		!spanish.includes(
			'Verified country could not be established'
		)
	);
	context.__aiSalesResearchTranslations = {};

	console.log('AiSalesResearchCardTest: OK');
})().catch(error => {
	console.error(error);
	process.exit(1);
});
