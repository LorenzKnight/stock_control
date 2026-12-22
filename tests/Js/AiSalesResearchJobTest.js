// Behavioral async research re-run tests: queue + polling,
// lost 202 recovery with the same idempotency key, refresh
// recovery, failure diagnostics, duplicate polling, and
// account binding: saved state is bound to the
// authenticated user before enqueue, a lost 202 is only
// resubmitted by that same account, and another account
// (or unbound legacy state) never resubmits it.
const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

let fetchImpl;
let fetchCalls = [];
const elements = {};
const storage = new Map();
let uuidCounter = 0;
let authenticatedUserId = 7;
let identityProbeFails = false;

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
			querySelector: () => null,
			querySelectorAll: () => [],
			addEventListener() {},
			appendChild() {}
		};
	}
	return elements[id];
}

const researchButton = el('research-button');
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
			`12345678-1234-1234-1234-${String(
				++uuidCounter
			).padStart(12, '0')}`
	},
	fetch: async (...args) => {
		fetchCalls.push(args);
		return fetchImpl(...args);
	},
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
		String(selector).includes(
			'data-research-company-id'
		)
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

const resp = (status, body) => ({
	ok: status < 300,
	status,
	json: async () => body,
	text: async () => JSON.stringify(body)
});
const tick = () =>
	new Promise(resolve => setTimeout(resolve, 10));
const panel = () =>
	el('ai-sales-research-job-status').innerHTML;
const savedState = companyId =>
	JSON.parse(
		storage.get('aiSalesResearchJobs') || '{}'
	)[String(companyId)] || null;

const company = {
	sales_company_id: 78,
	company_name: 'Onelux',
	research_status: 'INSUFFICIENT_EVIDENCE',
	research_summary: 'Previous summary.',
	updated_at: '2026-12-22 07:00:00'
};

// Default router for refresh/contacts/leads noise.
function baseFetch(url) {
	const target = String(url);
	if (target.includes('get_sales_companies.php')) {
		return resp(200, {
			success: true,
			data: [company],
			translations: {}
		});
	}
	if (target.includes('get_sales_contacts.php')) {
		return resp(200, { success: true, data: [] });
	}
	if (target.includes('get_sales_leads.php')) {
		return resp(200, { success: true, data: [] });
	}
	if (target.includes('current_user=1')) {
		if (identityProbeFails) {
			return resp(401, {
				success: false,
				message: 'Unauthorized access.'
			});
		}
		return resp(200, {
			success: true,
			data: { user_id: authenticatedUserId }
		});
	}
	if (
		target.includes('get_sales_research_status.php') &&
		target.includes('sales_company_id=')
	) {
		return resp(404, {
			success: false,
			message: 'Research job not found.'
		});
	}
	return null;
}

(async () => {
	fetchImpl = async url =>
		baseFetch(url) ||
		resp(200, { success: true, data: [] });
	await context.loadAiSales();
	const job = context.__aiSalesResearchJob;
	assert(job, 'research job hook exists');

	// Queue + poll PENDING -> PROCESSING -> COMPLETED
	// with INSUFFICIENT_EVIDENCE outcome.
	fetchCalls = [];
	let statusCalls = 0;
	fetchImpl = async (url, options) => {
		const target = String(url);
		if (
			target.includes(
				'rerun_sales_company_research.php'
			)
		) {
			const body = JSON.parse(options.body);
			assert.strictEqual(body.sales_company_id, 78);
			assert.match(
				body.idempotency_key,
				/^research-/
			);
			assert.strictEqual(body.expected_user_id, 7);
			// State was saved bound to the authenticated
			// user BEFORE this enqueue POST.
			assert.strictEqual(savedState(78)?.userId, 7);
			assert.strictEqual(
				savedState(78)?.requestKey,
				body.idempotency_key
			);
			assert.strictEqual(savedState(78)?.jobId, null);
			return resp(202, {
				success: true,
				data: {
					job_id: 5,
					sales_company_id: 78,
					user_id: 7,
					status: 'PENDING'
				}
			});
		}
		if (
			target.includes(
				'get_sales_research_status.php?job_id=5'
			)
		) {
			statusCalls++;
			if (statusCalls === 1) {
				return resp(200, {
					success: true,
					data: {
						job_id: 5,
						user_id: 7,
						status: 'PENDING',
						attempts: 0
					}
				});
			}
			if (statusCalls === 2) {
				return resp(200, {
					success: true,
					data: {
						job_id: 5,
						user_id: 7,
						status: 'PROCESSING',
						attempts: 0
					}
				});
			}
			return resp(200, {
				success: true,
				data: {
					job_id: 5,
					user_id: 7,
					status: 'COMPLETED',
					outcome: 'INSUFFICIENT_EVIDENCE',
					attempts: 0,
					diagnostics: {
						reasons: [
							{
								code: 'insufficient_evidence',
								message:
									'Not enough verified evidence.'
							}
						]
					}
				}
			});
		}
		return (
			baseFetch(url) ||
			resp(200, { success: true, data: [] })
		);
	};
	await job.submit(78);
	await tick();
	assert.strictEqual(statusCalls, 3);
	assert.strictEqual(
		savedState(78),
		null,
		'completed job clears browser state'
	);

	// Lost 202: network failure keeps the idempotency
	// key; submitting again reuses exactly that key.
	storage.clear();
	const postedKeys = [];
	let postAttempts = 0;
	fetchImpl = async (url, options) => {
		const target = String(url);
		if (
			target.includes(
				'rerun_sales_company_research.php'
			)
		) {
			postAttempts++;
			postedKeys.push(
				JSON.parse(options.body).idempotency_key
			);
			if (postAttempts === 1) {
				throw new Error('network down');
			}
			return resp(202, {
				success: true,
				data: {
					job_id: 6,
					sales_company_id: 78,
					user_id: 7,
					status: 'PENDING'
				}
			});
		}
		if (target.includes('job_id=6')) {
			return resp(200, {
				success: true,
				data: {
					job_id: 6,
					user_id: 7,
					status: 'COMPLETED',
					outcome: 'COMPLETED',
					attempts: 0
				}
			});
		}
		return (
			baseFetch(url) ||
			resp(200, { success: true, data: [] })
		);
	};
	await job.submit(78);
	assert(
		savedState(78)?.requestKey,
		'lost 202 keeps saved request key'
	);
	assert.match(panel(), /safely resume/);
	await job.submit(78);
	await tick();
	assert.strictEqual(postedKeys.length, 2);
	assert.strictEqual(
		postedKeys[0],
		postedKeys[1],
		'resubmit reuses the same idempotency key'
	);

	// Terminal failure: diagnostics panel, failed state
	// kept for refresh, retry uses a fresh key.
	storage.clear();
	const retryKeys = [];
	let failPosts = 0;
	fetchImpl = async (url, options) => {
		const target = String(url);
		if (
			target.includes(
				'rerun_sales_company_research.php'
			)
		) {
			failPosts++;
			retryKeys.push(
				JSON.parse(options.body).idempotency_key
			);
			return resp(202, {
				success: true,
				data: {
					job_id: 10 + failPosts,
					sales_company_id: 78,
					user_id: 7,
					status: 'PENDING'
				}
			});
		}
		if (target.includes('job_id=11')) {
			return resp(200, {
				success: true,
				data: {
					job_id: 11,
					user_id: 7,
					status: 'FAILED',
					attempts: 3,
					error:
						'The research took too long and timed out.',
					diagnostics: {
						reasons: [
							{
								code: 'research_timeout',
								message:
									'The research took too long and timed out.'
							}
						],
						retrieved_count: 9,
						stages: [
							{
								stage: 'evidence',
								status: 'timeout',
								retrieved_count: 9,
								rejected_count: 9,
								codes: ['total_timeout']
							}
						]
					}
				}
			});
		}
		if (target.includes('job_id=12')) {
			return resp(200, {
				success: true,
				data: {
					job_id: 12,
					user_id: 7,
					status: 'COMPLETED',
					outcome: 'COMPLETED',
					attempts: 0
				}
			});
		}
		return (
			baseFetch(url) ||
			resp(200, { success: true, data: [] })
		);
	};
	await job.submit(78);
	assert.match(panel(), /timed out/);
	assert.match(panel(), /research_timeout/);
	assert.match(panel(), /retrieved_count: 9/);
	assert.match(panel(), /evidence: timeout/);
	assert.strictEqual(savedState(78)?.failed, true);
	assert.strictEqual(researchButton.disabled, false);
	await job.submit(78);
	await tick();
	assert.notStrictEqual(
		retryKeys[0],
		retryKeys[1],
		'retry after failure uses a fresh key'
	);

	// Refresh recovery: saved job resumes polling.
	storage.clear();
	storage.set(
		'aiSalesResearchJobs',
		JSON.stringify({
			'78': {
				companyId: 78,
				requestKey: 'research-saved',
				jobId: 20,
				userId: 7
			}
		})
	);
	let recoverStatusCalls = 0;
	fetchImpl = async url => {
		const target = String(url);
		if (target.includes('job_id=20')) {
			recoverStatusCalls++;
			return resp(200, {
				success: true,
				data: {
					job_id: 20,
					user_id: 7,
					status:
						recoverStatusCalls === 1
							? 'PROCESSING'
							: 'COMPLETED',
					outcome: 'COMPLETED',
					attempts: 0
				}
			});
		}
		return (
			baseFetch(url) ||
			resp(200, { success: true, data: [] })
		);
	};
	// Duplicate concurrent polls share one loop.
	await Promise.all([
		job.recover(company),
		job.poll(78, 20)
	]);
	await tick();
	assert.strictEqual(recoverStatusCalls, 2);
	assert.strictEqual(savedState(78), null);

	// Cross-account saved job: identity probe shows a
	// different account, so the saved job is cleared
	// without polling it or showing its diagnostics.
	storage.set(
		'aiSalesResearchJobs',
		JSON.stringify({
			'78': {
				companyId: 78,
				requestKey: 'research-other',
				jobId: 30,
				userId: 999
			}
		})
	);
	el('ai-sales-research-job-status').innerHTML =
		'previous diagnostics';
	let otherJobPolled = false;
	fetchImpl = async url => {
		const target = String(url);
		if (target.includes('job_id=30')) {
			otherJobPolled = true;
			return resp(404, {
				success: false,
				message: 'Research job not found.'
			});
		}
		return (
			baseFetch(url) ||
			resp(200, { success: true, data: [] })
		);
	};
	await job.recover(company);
	assert.strictEqual(savedState(78), null);
	assert.strictEqual(
		otherJobPolled,
		false,
		"another account's job is never polled"
	);
	assert.doesNotMatch(panel(), /previous diagnostics/);

	// Lost 202, then logout/login as a different account:
	// recovery must never resubmit the other account's
	// idempotency key; a manual submit by the new account
	// starts a fresh request bound to that account.
	storage.clear();
	authenticatedUserId = 7;
	const crossKeys = [];
	let crossPosts = 0;
	fetchImpl = async (url, options) => {
		const target = String(url);
		if (
			target.includes(
				'rerun_sales_company_research.php'
			)
		) {
			crossPosts++;
			const body = JSON.parse(options.body);
			crossKeys.push(body);
			if (crossPosts === 1) {
				throw new Error('network down');
			}
			return resp(202, {
				success: true,
				data: {
					job_id: 40,
					sales_company_id: 78,
					user_id: authenticatedUserId,
					status: 'PENDING'
				}
			});
		}
		if (target.includes('job_id=40')) {
			return resp(200, {
				success: true,
				data: {
					job_id: 40,
					user_id: authenticatedUserId,
					status: 'COMPLETED',
					outcome: 'COMPLETED',
					attempts: 0
				}
			});
		}
		return (
			baseFetch(url) ||
			resp(200, { success: true, data: [] })
		);
	};
	await job.submit(78);
	assert.strictEqual(savedState(78)?.userId, 7);
	assert(savedState(78)?.requestKey);
	const lostKey = savedState(78).requestKey;
	// Same account: refresh recovery resubmits the exact
	// same key (idempotent), bound to the same user.
	await job.recover(company);
	await tick();
	assert.strictEqual(crossPosts, 2);
	assert.strictEqual(
		crossKeys[1].idempotency_key,
		lostKey,
		'same-account recovery reuses the lost-202 key'
	);
	assert.strictEqual(crossKeys[1].expected_user_id, 7);

	// Lose another 202 as user 7, then sign in as user 8.
	storage.clear();
	crossPosts = 0;
	crossKeys.length = 0;
	await job.submit(78);
	assert.strictEqual(savedState(78)?.userId, 7);
	const otherAccountKey = savedState(78).requestKey;
	authenticatedUserId = 8;
	await job.recover(company);
	assert.strictEqual(
		crossPosts,
		1,
		"recovery never resubmits another account's key"
	);
	assert.strictEqual(
		savedState(78),
		null,
		"another account's saved state is cleared"
	);
	// Manual submit as user 8 is a fresh request, never a
	// replay of user 7's key.
	await job.submit(78);
	await tick();
	assert.strictEqual(crossPosts, 2);
	assert.notStrictEqual(
		crossKeys[1].idempotency_key,
		otherAccountKey
	);
	assert.strictEqual(crossKeys[1].expected_user_id, 8);
	authenticatedUserId = 7;

	// Unbound legacy state (no userId) is never
	// resubmitted by recovery.
	storage.set(
		'aiSalesResearchJobs',
		JSON.stringify({
			'78': {
				companyId: 78,
				requestKey: 'research-legacy',
				jobId: null,
				userId: null
			}
		})
	);
	let legacyPosts = 0;
	fetchImpl = async (url, options) => {
		if (
			String(url).includes(
				'rerun_sales_company_research.php'
			)
		) {
			legacyPosts++;
		}
		return (
			baseFetch(url) ||
			resp(200, { success: true, data: [] })
		);
	};
	await job.recover(company);
	assert.strictEqual(legacyPosts, 0);
	assert.strictEqual(savedState(78), null);

	// Identity cannot be verified: nothing is enqueued
	// and the bound saved state is kept for its owner.
	storage.set(
		'aiSalesResearchJobs',
		JSON.stringify({
			'78': {
				companyId: 78,
				requestKey: 'research-bound',
				jobId: null,
				userId: 7
			}
		})
	);
	identityProbeFails = true;
	let unverifiedPosts = 0;
	fetchImpl = async url => {
		if (
			String(url).includes(
				'rerun_sales_company_research.php'
			)
		) {
			unverifiedPosts++;
		}
		return (
			baseFetch(url) ||
			resp(200, { success: true, data: [] })
		);
	};
	await job.recover(company);
	await job.submit(78);
	assert.strictEqual(unverifiedPosts, 0);
	assert.strictEqual(
		savedState(78)?.requestKey,
		'research-bound',
		'bound state survives an unverifiable session'
	);
	identityProbeFails = false;
	storage.clear();

	// Diagnostics HTML escapes untrusted text.
	const html = job.diagnosticsHtml({
		reasons: [
			{
				code: 'x',
				message: '<script>alert(1)</script>'
			}
		],
		retrieved_count: 1
	});
	assert.doesNotMatch(html, /<script>/);
	assert.doesNotMatch(
		job.diagnosticsHtml({
			retryable: true,
			retrieved_count: 2
		}),
		/retryable/,
		'retryable is a control field, not display text'
	);
	assert.match(html, /&lt;script&gt;/);

	// Card renders insufficient diagnostics from the
	// latest attempt next to preserved evidence.
	const card = context.__aiSalesRenderCompanyResearch({
		...company,
		research_evidence: JSON.stringify({
			claims: [
				{
					field: 'verified_name',
					text: 'Onelux',
					status: 'verified',
					source_urls: []
				}
			],
			unknowns: [],
			evidence: [],
			identity_fields: [
				{
					field: 'verified_name',
					value: 'Onelux',
					state: 'verified',
					strength: 'official',
					source_indexes: [],
					source_urls: []
				}
			],
			latest_attempt: {
				outcome: 'INSUFFICIENT_EVIDENCE',
				unknowns: ['Legal identity'],
				diagnostics: {
					reasons: [
						{
							code: 'insufficient_evidence',
							message:
								'Not enough verified evidence was found.'
						}
					],
					retrieved_count: 9
				}
			}
		})
	});
	assert.match(card, /INSUFFICIENT EVIDENCE/);
	assert.match(
		card,
		/Not enough verified evidence was found\./
	);
	assert.match(card, /retrieved_count: 9/);
	assert.match(
		card,
		/id="ai-sales-research-job-status"/
	);

	console.log('AiSalesResearchJobTest: OK');
})().catch(error => {
	console.error(error);
	process.exit(1);
});
