// Behavioral regeneration lifecycle test: loads the real
// aiSales.js in a VM with a minimal DOM stub and drives the
// actual delegated click handler (F-R08).
const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const clickHandlers = [];
const refreshEvents = [];
const context = {
  console,
  setTimeout,
  clearTimeout,
  CustomEvent: class { constructor(type, opts) { this.type = type; this.detail = opts && opts.detail; } },
  FormData: class { append() {} },
  fetch: async () => { throw new Error('fetch must not be called'); },
};
context.window = context;
context.document = {
  getElementById: () => null,
  createElement: () => ({ style: {}, dataset: {}, innerHTML: '', remove() { this.removed = true; } }),
  head: { appendChild() {} },
  addEventListener: (type, fn) => { if (type === 'click') clickHandlers.push(fn); },
  dispatchEvent: (event) => { refreshEvents.push(event.detail.conversation_id); return true; },
  querySelector: () => null,
  querySelectorAll: () => [],
};
vm.createContext(context);
vm.runInContext(
  fs.readFileSync(path.join(__dirname, '../../public/js/sys-admin/aiSales.js'), 'utf8'),
  context
);

function makeCard() {
  const text = { style: { removeProperty() { delete this.display; } }, after() {} };
  const buttons = [];
  const card = {
    querySelector: (sel) => (sel === '.ai-sales-message-text' ? text : null),
    querySelectorAll: () => buttons,
  };
  const regenBtn = {
    disabled: false,
    dataset: { messageId: '9', updatedAt: 'v1' },
    textContent: 'Regenerate',
    closest: (sel) => {
      if (sel === '.ai-sales-message') return card;
      if (sel.startsWith('[id^=')) return { id: 'ai-sales-messages-7' };
      return null;
    },
  };
  const approveBtn = { disabled: false, dataset: {}, textContent: 'Approve', closest: () => card };
  buttons.push(regenBtn, approveBtn);
  return { regenBtn, approveBtn, text };
}

async function click(regenBtn) {
  const event = {
    target: {
      closest: (sel) => (sel === '.regenerate-sales-message-btn' ? regenBtn : null),
    },
  };
  for (const handler of clickHandlers) await handler(event);
}

(async () => {
  const timeout = setTimeout(() => { console.error('AiSalesRegenLifecycleTest timeout'); process.exit(1); }, 15000);

  // 1) Failed regeneration consumes the deferred WS refresh
  //    and restores original eligibility.
  let { regenBtn, approveBtn } = makeCard();
  context.aiSalesConfirm = async () => true;
  let manageCalls = 0;
  context.aiSalesManageDraft = async () => { manageCalls++; return { success: false }; };
  context.__aiSalesPendingRefresh = new Set([7]);
  refreshEvents.length = 0;
  await click(regenBtn);
  assert.strictEqual(manageCalls, 1);
  assert.deepStrictEqual(refreshEvents, [7], 'failed regen consumes pending refresh');
  assert.strictEqual(context.__aiSalesPendingRefresh.has(7), false);
  assert.strictEqual(regenBtn.disabled, false, 'eligibility restored after failure');
  assert.strictEqual(approveBtn.disabled, false);

  // 2) Successful regeneration keeps stale card actions
  //    disabled (refresh replaces the card; if it fails,
  //    stale-version buttons stay non-actionable).
  ({ regenBtn, approveBtn } = makeCard());
  context.aiSalesManageDraft = async () => ({ success: true });
  context.__aiSalesPendingRefresh = new Set([7]);
  refreshEvents.length = 0;
  await click(regenBtn);
  assert.deepStrictEqual(refreshEvents, [7], 'success refreshes conversation');
  assert.strictEqual(regenBtn.disabled, true, 'stale regen button stays disabled');
  assert.strictEqual(approveBtn.disabled, true, 'stale approve button stays disabled');

  // 3) Concurrent regeneration in the same conversation is
  //    rejected while the first is in flight.
  ({ regenBtn } = makeCard());
  let release;
  manageCalls = 0;
  context.aiSalesManageDraft = () => { manageCalls++; return new Promise((r) => { release = r; }); };
  context.__aiSalesPendingRefresh = new Set();
  const first = click(regenBtn);
  await new Promise((r) => setTimeout(r, 50));
  const second = makeCard();
  await click(second.regenBtn);
  assert.strictEqual(manageCalls, 1, 'second concurrent regen rejected');
  release({ success: false });
  await first;
  assert.strictEqual(regenBtn.disabled, false);

  // 4) Cancelling confirmation consumes pending refresh and
  //    restores eligibility without calling the backend.
  ({ regenBtn } = makeCard());
  context.aiSalesConfirm = async () => false;
  manageCalls = 0;
  context.aiSalesManageDraft = async () => { manageCalls++; return { success: true }; };
  context.__aiSalesPendingRefresh = new Set([7]);
  refreshEvents.length = 0;
  await click(regenBtn);
  assert.strictEqual(manageCalls, 0);
  assert.deepStrictEqual(refreshEvents, [7], 'cancel consumes pending refresh');
  assert.strictEqual(regenBtn.disabled, false);

  clearTimeout(timeout);
  console.log('AiSalesRegenLifecycleTest OK');
})().catch((e) => { console.error(e); process.exit(1); });
