
if(!document.getElementById('ai-sales-e76-styles')){const s=document.createElement('style');s.id='ai-sales-e76-styles';s.textContent=`
.ai-sales-draft-toolbar{display:flex;flex-direction:column;gap:8px;align-items:stretch}
.ai-sales-draft-toolbar__primary{display:flex}.ai-sales-draft-toolbar__primary button{flex:1}
.ai-sales-draft-toolbar__secondary{display:flex;flex-wrap:wrap;gap:8px}
.ai-sales-draft-toolbar__secondary button{flex:1 1 120px}
.ai-sales-draft-toolbar button[disabled]{opacity:.45;cursor:not-allowed;filter:grayscale(.4)}
.ai-sales-draft-editor{font-family:inherit;text-align:left;white-space:pre-wrap;line-height:1.5;padding:12px;width:100%;box-sizing:border-box}
.ai-sales-operational-panel{display:block;width:100%;box-sizing:border-box;border-radius:12px;padding:14px;margin-top:10px;border:1px solid var(--gray-300,#d1d5db);background:var(--gray-50,#f9fafb);color:inherit;font-size:11px;line-height:1.4;overflow-wrap:anywhere}
.ai-sales-operational-panel--warning{background:#fffbeb;border-color:#f59e0b}
.ai-sales-operational-panel--error{background:#fef2f2;border-color:#ef4444}
.ai-sales-operational-panel--info{background:#eff6ff;border-color:#3b82f6}
.ai-sales-operational-panel__title{font-size:12px;font-weight:600;margin-bottom:4px}
.ai-sales-operational-panel__metadata{display:grid;gap:2px;margin:6px 0;font-size:11px}
.ai-sales-operational-panel__error{font-size:11px;overflow-wrap:anywhere;white-space:pre-wrap}
.ai-sales-operational-panel__actions{display:flex;flex-wrap:wrap;gap:8px;margin-top:10px}
.ai-sales-operational-panel__actions button{flex:1 1 140px;max-width:100%}
.ai-sales-stale-alert{display:block;width:100%;box-sizing:border-box;white-space:normal;overflow-wrap:anywhere}
.ai-sales-generating{display:flex;flex-direction:column;align-items:center;gap:6px;padding:16px;text-align:center}
.ai-sales-generating__dots{display:flex;gap:6px}
.ai-sales-generating__dots span{width:10px;height:10px;border-radius:50%;background:#2563eb;animation:aiSalesDot 1.2s infinite ease-in-out}
.ai-sales-generating__dots span:nth-child(2){animation-delay:.15s}.ai-sales-generating__dots span:nth-child(3){animation-delay:.3s}
@keyframes aiSalesDot{0%,80%,100%{transform:scale(.7);opacity:.5}40%{transform:scale(1.15);opacity:1}}
@media (prefers-reduced-motion: reduce){.ai-sales-generating__dots span{animation:none}}
`;document.head.appendChild(s);}
window.__aiSalesGeneratingHtml=(tr)=>`<div class="ai-sales-generating" role="status" aria-live="polite"><div class="ai-sales-generating__dots"><span></span><span></span><span></span></div><strong>${String(tr.generating_title||'Generating a new draft...').replace(/</g,'&lt;')}</strong><span>${String(tr.generating_text||'AI is working on your message').replace(/</g,'&lt;')}</span></div>`;
window.__aiSalesFmtDate = (v) => v ? String(v).replace(/\.\d+/, '').replace('T',' ').slice(0,19) : '';
window.__aiSalesConvIdOf = (el) => { const c = el?.closest?.('[id^="ai-sales-messages-"]'); return c ? Number(c.id.replace('ai-sales-messages-','')) : 0; };
window.__aiSalesRefresh = (conversationId) => { if (conversationId) document.dispatchEvent(new CustomEvent('ai-sales-refresh-conversation', { detail: { conversation_id: Number(conversationId) } })); };
window.loadAiSales = async function () {
	if (!window.__aiSalesRefreshBound) {
		window.__aiSalesRefreshBound = true;
		// Qualification history lazy load: one delegated
		// capture listener (toggle does not reliably
		// bubble), so re-rendered cards keep working.
		document.addEventListener('toggle', (event) => {
			const details = event.target;
			if (
				details
				&& details.matches
				&& details.matches('[data-qualification-history]')
				&& details.open
			) {
				loadQualificationHistory(details);
			}
		}, true);
		document.addEventListener(
			'ai-sales-refresh-conversation', (event) => {
				const conversationId = Number(event.detail?.conversation_id);
				if (!conversationId) return;
				const ctx = window.__aiSalesContexts?.[conversationId];
				if (ctx) loadSalesMessages(ctx.conversationId, ctx.salesCompanyId, ctx.salesContactId);
			});

		// Operational status (E.6): one listener for
		// the whole page, bursts coalesced into a
		// single refresh per affected conversation,
		// and only conversations already rendered on
		// screen are refreshed. Draft editing is
		// protected inside loadSalesMessages().
		const pendingOperational = new Set();
		let operationalTimer = null;
		window.addEventListener(
			'ai-sales:operational', (event) => {
				const conversationId = Number(
					event.detail?.conversation_id
				);
				if (!conversationId) return;
				if (!window.__aiSalesContexts?.[
					conversationId
				]) return;
				if (!document.getElementById(
					`ai-sales-messages-${conversationId}`
				)) return;

				pendingOperational.add(conversationId);
				clearTimeout(operationalTimer);
				operationalTimer = setTimeout(() => {
					const ids = [...pendingOperational];
					pendingOperational.clear();
					ids.forEach(id => {
						const ctx =
							window.__aiSalesContexts?.[id];
						if (ctx) {
							loadSalesMessages(
								ctx.conversationId,
								ctx.salesCompanyId,
								ctx.salesContactId
							);
						}
					});
				}, 250);
			});

		// After a WebSocket reconnect, resync the
		// conversation currently on screen: events
		// missed while disconnected are recovered
		// from the endpoint, not replayed.
		window.addEventListener(
			'ai-sales:resync', () => {
				Object.values(window.__aiSalesContexts || {}).forEach(ctx =>
					loadSalesMessages(ctx.conversationId, ctx.salesCompanyId, ctx.salesContactId));
			});
	}
	const companyContainer = document.getElementById('ai-sales-company-list');
	const searchCompanyField = document.getElementById('searchSalesCompanyField');

	const companyDetails = document.getElementById('ai-sales-details');
	const openProspectSearchBtn = document.getElementById('openProspectSearchBtn');

	if (!companyContainer) return;


	let selectedCompanyId = null;

	window.refreshAiSalesCurrentCompany = async () => {
		if (!companyContainer.isConnected) return;

		if (selectedCompanyId) {
			await refreshCompanyDetails(selectedCompanyId);
		}

		await window.refreshAiSalesUnread?.();
	};


	// Evita insertar directamente texto externo sin escapar
	function escapeHtml(value) {
		return String(value ?? '')
			.replaceAll('&', '&amp;')
			.replaceAll('<', '&lt;')
			.replaceAll('>', '&gt;')
			.replaceAll('"', '&quot;')
			.replaceAll("'", '&#039;');
	}

	const salesContactsCache = new Map();

	// Companies with a research request in flight in
	// this view; a second click cannot start another.
	const researchInFlight = new Set();

	let activeDiscoveryJobId = null;
	let discoveryPollingPromise = null;
	let discoverySubmitting = false;
	let prospectSearchContext = {
		market: null,
		language: null
	};

	async function getSalesContacts(salesCompanyId) {
		const companyId = Number(salesCompanyId);

		if (!salesContactsCache.has(companyId)) {
			const request = (async () => {
				const response = await fetch(
					`api/get_sales_contacts.php?sales_company_id=${companyId}`,
					{
						method: 'GET',
						headers: {
							'Accept': 'application/json'
						}
					}
				);

				if (!response.ok) {
					throw new Error(
						researchTr('could_not_load_contacts', 'Could not load sales contacts.')
					);
				}

				const data = await response.json();

				if (
					!data.success ||
					!Array.isArray(data.data)
				) {
					throw new Error(
						data.message ||
						researchTr('invalid_contacts_response', 'Invalid sales contacts response.')
					);
				}

				return data.data;
			})();

			salesContactsCache.set(
				companyId,
				request
			);
		}

		try {
			return await salesContactsCache.get(companyId);

		} catch (error) {
			salesContactsCache.delete(companyId);
			throw error;
		}
	}

	function getBubbleClass(value) {
		const status =
			String(value ?? '')
				.trim()
				.toUpperCase();

		switch (status) {

			// Success
			case 'SENT':
			case 'DELIVERED':
			case 'COMPLETED':
			case 'RECEIVED':
			case 'INTERESTED':
			case 'WON':
			case 'INBOUND':
				return 'bubble bubble-success';


			// Warning / waiting
			case 'WAITING_REPLY':
			case 'PENDING':
			case 'PROCESSING':
			case 'SENDING':
			case 'PENDING_APPROVAL':
			case 'RESEARCHING':
			case 'NEGOTIATION':
				return 'bubble bubble-warning';


			// Error / negative
			case 'FAILED':
			case 'SEND_UNCERTAIN':
			case 'LOST':
				return 'bubble bubble-danger';


			// Active / information
			case 'CONTACTED':
			case 'APPROVED':
			case 'OPEN':
			case 'REPLIED':
			case 'DEMO':
			case 'EMAIL':
			case 'OUTBOUND':
				return 'bubble bubble-info';


			// Neutral
			case 'NEW':
			case 'DRAFT':
			case 'CLOSED':
			default:
				return 'bubble bubble-neutral';
		}
	}


	function renderProspectSearch() {
		if (!companyDetails) {
			return;
		}


		companyDetails.innerHTML = `
			<div class="ai-sales-prospecting">
				<div class="ai-sales-prospecting-header">
					<div>
						<h2>${escapeHtml(researchTr('find_prospects', 'Find prospects'))}</h2>

						<p>${escapeHtml(researchTr('prospect_intro', 'Search for companies that could benefit from AllStockControl.'))}</p>
					</div>

					<div class="bubble bubble-info">
						${escapeHtml(researchTr('ai_prospecting', 'AI Prospecting'))}
					</div>
				</div>


				<form
					id="ai-sales-prospect-form"
					class="ai-sales-prospect-form"
				>
					<div class="ai-sales-prospect-grid">

						<div class="ai-sales-prospect-field">
							<label for="prospectMarket">
								${escapeHtml(researchTr('market_label', 'Market'))}
							</label>

							<select
								id="prospectMarket"
								class="form-input-style"
							>
								<option value="LATAM">
									${escapeHtml(researchTr('market_latam', 'LATAM'))}
								</option>

								<option value="SWEDEN">
									${escapeHtml(researchTr('market_sweden', 'SWEDEN'))}
								</option>

								<option value="OTHER">
									${escapeHtml(researchTr('market_other', 'OTHER'))}
								</option>
							</select>
						</div>


						<div class="ai-sales-prospect-field">
							<label for="prospectCountry">
								${escapeHtml(researchTr('field_country', 'Country'))}
							</label>

							<input
								type="text"
								id="prospectCountry"
								class="form-input-style"
								placeholder="${escapeHtml(researchTr('country_placeholder', 'Dominican Republic'))}"
								required
							>
						</div>


						<div class="ai-sales-prospect-field">
							<label for="prospectCity">
								${escapeHtml(researchTr('field_city', 'City'))}
							</label>

							<input
								type="text"
								id="prospectCity"
								class="form-input-style"
								placeholder="${escapeHtml(researchTr('city_placeholder', 'Santo Domingo'))}"
							>
						</div>


						<div class="ai-sales-prospect-field">
							<label for="prospectIndustry">
								${escapeHtml(researchTr('field_industry', 'Industry'))}
							</label>

							<input
								type="text"
								id="prospectIndustry"
								class="form-input-style"
								placeholder="${escapeHtml(researchTr('industry_placeholder', 'Logistics'))}"
								required
							>
						</div>


						<div class="ai-sales-prospect-field">
							<label for="prospectLanguage">
								${escapeHtml(researchTr('field_language', 'Language'))}
							</label>

							<select class="form-input-style" id="prospectLanguage">
								<option value="">
									${escapeHtml(researchTr('language_automatic', 'Automatic'))}
								</option>

								<option value="en">
									${escapeHtml(researchTr('language_english', 'English'))}
								</option>

								<option value="es">
									${escapeHtml(researchTr('language_spanish', 'Spanish'))}
								</option>

								<option value="sv">
									${escapeHtml(researchTr('language_swedish', 'Swedish'))}
								</option>
							</select>
						</div>


						<div class="ai-sales-prospect-field">
							<label for="prospectLimit">
								${escapeHtml(researchTr('results_label', 'Results'))}
							</label>

							<select class="form-input-style" id="prospectLimit">
								<option value="5">
									5
								</option>

								<option value="10">
									10
								</option>

								<option value="15">
									15
								</option>

								<option value="20">
									20
								</option>
							</select>
						</div>

					</div>


					<div class="ai-sales-prospect-suggestion">
						<h3>
							${escapeHtml(researchTr('optional_suggestion', 'Optional company suggestion'))}
						</h3>

						<p>
							${escapeHtml(researchTr('optional_suggestion_hint', 'Suggest a company that should also be checked independently.'))}
						</p>


						<div class="ai-sales-prospect-grid">

							<div class="ai-sales-prospect-field">
								<label for="prospectSuggestionName">
									${escapeHtml(researchTr('company_name_label', 'Company name'))}
								</label>

								<input
									type="text"
									id="prospectSuggestionName"
									class="form-input-style"
									placeholder="DSV"
								>
							</div>


							<div class="ai-sales-prospect-field">
								<label for="prospectSuggestionWebsite">
									${escapeHtml(researchTr('website_label', 'Website'))}
								</label>

								<input
									type="text"
									id="prospectSuggestionWebsite"
									class="form-input-style"
									placeholder="https://www.dsv.com"
								>
							</div>


							<div class="ai-sales-prospect-field">
								<label for="prospectSuggestionCountry">
									${escapeHtml(researchTr('field_country', 'Country'))}
								</label>

								<input
									type="text"
									id="prospectSuggestionCountry"
									class="form-input-style"
									placeholder="${escapeHtml(researchTr('country_placeholder', 'Dominican Republic'))}"
								>
							</div>

						</div>
					</div>


					<div class="ai-sales-prospect-actions">
						<button
							type="submit"
							id="searchProspectsBtn"
							class="button-style-agree"
						>
							${escapeHtml(researchTr('search_prospects', 'Search prospects'))}
						</button>
					</div>
				</form>


				<div
					id="ai-sales-prospect-results"
					class="ai-sales-prospect-results"
				>
				</div>

			</div>
		`;


		const form =
			document.getElementById(
				'ai-sales-prospect-form'
			);

		form?.addEventListener(
			'submit',
			searchProspects
		);
		recoverDiscoveryJob();
	}


	function discoveryStorage() {
		try {
			return window.sessionStorage;
		} catch {
			return null;
		}
	}

	function readDiscoveryState() {
		try {
			return JSON.parse(
				discoveryStorage()
					?.getItem('aiSalesDiscoveryJob') || 'null'
			);
		} catch {
			return null;
		}
	}

	function saveDiscoveryState(state) {
		activeDiscoveryJobId = state?.jobId || null;
		if (state) {
			discoveryStorage()?.setItem(
				'aiSalesDiscoveryJob',
				JSON.stringify(state)
			);
		} else {
			discoveryStorage()
				?.removeItem('aiSalesDiscoveryJob');
		}
	}

	function clearDiscoveryJob() {
		saveDiscoveryState(null);
	}

	function discoveryDelay(milliseconds) {
		return new Promise(
			resolve => setTimeout(resolve, milliseconds)
		);
	}

	async function fetchDiscoveryJson(url, options, timeoutMs) {
		const controller = new AbortController();
		const timer = setTimeout(
			() => controller.abort(),
			timeoutMs
		);
		try {
			const response = await fetch(url, {
				...options,
				credentials: 'same-origin',
				signal: controller.signal
			});
			const data = await response.json().catch(() => null);
			return { response, data };
		} finally {
			clearTimeout(timer);
		}
	}

	function discoveryElements() {
		return {
			resultsContainer: document.getElementById(
				'ai-sales-prospect-results'
			),
			button: document.getElementById(
				'searchProspectsBtn'
			)
		};
	}

	function showDiscoveryError(message) {
		const { resultsContainer, button } =
			discoveryElements();
		if (resultsContainer) {
			resultsContainer.innerHTML = `
				<div class="ai-sales-prospect-error">
					<strong>${escapeHtml(researchTr('could_not_search_prospects', 'Could not search prospects.'))}</strong>
					<p>${escapeHtml(message)}</p>
				</div>
			`;
		}
		if (button) {
			button.disabled = false;
			button.textContent = researchTr('search_prospects', 'Search prospects');
		}
	}

	async function pollDiscoveryJob(jobId) {
		if (
			discoveryPollingPromise &&
			activeDiscoveryJobId === jobId
		) {
			return discoveryPollingPromise;
		}
		activeDiscoveryJobId = jobId;
		discoveryPollingPromise = (async () => {
			let temporaryErrors = 0;
			while (true) {
				const { resultsContainer, button } =
					discoveryElements();
				if (button) {
					button.disabled = true;
					button.textContent = researchTr('searching', 'Searching...');
				}
				let result;
				try {
					result = await fetchDiscoveryJson(
						'api/get_sales_discovery_status.php' +
							`?job_id=${encodeURIComponent(jobId)}`,
						{
							headers: {
								'Accept': 'application/json'
							}
						},
						window.__AI_SALES_FETCH_TIMEOUT_MS ||
							10000
					);
				} catch (networkError) {
					temporaryErrors++;
					if (resultsContainer) {
						resultsContainer.innerHTML = `
							<div class="ai-sales-prospect-loading">
								<div>
									<p>${escapeHtml(researchTr('discovery_connection_retry', 'Connection interrupted. Retrying prospect search status...'))}</p>
								</div>
							</div>
						`;
					}
					await discoveryDelay(
						window.__AI_SALES_POLL_MS || 3000
					);
					continue;
				}
				const { response, data } = result;
				if (!response.ok || !data?.success) {
					if (response.status >= 500) {
						temporaryErrors++;
						await discoveryDelay(
							window.__AI_SALES_POLL_MS || 3000
						);
						continue;
					}
					if (response.status === 404) {
						clearDiscoveryJob();
					}
					// 401/403 keep the saved job so polling can
					// resume after signing in again / reopening.
					throw new Error(
						response.status === 401
							? researchTr('discovery_session_expired', 'Your session has expired. Sign in again to resume the prospect search.')
							: data?.message ||
								researchTr('discovery_status_failed', 'Could not check prospect search.')
					);
				}
				temporaryErrors = 0;
				const job = data.data || {};
				if (job.status === 'COMPLETED') {
					if (!Array.isArray(job.companies)) {
						throw new Error(
							researchTr('discovery_invalid_response', 'Invalid company discovery response.')
						);
					}
					const saved = readDiscoveryState() || {};
					prospectSearchContext =
						saved.context || prospectSearchContext;
					// Persist completed results so closing and
					// reopening the interface can render them
					// again without a new search.
					saveDiscoveryState({
						...saved,
						jobId,
						context: prospectSearchContext,
						completedCompanies: job.companies
					});
					renderProspectResults(job.companies);
					return;
				}
				if (job.status === 'FAILED') {
					clearDiscoveryJob();
					throw new Error(
						job.error ||
						researchTr('discovery_failed', 'Prospect discovery failed. Please try a new search.')
					);
				}
				if (resultsContainer) {
					const message =
						job.status === 'PROCESSING'
							? researchTr('discovery_processing', 'AI is searching and analyzing companies...')
							: researchTr('discovery_queued', 'Prospect search queued...');
					resultsContainer.innerHTML = `
						<div class="ai-sales-prospect-loading">
							<div><p>${escapeHtml(message)}</p></div>
						</div>
					`;
				}
				await discoveryDelay(
					window.__AI_SALES_POLL_MS || 3000
				);
			}
		})();
		try {
			await discoveryPollingPromise;
		} catch (error) {
			showDiscoveryError(
				error.message || researchTr('unknown_error', 'Unknown error.')
			);
		} finally {
			discoveryPollingPromise = null;
			const { button } = discoveryElements();
			if (button && !discoverySubmitting) {
				button.disabled = false;
				button.textContent = researchTr('search_prospects', 'Search prospects');
			}
		}
	}

	async function submitDiscoveryRequest(state) {
		// Persist key + payload before POST: if the 202 is
		// lost, a retry reuses exactly the same request.
		saveDiscoveryState(state);
		let result;
		try {
			result = await fetchDiscoveryJson(
				'api/discover_sales_companies.php',
				{
					method: 'POST',
					headers: {
						'Accept': 'application/json',
						'Content-Type': 'application/json'
					},
					body: JSON.stringify({
						...state.payload,
						idempotency_key: state.requestKey
					})
				},
				window.__AI_SALES_FETCH_TIMEOUT_MS || 15000
			);
		} catch (networkError) {
			throw new Error(
researchTr('discovery_queue_connection_failed', 'Connection failed while queueing prospect search. Submit again to safely resume the same request.')
			);
		}
		const { response, data } = result;
		if (
			!response.ok ||
			!data?.success ||
			!data.data?.job_id
		) {
			if (response.status === 400 ||
				response.status === 409) {
				clearDiscoveryJob();
			}
			throw new Error(
				data?.success === false &&
				response.status < 500
					? data.message ||
						researchTr('discovery_queue_failed', 'Could not queue prospect search.')
					: researchTr('discovery_queue_failed_http', 'Could not queue prospect search (HTTP {status}). Submit again to safely resume the same request.').replace('{status}', response.status)
			);
		}
		state.jobId = data.data.job_id;
		saveDiscoveryState(state);
		await pollDiscoveryJob(state.jobId);
	}

	function recoverDiscoveryJob() {
		const saved = readDiscoveryState();
		if (!saved) {
			return;
		}
		prospectSearchContext =
			saved.context || prospectSearchContext;
		if (Array.isArray(saved.completedCompanies)) {
			renderProspectResults(
				saved.completedCompanies
			);
		} else if (saved.jobId) {
			pollDiscoveryJob(saved.jobId);
		} else if (saved.requestKey && saved.payload) {
			if (discoverySubmitting) {
				return;
			}
			discoverySubmitting = true;
			submitDiscoveryRequest(saved)
				.catch(error => {
					showDiscoveryError(
						error.message || researchTr('unknown_error', 'Unknown error.')
					);
				})
				.finally(() => {
					discoverySubmitting = false;
				});
		}
	}

	async function searchProspects(
		event
	) {
		event.preventDefault();


		const resultsContainer =
			document.getElementById(
				'ai-sales-prospect-results'
			);

		const button =
			document.getElementById(
				'searchProspectsBtn'
			);

		if (
			!resultsContainer ||
			!button
		) {
			return;
		}


		if (discoverySubmitting || discoveryPollingPromise) {
			return;
		}
		const savedDiscovery = readDiscoveryState();
		if (savedDiscovery?.jobId &&
			!Array.isArray(
				savedDiscovery.completedCompanies
			)) {
			prospectSearchContext =
				savedDiscovery.context ||
				prospectSearchContext;
			pollDiscoveryJob(savedDiscovery.jobId);
			return;
		}

		const market =
			document.getElementById(
				'prospectMarket'
			)?.value.trim() || '';

		const country =
			document.getElementById(
				'prospectCountry'
			)?.value.trim() || '';

		const city =
			document.getElementById(
				'prospectCity'
			)?.value.trim() || '';

		const industry =
			document.getElementById(
				'prospectIndustry'
			)?.value.trim() || '';

		const language =
			document.getElementById(
				'prospectLanguage'
			)?.value || '';

		const limit =
			Number(
				document.getElementById(
					'prospectLimit'
				)?.value || 5
			);


		const suggestionName =
			document.getElementById(
				'prospectSuggestionName'
			)?.value.trim() || '';

		const suggestionWebsite =
			document.getElementById(
				'prospectSuggestionWebsite'
			)?.value.trim() || '';

		const suggestionCountry =
			document.getElementById(
				'prospectSuggestionCountry'
			)?.value.trim() || '';


		if (
			country === '' ||
			industry === ''
		) {
			alert(
				researchTr('country_industry_required', 'Country and industry are required.')
			);

			return;
		}


		const search = {
			search_id:
				`ui-${Date.now()}`,

			market:
				market || null,

			country:
				country,

			city:
				city || null,

			industry:
				industry,

			language:
				language || null,

			limit:
				limit
		};


		const suggestions = [];

		if (suggestionName !== '') {
			suggestions.push(
				{
					name:
						suggestionName,

					website:
						suggestionWebsite || null,

					country:
						suggestionCountry || null
				}
			);
		}


		const originalText =
			button.textContent;

		button.disabled = true;
		button.textContent =
			researchTr('searching', 'Searching...');


		resultsContainer.innerHTML = `
			<div class="ai-sales-prospect-loading">
				<div class="ai-sales-empty-loading-icon">
					<img
						src="images/sys-img/loading2.gif"
						alt="AI Sales"
						width="100"
						height="100"
					>
				</div>

				<div>
					<p>${escapeHtml(researchTr('discovery_processing', 'AI is searching and analyzing companies...'))}</p>
				</div>
			</div>
		`;

		// TEMPORARY:
		// Keep loading state visible while redesigning.
		// return;

		// Retrying a lost 202 must keep the original
		// search context, not whatever the form shows now.
		if (savedDiscovery?.requestKey &&
			savedDiscovery?.payload &&
			!Array.isArray(
				savedDiscovery.completedCompanies
			)) {
			prospectSearchContext =
				savedDiscovery.context ||
				prospectSearchContext;
		} else {
			prospectSearchContext = {
				market:
					market || null,

				language:
					language || null
			};
		}


		discoverySubmitting = true;
		try {
			let state = savedDiscovery;
			if (!state?.requestKey || !state?.payload ||
				Array.isArray(state.completedCompanies)) {
				const requestKey = (
					window.crypto?.randomUUID?.() ||
					`ui-${Date.now()}-` +
					Math.random().toString(16).slice(2)
				).replaceAll('-', '').slice(0, 64);
				state = {
					requestKey,
					payload: {
						searches: [search],
						suggestions
					},
					context: prospectSearchContext,
					jobId: null
				};
			}
			await submitDiscoveryRequest(state);
		} catch (error) {
			console.error(
				'Error discovering companies:',
				error
			);

			resultsContainer.innerHTML = `
				<div class="ai-sales-prospect-error">
					<strong>${escapeHtml(researchTr('could_not_search_prospects', 'Could not search prospects.'))}</strong>

					<p>
						${escapeHtml(
							error.message ||
							researchTr('unknown_error', 'Unknown error.')
						)}
					</p>
				</div>
			`;

		} finally {
			discoverySubmitting = false;
			button.disabled = false;
			button.textContent = originalText;
		}
	}


	function renderProspectResults(
		companies
	) {
		const resultsContainer =
			document.getElementById(
				'ai-sales-prospect-results'
			);

		if (!resultsContainer) {
			return;
		}


		if (companies.length === 0) {
			resultsContainer.innerHTML = `
				<div class="ai-sales-prospect-empty">
					<h3>${escapeHtml(researchTr('no_prospects_found', 'No prospects found'))}</h3>

					<p>${escapeHtml(researchTr('no_prospects_hint', 'Try changing the country, city or industry.'))}</p>
				</div>
			`;

			return;
		}


		resultsContainer.innerHTML = `
			<div class="ai-sales-prospect-results-header">
				<div>
					<h3>
						${escapeHtml(researchTr('prospects_found', 'Prospects found'))}
					</h3>

					<p>${escapeHtml(researchTr('companies_found', '{count} companies found.').replace('{count}', companies.length))}</p>
				</div>

				<div class="bubble bubble-success">
					${escapeHtml(researchTr('results_count', '{count} results').replace('{count}', companies.length))}
				</div>
			</div>


			<div class="ai-sales-prospect-list">

				${companies.map(
					(company, index) => `
						<div class="ai-sales-prospect-card">

							<div class="ai-sales-prospect-card-header">

								<div>
									<h3>
										${escapeHtml(
											company.name ||
											researchTr('unknown_company', 'Unknown company')
										)}
									</h3>

									<div class="ai-sales-company-meta">

										${
											company.industry
												? `
													<span>
														${escapeHtml(
															company.industry
														)}
													</span>
												`
												: ''
										}

										${
											company.country
												? `
													<span>
														${escapeHtml(
															company.country
														)}
													</span>
												`
												: ''
										}

										${
											company.city
												? `
													<span>
														${escapeHtml(
															company.city
														)}
													</span>
												`
												: ''
										}

									</div>
								</div>


								<div class="ai-sales-prospect-badges">

									<div class="bubble bubble-info">
										${escapeHtml(
											aiSalesEnumLabel('source_type_', company.source_type || 'DISCOVERY')
										)}
									</div>

									${
										company.suggested_by_user
											? `
												<div class="bubble bubble-warning">
													${escapeHtml(researchTr('suggested', 'Suggested'))}
												</div>
											`
											: ''
									}

								</div>

							</div>


							${
								company.source_text
									? `
										<p class="ai-sales-prospect-description">
											${escapeHtml(
												company.source_text
											)}
										</p>
									`
									: ''
							}


							<div class="ai-sales-prospect-links">

								${
									company.website
										? `
											<a
												href="${escapeHtml(
													company.website
												)}"
												target="_blank"
												rel="noopener noreferrer"
											>
												${escapeHtml(researchTr('website_label', 'Website'))}
											</a>
										`
										: ''
								}


								${
									company.source_url
										? `
											<a
												href="${escapeHtml(
													company.source_url
												)}"
												target="_blank"
												rel="noopener noreferrer"
											>
												${escapeHtml(researchTr('source_label', 'Source'))}
											</a>
										`
										: ''
								}

								<button
									type="button"
									class="button-style-agree ai-sales-add-prospect-btn"
									data-prospect-index="${index}"
								>
									${escapeHtml(researchTr('add_prospect', 'Add prospect'))}
								</button>

							</div>

						</div>
					`
				).join('')}

			</div>
		`;

		const addProspectButtons =
			resultsContainer.querySelectorAll(
				'.ai-sales-add-prospect-btn'
			);

		addProspectButtons.forEach(
			button => {
				button.addEventListener(
					'click',
					async () => {
						const index =
							Number(
								button.dataset.prospectIndex
							);

						const company =
							companies[index];

						if (!company) {
							return;
						}

						await addProspect(
							company,
							button
						);
					}
				);
			}
		);
	}


	async function qualifyProspect(
		salesCompanyId
	) {
		const response =
			await fetch(
				'api/qualify_sales_company.php',
				{
					method: 'POST',

					headers: {
						'Accept':
							'application/json',

						'Content-Type':
							'application/json'
					},

					body:
						JSON.stringify(
							{
								sales_company_id:
									salesCompanyId
							}
						)
				}
			);


		const responseText =
			await response.text();


		let data;


		try {
			data =
				JSON.parse(
					responseText
				);

		} catch (error) {
			throw new Error(
				researchTr('server_http_error', 'Server returned HTTP {status} instead of JSON.').replace('{status}', response.status)
			);
		}


		if (
			!response.ok ||
			!data.success
		) {
			throw new Error(
				data.message ||
					researchTr('could_not_qualify_company', 'Could not qualify company.')
			);
		}


		return data.data;
	}


	async function researchProspect(
		salesCompanyId,
		researchOnly = false
	) {
		const response =
			await fetch(
				'api/research_sales_company.php',
				{
					method: 'POST',

					headers: {
						'Accept':
							'application/json',

						'Content-Type':
							'application/json'
					},

					body:
						JSON.stringify(
							{
								sales_company_id:
									salesCompanyId,

								research_only:
									researchOnly === true
							}
						)
				}
			);


		const responseText =
			await response.text();


		let data;


		try {
			data =
				JSON.parse(
					responseText
				);

		} catch (error) {
			throw new Error(
				researchTr('server_http_error', 'Server returned HTTP {status} instead of JSON.').replace('{status}', response.status)
			);
		}


		if (
			!response.ok ||
			!data.success
		) {
			throw new Error(
				data.message ||
					researchTr('could_not_research_company', 'Could not research company.')
			);
		}


		return data.data;
	}


	// ---- Asynchronous research-only re-run/retry ----
	// Re-runs are queued server-side (HTTP 202) and polled;
	// disconnecting or refreshing does not cancel them.
	// Browser state is kept per company in sessionStorage
	// bound to the authenticated user id BEFORE the enqueue
	// POST (verified fresh from the server, never taken
	// from page state), and every status read is scoped to
	// the authenticated owner server-side. A lost 202 is
	// therefore only ever resubmitted by the same account:
	// after a logout/login as someone else the saved state
	// is cleared without resubmitting it, polling it or
	// showing any of its status/diagnostics. Unbound legacy
	// state (saved before this binding existed) is likewise
	// never resubmitted; recovery falls back to the
	// owner-scoped latest-job lookup.
	const researchPolling = new Map();

	function researchJobStorage() {
		try {
			return window.sessionStorage;
		} catch {
			return null;
		}
	}

	function readResearchJobStates() {
		try {
			const parsed = JSON.parse(
				researchJobStorage()
					?.getItem('aiSalesResearchJobs') || '{}'
			);
			return parsed &&
				typeof parsed === 'object' &&
				!Array.isArray(parsed)
				? parsed
				: {};
		} catch {
			return {};
		}
	}

	function readResearchJobState(salesCompanyId) {
		const state =
			readResearchJobStates()[String(salesCompanyId)];
		return state && typeof state === 'object'
			? state
			: null;
	}

	function saveResearchJobState(salesCompanyId, state) {
		const states = readResearchJobStates();
		if (state) {
			states[String(salesCompanyId)] = state;
		} else {
			delete states[String(salesCompanyId)];
		}
		try {
			researchJobStorage()?.setItem(
				'aiSalesResearchJobs',
				JSON.stringify(states)
			);
		} catch {
			// Storage unavailable: polling still works for
			// this view; refresh recovery falls back to the
			// latest-job lookup by company.
		}
	}

	function newResearchRequestKey() {
		const uuid =
			window.crypto?.randomUUID?.() ||
			`${Date.now()}-${Math.random()
				.toString(36)
				.slice(2, 12)}`;
		return `research-${uuid}`.slice(0, 64);
	}

	// Small inline icons (stroke=currentColor, decorative:
	// every icon sits next to a text label or an aria-label).
	function researchIcon(name) {
		const paths = {
			building:
				'<rect x="4" y="3" width="11" height="18" rx="1.5"></rect>' +
				'<path d="M15 9h4a1 1 0 0 1 1 1v11"></path>' +
				'<path d="M8 7h1M12 7h1M8 11h1M12 11h1M8 15h1M12 15h1"></path>' +
				'<path d="M9 21v-3h2v3"></path>',
			check: '<path d="M20 6 9 17l-5-5"></path>',
			inferred:
				'<path d="M4 14c2.5-4 5.5-4 8 0s5.5 4 8 0"></path>',
			unknown:
				'<path d="M9.5 9a2.5 2.5 0 1 1 3.4 2.3c-.8.3-.9 1-.9 1.7"></path>' +
				'<path d="M12 17h.01"></path>',
			warning:
				'<path d="M12 3 2.5 20h19L12 3z"></path>' +
				'<path d="M12 10v4M12 17h.01"></path>',
			external:
				'<path d="M14 4h6v6"></path>' +
				'<path d="M20 4 11 13"></path>' +
				'<path d="M20 14v5a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V5a1 1 0 0 1 1-1h5"></path>',
			link:
				'<path d="M10 13a5 5 0 0 0 7.1 0l2-2a5 5 0 0 0-7.1-7.1l-1.1 1.1"></path>' +
				'<path d="M14 11a5 5 0 0 0-7.1 0l-2 2a5 5 0 0 0 7.1 7.1l1.1-1.1"></path>',
			refresh:
				'<path d="M21 12a9 9 0 1 1-2.6-6.4"></path>' +
				'<path d="M21 3v6h-6"></path>',
			pencil:
				'<path d="M17 3a2.8 2.8 0 1 1 4 4L8 20l-5 1 1-5L17 3z"></path>',
			clock:
				'<circle cx="12" cy="12" r="9"></circle>' +
				'<path d="M12 7v5l3 2"></path>'
		};
		return `<svg class="ai-sales-research-icon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">${paths[name] || paths.unknown}</svg>`;
	}

	// Normalized key for de-duplicating warnings, claims
	// and unknowns that repeat across sections.
	function researchDedupeKey(value) {
		return String(value ?? '')
			.normalize('NFKD')
			.replace(/[\u0300-\u036f]/g, '')
			.toLowerCase()
			.replace(/[^a-z0-9]+/g, ' ')
			.trim();
	}

	// ---- Canonical research view model ----
	// PHP (SalesResearchViewModel) is the single source of
	// truth for identity state, claim grouping, source
	// uniqueness and qualification staleness.  This layer
	// only renders that contract: it never reclassifies
	// fields, promotes claims, prunes unknowns or
	// de-duplicates evidence.  Rows without a view model
	// (legacy payloads) render their stored identity_fields
	// and claims verbatim, without reinterpretation.
	function researchViewModel(company) {
		const vm = company && company.research_view_model;
		if (vm && typeof vm === 'object' && !Array.isArray(vm)) {
			return vm;
		}
		const evidence = parseResearchEvidence(company || {});
		// Legacy rows: resolve positional source_indexes
		// verbatim against this attempt's evidence list.
		const indexUrls = (evidence.evidence || []).map(
			entry => entry && (entry.url || entry.source_url)
		);
		const entryUrls = entry => [
			...(Array.isArray(entry.source_urls)
				? entry.source_urls : []),
			...(Array.isArray(entry.source_indexes)
				? entry.source_indexes
					.map(index => indexUrls[index])
					.filter(Boolean)
				: [])
		];
		const grouped = { verified: [], inferred: [], unknown: [] };
		evidence.claims.forEach(claim => {
			if (!claim || typeof claim !== 'object') return;
			const status = grouped[claim.status] ? claim.status : 'unknown';
			grouped[status].push({
				field: claim.field || 'general',
				text: String(claim.text || ''),
				status,
				strength: claim.strength || status,
				source_ids: [],
				source_urls: entryUrls(claim),
				attempt: 'last_successful',
				origin: 'research'
			});
		});
		return {
			profile: {},
			last_successful_research: company?.researched_at
				? { researched_at: company.researched_at }
				: null,
			fields: evidence.identity_fields.map(entry => ({
				field: entry.field,
				value: entry.value ?? null,
				state: entry.state || entry.status || 'unknown',
				strength: entry.strength || 'unknown',
				source_ids: [],
				source_urls: entryUrls(entry),
				attempt: entry.strength === 'manual'
					? 'manual' : 'last_successful',
				origin: entry.strength === 'manual'
					? 'manual' : 'research'
			})),
			claims: grouped,
			sources: evidence.evidence
				.filter(entry => entry && (entry.url || entry.source_url))
				.map((entry, index) => ({
					id: 'src-' + (index + 1),
					url: entry.url || entry.source_url,
					title: entry.title || null,
					source_type: entry.source_type || null,
					page_kind: entry.page_kind || null,
					corroborated: entry.corroborated ?? null
				})),
			latest_attempt: evidence.latest_attempt ? {
				status: evidence.latest_attempt.outcome
					|| evidence.latest_attempt.status
					|| 'INSUFFICIENT_EVIDENCE',
				succeeded: false,
				attempted_at: evidence.latest_attempt.attempted_at || null,
				fields: [],
				claims: { verified: [], inferred: [], unknown: [] },
				unknowns: Array.isArray(evidence.latest_attempt.unknowns)
					? evidence.latest_attempt.unknowns : []
			} : null,
			qualification: {
				score: company?.qualification_score ?? null,
				stale: company?.qualification_stale === true,
				latest_research_at: company?.latest_research_at || null
			},
			diagnostics: []
		};
	}

	function researchSourceById(company) {
		const byId = new Map();
		(researchViewModel(company).sources || []).forEach(source => {
			if (source && source.id) byId.set(source.id, source);
		});
		return byId;
	}

	// Source URLs for a claim/field, resolved through the
	// canonical registry (source_ids) with a verbatim
	// fallback for legacy rows.
	function researchEntrySourceUrls(company, entry) {
		const byId = researchSourceById(company);
		const urls = (entry.source_ids || [])
			.map(id => byId.get(id)?.url)
			.filter(Boolean);
		return urls.length > 0 ? urls : (entry.source_urls || []);
	}

	// Canonical staleness verdict from the PHP view model
	// (snapshot/model/inputs). Rendered verbatim: the UI
	// never reinterprets staleness from research status,
	// timestamps or score presence.
	function qualificationStaleness(company) {
		const qualification =
			researchViewModel(company).qualification || {};
		return {
			// Canonical verdict, shown only when a
			// historical score exists to be stale.
			stale: qualification.stale === true
				&& (qualification.historical != null
					|| qualification.score != null),
			reasonCode: qualification.stale_reason_code || null,
			latest: qualification.latest_research_at
				|| company.latest_research_at
				|| null
		};
	}

	function formatResearchDuration(key, value) {
		const number = Number(value);
		if (!Number.isFinite(number)) {
			return '';
		}
		if (/_ms$|duration|elapsed/i.test(key)) {
			// Diagnostics keys ending in _ms (or naming a
			// duration) are milliseconds; keep the raw
			// counter and add a readable equivalent.
			if (number >= 1000) {
				return ` (${(number / 1000).toFixed(1)} s)`;
			}
			return '';
		}
		if (/_seconds$|_secs$/i.test(key) && number >= 60) {
			return ` (${(number / 60).toFixed(1)} min)`;
		}
		return '';
	}

	// Diagnostic codes are machine identifiers, never user
	// text: map each known code (and known code families)
	// to a localized, understandable message. The raw code
	// is shown only inside the expanded technical details.
	// Unknown codes get a localized generic message and
	// keep the server message in the technical details, so
	// no information is lost and the UI never mixes an
	// English server sentence into an ES/SV card.
	const RESEARCH_DIAGNOSTIC_ALIASES = {
		official_website_not_found: 'diag_no_official_website',
		official_website_timeout:
			'diag_official_retrieval_timeout',
		claims_rejected: 'diag_analysis_rejected',
		ai_name_rejected: 'diag_name_mismatch',
		ssl_failed: 'diag_tls_failed',
		certificate_failed: 'diag_tls_failed',
		robots_disallowed_path: 'diag_robots_disallowed',
		total_byte_budget_exceeded: 'diag_budget_exceeded',
		total_text_budget_exceeded: 'diag_budget_exceeded',
		response_headers_too_large: 'diag_response_too_large',
		unsupported_content_encoding:
			'diag_unsupported_content',
		unsupported_scheme: 'diag_unsupported_content',
		redirect_loop: 'diag_redirect_problem',
		too_many_redirects: 'diag_redirect_problem',
		insecure_redirect: 'diag_redirect_problem',
		blocked_host: 'diag_blocked_source',
		host_not_allowed: 'diag_blocked_source',
		non_public_address: 'diag_blocked_source',
		invalid_host: 'diag_invalid_address',
		invalid_url: 'diag_invalid_address',
		non_standard_port_not_allowed: 'diag_invalid_address',
		url_credentials_not_allowed: 'diag_invalid_address'
	};

	function researchDiagnosticMessage(code) {
		const normalized = String(code || '')
			.trim()
			.toLowerCase();
		if (!normalized) {
			return null;
		}
		const httpMatch = normalized.match(
			/^(?:robots_)?http_(\d{3})$/
		);
		if (httpMatch) {
			return {
				known: true,
				message: researchTr(
					'diag_http_status',
					'A source answered with HTTP status {status}.'
				).replace('{status}', httpMatch[1])
			};
		}
		const key =
			RESEARCH_DIAGNOSTIC_ALIASES[normalized] ||
			`diag_${normalized}`;
		const localized = researchTr(key, '');
		if (localized) {
			return { known: true, message: localized };
		}
		if (/_timeout$/.test(normalized)) {
			return {
				known: true,
				message: researchTr(
					'diag_request_timeout',
					'Retrieving a source timed out.'
				)
			};
		}
		if (/_budget_(exceeded|exhausted)$/.test(normalized)) {
			return {
				known: true,
				message: researchTr(
					'diag_budget_exceeded',
					'The research exceeded its size or time budget.'
				)
			};
		}
		return {
			known: false,
			message: researchTr(
				'diag_generic',
				'Part of the research could not be completed. See the technical details.'
			)
		};
	}

	// Localized label for a diagnostic detail key; unknown
	// keys keep their raw identifier (technical details).
	function researchDiagnosticDetailLabel(key) {
		return researchTr(`detail_${key}`, '');
	}

	function researchDiagnosticDetailValue(key, value) {
		if (typeof value === 'boolean') {
			return researchTr(
				value ? 'diag_value_yes' : 'diag_value_no',
				value ? 'yes' : 'no'
			);
		}
		if (key === 'failure_class') {
			return researchTr(
				`failure_class_${value}`,
				String(value)
			);
		}
		if (key === 'ai_status') {
			return researchTr(`ai_status_${value}`, String(value));
		}
		return String(value);
	}

	// Structured diagnostics: understandable localized
	// reasons first, then an expanded technical-details
	// section with the raw codes, counters and durations,
	// collapsed behind a native <details> so the card
	// stays scannable and the toggle is keyboard
	// accessible. Duplicate reasons and detail rows are
	// shown once. Everything is escaped; the server
	// already sanitized the payload.
	function researchDiagnosticsHtml(
		diagnostics,
		titleKey = 'research_diagnostics',
		titleFallback = 'Research diagnostics'
	) {
		if (
			!diagnostics ||
			typeof diagnostics !== 'object' ||
			Array.isArray(diagnostics)
		) {
			return '';
		}
		const reasons = Array.isArray(diagnostics.reasons)
			? diagnostics.reasons
			: [];
		const seenReasons = new Set();
		const reasonItems = [];
		const codeItems = [];
		const seenCodes = new Set();
		const pushCodeItem = (code, serverMessage) => {
			const normalized = String(code || '').trim();
			if (!normalized || seenCodes.has(normalized)) {
				return;
			}
			seenCodes.add(normalized);
			codeItems.push(
				`<li><span class="ai-sales-research-code">${escapeHtml(normalized)}</span>${
					serverMessage
						? ` <span>${escapeHtml(serverMessage)}</span>`
						: ''
				}</li>`
			);
		};
		reasons.forEach(reason => {
			if (!reason || typeof reason !== 'object') {
				return;
			}
			const serverMessage = String(
				reason.message || ''
			).trim();
			const code = String(reason.code || '').trim();
			const mapped = researchDiagnosticMessage(code);
			// A code always wins over the (English) server
			// sentence; without a code the server message
			// is the only information available.
			const message = mapped
				? mapped.message
				: serverMessage;
			if (!message) {
				return;
			}
			// Same warning under two codes is one warning.
			const dedupeKey = researchDedupeKey(message);
			if (seenReasons.has(dedupeKey)) {
				return;
			}
			seenReasons.add(dedupeKey);
			reasonItems.push(
				`<li class="ai-sales-research-diagnostic-reason">${researchIcon('warning')}<span>${escapeHtml(message)}</span></li>`
			);
			if (code) {
				pushCodeItem(
					code,
					mapped && !mapped.known
						? serverMessage
						: ''
				);
			}
		});

		const detailItems = [];
		const seenDetails = new Set();
		const pushDetail = text => {
			const dedupeKey = researchDedupeKey(text);
			if (!text || seenDetails.has(dedupeKey)) {
				return;
			}
			seenDetails.add(dedupeKey);
			detailItems.push(
				`<li>${escapeHtml(text)}</li>`
			);
		};
		const renderValue = value => {
			if (
				value === null ||
				typeof value === 'boolean' ||
				typeof value === 'number'
			) {
				return String(value);
			}
			if (typeof value === 'string') {
				return value;
			}
			if (Array.isArray(value)) {
				const scalars = value.filter(
					item =>
						item === null ||
						['string', 'number', 'boolean']
							.includes(typeof item)
				);
				return scalars.length === value.length
					? scalars.join(', ')
					: '';
			}
			return '';
		};
		const pushKeyValue = (key, value) => {
			// Code-valued fields: localized message in the
			// detail row, raw code in the code list.
			if (
				['code', 'failure_code', 'gate_code'].includes(
					key
				) &&
				typeof value === 'string' &&
				value.trim() !== ''
			) {
				const mapped = researchDiagnosticMessage(value);
				const label =
					researchDiagnosticDetailLabel(key) || key;
				pushDetail(
					`${label}: ${mapped ? mapped.message : value}`
				);
				pushCodeItem(value.trim(), '');
				return;
			}
			const rendered = renderValue(value);
			if (rendered === '') {
				return;
			}
			const label =
				researchDiagnosticDetailLabel(key) || key;
			const shown =
				typeof value === 'boolean' ||
				key === 'failure_class' ||
				key === 'ai_status'
					? researchDiagnosticDetailValue(key, value)
					: rendered;
			pushDetail(
				`${label}: ${shown}` +
					formatResearchDuration(key, value)
			);
		};
		Object.entries(diagnostics).forEach(
			([key, value]) => {
				if (
					[
						'reasons',
						'message',
						// Control field, never display text.
						'retryable'
					]
						.includes(key)
				) {
					return;
				}
				if (key === 'stages' && Array.isArray(value)) {
					value.forEach(stage => {
						if (
							!stage ||
							typeof stage !== 'object' ||
							stage.status === 'skipped'
						) {
							return;
						}
						const stageName = String(
							stage.stage || ''
						).trim();
						const stageLabel = stageName
							? researchTr(
									`stage_${stageName}`,
									stageName
								)
							: researchTr(
									'research_diagnostics',
									'Research diagnostics'
								);
						const statusLabel = researchTr(
							`stage_status_${stage.status || ''}`,
							String(stage.status || '')
						);
						const parts = [
							statusLabel
								? `${stageLabel}: ${statusLabel}`
								: stageLabel
						];
						if (Number(stage.retrieved_count) > 0) {
							parts.push(
								researchTr(
									'diag_stage_retrieved',
									'retrieved {count}'
								).replace(
									'{count}',
									String(stage.retrieved_count)
								)
							);
						}
						if (Number(stage.rejected_count) > 0) {
							parts.push(
								researchTr(
									'diag_stage_rejected',
									'rejected {count}'
								).replace(
									'{count}',
									String(stage.rejected_count)
								)
							);
						}
						const stageDuration =
							stage.duration_ms ??
							stage.elapsed_ms;
						if (Number(stageDuration) > 0) {
							parts.push(
								researchTr(
									'diag_stage_duration',
									'duration {duration}'
								).replace(
									'{duration}',
									`${stageDuration} ms` +
										formatResearchDuration(
											'duration_ms',
											stageDuration
										)
								)
							);
						}
						pushDetail(parts.join(' · '));
						if (
							Array.isArray(stage.codes) &&
							stage.codes.length > 0
						) {
							[...new Set(stage.codes)].forEach(
								stageCode => {
									if (
										stageCode &&
										stageCode !== 'ok' &&
										stageCode !== 'not_run'
									) {
										pushCodeItem(
											String(stageCode),
											''
										);
									}
								}
							);
						}
					});
					return;
				}
				if (key === 'events' && Array.isArray(value)) {
					// Non-ok events are already explained as
					// reasons when they matter; keep the raw
					// event list out of the card.
					return;
				}
				if (
					value &&
					typeof value === 'object' &&
					!Array.isArray(value)
				) {
					Object.entries(value).forEach(
						([subKey, subValue]) => {
							if (
								subValue &&
								typeof subValue === 'object'
							) {
								return;
							}
							pushKeyValue(
								`${key}.${subKey}`,
								subValue
							);
						}
					);
					return;
				}
				pushKeyValue(key, value);
			}
		);

		const technicalItems = [
			...codeItems,
			...detailItems
		].slice(0, 20);
		if (
			reasonItems.length === 0 &&
			technicalItems.length === 0
		) {
			return '';
		}
		const total =
			reasonItems.length + technicalItems.length;
		return `
			<details class="ai-sales-research-diagnostics">
				<summary>
					<span>${escapeHtml(
						researchTr(titleKey, titleFallback)
					)}</span>
					<span class="ai-sales-research-count">${total}</span>
				</summary>
				<div class="ai-sales-research-diagnostics-body">
					${
						reasonItems.length > 0
							? `<ul class="ai-sales-research-diagnostic-reasons">${reasonItems.join('')}</ul>`
							: ''
					}
					${
						technicalItems.length > 0
							? `<h5 class="ai-sales-research-diagnostic-technical-title">${escapeHtml(researchTr('diag_technical_details', 'Technical details'))}</h5><ul class="ai-sales-research-diagnostic-details">${technicalItems.join('')}</ul>`
							: ''
					}
				</div>
			</details>
		`;
	}
	function renderResearchDiagnostics(company) {
		const researchEvidence =
			parseResearchEvidence(company);
		const status = String(
			company.research_status || ''
		).toUpperCase();
		// For an insufficient attempt the relevant reasons
		// are the latest attempt's; top-level diagnostics
		// then belong to the preserved previous research.
		const diagnostics =
			status === 'INSUFFICIENT_EVIDENCE'
				? researchEvidence.latest_attempt
						?.diagnostics ||
					researchEvidence.diagnostics
				: researchEvidence.diagnostics;
		return researchDiagnosticsHtml(diagnostics);
	}

	function researchJobElements(salesCompanyId) {
		return {
			panel: document.getElementById(
				'ai-sales-research-job-status'
			),
			button: document.querySelector(
				`[data-research-company-id="${salesCompanyId}"]`
			)
		};
	}

	// The single async progress indicator for queued /
	// processing / retrying: one live region, one label,
	// one indeterminate bar. The action button only shows
	// its busy state; it never repeats this label.
	function researchProgressHtml(state, message) {
		const progressState = [
			'queued',
			'processing',
			'retrying'
		].includes(state)
			? state
			: 'processing';
		return `
			<div
				class="ai-sales-research-progress"
				data-research-progress="${progressState}"
				role="status"
				aria-live="polite"
			>
				<span class="ai-sales-research-spinner" aria-hidden="true"></span>
				<span class="ai-sales-research-progress-text">
					<strong>${escapeHtml(message)}</strong>
					<small>${escapeHtml(
						researchTr(
							'research_only_hint',
							'Research only — qualification, contacts and outreach will not run automatically.'
						)
					)}</small>
				</span>
				<span class="ai-sales-research-progress-bar" aria-hidden="true"><span></span></span>
			</div>
		`;
	}

	function showResearchJobStatus(
		salesCompanyId,
		message,
		diagnostics = null,
		isError = false,
		progressState = null
	) {
		const { panel } =
			researchJobElements(salesCompanyId);
		if (!panel) {
			return;
		}
		if (!message && !diagnostics) {
			panel.innerHTML = '';
			panel.dataset.error = '';
			return;
		}
		if (progressState && !isError) {
			panel.innerHTML =
				researchProgressHtml(
					progressState,
					message
				) + researchDiagnosticsHtml(diagnostics);
			panel.dataset.error = '';
			return;
		}
		panel.innerHTML = `
			<div
				class="ai-sales-research-alert ${
					isError
						? 'ai-sales-research-alert--error'
						: 'ai-sales-research-alert--warning'
				}"
				role="${isError ? 'alert' : 'status'}"
				aria-live="polite"
			>
				${researchIcon('warning')}
				<p>${escapeHtml(message)}</p>
			</div>
			${researchDiagnosticsHtml(diagnostics)}
		`;
		panel.dataset.error = isError ? '1' : '';
	}

	function setResearchButtonBusy(
		salesCompanyId,
		busy,
		label = null
	) {
		const { button } =
			researchJobElements(salesCompanyId);
		if (!button) {
			return;
		}
		button.disabled = busy;
		button.setAttribute?.(
			'aria-busy',
			busy ? 'true' : 'false'
		);
		button.classList?.toggle(
			'is-busy',
			Boolean(busy)
		);
		// While busy the progress indicator carries the
		// status label; the button keeps its action label
		// so the two never duplicate each other.
		if (label && !busy) {
			const labelElement = button.querySelector?.(
				'[data-research-button-label]'
			);
			if (labelElement) {
				labelElement.textContent = label;
			} else {
				button.textContent = label;
			}
		}
	}

	async function pollResearchJob(salesCompanyId, jobId) {
		if (researchPolling.has(salesCompanyId)) {
			return researchPolling.get(salesCompanyId);
		}
		const polling = (async () => {
			while (true) {
				let result;
				try {
					result = await fetchDiscoveryJson(
						'api/get_sales_research_status.php' +
							`?job_id=${encodeURIComponent(jobId)}`,
						{
							headers: {
								'Accept': 'application/json'
							}
						},
						window.__AI_SALES_FETCH_TIMEOUT_MS ||
							10000
					);
				} catch (networkError) {
					showResearchJobStatus(
						salesCompanyId,
						researchTr(
							'research_connection_retry',
							'Connection interrupted. Retrying research status...'
						),
						null,
						false,
						'retrying'
					);
					await discoveryDelay(
						window.__AI_SALES_POLL_MS || 3000
					);
					continue;
				}
				const { response, data } = result;
				if (!response.ok || !data?.success) {
					if (response.status >= 500) {
						await discoveryDelay(
							window.__AI_SALES_POLL_MS || 3000
						);
						continue;
					}
					if (response.status === 404) {
						// Another account's job, or it is
						// gone: clear the saved state and
						// show none of its details.
						saveResearchJobState(
							salesCompanyId,
							null
						);
						setResearchButtonBusy(
							salesCompanyId,
							false,
							researchTr(
								'rerun_research',
								'Re-run research'
							)
						);
						showResearchJobStatus(
							salesCompanyId,
							''
						);
						return;
					}
					// 401/403 keep the saved job so polling
					// can resume after signing in again.
					showResearchJobStatus(
						salesCompanyId,
						response.status === 401
							? researchTr(
									'research_session_expired',
									'Your session has expired. Sign in again to resume checking the research.'
								)
							: data?.message ||
								researchTr(
									'research_failed',
									'Company research could not be completed.'
								),
						null,
						true
					);
					setResearchButtonBusy(
						salesCompanyId,
						false,
						researchTr(
							'rerun_research',
							'Re-run research'
						)
					);
					return;
				}

				const job = data.data || {};
				const saved =
					readResearchJobState(salesCompanyId);
				if (
					saved?.userId &&
					job.user_id &&
					Number(saved.userId) !==
						Number(job.user_id)
				) {
					saveResearchJobState(
						salesCompanyId,
						null
					);
					return;
				}
				if (job.user_id) {
					saveResearchJobState(salesCompanyId, {
						...(saved || {}),
						companyId: salesCompanyId,
						jobId,
						userId: Number(job.user_id)
					});
				}

				if (job.status === 'COMPLETED') {
					// INSUFFICIENT_EVIDENCE is a completed
					// job with that outcome; the refreshed
					// card shows it with its diagnostics.
					saveResearchJobState(
						salesCompanyId,
						null
					);
					await refreshCompanyDetails(
						salesCompanyId
					);
					return;
				}
				if (job.status === 'FAILED') {
					saveResearchJobState(salesCompanyId, {
						...(readResearchJobState(
							salesCompanyId
						) || {}),
						companyId: salesCompanyId,
						jobId,
						failed: true
					});
					showResearchJobStatus(
						salesCompanyId,
						job.error ||
							researchTr(
								'research_job_failed',
								'Company research could not be completed. Please retry.'
							),
						job.diagnostics,
						true
					);
					setResearchButtonBusy(
						salesCompanyId,
						false,
						researchTr(
							'retry_research',
							'Retry research'
						)
					);
					return;
				}

				const queued = job.status === 'PENDING';
				const retrying =
					queued && Number(job.attempts) > 0;
				showResearchJobStatus(
					salesCompanyId,
					retrying
						? researchTr(
								'research_retrying',
								'Research will be retried automatically...'
							)
						: queued
							? researchTr(
									'research_queued',
									'Research queued...'
								)
							: researchTr(
									'researching',
									'Researching...'
								),
					job.diagnostics,
					false,
					retrying
						? 'retrying'
						: queued
							? 'queued'
							: 'processing'
				);
				setResearchButtonBusy(
					salesCompanyId,
					true
				);
				await discoveryDelay(
					window.__AI_SALES_POLL_MS || 3000
				);
			}
		})();
		researchPolling.set(salesCompanyId, polling);
		try {
			await polling;
		} finally {
			researchPolling.delete(salesCompanyId);
		}
	}

	// Fresh authenticated identity from the server. The
	// saved research state is bound to this user id before
	// any enqueue POST; page globals are never trusted for
	// it because they can lag a logout/login.
	async function currentResearchUser() {
		try {
			const { response, data } =
				await fetchDiscoveryJson(
					'api/get_sales_research_status.php' +
						'?current_user=1',
					{
						headers: {
							'Accept': 'application/json'
						}
					},
					window.__AI_SALES_FETCH_TIMEOUT_MS ||
						10000
				);
			const userId = Number(data?.data?.user_id);
			if (
				response.ok &&
				data?.success &&
				Number.isInteger(userId) &&
				userId > 0
			) {
				return { userId, status: response.status };
			}
			return { userId: null, status: response.status };
		} catch (networkError) {
			return { userId: null, status: 0 };
		}
	}

	function showResearchAuthFailure(
		salesCompanyId,
		status
	) {
		showResearchJobStatus(
			salesCompanyId,
			status === 401 || status === 403
				? researchTr(
						'research_session_expired',
						'Your session has expired. Sign in again to resume checking the research.'
					)
				: researchTr(
						'research_queue_failed',
						'Could not queue company research. Submit again to safely resume the same request.'
					),
			null,
			true
		);
		setResearchButtonBusy(
			salesCompanyId,
			false,
			researchTr('retry_research', 'Retry research')
		);
	}

	async function submitResearchRerun(
		salesCompanyId,
		options = {}
	) {
		// Bind first, enqueue second: without a verified
		// authenticated user nothing is saved or posted, so
		// a lost 202 can never be replayed by whoever signs
		// in next on this browser.
		const auth = options.currentUserId
			? {
					userId: Number(options.currentUserId),
					status: 200
				}
			: await currentResearchUser();
		if (!auth.userId) {
			showResearchAuthFailure(
				salesCompanyId,
				auth.status
			);
			return;
		}

		const saved = readResearchJobState(salesCompanyId);
		const sameAccount =
			Boolean(saved) &&
			Number(saved.userId) === auth.userId;

		if (sameAccount && saved.jobId && !saved.failed) {
			await pollResearchJob(
				salesCompanyId,
				Number(saved.jobId)
			);
			return;
		}

		if (options.recovery && !sameAccount) {
			// Automatic recovery must never submit another
			// account's (or an unbound legacy) request.
			if (saved) {
				saveResearchJobState(salesCompanyId, null);
			}
			return;
		}

		// A same-account saved state without a job id means
		// the 202 was lost: resubmitting reuses the exact
		// idempotency key, so the server returns the same
		// job. Another account's state, a failed job and
		// unbound legacy state are discarded and a manual
		// submit starts a fresh request for this user.
		const state =
			sameAccount &&
			!saved.jobId &&
			!saved.failed &&
			saved.requestKey
				? {
						...saved,
						companyId: salesCompanyId,
						userId: auth.userId
					}
				: {
						companyId: salesCompanyId,
						requestKey: newResearchRequestKey(),
						jobId: null,
						userId: auth.userId
					};
		saveResearchJobState(salesCompanyId, state);
		setResearchButtonBusy(salesCompanyId, true);
		showResearchJobStatus(
			salesCompanyId,
			researchTr('research_queued', 'Research queued...'),
			null,
			false,
			'queued'
		);

		let result;
		try {
			result = await fetchDiscoveryJson(
				'api/rerun_sales_company_research.php',
				{
					method: 'POST',
					headers: {
						'Accept': 'application/json',
						'Content-Type': 'application/json'
					},
					body: JSON.stringify({
						sales_company_id: salesCompanyId,
						idempotency_key: state.requestKey,
						// Compared server-side with the
						// session user (never trusted as
						// identity): an account switch
						// between binding and enqueue
						// cannot enqueue this request
						// under the other account.
						expected_user_id: auth.userId
					})
				},
				window.__AI_SALES_FETCH_TIMEOUT_MS || 15000
			);
		} catch (networkError) {
			showResearchJobStatus(
				salesCompanyId,
				researchTr(
					'research_queue_failed',
					'Connection failed while queueing research. Submit again to safely resume the same request.'
				),
				null,
				true
			);
			setResearchButtonBusy(
				salesCompanyId,
				false,
				researchTr('retry_research', 'Retry research')
			);
			return;
		}

		const { response, data } = result;
		if (
			!response.ok ||
			!data?.success ||
			!data.data?.job_id
		) {
			if (
				response.status === 400 ||
				response.status === 409
			) {
				saveResearchJobState(salesCompanyId, null);
			}
			// 401/403 (including an expected-user mismatch
			// after an account switch) keep the bound state
			// so the owning account can still recover the
			// same request after signing in again.
			showResearchJobStatus(
				salesCompanyId,
				response.status === 401 ||
					response.status === 403
					? researchTr(
							'research_session_expired',
							'Your session has expired. Sign in again to resume checking the research.'
						)
					: data?.success === false &&
							response.status < 500
						? data.message ||
							researchTr(
								'research_queue_failed',
								'Could not queue company research.'
							)
						: researchTr(
								'research_queue_failed',
								'Could not queue company research. Submit again to safely resume the same request.'
							),
				null,
				true
			);
			setResearchButtonBusy(
				salesCompanyId,
				false,
				researchTr('retry_research', 'Retry research')
			);
			return;
		}

		if (
			data.data.user_id &&
			Number(data.data.user_id) !== auth.userId
		) {
			// Queued under a different account than the one
			// this state is bound to: do not poll or adopt
			// it here.
			showResearchAuthFailure(salesCompanyId, 403);
			return;
		}

		saveResearchJobState(salesCompanyId, {
			...state,
			jobId: Number(data.data.job_id),
			userId: auth.userId,
			failed: false
		});
		await pollResearchJob(
			salesCompanyId,
			Number(data.data.job_id)
		);
	}

	// Refresh recovery: resume polling a saved job, resubmit
	// a lost 202, or discover this user's latest job for the
	// company when browser state was cleared. Saved state is
	// only ever acted on for the account it is bound to.
	async function recoverResearchJob(company) {
		const salesCompanyId = Number(
			company?.sales_company_id
		);
		if (salesCompanyId <= 0) {
			return;
		}
		const status = String(
			company.research_status || ''
		).toUpperCase();
		let saved = readResearchJobState(salesCompanyId);

		try {
			if (saved) {
				const auth = await currentResearchUser();
				if (!auth.userId) {
					// Cannot prove this state belongs to
					// the current session: keep it for
					// its owner, act on nothing.
					if (
						auth.status === 401 ||
						auth.status === 403
					) {
						showResearchAuthFailure(
							salesCompanyId,
							auth.status
						);
					}
					return;
				}
				if (Number(saved.userId) !== auth.userId) {
					// Another account's (or unbound
					// legacy) state: clear it without
					// resubmitting, polling or showing
					// it, then fall through to the
					// owner-scoped latest-job lookup
					// for the current account.
					saveResearchJobState(
						salesCompanyId,
						null
					);
					showResearchJobStatus(
						salesCompanyId,
						''
					);
					saved = null;
				} else if (saved.jobId && !saved.failed) {
					setResearchButtonBusy(
						salesCompanyId,
						true
					);
					showResearchJobStatus(
						salesCompanyId,
						researchTr(
							'researching',
							'Researching...'
						),
						null,
						false,
						'processing'
					);
					await pollResearchJob(
						salesCompanyId,
						Number(saved.jobId)
					);
					return;
				} else if (
					saved.requestKey &&
					!saved.jobId &&
					!saved.failed
				) {
					await submitResearchRerun(
						salesCompanyId,
						{
							recovery: true,
							currentUserId: auth.userId
						}
					);
					return;
				}
				// Same-account failed state falls through to
				// the lookup so the failure panel refreshes.
			}
			if (status === 'PENDING' && !saved) {
				return;
			}

			const { response, data } =
				await fetchDiscoveryJson(
					'api/get_sales_research_status.php' +
						`?sales_company_id=${encodeURIComponent(salesCompanyId)}`,
					{
						headers: {
							'Accept': 'application/json'
						}
					},
					window.__AI_SALES_FETCH_TIMEOUT_MS ||
						10000
				);
			if (!response.ok || !data?.success) {
				// No job for this user/company (404) or a
				// transient error: nothing to recover and
				// nothing of another account's to show.
				if (saved?.failed && response.status === 404) {
					saveResearchJobState(
						salesCompanyId,
						null
					);
				}
				return;
			}
			const job = data.data || {};
			if (!job.job_id) {
				return;
			}
			if (
				job.status === 'PENDING' ||
				job.status === 'PROCESSING'
			) {
				saveResearchJobState(salesCompanyId, {
					companyId: salesCompanyId,
					requestKey: null,
					jobId: Number(job.job_id),
					userId: job.user_id
						? Number(job.user_id)
						: saved?.userId || null
				});
				await pollResearchJob(
					salesCompanyId,
					Number(job.job_id)
				);
				return;
			}
			if (job.status === 'FAILED') {
				// Only surface a failure newer than the
				// company's last update; a later successful
				// research supersedes it.
				const failedAt = String(
					job.completed_at || job.updated_at || ''
				);
				const companyUpdatedAt = String(
					company.updated_at || ''
				);
				if (
					failedAt &&
					companyUpdatedAt &&
					failedAt < companyUpdatedAt &&
					!saved?.failed
				) {
					return;
				}
				saveResearchJobState(salesCompanyId, {
					companyId: salesCompanyId,
					requestKey: null,
					jobId: Number(job.job_id),
					userId: job.user_id
						? Number(job.user_id)
						: saved?.userId || null,
					failed: true
				});
				showResearchJobStatus(
					salesCompanyId,
					job.error ||
						researchTr(
							'research_job_failed',
							'Company research could not be completed. Please retry.'
						),
					job.diagnostics,
					true
				);
			}
		} catch (error) {
			// Recovery is best-effort; the card itself is
			// already rendered from company data.
			console.error(
				'Error recovering research job:',
				error
			);
		}
	}

	function renderResearchProcessing() {
		if (!companyDetails) {
			return;
		}
		const processing = document.createElement('div');
		processing.className = 'ai-sales-research-processing-wrap';
		processing.innerHTML = researchProgressHtml(
			'processing',
			researchTr('researching', 'Researching...')
		);
		companyDetails.prepend(processing);
	}

	async function addProspect(
		company,
		button
	) {
		const originalText =
			button.textContent;


		button.disabled = true;
		button.textContent =
			researchTr('adding', 'Adding...');


		try {
			const response =
				await fetch(
					'api/create_sales_company.php',
					{
						method: 'POST',

						headers: {
							'Accept':
								'application/json',

							'Content-Type':
								'application/json'
						},

						body:
							JSON.stringify(
								{
									company:
										company,

									market:
										prospectSearchContext.market,

									language:
										prospectSearchContext.language
								}
							)
					}
				);


			const data =
				await response.json();


			if (!data.success) {
				throw new Error(
					data.message ||
						researchTr('could_not_add_prospect', 'Could not add prospect.')
				);
			}


			const created =
				Boolean(
					data.data?.created
				);

			const salesCompanyId =
				Number(
					data.data?.sales_company_id
				);


			button.textContent =
				created
					? researchTr('added', 'Added')
					: researchTr('already_added', 'Already added');

			button.disabled =
				true;


			await fetchAndRenderCompanies();


			if (
				!created ||
				salesCompanyId <= 0
			) {
				return;
			}


			button.textContent =
				researchTr('researching', 'Researching...');


			renderResearchProcessing();

			try {
				await researchProspect(
					salesCompanyId
				);


				button.textContent =
					researchTr('added', 'Added');


				await fetchAndRenderCompanies();

			} catch (researchError) {
				console.error(
					'Error researching prospect:',
					researchError
				);


				button.textContent =
					researchTr('added_research_failed', 'Added · Research failed');


				await fetchAndRenderCompanies();
			}

		} catch (error) {
			console.error(
				'Error adding prospect:',
				error
			);

			alert(
				error.message ||
					researchTr('could_not_add_prospect', 'Could not add prospect.')
			);

			button.disabled =
				false;

			button.textContent =
				originalText;
		}
	}

	
	function getResearchStatusBubble(status) {
		// Green is reserved for verified evidence, so a
		// completed research run is blue, not green.
		switch (String(status || '').toUpperCase()) {
			case 'COMPLETED':
			case 'RESEARCHING':
				return 'bubble bubble-info';
			case 'FAILED':
				return 'bubble bubble-danger';
			case 'INSUFFICIENT_EVIDENCE':
				return 'bubble bubble-warning';
			case 'PENDING':
			default:
				return 'bubble bubble-neutral';
		}
	}

	function researchStatusLabel(status) {
		const labels = {
			COMPLETED: researchTr(
				'status_completed',
				'COMPLETED'
			),
			RESEARCHING: researchTr(
				'status_researching',
				'RESEARCHING'
			),
			FAILED: researchTr('status_failed', 'FAILED'),
			INSUFFICIENT_EVIDENCE: researchTr(
				'status_insufficient_evidence',
				'INSUFFICIENT EVIDENCE'
			),
			PENDING: researchTr('status_pending', 'PENDING')
		};
		return (
			labels[String(status || '').toUpperCase()] ||
			String(status || 'PENDING').toUpperCase()
		);
	}

	function parseResearchSources(value) {
		if (Array.isArray(value)) {
			return value;
		}
		if (
			typeof value !== 'string' ||
			value.trim() === ''
		) {
			return [];
		}
		try {
			const parsed = JSON.parse(value);
			return Array.isArray(parsed) ? parsed : [];
		} catch (error) {
			console.error(
				'Could not parse research sources:',
				error
			);
			return [];
		}
	}

	function parseResearchEvidence(company) {
		const empty = {
			claims: [],
			unknowns: [],
			evidence: [],
			identity_fields: [],
			diagnostics: null,
			latest_attempt: null
		};
		let value = company.research_evidence;
		if (
			typeof value === 'string' &&
			value.trim() !== ''
		) {
			try {
				value = JSON.parse(value);
			} catch (error) {
				console.error(
					'Could not parse research evidence:',
					error
				);
				return empty;
			}
		}
		if (
			!value ||
			typeof value !== 'object' ||
			Array.isArray(value)
		) {
			return empty;
		}
		return {
			claims: Array.isArray(value.claims)
				? value.claims
				: [],
			unknowns: Array.isArray(value.unknowns)
				? value.unknowns
				: [],
			evidence: Array.isArray(value.evidence)
				? value.evidence
				: [],
			identity_fields: Array.isArray(
				value.identity_fields
			)
				? value.identity_fields
				: [],
			diagnostics:
				value.diagnostics &&
				typeof value.diagnostics === 'object' &&
				!Array.isArray(value.diagnostics)
					? value.diagnostics
					: null,
			latest_attempt:
				value.latest_attempt &&
				typeof value.latest_attempt === 'object' &&
				!Array.isArray(value.latest_attempt)
					? value.latest_attempt
					: null
		};
	}

	function safeResearchSourceUrl(value) {
		if (typeof value !== 'string') {
			return null;
		}
		try {
			const url = new URL(value.trim());
			if (
				url.protocol !== 'http:' &&
				url.protocol !== 'https:'
			) {
				return null;
			}
			return url.href;
		} catch (error) {
			return null;
		}
	}

	function researchSourceDomain(value) {
		const safeUrl = safeResearchSourceUrl(value);
		if (!safeUrl) {
			return null;
		}
		try {
			return new URL(safeUrl).hostname.replace(
				/^www\./,
				''
			);
		} catch (error) {
			return null;
		}
	}

	// Company websites are sometimes stored without a
	// scheme; only link http(s) destinations.
	function safeCompanyWebsiteUrl(value) {
		const direct = safeResearchSourceUrl(value);
		if (direct) {
			return direct;
		}
		if (typeof value !== 'string') {
			return null;
		}
		const trimmed = value.trim();
		if (
			!/^[a-z0-9.-]+\.[a-z]{2,}(\/\S*)?$/i.test(trimmed)
		) {
			return null;
		}
		return safeResearchSourceUrl(`https://${trimmed}`);
	}

	// Compact numbered source references: each unique
	// source is listed once in the Sources section and
	// claims/fields cite it as [n] instead of repeating
	// identical source chips/icons per row.
	function renderResearchSourceRefs(company, entry) {
		const sources = (researchViewModel(company).sources || [])
			.filter(source => safeResearchSourceUrl(source.url));
		const numberById = new Map(
			sources.map((source, index) => [source.id, index + 1])
		);
		const numberByUrl = new Map(
			sources.map((source, index) => [
				safeResearchSourceUrl(source.url), index + 1
			])
		);
		const numbers = [];
		(entry.source_ids || []).forEach(id => {
			const number = numberById.get(id);
			if (number && !numbers.includes(number)) {
				numbers.push(number);
			}
		});
		if (numbers.length === 0) {
			(entry.source_urls || []).forEach(url => {
				const number = numberByUrl.get(
					safeResearchSourceUrl(url)
				);
				if (number && !numbers.includes(number)) {
					numbers.push(number);
				}
			});
		}
		return numbers.map(number => {
			const source = sources[number - 1];
			const domain = researchSourceDomain(source.url);
			const label = `${researchTr(
				'open_source',
				'Open source'
			)} ${number}: ${domain}`;
			return `<sup class="ai-sales-research-source-ref"><a href="${escapeHtml(safeResearchSourceUrl(source.url))}" target="_blank" rel="noopener noreferrer" aria-label="${escapeHtml(label)}" title="${escapeHtml(domain)}">[${number}]</a></sup>`;
		}).join('');
	}

	function researchStateIndicator(state, strength) {
		const normalizedState = [
			'verified',
			'inferred',
			'unknown'
		].includes(state)
			? state
			: 'unknown';
		const stateLabel = researchTr(
			`state_${normalizedState}`,
			normalizedState.charAt(0).toUpperCase() +
				normalizedState.slice(1)
		);
		// Suppress a strength that only repeats the state
		// ("Inferred · Inferred", "Unknown · Unknown").
		const showStrength =
			strength &&
			strength !== normalizedState &&
			strength !== 'unknown';
		const strengthLabel = showStrength
			? researchTr(
					`strength_${strength}`,
					strength.charAt(0).toUpperCase() +
						strength.slice(1)
				)
			: '';
		const icon =
			normalizedState === 'verified'
				? 'check'
				: normalizedState === 'inferred'
					? 'inferred'
					: 'unknown';
		return `<span class="ai-sales-research-state is-${normalizedState}">${researchIcon(icon)}<span>${escapeHtml(stateLabel)}${strengthLabel ? ` · ${escapeHtml(strengthLabel)}` : ''}</span></span>`;
	}

	// Unknowns produced by the agent include fixed English
	// sentences; map those exact sentences to localized
	// messages so an ES/SV card never mixes languages.
	// Free-form AI unknowns are content and pass through.
	const RESEARCH_UNKNOWN_MESSAGES = {
		'Verified company name could not be established from the evidence.':
			'unknown_verified_name',
		'Verified country could not be established from the evidence.':
			'unknown_verified_country',
		'Verified city could not be established from the evidence.':
			'unknown_verified_city',
		'Verified activity could not be established from the evidence.':
			'unknown_verified_activity',
		'Some proposed claims could not be verified from the evidence and were removed.':
			'unknown_claims_removed',
		'Research timed out before the analysis could be completed.':
			'unknown_research_timeout',
		'The official website content appears parked or placeholder, so it is not company evidence.':
			'diag_official_content_parked',
		'Official content was retrieved but could not be related to this company, its domain brand, industry or geography.':
			'diag_official_content_unrelated',
		'Official content was retrieved but contained too little relevant text to research the company.':
			'diag_official_text_too_thin',
		'Official search snippets contained too little relevant text to research the company.':
			'diag_official_snippet_too_thin',
		'Only uncorroborated external evidence was found; identity could not be established safely.':
			'diag_external_uncorroborated_only'
	};

	function researchUnknownText(unknown) {
		let text = '';
		if (typeof unknown === 'string') {
			text = unknown.trim();
		} else if (unknown && typeof unknown === 'object') {
			text = String(
				unknown.text || unknown.field || ''
			).trim();
		}
		const key = RESEARCH_UNKNOWN_MESSAGES[text];
		return key ? researchTr(key, text) : text;
	}

	// One claim row with compact numbered source refs.
	function renderResearchClaimItem(company, claim) {
		const sourceLinks = renderResearchSourceRefs(company, claim);
		const fieldLabel = RESEARCH_IDENTITY_FIELDS.includes(claim.field)
			? researchIdentityFieldLabel(claim.field)
			: '';
		const text = claim.status === 'unknown'
			? researchUnknownText(claim.text) : claim.text;
		return `
			<li class="ai-sales-research-claim is-${claim.status}">
				<span class="ai-sales-research-claim-icon">${researchIcon(claim.status === 'verified' ? 'check' : claim.status === 'inferred' ? 'inferred' : 'unknown')}</span>
				<span class="ai-sales-research-claim-body">
					<span class="ai-sales-research-claim-text">${fieldLabel ? `<span class="ai-sales-research-claim-field">${escapeHtml(fieldLabel)}</span> ` : ''}${escapeHtml(text)}</span>
					${sourceLinks ? `<span class="ai-sales-research-claim-sources">${sourceLinks}</span>` : ''}
				</span>
			</li>`;
	}

	function renderResearchClaims(company) {
		const vm = researchViewModel(company);
		const groups = ['verified', 'inferred', 'unknown'].map(status => ({
			status,
			label: researchTr('state_' + status, status),
			items: (vm.claims && vm.claims[status]) || []
		}));
		const sections = groups
			.filter(group => group.items.length > 0)
			.map(group => `
					<div class="ai-sales-research-claim-group is-${group.status}">
						<h4>${escapeHtml(group.label)}<span class="ai-sales-research-count">${group.items.length}</span></h4>
						<ul class="ai-sales-research-claim-list">${group.items.map(claim => renderResearchClaimItem(company, claim)).join('')}</ul>
					</div>`);
		if (sections.length === 0) return '';
		return `
			<div class="ai-sales-research-block">
				<h4 class="ai-sales-research-block-title">${escapeHtml(researchTr('research_findings', 'Findings'))}</h4>
				<div class="ai-sales-research-claims">${sections.join('')}</div>
			</div>`;
	}

	// Unique sources come from the canonical registry;
	// the same URL can never appear twice.
	function renderResearchSources(company) {
		const sources = (researchViewModel(company).sources || [])
			.filter(source => safeResearchSourceUrl(source.url));
		if (sources.length === 0) return '';
		const items = sources.map((source, sourceIndex) => {
			const meta = [
				source.source_type ? researchTr(
					'source_' + String(source.source_type).toLowerCase(),
					String(source.source_type).replaceAll('_', ' ')
				) : null,
				source.page_kind ? researchTr(
					'page_' + String(source.page_kind).toLowerCase(),
					String(source.page_kind).replaceAll('_', ' ')
				) : null,
				source.corroborated === true
					? researchTr('corroborated', 'corroborated') : null
			].filter(Boolean);
			const title = source.title
				|| researchSourceDomain(source.url) || source.url;
			return `
					<li>
						<a class="ai-sales-research-evidence-link" href="${escapeHtml(safeResearchSourceUrl(source.url))}" target="_blank" rel="noopener noreferrer" title="${escapeHtml(source.url)}">
							<span class="ai-sales-research-source-number" aria-hidden="true">${sourceIndex + 1}.</span>
							<span class="ai-sales-research-evidence-text">
								<span class="ai-sales-research-evidence-title">${escapeHtml(title)}</span>
								${meta.length > 0 ? `<small>${escapeHtml(meta.join(' · '))}</small>` : ''}
							</span>
							${researchIcon('external')}
						</a>
					</li>`;
		}).join('');
		return `
			<div class="ai-sales-research-block ai-sales-research-sources">
				<h4 class="ai-sales-research-block-title">${escapeHtml(researchTr('sources_evidence', 'Sources & evidence'))}<span class="ai-sales-research-count">${sources.length}</span></h4>
				<ul class="ai-sales-research-source-list">${items}</ul>
			</div>`;
	}

	function researchTr(key, fallback) {
		const translations =
			window.__aiSalesResearchTranslations || {};
		return translations[key] || fallback;
	}

	// Dynamic enum values (market, language, lead
	// stage/source, contact/conversation/message
	// status, channel, direction, sender, source
	// type): localized label when known, original
	// value otherwise so new server values stay
	// visible instead of blank.
	function aiSalesEnumLabel(prefix, value) {
		const original = String(value ?? '').trim();
		const normalized = original
			.toLowerCase()
			.replace(/[^a-z0-9]+/g, '_')
			.replace(/^_+|_+$/g, '');
		if (!normalized) return original;
		return researchTr(
			prefix + normalized,
			original.replaceAll('_', ' ')
		);
	}

	// Static sidebar / empty-state labels from
	// ai-sales.php, set once translations arrive.
	function applyAiSalesStaticLabels() {
		if (searchCompanyField) {
			searchCompanyField.placeholder =
				researchTr('search_company', 'Search company') +
				'...';
			searchCompanyField.title =
				researchTr('search_company', 'Search company');
		}
		if (openProspectSearchBtn) {
			openProspectSearchBtn.textContent =
				researchTr('find_prospects', 'Find prospects');
		}
		const emptyHint = document.getElementById(
			'ai-sales-empty-hint'
		);
		if (emptyHint) {
			emptyHint.textContent = researchTr(
				'select_company_hint',
				'Select a company to view its sales information.'
			);
		}
	}


	// Phase 5A-2: minimal inbound review queue.
	// Classified/quarantined events pending operator
	// review, with audited resolve actions. The list
	// shows exact affected/blocking identity and hold
	// state; body evidence is a bounded escaped excerpt
	// fetched on demand from the authorized detail
	// view. No raw headers are rendered.
	let inboundReviewInFlight = false;

	async function loadInboundReview() {
		const container = document.getElementById(
			'ai-sales-inbound-review'
		);
		if (!container || inboundReviewInFlight) return;
		inboundReviewInFlight = true;
		try {
			const response = await fetch(
				'api/get_sales_inbound_events.php'
				+ '?review_status=PENDING_REVIEW&limit=20',
				{ method: 'GET', headers: {
					'Accept': 'application/json'
				} }
			);
			const data = await response.json();
			if (!container.isConnected) return;
			if (!data.success || !Array.isArray(data.data)) {
				container.innerHTML = '';
				return;
			}
			renderInboundReview(container, data.data);
		} catch (error) {
			if (container.isConnected) {
				container.innerHTML = '';
			}
		} finally {
			inboundReviewInFlight = false;
		}
	}

	function renderInboundReview(container, events) {
		const title = researchTr(
			'inbound_review_title', 'Inbound review'
		);
		if (!events.length) {
			container.innerHTML = `
				<div class="ai-sales-operational-panel">
					<div class="ai-sales-operational-panel__title">${escapeHtml(title)}</div>
					<p>${escapeHtml(researchTr('inbound_review_empty', 'No inbound events pending review.'))}</p>
				</div>`;
			return;
		}
		const classLabel = (value) => researchTr(
			'inbound_class_'
				+ String(value || 'unclassified')
					.toLowerCase(),
			String(value || 'UNCLASSIFIED')
		);
		// Exact identity and hold state come from the
		// persisted snapshot/association the API returns;
		// every value is escaped text, never HTML.
		container.innerHTML = `
			<div class="ai-sales-operational-panel ai-sales-operational-panel--warning">
				<div class="ai-sales-operational-panel__title">${escapeHtml(title)} (${events.length})</div>
				${events.map((event) => {
					const blocking = Boolean(
						event.blocking_email
						&& event.hold_status === 'ACTIVE'
					);
					const confirmLabel = event.classification === 'HARD_BOUNCE'
						? researchTr('inbound_action_confirm_hard_bounce', 'Confirm hard bounce (suppress)')
						: researchTr('inbound_action_confirm_suppression', 'Confirm suppression');
					return `
				<div data-inbound-event="${Number(event.sales_inbound_event_id)}" data-inbound-updated-at="${escapeHtml(event.updated_at || '')}" style="border-top:1px solid var(--gray-300,#d1d5db);padding:8px 0">
					<strong>${escapeHtml(classLabel(event.classification))}</strong>
					<span>${escapeHtml(event.classification_reason || '')}</span>
					<div>${escapeHtml(researchTr('inbound_from', 'From'))}: ${escapeHtml(event.from_email || '')}</div>
					${event.affected_recipient ? `<div>${escapeHtml(researchTr('inbound_affected_recipient', 'Affected recipient'))}: ${escapeHtml(event.affected_recipient)}</div>` : ''}
					${event.blocking_email ? `<div>${escapeHtml(researchTr('inbound_blocking_email', 'Blocked email'))}: <strong>${escapeHtml(event.blocking_email)}</strong></div>` : ''}
					${event.hold_status ? `<div>${escapeHtml(researchTr('inbound_hold_status', 'Hold'))}: ${escapeHtml(event.hold_status)}${event.hold_reason ? ` (${escapeHtml(event.hold_reason)})` : ''} · ${escapeHtml(researchTr('inbound_blocking_events', 'Blocking events'))}: ${Number(event.blocking_events_count || 0)}</div>` : ''}
					<div>${escapeHtml(event.subject || '')}</div>
					<div data-inbound-evidence hidden></div>
					<div class="ai-sales-operational-panel__actions">
						<button type="button" data-inbound-evidence-btn>${escapeHtml(researchTr('inbound_evidence', 'Evidence'))}</button>
						${blocking ? `<button type="button" data-inbound-action="confirm_suppression">${escapeHtml(confirmLabel)}</button>
						<button type="button" data-inbound-action="release_hold">${escapeHtml(researchTr('inbound_action_release_hold', 'Release hold'))}</button>` : `<button type="button" data-inbound-action="dismiss">${escapeHtml(researchTr('inbound_action_dismiss', 'Dismiss'))}</button>`}
					</div>
					<div class="ai-sales-operational-panel__actions">
						<select data-inbound-override-class aria-label="${escapeHtml(researchTr('inbound_action_override', 'Override classification'))}">
							${['COMMERCIAL_REPLY','OPT_OUT','OUT_OF_OFFICE','AUTO_REPLY','HARD_BOUNCE','SOFT_BOUNCE','AMBIGUOUS','UNCLASSIFIED'].map((value) => `<option value="${value}">${escapeHtml(classLabel(value))}</option>`).join('')}
						</select>
						<button type="button" data-inbound-action="override_classification">${escapeHtml(researchTr('inbound_action_override', 'Override classification'))}</button>
					</div>
				</div>`;
				}).join('')}
			</div>`;
		container.querySelectorAll(
			'[data-inbound-evidence-btn]'
		).forEach((button) => {
			button.addEventListener('click', async () => {
				const wrap = button.closest(
					'[data-inbound-event]'
				);
				const eventId = Number(
					wrap?.dataset.inboundEvent
				);
				const box = wrap?.querySelector(
					'[data-inbound-evidence]'
				);
				if (!eventId || !box) return;
				if (!box.hidden) {
					box.hidden = true;
					return;
				}
				button.disabled = true;
				try {
					const response = await fetch(
						'api/get_sales_inbound_events.php'
						+ '?sales_inbound_event_id='
						+ encodeURIComponent(eventId),
						{ method: 'GET', headers: {
							'Accept': 'application/json'
						} }
					);
					const data = await response.json();
					if (!wrap.isConnected) return;
					if (!data.success || !data.data) {
						throw new Error(
							data.message
							|| researchTr(
								'inbound_action_failed',
								'Action failed.'
							)
						);
					}
					// Bounded plain-text excerpt from the
					// authorized detail view, escaped.
					box.innerHTML = `<p style="white-space:pre-wrap">${escapeHtml(data.data.evidence_excerpt || '')}</p>`;
					box.hidden = false;
				} catch (error) {
					window.alert(
						error.message
						|| researchTr(
							'inbound_action_failed',
							'Action failed.'
						)
					);
				} finally {
					button.disabled = false;
				}
			});
		});
		container.querySelectorAll(
			'[data-inbound-action]'
		).forEach((button) => {
			button.addEventListener('click', async () => {
				const wrap = button.closest(
					'[data-inbound-event]'
				);
				const eventId = Number(
					wrap?.dataset.inboundEvent
				);
				const action = button.dataset.inboundAction;
				if (!eventId || !action) return;
				const payload = {
					sales_inbound_event_id: eventId,
					action,
					expected_updated_at:
						wrap.dataset.inboundUpdatedAt || ''
				};
				if (action === 'override_classification') {
					payload.classification = wrap
						.querySelector(
							'[data-inbound-override-class]'
						)?.value;
					payload.reason = window.prompt(
						researchTr(
							'inbound_override_reason_prompt',
							'Reason for classification override (required)'
						)
					) || '';
					if (!payload.reason.trim()) return;
				}
				const buttons = wrap.querySelectorAll(
					'button'
				);
				buttons.forEach((b) => { b.disabled = true; });
				try {
					const response = await fetch(
						'api/resolve_sales_inbound_event.php',
						{
							method: 'POST',
							headers: {
								'Content-Type':
									'application/json',
								'Accept':
									'application/json'
							},
							body: JSON.stringify(payload)
						}
					);
					const data = await response.json();
					if (!data.success) {
						throw new Error(
							data.message
							|| researchTr(
								'inbound_action_failed',
								'Action failed.'
							)
						);
					}
					await loadInboundReview();
				} catch (error) {
					buttons.forEach((b) => {
						b.disabled = false;
					});
					window.alert(
						error.message
						|| researchTr(
							'inbound_action_failed',
							'Action failed.'
						)
					);
					// A stale/conflict rejection means the
					// queue changed under the operator:
					// reload so actions match real state.
					await loadInboundReview();
				}
			});
		});
	}

	function rememberResearchTranslations(data) {
		if (
			data &&
			data.translations &&
			typeof data.translations === 'object'
		) {
			window.__aiSalesResearchTranslations =
				data.translations;
		}
	}

	const RESEARCH_IDENTITY_FIELDS = [
		'verified_name',
		'country',
		'country_code',
		'city',
		'industry',
		'business_activity',
		'language',
		'description'
	];

	function researchIdentityFieldLabel(field) {
		const fallbacks = {
			verified_name: 'Verified name',
			country: 'Country',
			country_code: 'Country code',
			city: 'City',
			industry: 'Industry',
			business_activity: 'Business activity',
			language: 'Language',
			description: 'Description'
		};
		return researchTr(
			`field_${field}`,
			fallbacks[field] || field
		);
	}

	// Per-field identity state: stored identity_fields when
	// present, otherwise derived from the company columns
	// (manual fields verified/manual; unsupported flat or
	// legacy values inferred, absent values unknown) so rows stay
	// distinguishable per field.
	function researchIdentityFields(company) {
		return researchViewModel(company).fields || [];
	}

	function renderResearchIdentityFields(company) {
		// The verified name lives in the card header and the
		// description in the lead paragraph; the grid shows
		// each remaining field once.
		const items = researchIdentityFields(company)
			.filter(
				entry =>
					entry.field !== 'verified_name' &&
					entry.field !== 'description'
			)
			.map(entry => {
				const sourceLinks = renderResearchSourceRefs(company, entry);
				const wide =
					entry.field === 'business_activity'
						? ' is-wide'
						: '';
				return `
					<div class="ai-sales-research-identity-item${wide}">
						<dt>${escapeHtml(researchIdentityFieldLabel(entry.field))}</dt>
						<dd>
							<span class="ai-sales-research-identity-value">${escapeHtml(entry.value || '—')}</span>
							<span class="ai-sales-research-identity-meta">${researchStateIndicator(entry.state, entry.strength)}${sourceLinks}</span>
						</dd>
					</div>`;
			})
			.join('');
		return `
			<div class="ai-sales-research-block">
				<h4 class="ai-sales-research-block-title">${escapeHtml(researchTr('identity_fields', 'Identity fields'))}</h4>
				<dl class="ai-sales-research-identity-grid">${items}</dl>
			</div>`;
	}

	function hasPreviousVerifiedResearch(company) {
		const vm = researchViewModel(company);
		return (vm.fields || []).some(
			entry => entry.state === 'verified' && entry.value
		) || ((vm.claims && vm.claims.verified) || []).length > 0;
	}

	// Latest attempt, rendered from its own canonical
	// section and kept visually separate from the preserved
	// previous research above it.
	function renderLatestResearchAttempt(company, diagnosticsHtml = '') {
		const attempt = researchViewModel(company).latest_attempt;
		if (!attempt || !hasPreviousVerifiedResearch(company)) {
			return '';
		}
		const findings = [
			...((attempt.claims && attempt.claims.verified) || []),
			...((attempt.claims && attempt.claims.inferred) || [])
		];
		const findingItems = findings
			.map(claim => renderResearchClaimItem(company, claim))
			.join('');
		const unknownItems = (attempt.unknowns || [])
			.map(unknown => researchUnknownText(unknown))
			.filter(Boolean)
			.map(text => `
				<li class="ai-sales-research-claim is-unknown">
					<span class="ai-sales-research-claim-icon">${researchIcon('unknown')}</span>
					<span class="ai-sales-research-claim-body"><span class="ai-sales-research-claim-text">${escapeHtml(text)}</span></span>
				</li>`)
			.join('');
		return `
			<div class="ai-sales-research-latest">
				<div class="ai-sales-research-latest-header">
					<h4>${researchIcon('clock')}<span>${escapeHtml(researchTr('latest_attempt', 'Latest research attempt'))}</span></h4>
					${attempt.attempted_at ? `<time>${escapeHtml(researchTr('attempted_at', 'Attempted'))} ${escapeHtml(attempt.attempted_at)}</time>` : ''}
				</div>
				${findingItems ? `<ul class="ai-sales-research-claim-list">${findingItems}</ul>` : ''}
				${unknownItems ? `<p class="ai-sales-research-latest-note">${escapeHtml(researchTr('latest_unknowns', 'Still unknown after the latest attempt'))}</p><ul class="ai-sales-research-claim-list">${unknownItems}</ul>` : ''}
				${diagnosticsHtml}
			</div>`;
	}

	function renderManualIdentityCorrectionToggle() {
		return `
			<button
				type="button"
				class="ai-sales-research-btn ai-sales-research-btn--secondary"
				data-identity-correction-toggle
				aria-expanded="false"
				aria-controls="ai-sales-identity-correction-form"
			>
				${researchIcon('pencil')}
				<span>${escapeHtml(researchTr('correct_identity', 'Correct identity manually'))}</span>
			</button>`;
	}

	function renderManualIdentityCorrectionForm(company) {
		const maxLengths = {
			verified_name: 255,
			country: 100,
			country_code: 3,
			city: 150,
			industry: 150,
			business_activity: 10000,
			language: 10,
			description: 10000
		};
		const inputs = RESEARCH_IDENTITY_FIELDS.map(field => {
			const value = company[field] || '';
			const label = researchIdentityFieldLabel(field);
			const inputId = `ai-sales-identity-${field}`;
			const wide =
				field === 'business_activity' ||
				field === 'description'
					? ' is-wide'
					: '';
			const control =
				field === 'business_activity' ||
				field === 'description'
					? `<textarea id="${inputId}" data-identity-field="${field}" data-original="${escapeHtml(value)}" maxlength="${maxLengths[field]}" rows="2">${escapeHtml(value)}</textarea>`
					: `<input id="${inputId}" type="text" data-identity-field="${field}" data-original="${escapeHtml(value)}" maxlength="${maxLengths[field]}" value="${escapeHtml(value)}" autocomplete="off">`;
			return `
				<div class="ai-sales-research-correction-field${wide}">
					<label for="${inputId}">${escapeHtml(label)}</label>
					${control}
				</div>`;
		}).join('');
		return `
			<div
				id="ai-sales-identity-correction-form"
				class="ai-sales-research-correction"
				data-identity-correction-form
				hidden
			>
				<p class="ai-sales-research-correction-hint">${escapeHtml(researchTr('correct_identity_hint', 'Corrected fields become manually verified and research will not overwrite them.'))}</p>
				<div class="ai-sales-research-correction-grid">${inputs}</div>
				<div class="ai-sales-research-correction-actions">
					<button type="button" class="ai-sales-research-btn ai-sales-research-btn--primary button-style-agree" data-identity-correction-save>
						<span>${escapeHtml(researchTr('save_correction', 'Save correction'))}</span>
					</button>
					<button type="button" class="ai-sales-research-btn ai-sales-research-btn--secondary" data-identity-correction-cancel>
						<span>${escapeHtml(researchTr('cancel', 'Cancel'))}</span>
					</button>
				</div>
			</div>`;
	}

	function bindManualIdentityCorrection(company) {
		const salesCompanyId = Number(company.sales_company_id);
		const container = document.getElementById(
			'ai-sales-company-research'
		);
		if (!container || salesCompanyId <= 0) {
			return;
		}
		const toggle = container.querySelector(
			'[data-identity-correction-toggle]'
		);
		const form = container.querySelector(
			'[data-identity-correction-form]'
		);
		const saveButton = container.querySelector(
			'[data-identity-correction-save]'
		);
		const cancelButton = container.querySelector(
			'[data-identity-correction-cancel]'
		);
		if (!toggle || !form || !saveButton || !cancelButton) {
			return;
		}
		const inputs = [
			...form.querySelectorAll('[data-identity-field]')
		];
		const setOpen = open => {
			form.hidden = !open;
			toggle.setAttribute(
				'aria-expanded',
				open ? 'true' : 'false'
			);
			if (open) {
				inputs[0]?.focus?.();
			}
		};
		toggle.addEventListener('click', () => {
			setOpen(form.hidden);
		});
		form.addEventListener?.('keydown', event => {
			if (event.key === 'Escape') {
				setOpen(false);
				toggle.focus?.();
			}
		});
		cancelButton.addEventListener('click', () => {
			inputs.forEach(input => {
				input.value = input.dataset.original || '';
			});
			setOpen(false);
			toggle.focus?.();
		});
		saveButton.addEventListener('click', async () => {
			const fields = {};
			inputs.forEach(input => {
				const value = input.value.trim();
				if (
					value !== '' &&
					value !==
						(input.dataset.original || '').trim()
				) {
					fields[input.dataset.identityField] = value;
				}
			});
			if (Object.keys(fields).length === 0) {
				alert(
					researchTr(
						'no_identity_changes',
						'No identity changes to save.'
					)
				);
				return;
			}
			const originalText = saveButton.textContent;
			saveButton.disabled = true;
			cancelButton.disabled = true;
			toggle.disabled = true;
			saveButton.textContent = researchTr(
				'saving',
				'Saving...'
			);
			try {
				const response = await fetch(
					'api/correct_sales_company_identity.php',
					{
						method: 'POST',
						headers: {
							'Accept': 'application/json',
							'Content-Type': 'application/json'
						},
						body: JSON.stringify({
							sales_company_id: salesCompanyId,
							fields
						})
					}
				);
				const responseText = await response.text();
				let data;
				try {
					data = JSON.parse(responseText);
				} catch (error) {
					throw new Error(
						researchTr('server_http_error', 'Server returned HTTP {status} instead of JSON.').replace('{status}', response.status)
					);
				}
				if (!response.ok || !data.success) {
					throw new Error(
						data.message ||
							researchTr(
								'correction_failed',
								'Could not save the correction.'
							)
					);
				}
				await refreshCompanyDetails(salesCompanyId);
			} catch (error) {
				console.error(
					'Error correcting company identity:',
					error
				);
				alert(
					error.message ||
						researchTr(
							'correction_failed',
							'Could not save the correction.'
						)
				);
				// Keep the typed correction visible so it
				// can be fixed and retried.
				saveButton.disabled = false;
				cancelButton.disabled = false;
				toggle.disabled = false;
				saveButton.textContent = originalText;
			}
		});
	}

	function stripHtmlTags(value) {
		return String(value || '')
			.replace(/<[^>]*>/g, '')
			.trim();
	}

	// Re-run/retry/start control for the research card.
	// COMPLETED, FAILED and INSUFFICIENT_EVIDENCE are
	// existing prospects: their button queues an
	// asynchronous research-only re-run (HTTP 202 +
	// polling), without automatically qualifying,
	// searching contacts or creating leads/outreach
	// again. PENDING keeps the synchronous full
	// first-research workflow. While a run is in
	// progress the control is rendered disabled; the
	// server also allows only one active job per company.
	function renderResearchRunButton(company, status) {
		const salesCompanyId = Number(
			company.sales_company_id
		);
		if (status === 'RESEARCHING') {
			return `
				<button
					type="button"
					class="ai-sales-research-btn ai-sales-research-btn--primary button-style-agree is-busy"
					data-research-company-id="${salesCompanyId}"
					data-research-only="1"
					aria-busy="true"
					disabled
				>
					${researchIcon('refresh')}
					<span data-research-button-label>${escapeHtml(researchTr('rerun_research', 'Re-run research'))}</span>
				</button>`;
		}
		const researchOnly = status !== 'PENDING';
		const label =
			status === 'PENDING'
				? researchTr('start_research', 'Start research')
				: status === 'COMPLETED'
					? researchTr('rerun_research', 'Re-run research')
					: researchTr('retry_research', 'Retry research');
		return `
			<button
				type="button"
				class="ai-sales-research-btn ai-sales-research-btn--primary button-style-agree"
				data-research-company-id="${salesCompanyId}"
				${researchOnly ? 'data-research-only="1"' : ''}
			>
				${researchIcon('refresh')}
				<span data-research-button-label>${escapeHtml(label)}</span>
			</button>`;
	}

	function renderResearchCardHeader(company, status) {
		const name =
			company.verified_name ||
			company.company_name ||
			researchTr('company_research', 'Company Research');
		const nameEntry = researchIdentityFields(company).find(
			entry => entry.field === 'verified_name'
		);
		const nameVerified =
			Boolean(company.verified_name) &&
			nameEntry?.state === 'verified';
		const websiteUrl = safeCompanyWebsiteUrl(
			company.website
		);
		const websiteDomain = websiteUrl
			? researchSourceDomain(websiteUrl)
			: null;
		return `
			<div class="ai-sales-research-header">
				<span class="ai-sales-research-header-icon">${researchIcon('building')}</span>
				<div class="ai-sales-research-header-main">
					<p class="ai-sales-research-eyebrow">${escapeHtml(researchTr('company_research', 'Company Research'))}</p>
					<h3 class="ai-sales-research-company-name">
						<span>${escapeHtml(name)}</span>
						${nameVerified ? researchStateIndicator('verified', nameEntry.strength) : ''}
					</h3>
					<div class="ai-sales-research-header-meta">
						${websiteUrl && websiteDomain ? `<a class="ai-sales-research-website" href="${escapeHtml(websiteUrl)}" target="_blank" rel="noopener noreferrer" aria-label="${escapeHtml(researchTr('open_website', 'Open website'))}: ${escapeHtml(websiteDomain)}">${researchIcon('link')}<span>${escapeHtml(websiteDomain)}</span>${researchIcon('external')}</a>` : ''}
						${company.researched_at ? `<span class="ai-sales-research-researched-at">${researchIcon('clock')}<span>${escapeHtml(researchTr('researched_at', 'Researched'))} ${escapeHtml(company.researched_at)}</span></span>` : ''}
					</div>
				</div>
				<span class="${getResearchStatusBubble(status)} ai-sales-research-status">${escapeHtml(researchStatusLabel(status))}</span>
			</div>`;
	}

	function renderResearchLead(company) {
		const summary = String(
			company.research_summary || ''
		).trim();
		const description = stripHtmlTags(
			company.description || ''
		);
		const lead = summary || description;
		if (!lead) {
			return '';
		}
		return `
			<div class="ai-sales-research-lead">
				<h4 class="ai-sales-research-block-title">${escapeHtml(researchTr('research_summary', 'Summary'))}</h4>
				<p id="ai-sales-research-summary" class="ai-sales-research-summary-text">${escapeHtml(lead)}</p>
				<button type="button" class="ai-sales-read-more" data-research-summary-toggle aria-expanded="false" aria-controls="ai-sales-research-summary" hidden>${escapeHtml(researchTr('read_more', 'Read more'))}</button>
			</div>`;
	}

	function renderResearchInventoryContext(company) {
		const context = String(
			company.research_inventory_context || ''
		).trim();
		if (!context) {
			return '';
		}
		return `
			<div class="ai-sales-research-inventory">
				<h4 class="ai-sales-research-block-title">${escapeHtml(researchTr('inventory_context', 'Inventory context'))}</h4>
				<p>${escapeHtml(context)}</p>
			</div>`;
	}

	// Test hooks, same pattern as __aiSalesGeneratingHtml.
	window.__aiSalesRenderCompanyResearch = company =>
		renderCompanyResearch(company);
	window.__aiSalesRenderCompanyQualification = company =>
		renderCompanyQualification(company);
	window.__aiSalesResearchJob = {
		submit: submitResearchRerun,
		poll: pollResearchJob,
		recover: recoverResearchJob,
		diagnosticsHtml: researchDiagnosticsHtml,
		progressHtml: researchProgressHtml
	};
	window.__aiSalesRenderContacts =
		(company, contacts, options) =>
			renderContactsSection(company, contacts, options);
	window.__aiSalesRenderSalesContact = contact =>
		renderSalesContact(contact);
	window.__aiSalesContactDiscovery = {
		submit: submitContactDiscovery,
		poll: pollContactDiscoveryJob,
		recover: recoverContactDiscovery,
		progressHtml: contactDiscoveryProgressHtml,
		renderSection: renderContactsSection,
		renderContact: renderSalesContact
	};

	function renderCompanyResearch(company) {
		const status = String(
			company.research_status || 'PENDING'
		).toUpperCase();
		const header = renderResearchCardHeader(company, status);
		const jobStatus =
			'<div id="ai-sales-research-job-status" class="ai-sales-research-job-status"></div>';
		const actions = (withManual = true) => `
			<div class="ai-sales-research-actions">
				${renderResearchRunButton(company, status)}
				${withManual ? renderManualIdentityCorrectionToggle() : ''}
			</div>
			${withManual ? renderManualIdentityCorrectionForm(company) : ''}`;
		const shell = body => `
			<section
				class="ai-sales-card ai-sales-research-card"
				id="ai-sales-company-research"
				aria-label="${escapeHtml(researchTr('company_research', 'Company Research'))}"
			>
				${header}
				${body}
			</section>`;

		if (status === 'RESEARCHING') {
			return shell(`
				${researchProgressHtml('processing', researchTr('researching', 'Researching...'))}
				${jobStatus}
				${actions(false)}
			`);
		}

		if (status === 'FAILED') {
			return shell(`
				<div class="ai-sales-research-alert ai-sales-research-alert--error" role="alert">
					${researchIcon('warning')}
					<p>${escapeHtml(researchTr('research_failed', 'Company research could not be completed.'))}</p>
				</div>
				${renderResearchDiagnostics(company)}
				${jobStatus}
				${actions()}
			`);
		}

		if (status === 'PENDING') {
			return shell(`
				<div class="ai-sales-research-alert ai-sales-research-alert--neutral" role="status">
					${researchIcon('clock')}
					<p>${escapeHtml(researchTr('waiting_research', 'Waiting for company research.'))}</p>
				</div>
				${jobStatus}
				${actions()}
			`);
		}

		if (status === 'INSUFFICIENT_EVIDENCE') {
			const diagnosticsHtml =
				renderResearchDiagnostics(company);
			const latestHtml = renderLatestResearchAttempt(
				company,
				diagnosticsHtml
			);
			const hasPrevious =
				hasPreviousVerifiedResearch(company);
			// Unknowns repeated by the latest attempt are
			// shown there once, not again as previous ones.
			return shell(`
				<div class="ai-sales-research-alert ai-sales-research-alert--warning" role="status">
					${researchIcon('warning')}
					<p>${escapeHtml(researchTr('insufficient_evidence_message', "Not enough verified evidence was found to confirm this company's identity. Qualification was not run and any previous research was kept unchanged."))}</p>
				</div>
				<div class="ai-sales-research-previous">
					<h4 class="ai-sales-research-section-title">${escapeHtml(hasPrevious ? researchTr('previous_evidence', 'Previous verified evidence') : researchTr('latest_attempt', 'Latest research attempt'))}</h4>
					${renderResearchLead(company)}
					${renderResearchIdentityFields(company)}
					${renderResearchClaims(company)}
					${renderResearchSources(company)}
				</div>
				${latestHtml || diagnosticsHtml}
				${jobStatus}
				${actions()}
			`);
		}

		// COMPLETED (and any legacy status with research).
		return shell(`
			${renderResearchLead(company)}
			${renderResearchInventoryContext(company)}
			${renderResearchIdentityFields(company)}
			${renderResearchClaims(company)}
			${renderResearchSources(company)}
			${renderResearchDiagnostics(company)}
			${jobStatus}
			${actions()}
		`);
	}

	// Qualification status badge: dedicated classes (not
	// the generic bubble-success/warning palette) so the
	// screenshot contract holds in every state — COMPLETED
	// green, STALE amber, PROCESSING blue, FAILED red,
	// INSUFFICIENT purple, PENDING/WAITING neutral — with
	// AA contrast in CSS.
	function qualificationStatusBadge(state, label) {
		return `<span class="bubble ai-sales-qualification-status ai-sales-qualification-status--${state}">${escapeHtml(label)}</span>`;
	}

	// Qualification level is a stored enum; display it
	// localized instead of the raw HIGH/MEDIUM/LOW code.
	function qualificationLevelLabel(level) {
		const normalized = String(level || '')
			.trim()
			.toLowerCase();
		if (!normalized) {
			return '';
		}
		return researchTr(
			`level_${normalized}`,
			String(level).toUpperCase()
		);
	}

	// HIGH / MEDIUM / LOW stay visually distinct (blue /
	// amber / red); green is reserved for the COMPLETED
	// status badge and verified evidence.
	function qualificationLevelBadge(level) {
		const normalized = String(level || '')
			.trim()
			.toUpperCase();
		const state = ['HIGH', 'MEDIUM', 'LOW']
			.includes(normalized)
			? normalized.toLowerCase()
			: 'unknown';
		return `<span class="bubble ai-sales-qualification-level-badge ai-sales-qualification-level-badge--${state}">${escapeHtml(qualificationLevelLabel(level) || '-')}</span>`;
	}

	// Evidence-based qualification payload: the primary
	// Score is the business fit; evidence confidence and
	// contact readiness are supplementary indicators, and
	// qualification_breakdown carries the per-criterion
	// contributions (array or JSON string) behind them.
	// Missing values stay missing — never rendered as 0,
	// so an unscored company cannot look like a poor fit.
	function qualificationNumber(value) {
		if (
			value === null ||
			value === undefined ||
			value === ''
		) {
			return null;
		}
		const number = Number(value);
		return Number.isFinite(number) ? number : null;
	}

	function qualificationScoreText(value) {
		const number = qualificationNumber(value);
		return number === null
			? '-'
			: String(Math.round(number * 100) / 100);
	}

	function qualificationBreakdown(company, which) {
		// Historical score breakdown and latest-attempt
		// breakdown are separate canonical facts.
		const qualification =
			researchViewModel(company).qualification || {};
		let raw = which === 'latest_attempt'
			? qualification.latest_attempt?.breakdown
			: which === 'historical'
				? qualification.historical?.breakdown
				: company.qualification_breakdown;
		if (raw === undefined || raw === null) {
			const plain = company.qualification_breakdown;
			const plainObject = plain && typeof plain === 'object'
				&& !Array.isArray(plain) ? plain : null;
			const isWrapper = plainObject
				&& (plainObject.historical !== undefined
					|| plainObject.latest_attempt !== undefined);
			if (!which || isWrapper) {
				raw = plain;
			} else if (
				which === 'historical'
				&& String(company.qualification_status || '').toUpperCase() !== 'INSUFFICIENT'
			) {
				raw = plain;
			} else if (
				which === 'latest_attempt'
				&& String(company.qualification_status || '').toUpperCase() === 'INSUFFICIENT'
			) {
				raw = plain;
			}
		}
		if (typeof raw === 'string') {
			try {
				raw = JSON.parse(raw);
			} catch (error) {
				return [];
			}
		}
		if (
			raw &&
			!Array.isArray(raw) &&
			(raw.historical !== undefined
				|| raw.latest_attempt !== undefined)
		) {
			raw = which === 'latest_attempt'
				? raw.latest_attempt
				: raw.historical;
		}
		if (
			raw &&
			!Array.isArray(raw) &&
			Array.isArray(raw.contributions)
		) {
			raw = raw.contributions;
		}
		if (!Array.isArray(raw)) {
			return [];
		}
		return raw.filter(item =>
			item &&
			typeof item === 'object' &&
			!Array.isArray(item)
		);
	}

	// Compact supplementary indicators under the approved
	// summary cards; only dimensions actually scored are
	// shown, smaller than the primary Score/Qualification.
	function renderQualificationIndicators(company, stale, dimensions) {
		const indicators = [
			[
				'evidence_confidence',
				'Evidence confidence',
				dimensions?.evidence_confidence ?? company.evidence_confidence_score
			],
			[
				'contact_readiness',
				'Contact readiness',
				dimensions?.contact_readiness ?? company.contact_readiness_score
			]
		].filter(([, , value]) =>
			qualificationNumber(value) !== null
		);
		if (indicators.length === 0) {
			return '';
		}
		return `
			<div class="ai-sales-qualification-indicators${stale ? ' ai-sales-qualification-indicators--stale' : ''}">
				${indicators.map(([key, label, value]) => `
					<div class="ai-sales-qualification-indicator">
						<span>${escapeHtml(researchTr(key, label))}</span>
						<strong>${escapeHtml(qualificationScoreText(value))}<small> / 100</small></strong>
					</div>`).join('')}
			</div>`;
	}

	function qualificationContributionSources(item) {
		let urls = item.source_urls;
		if (typeof urls === 'string') {
			try {
				const parsed = JSON.parse(urls);
				urls = Array.isArray(parsed)
					? parsed
					: [urls];
			} catch (error) {
				urls = [urls];
			}
		}
		if (!Array.isArray(urls)) {
			return '';
		}
		const items = urls
			.map(url => String(url ?? '').trim())
			.filter(Boolean)
			.map(url => {
				const safeUrl = safeResearchSourceUrl(url);
				if (!safeUrl) {
					// Never link an unsafe scheme; the raw
					// value stays visible only as text.
					return `<li><span class="ai-sales-qualification-source-text">${escapeHtml(url)}</span></li>`;
				}
				const label = researchSourceDomain(safeUrl) ||
					researchTr('open_source', 'Open source');
				return `<li><a href="${escapeHtml(safeUrl)}" target="_blank" rel="noopener noreferrer" title="${escapeHtml(url)}">${escapeHtml(label)}</a></li>`;
			});
		if (items.length === 0) {
			return '';
		}
		return `
			<div class="ai-sales-qualification-sources">
				<span>${escapeHtml(researchTr('sources_evidence', 'Sources & evidence'))}</span>
				<ul>${items.join('')}</ul>
			</div>`;
	}

	// Localized enum label with a sentence-case fallback
	// for backend codes without a translation yet.
	function qualificationEnumLabel(prefix, value) {
		const label = aiSalesEnumLabel(prefix, value);
		return label.charAt(0).toUpperCase() + label.slice(1);
	}

	function renderQualificationContribution(item) {
		const criterion = String(item.criterion || '').trim();
		const points = qualificationNumber(item.points);
		const rawMaxPoints =
			qualificationNumber(item.max_points);
		// Penalty/adjustment contributions carry no max;
		// "-5 / 0" would misread as a failed criterion.
		const maxPoints = rawMaxPoints !== null &&
			rawMaxPoints > 0
			? rawMaxPoints
			: null;
		const pointsText = points === null
			? '-'
			: qualificationScoreText(points);
		// A persisted normal contribution above its maximum
		// is an integrity defect: surface it as such instead
		// of rendering an impossible "25 / 15" or silently
		// clamping the stored value.
		const kind = String(item.kind || (maxPoints === null
			? 'adjustment'
			: 'normal'));
		const exceedsMaximum = kind === 'normal'
			&& points !== null
			&& maxPoints !== null
			&& (points < 0 || points > maxPoints);
		const pointsLabel = exceedsMaximum
			? `${pointsText} (${researchTr('qualification_points_exceed_maximum', 'exceeds maximum')} ${qualificationScoreText(maxPoints)})`
			: maxPoints === null
				? pointsText
				: `${pointsText} / ${qualificationScoreText(maxPoints)}`;
		const pointsAria = maxPoints === null
			? pointsText
			: researchTr(
				'qualification_points_of',
				'{points} of {max} points'
			)
				.replace('{points}', pointsText)
				.replace(
					'{max}',
					qualificationScoreText(maxPoints)
				);
		const evidence = (Array.isArray(item.evidence)
			? item.evidence
			: [item.evidence])
			.map(value =>
				typeof value === 'string'
					? value.trim()
					: ''
			)
			.filter(Boolean);
		const verification = String(
			item.verification_status || ''
		).trim();
		const verificationClass = verification
			.toLowerCase()
			.replace(/[^a-z0-9_-]+/g, '_');
		const reasonCode = String(
			item.reason_code || ''
		).trim();
		return `
			<li class="ai-sales-qualification-contribution">
				<div class="ai-sales-qualification-contribution-head">
					<span class="ai-sales-qualification-criterion">${escapeHtml(criterion ? qualificationEnumLabel('qualification_criterion_', criterion) : '-')}</span>
					<span class="ai-sales-qualification-points" aria-label="${escapeHtml(pointsAria)}">${escapeHtml(pointsLabel)}</span>
				</div>
				${evidence.map(text => `<p class="ai-sales-qualification-evidence"><strong>${escapeHtml(researchTr('qualification_evidence', 'Evidence'))}</strong> ${escapeHtml(text)}</p>`).join('')}
				${verification || reasonCode ? `
					<div class="ai-sales-qualification-contribution-meta">
						${verification ? `<span class="ai-sales-qualification-verification ai-sales-qualification-verification--${escapeHtml(verificationClass)}">${escapeHtml(qualificationEnumLabel('qualification_verification_', verification))}</span>` : ''}
						${reasonCode ? `<span class="ai-sales-qualification-reason-code">${escapeHtml(qualificationEnumLabel('qualification_reason_code_', reasonCode))}</span>` : ''}
					</div>` : ''}
				${qualificationContributionSources(item)}
			</li>`;
	}

	// Collapsible scoring breakdown grouped by dimension,
	// in payload order, with per-dimension point totals.
	function renderQualificationBreakdown(company, which) {
		const contributions =
			qualificationBreakdown(company, which);
		if (contributions.length === 0) {
			return '';
		}
		const groups = new Map();
		for (const item of contributions) {
			const dimension =
				String(item.dimension || '').trim() ||
				'general';
			if (!groups.has(dimension)) {
				groups.set(dimension, []);
			}
			groups.get(dimension).push(item);
		}
		const groupsHtml = [...groups.entries()]
			.map(([dimension, items]) => {
				let points = 0;
				let maxPoints = 0;
				let hasPoints = false;
				let hasMax = false;
				for (const item of items) {
					const itemPoints =
						qualificationNumber(item.points);
					const itemMax =
						qualificationNumber(item.max_points);
					if (itemPoints !== null) {
						points += itemPoints;
						hasPoints = true;
					}
					if (itemMax !== null) {
						maxPoints += itemMax;
						hasMax = true;
					}
				}
				const hasInvalid = items.some(item => {
					const itemPoints = qualificationNumber(item.points);
					const itemMax = qualificationNumber(item.max_points);
					const itemKind = String(item.kind || (itemMax > 0
						? 'normal'
						: 'adjustment'));
					return itemKind === 'normal'
						&& itemPoints !== null
						&& itemMax !== null
						&& itemMax > 0
						&& (itemPoints < 0 || itemPoints > itemMax);
				});
				const total = hasPoints
					? qualificationScoreText(points) +
						(hasInvalid
							? ` (${researchTr('qualification_points_exceed_maximum', 'exceeds maximum')} ${qualificationScoreText(maxPoints)})`
							: hasMax
								? ` / ${qualificationScoreText(maxPoints)}`
								: '')
					: '';
				return `
					<div class="ai-sales-qualification-dimension">
						<div class="ai-sales-qualification-dimension-head">
							<h4>${escapeHtml(qualificationEnumLabel('qualification_dimension_', dimension))}</h4>
							${total ? `<span class="ai-sales-qualification-points">${escapeHtml(total)}</span>` : ''}
						</div>
						<ul class="ai-sales-qualification-contributions">
							${items.map(renderQualificationContribution).join('')}
						</ul>
					</div>`;
			})
			.join('');
		return `
			<details class="ai-sales-qualification-breakdown">
				<summary>${escapeHtml(researchTr('qualification_breakdown', 'Scoring breakdown'))}</summary>
				<div class="ai-sales-qualification-breakdown-body">
					${groupsHtml}
				</div>
			</details>`;
	}

	// Persisted preliminary state from the canonical
	// contract, rendered verbatim after refresh/navigation.
	// Never inferred from research status in JavaScript.
	function qualificationPreliminary(company, which) {
		const qualification =
			researchViewModel(company).qualification || {};
		if (which === 'latest_attempt') {
			return qualification.latest_attempt?.preliminary
				?? null;
		}
		return qualification.preliminary
			?? company.qualification_preliminary
			?? null;
	}

	function renderQualificationPreliminary(company, which) {
		if (qualificationPreliminary(company, which) !== true) {
			return '';
		}
		return `
			<p class="ai-sales-qualification-preliminary" role="status">
				<strong>${escapeHtml(researchTr('qualification_preliminary', 'Preliminary qualification'))}</strong>
				${escapeHtml(researchTr('qualification_preliminary_message', 'This assessment is preliminary: the available evidence is limited and the score may change after new research.'))}
			</p>`;
	}

	function renderQualificationIntegrity(company, which) {
		const qualification =
			researchViewModel(company).qualification || {};
		const integrity = which === 'latest_attempt'
			? qualification.latest_attempt?.breakdown_integrity
			: qualification.breakdown_integrity
				?? company.qualification_breakdown_integrity;
		if (!integrity || integrity.valid !== false) {
			return '';
		}
		return `
			<p class="ai-sales-qualification-integrity" role="alert">
				${escapeHtml(researchTr('qualification_breakdown_integrity_warning', 'The stored scoring breakdown contains inconsistent contributions; re-qualify to regenerate it.'))}
			</p>`;
	}

	// Compact collapsible qualification history below the
	// scoring breakdown, lazy-loaded from the bounded
	// read-only history endpoint on first open.
	function renderQualificationHistory(company) {
		const companyId = Number(company.sales_company_id);
		if (!Number.isFinite(companyId) || companyId <= 0) {
			return '';
		}
		return `
			<details class="ai-sales-qualification-history" data-qualification-history="${companyId}">
				<summary>${escapeHtml(researchTr('qualification_history', 'Qualification history'))}</summary>
				<div class="ai-sales-qualification-history-body" data-qualification-history-body>
					<p class="ai-sales-qualification-history-empty">${escapeHtml(researchTr('qualification_history_loading', 'Loading history...'))}</p>
				</div>
			</details>`;
	}

	function renderQualificationHistoryEntries(entries) {
		if (!Array.isArray(entries) || entries.length === 0) {
			return `<p class="ai-sales-qualification-history-empty">${escapeHtml(researchTr('qualification_history_empty', 'No qualification history recorded yet.'))}</p>`;
		}
		return `<ul class="ai-sales-qualification-history-list">${entries.map(entry => {
			const badges = [];
			if (entry.is_current) {
				badges.push(researchTr('qualification_history_current', 'Current'));
			} else {
				badges.push(researchTr('qualification_history_historical', 'Historical'));
			}
			if (entry.preliminary === true) {
				badges.push(researchTr('qualification_preliminary', 'Preliminary qualification'));
			}
			if (String(entry.outcome || '').toUpperCase() === 'INSUFFICIENT_EVIDENCE') {
				badges.push(researchTr('status_insufficient', 'INSUFFICIENT'));
			}
			const score = qualificationNumber(entry.business_fit);
			return `
				<li class="ai-sales-qualification-history-entry">
					<div class="ai-sales-qualification-history-head">
						<strong>${score === null ? '-' : escapeHtml(qualificationScoreText(score))}<small> / 100</small></strong>
						<span>${escapeHtml(qualificationLevelLabel(entry.level) || '-')}</span>
						${badges.map(badge => `<span class="bubble ai-sales-qualification-history-badge">${escapeHtml(badge)}</span>`).join('')}
					</div>
					<p class="ai-sales-qualification-history-meta">
						${escapeHtml(entry.qualified_at || '')}
						${entry.model_version ? ` · ${escapeHtml(entry.model_version)}` : ''}
						${entry.evidence_confidence !== null && entry.evidence_confidence !== undefined ? ` · ${escapeHtml(researchTr('evidence_confidence', 'Evidence confidence'))} ${escapeHtml(qualificationScoreText(entry.evidence_confidence))}` : ''}
						${entry.contact_readiness !== null && entry.contact_readiness !== undefined ? ` · ${escapeHtml(researchTr('contact_readiness', 'Contact readiness'))} ${escapeHtml(qualificationScoreText(entry.contact_readiness))}` : ''}
					</p>
					${entry.reason ? `<p class="ai-sales-qualification-history-reason">${escapeHtml(entry.reason)}</p>` : ''}
				</li>`;
		}).join('')}</ul>`;
	}

	async function loadQualificationHistory(details) {
		if (!details || details.dataset.historyLoaded === '1') {
			return;
		}
		details.dataset.historyLoaded = '1';
		const companyId = Number(details.dataset.qualificationHistory);
		const body = details.querySelector('[data-qualification-history-body]');
		try {
			const response = await fetch(
				`api/get_sales_qualification_history.php?sales_company_id=${companyId}&limit=20`,
				{ headers: { 'Accept': 'application/json' } }
			);
			const data = await response.json();
			if (!response.ok || !data.success) {
				throw new Error(data.message || 'history');
			}
			if (body && details.isConnected) {
				body.innerHTML = renderQualificationHistoryEntries(
					data.data?.history
				);
			}
		} catch (error) {
			details.dataset.historyLoaded = '';
			if (body && details.isConnected) {
				body.innerHTML = `<p class="ai-sales-qualification-history-empty">${escapeHtml(researchTr('qualification_history_failed', 'Could not load qualification history.'))}</p>`;
			}
		}
	}

	// Explicit qualify action; the existing details-view
	// handler binds [data-qualify-company-id].
	function renderQualifyButton(company, key, fallback) {
		const companyId =
			Number(company.sales_company_id);
		if (
			!Number.isFinite(companyId) ||
			companyId <= 0
		) {
			return '';
		}
		return `
			<div class="ai-sales-research-actions ai-sales-qualification-actions">
				<button type="button" class="ai-sales-research-btn ai-sales-research-btn--primary button-style-agree" data-qualify-company-id="${companyId}">
					${researchIcon('refresh')}
					<span>${escapeHtml(researchTr(key, fallback))}</span>
				</button>
			</div>`;
	}

	function renderQualificationModelVersion(company) {
		const version = String(
			company.qualification_model_version ?? ''
		).trim();
		if (!version) {
			return '';
		}
		return `<p class="ai-sales-qualification-date ai-sales-qualification-model">${escapeHtml(researchTr('qualification_model_version', 'Model version'))}: ${escapeHtml(version)}</p>`;
	}

	// Company Qualification card, per Lorenz's screenshot:
	// white container, subtle border, rounded corners,
	// title left with a compact status badge right, a
	// divider, two equal soft-neutral cards side by side
	// (Score large and bold with a small /100, and
	// Qualification with a compact level badge), a
	// full-width soft Reason panel with a bold label, and
	// the timestamp small and muted at the bottom.
	// Presentation only: persisted score/level/reason and
	// canonical staleness are rendered as stored.
	function renderCompanyQualification(company) {
		const status = String(
			company.qualification_status || 'PENDING'
		).toUpperCase();
		const researchStatus = String(
			company.research_status || ''
		).toUpperCase();
		const level = String(
			company.qualification_level || ''
		).toUpperCase();
		const header = badge => `
			<div class="ai-sales-header ai-sales-qualification-header">
				<h3>${escapeHtml(researchTr('company_qualification', 'Company Qualification'))}</h3>
				${badge}
			</div>`;
		const shell = (state, body) => `
			<section
				class="ai-sales-card ai-sales-qualification-card"
				id="ai-sales-company-qualification"
				data-qualification-status="${state}"
				aria-label="${escapeHtml(researchTr('company_qualification', 'Company Qualification'))}"
			>
				${body}
			</section>`;
		// Primary Score is the business fit; legacy rows
		// without it fall back to qualification_score.
		const scoreText = () =>
			qualificationScoreText(
				qualificationNumber(
					company.business_fit_score
				) !== null
					? company.business_fit_score
					: company.qualification_score
			);
		// The two equal soft-neutral summary cards.
		const summaryCards = stale => `
			<div class="ai-sales-qualification-summary${stale ? ' ai-sales-qualification-summary--stale' : ''}">
				<div class="ai-sales-qualification-score">
					<span>${escapeHtml(stale
						? researchTr('previous_qualification', 'Previous qualification')
						: researchTr('qualification_score', 'Score'))}</span>
					<strong>${escapeHtml(scoreText())}<small> / 100</small></strong>
				</div>
				<div class="ai-sales-qualification-level">
					<span>${escapeHtml(researchTr('qualification_level', 'Qualification'))}</span>
					${qualificationLevelBadge(level)}
				</div>
			</div>`;
		const reasonPanel = (label, text) => `
			<div class="ai-sales-qualification-reason">
				<strong>${escapeHtml(label)}</strong>
				<p>${escapeHtml(text)}</p>
			</div>`;
		const dateLine = () => `
			${company.qualified_at ? `<p class="ai-sales-qualification-date">${escapeHtml(researchTr('qualified_at', 'Qualified'))}: ${escapeHtml(company.qualified_at)}</p>` : ''}`;

		// A previous score stays visible only as historical
		// and stale whenever the latest research is
		// insufficient, failed, pending/researching, or newer
		// than the qualification — never as the current
		// result.  Score, level and qualified_at are kept.
		const staleness = qualificationStaleness(company);
		const staleShell = extra => {
			const reason = {
				contacts_changed: researchTr('qualification_stale_contacts', 'Contact information changed since this qualification.'),
				identity_changed: researchTr('qualification_stale_identity', 'Company identity changed since this qualification.'),
				model_version_mismatch: researchTr('qualification_stale_model', 'The qualification model changed since this score.'),
				missing_snapshot: researchTr('qualification_stale_legacy', 'This historical score predates evidence-based qualification.'),
				research_changed: researchTr('qualification_stale_newer', 'A newer research run superseded this qualification.'),
				inputs_changed: researchTr('qualification_stale_inputs', 'Qualification inputs changed since this score.')
			}[staleness.reasonCode]
				|| researchTr('qualification_stale_newer', 'A newer research run superseded this qualification.');
			return shell('stale', `
				${header(qualificationStatusBadge('stale', researchTr('qualification_stale_badge', 'STALE')))}
				${summaryCards(true)}
				${renderQualificationIndicators(company, true)}
				${reasonPanel(
					researchTr('qualification_reason', 'Reason'),
					`${researchTr('qualification_stale', 'Historical score — stale, not current.')} ${reason}`
				)}
				${renderQualificationPreliminary(company)}
				${renderQualificationIntegrity(company)}
				${renderQualificationBreakdown(company, 'historical')}
				${renderQualificationBreakdown(company, 'latest_attempt')}
				${renderQualificationHistory(company)}
				${extra || renderQualifyButton(company, 'requalify_company', 'Re-qualify')}
				${dateLine()}
				${renderQualificationModelVersion(company)}
				${staleness.latest ? `<p class="ai-sales-qualification-date">${escapeHtml(researchTr('researched_at', 'Researched'))}: ${escapeHtml(staleness.latest)}</p>` : ''}
			`);
		};

		// Insufficient evidence is its own outcome, never a
		// poor fit: no Score/Qualification summary is shown,
		// only the supplementary indicators and breakdown
		// that explain what is missing.  A stale previous
		// score still wins above, kept as historical.
		if (
			(status === 'INSUFFICIENT' ||
				status === 'INSUFFICIENT_EVIDENCE') &&
			!staleness.stale
		) {
			const latestAttempt =
				researchViewModel(company).qualification?.latest_attempt || {};
			const latestReason = latestAttempt.reason
				|| latestAttempt.breakdown?.reason
				|| company.qualification_reason;
			return shell('insufficient', `
				${header(qualificationStatusBadge('insufficient', researchTr('status_insufficient', 'INSUFFICIENT')))}
				<p class="ai-sales-qualification-message">${escapeHtml(researchTr('qualification_insufficient_message', 'Not enough verified evidence to score this company reliably yet. This does not mean it is a poor fit.'))}</p>
				${renderQualificationIndicators(company, false, latestAttempt.dimensions || latestAttempt.breakdown?.dimensions)}
				${latestReason ? reasonPanel(
					researchTr('qualification_reason', 'Reason'),
					latestReason
				) : ''}
				${renderQualificationPreliminary(company, 'latest_attempt')}
				${renderQualificationIntegrity(company, 'latest_attempt')}
				${renderQualificationBreakdown(company, 'latest_attempt')}
				${renderQualificationHistory(company)}
				${renderQualifyButton(company, 'requalify_company', 'Re-qualify')}
				${dateLine()}
				${renderQualificationModelVersion(company)}
			`);
		}

		if (researchStatus !== 'COMPLETED' && !(status === 'COMPLETED' && qualificationNumber(company.qualification_score) !== null)) {
			if (staleness.stale) {
				return staleShell();
			}
			return shell('waiting', `
				${header(qualificationStatusBadge('waiting', researchTr('status_waiting', 'WAITING')))}
				<p class="ai-sales-qualification-message">${escapeHtml(researchStatus === 'INSUFFICIENT_EVIDENCE' ? researchTr('qualification_waiting_insufficient', 'Research found insufficient verified evidence, so qualification was not run.') : researchTr('qualification_waiting_research', 'Company research must be completed first.'))}</p>
			`);
		}

		if (status === 'QUALIFYING' || status === 'PROCESSING') {
			return shell('processing', `
				${header(qualificationStatusBadge('processing', status === 'PROCESSING'
					? researchTr('status_processing', 'PROCESSING')
					: researchTr('status_qualifying', 'QUALIFYING')))}
				<div class="ai-sales-research-progress ai-sales-qualification-progress" data-qualification-progress="processing" role="status" aria-live="polite">
					<span class="ai-sales-research-spinner" aria-hidden="true"></span>
					<span class="ai-sales-research-progress-text">
						<strong>${escapeHtml(researchTr('qualifying_company', 'Qualifying company...'))}</strong>
						<small>${escapeHtml(researchTr('qualifying_text', 'AI is evaluating the company as a potential AllStockControl prospect.'))}</small>
					</span>
					<span class="ai-sales-research-progress-bar" aria-hidden="true"><span></span></span>
				</div>
				${staleness.stale ? summaryCards(true) : ''}
				${dateLine()}
			`);
		}

		if (status === 'FAILED') {
			const retry = renderQualifyButton(
				company,
				'retry_qualification',
				'Retry qualification'
			);
			if (staleness.stale) {
				return staleShell(retry);
			}
			return shell('failed', `
				${header(qualificationStatusBadge('failed', researchTr('status_failed', 'FAILED')))}
				<div class="ai-sales-research-alert ai-sales-research-alert--error" role="alert">
					${researchIcon('warning')}
					<p>${escapeHtml(researchTr('qualification_failed', 'Company qualification could not be completed.'))}</p>
				</div>
				${retry}
				${dateLine()}
			`);
		}

		if (status === 'PENDING' || status === 'WAITING') {
			if (staleness.stale) {
				return staleShell();
			}
			const waiting = status === 'WAITING';
			return shell(waiting ? 'waiting' : 'pending', `
				${header(qualificationStatusBadge(
					waiting ? 'waiting' : 'pending',
					waiting
						? researchTr('status_waiting', 'WAITING')
						: researchTr('status_pending', 'PENDING')
				))}
				<p class="ai-sales-qualification-message">${escapeHtml(researchTr('qualification_waiting', 'Waiting for automatic qualification.'))}</p>
				${renderQualifyButton(company, 'qualify_company', 'Qualify')}
			`);
		}

		if (staleness.stale) {
			return staleShell();
		}

		return shell('completed', `
			${header(qualificationStatusBadge('completed', researchTr('status_completed', 'COMPLETED')))}
			${summaryCards(false)}
			${renderQualificationIndicators(company, false)}
			${company.qualification_reason ? reasonPanel(
				researchTr('qualification_reason', 'Reason'),
				company.qualification_reason
			) : ''}
			${renderQualificationPreliminary(company)}
			${renderQualificationIntegrity(company)}
			${renderQualificationBreakdown(company)}
			${renderQualificationHistory(company)}
			${renderQualifyButton(company, 'requalify_company', 'Re-qualify')}
			${dateLine()}
			${renderQualificationModelVersion(company)}
		`);
	}


	function getContactSearchStatusBubble(
		status
	) {
		switch (
			String(
				status || ''
			).toUpperCase()
		) {
			case 'COMPLETED':
				return 'bubble bubble-success';

			case 'SEARCHING':
				return 'bubble bubble-info';

			case 'FAILED':
				return 'bubble bubble-danger';

			case 'NOT_FOUND':
				return 'bubble bubble-warning';

			case 'SKIPPED':
				return 'bubble bubble-neutral';

			case 'PENDING':
			default:
				return 'bubble bubble-warning';
		}
	}


	async function refreshCompanyDetails(
		salesCompanyId
	) {
		const response =
			await fetch(
				'api/get_sales_companies.php',
				{
					headers: {
						'Accept':
							'application/json'
					}
				}
			);


		const data =
			await response.json();

		rememberResearchTranslations(
			data
		);


		if (
			!data.success ||
			!Array.isArray(data.data)
		) {
			return;
		}


		const company =
			data.data.find(
				item =>
					Number(
						item.sales_company_id
					) ===
					Number(
						salesCompanyId
					)
			);


		if (!company) {
			return;
		}


		renderCompanyDetails(
			company
		);
	}


	function renderCompanyDetails(company) {
		if (!companyDetails) return;

		selectedCompanyId = Number(company.sales_company_id);
		try {
			sessionStorage.setItem(
				'aiSalesSelectedCompanyId',
				String(selectedCompanyId)
			);
		} catch (e) { /* selection recovery is best-effort */ }

		companyDetails.innerHTML = `
			<div class="ai-sales-detail-layout">
				<div class="ai-sales-company-header">
					<div class="ai-sales-company-icon">
						<svg class="ai-sales-icon" width="20" height="20" aria-hidden="true" focusable="false"
							viewBox="0 0 24 24"
							fill="none"
							stroke="currentColor"
							stroke-width="2"
							stroke-linecap="round"
							stroke-linejoin="round"
						>
							<rect x="4" y="3" width="11" height="18" rx="1.5"></rect>

							<path d="M15 9h4a1 1 0 0 1 1 1v11"></path>

							<path d="M8 7h1"></path>
							<path d="M12 7h1"></path>

							<path d="M8 11h1"></path>
							<path d="M12 11h1"></path>

							<path d="M8 15h1"></path>
							<path d="M12 15h1"></path>

							<path d="M9 21v-3h2v3"></path>

							<path d="M18 13h1"></path>
							<path d="M18 17h1"></path>
						</svg>
					</div>

					<div class="ai-sales-company-header-info">

						<h2>
							${escapeHtml(
								company.company_name
							)}
						</h2>

						<div class="ai-sales-company-meta">
							<span class="ai-sales-message-meta-item">
								<svg class="ai-sales-icon" width="20" height="17" aria-hidden="true" focusable="false"
									viewBox="0 0 24 20"
									fill="none"
									stroke="currentColor"
									stroke-width="2"
									stroke-linecap="round"
									stroke-linejoin="round"
								>
									<path d="M5 20V9a7 7 0 0 1 14 0v11"></path>
									<path d="M5 14l4-3 3 3 3-3 4 3"></path>
									<path d="M8 20v-3h8v3"></path>
								</svg>
								${escapeHtml(
									company.industry || '-'
								)}
							</span>

							<span class="ai-sales-message-meta-item">
								<svg class="ai-sales-icon" width="20" height="20" aria-hidden="true" focusable="false"
									viewBox="0 0 24 24"
									fill="none"
									stroke="currentColor"
									stroke-width="2"
									stroke-linecap="round"
									stroke-linejoin="round"
								>
									<path d="M20 10c0 5-8 11-8 11S4 15 4 10a8 8 0 1 1 16 0z"></path>
									<circle cx="12" cy="10" r="2.5"></circle>
								</svg>
								${escapeHtml(
									company.city || '-'
								)},
								${escapeHtml(
									company.country || '-'
								)}
							</span>

							${
								company.market
									? `
										<span
											class="bubble"
											style="
												background: var(--alert-blue);
												color: var(--max-blue);
											"
										>
											${escapeHtml(aiSalesEnumLabel('market_', company.market))}
										</span>
									`
									: ''
							}
						</div>

						<span class="ai-sales-message-meta-item">
							<svg class="ai-sales-icon" width="20" height="17" aria-hidden="true" focusable="false"
								viewBox="0 0 24 20"
								fill="none"
								stroke="currentColor"
								stroke-width="2"
								stroke-linecap="round"
								stroke-linejoin="round"
							>
								<path d="M10 13a5 5 0 0 0 7.1 0l2-2a5 5 0 0 0-7.1-7.1l-1.1 1.1"></path>
								<path d="M14 11a5 5 0 0 0-7.1 0l-2 2A5 5 0 0 0 12 20.1l1.1-1.1"></path>
							</svg>
							
							${
								company.website
									? `
										<a
											href="${escapeHtml(company.website)}"
											target="_blank"
											rel="noopener noreferrer"
											class="ai-sales-company-website"
										>
											${escapeHtml(company.website)}
										</a>
									`
									: ''
							}
						</span>

						<p class="ai-sales-company-description">
							${escapeHtml(
								stripHtmlTags(
									company.description ||
								researchTr('no_description', 'No description available.')
								)
							)}
						</p>

					</div>
				</div>


				<div class="ai-sales-summary-grid">
					<section class="ai-sales-card">
						<h3 class="ai-sales-card-title">
							<span class="ai-sales-message-meta-item">
								<svg class="ai-sales-icon" width="20" height="20" aria-hidden="true" focusable="false"
									style="width: 20px; height: 20px;"
									viewBox="0 0 24 24"
									fill="none"
									stroke="currentColor"
									stroke-width="1.5"
									stroke-linecap="round"
									stroke-linejoin="round"
								>
									<rect x="5" y="3" width="14" height="18" rx="1"></rect>
									<path d="M9 7h2"></path>
									<path d="M13 7h2"></path>
									<path d="M9 11h2"></path>
									<path d="M13 11h2"></path>
									<path d="M9 15h2"></path>
									<path d="M13 15h2"></path>
									<path d="M10 21v-3h4v3"></path>
								</svg>
								${escapeHtml(researchTr('company_information', 'Company information'))}
							</span>
						</h3>

						<div class="ai-sales-info-row">
							<span>${escapeHtml(researchTr('market_label', 'Market'))}</span>

							<strong>
								${escapeHtml(
									company.market
										? aiSalesEnumLabel('market_', company.market)
										: '-'
								)}
							</strong>
						</div>

						<div class="ai-sales-info-row">
							<span>${escapeHtml(researchTr('field_country', 'Country'))}</span>

							<strong>
								${escapeHtml(
									company.country || '-'
								)}
							</strong>
						</div>

						<div class="ai-sales-info-row">
							<span>${escapeHtml(researchTr('field_city', 'City'))}</span>

							<strong>
								${escapeHtml(
									company.city || '-'
								)}
							</strong>
						</div>

						<div class="ai-sales-info-row">
							<span>${escapeHtml(researchTr('field_industry', 'Industry'))}</span>

							<strong>
								${escapeHtml(
									company.industry || '-'
								)}
							</strong>
						</div>

						<div class="ai-sales-info-row">
							<span>${escapeHtml(researchTr('field_language', 'Language'))}</span>

							<strong>
								${escapeHtml(
									company.language
										? aiSalesEnumLabel('language_', company.language)
										: '-'
								)}
							</strong>
						</div>

						<div class="ai-sales-info-row">
							<span>${escapeHtml(researchTr('source_label', 'Source'))}</span>

							<strong>
								${escapeHtml(
									company.source
										? aiSalesEnumLabel('source_type_', company.source)
										: '-'
								)}
							</strong>
						</div>

					</section>


					<section
						class="ai-sales-card ai-sales-contacts-card"
						id="ai-sales-contacts"
					>
						<p>
							${escapeHtml(researchTr('loading_contacts', 'Loading contacts...'))}
						</p>
					</section>


					<section
						class="ai-sales-card"
						id="ai-sales-leads"
					>
						<p>
							${escapeHtml(researchTr('loading_opportunity', 'Loading sales opportunity...'))}
						</p>
					</section>

				</div>

				${renderCompanyResearch(company)}

				${renderCompanyQualification(company)}

				<div
					id="ai-sales-conversations-panel"
					class="ai-sales-conversations-panel"
				>
				</div>

			</div>
		`;

		loadSalesContacts(
			company
		);

		loadSalesLeads(
			company.sales_company_id
		);

		const researchButton =
			document.querySelector(
				'[data-research-company-id]'
			);


		researchButton?.addEventListener(
			'click',
			async () => {
				const salesCompanyId =
					Number(
						researchButton
							.dataset
							.researchCompanyId
					);

				const researchOnly =
					researchButton
						.dataset
						.researchOnly === '1';

				if (
					salesCompanyId <= 0 ||
					researchButton.disabled ||
					researchInFlight.has(
						salesCompanyId
					) ||
					researchPolling.has(salesCompanyId)
				) {
					return;
				}

				if (researchOnly) {
					// Asynchronous research-only re-run:
					// queue + poll, preserving the current
					// card (and its evidence) on screen
					// until the refreshed result arrives.
					researchInFlight.add(salesCompanyId);
					try {
						await submitResearchRerun(
							salesCompanyId
						);
					} finally {
						researchInFlight.delete(
							salesCompanyId
						);
					}
					return;
				}

				researchInFlight.add(
					salesCompanyId
				);

				researchButton.disabled = true;
				researchButton.setAttribute?.('aria-busy', 'true');
				researchButton.classList?.add('is-busy');

				const researchContainer =
					document.getElementById(
						'ai-sales-company-research'
					);

				if (researchContainer) {
					researchContainer.innerHTML =
						renderResearchCardHeader(
							company,
							'RESEARCHING'
						) +
						researchProgressHtml(
							'processing',
							researchTr(
								'researching',
								'Researching...'
							)
						);
				}

				try {
					const researchResult =
						await researchProspect(
							salesCompanyId,
							researchOnly
						);

					if (
						Array.isArray(
							researchResult?.deferred_stages
						) &&
						researchResult.deferred_stages.length > 0
					) {
						alert(
							researchTr('research_deferred', 'Research completed, but these stages were deferred to stay within the time budget: {stages}. They were not marked failed and can be retried from their cards.').replace('{stages}', researchResult.deferred_stages.join(', '))
						);
					}


					salesContactsCache.delete(
						salesCompanyId
					);


					await refreshCompanyDetails(
						salesCompanyId
					);

				} catch (error) {
					console.error(
						'Error researching company:',
						error
					);

					alert(
						researchTr(
							'research_failed',
							'Company research could not be completed.'
						)
					);

					await refreshCompanyDetails(
						salesCompanyId
					);
				} finally {
					researchInFlight.delete(
						salesCompanyId
					);
				}
			}
		);


		bindManualIdentityCorrection(
			company
		);

		// Resume an async research job after refresh /
		// reopening; best-effort and user-scoped.
		recoverResearchJob(company);

		const historyDetails = document.querySelector('[data-qualification-history]');
		historyDetails?.addEventListener('toggle', () => {
			if (historyDetails.open) {
				loadQualificationHistory(historyDetails);
			}
		});

		const qualificationButton = document.querySelector('[data-qualify-company-id]');

		qualificationButton?.addEventListener(
			'click',
			async () => {
				const salesCompanyId =
					Number(
						qualificationButton
							.dataset
							.qualifyCompanyId
					);


				if (salesCompanyId <= 0) {
					return;
				}


				qualificationButton.disabled =
					true;

				qualificationButton.textContent =
					researchTr('qualifying', 'Qualifying...');


				const qualificationContainer =
					document.getElementById(
						'ai-sales-company-qualification'
					);


				if (qualificationContainer) {
					qualificationContainer.innerHTML = `
						<div class="ai-sales-processing">
							<img
								src="images/sys-img/loading2.gif"
								alt="${escapeHtml(researchTr('processing_alt', 'Processing'))}"
								class="ai-sales-processing-gif"
							>

							<div>
								<strong>${escapeHtml(researchTr('qualifying_company', 'Qualifying company...'))}</strong>

							<p>${escapeHtml(researchTr('qualifying_text', 'AI is evaluating the company as a potential AllStockControl prospect.'))}</p>
							</div>
						</div>
					`;
				}


				try {
					await qualifyProspect(
						salesCompanyId
					);


					salesContactsCache.delete(
						salesCompanyId
					);


					await refreshCompanyDetails(
						salesCompanyId
					);

				} catch (error) {
					console.error(
						'Error qualifying company:',
						error
					);


					await refreshCompanyDetails(
						salesCompanyId
					);
				}
			}
		);


		const researchSummary = document.getElementById('ai-sales-research-summary');

		const researchSummaryToggle = document.querySelector('[data-research-summary-toggle]');

		if (
			researchSummary &&
			researchSummaryToggle
		) {
			const hasOverflow =
				researchSummary.scrollHeight >
				researchSummary.clientHeight + 1;


			if (hasOverflow) {
				researchSummaryToggle.hidden =
					false;
			}


			researchSummaryToggle.addEventListener(
				'click',
				() => {
					const isExpanded =
						researchSummary.classList.toggle(
							'is-expanded'
						);


					researchSummaryToggle.textContent =
						isExpanded
							? researchTr(
									'read_less',
									'Read less'
								)
							: researchTr(
									'read_more',
									'Read more'
								);

					researchSummaryToggle.setAttribute(
						'aria-expanded',
						isExpanded ? 'true' : 'false'
					);
				}
			);
		}
	}


	async function loadSalesLeads(
		salesCompanyId
	) {
		const leadsContainer = document.getElementById('ai-sales-leads');

		if (!leadsContainer) {
			return;
		}

		leadsContainer.innerHTML = `
			<p>${escapeHtml(researchTr('loading_opportunity', 'Loading sales opportunity...'))}</p>
		`;

		try {
			const response = await fetch(
				`api/get_sales_leads.php?sales_company_id=${salesCompanyId}`,
				{
					method: 'GET',
					headers: {
						'Accept': 'application/json'
					}
				}
			);

			const data = await response.json();

			if (
				!data.success ||
				!Array.isArray(data.data) ||
				data.data.length === 0
			) {
				leadsContainer.innerHTML = `
					<h3 class="ai-sales-card-title">
						<span class="ai-sales-message-meta-item">
							<svg class="ai-sales-icon" width="20" height="20" aria-hidden="true" focusable="false"
								style="width: 20px; height: 20px;"
								viewBox="0 0 24 24"
								fill="none"
								stroke="currentColor"
								stroke-width="1.5"
								stroke-linecap="round"
								stroke-linejoin="round"
							>
								<circle cx="10.5" cy="13.5" r="6.5"></circle>
								<circle cx="10.5" cy="13.5" r="3"></circle>
								<circle cx="10.5" cy="13.5" r="0.8" fill="currentColor" stroke="none"></circle>

								<path d="M10.5 13.5L18 6"></path>
								<path d="M17.5 3.5v3h3"></path>
							</svg>
													${escapeHtml(researchTr('sales_opportunity', 'Sales Opportunity'))}
						</span>
					</h3>

					<p>${escapeHtml(researchTr('no_opportunity', 'No sales opportunity found.'))}</p>
					${aiSalesOutreachPanelHtml(salesCompanyId)}
				`;

				return;
			}

			leadsContainer.innerHTML = `
				<h3 class="ai-sales-card-title">
					<span class="ai-sales-message-meta-item">
						<svg class="ai-sales-icon" width="20" height="20" aria-hidden="true" focusable="false"
							style="width: 20px; height: 20px;"
							viewBox="0 0 24 24"
							fill="none"
							stroke="currentColor"
							stroke-width="1.5"
							stroke-linecap="round"
							stroke-linejoin="round"
						>
							<circle cx="10.5" cy="13.5" r="6.5"></circle>
							<circle cx="10.5" cy="13.5" r="3"></circle>
							<circle cx="10.5" cy="13.5" r="0.8" fill="currentColor" stroke="none"></circle>

							<path d="M10.5 13.5L18 6"></path>
							<path d="M17.5 3.5v3h3"></path>
						</svg>
												${escapeHtml(researchTr('sales_opportunity', 'Sales Opportunity'))}
					</span>
				</h3>

				${data.data.map(lead => `
					<div class="ai-sales-lead">
						<div class="ai-sales-info-row">
							<span>${escapeHtml(researchTr('stage_label', 'Stage'))}</span>

							<div
								class="${getBubbleClass(
									lead.stage || 'NEW'
								)}"
							>
								${escapeHtml(
									aiSalesEnumLabel(
										'lead_stage_',
										lead.stage || 'NEW'
									)
								)}
							</div>
						</div>

						<div class="ai-sales-info-row">
							<span>${escapeHtml(researchTr('qualification_score', 'Score'))}</span>

							<strong>
								${Number(
									lead.score ?? 0
								)}
							</strong>
						</div>

						<div class="ai-sales-info-row">
							<span>${escapeHtml(researchTr('source_label', 'Source'))}</span>

							<strong>
								${escapeHtml(
									lead.source
										? aiSalesEnumLabel('lead_source_', lead.source)
										: '-'
								)}
							</strong>
						</div>

						<div class="ai-sales-info-row">
							<span>${escapeHtml(researchTr('next_action', 'Next action'))}</span>

							<div class="ai-sales-info-value">
								${escapeHtml(
									lead.next_action || '-'
								)}
							</div>
						</div>

						<div class="ai-sales-info-row">
							<span>${escapeHtml(researchTr('last_contact', 'Last contact'))}</span>

							<div class="ai-sales-info-value">
								${escapeHtml(
									lead.last_contact_at || '-'
								)}
							</div>
						</div>

						${
							lead.score_reason
								? `
									<div class="ai-sales-info-row">
										<span>${escapeHtml(researchTr('score_reason', 'Score reason'))}</span>

										<div class="ai-sales-info-value">
											${escapeHtml(
												lead.score_reason
											)}
										</div>
									</div>
								`
								: ''
						}

						${
							lead.ai_summary
								? `
									<div class="ai-sales-info-row">
										<span>${escapeHtml(researchTr('ai_summary', 'AI Summary'))}</span>

										<div class="ai-sales-info-value">
											${escapeHtml(
												lead.ai_summary
											)}
										</div>
									</div>
								`
								: ''
						}
					</div>
				`).join('')}
			`;

			leadsContainer.insertAdjacentHTML(
				'beforeend',
				aiSalesOutreachPanelHtml(salesCompanyId)
			);
			const conversationsPanel =
				document.getElementById(
					'ai-sales-conversations-panel'
				);

			if (conversationsPanel) {
				conversationsPanel.innerHTML =
					data.data.map(lead => `
						<div
							id="ai-sales-conversations-${lead.sales_lead_id}"
							class="ai-sales-conversations"
						>
						</div>
					`).join('');
			}

			data.data.forEach(lead => {
				loadSalesConversations(lead.sales_lead_id, salesCompanyId);
			});

		} catch (error) {
			console.error('Error loading sales leads:', error);

			leadsContainer.innerHTML = `
				<h3 class="ai-sales-card-title">
					<span class="ai-sales-message-meta-item">
						<svg class="ai-sales-icon" width="20" height="20" aria-hidden="true" focusable="false"
							style="width: 20px; height: 20px;"
							viewBox="0 0 24 24"
							fill="none"
							stroke="currentColor"
							stroke-width="1.5"
							stroke-linecap="round"
							stroke-linejoin="round"
						>
							<circle cx="10.5" cy="13.5" r="6.5"></circle>
							<circle cx="10.5" cy="13.5" r="3"></circle>
							<circle cx="10.5" cy="13.5" r="0.8" fill="currentColor" stroke="none"></circle>

							<path d="M10.5 13.5L18 6"></path>
							<path d="M17.5 3.5v3h3"></path>
						</svg>
												${escapeHtml(researchTr('sales_opportunity', 'Sales Opportunity'))}
					</span>
				</h3>

				<p style="color:red;">
					${escapeHtml(researchTr('error_loading_opportunity', 'Error loading sales opportunity.'))}
				</p>
			`;
		}
	}


	async function loadSalesConversations(
		salesLeadId,
		salesCompanyId
	) {
		const conversationsContainer =
			document.getElementById(
				`ai-sales-conversations-${salesLeadId}`
			);

		if (!conversationsContainer) {
			return;
		}

		conversationsContainer.innerHTML = `
			<p>${escapeHtml(researchTr('loading_conversations', 'Loading conversations...'))}</p>
		`;

		try {
			const response = await fetch(
				`api/get_sales_conversations.php?sales_lead_id=${salesLeadId}`,
				{
					method: 'GET',
					headers: {
						'Accept': 'application/json'
					}
				}
			);

			const data =
				await response.json();

			if (
				!data.success ||
				!Array.isArray(data.data) ||
				data.data.length === 0
			) {
				conversationsContainer.innerHTML = `
					<h3>
						<span class="ai-sales-message-meta-item">
							<svg class="ai-sales-icon" width="20" height="20" aria-hidden="true" focusable="false"
								viewBox="0 0 24 24"
								fill="none"
								stroke="currentColor"
								stroke-width="2"
								stroke-linecap="round"
								stroke-linejoin="round"
							>
								<path d="M4 5.5h10a3 3 0 0 1 3 3v3a3 3 0 0 1-3 3H9l-4 3v-3.5a3 3 0 0 1-1-2.2V8.5a3 3 0 0 1 3-3z"></path>
								<path d="M14 9h3a3 3 0 0 1 3 3v2.5a3 3 0 0 1-3 3h-1l-3 2v-2"></path>
								<path d="M8 9.5h5"></path>
							</svg>
							${escapeHtml(researchTr('conversations', 'Conversations'))}
</span>
					</h3>

					<p>${escapeHtml(researchTr('no_conversations', 'No conversations found.'))}</p>
				`;

				return;
			}

			conversationsContainer.innerHTML = `
				<h3>
					<span class="ai-sales-message-meta-item">
						<svg class="ai-sales-icon" width="25" height="25" aria-hidden="true" focusable="false"
							style="width: 25px; height: 25px;"
							viewBox="0 0 24 24"
							fill="none"
							stroke="currentColor"
							stroke-width="1.5"
							stroke-linecap="round"
							stroke-linejoin="round"
						>
							<rect x="3" y="5" width="13" height="10" rx="3"></rect>

							<path d="M6 15v3l4-3"></path>

							<path d="M8 9h5"></path>

							<path d="M17 9h1a3 3 0 0 1 3 3v3a3 3 0 0 1-3 3h-1v2l-3-2"></path>
						</svg>
						${escapeHtml(researchTr('conversations', 'Conversations'))}
</span>
				</h3>

				${data.data.map(conversation => `
					<div class="ai-sales-conversation">
						<div class="ai-sales-conversation-header">
							<div class="ai-sales-conversation-icon">
								<svg class="ai-sales-icon" width="20" height="20" aria-hidden="true" focusable="false"
									viewBox="0 0 24 24"
									fill="none"
									stroke="currentColor"
									stroke-width="2"
									stroke-linecap="round"
									stroke-linejoin="round"
								>
									<rect x="3" y="5" width="18" height="14" rx="2"></rect>
									<path d="M3 7l9 6 9-6"></path>
								</svg>
							</div>
							<div class="ai-sales-conversation-header-info">
								<div class="inline-group">
									<strong>
										${escapeHtml(
											conversation.subject || '-'
										)}
									</strong>
									<div class="${getBubbleClass(
											conversation.status || ''
										)}"
									>
										${escapeHtml(
										conversation.status
											? aiSalesEnumLabel('conversation_status_', conversation.status)
											: '-'
									)}
									</div>
								</div>
								<div class="inline-group">
									<div class="${getBubbleClass(
											conversation.channel || ''
										)}"
									>
										${escapeHtml(
										conversation.channel
											? aiSalesEnumLabel('channel_', conversation.channel)
											: '-'
									)}
									</div>
								
									<small>
										<span class="ai-sales-message-meta-item">
											<svg class="ai-sales-icon" width="20" height="20" aria-hidden="true" focusable="false"
												viewBox="0 0 24 24"
												fill="none"
												stroke="currentColor"
												stroke-width="2.1"
												stroke-linecap="round"
												stroke-linejoin="round"
											>
												<rect x="4" y="5" width="16" height="15" rx="2"></rect>
												<path d="M8 3.5v3"></path>
												<path d="M16 3.5v3"></path>
												<path d="M4 9.5h16"></path>
											</svg>
											${escapeHtml(researchTr('started_label', 'Started'))}:
											${escapeHtml(
												conversation.started_at || '-'
											)}
										</span>
									</small>
								</div>
							</div>
							<div class="ai-sales-conversation-actions">
								<button
									type="button"
									class="button-style-agree ai-sales-mark-read-btn"
									data-conversation-id="${Number(conversation.conversation_id)}"
									style="display: none;"
								>
									${escapeHtml(researchTr('mark_as_unread', 'Mark as unread'))}
								</button>
							</div>
						</div>

						<div
							id="ai-sales-messages-${conversation.conversation_id}"
							class="ai-sales-messages"
						>
						</div>
					</div>
				`).join('')}
			`;

			conversationsContainer
				.querySelectorAll('.ai-sales-mark-read-btn')
				.forEach(button => {
					button.addEventListener('click', async () => {
						const conversationId = Number(
							button.dataset.conversationId
						);

						if (!conversationId || button.disabled) return;

						button.disabled = true;

						try {
							const formData = new FormData();
							formData.append(
								'conversation_id',
								conversationId
							);

							const response = await fetch(
								'api/mark_ai_sales_unread.php',
								{
									method: 'POST',
									body: formData
								}
							);

							const result = await response.json();

							if (!response.ok || !result.success) {
								throw new Error(
									result.message || researchTr('read_update_failed', 'Read update failed.')
								);
							}

							button.style.display = 'none';

							window.dispatchEvent(
								new Event('ai-sales:read')
							);

						} catch (error) {
							console.error(
								'[AI Sales] Mark as read failed:',
								error
							);

							button.disabled = false;
						}
					});
				});
				
			await window.refreshAiSalesUnread?.();

			data.data.forEach(conversation => {
				loadSalesMessages(
					conversation.conversation_id,
					salesCompanyId,
					conversation.sales_contact_id
				);
			});

		} catch (error) {
			console.error(
				'Error loading sales conversations:',
				error
			);

			conversationsContainer.innerHTML = `
				<h3>${escapeHtml(researchTr('conversations', 'Conversations'))}</h3>

				<p style="color:red;">
					${escapeHtml(researchTr('error_loading_conversations', 'Error loading conversations.'))}
				</p>
			`;
		}
	}

	async function loadSalesMessages(
		conversationId,
		salesCompanyId,
		salesContactId = null
	) {
		window.__aiSalesContexts =
			window.__aiSalesContexts || {};
		window.__aiSalesContexts[conversationId] = {
			conversationId, salesCompanyId, salesContactId
		};
		const messagesContainer = document.getElementById(`ai-sales-messages-${conversationId}`);

		if (!messagesContainer) {
			return;
		}

		// Never overwrite a draft being edited in
		// this conversation: postpone the refresh
		// until the editor is saved or cancelled.
		// Other conversations keep refreshing.
		if (messagesContainer.querySelector(
			'.ai-sales-draft-editor'
		) || window.__aiSalesActiveRegen?.has(Number(conversationId))) {
			window.__aiSalesPendingRefresh =
				window.__aiSalesPendingRefresh || new Set();
			window.__aiSalesPendingRefresh.add(
				Number(conversationId)
			);
			return;
		}

		// Latest load wins: a slower older response
		// must not overwrite a newer refresh.
		window.__aiSalesLoadSeq =
			window.__aiSalesLoadSeq || {};
		const loadSeq = (
			window.__aiSalesLoadSeq[conversationId] || 0
		) + 1;
		window.__aiSalesLoadSeq[conversationId] = loadSeq;

		if (!messagesContainer.children.length) messagesContainer.innerHTML = `<p>${escapeHtml(researchTr('loading_messages', 'Loading messages...'))}</p>`;

		try {
			const response = await fetch(
				`api/get_sales_messages.php?conversation_id=${conversationId}`,
				{
					method: 'GET',
					headers: {
						'Accept': 'application/json'
					}
				}
			);

			const data =
				await response.json();
			const trd = data.translations || {};
			window.__aiSalesTranslations = trd;

			if (
				window.__aiSalesLoadSeq?.[conversationId]
					!== loadSeq
			) {
				return;
			}

			if (messagesContainer.querySelector(
				'.ai-sales-draft-editor'
			) || window.__aiSalesActiveRegen?.has(Number(conversationId))) {
				window.__aiSalesPendingRefresh =
					window.__aiSalesPendingRefresh || new Set();
				window.__aiSalesPendingRefresh.add(
					Number(conversationId)
				);
				return;
			}

			if (
				!data.success ||
				!Array.isArray(data.data) ||
				data.data.length === 0
			) {
				if (!messagesContainer.isConnected || document.getElementById(`ai-sales-messages-${conversationId}`) !== messagesContainer) return;
				messagesContainer.innerHTML = `
					<h4>${escapeHtml(researchTr('messages', 'Messages'))}</h4>

					<p>${escapeHtml(researchTr('no_messages', 'No messages found.'))}</p>
				`;

				return;
			}

			if (window.__aiSalesLoadSeq?.[conversationId] !== loadSeq || !messagesContainer.isConnected) return;
			const latestMessage =
				data.data[
					data.data.length - 1
				];

			const replySourceId =
				latestMessage.direction === 'INBOUND' &&
				latestMessage.status === 'RECEIVED'
					? latestMessage.sales_message_id
					: (latestMessage.status === 'DISCARDED' &&
						latestMessage.source_inbound_message_id
						? latestMessage.source_inbound_message_id
						: 0);
			const canGenerateAiReply = replySourceId > 0;
			window.__aiSalesReplyTemplates =
				data.reply_templates || {};

			let contactName = researchTr('contact_label', 'CONTACT');

			if (Number(salesContactId) > 0) {
				try {
					const contacts = await getSalesContacts(salesCompanyId);

					const contact = contacts.find(
						item =>
							Number(item.sales_contact_id) ===
							Number(salesContactId)
					);

					if (
						contact &&
						String(contact.full_name || '').trim()
					) {
						contactName = String(contact.full_name).trim();
					}
				} catch (error) {
					console.warn(
						'Could not resolve sales contact:',
						error
					);
				}
			}

			if (window.__aiSalesLoadSeq?.[conversationId] !== loadSeq || !messagesContainer.isConnected) return;
			if (messagesContainer.querySelector('.ai-sales-draft-editor') || window.__aiSalesActiveRegen?.has(Number(conversationId))) { window.__aiSalesPendingRefresh = window.__aiSalesPendingRefresh || new Set(); window.__aiSalesPendingRefresh.add(Number(conversationId)); return; }
			messagesContainer.innerHTML = `
				<h4>${escapeHtml(researchTr('messages', 'Messages'))}</h4>

				${data.data.map((message, index) => `
					<div
						class="ai-sales-message ${
							message.direction === 'INBOUND'
								? 'ai-sales-message--inbound'
								: ''
						}"
						data-message-id="${message.sales_message_id}"
					>

						<div class="ai-sales-message-avatar">
							${
								message.sender_type === 'AI'
									? `
										<svg class="ai-sales-icon" width="20" height="18" aria-hidden="true" focusable="false"
											viewBox="0 0 24 22"
											fill="none"
											stroke="currentColor"
											stroke-width="1.6"
											stroke-linecap="round"
											stroke-linejoin="round"
										>
											<path d="M9 3h6"></path>
											<path d="M12 3v2"></path>

											<path d="M7 6h10a3 3 0 0 1 3 3v5a4 4 0 0 1-4 4H8a4 4 0 0 1-4-4V9a3 3 0 0 1 3-3z"></path>

											<path d="M4 10H3"></path>
											<path d="M21 10h-1"></path>

											<path d="M9 11.5h.01"></path>
											<path d="M15 11.5h.01"></path>

											<path d="M10 15c.6.5 1 .7 2 .7s1.4-.2 2-.7"></path>
										</svg>
									`
									: `
										<svg class="ai-sales-icon" width="20" height="20" aria-hidden="true" focusable="false"
											viewBox="0 0 24 24"
											fill="none"
											stroke="currentColor"
											stroke-width="1.6"
											stroke-linecap="round"
											stroke-linejoin="round"
										>
											<circle cx="12" cy="8" r="3"></circle>
											<path d="M5 20c0-4 3-7 7-7s7 3 7 7"></path>
										</svg>
									`
							}
						</div>

						<div class="ai-sales-message-main">

							<div class="ai-sales-message-header">

								<strong class="ai-sales-message-sender">
									${escapeHtml(
										message.sender_type === 'CONTACT'
											? contactName
											: (message.sender_type
											? aiSalesEnumLabel('sender_type_', message.sender_type)
											: researchTr('unknown_sender', 'Unknown'))
									)}
								</strong>

								<div class="ai-sales-message-badges">
									<span class="${getBubbleClass(message.direction)}">
										${escapeHtml(message.direction ? aiSalesEnumLabel('direction_', message.direction) : '-')}
									</span>

									<span class="${getBubbleClass(message.status)}">
										${escapeHtml(aiSalesEnumLabel('message_status_', message.status || 'DRAFT'))}
									</span>
									${message.reply_generation_method ? `<span class="bubble">${escapeHtml(trd.reply_method || 'Generation method')}: ${escapeHtml(trd['method_' + String(message.reply_generation_method).toLowerCase()] || message.reply_generation_method)}${message.reply_template_key ? ' · ' + escapeHtml(message.reply_template_key) : ''}${message.ai_model ? ' · ' + escapeHtml(message.ai_model) : ''}</span>` : ''}
								</div>

							</div>

							${
								message.subject
									? `
										<strong class="ai-sales-message-subject">
											${escapeHtml(message.subject)}
										</strong>
									`
									: ''
							}

							<p class="ai-sales-message-text">${escapeHtml(message.message || '')}</p>
						${message.outreach_review ? `<div class="ai-sales-outreach-review ai-sales-operational-panel ai-sales-operational-panel--info">
							<div><strong>${escapeHtml(trd.outreach_recipient||'Recipient')}:</strong> ${escapeHtml(message.outreach_review.recipient_name || '')} &lt;${escapeHtml(message.outreach_review.recipient_email || '')}&gt;</div>
							<div><strong>${escapeHtml(trd.outreach_channel||'Channel')}:</strong> ${escapeHtml(message.outreach_review.channel || 'EMAIL')} · <strong>${escapeHtml(trd.outreach_language||'Language')}:</strong> ${escapeHtml(message.outreach_review.language || '')}</div>
							<div><strong>${escapeHtml(trd.outreach_angle||'Commercial angle')}:</strong> ${escapeHtml([message.outreach_review.commercial_angle?.evidence_ref, message.outreach_review.commercial_angle?.product_ref].filter(Boolean).join(' → '))}${message.outreach_review.preliminary ? ' (' + escapeHtml(trd.outreach_preliminary||'preliminary') + ')' : ''}</div>
							<div><strong>${escapeHtml(trd.outreach_evidence_refs||'Evidence')}:</strong><ul>${(message.outreach_review.evidence||[]).map(ev => `<li>${escapeHtml(ev.ref)}: ${escapeHtml(ev.text)}</li>`).join('')}</ul></div>
							<div><strong>${escapeHtml(trd.outreach_product_refs||'Product')}:</strong> ${escapeHtml((message.outreach_review.product_refs||[]).join(', '))}</div>
							${aiSalesOutreachDiagnosticsHtml(message.outreach_review, trd, escapeHtml)}
							${aiSalesOutreachReviewStatesHtml(message.outreach_review, message.status, trd, escapeHtml)}
							<button type="button" class="neutral-btn register-suppression-btn" data-company-id="${message.outreach_review.company_id||''}" data-contact-id="${message.outreach_review.recipient_contact_id||''}">${escapeHtml(trd.outreach_register_opt_out||'Register opt-out / do not contact')}</button>${(message.outreach_assertions||[]).length ? `<div><strong>${escapeHtml(trd.outreach_assertions||'Assertions')}:</strong><ul>${message.outreach_assertions.map(a => `<li>${escapeHtml(trd['outreach_kind_' + a.kind] || a.kind)} [${escapeHtml((a.refs||[]).join(', '))}]: ${escapeHtml(a.text)}</li>`).join('')}</ul></div>` : ''}
						</div>` : ''}

							<div class="ai-sales-message-meta">

								${
									message.ai_generated
										? `
											<span class="ai-sales-message-meta-item">
												<svg class="ai-sales-icon" width="20" height="20" aria-hidden="true" focusable="false"
													viewBox="0 0 24 24"
													fill="none"
													stroke="currentColor"
													stroke-width="2"
													stroke-linecap="round"
													stroke-linejoin="round"
												>
													<path d="M12 3l1 3 3 1-3 1-1 3-1-3-3-1 3-1 1-3z"></path>
													<path d="M18 12l.7 2.1L21 15l-2.3.9L18 18l-.7-2.1L15 15l2.3-.9L18 12z"></path>
													<path d="M6 13l.6 1.8L8.5 15.5l-1.9.7L6 18l-.6-1.8-1.9-.7 1.9-.7L6 13z"></path>
												</svg>
												${escapeHtml(researchTr('ai_generated', 'AI generated'))}
											</span>
										`
										: ''
								}

								${
									message.status === 'SENT'
										? `
											<span class="ai-sales-message-meta-item">
												<svg class="ai-sales-icon" width="20" height="20" aria-hidden="true" focusable="false"
													viewBox="0 0 24 24"
													fill="none"
													stroke="currentColor"
													stroke-width="2"
													stroke-linecap="round"
													stroke-linejoin="round"
												>
													<path d="M5 12l4 4L19 6"></path>
												</svg>
												${escapeHtml(researchTr('message_sent', 'Message sent'))}
											</span>
										`
										: ''
								}

								${
									message.sent_at
										? `
											<span class="ai-sales-message-meta-item">
												<svg class="ai-sales-icon" width="20" height="20" aria-hidden="true" focusable="false"
													viewBox="0 0 24 24"
													fill="none"
													stroke="currentColor"
													stroke-width="2"
													stroke-linecap="round"
													stroke-linejoin="round"
												>
													<circle cx="12" cy="12" r="8"></circle>
													<path d="M12 8v4l3 2"></path>
												</svg>
												${escapeHtml(message.sent_at)}
											</span>
										`
										: ''
								}

								${
									message.received_at
										? `
											<span class="ai-sales-message-meta-item">
												<svg class="ai-sales-icon" width="20" height="20" aria-hidden="true" focusable="false"
													viewBox="0 0 24 24"
													fill="none"
													stroke="currentColor"
													stroke-width="2"
													stroke-linecap="round"
													stroke-linejoin="round"
												>
													<circle cx="12" cy="12" r="8"></circle>
													<path d="M12 8v4l3 2"></path>
												</svg>
												${escapeHtml(message.received_at)}
											</span>
										`
										: ''
								}

							</div>

							${
								message.status === 'PENDING_APPROVAL'
								? `
									<div class="ai-sales-message-actions ai-sales-draft-toolbar"><div class="ai-sales-draft-toolbar__primary">
										<button type="button" class="button-style-agree approve-sales-message-btn" ${(message.possibly_stale || (message.outreach_review && !message.outreach_review.eligible_for_approval)) ? 'disabled' : ''} data-message-id="${message.sales_message_id}" data-updated-at="${message.updated_at || ''}">${escapeHtml(message.outreach_review ? (trd.outreach_approve_exact||'Approve reviewed recipient, subject and content') : (trd.approve||'Approve'))}</button>${message.outreach_review ? `<label class="ai-sales-outreach-confirm"><input type="checkbox" class="ai-sales-outreach-confirm-checkbox" data-message-id="${message.sales_message_id}"> ${escapeHtml(trd.outreach_confirm_eligibility||'I confirm this recipient may be contacted by email')}</label><p class="ai-sales-approval-error" role="alert" hidden></p>` : ''}</div><div class="ai-sales-draft-toolbar__secondary">
										<button type="button" class="neutral-btn edit-sales-message-btn" data-message-id="${message.sales_message_id}" data-updated-at="${message.updated_at || ''}">${escapeHtml(trd.edit||'Edit')}</button>
										${message.can_regenerate ? `<button type="button" class="neutral-btn regenerate-sales-message-btn" data-method="${message.reply_generation_method || ''}" data-outreach-kind="${message.outreach_kind || ''}" data-message-id="${message.sales_message_id}" data-updated-at="${message.updated_at || ''}">${escapeHtml(trd.regenerate||'Regenerate')}</button>` : `<span class="bubble bubble-warning">${escapeHtml(trd.legacy_no_source||'')}</span>`}
										<button type="button" class="neutral-btn discard-sales-message-btn" data-message-id="${message.sales_message_id}" data-updated-at="${message.updated_at || ''}">${escapeHtml(trd.discard||'Discard')}</button>
										</div>${message.possibly_stale ? `<div class="ai-sales-operational-panel ai-sales-operational-panel--warning ai-sales-stale-alert" role="alert">${escapeHtml(trd.stale_warning||'')}</div>` : ''}</div>
								`
								: ''
							}

							${
								message.status === 'APPROVED'
									? `
										<div class="ai-sales-message-actions">
											<p>
												<small>${escapeHtml(trd.approved_label||'')}</small>${message.possibly_stale ? `<div class="ai-sales-operational-panel ai-sales-operational-panel--warning ai-sales-stale-alert" role="alert">${escapeHtml(trd.stale_warning||'')}</div>` : ''}
											</p>

											<button
												type="button"
												class="button-style-agree send-sales-message-btn" ${(message.possibly_stale || (message.outreach_review && !message.outreach_review.eligible_for_send)) ? 'hidden disabled' : ''}
												data-message-id="${message.sales_message_id}" data-updated-at="${message.updated_at || ''}"
											>
												${escapeHtml(message.outreach_review ? (trd.outreach_send_exact||'Send approved email') : (trd.send||'Send'))}
											</button>
										</div>
									`
									: ''
							}

							${canGenerateAiReply && index === data.data.length - 1 ? `
								<div class="ai-sales-message-actions ai-sales-reply-actions">
									<button type="button" class="neutral-btn write-manual-reply-btn" data-conversation-id="${conversationId}" data-source-id="${replySourceId}">${escapeHtml(trd.write_manual_reply || 'Write manual reply')}</button>
									<button type="button" class="neutral-btn use-template-reply-btn" data-conversation-id="${conversationId}" data-source-id="${replySourceId}">${escapeHtml(trd.use_template || 'Use reply template')}</button>
									<button type="button" class="button-style-agree generate-ai-sales-reply-btn" data-conversation-id="${conversationId}">${escapeHtml(trd.generate_ai || researchTr('generate_ai_reply', 'Generate AI reply'))}</button>
								</div>
								<div class="ai-sales-reply-composer" hidden>
									<label>${escapeHtml(trd.reply_language || 'Reply language')}
									<select class="form-input-style ai-sales-reply-language"><option value="es">ES</option><option value="en">EN</option><option value="sv">SV</option></select></label>
									<label class="ai-sales-reply-template-wrap" hidden>${escapeHtml(trd.use_template || 'Use reply template')}
									<select class="form-input-style ai-sales-reply-template"></select></label>
									<div class="ai-sales-reply-manual-fields">
									<label>${escapeHtml(trd.reply_subject || 'Subject')}<input type="text" class="form-input-style ai-sales-reply-subject" style="width:100%;box-sizing:border-box"></label>
									<label>${escapeHtml(trd.reply_body || 'Message')}<textarea class="form-input-style ai-sales-reply-body" rows="8" style="width:100%;box-sizing:border-box"></textarea></label>
									</div>
									<div style="display:flex;gap:8px;margin-top:8px">
									<button type="button" class="button-style-agree create-reply-draft-btn" data-conversation-id="${conversationId}" data-source-id="${replySourceId}">${escapeHtml(trd.create_draft || 'Create draft')}</button>
									<button type="button" class="neutral-btn cancel-reply-composer-btn">${escapeHtml(trd.cancel || 'Cancel')}</button>
									</div>
								</div>` : ''}
						</div>
					</div>
				`).join('')}
			`;


			window.__aiSalesTranslations = data.translations || {};
			const uncertain = data.data.filter(m => m.status === 'SEND_UNCERTAIN');
			uncertain.forEach(m => {
				const tr = data.translations || {};
				const card = messagesContainer.querySelector(`.ai-sales-message[data-message-id="${m.sales_message_id}"] .ai-sales-message-main`) || messagesContainer;
				const panel = document.createElement('div');
				panel.className = 'ai-sales-uncertain ai-sales-operational-panel ai-sales-operational-panel--warning';
				panel.innerHTML = `
					<div class="ai-sales-operational-panel__title">${escapeHtml(tr.uncertain || 'SEND_UNCERTAIN')}</div><div class="ai-sales-operational-panel__metadata">
					<div>${escapeHtml(tr.message_id_label||'Message-ID')}: ${escapeHtml(m.provider_message_id || '')}</div>
					<div>${escapeHtml(tr.attempted_at||'')}: ${escapeHtml(window.__aiSalesFmtDate(m.send_attempt_started_at || m.updated_at || ''))}</div>
					<div class="ai-sales-operational-panel__error">${escapeHtml(tr.error_label||'Error')}: ${escapeHtml(m.send_error || '')}</div></div>
					<div class="ai-sales-operational-panel__actions">
					<button type="button" class="button-style-agree resolve-uncertain-btn" data-message-id="${escapeHtml(m.sales_message_id)}" data-was-sent="1">${escapeHtml(tr.confirm_sent || '')}</button>
					<button type="button" class="neutral-btn resolve-uncertain-btn" data-message-id="${escapeHtml(m.sales_message_id)}" data-was-sent="0">${escapeHtml(tr.confirm_not_sent || '')}</button>
					<button type="button" class="neutral-btn cancel-uncertain-btn">${escapeHtml(tr.cancel || '')}</button>
					</div>`;
				const reopen = document.createElement('button');
				reopen.type='button'; reopen.className='neutral-btn reopen-uncertain-btn'; reopen.textContent = tr.resolve || tr.uncertain || '';
				reopen.style.display='none';
				reopen.addEventListener('click', () => { panel.style.display='block'; reopen.style.display='none'; });
				panel.querySelector('.cancel-uncertain-btn').addEventListener('click', () => { panel.style.display='none'; reopen.style.display=''; });
				card.appendChild(panel); card.appendChild(reopen);
			});
			// Operational generation state. FAILED jobs
			// keep their dedicated E.4 panel with the
			// retry button below, and COMPLETED jobs
			// are represented by the generated draft
			// itself, so neither is duplicated here.
			const opTr = data.translations || {};
			const activeJobs = (Array.isArray(data.operational_jobs) ? data.operational_jobs : [])
				.filter(j => j.status === 'PENDING' || j.status === 'PROCESSING');
			if (activeJobs.length) {
				messagesContainer.insertAdjacentHTML('beforeend', activeJobs.map(j => `
					<div class="ai-sales-operational ai-sales-operational-panel ai-sales-operational-panel--info" data-source-id="${escapeHtml(j.source_inbound_message_id)}">
						<span class="${getBubbleClass(j.status)}">${escapeHtml(j.status === 'PROCESSING' ? (opTr.job_processing || '') : (opTr.job_pending || ''))}</span>
						<span>${escapeHtml(opTr.attempts || '')}: ${escapeHtml(j.attempts)}</span>
						<span>${escapeHtml(opTr.message || '')}: ${escapeHtml(j.source_inbound_message_id)}</span>
						${j.status === 'PENDING' && j.next_attempt_at ? `<span>${escapeHtml(opTr.next_retry || '')}: ${escapeHtml(window.__aiSalesFmtDate(j.next_attempt_at))}</span>` : ''}
						${j.status === 'PROCESSING' && j.claimed_at ? `<span>${escapeHtml(opTr.started_at || '')}: ${escapeHtml(window.__aiSalesFmtDate(j.claimed_at))}</span>` : ''}
						${j.status==='PROCESSING' ? window.__aiSalesGeneratingHtml(opTr) : ''}${j.last_error ? `<div class="ai-sales-operational-panel__error">${escapeHtml(opTr.previous_error||opTr.error_label||'Error')}: ${escapeHtml(j.last_error)}</div>` : ''}
					</div>`).join(''));
			}
			// Send state: SENDING and post-send
			// finalization are distinct from
			// SEND_UNCERTAIN, which keeps its E.5
			// resolution panel above.
			const sending = data.data.filter(m => m.status === 'SENDING' || m.post_send_pending === true || m.post_send_pending === 't' || m.post_send_pending === 1);
			if (sending.length) {
				messagesContainer.insertAdjacentHTML('beforeend', sending.map(m => `
					<div class="ai-sales-operational ai-sales-operational-panel ai-sales-operational-panel--info" data-message-id="${escapeHtml(m.sales_message_id)}">
						<span class="${getBubbleClass(m.status === 'SENDING' ? 'SENDING' : 'PENDING')}">${escapeHtml(m.status === 'SENDING' ? (opTr.sending || '') : (opTr.post_send_pending || ''))}</span>
						<span>${escapeHtml(opTr.message || '')}: ${escapeHtml(m.sales_message_id)}</span>
						${m.send_attempt_started_at ? `<span>${escapeHtml(opTr.started_at || '')}: ${escapeHtml(window.__aiSalesFmtDate(m.send_attempt_started_at))}</span>` : ''}
					</div>`).join(''));
			}
			// Phase 5C-1 commercial follow-up panel:
			// schedule (explicit operator action), due
			// date, step, lifecycle state, cancel and
			// cancellation/failure reason. Drafts are
			// reviewed in the message list above; nothing
			// here approves or sends.
			const fu = data.follow_up || null;
			if (fu && ((Array.isArray(fu.jobs) && fu.jobs.length) || fu.can_schedule)) {
				const fuTr = data.translations || {};
				const fuReason = code => fuTr['follow_up_reason_' + code] || code || '';
				const fuJobs = (fu.jobs || []).map(job => `
					<div class="ai-sales-follow-up-job" data-job-id="${escapeHtml(job.sales_outreach_job_id)}">
						<span class="${getBubbleClass(job.status)}">${escapeHtml(fuTr['follow_up_state_' + job.lifecycle] || job.lifecycle || job.status || '')}</span>
						<span>${escapeHtml(fuTr.follow_up_step || 'Step')}: ${escapeHtml(job.sequence_step ?? '')}</span>
						${job.due_at ? `<span>${escapeHtml(fuTr.follow_up_due || 'Due')}: ${escapeHtml(window.__aiSalesFmtDate(job.due_at))}</span>` : ''}
						${job.lifecycle === 'draft_prepared' && job.sales_message_id ? `<span>${escapeHtml(fuTr.follow_up_review_draft || '')} (#${escapeHtml(job.sales_message_id)})</span>` : ''}
						${job.cancellation_reason ? `<div>${escapeHtml(fuTr.follow_up_reason || 'Reason')}: ${escapeHtml(fuReason(job.cancellation_reason))}</div>` : ''}
						${job.lifecycle === 'failed' && job.last_error ? `<div class="ai-sales-operational-panel__error">${escapeHtml(fuTr.error_label || 'Error')}: ${escapeHtml(job.last_error)}</div>` : ''}
						${['scheduled','due','processing','draft_prepared'].includes(job.lifecycle) ? `<button type="button" class="neutral-btn cancel-follow-up-btn" data-job-id="${escapeHtml(job.sales_outreach_job_id)}" data-conversation-id="${escapeHtml(conversationId)}">${escapeHtml(fuTr.follow_up_cancel || 'Cancel follow-up')}</button>` : ''}
					</div>`).join('');
				messagesContainer.insertAdjacentHTML('beforeend', `
					<div class="ai-sales-follow-up ai-sales-operational-panel ai-sales-operational-panel--info">
						<div class="ai-sales-operational-panel__title">${escapeHtml(fuTr.follow_up_title || 'Commercial follow-up')}</div>
						${fuJobs}
						${fu.can_schedule && fu.anchor_message_id ? `<button type="button" class="button-style-agree schedule-follow-up-btn" data-anchor-id="${escapeHtml(fu.anchor_message_id)}" data-conversation-id="${escapeHtml(conversationId)}">${escapeHtml(fuTr.follow_up_schedule || 'Schedule follow-up')} (${escapeHtml(fuTr.follow_up_step || 'Step')} ${escapeHtml(fu.next_step ?? '')})</button>` : ''}
						${!fu.can_schedule && Array.isArray(fu.schedule_blocked_reasons) && fu.schedule_blocked_reasons.length && !(fu.jobs || []).some(j => ['scheduled','due','processing','draft_prepared'].includes(j.lifecycle)) ? `<div>${escapeHtml(fuTr.follow_up_reason || 'Reason')}: ${escapeHtml(fu.schedule_blocked_reasons.map(fuReason).join(', '))}</div>` : ''}
						<div><small>${escapeHtml(fuTr.follow_up_note || '')}</small></div>
					</div>`);
			}
			if (Array.isArray(data.failed_jobs) && data.failed_jobs.length) {
				messagesContainer.insertAdjacentHTML('beforeend', data.failed_jobs.map(job => `
					<div class="ai-sales-failed-job ai-sales-operational-panel ai-sales-operational-panel--error">
						<strong>${escapeHtml((data.translations||{}).failed||'')}</strong>
						<span>${escapeHtml((data.translations||{}).attempts||'')}: ${escapeHtml(job.attempts)}</span>
						<div>${escapeHtml((data.translations||{}).error_label||'Error')}: ${escapeHtml(job.last_error || '')}</div>
						<span>${escapeHtml((data.translations||{}).message||'')}: ${escapeHtml(job.source_inbound_message_id)}</span>
						${job.retry_eligible === false ? `<div class="bubble bubble-warning">${escapeHtml((data.translations||{}).retry_invalid_discarded||'')}</div>` : `<button type="button" class="button-style-agree retry-failed-job-btn" data-source-id="${escapeHtml(job.source_inbound_message_id)}">${escapeHtml((data.translations||{}).retry||'')}</button>`}
					</div>`).join(''));
			}
			const generateReplyButtons =
				messagesContainer.querySelectorAll(
					'.generate-ai-sales-reply-btn'
				);

			generateReplyButtons.forEach(button => {
				button.addEventListener(
					'click',
					async () => {
						await generateAiSalesReply(
							conversationId,
							salesCompanyId,
							salesContactId,
							button
						);
					}
				);
			});


			const approveButtons = messagesContainer.querySelectorAll('.approve-sales-message-btn');
			approveButtons.forEach(button => {
				button.addEventListener(
					'click',
					async () => {
						const salesMessageId = Number(button.dataset.messageId);

						if (!salesMessageId) {
							return;
						}

						await approveSalesMessage(
							salesMessageId,
							conversationId,
							salesCompanyId,
							salesContactId,
							button
						);
					}
				);

			});

			// Follow-up schedule/cancel actions. Identity
			// is captured before any await; the view only
			// refreshes after a confirmed success and the
			// button state is restored on cancel/failure.
			messagesContainer.querySelectorAll('.schedule-follow-up-btn, .cancel-follow-up-btn').forEach(button => {
				button.addEventListener('click', async () => {
					const isCancel = button.classList.contains('cancel-follow-up-btn');
					const jobId = Number(button.dataset.jobId || 0);
					const anchorId = Number(button.dataset.anchorId || 0);
					const convId = Number(button.dataset.conversationId || conversationId);
					const tr = window.__aiSalesTranslations || {};
					if (isCancel && !(await aiSalesConfirm(tr.follow_up_cancel_confirm || 'Cancel this follow-up?'))) {
						return;
					}
					if (!messagesContainer.isConnected) return;
					const wasDisabled = button.disabled;
					button.disabled = true;
					try {
						const body = new FormData();
						body.append('action', isCancel ? 'cancel' : 'schedule');
						if (isCancel) body.append('sales_outreach_job_id', jobId);
						else body.append('anchor_message_id', anchorId);
						const response = await fetch('api/manage_sales_follow_up.php', {
							method: 'POST',
							headers: { 'Accept': 'application/json' },
							body
						});
						const result = await response.json();
						if (!result || result.success !== true) {
							throw new Error((result && result.message) || tr.action_failed || 'Action failed');
						}
						await loadSalesMessages(convId, salesCompanyId, salesContactId);
					} catch (error) {
						button.disabled = wasDisabled;
						await aiSalesAlert(error.message || tr.action_failed || 'Action failed');
					}
				});
			});

			const sendButtons = messagesContainer.querySelectorAll('.send-sales-message-btn');
			sendButtons.forEach(button => {
				button.addEventListener(
					'click',
					async () => {
						const salesMessageId = Number(button.dataset.messageId);

						if (!salesMessageId) {
							return;
						}

						await sendSalesMessage(
							salesMessageId,
							salesCompanyId,
							button
						);
					}
				);
			});

		} catch (error) {
			console.error(
				'Error loading sales messages:',
				error
			);

			if (window.__aiSalesLoadSeq?.[conversationId] !== loadSeq || !messagesContainer.isConnected || document.getElementById(`ai-sales-messages-${conversationId}`) !== messagesContainer || messagesContainer.querySelector('.ai-sales-draft-editor')) return;
			messagesContainer.innerHTML = `
				<h4>${escapeHtml(researchTr('messages', 'Messages'))}</h4>

				<p style="color:red;">
					${escapeHtml(researchTr('error_loading_messages', 'Error loading messages.'))}
				</p>
			`;
		}
	}

	async function generateAiSalesReply(
		conversationId,
		salesCompanyId,
		salesContactId,
		button
	) {
		const originalText =
			button.textContent;

		button.disabled = true;
		button.textContent =
			researchTr('generating', 'Generating...');

		try {
			const formData =
				new FormData();

			formData.append(
				'conversation_id',
				conversationId
			);


			const response =
				await fetch(
					'api/generate_sales_reply.php',
					{
						method: 'POST',
						headers: {
							'Accept':
								'application/json'
						},
						body: formData
					}
				);


			const data =
				await response.json();


			if (!data.success) {
				throw new Error(
					data.message ||
					researchTr('could_not_generate_reply', 'Could not generate AI sales reply.')
				);
			}


			await loadSalesMessages(
				conversationId,
				salesCompanyId,
				salesContactId
			);

		} catch (error) {
			console.error(
				'Error generating AI sales reply:',
				error
			);

			alert(
				error.message ||
				researchTr('error_generating_reply', 'Error generating AI sales reply.')
			);

			button.disabled = false;
			button.textContent =
				originalText;
		}
	}

	async function approveSalesMessage(
		salesMessageId,
		conversationId,
		salesCompanyId,
		salesContactId,
		button
	) {
		const originalText =
			button.textContent;
		// Outreach approval requires the explicit
		// communication confirmation checkbox rendered in
		// this draft's approval toolbar. Generation never
		// confirms; without the checkbox nothing is sent
		// to the approval endpoint.
		const confirmCheckbox = button.closest(
			'.ai-sales-message'
		)?.querySelector(
			'.ai-sales-outreach-confirm-checkbox'
		);
		if (confirmCheckbox && !confirmCheckbox.checked) {
			// Localized actionable inline error; approval
			// rejection is never silent.
			const errorEl = button.closest(
				'.ai-sales-message'
			)?.querySelector('.ai-sales-approval-error');
			const text = (window.__aiSalesTranslations || {})
				.outreach_approval_blocked
				|| (window.__aiSalesTranslations || {})
					.outreach_confirmation_required
				|| 'Communication confirmation required';
			if (errorEl) {
				errorEl.textContent = text;
				errorEl.hidden = false;
			} else {
				alert(text);
			}
			confirmCheckbox.focus();
			return;
		}

		button.disabled = true;
		button.textContent = researchTr('approving', 'Approving...');

		try {
			const formData =
				new FormData();

			formData.append(
				'sales_message_id',
				salesMessageId
			);
			formData.append(
				'expected_updated_at',
				button.dataset.updatedAt || ''
			);
			if (confirmCheckbox?.checked) {
				formData.append(
					'operator_confirmed_eligibility',
					'1'
				);
			}

			const response = await fetch(
				'api/approve_sales_message.php',
				{
					method: 'POST',
					headers: {
						'Accept': 'application/json'
					},
					body: formData
				}
			);

			const data =
				await response.json();

			if (!data.success) {
				throw new Error(
					data.message ||
					researchTr('could_not_approve', 'Could not approve message.')
				);
			}

			await loadSalesMessages(
				conversationId,
				salesCompanyId,
				salesContactId
			);

		} catch (error) {
			console.error(
				'Error approving sales message:',
				error
			);

			alert(
				error.message ||
				researchTr('error_approving', 'Error approving sales message.')
			);

			button.disabled = false;
			button.textContent =
				originalText;
		}
	}

	async function sendSalesMessage(
		salesMessageId,
		salesCompanyId,
		button
	) {
		const originalText =
			button.textContent;

		button.disabled = true;
		button.textContent = researchTr('sending_label', 'Sending...');

		try {
			const formData =
				new FormData();

			formData.append(
				'sales_message_id',
				salesMessageId
			);
			formData.append(
				'expected_updated_at',
				button.dataset.updatedAt || ''
			);

			const response = await fetch(
				'api/send_sales_message.php',
				{
					method: 'POST',
					headers: {
						'Accept': 'application/json'
					},
					body: formData
				}
			);

			const data =
				await response.json();

			if (!data.success) {
				throw new Error(
					data.message ||
					researchTr('could_not_send', 'Could not send message.')
				);
			}

			await loadSalesLeads(
				salesCompanyId
			);

		} catch (error) {
			console.error(
				'Error sending sales message:',
				error
			);

			alert(
				error.message ||
				researchTr('error_sending', 'Error sending sales message.')
			);

			button.disabled = false;
			button.textContent =
				originalText;
		}
	}

	
	// ---- Verified contact discovery (Phase 2 UI) ----
	// Presentation only: contacts render exactly as
	// persisted (no JS identity reconciliation, no
	// reclassification of verification state).  Every
	// contact field is untrusted external content and is
	// escaped; mailto/tel/wa.me/external links are only
	// built from values that validate for that scheme.
	const contactDiscoveryPolling = new Map();
	const contactDiscoveryInFlight = new Set();

	function contactText(value) {
		return String(value ?? '').trim();
	}

	function contactEnumKey(value) {
		return contactText(value)
			.toUpperCase()
			.replace(/[^A-Z0-9]+/g, '_')
			.replace(/^_+|_+$/g, '');
	}

	// Persisted boolean, defensively: the API sends a
	// real boolean, but legacy/database shapes ('t', 1,
	// '1') must not read the string 'f' as primary.
	function contactIsPrimary(contact) {
		const value = contact?.is_primary;
		return value === true || value === 1
			|| value === '1' || value === 't'
			|| value === 'true';
	}

	// Primary first for display only; the input order
	// (and array) is preserved for every other contact,
	// including when more than one row claims primary.
	function sortContactsPrimaryFirst(contacts) {
		return (Array.isArray(contacts) ? contacts : [])
			.map((contact, index) => ({ contact, index }))
			.sort((a, b) =>
				Number(contactIsPrimary(b.contact))
					- Number(contactIsPrimary(a.contact))
				|| a.index - b.index)
			.map(entry => entry.contact);
	}

	// Compact type indicator: named / department /
	// generic / phone / whatsapp / form.  A persisted
	// contact_type wins; without one the indicator is
	// derived from which channel fields are present
	// (presentation only, never stored back).
	function contactTypeInfo(contact) {
		const fallbacks = {
			named: 'Named contact',
			department: 'Department',
			generic: 'Generic contact',
			email: 'Email',
			phone: 'Phone',
			whatsapp: 'WhatsApp',
			form: 'Contact form',
			linkedin: 'LinkedIn'
		};
		const known = {
			NAMED: 'named',
			NAMED_PERSON: 'named',
			PERSON: 'named',
			INDIVIDUAL: 'named',
			DEPARTMENT: 'department',
			DEPT: 'department',
			GENERIC: 'generic',
			GENERIC_CORPORATE: 'generic',
			CORPORATE: 'generic',
			COMPANY: 'generic',
			GENERAL: 'generic',
			EMAIL: 'email',
			PHONE: 'phone',
			TELEPHONE: 'phone',
			WHATSAPP: 'whatsapp',
			FORM: 'form',
			CONTACT_FORM: 'form',
			LINKEDIN: 'linkedin'
		};
		const raw = contactEnumKey(
			contact.contact_type || contact.type
		);
		if (raw && known[raw]) {
			const key = known[raw];
			return {
				key,
				// contact_type_email / _linkedin alias to
				// the already-localized channel labels
				// until their own keys are delivered.
				label: researchTr(
					`contact_type_${key}`,
					key === 'email'
						? researchTr(
							'contact_email',
							fallbacks[key]
						)
						: key === 'linkedin'
							? researchTr(
								'channel_linkedin',
								fallbacks[key]
							)
							: fallbacks[key]
				)
			};
		}
		if (raw) {
			// Unknown persisted value stays visible.
			return {
				key: 'generic',
				label: aiSalesEnumLabel(
					'contact_type_',
					contact.contact_type || contact.type
				)
			};
		}
		const key = contactText(contact.name || contact.full_name)
			? 'named'
			: contactText(contact.department)
				? 'department'
				: contactText(contact.whatsapp)
					&& !contactText(contact.email)
					? 'whatsapp'
					: contactText(contact.contact_form_url)
						&& !contactText(contact.email)
						? 'form'
						: contactText(contact.phone)
							&& !contactText(contact.email)
							? 'phone'
							: 'generic';
		return {
			key,
			label: researchTr(
				`contact_type_${key}`,
				fallbacks[key]
			)
		};
	}

	// Verification badge from one persisted state:
	// official published / externally corroborated /
	// unverified / inferred / rejected / manual.
	// Absent state (legacy rows) shows no badge rather
	// than inventing one.  Used for the headline state
	// and, separately, for every channel's provenance,
	// so one verified channel never implies the others.
	function contactVerificationInfoFromStatus(value) {
		const raw = contactEnumKey(value);
		if (!raw) {
			return null;
		}
		const known = {
			OFFICIAL_PUBLISHED: 'official_published',
			OFFICIAL: 'official_published',
			OFFICIAL_VERIFIED: 'official_published',
			VERIFIED_OFFICIAL: 'official_published',
			EXTERNALLY_CORROBORATED: 'externally_corroborated',
			EXTERNAL_CORROBORATED: 'externally_corroborated',
			CORROBORATED: 'externally_corroborated',
			EXTERNAL: 'externally_corroborated',
			UNVERIFIED: 'unverified',
			UNVERIFIED_SUGGESTION: 'unverified',
			NOT_VERIFIED: 'unverified',
			PENDING_VERIFICATION: 'unverified',
			INFERRED: 'inferred',
			REJECTED: 'rejected',
			MANUAL: 'manual',
			MANUALLY_VERIFIED: 'manual',
			MANUAL_VERIFIED: 'manual',
			VERIFIED: 'verified'
		};
		const fallbacks = {
			official_published: 'Official published',
			externally_corroborated: 'Externally corroborated',
			unverified: 'Unverified',
			inferred: 'Inferred',
			rejected: 'Rejected',
			manual: 'Manual',
			verified: 'Verified'
		};
		const key = known[raw];
		if (!key) {
			return {
				key: 'unverified',
				label: aiSalesEnumLabel(
					'contact_verification_',
					value
				)
			};
		}
		return {
			key,
			// inferred / rejected alias to the
			// already-localized research labels until
			// their contact keys are delivered.
			label: researchTr(
				`contact_verification_${key}`,
				key === 'inferred'
					? researchTr(
						'state_inferred',
						fallbacks[key]
					)
					: key === 'rejected'
						? researchTr(
							'stage_status_rejected',
							fallbacks[key]
						)
						: fallbacks[key]
			)
		};
	}

	function contactVerificationInfo(contact) {
		return contactVerificationInfoFromStatus(
			contact.verification_status
				|| contact.verification_state
		);
	}

	// Localized source label for a persisted source_type.
	// COMPANY_WEBSITE (the contact pipeline's value) and
	// the other pipeline values must never render raw;
	// each aliases to an already-localized label until
	// its precise key is delivered by the server.
	function contactSourceTypeLabel(value) {
		const raw = contactEnumKey(value);
		if (!raw) {
			return '';
		}
		const aliases = {
			COMPANY_WEBSITE: [
				'source_type_company_website',
				'source_type_official_website',
				'Company website'
			],
			OFFICIAL_WEBSITE: [
				'source_type_official_website',
				'source_type_official_website',
				'Official website'
			],
			OFFICIAL: [
				'source_type_official_website',
				'source_type_official_website',
				'Official website'
			],
			WEBSITE: [
				'source_type_company_website',
				'website_label',
				'Website'
			],
			OFFICIAL_SEARCH_RESULT: [
				'source_type_official_search_result',
				'source_type_official_website',
				'Official search result'
			],
			EXTERNAL_SEARCH_RESULT: [
				'source_type_external_search_result',
				'source_type_external',
				'External search result'
			],
			SEARCH_RESULT: [
				'source_type_search_result',
				'source_type_web',
				'Search result'
			],
			DIRECTORY: [
				'source_type_directory',
				'source_type_external',
				'Directory'
			],
			REGISTRY: [
				'source_type_registry',
				'source_type_external',
				'Registry'
			]
		};
		const alias = aliases[raw];
		if (alias) {
			return researchTr(
				alias[0],
				researchTr(alias[1], alias[2])
			);
		}
		return aiSalesEnumLabel('source_type_', value);
	}

	// Per-field provenance as persisted: an object keyed
	// by field, or its JSON string form from the DB.
	function contactProvenance(contact) {
		const raw = contact?.channel_provenance;
		if (raw && typeof raw === 'object'
			&& !Array.isArray(raw)) {
			return raw;
		}
		if (typeof raw === 'string' && raw.trim()) {
			try {
				const parsed = JSON.parse(raw);
				return parsed && typeof parsed === 'object'
					&& !Array.isArray(parsed)
					? parsed
					: {};
			} catch {
				return {};
			}
		}
		return {};
	}

	// Verification + source for ONE channel, from its
	// own provenance entry only.
	function contactChannelProvenanceHtml(
		kind,
		provenance
	) {
		const fields = {
			email: ['email'],
			phone: ['phone'],
			whatsapp: ['whatsapp'],
			form: [
				'contact_form_url',
				'contact_form',
				'form'
			],
			linkedin: ['linkedin_url', 'linkedin']
		}[kind] || [kind];
		const entry = fields
			.map(field => provenance?.[field])
			.find(value => value
				&& typeof value === 'object');
		if (!entry) {
			return '';
		}
		const verification =
			contactVerificationInfoFromStatus(
				entry.verification_status
					|| entry.verification_state
			);
		const sourceLabel = contactSourceTypeLabel(
			entry.source_type
		);
		if (!verification && !sourceLabel) {
			return '';
		}
		return `
				<span class="ai-sales-contact-channel-provenance">
					${verification ? `<span class="bubble ai-sales-contact-verification ai-sales-contact-channel-verification ai-sales-contact-verification--${verification.key}" data-channel-verification="${kind}:${verification.key}">${escapeHtml(verification.label)}</span>` : ''}
					${sourceLabel ? `<span class="ai-sales-contact-channel-source">${escapeHtml(sourceLabel)}</span>` : ''}
				</span>`;
	}

	function contactHttpUrl(value) {
		try {
			const url = new URL(contactText(value));
			return url.protocol === 'http:'
				|| url.protocol === 'https:'
				? url
				: null;
		} catch {
			return null;
		}
	}

	function contactValidEmail(value) {
		const email = contactText(value);
		return /^[^\s@<>"']+@[^\s@<>"']+\.[^\s@<>"']+$/
			.test(email)
			? email
			: '';
	}

	// tel: target only from a plausible phone number
	// (digits, one leading +, common separators).
	function contactTelHref(value) {
		const phone = contactText(value);
		if (!/^\+?[0-9][0-9\s().-]*$/.test(phone)) {
			return '';
		}
		const digits = phone.replace(/\D/g, '');
		if (digits.length < 7 || digits.length > 15) {
			return '';
		}
		return `tel:${phone.startsWith('+') ? '+' : ''}${digits}`;
	}

	// wa.me target only from 7-15 digits.
	function contactWhatsappHref(value) {
		const digits = contactText(value).replace(/\D/g, '');
		return digits.length >= 7 && digits.length <= 15
			? `https://wa.me/${digits}`
			: '';
	}

	// Relevance vs confidence, each only when persisted.
	// Accepts a 0-1 fraction or a 0-100 score.
	function contactScoreText(value) {
		if (value === null || value === undefined
			|| value === '') {
			return '';
		}
		const number = Number(value);
		if (!Number.isFinite(number)) {
			return '';
		}
		const score = number > 0 && number <= 1
			? Math.round(number * 100)
			: Math.round(number);
		return `${score} / 100`;
	}

	function contactEvidenceText(contact) {
		const evidence = contact.evidence;
		if (typeof evidence === 'string') {
			return evidence.trim();
		}
		if (Array.isArray(evidence)) {
			return evidence
				.map(entry => typeof entry === 'string'
					? entry
					: contactText(
						entry?.text || entry?.snippet
							|| entry?.quote || entry?.summary
					))
				.filter(Boolean)
				.join(' ');
		}
		if (evidence && typeof evidence === 'object') {
			return contactText(
				evidence.text || evidence.snippet
					|| evidence.quote || evidence.summary
			);
		}
		return '';
	}

	function contactChannelRow(
		kind,
		label,
		valueHtml,
		provenanceHtml = ''
	) {
		return `
			<p class="ai-sales-contact-channel ai-sales-contact-channel--${kind}">
				<span class="ai-sales-contact-channel-label">${escapeHtml(label)}</span>
				${valueHtml}
				${provenanceHtml}
			</p>`;
	}

	function renderSalesContact(contact) {
		const safe = contact && typeof contact === 'object'
			? contact
			: {};
		const type = contactTypeInfo(safe);
		const verification = contactVerificationInfo(safe);
		const primary = contactIsPrimary(safe);
		const provenance = contactProvenance(safe);
		const departmentKey = contactText(safe.department)
			.toLowerCase()
			.replace(/[^a-z0-9]+/g, '_')
			.replace(/^_+|_+$/g, '');
		const departmentFallbacks = {
			inventory_warehouse: 'Inventory / Warehouse',
			purchasing: 'Purchasing',
			logistics: 'Logistics',
			operations: 'Operations',
			management: 'Management',
			sales: 'Sales',
			support: 'Support',
			generic: 'General',
			other: 'Other'
		};
		const department = departmentKey
			? researchTr(
				'contact_department_' + departmentKey,
				departmentFallbacks[departmentKey]
					|| contactText(safe.department)
			)
			: '';
		// The API fills full_name with the raw department
		// key ('generic', 'sales', ...) or the email when
		// there is no person name.  That synthetic value
		// is not a name: the localized department / type
		// label heads the card instead.  A real persisted
		// name is always shown exactly as stored.
		const rawName = contactText(
			safe.name || safe.full_name
		);
		const composedName = [
			contactText(safe.first_name),
			contactText(safe.last_name)
		].filter(Boolean).join(' ');
		const syntheticName = rawName !== ''
			&& (rawName.toLowerCase()
					=== contactText(safe.department)
						.toLowerCase()
				|| Object.prototype.hasOwnProperty.call(
					departmentFallbacks,
					rawName.toLowerCase()
						.replace(/[^a-z0-9]+/g, '_')
				)
				|| rawName.toLowerCase()
					=== contactText(safe.email)
						.toLowerCase());
		const name = syntheticName
			? composedName
			: rawName || composedName;
		const title = contactText(safe.job_title || safe.title);
		const heading = name || department || type.label;
		const subtitleParts = [title, department]
			.filter((part, index, parts) => part
				&& part.toLowerCase() !== heading.toLowerCase()
				&& parts.findIndex(other => other
					&& other.toLowerCase() === part.toLowerCase())
					=== index);
		const channels = [];
		let hasChannelVerification = false;
		const channelRow = (kind, label, valueHtml) => {
			const provenanceHtml =
				contactChannelProvenanceHtml(
					kind,
					provenance
				);
			if (provenanceHtml.includes(
				'data-channel-verification='
			)) {
				hasChannelVerification = true;
			}
			return contactChannelRow(
				kind,
				label,
				valueHtml,
				provenanceHtml
			);
		};

		const email = contactText(safe.email);
		if (email) {
			const valid = contactValidEmail(email);
			channels.push(channelRow(
				'email',
				researchTr('contact_email', 'Email'),
				valid
					? `<a class="ai-sales-contact-link" href="mailto:${escapeHtml(valid)}">${escapeHtml(email)}</a>`
					: `<span class="ai-sales-contact-value-text">${escapeHtml(email)}</span>`
			));
		}
		const phone = contactText(safe.phone);
		if (phone) {
			const href = contactTelHref(phone);
			channels.push(channelRow(
				'phone',
				researchTr('contact_phone', 'Phone'),
				href
					? `<a class="ai-sales-contact-link" href="${escapeHtml(href)}">${escapeHtml(phone)}</a>`
					: `<span class="ai-sales-contact-value-text">${escapeHtml(phone)}</span>`
			));
		}
		const whatsapp = contactText(safe.whatsapp);
		if (whatsapp) {
			const href = contactWhatsappHref(whatsapp);
			channels.push(channelRow(
				'whatsapp',
				researchTr('contact_whatsapp', 'WhatsApp'),
				href
					? `<a class="ai-sales-contact-link" href="${escapeHtml(href)}" target="_blank" rel="noopener noreferrer">${escapeHtml(whatsapp)}</a>`
					: `<span class="ai-sales-contact-value-text">${escapeHtml(whatsapp)}</span>`
			));
		}
		const formUrl = contactText(safe.contact_form_url);
		if (formUrl) {
			const url = contactHttpUrl(formUrl);
			channels.push(channelRow(
				'form',
				researchTr('contact_form', 'Contact form'),
				url
					? `<a class="ai-sales-contact-link" href="${escapeHtml(url.href)}" target="_blank" rel="noopener noreferrer">${escapeHtml(researchTr('open_contact_form', 'Open contact form'))}</a>`
					: `<span class="ai-sales-contact-value-text">${escapeHtml(formUrl)}</span>`
			));
		}
		const linkedin = contactText(safe.linkedin_url);
		if (linkedin) {
			const url = contactHttpUrl(linkedin);
			if (url) {
				channels.push(channelRow(
					'linkedin',
					'LinkedIn',
					`<a class="ai-sales-contact-link" href="${escapeHtml(url.href)}" target="_blank" rel="noopener noreferrer">LinkedIn</a>`
				));
			}
		}

		const relevance = contactScoreText(safe.relevance_score);
		const confidence = contactScoreText(safe.confidence_score);
		const evidence = contactEvidenceText(safe);
		const sourceUrl = contactHttpUrl(safe.source_url);
		const discoveredAt = contactText(
			safe.discovered_at || safe.created_at
		);
		// With per-channel provenance the headline badge
		// would imply every channel shares the strongest
		// state, so each channel carries its own instead.
		// Legacy rows without provenance keep it.
		const headlineVerification = hasChannelVerification
			? null
			: verification;

		return `
			<article class="ai-sales-contact${primary ? ' ai-sales-contact--primary' : ''}" data-contact-type="${type.key}"${primary ? ' data-contact-primary="true"' : ''}${headlineVerification ? ` data-contact-verification="${headlineVerification.key}"` : ''}>
				<div class="ai-sales-contact-badges">
					${primary ? `<span class="bubble ai-sales-contact-primary">${escapeHtml(researchTr('primary_contact', 'Primary contact'))}</span>` : ''}
					<span class="ai-sales-contact-type ai-sales-contact-type--${type.key}">${escapeHtml(type.label)}</span>
					${headlineVerification ? `<span class="bubble ai-sales-contact-verification ai-sales-contact-verification--${headlineVerification.key}">${escapeHtml(headlineVerification.label)}</span>` : ''}
				</div>
				<strong class="ai-sales-contact-name">${escapeHtml(heading)}</strong>
				${subtitleParts.length > 0 ? `<p class="ai-sales-contact-subtitle">${escapeHtml(subtitleParts.join(' · '))}</p>` : ''}
				${channels.join('')}
				${relevance || confidence ? `
					<p class="ai-sales-contact-scores">
						${relevance ? `<span class="ai-sales-contact-score"><span>${escapeHtml(researchTr('contact_relevance', 'Relevance'))}</span> <strong>${escapeHtml(relevance)}</strong></span>` : ''}
						${confidence ? `<span class="ai-sales-contact-score"><span>${escapeHtml(researchTr('contact_confidence', 'Confidence'))}</span> <strong>${escapeHtml(confidence)}</strong></span>` : ''}
					</p>` : ''}
				${evidence ? `<p class="ai-sales-contact-evidence"><strong>${escapeHtml(researchTr('contact_evidence', 'Evidence'))}:</strong> ${escapeHtml(evidence)}</p>` : ''}
				${sourceUrl || discoveredAt ? `
					<p class="ai-sales-contact-meta">
						${sourceUrl ? `<span class="ai-sales-contact-source">${escapeHtml(researchTr('source_label', 'Source'))}: <a class="ai-sales-contact-link" href="${escapeHtml(sourceUrl.href)}" target="_blank" rel="noopener noreferrer">${escapeHtml(safe.source_type ? contactSourceTypeLabel(safe.source_type) : sourceUrl.hostname)}</a></span>` : ''}
						${discoveredAt ? `<span class="ai-sales-contact-discovered">${escapeHtml(researchTr('contact_discovered_at', 'Discovered'))}: ${escapeHtml(discoveredAt)}</span>` : ''}
					</p>` : ''}
			</article>`;
	}

	function contactDiscoveryProgressHtml(state, message) {
		const progressState = [
			'queued',
			'processing',
			'retrying'
		].includes(state)
			? state
			: 'processing';
		return `
			<div
				class="ai-sales-research-progress ai-sales-contact-progress"
				data-contact-progress="${progressState}"
				role="status"
				aria-live="polite"
			>
				<span class="ai-sales-research-spinner" aria-hidden="true"></span>
				<span class="ai-sales-research-progress-text">
					<strong>${escapeHtml(message)}</strong>
					<small>${escapeHtml(researchTr('contact_discovery_hint', 'Looking for verified public contact channels. No message will be sent.'))}</small>
				</span>
				<span class="ai-sales-research-progress-bar" aria-hidden="true"><span></span></span>
			</div>`;
	}

	// Pure render of the Contacts card body.  `options.job`
	// is the async discovery job publicView when known;
	// otherwise the company's persisted
	// contact_search_status drives the state.
	function renderContactsSection(company, contacts, options = {}) {
		const safeCompany = company || {};
		// Defensive display order: primary first even if
		// the API order changes; input is not mutated.
		const list = sortContactsPrimaryFirst(contacts);
		const job = options.job || null;
		const salesCompanyId = Number(
			safeCompany.sales_company_id
		);
		const qualificationStatus = String(
			safeCompany.qualification_status || 'PENDING'
		).toUpperCase();
		const qualificationLevel = String(
			safeCompany.qualification_level || ''
		).toUpperCase();
		// Manual contact discovery precedes final
		// qualification: STALE, LOW and unqualified
		// prospects are eligible with sufficient
		// identity or an official website.  Automatic
		// SKIPPED restrictions stay separate.
		const hasContactIdentity = Boolean(
			String(
				safeCompany.company_name
				|| safeCompany.verified_name || ''
			).trim()
			&& String(
				safeCompany.website
				|| safeCompany.domain
				|| safeCompany.country
				|| safeCompany.city
				|| safeCompany.industry
				|| safeCompany.business_activity
				|| ''
			).trim()
		);
		let contactSearchStatus = String(
			safeCompany.contact_search_status || 'PENDING'
		).toUpperCase();
		// Compatibility with companies qualified before
		// SKIPPED was introduced.
		if (contactSearchStatus === 'PENDING'
			&& qualificationStatus === 'COMPLETED'
			&& qualificationLevel === 'LOW') {
			contactSearchStatus = 'SKIPPED';
		}

		const jobStatus = String(job?.status || '').toUpperCase();
		const jobOutcome = String(job?.outcome || '').toUpperCase();
		const jobActive = jobStatus === 'PENDING'
			|| jobStatus === 'PROCESSING';
		const jobRetrying = jobStatus === 'PENDING'
			&& Number(job?.attempts) > 0;
		const jobNoContacts = jobStatus === 'COMPLETED'
			&& [
				'NO_CONTACTS',
				'NO_CONTACTS_FOUND',
				'INSUFFICIENT_EVIDENCE',
				'NOT_FOUND',
				'EMPTY',
				'NONE'
			]
				.includes(jobOutcome);
		const legacySearching = !job
			&& contactSearchStatus === 'SEARCHING';
		const active = jobActive || legacySearching;

		// Header status badge.
		let badgeState = 'pending';
		let badgeLabel = researchTr(
			'contact_status_pending', 'PENDING'
		);
		if (jobActive) {
			badgeState = jobRetrying
				? 'retrying'
				: jobStatus === 'PENDING'
					? 'queued'
					: 'processing';
			badgeLabel = researchTr(
				`contact_status_${badgeState}`,
				badgeState.toUpperCase()
			);
		} else if (jobStatus === 'FAILED'
			|| (!job && contactSearchStatus === 'FAILED')) {
			badgeState = 'failed';
			badgeLabel = researchTr(
				'contact_status_failed', 'FAILED'
			);
		} else if (jobNoContacts
			|| (!job && contactSearchStatus === 'NOT_FOUND')) {
			badgeState = 'no-contacts';
			badgeLabel = researchTr(
				'contact_status_no_contacts', 'NO CONTACTS'
			);
		} else if (jobStatus === 'COMPLETED'
			|| (!job && ['COMPLETED', 'FOUND']
				.includes(contactSearchStatus))) {
			badgeState = 'completed';
			badgeLabel = researchTr(
				'contact_status_completed', 'COMPLETED'
			);
		} else if (legacySearching) {
			badgeState = 'processing';
			badgeLabel = researchTr(
				'contact_status_processing', 'PROCESSING'
			);
		} else if (!job && contactSearchStatus === 'SKIPPED') {
			badgeState = 'skipped';
			badgeLabel = researchTr(
				'contact_status_skipped', 'SKIPPED'
			);
		} else if (!hasContactIdentity
			&& list.length === 0) {
			badgeState = 'waiting';
			badgeLabel = researchTr(
				'contact_status_waiting', 'WAITING'
			);
		}

		const failed = badgeState === 'failed';
		const showButton = hasContactIdentity;
		const buttonLabel = failed
			? researchTr(
				'retry_contact_discovery',
				'Retry contact discovery'
			)
			: list.length > 0
				|| ['COMPLETED', 'FOUND', 'NOT_FOUND']
					.includes(contactSearchStatus)
				|| jobStatus === 'COMPLETED'
				? researchTr(
					'rerun_contact_discovery',
					'Re-run contact discovery'
				)
				: researchTr('find_contacts', 'Find contacts');

		// Async progress / outcome panel.
		let panelHtml = '';
		if (active) {
			const state = jobRetrying
				? 'retrying'
				: jobStatus === 'PENDING'
					? 'queued'
					: 'processing';
			panelHtml = contactDiscoveryProgressHtml(
				state,
				state === 'retrying'
					? researchTr('contact_discovery_retrying', 'Contact discovery will be retried automatically...')
					: state === 'queued'
						? researchTr('contact_discovery_queued', 'Contact discovery queued...')
						: researchTr('searching_contacts', 'Searching for contacts...')
			);
		} else if (failed) {
			panelHtml = `
				<div class="ai-sales-research-alert ai-sales-research-alert--error ai-sales-contact-alert" role="alert">
					${researchIcon('warning')}
					<p>${escapeHtml(contactText(job?.error) || researchTr('contact_discovery_failed', 'Contact discovery could not be completed.'))}</p>
				</div>
				${job?.diagnostics ? researchDiagnosticsHtml(job.diagnostics, 'contact_discovery_diagnostics', 'Contact discovery diagnostics') : ''}`;
		} else if (jobNoContacts && list.length > 0) {
			panelHtml = `
				<div class="ai-sales-research-alert ai-sales-research-alert--warning ai-sales-contact-alert" role="status">
					${researchIcon('warning')}
					<p>${escapeHtml(researchTr('contact_discovery_no_contacts', 'No new verified contacts were found.'))}</p>
				</div>
				${job?.diagnostics ? researchDiagnosticsHtml(job.diagnostics, 'contact_discovery_diagnostics', 'Contact discovery diagnostics') : ''}`;
		} else if (jobStatus === 'COMPLETED' && list.length > 0) {
			panelHtml = `
				<div class="ai-sales-research-alert ai-sales-contact-alert ai-sales-contact-alert--completed" role="status">
					${researchIcon('check')}
					<p>${escapeHtml(researchTr('contact_discovery_completed', 'Contact discovery completed.'))}</p>
				</div>
				${job?.diagnostics ? researchDiagnosticsHtml(job.diagnostics, 'contact_discovery_diagnostics', 'Contact discovery diagnostics') : ''}`;
		} else if (jobStatus === 'COMPLETED'
			&& job?.diagnostics) {
			// Completed with no contacts to list (including
			// the no-contacts outcome): the empty state
			// below carries the message, diagnostics stay
			// visible instead of being dropped.
			panelHtml = researchDiagnosticsHtml(
				job.diagnostics,
				'contact_discovery_diagnostics',
				'Contact discovery diagnostics'
			);
		}

		// Body: list, or a localized empty / waiting state.
		let bodyHtml = '';
		if (list.length > 0) {
			bodyHtml = `
				<div class="ai-sales-contact-list">
					${list.map(contact => renderSalesContact(contact)).join('')}
				</div>`;
		} else if (!hasContactIdentity
			&& !active && !failed) {
			bodyHtml = `
				<div class="ai-sales-contacts-empty" data-contacts-empty="waiting">
					<p>${escapeHtml(researchTr('contact_identity_first', 'Company identity or official website information is required first.'))}</p>
				</div>`;
		} else if (!job && contactSearchStatus === 'SKIPPED') {
			bodyHtml = `
				<div class="ai-sales-contacts-empty" data-contacts-empty="skipped">
					<p>${escapeHtml(researchTr('contact_skipped_low', 'Automatic contact search was skipped because the company received a LOW qualification.'))}</p>
				</div>`;
		} else if (!active && !failed) {
			bodyHtml = `
				<div class="ai-sales-contacts-empty" data-contacts-empty="none">
					<strong>${escapeHtml(researchTr('contacts_empty', 'No contacts yet'))}</strong>
					<p>${escapeHtml(badgeState === 'no-contacts'
						? researchTr('no_contacts_found_msg', 'No verified relevant contacts were found.')
						: researchTr('contacts_empty_hint', 'Run contact discovery to look for verified public contact channels.'))}</p>
					${safeCompany.contact_searched_at ? `<p class="ai-sales-contact-search-date">${escapeHtml(researchTr('searched_label', 'Searched'))}: ${escapeHtml(safeCompany.contact_searched_at)}</p>` : ''}
				</div>`;
		}

		return `
			<div class="ai-sales-card-title ai-sales-contacts-header">
				<h3 class="ai-sales-contacts-title">
					<span class="ai-sales-message-meta-item">
						<svg class="ai-sales-icon" width="20" height="20" aria-hidden="true" focusable="false" style="width: 20px; height: 20px;" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="7.5" r="3"></circle><path d="M6 20v-1c0-3.1 2.7-5.5 6-5.5s6 2.4 6 5.5v1"></path><path d="M6 20h12"></path></svg>
						${escapeHtml(researchTr('contacts', 'Contacts'))}
						${list.length > 0 ? `<span class="ai-sales-contacts-count">${list.length}</span>` : ''}
					</span>
				</h3>
				<span class="bubble ai-sales-contact-status ai-sales-contact-status--${badgeState}">${escapeHtml(badgeLabel)}</span>
			</div>
			${showButton ? `
				<div class="ai-sales-contact-actions">
					<button type="button" class="ai-sales-research-btn ai-sales-research-btn--primary button-style-agree ai-sales-contact-discovery-btn" data-find-contacts-company-id="${salesCompanyId}"${active ? ' disabled aria-busy="true"' : ''}>
						${researchIcon('refresh')}
						<span data-contact-button-label>${escapeHtml(buttonLabel)}</span>
					</button>
				</div>` : ''}
			<div id="ai-sales-contact-discovery-status" class="ai-sales-contact-discovery-status">${panelHtml}</div>
			${bodyHtml}`;
	}

	function contactDiscoveryElements(salesCompanyId) {
		return {
			panel: document.getElementById(
				'ai-sales-contact-discovery-status'
			),
			button: document.querySelector(
				`[data-find-contacts-company-id="${salesCompanyId}"]`
			)
		};
	}

	function showContactDiscoveryStatus(
		salesCompanyId,
		message,
		diagnostics = null,
		isError = false,
		progressState = null,
		tone = null
	) {
		const { panel } =
			contactDiscoveryElements(salesCompanyId);
		if (!panel) {
			return;
		}
		if (!message && !diagnostics) {
			panel.innerHTML = '';
			return;
		}
		if (progressState && !isError) {
			panel.innerHTML =
				contactDiscoveryProgressHtml(
					progressState,
					message
				) + researchDiagnosticsHtml(
					diagnostics,
					'contact_discovery_diagnostics',
					'Contact discovery diagnostics'
				);
			return;
		}
		panel.innerHTML = `
			<div
				class="ai-sales-research-alert ai-sales-contact-alert ${isError
					? 'ai-sales-research-alert--error'
					: tone === 'completed'
						? 'ai-sales-contact-alert--completed'
						: 'ai-sales-research-alert--warning'}"
				role="${isError ? 'alert' : 'status'}"
				aria-live="polite"
			>
				${researchIcon(tone === 'completed' && !isError ? 'check' : 'warning')}
				<p>${escapeHtml(message)}</p>
			</div>
			${researchDiagnosticsHtml(
				diagnostics,
				'contact_discovery_diagnostics',
				'Contact discovery diagnostics'
			)}`;
	}

	function setContactDiscoveryButtonBusy(
		salesCompanyId,
		busy,
		label = null
	) {
		const { button } =
			contactDiscoveryElements(salesCompanyId);
		if (!button) {
			return;
		}
		button.disabled = busy;
		button.setAttribute?.(
			'aria-busy',
			busy ? 'true' : 'false'
		);
		button.classList?.toggle(
			'is-busy',
			Boolean(busy)
		);
		// While busy the progress indicator carries the
		// status label; the button keeps its action label.
		if (label && !busy) {
			const labelElement = button.querySelector?.(
				'[data-contact-button-label]'
			);
			if (labelElement) {
				labelElement.textContent = label;
			} else {
				button.textContent = label;
			}
		}
	}

	// Browser state per company, bound to the
	// authenticated user before enqueue — same contract
	// as async research (see research job state above).
	function readContactDiscoveryJobStates() {
		try {
			const parsed = JSON.parse(
				researchJobStorage()
					?.getItem('aiSalesContactDiscoveryJobs')
					|| '{}'
			);
			return parsed && typeof parsed === 'object'
				&& !Array.isArray(parsed)
				? parsed
				: {};
		} catch {
			return {};
		}
	}

	function readContactDiscoveryJobState(salesCompanyId) {
		const state = readContactDiscoveryJobStates()[
			String(salesCompanyId)
		];
		return state && typeof state === 'object'
			? state
			: null;
	}

	function saveContactDiscoveryJobState(salesCompanyId, state) {
		const states = readContactDiscoveryJobStates();
		if (state) {
			states[String(salesCompanyId)] = state;
		} else {
			delete states[String(salesCompanyId)];
		}
		try {
			researchJobStorage()?.setItem(
				'aiSalesContactDiscoveryJobs',
				JSON.stringify(states)
			);
		} catch {
			// Storage unavailable: polling still works for
			// this view; refresh recovery falls back to the
			// latest-job lookup by company.
		}
	}

	function newContactDiscoveryRequestKey() {
		const uuid =
			window.crypto?.randomUUID?.() ||
			`${Date.now()}-${Math.random()
				.toString(36)
				.slice(2, 12)}`;
		return `contacts-${uuid}`.slice(0, 64);
	}

	// Status payload shapes: the job publicView under
	// data (current), under job / data.job, or an
	// explicit empty result when the company has no
	// job: HTTP 200 {success:true, job:null,
	// has_job:false} (also data:{job:null,...}).  An
	// empty result is a normal terminal answer for
	// recovery: never an error, never polled and never
	// a reason to create a job.
	function contactDiscoveryJobFromData(data) {
		const candidates = [
			data?.job,
			data?.data?.job,
			data?.data,
			data
		];
		for (const candidate of candidates) {
			if (candidate && typeof candidate === 'object'
				&& !Array.isArray(candidate)
				&& (candidate.job_id || candidate.status)) {
				return { job: candidate, empty: false };
			}
		}
		const empty = data?.has_job === false
			|| data?.job === null
			|| data?.data?.job === null
			|| data?.data?.has_job === false
			|| data?.data === null;
		return { job: null, empty };
	}

	// Fresh authenticated identity from the server; page
	// globals are never trusted for the binding.
	async function currentContactDiscoveryUser() {
		try {
			const { response, data } =
				await fetchDiscoveryJson(
					'api/get_sales_contact_discovery_status.php'
						+ '?current_user=1',
					{
						headers: {
							'Accept': 'application/json'
						}
					},
					window.__AI_SALES_FETCH_TIMEOUT_MS || 10000
				);
			const userId = Number(data?.data?.user_id);
			if (response.ok && data?.success
				&& Number.isInteger(userId) && userId > 0) {
				return { userId, status: response.status };
			}
			return { userId: null, status: response.status };
		} catch (networkError) {
			return { userId: null, status: 0 };
		}
	}

	function showContactDiscoveryAuthFailure(
		salesCompanyId,
		status
	) {
		showContactDiscoveryStatus(
			salesCompanyId,
			status === 401 || status === 403
				? researchTr(
					'contact_discovery_session_expired',
					'Your session has expired. Sign in again to resume checking contact discovery.'
				)
				: researchTr(
					'contact_discovery_queue_failed',
					'Could not queue contact discovery. Submit again to safely resume the same request.'
				),
			null,
			true
		);
		setContactDiscoveryButtonBusy(
			salesCompanyId,
			false,
			researchTr(
				'retry_contact_discovery',
				'Retry contact discovery'
			)
		);
	}

	async function pollContactDiscoveryJob(salesCompanyId, jobId) {
		if (contactDiscoveryPolling.has(salesCompanyId)) {
			return contactDiscoveryPolling.get(salesCompanyId);
		}
		const polling = (async () => {
			while (true) {
				let result;
				try {
					result = await fetchDiscoveryJson(
						'api/get_sales_contact_discovery_status.php'
							+ `?job_id=${encodeURIComponent(jobId)}`,
						{
							headers: {
								'Accept': 'application/json'
							}
						},
						window.__AI_SALES_FETCH_TIMEOUT_MS || 10000
					);
				} catch (networkError) {
					showContactDiscoveryStatus(
						salesCompanyId,
						researchTr(
							'contact_discovery_connection_retry',
							'Connection interrupted. Retrying contact discovery status...'
						),
						null,
						false,
						'retrying'
					);
					await discoveryDelay(
						window.__AI_SALES_POLL_MS || 3000
					);
					continue;
				}
				const { response, data } = result;
				if (!response.ok || !data?.success) {
					if (response.status >= 500) {
						await discoveryDelay(
							window.__AI_SALES_POLL_MS || 3000
						);
						continue;
					}
					if (response.status === 404) {
						// Another account's job, or it is
						// gone: clear saved state and show
						// none of its details.
						saveContactDiscoveryJobState(
							salesCompanyId,
							null
						);
						setContactDiscoveryButtonBusy(
							salesCompanyId,
							false,
							researchTr(
								'rerun_contact_discovery',
								'Re-run contact discovery'
							)
						);
						showContactDiscoveryStatus(
							salesCompanyId,
							''
						);
						return null;
					}
					// 401/403 keep the saved job so polling
					// can resume after signing in again.
					showContactDiscoveryStatus(
						salesCompanyId,
						response.status === 401
							? researchTr(
								'contact_discovery_session_expired',
								'Your session has expired. Sign in again to resume checking contact discovery.'
							)
							: data?.message || researchTr(
								'contact_discovery_failed',
								'Contact discovery could not be completed.'
							),
						null,
						true
					);
					setContactDiscoveryButtonBusy(
						salesCompanyId,
						false,
						researchTr(
							'retry_contact_discovery',
							'Retry contact discovery'
						)
					);
					return null;
				}

				const { job, empty } =
					contactDiscoveryJobFromData(data);
				if (!job || empty || !job.status) {
					// Explicit empty-job answer (or a
					// success payload with no job to
					// poll): stop cleanly instead of
					// polling a nonexistent job forever.
					saveContactDiscoveryJobState(
						salesCompanyId,
						null
					);
					showContactDiscoveryStatus(
						salesCompanyId,
						''
					);
					setContactDiscoveryButtonBusy(
						salesCompanyId,
						false,
						researchTr(
							'rerun_contact_discovery',
							'Re-run contact discovery'
						)
					);
					return null;
				}
				const saved =
					readContactDiscoveryJobState(salesCompanyId);
				if (saved?.userId && job.user_id
					&& Number(saved.userId)
						!== Number(job.user_id)) {
					saveContactDiscoveryJobState(
						salesCompanyId,
						null
					);
					return null;
				}
				if (job.user_id) {
					saveContactDiscoveryJobState(salesCompanyId, {
						...(saved || {}),
						companyId: salesCompanyId,
						jobId,
						userId: Number(job.user_id)
					});
				}

				if (job.status === 'COMPLETED') {
					// Includes the no-contacts outcome; the
					// refreshed card shows the persisted
					// contacts / empty state.
					saveContactDiscoveryJobState(
						salesCompanyId,
						null
					);
					salesContactsCache.delete(salesCompanyId);
					await refreshCompanyDetails(salesCompanyId);
					// The refreshed card is rendered from
					// company data without this job, so
					// surface its diagnostics here instead
					// of dropping them on completion.
					if (job.diagnostics
						&& researchDiagnosticsHtml(
							job.diagnostics,
							'contact_discovery_diagnostics',
							'Contact discovery diagnostics'
						)) {
						showContactDiscoveryStatus(
							salesCompanyId,
							researchTr(
								'contact_discovery_completed',
								'Contact discovery completed.'
							),
							job.diagnostics,
							false,
							null,
							'completed'
						);
						setContactDiscoveryButtonBusy(
							salesCompanyId,
							false,
							researchTr(
								'rerun_contact_discovery',
								'Re-run contact discovery'
							)
						);
					}
					return job;
				}
				if (job.status === 'FAILED') {
					saveContactDiscoveryJobState(salesCompanyId, {
						...(readContactDiscoveryJobState(
							salesCompanyId
						) || {}),
						companyId: salesCompanyId,
						jobId,
						failed: true
					});
					showContactDiscoveryStatus(
						salesCompanyId,
						job.error || researchTr(
							'contact_discovery_failed',
							'Contact discovery could not be completed. Please retry.'
						),
						job.diagnostics,
						true
					);
					setContactDiscoveryButtonBusy(
						salesCompanyId,
						false,
						researchTr(
							'retry_contact_discovery',
							'Retry contact discovery'
						)
					);
					return job;
				}

				const queued = job.status === 'PENDING';
				const retrying = queued
					&& Number(job.attempts) > 0;
				showContactDiscoveryStatus(
					salesCompanyId,
					retrying
						? researchTr(
							'contact_discovery_retrying',
							'Contact discovery will be retried automatically...'
						)
						: queued
							? researchTr(
								'contact_discovery_queued',
								'Contact discovery queued...'
							)
							: researchTr(
								'searching_contacts',
								'Searching for contacts...'
							),
					job.diagnostics,
					false,
					retrying
						? 'retrying'
						: queued
							? 'queued'
							: 'processing'
				);
				setContactDiscoveryButtonBusy(
					salesCompanyId,
					true
				);
				await discoveryDelay(
					window.__AI_SALES_POLL_MS || 3000
				);
			}
		})();
		contactDiscoveryPolling.set(salesCompanyId, polling);
		try {
			return await polling;
		} finally {
			contactDiscoveryPolling.delete(salesCompanyId);
		}
	}

	async function submitContactDiscovery(
		salesCompanyId,
		options = {}
	) {
		if (contactDiscoveryInFlight.has(salesCompanyId)) {
			return;
		}
		contactDiscoveryInFlight.add(salesCompanyId);
		try {
			// Bind first, enqueue second (see research).
			const auth = options.currentUserId
				? {
					userId: Number(options.currentUserId),
					status: 200
				}
				: await currentContactDiscoveryUser();
			if (!auth.userId) {
				showContactDiscoveryAuthFailure(
					salesCompanyId,
					auth.status
				);
				return;
			}

			const saved =
				readContactDiscoveryJobState(salesCompanyId);
			const sameAccount = Boolean(saved)
				&& Number(saved.userId) === auth.userId;

			if (sameAccount && saved.jobId && !saved.failed) {
				await pollContactDiscoveryJob(
					salesCompanyId,
					Number(saved.jobId)
				);
				return;
			}
			if (options.recovery && !sameAccount) {
				if (saved) {
					saveContactDiscoveryJobState(
						salesCompanyId,
						null
					);
				}
				return;
			}

			// A same-account state without a job id means
			// the 202 was lost: resubmitting reuses the
			// exact idempotency key.  Another account's
			// state, a failed job and unbound legacy state
			// start a fresh request for this user.
			const state = sameAccount && !saved.jobId
				&& !saved.failed && saved.requestKey
				? {
					...saved,
					companyId: salesCompanyId,
					userId: auth.userId
				}
				: {
					companyId: salesCompanyId,
					requestKey: newContactDiscoveryRequestKey(),
					jobId: null,
					userId: auth.userId
				};
			saveContactDiscoveryJobState(salesCompanyId, state);
			setContactDiscoveryButtonBusy(salesCompanyId, true);
			showContactDiscoveryStatus(
				salesCompanyId,
				researchTr(
					'contact_discovery_queued',
					'Contact discovery queued...'
				),
				null,
				false,
				'queued'
			);

			let result;
			try {
				result = await fetchDiscoveryJson(
					'api/find_sales_contacts.php',
					{
						method: 'POST',
						headers: {
							'Accept': 'application/json',
							'Content-Type': 'application/json'
						},
						body: JSON.stringify({
							sales_company_id: salesCompanyId,
							idempotency_key: state.requestKey,
							// Compared server-side with the
							// session user (never trusted as
							// identity).
							expected_user_id: auth.userId
						})
					},
					window.__AI_SALES_FETCH_TIMEOUT_MS || 15000
				);
			} catch (networkError) {
				showContactDiscoveryStatus(
					salesCompanyId,
					researchTr(
						'contact_discovery_queue_failed',
						'Connection failed while queueing contact discovery. Submit again to safely resume the same request.'
					),
					null,
					true
				);
				setContactDiscoveryButtonBusy(
					salesCompanyId,
					false,
					researchTr(
						'retry_contact_discovery',
						'Retry contact discovery'
					)
				);
				return;
			}

			const { response, data } = result;
			if (!response.ok || !data?.success
				|| !data.data?.job_id) {
				if (response.status === 400
					|| response.status === 409) {
					saveContactDiscoveryJobState(
						salesCompanyId,
						null
					);
				}
				// 401/403 keep the bound state so the
				// owning account can recover the same
				// request after signing in again.
				showContactDiscoveryStatus(
					salesCompanyId,
					response.status === 401
						|| response.status === 403
						? researchTr(
							'contact_discovery_session_expired',
							'Your session has expired. Sign in again to resume checking contact discovery.'
						)
						: data?.success === false
							&& response.status < 500
							? data.message || researchTr(
								'contact_discovery_queue_failed',
								'Could not queue contact discovery.'
							)
							: researchTr(
								'contact_discovery_queue_failed',
								'Could not queue contact discovery. Submit again to safely resume the same request.'
							),
					null,
					true
				);
				setContactDiscoveryButtonBusy(
					salesCompanyId,
					false,
					researchTr(
						'retry_contact_discovery',
						'Retry contact discovery'
					)
				);
				return;
			}

			if (data.data.user_id
				&& Number(data.data.user_id) !== auth.userId) {
				showContactDiscoveryAuthFailure(
					salesCompanyId,
					403
				);
				return;
			}

			saveContactDiscoveryJobState(salesCompanyId, {
				...state,
				jobId: Number(data.data.job_id),
				userId: auth.userId,
				failed: false
			});
			await pollContactDiscoveryJob(
				salesCompanyId,
				Number(data.data.job_id)
			);
		} finally {
			contactDiscoveryInFlight.delete(salesCompanyId);
		}
	}

	// Refresh recovery: resume polling a saved job,
	// resubmit a lost 202, or discover this user's latest
	// job for the company.  Saved state is only ever
	// acted on for the account it is bound to.
	async function recoverContactDiscovery(company) {
		const salesCompanyId = Number(
			company?.sales_company_id
		);
		if (salesCompanyId <= 0
			|| contactDiscoveryPolling.has(salesCompanyId)
			|| contactDiscoveryInFlight.has(salesCompanyId)) {
			return;
		}
		let saved =
			readContactDiscoveryJobState(salesCompanyId);
		try {
			if (saved) {
				const auth =
					await currentContactDiscoveryUser();
				if (!auth.userId) {
					if (auth.status === 401
						|| auth.status === 403) {
						showContactDiscoveryAuthFailure(
							salesCompanyId,
							auth.status
						);
					}
					return;
				}
				if (Number(saved.userId) !== auth.userId) {
					saveContactDiscoveryJobState(
						salesCompanyId,
						null
					);
					showContactDiscoveryStatus(
						salesCompanyId,
						''
					);
					saved = null;
				} else if (saved.jobId && !saved.failed) {
					setContactDiscoveryButtonBusy(
						salesCompanyId,
						true
					);
					showContactDiscoveryStatus(
						salesCompanyId,
						researchTr(
							'searching_contacts',
							'Searching for contacts...'
						),
						null,
						false,
						'processing'
					);
					await pollContactDiscoveryJob(
						salesCompanyId,
						Number(saved.jobId)
					);
					return;
				} else if (saved.requestKey && !saved.jobId
					&& !saved.failed) {
					await submitContactDiscovery(
						salesCompanyId,
						{
							recovery: true,
							currentUserId: auth.userId
						}
					);
					return;
				}
				// Same-account failed state falls through
				// to the lookup so the failure refreshes.
			}

			const { response, data } =
				await fetchDiscoveryJson(
					'api/get_sales_contact_discovery_status.php'
						+ `?sales_company_id=${encodeURIComponent(salesCompanyId)}`,
					{
						headers: {
							'Accept': 'application/json'
						}
					},
					window.__AI_SALES_FETCH_TIMEOUT_MS || 10000
				);
			if (!response.ok || !data?.success) {
				if (saved?.failed && response.status === 404) {
					saveContactDiscoveryJobState(
						salesCompanyId,
						null
					);
				}
				return;
			}
			const { job, empty } =
				contactDiscoveryJobFromData(data);
			if (empty || !job?.job_id) {
				// No job for this company: a normal
				// answer, not an error.  Drop any stale
				// saved state and unstick a progress
				// panel / disabled button left by a
				// legacy SEARCHING status; do not poll
				// and do not create a job.  A completed
				// panel with diagnostics is kept.
				if (saved) {
					saveContactDiscoveryJobState(
						salesCompanyId,
						null
					);
				}
				const { panel } =
					contactDiscoveryElements(salesCompanyId);
				if (panel?.innerHTML?.includes(
					'data-contact-progress'
				)) {
					showContactDiscoveryStatus(
						salesCompanyId,
						''
					);
				}
				setContactDiscoveryButtonBusy(
					salesCompanyId,
					false
				);
				return;
			}
			if (job.status === 'COMPLETED') {
				// Latest job already finished: clear any
				// stale saved state and keep its
				// diagnostics visible on the card
				// instead of dropping them after a
				// refresh.  No polling, no new job.
				if (saved) {
					saveContactDiscoveryJobState(
						salesCompanyId,
						null
					);
				}
				if (job.diagnostics
					&& researchDiagnosticsHtml(
						job.diagnostics,
						'contact_discovery_diagnostics',
						'Contact discovery diagnostics'
					)) {
					showContactDiscoveryStatus(
						salesCompanyId,
						researchTr(
							'contact_discovery_completed',
							'Contact discovery completed.'
						),
						job.diagnostics,
						false,
						null,
						'completed'
					);
					setContactDiscoveryButtonBusy(
						salesCompanyId,
						false,
						researchTr(
							'rerun_contact_discovery',
							'Re-run contact discovery'
						)
					);
				}
				return;
			}
			if (job.status === 'PENDING'
				|| job.status === 'PROCESSING') {
				saveContactDiscoveryJobState(salesCompanyId, {
					companyId: salesCompanyId,
					requestKey: null,
					jobId: Number(job.job_id),
					userId: job.user_id
						? Number(job.user_id)
						: saved?.userId || null
				});
				await pollContactDiscoveryJob(
					salesCompanyId,
					Number(job.job_id)
				);
				return;
			}
			if (job.status === 'FAILED') {
				const failedAt = String(
					job.completed_at || job.updated_at || ''
				);
				const companyUpdatedAt = String(
					company.updated_at || ''
				);
				if (failedAt && companyUpdatedAt
					&& failedAt < companyUpdatedAt
					&& !saved?.failed) {
					return;
				}
				saveContactDiscoveryJobState(salesCompanyId, {
					companyId: salesCompanyId,
					requestKey: null,
					jobId: Number(job.job_id),
					userId: job.user_id
						? Number(job.user_id)
						: saved?.userId || null,
					failed: true
				});
				showContactDiscoveryStatus(
					salesCompanyId,
					job.error || researchTr(
						'contact_discovery_failed',
						'Contact discovery could not be completed. Please retry.'
					),
					job.diagnostics,
					true
				);
				setContactDiscoveryButtonBusy(
					salesCompanyId,
					false,
					researchTr(
						'retry_contact_discovery',
						'Retry contact discovery'
					)
				);
			}
		} catch (error) {
			// Recovery is best-effort; the card itself is
			// already rendered from company data.
			console.error(
				'Error recovering contact discovery job:',
				error
			);
		}
	}

	function bindContactDiscoveryButton(container, company) {
		const button = container.querySelector(
			'[data-find-contacts-company-id]'
		);
		button?.addEventListener('click', async () => {
			const salesCompanyId = Number(
				button.dataset.findContactsCompanyId
			);
			if (salesCompanyId <= 0 || button.disabled) {
				return;
			}
			await submitContactDiscovery(salesCompanyId);
		});
	}

	async function loadSalesContacts(company) {
		const contactsContainer = document.getElementById(
			'ai-sales-contacts'
		);
		if (!contactsContainer) {
			return;
		}
		const salesCompanyId = Number(
			company.sales_company_id
		);
		contactsContainer.innerHTML = `
			<div class="ai-sales-card-title ai-sales-contacts-header">
				<h3 class="ai-sales-contacts-title">${escapeHtml(researchTr('contacts', 'Contacts'))}</h3>
			</div>
			<p class="ai-sales-contact-search-message">${escapeHtml(researchTr('loading_contacts', 'Loading contacts...'))}</p>`;
		try {
			const contacts = await getSalesContacts(
				salesCompanyId
			);
			contactsContainer.innerHTML =
				renderContactsSection(company, contacts);
			bindContactDiscoveryButton(
				contactsContainer,
				company
			);
			// Resume an async contact discovery job after
			// refresh / reopening; best-effort, user-scoped.
			recoverContactDiscovery(company);
		} catch (error) {
			console.error(
				'Error loading sales contacts:',
				error
			);
			contactsContainer.innerHTML = `
				<div class="ai-sales-card-title ai-sales-contacts-header">
					<h3 class="ai-sales-contacts-title">${escapeHtml(researchTr('contacts', 'Contacts'))}</h3>
				</div>
				<div class="ai-sales-research-alert ai-sales-research-alert--error ai-sales-contact-alert" role="alert">
					${researchIcon('warning')}
					<p>${escapeHtml(researchTr('error_loading_contacts', 'Error loading contacts.'))}</p>
				</div>`;
		}
	}



	async function fetchAndRenderCompanies() {
		try {
			const searchTerm =
				searchCompanyField?.value.trim() || '';

			const params = new URLSearchParams();

			if (searchTerm) {
				params.append(
					'search',
					searchTerm
				);
			}

			const response = await fetch(
				`api/get_sales_companies.php?${params.toString()}`,
				{
					method: 'GET',
					headers: {
						'Accept': 'application/json'
					}
				}
			);

			const data = await response.json();

			rememberResearchTranslations(
				data
			);
			applyAiSalesStaticLabels();
			loadInboundReview();

			companyContainer.innerHTML = '';

			if (
				data.success &&
				Array.isArray(data.data) &&
				data.data.length > 0
			) {
				data.data.forEach(company => {

					const row = document.createElement('tr');
					row.className = 'users-row ai-sales-company-row';

					row.dataset.companyId = String(company.sales_company_id);

					row.innerHTML = `
						<td valign="middle" style="width: calc(55% - 10px); padding-left: 10px;">
							<strong>
								${escapeHtml(company.company_name)}
							</strong>

							<p class="mini-title">
								${escapeHtml(company.industry || researchTr('unknown_industry', 'Unknown industry'))}
							</p>
						</td>

						<td style="width: 20%;">
							${escapeHtml(company.country || '-')}
						</td>

						<td align="center" style="width: calc(20% - 10px); padding-right: 10px;">
							${escapeHtml(company.market ? aiSalesEnumLabel('market_', company.market) : '-')}
						</td>
					`;
					
					row.addEventListener('click', async () => {
						document.querySelectorAll('.ai-sales-company-row')
							.forEach(item => {
								item.classList.remove('selected-user');
							});

						row.classList.add('selected-user');

						renderCompanyDetails(company);

						try {
							const formData = new FormData();

							formData.append(
								'sales_company_id',
								company.sales_company_id
							);

							const response = await fetch(
								'api/mark_ai_sales_company_read.php',
								{
									method: 'POST',
									body: formData
								}
							);

							const result = await response.json();

							if (!response.ok || !result.success) {
								throw new Error(
									result.message || researchTr('could_not_mark_read', 'Could not mark company as read.')
								);
							}

							window.dispatchEvent(
								new Event('ai-sales:read')
							);

						} catch (error) {
							console.error(
								'[AI Sales] Company read update failed:',
								error
							);
						}
					});

					companyContainer.appendChild(row);
				});
				// Selection recovery after browser refresh:
				// restore the previously selected prospect
				// once, only on the unfiltered initial list.
				if (!selectedCompanyId && !searchTerm) {
					let stored = null;
					try {
						stored = Number(sessionStorage.getItem(
							'aiSalesSelectedCompanyId'
						));
					} catch (e) { stored = null; }
					const restored = stored
						? data.data.find(item =>
							Number(item.sales_company_id) === stored)
						: null;
					if (restored) {
						companyContainer.querySelector(
							`.ai-sales-company-row[data-company-id="${stored}"]`
						)?.classList.add('selected-user');
						renderCompanyDetails(restored);
					}
				}

			} else {
				companyContainer.innerHTML = `
					<p style="
						text-align: center;
						padding: 20px;
					">
						${escapeHtml(researchTr('no_sales_companies', 'No sales companies found.'))}
					</p>
				`;
			}

		} catch (error) {
			console.error(
				'Error loading AI Sales companies:',
				error
			);

			companyContainer.innerHTML = `
				<p style="
					text-align:center;
					color:red;
					padding:20px;
				">
					${escapeHtml(researchTr('error_loading_companies', 'Error loading sales companies.'))}
				</p>
			`;
		}

		await window.refreshAiSalesUnread?.();
	}

	openProspectSearchBtn?.addEventListener(
		'click',
		renderProspectSearch
	);

	searchCompanyField?.addEventListener(
		'keyup',
		fetchAndRenderCompanies
	);

	await fetchAndRenderCompanies();
};
// PR E draft operations

// E.7: ASC-styled modal (existing delete-modal classes),
// replacing native confirm/prompt/alert in this module.
function aiSalesModal({title, message, confirmLabel, cancelLabel, withEvidence}) {
	return new Promise(resolve => {
		const tr = window.__aiSalesTranslations || {};
		const overlay = document.createElement('div');
		overlay.className = 'delete-modal-overlay';
		overlay.innerHTML = `<div class="delete-modal-box" role="dialog" aria-modal="true">
			<h3></h3><p></p>
			${withEvidence ? `<div class="ai-sales-evidence-field" style="width:100%;max-width:100%;margin:0 auto;box-sizing:border-box"><textarea class="form-input-style ai-sales-evidence-input" rows="4" style="width:100%;box-sizing:border-box;text-align:left;margin:0"></textarea><div class="bubble bubble-warning ai-sales-evidence-error" style="display:none;width:100%;box-sizing:border-box;text-align:left;margin:6px 0 0"></div></div>` : ''}
			<div class="delete-modal-actions" style="display:flex;gap:8px;justify-content:flex-end;margin-top:12px">
				<button type="button" class="neutral-btn ai-sales-modal-cancel"></button>
				<button type="button" class="button-style-agree ai-sales-modal-confirm"></button>
			</div></div>`;
		overlay.querySelector('h3').textContent = title || tr.confirm_title || '';
		overlay.querySelector('p').textContent = message || '';
		overlay.querySelector('.ai-sales-modal-cancel').textContent = cancelLabel || tr.cancel || 'Cancel';
		overlay.querySelector('.ai-sales-modal-confirm').textContent = confirmLabel || tr.confirm || 'Confirm';
		document.body.appendChild(overlay);
		const done = v => { overlay.remove(); resolve(v); };
		overlay.querySelector('.ai-sales-modal-cancel').addEventListener('click', () => done(null));
		overlay.querySelector('.ai-sales-modal-confirm').addEventListener('click', () => {
			if (withEvidence) {
				const val = overlay.querySelector('.ai-sales-evidence-input').value;
				if (!val.trim()) {
					const err = overlay.querySelector('.ai-sales-evidence-error');
					err.textContent = tr.evidence_required || 'Evidence required';
					err.style.display = 'block';
					return;
				}
				done(val.trim());
			} else done(true);
		});
		overlay.querySelector('textarea, .ai-sales-modal-confirm')?.focus();
	});
}
async function aiSalesConfirm(message) {
	const tr = window.__aiSalesTranslations || {};
	return !!(await aiSalesModal({title: tr.confirm_title, message}));
}
function aiSalesAlert(message) {
	const tr = window.__aiSalesTranslations || {};
	return aiSalesModal({title: tr.confirm_title, message, confirmLabel: 'OK', cancelLabel: tr.cancel});
}
function aiSalesDisableCard(button, disabled) {
	const card = button.closest('.ai-sales-message') || button.closest('.ai-sales-failed-job') || button.closest('.ai-sales-uncertain');
	card?.querySelectorAll('button').forEach(b => { if(disabled){b.dataset.wasDisabled=b.disabled?'1':'0';b.disabled=true;} else b.disabled=b.dataset.wasDisabled==='1'; });
	if (disabled) button.dataset.originalText = button.textContent;
}

// PR E: discard with confirmation, wired to endpoint.
document.addEventListener('click', async (event) => {
	const button = event.target.closest(
		'.discard-sales-message-btn'
	);
	if (!button || button.disabled) return; const _discardConvId = window.__aiSalesConvIdOf(button); aiSalesDisableCard(button,true);
	try {
	if (!(await aiSalesConfirm((window.__aiSalesTranslations||{}).discard_confirm || 'Discard?'))) return;
	const body = new FormData();
	body.append('action', 'discard');
	body.append(
		'sales_message_id',
		button.dataset.messageId
	);
	body.append(
		'expected_updated_at',
		button.dataset.updatedAt || ''
	);
	const response = await fetch(
		'api/manage_sales_draft.php',
		{ method: 'POST', body }
	);
	const data = await response.json();
	if (!data.success) {
		await aiSalesAlert(data.message || (window.__aiSalesTranslations||{}).action_failed || '');
		return;
	}
	window.__aiSalesRefresh(_discardConvId);
	} catch(e) { await aiSalesAlert((window.__aiSalesTranslations||{}).connection_error || ''); } finally { aiSalesDisableCard(button,false); }
});

// PR E complete UI: edit, regenerate, FAILED jobs,
// SEND_UNCERTAIN resolution, status indicators.
// Editing content is protected: realtime refreshes do
// not overwrite a focused editor.
let aiSalesEditingMessageId = null;
document.addEventListener('focusin', (e) => {
	if (e.target.matches('.ai-sales-draft-editor')) {
		aiSalesEditingMessageId =
			e.target.dataset.messageId;
	}
});

async function aiSalesManageDraft(fields) {
	const body = new FormData();
	Object.entries(fields).forEach(([k, v]) =>
		body.append(k, v));
	let r;
	try {
		r = await fetch('api/manage_sales_draft.php', {
			method: 'POST',
			headers: { 'Accept': 'application/json' },
			body
		});
	} catch (e) {
		await aiSalesAlert((window.__aiSalesTranslations||{}).connection_error || '');
		return { success: false };
	}
	let data;
	try { data = await r.json(); } catch (e) {
		await aiSalesAlert((window.__aiSalesTranslations||{}).invalid_response || '');
		return { success: false };
	}
	if (!r.ok || !data.success) {
		await aiSalesAlert(data.message || (window.__aiSalesTranslations||{}).action_failed || '');
		return { success: false };
	}
	return data;
}

document.addEventListener('click', async (e) => {
	const editBtn = e.target.closest(
		'.edit-sales-message-btn');
	if (editBtn) {
		const container = editBtn.closest(
			'.ai-sales-message');
		if (!container || container.querySelector(
			'.ai-sales-draft-editor')) return;
		const tr = window.__aiSalesTranslations || {};
		const textEl = container.querySelector('.ai-sales-message-text');
		const editor = document.createElement('div');
		editor.className = 'ai-sales-draft-editor-wrap';
		const subjectEl = container.querySelector('.ai-sales-message-subject');
		editor.innerHTML =
			'<input type="text" class="form-input-style ai-sales-draft-subject-editor" style="width:100%;box-sizing:border-box;margin-bottom:8px" value="">' +
			'<textarea class="form-input-style ai-sales-draft-editor" rows="8" style="width:100%;box-sizing:border-box" ' +
			'data-message-id="' + editBtn.dataset.messageId + '"></textarea>' +
			'<div style="display:flex;gap:8px;margin-top:8px">' +
			'<button type="button" class="button-style-agree save-draft-edit-btn">' + (tr.save||'Save') + '</button>' +
			'<button type="button" class="neutral-btn cancel-draft-edit-btn">' + (tr.cancel||'Cancel') + '</button></div>';
		if (textEl) { textEl.style.display = 'none'; textEl.after(editor); } else container.appendChild(editor);
		const _tb=container.querySelector('.ai-sales-draft-toolbar'); if(_tb)_tb.style.display='none'; container.querySelectorAll('.ai-sales-draft-toolbar button').forEach(b => { b.dataset.wasDisabled=b.disabled?'1':'0'; b.disabled=true; });
		aiSalesEditingMessageId =
			editBtn.dataset.messageId;
		const ta=editor.querySelector('textarea'); ta.value = textEl ? textEl.textContent : '';
		const subj=editor.querySelector('.ai-sales-draft-subject-editor'); if (subj) subj.value = subjectEl ? subjectEl.textContent.trim() : '';
		ta.focus();
		return;
	}
	const saveBtn = e.target.closest(
		'.save-draft-edit-btn');
	if (saveBtn) {
		const editor = saveBtn.closest('.ai-sales-draft-editor-wrap'); if(!editor||saveBtn.disabled) return; const _convEl = editor.closest('[id^="ai-sales-messages-"]'); const _convId = _convEl ? Number(_convEl.id.replace('ai-sales-messages-','')) : 0; editor.querySelectorAll('button').forEach(b=>b.disabled=true);
		const textarea = editor.querySelector(
			'.ai-sales-draft-editor');
		const editButton = document.querySelector(
			'.edit-sales-message-btn[data-message-id="' +
			textarea.dataset.messageId + '"]');
		const data = await aiSalesManageDraft({
			action: 'edit',
			sales_message_id: textarea.dataset.messageId,
			message: textarea.value,
			subject: editor.querySelector('.ai-sales-draft-subject-editor')?.value || '',
			expected_updated_at:
				editButton?.dataset.updatedAt || ''
		});
		if (data.success) {
			aiSalesEditingMessageId = null;
			editor.remove();
			if(_convId) window.__aiSalesPendingRefresh?.delete(_convId);
			window.__aiSalesRefresh(_convId);
		} else {
			editor.querySelectorAll('button').forEach(b=>b.disabled=false);
		}
		return;
	}
	const cancelBtn = e.target.closest(
		'.cancel-draft-edit-btn');
	if (cancelBtn) {
		aiSalesEditingMessageId = null;
		const container = cancelBtn.closest(
			'[id^="ai-sales-messages-"]');
		const conversationId = container
			? Number(container.id.replace(
				'ai-sales-messages-', ''))
			: 0;
		const wrap = cancelBtn.closest('.ai-sales-draft-editor-wrap');
		const card = cancelBtn.closest('.ai-sales-message');
		card?.querySelector('.ai-sales-message-text')?.style.removeProperty('display');
		const _tb2=card?.querySelector('.ai-sales-draft-toolbar'); if(_tb2)_tb2.style.removeProperty('display'); card?.querySelectorAll('.ai-sales-draft-toolbar button').forEach(b => b.disabled = b.dataset.wasDisabled==='1');
		wrap?.remove();
		// Apply any operational refresh that was
		// postponed while this draft was edited.
		if (
			conversationId &&
			window.__aiSalesPendingRefresh?.has(
				conversationId
			)
		) {
			window.__aiSalesPendingRefresh.delete(
				conversationId
			);
			const ctx =
				window.__aiSalesContexts?.[conversationId];
			if (ctx) window.__aiSalesRefresh(conversationId);
		}
		return;
	}
	const regenBtn = e.target.closest(
		'.regenerate-sales-message-btn');
	if (regenBtn) {
		const _regenConvId = Number(window.__aiSalesConvIdOf(regenBtn));
		window.__aiSalesActiveRegen = window.__aiSalesActiveRegen || new Set();
		// One regeneration per conversation, including while
		// its confirmation modal is open.
		if (regenBtn.disabled || window.__aiSalesActiveRegen.has(_regenConvId)) return;
		window.__aiSalesActiveRegen.add(_regenConvId);
		aiSalesDisableCard(regenBtn, true);
		const _consumePendingRefresh = () => {
			if (window.__aiSalesPendingRefresh?.has(_regenConvId)) {
				window.__aiSalesPendingRefresh.delete(_regenConvId);
				window.__aiSalesRefresh(_regenConvId);
			}
		};
		if (!(await aiSalesConfirm((window.__aiSalesTranslations||{}).regenerate_confirm || 'Regenerate?'))) {
			window.__aiSalesActiveRegen.delete(_regenConvId);
			aiSalesDisableCard(regenBtn, false);
			_consumePendingRefresh();
			return;
		}
		const _card = regenBtn.closest('.ai-sales-message');
		const _text = _card?.querySelector('.ai-sales-message-text');
		const _isOutreach = regenBtn.dataset.outreachKind === 'INITIAL';
		const _gen = document.createElement('div');
		_gen.className = 'ai-sales-outreach-regen-status';
		_gen.setAttribute?.('role', 'status');
		if (_isOutreach) {
			// Async regeneration preserves the current
			// (possibly manually edited) draft until the
			// fenced job succeeds.
			_gen.textContent = (window.__aiSalesTranslations||{}).outreach_regen_queued || 'Regeneration queued; current draft is preserved.';
			_text?.after(_gen);
		} else {
			_gen.innerHTML = window.__aiSalesGeneratingHtml(window.__aiSalesTranslations || {});
			if (_text) { _text.style.display = 'none'; _text.after(_gen); }
		}
		let _r;
		try {
			const _fields = {
				action: _isOutreach ? 'regenerate_outreach' : 'regenerate',
				sales_message_id: regenBtn.dataset.messageId,
				expected_updated_at: regenBtn.dataset.updatedAt || ''
			};
			if (!_isOutreach) {
				// The confirmation above explicitly covers
				// replacing operator-authored content.
				_fields.overwrite_operator_content = '1';
			}
			if (_isOutreach) {
				// Regeneration is internal draft preparation:
				// no communication confirmation is sent or
				// carried over from the approval checkbox.
				_fields.request_key = 'regen-' + regenBtn.dataset.messageId + '-' + (window.crypto?.randomUUID ? crypto.randomUUID() : Date.now());
			}
			_r = await aiSalesManageDraft(_fields);
			if (_isOutreach && _r?.success && _r.data?.job?.sales_outreach_job_id) {
				await window.__aiSalesPollOutreachJob?.(
					_r.data.job.sales_outreach_job_id, _gen
				);
			}
		} finally {
			_gen.remove();
			if (!_isOutreach && _text) _text.style.removeProperty('display');
			window.__aiSalesActiveRegen.delete(_regenConvId);
		}
		if (_r && _r.success) {
			// The rendered card now carries a stale version:
			// keep its actions disabled until the refresh
			// replaces it. If that refresh fails, stale
			// buttons must not become actionable again.
			window.__aiSalesPendingRefresh?.delete(_regenConvId);
			window.__aiSalesRefresh(_regenConvId);
		} else {
			aiSalesDisableCard(regenBtn, false);
			_consumePendingRefresh();
		}
		return;
	}
	const manualBtn = e.target.closest(
		'.write-manual-reply-btn, .use-template-reply-btn');
	if (manualBtn) {
		const card = manualBtn.closest('.ai-sales-message');
		const composer = card?.querySelector(
			'.ai-sales-reply-composer');
		if (!composer) return;
		const isTemplate = manualBtn.classList.contains(
			'use-template-reply-btn');
		composer.dataset.mode = isTemplate
			? 'template' : 'manual';
		composer.hidden = false;
		const templateWrap = composer.querySelector(
			'.ai-sales-reply-template-wrap');
		const manualFields = composer.querySelector(
			'.ai-sales-reply-manual-fields');
		if (templateWrap) templateWrap.hidden = !isTemplate;
		if (manualFields) manualFields.hidden = isTemplate;
		const fillTemplates = () => {
			const lang = composer.querySelector(
				'.ai-sales-reply-language')?.value || 'es';
			const select = composer.querySelector(
				'.ai-sales-reply-template');
			if (!select) return;
			const templates =
				(window.__aiSalesReplyTemplates || {})[lang]
				|| [];
			select.replaceChildren(...templates.map(t => {
				const option = document.createElement('option');
				option.value = t.key;
				option.textContent = t.subject;
				return option;
			}));
		};
		fillTemplates();
		const langSelect = composer.querySelector(
			'.ai-sales-reply-language');
		if (langSelect && !langSelect.dataset.bound) {
			langSelect.dataset.bound = '1';
			langSelect.addEventListener(
				'change', fillTemplates);
		}
		composer.querySelector(
			isTemplate
				? '.ai-sales-reply-template'
				: '.ai-sales-reply-subject')?.focus();
		return;
	}
	const cancelComposerBtn = e.target.closest(
		'.cancel-reply-composer-btn');
	if (cancelComposerBtn) {
		const composer = cancelComposerBtn.closest(
			'.ai-sales-reply-composer');
		if (composer) composer.hidden = true;
		return;
	}
	const createReplyBtn = e.target.closest(
		'.create-reply-draft-btn');
	if (createReplyBtn) {
		if (createReplyBtn.disabled) return;
		const composer = createReplyBtn.closest(
			'.ai-sales-reply-composer');
		const conversationId = Number(
			createReplyBtn.dataset.conversationId);
		const sourceId = Number(
			createReplyBtn.dataset.sourceId);
		if (!composer || !conversationId || !sourceId) return;
		const mode = composer.dataset.mode || 'manual';
		const fields = {
			action: mode,
			conversation_id: conversationId,
			source_inbound_message_id: sourceId,
			language: composer.querySelector(
				'.ai-sales-reply-language')?.value || 'es'
		};
		if (mode === 'template') {
			fields.template_key = composer.querySelector(
				'.ai-sales-reply-template')?.value || '';
		} else {
			fields.subject = composer.querySelector(
				'.ai-sales-reply-subject')?.value || '';
			fields.message = composer.querySelector(
				'.ai-sales-reply-body')?.value || '';
		}
		composer.querySelectorAll('button, select, input, textarea')
			.forEach(el => { el.disabled = true; });
		try {
			const body = new FormData();
			Object.entries(fields).forEach(([k, v]) =>
				body.append(k, v));
			const response = await fetch(
				'api/create_sales_reply.php',
				{ method: 'POST', body });
			const data = await response.json();
			if (!response.ok || !data.success) {
				await aiSalesAlert(data.message
					|| (window.__aiSalesTranslations || {})
						.action_failed || '');
				composer.querySelectorAll(
					'button, select, input, textarea')
					.forEach(el => { el.disabled = false; });
				return;
			}
			window.__aiSalesRefresh(conversationId);
		} catch (err) {
			await aiSalesAlert(
				(window.__aiSalesTranslations || {})
					.connection_error || '');
			composer.querySelectorAll(
				'button, select, input, textarea')
				.forEach(el => { el.disabled = false; });
		}
		return;
	}
	const retryBtn = e.target.closest(
		'.retry-failed-job-btn');
	if (retryBtn) {
		if (retryBtn.disabled) return; const _retryConvId = window.__aiSalesConvIdOf(retryBtn); aiSalesDisableCard(retryBtn,true);
		if (!(await aiSalesConfirm((window.__aiSalesTranslations||{}).retry_confirm || 'Retry?'))) { aiSalesDisableCard(retryBtn,false); return; }
		try {
			const result = await aiSalesManageDraft({
				action: 'retry_job',
				source_inbound_message_id:
					retryBtn.dataset.sourceId
			});
			if (result && result.success) {
				window.__aiSalesRefresh(_retryConvId);
			}
		} finally { aiSalesDisableCard(retryBtn,false); }
		return;
	}
	const cancelUncertain = e.target.closest('.cancel-uncertain-btn');
	if (cancelUncertain) { return; }
	const resolveBtn = e.target.closest('.resolve-uncertain-btn');
	if (resolveBtn) {
		const tr = window.__aiSalesTranslations || {};
		if (resolveBtn.disabled) return; const _resolveConvId = window.__aiSalesConvIdOf(resolveBtn); const _panel0 = resolveBtn.closest('.ai-sales-uncertain'); _panel0?.querySelectorAll('button').forEach(b=>{b.dataset.wasDisabled=b.disabled?'1':'0';b.disabled=true;});
		const evidence = await aiSalesModal({title: tr.resolve || tr.uncertain, message: (resolveBtn.dataset.wasSent === '1' ? tr.confirm_sent : tr.confirm_not_sent) + ' — ' + (tr.evidence || ''), confirmLabel: tr.confirm, withEvidence: true});
		if (!evidence) { _panel0?.querySelectorAll('button').forEach(b=>b.disabled=b.dataset.wasDisabled==='1'); return; }
		const panel = _panel0;
		try {
			const result = await aiSalesManageDraft({
				action: 'resolve_uncertain',
				sales_message_id: resolveBtn.dataset.messageId,
				was_sent: resolveBtn.dataset.wasSent,
				evidence
			});
			if (result && result.success) {
				window.__aiSalesRefresh(_resolveConvId);
			}
		} finally { panel?.querySelectorAll('button').forEach(b => b.disabled = b.dataset.wasDisabled==='1'); }
	}
});


// Phase 4: initial outreach panel (Sales Opportunity card).
// Recipient selection among company contacts and async
// draft generation with durable-job polling and refresh
// recovery. Generation is internal draft preparation: it
// needs no communication eligibility confirmation, never
// records one, and never approves or sends. The operator
// confirms communication eligibility explicitly at draft
// approval; sending revalidates that confirmation.
function aiSalesOutreachReasonLabel(code, tr) {
	return (tr || {})['outreach_reason_' + code] || code;
}
function aiSalesOutreachReasonList(codes, tr) {
	return (codes || []).map(
		code => aiSalesOutreachReasonLabel(code, tr)
	).join(', ');
}
// Failed-attempt diagnostics are separate from the
// preserved draft's generation metadata: stage, failure
// category, correlation id, validation codes, whether
// fallback was attempted and whether usable
// personalization evidence existed.
function aiSalesOutreachFailureText(job, tr) {
	const base = (tr.outreach_failed || 'Failed.') + ' '
		+ (job?.last_error || '');
	const d = job?.failure_diagnostics;
	if (!d) return base;
	const parts = [];
	if (d.stage) parts.push(d.stage);
	if (d.failure_category) parts.push(d.failure_category);
	if (d.validation_codes?.length) {
		parts.push(d.validation_codes.join(','));
	}
	if (d.correlation_id) parts.push(d.correlation_id);
	return parts.length
		? base + ' [' + parts.join(' · ') + ']' : base;
}
// Separated review states: generation eligibility,
// recipient blocked reasons, material staleness,
// communication confirmation and approval status are
// independent chips, never one conflated stale label.
// Sanitized generation diagnostics: method, actual
// model, fallback failure category/correlation and
// personalization class. Grounded-but-generic content
// is labeled as such, never as personalized.
function aiSalesOutreachDiagnosticsHtml(review, tr, esc) {
	const gen = review?.generation;
	if (!gen) return '';
	const method = gen.method === 'template_fallback'
		? (tr.outreach_method_fallback || 'Deterministic fallback')
		: (tr.outreach_method_ai || 'AI-generated');
	const personalization = gen.personalization
		? (tr['outreach_' + gen.personalization]
			|| gen.personalization) : '';
	const parts = [
		`<div><strong>${esc(tr.outreach_generation_method || 'Generation')}:</strong> ${esc(method)}`
		+ (gen.model ? ` · <strong>${esc(tr.outreach_model || 'Model')}:</strong> ${esc(gen.model)}` : '')
		+ '</div>'
	];
	if (gen.failure_category) {
		parts.push(`<div><strong>${esc(tr.outreach_failure_category || 'Failure category')}:</strong> ${esc(gen.failure_category)}`
			+ (gen.correlation_id ? ` · <strong>${esc(tr.outreach_correlation_id || 'Correlation ID')}:</strong> ${esc(gen.correlation_id)}` : '')
			+ '</div>');
	}
	if (personalization) {
		parts.push(`<div><strong>${esc(tr.outreach_personalization || 'Personalization')}:</strong> ${esc(personalization)}</div>`);
	}
	if (gen.evidence_refs_used?.length) {
		parts.push(`<div><strong>${esc(tr.outreach_evidence_used || 'Evidence used')}:</strong> ${esc(gen.evidence_refs_used.join(', '))}</div>`);
	}
	return parts.join('');
}
function aiSalesOutreachReviewStatesHtml(
	review, status, tr, esc
) {
	if (!review) return '';
	const chips = [];
	chips.push(review.generation_eligible
		? `<span class="ai-sales-outreach-state ai-sales-outreach-state--ok">${esc(tr.outreach_generation_eligible || 'Eligible to generate a draft')}</span>`
		: `<span class="ai-sales-outreach-state ai-sales-outreach-state--blocked">${esc(tr.outreach_generation_blocked || 'Not eligible to generate a draft')}${(review.generation_reasons?.length || review.blocked_reasons?.length) ? ': ' + esc(aiSalesOutreachReasonList(review.generation_reasons?.length ? review.generation_reasons : review.blocked_reasons, tr)) : ''}</span>`);
	if (review.confirmation_required) {
		chips.push(`<span class="ai-sales-outreach-state ai-sales-outreach-state--warning">${esc(tr.outreach_confirmation_required || 'Communication confirmation required')}</span>`);
	} else if (review.confirmation_valid) {
		chips.push(`<span class="ai-sales-outreach-state ai-sales-outreach-state--ok">${esc(tr.outreach_confirmation_confirmed || 'Communication confirmed for this recipient')}</span>`);
	}
	if (review.pending_approval) {
		chips.push(`<span class="ai-sales-outreach-state">${esc(tr.outreach_pending_approval || 'Pending approval')}</span>`);
	}
	if (review.approved) {
		chips.push(`<span class="ai-sales-outreach-state ai-sales-outreach-state--ok">${esc(tr.outreach_state_approved || 'Approved')}</span>`);
	}
	if (review.stale_reasons?.length) {
		chips.push(`<span class="ai-sales-outreach-state ai-sales-outreach-state--blocked">${esc(tr.outreach_state_stale || 'Stale: context changed, regenerate')}: ${esc(aiSalesOutreachReasonList(review.stale_reasons, tr))}</span>`);
	}
	return `<div class="ai-sales-outreach-states">${chips.join('')}</div>`;
}
function aiSalesOutreachPanelHtml(salesCompanyId) {
	const tr = window.__aiSalesTranslations || {};
	const esc = (v) => String(v ?? '').replace(/[&<>"']/g,
		c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
	return `<div class="ai-sales-outreach-panel" data-company-id="${salesCompanyId}" style="margin-top:12px">
		<div class="ai-sales-info-row"><span>${esc(tr.outreach_title || 'Initial outreach')}</span></div>
		<label>${esc(tr.outreach_recipient || 'Recipient')}
			<select class="ai-sales-outreach-recipient" data-company-id="${salesCompanyId}" style="max-width:100%"></select>
		</label>
		<label>${esc(tr.outreach_language || 'Language')}
			<select class="ai-sales-outreach-language" data-company-id="${salesCompanyId}">
				<option value="">${esc(tr.language_automatic || 'Automatic')}</option>
				<option value="es">ES</option><option value="en">EN</option><option value="sv">SV</option>
			</select>
		</label>
		<span>${esc(tr.outreach_channel || 'Channel')}: EMAIL</span>
		<button type="button" class="button-style-agree generate-outreach-btn" data-company-id="${salesCompanyId}" disabled>${esc(tr.outreach_generate || 'Generate initial outreach')}</button>
		<p class="ai-sales-outreach-generation-state" data-company-id="${salesCompanyId}" role="status"></p>
		<p class="ai-sales-outreach-status" data-company-id="${salesCompanyId}" role="status">${esc(tr.outreach_draft_note || 'Generating a draft does not authorize sending. Communication eligibility is confirmed explicitly when the draft is approved.')}</p>
	</div>`;
}
async function aiSalesHydrateOutreachPanel(panel) {
	if (!panel || panel.dataset.hydrated) return;
	panel.dataset.hydrated = '1';
	const companyId = Number(panel.dataset.companyId);
	const select = panel.querySelector('.ai-sales-outreach-recipient');
	const statusEl = panel.querySelector('.ai-sales-outreach-status');
	const tr = window.__aiSalesTranslations || {};
	try {
		const response = await fetch(
			'api/get_sales_contacts.php?sales_company_id=' + companyId,
			{headers: {'Accept': 'application/json'}}
		);
		const data = await response.json();
		const contacts = (data.data || []).filter(c => c.email);
		if (select) {
			select.innerHTML = contacts.map(c => {
				const name = [c.first_name, c.last_name]
					.filter(Boolean).join(' ');
				const label = (name ? name + ' ' : '')
					+ '<' + c.email + '>'
					+ (c.is_primary === true || c.is_primary === 't'
						|| c.is_primary === 1 ? ' *' : '');
				const opt = document.createElement('option');
				opt.value = c.sales_contact_id;
				opt.textContent = label;
				if (c.is_primary === true || c.is_primary === 't'
					|| c.is_primary === 1) opt.selected = true;
				return opt.outerHTML;
			}).join('');
		}
		// Generate reflects real generation eligibility for
		// the selected recipient (server-computed, fail
		// closed): disabled with the blocked reasons when
		// the recipient cannot be drafted for. No
		// communication confirmation is involved here.
		const generateBtn = panel.querySelector(
			'.generate-outreach-btn'
		);
		const generationState = panel.querySelector(
			'.ai-sales-outreach-generation-state'
		);
		const byId = {};
		contacts.forEach(c => {
			byId[String(c.sales_contact_id)] = c;
		});
		const updateGeneration = () => {
			const contact = select
				? byId[String(select.value)] : null;
			const generation =
				contact?.outreach_generation || null;
			const eligible = !!generation?.eligible;
			if (generateBtn) {
				generateBtn.disabled = !eligible;
			}
			if (generationState) {
				generationState.textContent = !contact
					? (tr.outreach_generation_blocked
						|| 'Not eligible to generate a draft')
						+ ': ' + aiSalesOutreachReasonLabel(
							'missing_or_invalid_email', tr)
					: eligible
						? (tr.outreach_generation_eligible
							|| 'Eligible to generate a draft')
						: (tr.outreach_generation_blocked
							|| 'Not eligible to generate a draft')
							+ (generation?.reasons?.length
								? ': ' + aiSalesOutreachReasonList(
									generation.reasons, tr)
								: '');
			}
			return eligible;
		};
		panel.__aiSalesUpdateOutreachGeneration =
			updateGeneration;
		select?.addEventListener('change', updateGeneration);
		updateGeneration();
		// Refresh recovery: durable latest job for company.
		const poll = await fetch(
			'api/get_sales_outreach_status.php?sales_company_id='
				+ companyId,
			{headers: {'Accept': 'application/json'}}
		);
		const pollData = await poll.json();
		const job = pollData.data?.job;
		if (job?.has_job && statusEl) {
			if (job.status === 'PENDING'
				|| job.status === 'PROCESSING') {
				statusEl.textContent =
					tr.outreach_processing || 'Generating...';
				aiSalesPollOutreachJob(job.sales_outreach_job_id, statusEl);
			} else if (job.status === 'FAILED') {
				statusEl.textContent =
					aiSalesOutreachFailureText(job, tr);
			} else if (job.status === 'COMPLETED') {
				statusEl.textContent =
					tr.outreach_completed || 'Draft ready.';
			}
		}
	} catch (e) {
		if (statusEl) statusEl.textContent =
			tr.connection_error || 'Connection error.';
	}
}
async function aiSalesPollOutreachJob(jobId, statusEl) {
	const tr = window.__aiSalesTranslations || {};
	for (let attempt = 0; attempt < 60; attempt++) {
		await new Promise(r => setTimeout(r, 3000));
		try {
			const poll = await fetch(
				'api/get_sales_outreach_status.php?sales_outreach_job_id=' + jobId,
				{headers: {'Accept': 'application/json'}}
			);
			const pollData = await poll.json();
			const job = pollData.data?.job;
			if (!job) continue;
			if (job.status === 'PROCESSING' && statusEl) {
				statusEl.textContent =
					tr.outreach_processing || 'Generating...';
			}
			if (job.status === 'COMPLETED') {
				if (statusEl) statusEl.textContent =
					tr.outreach_completed || 'Draft ready.';
				// Refresh in place so the selected prospect
				// and scroll context survive job completion;
				// full reload only as a last resort (the
				// selection is persisted for recovery).
				if (window.refreshAiSalesCurrentCompany) {
					await window.refreshAiSalesCurrentCompany();
				} else {
					window.location.reload();
				}
				return true;
			}
			if (job.status === 'FAILED') {
				if (statusEl) statusEl.textContent =
					aiSalesOutreachFailureText(job, tr);
				return false;
			}
		} catch (e) { /* keep polling durable job */ }
	}
	return false;
}
window.__aiSalesPollOutreachJob = aiSalesPollOutreachJob;
document.addEventListener('click', async (e) => {
	const supBtn = e.target.closest('.register-suppression-btn');
if (supBtn) { if (!confirm((window.__aiSalesTranslations||{}).outreach_opt_out_confirm || 'Register opt-out? This blocks generation, approval and sending.')) return; supBtn.disabled=true; try { const r=await fetch('api/register_sales_suppression.php',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({sales_company_id:Number(supBtn.dataset.companyId),sales_contact_id:Number(supBtn.dataset.contactId),reason:'OPT_OUT'})}); const d=await r.json(); supBtn.textContent=d.success?((window.__aiSalesTranslations||{}).outreach_opt_out_registered||'Opt-out registered'):((window.__aiSalesTranslations||{}).outreach_failed||'Failed.'); if(d.success) setTimeout(()=>location.reload(),600); } catch(_e){ supBtn.disabled=false; } return; }
const btn = e.target.closest('.generate-outreach-btn');
	if (!btn || btn.disabled) return;
	const companyId = Number(btn.dataset.companyId);
	const panel = btn.closest('.ai-sales-outreach-panel');
	const statusEl = panel?.querySelector('.ai-sales-outreach-status');
	const language = panel?.querySelector('.ai-sales-outreach-language')?.value || '';
	const contactId = Number(
		panel?.querySelector('.ai-sales-outreach-recipient')?.value || 0
	);
	const tr = window.__aiSalesTranslations || {};
	// No communication confirmation at generation: the
	// button is enabled only for a generation-eligible
	// recipient and the backend revalidates fail-closed.
	btn.disabled = true;
	try {
		const requestKey = 'outreach-' + companyId + '-' +
			(window.crypto?.randomUUID ? crypto.randomUUID() : Date.now());
		const response = await fetch('api/generate_sales_outreach.php', {
			method: 'POST',
			headers: {'Content-Type': 'application/json', 'Accept': 'application/json'},
			body: JSON.stringify({
				sales_company_id: companyId,
				sales_contact_id: contactId || null,
				language: language || null,
				request_key: requestKey
			})
		});
		const data = await response.json();
		if (!data.success) {
			if (statusEl) statusEl.textContent =
				(data.data?.reasons?.length
					? (tr.outreach_generation_blocked
						|| tr.outreach_ineligible
						|| data.message) +
						' (' + aiSalesOutreachReasonList(
							data.data.reasons, tr) + ')'
					: data.message || tr.outreach_failed || '');
			return;
		}
		const jobId = data.data.job.sales_outreach_job_id;
		if (statusEl) statusEl.textContent =
			tr.outreach_queued || 'Queued...';
		await aiSalesPollOutreachJob(jobId, statusEl);
	} catch (error) {
		if (statusEl) statusEl.textContent =
			tr.connection_error || 'Connection error.';
	} finally {
		// Restore exactly the generation-eligibility state,
		// never re-enable a blocked recipient.
		if (panel?.__aiSalesUpdateOutreachGeneration) {
			panel.__aiSalesUpdateOutreachGeneration();
		} else {
			btn.disabled = false;
		}
	}
});
if (typeof MutationObserver !== 'undefined'
	&& document.documentElement) {
	new MutationObserver(() => {
		document.querySelectorAll('.ai-sales-outreach-panel')
			.forEach(panel => aiSalesHydrateOutreachPanel(panel));
	}).observe(
		document.documentElement,
		{childList: true, subtree: true}
	);
}
