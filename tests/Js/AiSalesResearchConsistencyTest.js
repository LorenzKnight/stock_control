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
const occurrences = (haystack, needle) =>
	haystack.split(needle).length - 1;

(async () => {
	await context.loadAiSales();
	const render = context.__aiSalesRenderCompanyResearch;
	const renderQualification =
		context.__aiSalesRenderCompanyQualification;
	assert.strictEqual(typeof render, 'function');
	assert.strictEqual(typeof renderQualification, 'function');

	// Rodasi: verified city claim, grid entry unknown/none,
	// contradictory unknowns, source repeated per claim.
	const rodasi = render({
		sales_company_id: 77,
		company_name: 'Rodasi',
		research_status: 'COMPLETED',
		research_summary: 'Rodasi summary.',
		verified_name: 'Rodasi, S.R.L.',
		country: 'Dominican Republic',
		city: 'Santo Domingo',
		business_activity: 'Wholesale auto parts',
		identity_source: 'VERIFIED',
		manually_verified_fields: '[]',
		research_view_model:{fields:[{field:'verified_name',value:'Rodasi, S.R.L.',state:'verified',strength:'official',source_ids:['src-1']},{field:'city',value:'Santo Domingo',state:'verified',strength:'official',source_ids:['src-1']}],claims:{verified:[{field:'city',text:'Verified city: Santo Domingo',status:'verified',strength:'official',source_ids:['src-1'],attempt:'last_successful'},{field:'verified_name',text:'Rodasi, S.R.L.',status:'verified',strength:'official',source_ids:['src-1'],attempt:'last_successful'}],inferred:[],unknown:[{field:'general',text:'Employee count could not be established.',status:'unknown',strength:'unknown',source_ids:[],attempt:'last_successful'}]},sources:[{id:'src-1',url:'https://rodasi.example.com/contacto',title:'Contacto',source_type:'official_website',page_kind:'contact',corroborated:true}],latest_attempt:null,qualification:{score:null,stale:false,latest_research_at:null},diagnostics:[]},
		research_sources: JSON.stringify([
			'https://www.rodasi.example.com/contacto/',
			'https://rodasi.example.com/contacto'
		]),
		research_evidence: JSON.stringify({
			claims: [
				{
					field: 'location',
					text: 'Verified city: Santo Domingo',
					status: 'verified',
					strength: 'official',
					source_urls: [
						'https://www.rodasi.example.com/contacto/'
					]
				},
				{
					field: 'verified_name',
					text: 'Rodasi, S.R.L.',
					status: 'verified',
					strength: 'official',
					source_urls: [
						'https://rodasi.example.com/contacto'
					]
				},
				{
					field: 'city',
					text: 'Verified city could not be established from the evidence.',
					status: 'unknown',
					source_urls: []
				}
			],
			unknowns: [
				'Verified city could not be established from the evidence.',
				'Employee count could not be established.',
				'Employee count could not be established'
			],
			evidence: [
				{
					index: 0,
					url: 'https://www.rodasi.example.com/contacto/',
					source_type: 'official_website',
					title: 'Contacto',
					page_kind: 'contact',
					corroborated: true
				},
				{
					index: 1,
					url: 'https://rodasi.example.com/contacto',
					source_type: 'official_website',
					title: 'Contacto duplicate',
					page_kind: 'contact',
					corroborated: true
				}
			],
			identity_fields: [
				{
					field: 'verified_city',
					value: null,
					status: 'unknown',
					strength: 'none',
					source_urls: []
				}
			],
			diagnostics: {
				reasons: [
					{ code: 'slow_site', message: 'Official site was slow.' },
					{ code: 'timeout', message: 'Official site was slow.' }
				],
				retrieved_count: 3
			}
		})
	});
	assert(rodasi.includes('Santo Domingo'));
	assert(rodasi.includes('Verified'));
	assert(
		!rodasi.includes(
			'Verified city could not be established'
		),
		'unknown contradicting verified city is pruned'
	);
	assert.strictEqual(
		occurrences(rodasi, 'Employee count could not be established'),
		1,
		'duplicate unknowns collapse'
	);
	assert.strictEqual(
		occurrences(rodasi, 'ai-sales-research-source-chip'),
		0,
		'no repeated source chips; numbered refs instead'
	);
	assert(rodasi.includes('ai-sales-research-source-ref'));
	assert.strictEqual(
		occurrences(rodasi, 'Contacto duplicate'),
		0,
		'duplicate evidence source collapsed'
	);
	// Diagnostics collapsed, duplicate warnings once.
	assert(rodasi.includes('<details'));
	assert(!rodasi.includes('<details open'));
	assert.strictEqual(
		occurrences(rodasi, 'Official site was slow.'),
		1
	);

	// ProAmerican: previous verified country/city claims,
	// grid unknown/inferred, contradictory unknowns in both
	// previous and latest sections.
	const proAmerican = render({
		sales_company_id: 78,
		company_name: 'ProAmerican',
		research_status: 'INSUFFICIENT_EVIDENCE',
		research_summary: 'Previous verified summary.',
		verified_name: 'ProAmerican, S.R.L.',
		country: 'Dominican Republic',
		country_code: 'DO',
		city: 'Santo Domingo',
		identity_source: 'VERIFIED',
		manually_verified_fields: '[]',
		research_view_model:{fields:[{field:'country',value:'Dominican Republic',state:'verified',strength:'official',source_ids:['src-1']},{field:'city',value:'Santo Domingo',state:'verified',strength:'official',source_ids:['src-1']}],claims:{verified:[{field:'country',text:'Verified country: Dominican Republic',status:'verified',strength:'official',source_ids:['src-1'],attempt:'last_successful'},{field:'city',text:'Verified city: Santo Domingo',status:'verified',strength:'official',source_ids:['src-1'],attempt:'last_successful'}],inferred:[],unknown:[]},sources:[{id:'src-1',url:'https://proamerican.example.com/',title:null,source_type:'official_website',page_kind:'homepage',corroborated:true}],latest_attempt:{status:'INSUFFICIENT_EVIDENCE',succeeded:false,attempted_at:'2026-12-22 07:30:00',fields:[],claims:{verified:[{field:'industry',text:'Verified industry: Auto parts',status:'verified',strength:'external',source_ids:[],attempt:'latest_attempt'}],inferred:[],unknown:[]},unknowns:['Legal identity not reconfirmed']},qualification:{score:null,stale:false,latest_research_at:null},diagnostics:[]},
		research_sources: '[]',
		research_evidence: JSON.stringify({
			claims: [
				{
					field: 'country',
					text: 'Verified country: Dominican Republic',
					status: 'verified',
					strength: 'official',
					source_urls: ['https://proamerican.example.com/']
				},
				{
					field: 'headquarters_city',
					text: 'Verified city: Santo Domingo',
					status: 'verified',
					strength: 'official',
					source_urls: ['https://proamerican.example.com/']
				}
			],
			unknowns: [
				'Verified country could not be established from the evidence.',
				'Verified city could not be established from the evidence.'
			],
			evidence: [],
			identity_fields: [
				{
					field: 'verified_country',
					value: null,
					status: 'unknown',
					strength: 'none',
					source_urls: []
				},
				{
					field: 'city',
					value: 'Santo Domingo',
					state: 'inferred',
					strength: 'inferred',
					source_urls: []
				}
			],
			latest_attempt: {
				outcome: 'INSUFFICIENT_EVIDENCE',
				claims: [
					{
						field: 'industry',
						text: 'Verified industry: Auto parts',
						status: 'verified',
						strength: 'external',
						source_urls: []
					}
				],
				unknowns: [
					'Verified city could not be established from the evidence.',
					'Legal identity not reconfirmed',
					'Legal identity not reconfirmed'
				],
				evidence: [],
				sources: [],
				attempted_at: '2026-12-22 07:30:00'
			}
		})
	});
	assert(proAmerican.includes('Previous verified summary.'));
	assert(
		!proAmerican.includes('could not be established'),
		'no unknown contradicts previous verified identity'
	);
	assert.strictEqual(
		occurrences(proAmerican, 'Legal identity not reconfirmed'),
		1
	);
	assert(
		proAmerican.includes('Verified industry: Auto parts'),
		'latest partial finding shown in latest section'
	);
	assert(
		proAmerican.indexOf('Latest research attempt')
			< proAmerican.indexOf('Verified industry: Auto parts')
	);

	// Legacy VERIFIED + flat values without field provenance
	// render inferred, never verified, and unknowns survive.
	const legacy = render({
		sales_company_id: 79,
		company_name: 'Legacy',
		research_status: 'COMPLETED',
		research_summary: 'Legacy summary.',
		verified_name: 'Legacy Name SRL',
		country: 'Dominican Republic',
		country_code: 'DO',
		city: 'Santo Domingo',
		identity_source: 'VERIFIED',
		manually_verified_fields: '[]',
		research_view_model:{fields:[{field:'verified_name',value:'Legacy Name SRL',state:'inferred',strength:'inferred',source_ids:[]},{field:'country',value:'Dominican Republic',state:'inferred',strength:'inferred',source_ids:[]},{field:'country_code',value:'DO',state:'inferred',strength:'inferred',source_ids:[]}],claims:{verified:[],inferred:[],unknown:[{field:'country',text:'Verified country could not be established from the evidence.',status:'unknown',strength:'unknown',source_ids:[],attempt:'last_successful'},{field:'country_code',text:'Country code could not be established.',status:'unknown',strength:'unknown',source_ids:[],attempt:'last_successful'}]},sources:[],latest_attempt:null,qualification:{score:null,stale:false,latest_research_at:null},diagnostics:[]},
		research_sources: '[]',
		research_evidence: JSON.stringify({
			claims: [{
				field: 'country_code',
				text: 'The company serves Dominican customers.',
				status: 'verified',
				strength: 'official',
				source_urls: ['https://example.com/']
			}],
			unknowns: [
				'Verified country could not be established from the evidence.',
				'Country code could not be established.'
			],
			evidence: [],
			identity_fields: []
		})
	});
	assert(legacy.includes('Inferred'));
	assert(
		legacy.includes(
			'Verified country could not be established'
		),
		'legacy unknown not pruned by unsupported flat value'
	);
	assert(
		legacy.includes('Country code could not be established'),
		'substring claim does not establish country code'
	);

	// Stale score: research newer than qualification.
	const staleNewer = renderQualification({
		sales_company_id: 78,
		research_status: 'COMPLETED',
		researched_at: '2026-12-22 09:00:00',
		qualification_status: 'COMPLETED',
		qualification_score: 88,
		qualification_level: 'HIGH',
		qualified_at: '2026-12-20 09:00:00',
		research_view_model:{fields:[],claims:{verified:[],inferred:[],unknown:[]},sources:[],latest_attempt:null,qualification:{score:88,stale:true,latest_research_at:'2026-12-22 09:00:00'},diagnostics:[]},
		research_evidence: '{}'
	});
	assert(staleNewer.includes('STALE'));
	assert(staleNewer.includes('88'));
	assert(staleNewer.includes('2026-12-20 09:00:00'));
	assert(staleNewer.includes('2026-12-22 09:00:00'));
	assert(staleNewer.includes('stale, not current'));

	// Stale score: failed research preserves score/time.
	const staleFailed = renderQualification({
		sales_company_id: 78,
		research_status: 'FAILED',
		qualification_status: 'COMPLETED',
		qualification_score: 73,
		qualification_level: 'MEDIUM',
		qualified_at: '2026-12-20 09:00:00',
		research_view_model:{fields:[],claims:{verified:[],inferred:[],unknown:[]},sources:[],latest_attempt:null,qualification:{score:73,stale:true,latest_research_at:null},diagnostics:[]},
		research_evidence: '{}'
	});
	assert(staleFailed.includes('STALE'));
	assert(staleFailed.includes('73'));
	assert(staleFailed.includes('2026-12-20 09:00:00'));

	// Current score: qualified after the research.
	const current = renderQualification({
		sales_company_id: 78,
		research_status: 'COMPLETED',
		researched_at: '2026-12-19 09:00:00',
		qualification_status: 'COMPLETED',
		qualification_score: 88,
		qualification_level: 'HIGH',
		qualified_at: '2026-12-20 09:00:00',
		research_evidence: '{}'
	});
	assert(!current.includes('STALE'));
	assert(current.includes('88'));

	// Server stale flag wins over local derivation.
	const serverStale = renderQualification({
		sales_company_id: 78,
		research_status: 'COMPLETED',
		researched_at: '2026-12-19 09:00:00',
		qualification_status: 'COMPLETED',
		qualification_score: 82,
		qualification_level: 'HIGH',
		qualified_at: '2026-12-20 09:00:00',
		qualification_stale: true,
		latest_research_at: '2026-12-22 07:30:00',
		research_view_model:{fields:[],claims:{verified:[],inferred:[],unknown:[]},sources:[],latest_attempt:null,qualification:{score:82,stale:true,latest_research_at:'2026-12-22 07:30:00'},diagnostics:[]},
		research_evidence: '{}'
	});
	assert(serverStale.includes('STALE'));
	assert(serverStale.includes('82'));

	console.log('AiSalesResearchConsistencyTest: OK');
})().catch(error => {
	console.error(error);
	process.exit(1);
});
