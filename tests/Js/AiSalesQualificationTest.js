// Functional render tests for the evidence-based Company
// Qualification card: business fit as the primary Score,
// evidence-confidence / contact-readiness indicators, the
// collapsible per-dimension scoring breakdown, distinct
// COMPLETED / STALE / PROCESSING / FAILED / PENDING /
// WAITING / INSUFFICIENT states (insufficient is never a
// poor fit), explicit Qualify / Re-qualify actions and
// escaping of evidence and source URLs.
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
	fetch: async () => ({
		ok: true,
		status: 200,
		json: async () => ({
			success: true,
			data: [],
			translations: {}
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

const baseCompany = {
	sales_company_id: 91,
	company_name: 'Onelux',
	research_status: 'COMPLETED',
	qualification_status: 'COMPLETED',
	qualification_score: 55,
	qualification_level: 'HIGH',
	qualification_reason: 'Strong inventory fit.',
	qualified_at: '2026-12-26 09:00:00',
	research_view_model: {
		qualification: {
			score: 55,
			stale: false,
			latest_research_at: null
		}
	}
};

const breakdown = [
	{
		dimension: 'business_fit',
		criterion: 'multi_branch_inventory',
		points: 18,
		max_points: 25,
		evidence:
			'Three branches listed. <script>alert(1)</script>',
		source_urls: [
			'https://onelux.example.com/branches',
			'javascript:alert(1)'
		],
		verification_status: 'verified',
		reason_code: 'official_branch_listing'
	},
	{
		dimension: 'business_fit',
		criterion: 'inventory_volume',
		points: 12,
		max_points: 15,
		evidence: 'Wholesale catalogue with 4,000 SKUs.',
		source_urls: ['https://onelux.example.com/catalog'],
		verification_status: 'unverified',
		reason_code: 'catalogue_size'
	},
	{
		dimension: 'contact_readiness',
		criterion: 'decision_maker_email',
		points: 0,
		max_points: 20,
		evidence: '',
		source_urls: [],
		verification_status: 'not_verified',
		reason_code: 'no_public_email'
	}
];

(async () => {
	await context.loadAiSales();
	const render =
		context.__aiSalesRenderCompanyQualification;
	assert.strictEqual(typeof render, 'function');

	// ---- Completed with dimensions + breakdown (JSON) ----
	const completed = render({
		...baseCompany,
		business_fit_score: 82,
		evidence_confidence_score: 74,
		contact_readiness_score: 40,
		qualification_model_version: 'evidence-v2',
		qualification_breakdown: JSON.stringify(breakdown)
	});
	// Approved layout: header + badge, Score/Qualification
	// side by side, Reason, date at the bottom.
	assert(completed.includes('Company Qualification'));
	assert(
		completed.includes(
			'ai-sales-qualification-status--completed'
		)
	);
	assert(completed.includes('COMPLETED'));
	assert(completed.includes('ai-sales-qualification-summary'));
	assert(completed.includes('>Score<'));
	assert(completed.includes('>Qualification<'));
	assert(completed.includes('HIGH'));
	assert(completed.includes('Strong inventory fit.'));
	assert(completed.includes('2026-12-26 09:00:00'));
	// Primary Score is the business fit, not the legacy
	// qualification_score.
	assert(completed.includes('<strong>82<small> / 100</small>'));
	assert(!completed.includes('<strong>55'));
	// Supplementary indicators under the summary cards.
	assert(completed.includes('Evidence confidence'));
	assert(completed.includes('Contact readiness'));
	assert(completed.includes('<strong>74<small> / 100</small>'));
	assert(completed.includes('<strong>40<small> / 100</small>'));
	assert(
		completed.indexOf('ai-sales-qualification-summary') <
			completed.indexOf('ai-sales-qualification-indicators')
	);
	assert(
		completed.indexOf('ai-sales-qualification-indicators') <
			completed.indexOf('ai-sales-qualification-reason')
	);
	// Collapsible breakdown grouped by dimension.
	assert(
		completed.includes(
			'<details class="ai-sales-qualification-breakdown">'
		)
	);
	assert(!completed.includes('ai-sales-qualification-breakdown" open'));
	assert(completed.includes('Scoring breakdown'));
	assert(completed.includes('Business fit'));
	assert(completed.includes('30 / 40'), 'dimension total');
	assert(completed.includes('Multi branch inventory'));
	assert(completed.includes('18 / 25'));
	assert(completed.includes('12 / 15'));
	assert(completed.includes('0 / 20'));
	assert(completed.includes('Verified'));
	assert(completed.includes('Unverified'));
	assert(completed.includes('Not verified'));
	assert(completed.includes('Official branch listing'));
	assert(
		completed.includes(
			'href="https://onelux.example.com/branches"'
		)
	);
	assert(completed.includes('rel="noopener noreferrer"'));
	assert(completed.includes('onelux.example.com'));
	// Evidence and URLs are escaped; unsafe schemes are
	// never linked.
	assert(!completed.includes('<script>alert(1)</script>'));
	assert(
		completed.includes(
			'&lt;script&gt;alert(1)&lt;/script&gt;'
		)
	);
	assert(!completed.includes('href="javascript:'));
	assert(completed.includes('javascript:alert(1)'));
	// Model version and explicit re-qualify action, bound
	// by the existing [data-qualify-company-id] handler.
	assert(completed.includes('Model version: evidence-v2'));
	assert(completed.includes('Re-qualify'));
	assert.strictEqual(
		occurrences(completed, 'data-qualify-company-id="91"'),
		1
	);
	assert(
		completed.indexOf('ai-sales-qualification-breakdown') <
			completed.indexOf('data-qualify-company-id')
	);

	// ---- Legacy completed: score fallback, no extras ----
	const legacy = render({ ...baseCompany });
	assert(legacy.includes('<strong>55<small> / 100</small>'));
	assert(!legacy.includes('ai-sales-qualification-indicators'));
	assert(!legacy.includes('ai-sales-qualification-breakdown'));
	assert(legacy.includes('Re-qualify'));

	// Malformed breakdown JSON renders no breakdown.
	const malformed = render({
		...baseCompany,
		business_fit_score: 82,
		qualification_breakdown: 'not json'
	});
	assert(!malformed.includes('ai-sales-qualification-breakdown'));
	assert(malformed.includes('<strong>82<small>'));

	// ---- Stale: historical fit, indicators, breakdown ----
	const stale = render({
		...baseCompany,
		research_status: 'INSUFFICIENT_EVIDENCE',
		business_fit_score: 82,
		evidence_confidence_score: 74,
		contact_readiness_score: 40,
		qualification_model_version: 'evidence-v2',
		qualification_breakdown: breakdown,
		research_view_model: {
			qualification: {
				score: 82,
				stale: true,
				latest_research_at: '2026-12-26 10:00:00'
			}
		}
	});
	assert(stale.includes('ai-sales-qualification-status--stale'));
	assert(stale.includes('STALE'));
	assert(stale.includes('Previous qualification'));
	assert(stale.includes('<strong>82<small>'));
	assert(stale.includes('stale, not current'));
	assert(
		stale.includes('ai-sales-qualification-indicators--stale')
	);
	assert(stale.includes('ai-sales-qualification-breakdown'));
	assert(stale.includes('Re-qualify'));
	assert.strictEqual(
		occurrences(stale, 'data-qualify-company-id="91"'),
		1
	);
	assert(!stale.includes('bubble-success'));

	// Canonical stale reason rendered verbatim, and
	// historical vs latest-attempt breakdowns separate.
	const staleContacts = render({
		...baseCompany,
		business_fit_score: 82,
		qualification_breakdown: {
			historical: { contributions: breakdown },
			latest_attempt: {
				outcome: 'INSUFFICIENT_EVIDENCE',
				contributions: [{
					dimension: 'business_fit',
					criterion: 'own_inventory',
					points: 0,
					max_points: 30,
					evidence: 'Latest attempt evidence.',
					source_urls: [],
					verification_status: 'unknown',
					reason_code: 'no_evidence'
				}]
			}
		},
		research_view_model: {
			qualification: {
				score: 82,
				stale: true,
				stale_reason_code: 'contacts_changed',
				historical: { breakdown: { contributions: breakdown } },
				latest_attempt: {
					outcome: 'INSUFFICIENT_EVIDENCE',
					breakdown: {
						contributions: [{
							dimension: 'business_fit',
							criterion: 'own_inventory',
							points: 0,
							max_points: 30,
							evidence: 'Latest attempt evidence.',
							source_urls: [],
							verification_status: 'unknown',
							reason_code: 'no_evidence'
						}]
					}
				}
			}
		}
	});
	assert(staleContacts.includes(
		'Contact information changed since this qualification.'
	));
	assert(staleContacts.includes('Multi branch inventory'));
	assert(staleContacts.includes('Latest attempt evidence.'));
	assert.strictEqual(
		occurrences(staleContacts, '<details class="ai-sales-qualification-breakdown">'),
		2
	);

	// ---- Insufficient: distinct, never a poor fit ----
	const insufficient = render({
		...baseCompany,
		qualification_status: 'INSUFFICIENT',
		qualification_score: null,
		business_fit_score: null,
		qualification_level: 'LOW',
		qualification_reason: 'No branch evidence found.',
		evidence_confidence_score: 25,
		contact_readiness_score: null,
		qualification_model_version: 'evidence-v2',
		qualification_breakdown: breakdown
	});
	assert(
		insufficient.includes(
			'ai-sales-qualification-status--insufficient'
		)
	);
	assert(insufficient.includes('INSUFFICIENT'));
	assert(
		insufficient.includes(
			'does not mean it is a poor fit'
		)
	);
	// No Score/Qualification summary, no LOW level badge.
	assert(!insufficient.includes('ai-sales-qualification-summary'));
	assert(!insufficient.includes('ai-sales-qualification-score'));
	assert(!insufficient.includes('>LOW<'));
	assert(!insufficient.includes('ai-sales-qualification-status--failed'));
	// Indicators + breakdown explain what is missing; a
	// missing dimension is omitted, not shown as 0.
	assert(insufficient.includes('Evidence confidence'));
	assert(insufficient.includes('<strong>25<small> / 100</small>'));
	assert.strictEqual(
		occurrences(
			insufficient,
			'ai-sales-qualification-indicator"'
		),
		1
	);
	assert(insufficient.includes('ai-sales-qualification-breakdown'));
	assert(insufficient.includes('No branch evidence found.'));
	assert(insufficient.includes('Re-qualify'));
	assert.strictEqual(
		occurrences(
			insufficient,
			'data-qualify-company-id="91"'
		),
		1
	);

	// Insufficient qualification after insufficient research
	// (no previous score) is INSUFFICIENT, not WAITING.
	const insufficientResearch = render({
		...baseCompany,
		research_status: 'INSUFFICIENT_EVIDENCE',
		qualification_status: 'INSUFFICIENT',
		qualification_score: null,
		business_fit_score: null,
		qualification_level: null
	});
	assert(insufficientResearch.includes('INSUFFICIENT'));
	assert(!insufficientResearch.includes('WAITING'));

	// ---- Failed / processing / pending / waiting ----
	const failed = render({
		...baseCompany,
		qualification_status: 'FAILED',
		qualification_score: null,
		qualification_level: null
	});
	assert(failed.includes('ai-sales-qualification-status--failed'));
	assert(failed.includes('FAILED'));
	assert(
		failed.includes(
			'Company qualification could not be completed.'
		)
	);
	assert(failed.includes('Retry qualification'));
	assert.strictEqual(
		occurrences(failed, 'data-qualify-company-id="91"'),
		1
	);

	const processing = render({
		...baseCompany,
		qualification_status: 'PROCESSING',
		qualification_score: null,
		qualification_level: null
	});
	assert(
		processing.includes(
			'ai-sales-qualification-status--processing'
		)
	);
	assert(processing.includes('PROCESSING'));
	assert(processing.includes('Qualifying company...'));
	assert(!processing.includes('data-qualify-company-id'));

	const pending = render({
		...baseCompany,
		qualification_status: 'PENDING',
		qualification_score: null,
		qualification_level: null
	});
	assert(pending.includes('ai-sales-qualification-status--pending'));
	assert(pending.includes('PENDING'));
	assert(
		pending.includes('Waiting for automatic qualification.')
	);
	assert(pending.includes('>Qualify<'));
	assert.strictEqual(
		occurrences(pending, 'data-qualify-company-id="91"'),
		1
	);

	const waitingResearch = render({
		...baseCompany,
		research_status: 'PENDING',
		qualification_status: 'PENDING',
		qualification_score: null,
		qualification_level: null
	});
	assert(
		waitingResearch.includes(
			'ai-sales-qualification-status--waiting'
		)
	);
	assert(waitingResearch.includes('WAITING'));
	assert(
		waitingResearch.includes(
			'Company research must be completed first.'
		)
	);
	assert(!waitingResearch.includes('data-qualify-company-id'));

	const waiting = render({
		...baseCompany,
		qualification_status: 'WAITING',
		qualification_score: null,
		qualification_level: null
	});
	assert(waiting.includes('ai-sales-qualification-status--waiting'));
	assert(waiting.includes('WAITING'));
	assert(!waiting.includes('ai-sales-qualification-summary'));
	assert(waiting.includes('>Qualify<'));

	// ---- Preliminary persisted state survives refresh ----
	// Onelux production shape: COMPLETED + preliminary in
	// the canonical contract; banner renders from the
	// persisted flag, independent from status/stale.
	const preliminary = render({
		...baseCompany,
		research_status: 'INSUFFICIENT_EVIDENCE',
		business_fit_score: 51,
		qualification_score: 51,
		qualification_level: 'MEDIUM',
		evidence_confidence_score: 71,
		contact_readiness_score: 75,
		qualification_preliminary: true,
		research_view_model: {
			qualification: {
				score: 51,
				stale: false,
				preliminary: true,
				evidence_sufficiency: { preliminary: true },
				latest_research_at: null
			}
		}
	});
	assert(preliminary.includes('ai-sales-qualification-preliminary'));
	assert(preliminary.includes('Preliminary qualification'));
	assert(preliminary.includes('COMPLETED'));
	// History section below the breakdown, lazy-loaded.
	assert(preliminary.includes('data-qualification-history="91"'));
	assert(preliminary.includes('Qualification history'));
	// Not inferred: research insufficient but persisted
	// preliminary false renders no banner.
	const notPreliminary = render({
		...baseCompany,
		research_status: 'INSUFFICIENT_EVIDENCE',
		qualification_preliminary: false,
		research_view_model: {
			qualification: {
				score: 55,
				stale: false,
				preliminary: false,
				latest_research_at: null
			}
		}
	});
	assert(!notPreliminary.includes('ai-sales-qualification-preliminary'));

	// ---- Breakdown integrity: never render 25 / 15 ----
	const inconsistent = render({
		...baseCompany,
		business_fit_score: 51,
		qualification_breakdown: [{
			dimension: 'contact_readiness',
			criterion: 'contact_form',
			kind: 'normal',
			points: 25,
			max_points: 15,
			evidence: 'Form',
			source_urls: [],
			verification_status: 'verified',
			reason_code: 'contact_form_available'
		}],
		research_view_model: {
			qualification: {
				score: 51,
				stale: false,
				preliminary: false,
				breakdown_integrity: {
					valid: false,
					violations: [{
						dimension: 'contact_readiness',
						criterion: 'contact_form',
						points: 25,
						max_points: 15,
						violation: 'points_exceed_maximum'
					}]
				},
				latest_research_at: null
			}
		}
	});
	assert(!inconsistent.includes('25 / 15'));
	assert(inconsistent.includes('exceeds maximum'));
	assert(inconsistent.includes('ai-sales-qualification-integrity'));

	// ---- Localized labels via researchTr translations ----
	context.__aiSalesResearchTranslations = {
		evidence_confidence: 'Confianza de la evidencia',
		contact_readiness: 'Preparación de contacto',
		qualification_breakdown: 'Desglose de puntuación',
		status_insufficient: 'INSUFICIENTE',
		qualification_insufficient_message:
			'Esto no significa que sea un mal prospecto.',
		requalify_company: 'Volver a calificar'
	};
	const spanish = render({
		...baseCompany,
		qualification_status: 'INSUFFICIENT',
		qualification_score: null,
		business_fit_score: null,
		qualification_level: null,
		evidence_confidence_score: 25,
		contact_readiness_score: 40,
		qualification_breakdown: breakdown
	});
	assert(spanish.includes('INSUFICIENTE'));
	assert(spanish.includes('Confianza de la evidencia'));
	assert(spanish.includes('Preparación de contacto'));
	assert(spanish.includes('Desglose de puntuación'));
	assert(
		spanish.includes(
			'Esto no significa que sea un mal prospecto.'
		)
	);
	assert(spanish.includes('Volver a calificar'));
	context.__aiSalesResearchTranslations = {};

	console.log('AiSalesQualificationTest: OK');
})().catch(error => {
	console.error(error);
	process.exit(1);
});
