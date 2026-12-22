// Behavioral render tests for the verified-research card:
// per-field identity state/strength, previous verified
// evidence kept next to the latest insufficient attempt,
// every claim source link, and the manual correction form.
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
			querySelectorAll: () => [],
			querySelector: () => null,
			addEventListener() {},
			appendChild() {}
		};
	}
	return elements[id];
}

const context = {
	console,
	setTimeout,
	clearTimeout,
	AbortController,
	URLSearchParams,
	URL,
	alert: () => {},
	sessionStorage: {
		getItem: () => null,
		setItem: () => {},
		removeItem: () => {}
	},
	crypto: {
		randomUUID: () =>
			'12345678-1234-1234-1234-123456789abc'
	},
	fetch: async () => ({
		ok: true,
		status: 200,
		json: async () => ({
			success: true,
			data: [],
			translations: {
				identity_fields: 'Identity fields',
				latest_attempt: 'Latest research attempt',
				latest_unknowns:
					'Still unknown after the latest attempt',
				correct_identity:
					'Correct identity manually',
				strength_manual: 'Manual',
				strength_official: 'Official source',
				strength_external: 'External source',
				state_verified: 'Verified',
				state_inferred: 'Inferred',
				state_unknown: 'Unknown',
				rerun_research: 'Re-run research',
				retry_research: 'Retry research',
				start_research: 'Start research',
				researching: 'Researching...'
			}
		}),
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
		style: {},
		dataset: {},
		remove() {},
		addEventListener() {}
	}),
	head: { appendChild() {} },
	addEventListener() {},
	dispatchEvent() {},
	querySelector: () => null,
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

	const render =
		context.__aiSalesRenderCompanyResearch;
	assert.strictEqual(typeof render, 'function');

	// Insufficient attempt after a verified research: the
	// previous evidence and identity stay visible and the
	// latest unknowns are shown separately.
	const insufficientHtml = render({
		sales_company_id: 78,
		company_name: 'ProAmerican',
		research_status: 'INSUFFICIENT_EVIDENCE',
		research_summary: 'Previous verified summary.',
		verified_name: 'ProAmerican, S.R.L.',
		country: 'Dominican Republic',
		country_code: 'DO',
		city: 'Santiago',
		identity_source: 'VERIFIED',
		manually_verified_fields: '["city"]',
		research_view_model: {
			fields: [
				{field:'verified_name',value:'ProAmerican, S.R.L.',state:'verified',strength:'official',source_ids:['src-1']},
				{field:'country',value:'Dominican Republic',state:'verified',strength:'external',source_ids:[]},
				{field:'city',value:'Santiago',state:'verified',strength:'manual',source_ids:[]},
				{field:'industry',value:null,state:'unknown',strength:'unknown',source_ids:[]}
			],
			claims:{verified:[{field:'verified_name',text:'ProAmerican, S.R.L.',status:'verified',strength:'official',source_ids:['src-1','src-2'],attempt:'last_successful'}],inferred:[],unknown:[]},
			sources:[
				{id:'src-1',url:'https://official.example.com/proamerican',title:'Official profile',source_type:'official',page_kind:'about',corroborated:true},
				{id:'src-2',url:'https://registry.example.com/proamerican',title:null,source_type:null,page_kind:null,corroborated:null}
			],
			latest_attempt:{status:'INSUFFICIENT_EVIDENCE',succeeded:false,attempted_at:'2026-12-21 12:00:00',fields:[],claims:{verified:[],inferred:[],unknown:[]},unknowns:['Legal identity not reconfirmed']},
			qualification:{score:null,stale:false,latest_research_at:null},
			diagnostics:[]
		},
		research_sources: JSON.stringify([
			'https://official.example.com/proamerican'
		]),
		research_evidence: JSON.stringify({
			claims: [
				{
					field: 'verified_name',
					text: 'ProAmerican, S.R.L.',
					status: 'verified',
					source_indexes: [0, 1],
					source_urls: [
						'https://official.example.com/proamerican',
						'https://registry.example.com/proamerican'
					]
				}
			],
			unknowns: [],
			evidence: [
				{
					index: 0,
					url: 'https://official.example.com/proamerican',
					source_type: 'official',
					title: 'Official profile',
					page_kind: 'about',
					retrieved: true,
					corroborated: true
				}
			],
			identity_fields: [
				{
					field: 'verified_name',
					value: 'ProAmerican, S.R.L.',
					state: 'verified',
					strength: 'official',
					source_indexes: [0],
					source_urls: [
						'https://official.example.com/proamerican'
					]
				},
				{
					field: 'country',
					value: 'Dominican Republic',
					state: 'verified',
					strength: 'external',
					source_indexes: [],
					source_urls: []
				},
				{
					field: 'industry',
					value: null,
					state: 'unknown',
					strength: 'unknown',
					source_indexes: [],
					source_urls: []
				}
			],
			latest_attempt: {
				outcome: 'INSUFFICIENT_EVIDENCE',
				claims: [],
				unknowns: ['Legal identity not reconfirmed'],
				evidence: [],
				sources: [
					'https://directory.example.com/proamerican'
				],
				attempted_at: '2026-12-21 12:00:00'
			}
		})
	});

	assert(insufficientHtml.includes('INSUFFICIENT EVIDENCE'));
	assert(insufficientHtml.includes('Previous verified summary.'));
	// Previous verified claim with BOTH source links.
	assert(insufficientHtml.includes('ProAmerican, S.R.L.'));
	assert(
		insufficientHtml.includes(
			'href="https://official.example.com/proamerican"'
		)
	);
	assert(
		insufficientHtml.includes(
			'href="https://registry.example.com/proamerican"'
		)
	);
	// Per-field state/strength, manual city included.
	assert(insufficientHtml.includes('Identity fields'));
	assert(insufficientHtml.includes('Santiago'));
	assert(insufficientHtml.includes('Manual'));
	assert(insufficientHtml.includes('Official source'));
	assert(insufficientHtml.includes('Unknown'));
	// Latest attempt unknowns shown separately.
	assert(insufficientHtml.includes('Latest research attempt'));
	assert(
		insufficientHtml.includes(
			'Legal identity not reconfirmed'
		)
	);
	// Evidence metadata.
	assert(insufficientHtml.includes('Official profile'));
	assert(insufficientHtml.includes('corroborated'));
	// Manual correction form with prefilled inputs.
	assert(
		insufficientHtml.includes(
			'Correct identity manually'
		)
	);
	assert(
		insufficientHtml.includes(
			'data-identity-field="verified_name"'
		)
	);
	assert(
		insufficientHtml.includes(
			'data-identity-correction-save'
		)
	);

	// Completed research renders identity fields and the
	// correction form too, without a latest attempt.
	const completedHtml = render({
		sales_company_id: 77,
		company_name: 'Rodasi',
		research_status: 'COMPLETED',
		research_summary: 'Rodasi summary.',
		verified_name: 'Rodasi, S.R.L.',
		country: 'Dominican Republic',
		city: 'Santo Domingo',
		business_activity: 'Wholesale auto parts',
		manually_verified_fields: '[]',
		research_sources: '[]',
		research_evidence: JSON.stringify({
			claims: [],
			unknowns: ['Exact branch count'],
			evidence: [],
			identity_fields: [
				{
					field: 'city',
					value: 'Santo Domingo',
					state: 'inferred',
					strength: 'inferred',
					source_indexes: [],
					source_urls: []
				}
			]
		})
	});

	assert(completedHtml.includes('Rodasi summary.'));
	assert(completedHtml.includes('Inferred'));
	assert(
		completedHtml.includes(
			'data-identity-correction-form'
		)
	);
	assert(
		!completedHtml.includes('Latest research attempt')
	);

	// Merged evidence after a second research: retained
	// historical identity source (remapped index 2) and
	// research_sources both render their links.
	const mergedHtml = render({
		sales_company_id: 79,
		company_name: 'X',
		research_status: 'COMPLETED',
		research_summary: 'Second summary.',
		verified_name: 'X, S.R.L.',
		country: 'Dominican Republic',
		city: 'Santiago',
		manually_verified_fields: '[]',
		research_view_model: {
			fields:[{field:'country',value:'Dominican Republic',state:'verified',strength:'official',source_ids:['src-2']}],
			claims:{verified:[{field:'country',text:'Country: Dominican Republic',status:'verified',strength:'official',source_ids:['src-2'],attempt:'last_successful'}],inferred:[],unknown:[]},
			sources:[
				{id:'src-1',url:'https://directory.example.com/x',title:'Directory X',source_type:'external_search_result',page_kind:'search_result',corroborated:false},
				{id:'src-2',url:'https://official.example.com/about',title:'About X',source_type:'official_website',page_kind:'about',corroborated:true}
			],
			latest_attempt:null,
			qualification:{score:null,stale:false,latest_research_at:null},
			diagnostics:[]
		},
		research_sources: JSON.stringify([
			'https://directory.example.com/x',
			'https://official.example.com/about'
		]),
		research_evidence: JSON.stringify({
			claims: [
				{
					field: 'country',
					text: 'Country: Dominican Republic',
					status: 'verified',
					source_indexes: [2],
					source_urls: [
						'https://official.example.com/about'
					]
				}
			],
			unknowns: [],
			evidence: [
				{
					index: 0,
					url: 'https://directory.example.com/x',
					source_type: 'external_search_result',
					title: 'Directory X',
					page_kind: 'search_result',
					retrieved: false,
					corroborated: false
				},
				{
					index: 2,
					historical_index: 0,
					url: 'https://official.example.com/about',
					source_type: 'official_website',
					title: 'About X',
					page_kind: 'about',
					retrieved: true,
					corroborated: true
				}
			],
			identity_fields: [
				{
					field: 'country',
					value: 'Dominican Republic',
					state: 'verified',
					strength: 'official',
					source_indexes: [2],
					source_urls: [
						'https://official.example.com/about'
					]
				}
			]
		})
	});

	assert(
		mergedHtml.includes(
			'href="https://official.example.com/about"'
		)
	);
	assert(
		mergedHtml.includes(
			'href="https://directory.example.com/x"'
		)
	);
	assert(mergedHtml.includes('About X'));
	assert(mergedHtml.includes('Dominican Republic'));

	// Re-run control: a COMPLETED existing prospect
	// can re-run research (research-only), FAILED and
	// INSUFFICIENT_EVIDENCE retry research-only,
	// PENDING starts the full workflow, and a run in
	// progress renders the control disabled.
	assert(completedHtml.includes('Re-run research'));
	assert(
		completedHtml.includes(
			'data-research-company-id="77"'
		)
	);
	assert(
		completedHtml.includes('data-research-only="1"')
	);
	assert(!completedHtml.includes('disabled'));

	assert(insufficientHtml.includes('Retry research'));
	assert(
		insufficientHtml.includes(
			'data-research-only="1"'
		)
	);

	const failedHtml = render({
		sales_company_id: 80,
		company_name: 'Onelux',
		research_status: 'FAILED',
		manually_verified_fields: '[]',
		research_sources: '[]',
		research_evidence: '{}'
	});
	assert(failedHtml.includes('Retry research'));
	assert(failedHtml.includes('data-research-only="1"'));

	const pendingHtml = render({
		sales_company_id: 81,
		company_name: 'New Prospect',
		research_status: 'PENDING',
		manually_verified_fields: '[]',
		research_sources: '[]',
		research_evidence: '{}'
	});
	assert(pendingHtml.includes('Start research'));
	assert(!pendingHtml.includes('data-research-only'));

	const researchingHtml = render({
		sales_company_id: 82,
		company_name: 'Rodasi',
		research_status: 'RESEARCHING',
		manually_verified_fields: '[]',
		research_sources: '[]',
		research_evidence: '{}'
	});
	assert(researchingHtml.includes('Researching...'));
	assert(researchingHtml.includes('disabled'));

	console.log('AiSalesResearchIdentityTest: OK');
})().catch(error => {
	console.error(error);
	process.exit(1);
});
