# AI Sales inbound classification (Phase 5A-2)

Deterministic classification of inbound email before any
commercial transition or AI draft generation. No AI
provider, subscription or new infrastructure is involved;
the core lifecycle works with the provider unavailable.

## Architecture reused

- Durable inbound events + UID sync from Phase 5A-1
  (`SalesMailboxProcessor`, `SalesInboundEventRepository`,
  migration 008, unchanged).
- Existing matching (threading anchor to a message we
  sent, conversation, contact, exact sender), reply
  lifecycle (`SalesMessageService::receiveMessage()` +
  AI draft job), suppression table and recipient lock
  (6958), approval/send claim lock order
  6954 -> 6958 -> 6955.
- New: `SalesInboundClassifier` (pure, deterministic),
  `SalesCommunicationHoldRepository`,
  `SalesInboundReviewService`, migration 009.

## Classification contract

`SalesInboundClassifier::classify()` returns
classification, reason code, policy version
(`inbound-classifier-v1`), controlled signal codes and,
for bounces, the affected recipient. Classification is
separate from match status and processing status.

Precedence: structured DSN (multipart/report
delivery-status, Final-Recipient/Action/Status) >
Auto-Submitted metadata (OOO phrases -> OUT_OF_OFFICE,
else AUTO_REPLY) > manual OOO vs opt-out (both strong =
AMBIGUOUS) > opt-out phrases ES/EN/SV in subject/unquoted
body > auto-reply phrases / list-bulk metadata > daemon
without DSN (AMBIGUOUS) > meaningful text
(COMMERCIAL_REPLY) > UNCLASSIFIED.

Quoted history never counts: our own opt-out footer
quoted back is not an opt-out. Negated opt-out
("no quiero darme de baja") is not an opt-out.
Authentication-Results is never read and From never
proves identity.

## Routing per classification

| Classification | Routing |
| --- | --- |
| COMMERCIAL_REPLY | Existing lifecycle only when matched to a conversation and sender is the exact contact: inbound message, lead REPLIED, AI draft job. Otherwise quarantined with the existing reasons. |
| OPT_OUT | Reversible communication hold on the exact sender identity + operator review. No draft, no stage change, no irreversible suppression from inbound alone. |
| OUT_OF_OFFICE / AUTO_REPLY | Recorded with match refs. No draft, no stage change. |
| HARD_BOUNCE | Always a reversible pending-review hold on the exact DSN affected recipient (quarantine when none is known). Never suppression by itself: a DSN quoting our outbound Message-ID and naming the exact recipient is still unauthenticated, forgeable inbound mail. |
| SOFT_BOUNCE | Recorded only. Never permanent suppression. |
| AMBIGUOUS / UNCLASSIFIED | Quarantine + operator review; a hold is created when an opt-out signal is part of the ambiguity. |

Historical events are classified for visibility at
ingestion but never routed, replayed or reviewed.
Duplicate Message-IDs (including copies of
non-commercial mail, deduped via the event log) never
duplicate side effects, never create their own review
entry or blocking association, and a copy arriving
after the operator resolved the original does not
recreate the hold. An event an operator already
resolved is never routed again by a worker retry.

Manual inbound registration
(`api/receive_sales_message.php` /
`SalesMessageService::receiveMessage()`) cannot bypass
classification: only a commercial reply may be
registered manually; an opt-out, bounce or auto-reply
is rejected with no message, stage change or draft.
The mailbox processor passes its already-classified
(or operator-overridden) commercial routing explicitly.

## Exact identity, holds and multiple events

The blocked identity is captured at routing time and
persisted as snapshots, all lower-cased and equal while
blocking: `sales_inbound_events.affected_recipient`
(DSN Final-Recipient), `blocking_email` (exact address
the hold blocks), the association email in
`sales_communication_hold_events`, and the hold email.
Review never reconstructs identity from the mutable
contact row or the sender, so a sender that differs
from the conversation contact, a DSN affected recipient
that differs from both, or a contact email changed
after the hold can never suppress or release the wrong
address. Confirm/release require the event to be
unresolved (`PENDING_REVIEW`, non-historical) with a
valid ACTIVE association whose identity agrees across
event, association and hold; anything else is rejected
without side effects.

One ACTIVE hold exists per email, and every unresolved
blocking event is durably associated with it
(`sales_communication_hold_events`, one ACTIVE
association per event). Resolving one event resolves
only its own association; the hold stays ACTIVE while
any other blocking event remains - including one that
arrives during review - and is finalized only when the
last association resolves: `CONVERTED_SUPPRESSION` when
a permanent suppression exists for the exact email,
`RELEASED` otherwise. Dismiss is rejected for blocking
events (it would orphan the hold) and is only for
non-blocking quarantined events.

A hold blocks approval, the final send claim and
outreach eligibility exactly like a suppression, under
the same recipient lock (6958), so it cannot interleave
between the final eligibility check and SMTP, and a
release/suppression cannot interleave inside an
in-flight claim either. This is the safe default
because inbound identity is forgeable: a forged opt-out
or DSN can pause communication pending review, but
cannot permanently suppress a real prospect. Only an
authorized operator confirming in review registers
permanent suppression, with the reason of the event:
a hard bounce confirms as `HARD_BOUNCE`, never
`OPT_OUT`; an opt-out (or ambiguous opt-out) confirms
as `OPT_OUT`. An existing `OPT_OUT`/`DO_NOT_CONTACT`
suppression reason is never overwritten by a later
hard-bounce confirmation.

## Atomic review and concurrency

Review resolution is one transaction: event row lock,
then recipient lock (6958), preserving the global
6954 -> 6958 -> 6955 order (hold flows never take
6954/6955; moving an event between two addresses takes
both recipient locks in sorted order). Event,
association, hold finalization and suppression commit
or roll back together. Concurrent reviewers serialize
on the event row: exactly one decision wins, the other
is rejected as no longer pending; repeated actions and
stale views (`expected_updated_at`) are likewise
rejected without overwriting newer decisions.
Overrides keep any ACTIVE association in place
(fail-closed) until the worker routes the reclassified
event and atomically detaches or re-attaches it.
Inbound blocking/non-blocking routing is likewise
atomic per event (hold + association + routed fields).

## Operator interface

`GET api/get_sales_inbound_events.php`
(review_status/classification filters, bounded,
structured evidence only: exact affected/blocking
identity, classification/reason/signals, hold status
and remaining blocking-event count; no body text or
raw headers), the same endpoint with
`sales_inbound_event_id` for the authorized detail view
(adds a bounded plain-text evidence excerpt, tags and
control characters stripped), and
`POST api/resolve_sales_inbound_event.php`
(`confirm_suppression` - legacy alias `confirm_opt_out`
- `release_hold`, `dismiss`, `override_classification`
with mandatory reason, optional `expected_updated_at`
stale guard). All require root_access/system_admin.
Actions are audited (reviewed by/at/action, association
resolved by/at/action, override by/at/reason);
historical events cannot be reviewed or reprocessed.
The AI Sales sidebar shows the pending-review queue
with localized (ES/EN/SV) labels, exact identity, hold
state, on-demand escaped evidence excerpt and only the
actions valid for that event. No redesign.

## Migration 009

Additive only, not yet deployed: classification and
review/audit columns plus exact identity snapshots
(`affected_recipient`, `blocking_email`) on
`sales_inbound_events`; `sales_communication_holds`
with one-active-hold-per-email partial unique index;
`sales_communication_hold_events` associating every
blocking event with its hold (one ACTIVE association
per event); review/classification indexes. Canonical
dump updated convergently. Migration 008 untouched.
Existing events keep NULL classification and are never
reclassified or replayed by the migration. Rollback is
code rollback; do not drop holds/review state.
Incremental SQL is the migration file itself.

## Deployment

PHP + migration 009 (`bash bin/migrate-database.sh
native` after code update, before scheduler restart).
No Python agent change or restart, no new worker.
Verify read-only afterwards: `schema_migrations`
contains `009_ai_sales_inbound_classification.sql`,
classification counts in `sales_inbound_events`, active
holds and their active associations, and pending-review
queue size. Not deployed by this PR; merge and
deployment remain Lorenz's decision after technical
review.

## Limitations

- DSN parsing relies on the text body the IMAP adapter
  returns; a provider that hides the delivery-status
  part yields AMBIGUOUS (quarantine), never a guessed
  bounce.
- No DMARC/SPF validation is performed, by design:
  inbound opt-outs and bounces therefore always start
  as reversible holds pending human confirmation. If a
  trusted provenance source for DSNs is ever added, it
  must be authenticated independently of the message
  content before any automatic suppression is reconsidered.
- Existing historical production events keep NULL
  classification until a future explicit backfill
  decision; no replay.
- UI panel validated by syntax/JS suite only, not
  browser/visual validation; endpoints not exercised
  over real HTTP.
- Follow-up scheduling is Phase 5B/5C, not included.
  Phase 4 remains paused.
