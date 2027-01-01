# AI Sales inbound classification (Phase 5A-2)

Deterministic classification of inbound email before any
commercial transition or AI draft generation. No AI
provider, subscription or new infrastructure is involved;
the core lifecycle works with the provider unavailable.

## Architecture reused

- Durable inbound events + UID sync from Phase 5A-1
  (`SalesMailboxProcessor`, `SalesInboundEventRepository`,
  migration 008).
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
| OPT_OUT | Reversible communication hold + operator review. No draft, no stage change, no irreversible suppression from inbound alone. |
| OUT_OF_OFFICE / AUTO_REPLY | Recorded with match refs. No draft, no stage change. |
| HARD_BOUNCE | Suppression only when anchored to our sent message and affected recipient is exactly the conversation contact. Otherwise pending-review hold (known/valid recipient) or quarantine. |
| SOFT_BOUNCE | Recorded only. Never permanent suppression. |
| AMBIGUOUS / UNCLASSIFIED | Quarantine + operator review; a hold is created when an opt-out signal is part of the ambiguity. |

Historical events are classified for visibility at
ingestion but never routed or replayed. Duplicate
Message-IDs (including copies of non-commercial mail,
deduped via the event log) never duplicate side
effects; holds are unique per active recipient and
suppression is an upsert, so retries are idempotent.

## Holds vs suppression

A hold (`sales_communication_holds`, migration 009)
blocks approval, the final send claim and outreach
eligibility exactly like a suppression, under the same
recipient lock (6958), so it cannot interleave between
the final eligibility check and SMTP. It is reversible:
an authorized operator confirms the opt-out (converts
to suppression, audited) or releases the hold (audited).
This is the safe default because inbound identity is
forgeable: a forged opt-out can pause communication
pending review, but cannot permanently suppress a real
prospect.

## Operator interface

`GET api/get_sales_inbound_events.php`
(review_status/classification filters, bounded, no body
text or raw headers) and
`POST api/resolve_sales_inbound_event.php`
(`confirm_opt_out`, `release_hold`, `dismiss`,
`override_classification` with mandatory reason).
Both require root_access/system_admin. Overrides are
audited on the event (by/at/reason) and requeue routing;
historical events cannot be reprocessed. The AI Sales
sidebar shows the pending-review queue with localized
(ES/EN/SV) labels and actions. No redesign.

## Migration 009

Additive only: classification columns + review/audit
columns on `sales_inbound_events`, new
`sales_communication_holds` with one-active-hold-per-
email partial unique index, review/classification
indexes. Canonical dump updated convergently. Existing
events keep NULL classification and are never
reclassified or replayed by the migration. Rollback is
code rollback; do not drop holds/review state.

## Deployment

PHP + migration 009 (`bash bin/migrate-database.sh
native` after code update, before scheduler restart).
No Python agent change or restart, no new worker.
Verify read-only afterwards: `schema_migrations`
contains `009_ai_sales_inbound_classification.sql`,
classification counts in `sales_inbound_events`, active
holds, and pending-review queue size.

## Limitations

- DSN parsing relies on the text body the IMAP adapter
  returns; a provider that hides the delivery-status
  part yields AMBIGUOUS (quarantine), never a guessed
  bounce.
- No DMARC/SPF validation is performed, by design:
  inbound opt-outs therefore always start as reversible
  holds pending human confirmation.
- Follow-up scheduling is Phase 5B/5C, not included.
