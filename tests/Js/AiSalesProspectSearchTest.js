// Behavioral async prospect-search tests: durable idempotency,
// lost 202 recovery, polling lifecycle and failure handling.
const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

let fetchImpl;
let fetchCalls = [];
const elements = {};
let submitHandler;
let openHandler;
const storage = new Map();

function el(id) {
	if (!elements[id]) {
		elements[id] = {
			id,
			value: '',
			disabled: false,
			textContent: 'Search prospects',
			innerHTML: '',
			isConnected: true,
			querySelectorAll: () => [],
			addEventListener(type, fn) {
				if (id === 'ai-sales-prospect-form' &&
					type === 'submit') {
					submitHandler = fn;
				}
				if (id === 'openProspectSearchBtn' &&
					type === 'click') {
					openHandler = fn;
				}
			}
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
		remove() {}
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

const resp = (status, body) => ({
	ok: status < 300,
	status,
	json: async () => body
});
const tick = () =>
	new Promise(resolve => setTimeout(resolve, 5));

(async () => {
	await context.loadAiSales();
	openHandler();
	assert(submitHandler);
	el('prospectCountry').value = 'Mexico';
	el('prospectCity').value = 'Guadalajara';
	el('prospectIndustry').value = 'Logistics';
	el('prospectLimit').value = '5';
	el('prospectMarket').value = 'LATAM';
	el('prospectLanguage').value = 'es';
	const submit = () =>
		submitHandler({ preventDefault() {} });
	const html = () =>
		el('ai-sales-prospect-results').innerHTML;

	// Lost 202: first POST fails at network level after the
	// key+payload were persisted; resubmitting reuses the
	// exact same idempotency key and payload.
	let n = 0;
	fetchCalls = [];
	fetchImpl = async () => {
		n++;
		if (n === 1) {
			assert(storage.has('aiSalesDiscoveryJob'));
			throw new TypeError('lost response');
		}
		if (n === 2) {
			return resp(202, {
				success: true,
				data: { job_id: 7, status: 'PENDING' }
			});
		}
		if (n === 3) {
			throw new TypeError('polling blip');
		}
		if (n === 4) {
			return resp(200, {
				success: true,
				data: { job_id: 7, status: 'PROCESSING' }
			});
		}
		return resp(200, {
			success: true,
			data: {
				job_id: 7,
				status: 'COMPLETED',
				companies: []
			}
		});
	};
	await submit();
	assert(html().includes('safely resume'));
	const firstBody = JSON.parse(fetchCalls[0][1].body);
	// Form changes before retry must not replace the
	// original persisted search context.
	el('prospectMarket').value = 'EUROPE';
	el('prospectLanguage').value = 'en';
	await submit();
	assert.deepStrictEqual(
		JSON.parse(storage.get('aiSalesDiscoveryJob')).context,
		{ market: 'LATAM', language: 'es' }
	);
	el('prospectMarket').value = 'LATAM';
	el('prospectLanguage').value = 'es';
	assert(html().includes('No prospects found'));
	const secondBody = JSON.parse(fetchCalls[1][1].body);
	assert.strictEqual(
		firstBody.idempotency_key,
		secondBody.idempotency_key
	);
	assert.deepStrictEqual(
		firstBody.searches,
		secondBody.searches
	);
	// Completed results stay recoverable after closing
	// and reopening the interface.
	assert(storage.has('aiSalesDiscoveryJob'));
	el('ai-sales-prospect-results').innerHTML = '';
	openHandler();
	assert(html().includes('No prospects found'));
	storage.delete('aiSalesDiscoveryJob');

	// Duplicate concurrent submissions before the 202:
	// only one POST may be sent.
	fetchCalls = [];
	let releasePost;
	fetchImpl = async (url) => {
		if (String(url).includes('discover_sales')) {
			await new Promise(resolve => {
				releasePost = resolve;
			});
			return resp(202, {
				success: true,
				data: { job_id: 8, status: 'PENDING' }
			});
		}
		return resp(200, {
			success: true,
			data: {
				job_id: 8,
				status: 'COMPLETED',
				companies: []
			}
		});
	};
	const first = submit();
	const second = submit();
	await tick();
	assert.strictEqual(
		fetchCalls.filter(call =>
			String(call[0]).includes('discover_sales')
		).length,
		1
	);
	releasePost();
	await Promise.all([first, second]);

	// Reload recovery: a saved job resumes polling when the
	// interface is reopened, without a duplicate loop.
	storage.set('aiSalesDiscoveryJob', JSON.stringify({
		requestKey: 'saved-key-123',
		payload: { searches: [], suggestions: [] },
		context: {},
		jobId: 9
	}));
	fetchCalls = [];
	let polls = 0;
	fetchImpl = async () => {
		polls++;
		await tick();
		return resp(200, {
			success: true,
			data: {
				job_id: 9,
				status: 'COMPLETED',
				companies: []
			}
		});
	};
	openHandler();
	openHandler();
	await tick();
	await tick();
	assert.strictEqual(polls, 1);
	assert(storage.has('aiSalesDiscoveryJob'));
	storage.delete('aiSalesDiscoveryJob');

	// Reload recovery with a lost 202 (no job id yet):
	// reopening resubmits the persisted key/payload.
	storage.set('aiSalesDiscoveryJob', JSON.stringify({
		requestKey: 'saved-key-456',
		payload: {
			searches: [{ country: 'Mexico' }],
			suggestions: []
		},
		context: {},
		jobId: null
	}));
	fetchCalls = [];
	n = 0;
	fetchImpl = async () => {
		n++;
		return n === 1
			? resp(202, {
				success: true,
				data: { job_id: 10, status: 'PENDING' }
			})
			: resp(200, {
				success: true,
				data: {
					job_id: 10,
					status: 'COMPLETED',
					companies: []
				}
			});
	};
	openHandler();
	await tick();
	await tick();
	assert.strictEqual(
		JSON.parse(fetchCalls[0][1].body).idempotency_key,
		'saved-key-456'
	);

	// Expired session while polling: stops, keeps the saved
	// job for resume, and explains re-login.
	storage.set('aiSalesDiscoveryJob', JSON.stringify({
		requestKey: 'saved-key-789',
		payload: { searches: [], suggestions: [] },
		context: {},
		jobId: 11
	}));
	fetchImpl = async () =>
		resp(401, { success: false, message: 'NO_TOKEN' });
	openHandler();
	await tick();
	await tick();
	assert(html().includes('session has expired'));
	assert(storage.has('aiSalesDiscoveryJob'));
	storage.delete('aiSalesDiscoveryJob');

	// 404 while polling clears the saved job.
	storage.set('aiSalesDiscoveryJob', JSON.stringify({
		requestKey: 'saved-key-404',
		payload: { searches: [], suggestions: [] },
		context: {},
		jobId: 12
	}));
	fetchImpl = async () => resp(404, {
		success: false,
		message: 'Discovery job not found.'
	});
	openHandler();
	await tick();
	await tick();
	assert(html().includes('not found'));
	assert(!storage.has('aiSalesDiscoveryJob'));

	// Terminal FAILED, sanitized.
	n = 0;
	fetchImpl = async () => {
		n++;
		return n === 1
			? resp(202, {
				success: true,
				data: { job_id: 13, status: 'PENDING' }
			})
			: resp(200, {
				success: true,
				data: {
					job_id: 13,
					status: 'FAILED',
					error: 'Prospect discovery failed. ' +
						'Please try a new search.'
				}
			});
	};
	await submit();
	assert(html().includes('Prospect discovery failed'));

	// Enqueue HTTP error does not leak provider body and
	// keeps the persisted request for a safe retry.
	fetchImpl = async () => resp(502, {
		success: false,
		message: 'Bearer secret-token'
	});
	await submit();
	assert(html().includes('HTTP 502'));
	assert(!html().includes('secret-token'));
	assert(storage.has('aiSalesDiscoveryJob'));
	storage.delete('aiSalesDiscoveryJob');

	// Non-JSON enqueue response.
	fetchImpl = async () => ({
		ok: false,
		status: 500,
		json: async () => {
			throw new Error('secret');
		}
	});
	await submit();
	assert(html().includes('HTTP 500'));
	assert(!html().includes('secret'));
	storage.delete('aiSalesDiscoveryJob');

	// Definitive 400 clears the persisted submission so
	// criteria can be corrected and submitted as new.
	fetchImpl = async () => resp(400, {
		success: false,
		message: 'Country is required.'
	});
	await submit();
	assert(html().includes('Country is required.'));
	assert(!storage.has('aiSalesDiscoveryJob'));

	// Completed companies render again on reopen without
	// polling the server again.
	storage.set('aiSalesDiscoveryJob', JSON.stringify({
		requestKey: 'done-key',
		payload: { searches: [], suggestions: [] },
		context: { market: 'LATAM', language: 'es' },
		jobId: 99,
		completedCompanies: [{ name: 'Recovered Co' }]
	}));
	fetchCalls = [];
	fetchImpl = async () => {
		throw new Error('must not poll completed results');
	};
	openHandler();
	assert(html().includes('Recovered Co'));
	assert.strictEqual(fetchCalls.length, 0);
	storage.delete('aiSalesDiscoveryJob');

	console.log('AiSalesProspectSearchTest OK');
})().catch(error => {
	console.error(error);
	process.exit(1);
});
