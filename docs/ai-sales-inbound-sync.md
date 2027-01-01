# AI Sales — Reliable inbound synchronization (Phase 5A-1)

## Root cause

`SalesMailboxProcessor::process()` scanned only the
newest 50 INBOX messages in descending order, with no
UID cursor. Replies pushed out of that window between
scheduler cycles were lost silently, and unmatched,
ambiguous or malformed mail was discarded without any
durable record.

## Design

- Migration `008_ai_sales_reliable_inbound_sync.sql`
  adds `sales_mailbox_sync_state` (mailbox/folder
  identity, UIDVALIDITY, durable active and historical
  UID cursors, bootstrap boundary) and
  `sales_inbound_events` (one durable event per
  mailbox message, UNIQUE on
  `(mailbox_key, folder, uidvalidity, uid)`).
- Sync fetches by ascending UID after the durable
  cursor (`SalesInboundMailbox` boundary; Webklex
  adapter in `SalesMailboxClient`). UIDs need not be
  contiguous. Messages are fetched with FT_PEEK
  (leave-unread) and are never deleted, moved or
  expunged.
- Every retrieved message is persisted as an event
  and the cursor advances in the same transaction,
  before any matching decision. A persistence failure
  stops the batch; the cursor never skips an
  unpersisted UID.
- Matching reuses the existing rules (threading anchor
  to a SENT outbound, EMAIL conversation, exact
  contact sender, Message-ID deduplication,
  `registerInboundMessage()` transaction with draft
  job enqueue). Unmatched, ambiguous and malformed
  events are quarantined durably with a controlled
  reason code. Transient processing failures stay
  `FAILED` with bounded exponential retry (max 5
  attempts) and are retried from the event log, never
  by moving the IMAP cursor backward.
- A per-mailbox PostgreSQL advisory lock (namespace
  6960, acquired before message-id and conversation
  6955 locks) serializes workers across hosts, in
  addition to the existing flock in
  `bin/process-sales-inbox.php`. No database
  transaction is held open during IMAP operations.
- No inbound classifier, follow-up scheduling or
  Phase 4 behavior change is included. Historical,
  unmatched, ambiguous and quarantined events never
  generate drafts or change lead stages.

## Webklex 6.2 UID/UIDVALIDITY exposure

- `Folder::examine()` returns the EXAMINE response
  parsed by `ImapProtocol::examineOrSelect()`,
  including integer `uidvalidity` and `uidnext`.
- `Query::setSequence(IMAP::ST_UID)` makes searches
  return UIDs instead of message numbers (the default
  sequence is `ST_MSGN`).
- `WhereQuery::whereUid('n:*')` issues a UID SEARCH
  range; per RFC 3501 `n:*` always includes the
  highest UID even when below `n`, so the adapter
  filters to `uid > afterUid`.
- `Query::leaveUnread()` sets `FT_PEEK`.
- Message UID is `$message->uid` under `ST_UID`.

## Production bootstrap procedure

1. Deploy code and apply migration 008
   (`bash bin/migrate-database.sh native` or the
   established production route). The migration is
   additive and idempotent.
2. The first scheduler run records the current
   UIDNEXT as the bootstrap boundary. Mail below the
   boundary is ingested in bounded batches as
   `HISTORICAL` events (linked as `DUPLICATE` when the
   Message-ID was already processed); it never
   generates drafts, changes lead stages or replays
   commercial actions, and it is not discarded.
3. Mail arriving at or above the boundary is
   processed as new commercial replies immediately,
   in parallel with the historical backfill.
4. Verify with the scheduler JSON stats (`historical`,
   `ingested`, `quarantined`, `cursor`,
   `bootstrap_completed`) and, if needed:
   `SELECT processing_status, match_status, COUNT(*)
    FROM sales_inbound_events GROUP BY 1, 2;`
5. A UIDVALIDITY change resets the cursors and starts
   a new bootstrap boundary under the new namespace;
   Message-ID deduplication prevents duplicate
   commercial actions.

Rollback is code rollback. Do not drop
`sales_inbound_events` or `sales_mailbox_sync_state`
while events may still be needed for recovery; the
old latest-50 code ignores both tables.

## Retention and privacy

Events store a bounded copy of inbound content
(subject ≤ 500 chars, plain-text body ≤ 100,000
chars, allowlisted headers with values ≤ 1,000 chars;
no attachments) so persisted events can be retried or
inspected without the IMAP cursor. This is
personal/commercial email content: keep access
operator-only, and define a retention/purge policy
for terminal events operationally before volume
grows. No automatic deletion is introduced here.

## Reliability corrections (technical review of PR #39)

- **Bootstrap fail-closed.** First sync and UIDVALIDITY
  resets require a valid (positive) UIDNEXT boundary.
  Missing, zero or malformed UIDNEXT never defaults to
  a fabricated boundary: the run fails with controlled
  category `invalid_uidnext`, persists only a
  diagnostic state row (`uidvalidity` and
  `bootstrap_uidnext` NULL, `last_error` set), ingests
  nothing and has no commercial effect. Once the
  provider reports UIDNEXT, bootstrap proceeds and
  older mail is historical. An already-bootstrapped
  namespace does not need UIDNEXT and is not reset by
  its absence.
- **UIDVALIDITY consistency.** Every fetch carries the
  expected namespace; the Webklex adapter EXAMINEs the
  folder before and after retrieval (including after a
  reconnect) and discards the batch on mismatch
  (`uidvalidity_changed`). Event persistence locks the
  sync-state row, rejects a stale namespace, and the
  cursor UPDATE repeats the `uidvalidity` condition,
  so a namespace change rolls back the event insert
  with the cursor. Bootstrap completion is likewise
  namespace-scoped, and a stale worker cannot
  overwrite a newer namespace's diagnostic.
- **Bounded recovery.** Due-event recovery is scoped
  to the mailbox/folder whose advisory lock the worker
  holds, so mailboxes never process or race each
  other's events. It is deliberately not scoped by
  UIDVALIDITY: pending events from a previous
  namespace remain recoverable after a reset.
- **Honest diagnostics.** Scheduler stats report
  `outcome` (`success` / `partial` / `failure` /
  `concurrent_skip`) and `error_category`; each error
  entry carries its controlled category.
  `sales_mailbox_sync_state.last_error` holds the
  category of the last run and is NULL only after a
  completely successful sync. Active/historical
  persistence failures and event-processing failures
  make the run `partial`, never success; aborted syncs
  are `failure`. Categories are allowlisted codes
  (`SalesInboundSyncException`), never raw provider or
  database messages.
- **Webklex retrieval order/completeness.** Vendored
  6.2 `Query::get()` applies `limit()` to the SEARCH
  result in server-returned order and `populate()`
  silently omits UIDs whose header fetch returned
  nothing. The adapter therefore searches first,
  filters `uid > cursor`, sorts ascending and slices
  the UID list before retrieving exactly that window
  with `curate_messages()`, then verifies the
  retrieved UID set equals the selected set. Partial
  retrieval throws `incomplete_fetch` and returns no
  subset, so the cursor can never advance past an
  unretrieved UID. The processor additionally rejects
  any non-ascending batch (`fetch_order_invalid`)
  before persisting anything. Adapter behavior is
  tested against a mocked IMAP protocol; no production
  mailbox is touched.
