# AI Sales — Manual & AI-assisted replies (Phase 5B)

Operators can prepare commercial reply drafts independently
of AI provider availability. AI generation remains optional;
a provider timeout never blocks a manual response.

## Workflow

- **Write manual reply**: operator subject/body, exact
  conversation recipient and source inbound message,
  `PENDING_APPROVAL`, `reply_generation_method = MANUAL`,
  no AI invocation, no automatic approval or sending.
- **Use reply template**: deterministic ES/EN/SV templates
  (`acknowledge_interest`, `product_information`,
  `request_clarification`, `information_request`,
  `decline_acknowledgement`) rendered server-side from
  canonical product knowledge with allowlisted variables
  (`contact_name`, `company_name`, `capability_text`).
  No prices, discounts, commitments, deadlines or
  unsupported capabilities. Unresolved placeholders are
  rejected, never persisted. The resulting draft is
  editable like any other.
- **Generate with AI**: the existing asynchronous/sync AI
  path is unchanged (same provider, model and timeouts).
  Failure preserves any existing draft and exposes the
  sanitized failure category through the existing job
  panels; the operator can continue manually or with a
  template. AI generation never overwrites an active
  manual/template draft, and regenerating operator-authored
  content requires explicit confirmation.

Opt-out requests never use commercial reply templates:
they stay in the Phase 5A-2 suppression/review workflow.
Non-commercial classifications (opt-out, bounce,
out-of-office, auto-reply, ambiguous, pending review)
cannot create commercial reply drafts.

## Lifecycle and concurrency

- One **active** (non-discarded) reply draft per inbound
  message, enforced by a partial unique index
  (migration 010). Discarded drafts remain as history and
  a new manual/template/AI draft may then be created.
- Manual, template and AI creation serialize on the same
  per-conversation draft lock (6953); the unique index is
  the database backstop.
- Editing a reply draft invalidates approval and marks
  the content operator-authored (`MANUAL`).
- A newer inbound message makes older-source drafts stale;
  creating a reply to a superseded source is rejected.
- Optimistic concurrency (`expected_updated_at`) is
  preserved for edit/discard/regenerate.

## Safety

Suppression and active communication holds are checked
fail-closed at reply creation, editing, approval and final
send claim, under the existing global lock order
6954 → 6958 → 6955. Approval and send derive the exact
conversation recipient for reply drafts even when a caller
omits it. No automatic approval or sending anywhere.

## Migration 010

Additive: `reply_generation_method`, `reply_template_key`,
`reply_language` on `sales_messages` (unambiguous existing
AI/manual reply drafts backfilled, legacy unknown stays
NULL) and the active-draft partial unique index replacing
the previous all-status unique index. Canonical dump is
convergent. Migrations 001–009 are unchanged.

## Deployment

PHP code + migration 010
(`bash bin/migrate-database.sh native` after updating code,
before restarting the scheduler). No Python agent change
or restart, no new worker, no new infrastructure.
Rollback is code-only; the additive columns/index can stay.

## Limitations

- Template capability selection defaults to real-time
  movements unless the operator/API selects a canonical
  capability key.
- Legacy inbound messages without a classification event
  are classified deterministically from their content;
  only opt-out/bounce classes block manual replies there.
- UI validated by JS syntax/suite, not visually in a
  browser in this change.
