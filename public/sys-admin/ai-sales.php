<div class="ai-sales-sidebar">
	<table align="center" cellspacing="0" style="width: 94%;">
		<tr valign="baseline">
			<td
				style="border-bottom: 1px solid var(--gray-300); padding-bottom: 10px;"
				align="center"
				valign="middle"
			>
				<input
					type="text"
					name="searchSalesCompanyField"
					id="searchSalesCompanyField"
					class="big-search-field"
					placeholder="Search company..."
					title="Search company"
				>
			</td>
		</tr>
		<tr valign="baseline" >
			<td 
				colspan="4" style="border-bottom: 1px solid var(--gray-300); padding: 5px 0;"
				align="center"
				valign="middle"
			>
				<button
					type="button"
					id="openProspectSearchBtn"
					class="button-style-agree"
				>
					Find prospects
				</button>
			</td>
		</tr>
	</table>

	<div class="ai-sales-company-list">
        <table width="94%" class="user-table" id="ai-sales-company-list" cellspacing="0" cellpadding="0"></table>
	</div>
	<div id="ai-sales-inbound-review"></div>
</div>

<div class="ai-sales-details" id="ai-sales-details">
	<div class="ai-sales-empty-state">
		<h3>AI Sales</h3>
		<p id="ai-sales-empty-hint">
			Select a company to view its sales information.
		</p>
	</div>
</div>