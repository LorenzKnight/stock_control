// Phase 5C-1 follow-up panel contract: schedule/cancel
// actions, due/step/state/reason rendering and the
// manage endpoint. The panel never approves or sends.
const assert = require('assert');
const fs = require('fs');
const path = require('path');

const js = fs.readFileSync(path.join(
	__dirname, '../../public/js/sys-admin/aiSales.js'
), 'utf8');
const messages = fs.readFileSync(path.join(
	__dirname, '../../public/api/get_sales_messages.php'
), 'utf8');
const i18n = fs.readFileSync(path.join(
	__dirname, '../../public/logic/mini_language_switcher.php'
), 'utf8');

// Panel renders from the follow_up read model.
assert(js.includes('data.follow_up'), 'follow_up read model');
assert(js.includes('ai-sales-follow-up'), 'panel class');
assert(js.includes('schedule-follow-up-btn'), 'schedule button');
assert(js.includes('cancel-follow-up-btn'), 'cancel button');
assert(js.includes('follow_up_due'), 'due date label');
assert(js.includes('follow_up_step'), 'step label');
assert(
	js.includes("'follow_up_state_' + job.lifecycle"),
	'lifecycle state label'
);
assert(
	js.includes("'follow_up_reason_' + code"),
	'cancellation reason label'
);
assert(
	js.includes('follow_up_review_draft'),
	'review draft hint'
);

// Actions go to the dedicated endpoint with captured
// identity; cancel asks for confirmation first.
assert(
	js.includes("api/manage_sales_follow_up.php"),
	'manage endpoint'
);
assert(
	js.includes('follow_up_cancel_confirm'),
	'cancel confirmation'
);
assert(
	js.includes("body.append('anchor_message_id', anchorId)"),
	'schedule anchor identity'
);
assert(
	js.includes(
		"body.append('sales_outreach_job_id', jobId)"
	),
	'cancel job identity'
);

// The API exposes the read model and translations.
assert(messages.includes('"follow_up"'), 'api follow_up');
assert(
	messages.includes('stateForConversation'),
	'api state'
);
assert(
	messages.includes('follow_up_blocked_reasons'),
	'api blocked reasons'
);

// Every panel key exists in ES/EN/SV (3 occurrences).
for (const key of [
	'ai_sales_follow_up_title',
	'ai_sales_follow_up_schedule',
	'ai_sales_follow_up_cancel',
	'ai_sales_follow_up_state_scheduled',
	'ai_sales_follow_up_state_draft_prepared',
	'ai_sales_follow_up_state_cancelled',
	'ai_sales_follow_up_reason_commercial_reply_received',
	'ai_sales_follow_up_reason_operator_cancelled',
]) {
	const count = i18n.split("'" + key + "'").length - 1;
	assert.strictEqual(count, 3, key + ' in es/en/sv');
}

console.log('AiSalesFollowUpTest OK');
