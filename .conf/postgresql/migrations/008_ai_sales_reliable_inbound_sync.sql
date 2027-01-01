-- Migration: 008_ai_sales_reliable_inbound_sync
-- Phase 5A-1: reliable, durable, idempotent inbound
-- email synchronization.
--
-- Additive only: a per-mailbox/folder IMAP sync state
-- (UIDVALIDITY + durable UID cursors + historical
-- bootstrap boundary) and a durable inbound event log
-- that persists every retrieved message before any
-- matching decision, so unmatched, ambiguous or
-- malformed mail is quarantined recoverably instead of
-- being silently discarded by a latest-N scan window.
--
-- No existing row is rewritten. Rollback is code
-- rollback; never drop these tables while events may
-- still be needed for recovery.
--
-- Retention / privacy: sales_inbound_events stores a
-- bounded copy of inbound content (subject, plain-text
-- body excerpt and an allowlisted header subset) so a
-- persisted event can be retried or inspected without
-- depending on the IMAP cursor. Attachments are never
-- stored. This is personal/commercial email content:
-- access is operator-only through the existing AI Sales
-- admin surface, and a retention/purge policy for
-- terminal events should be defined operationally
-- before volume grows (no automatic deletion is
-- introduced by this migration).

CREATE TABLE IF NOT EXISTS sales_mailbox_sync_state (
    mailbox_key VARCHAR(255) NOT NULL,
    folder VARCHAR(255) NOT NULL DEFAULT 'INBOX',
    uidvalidity BIGINT NULL
        CHECK (uidvalidity IS NULL OR uidvalidity > 0),
    -- Highest UID durably persisted as an active event.
    -- Advances only after the event insert commits, in
    -- the same transaction as the insert.
    last_uid BIGINT NOT NULL DEFAULT 0
        CHECK (last_uid >= 0),
    -- UIDNEXT observed at first synchronization (or at
    -- a UIDVALIDITY reset). Messages with UID below this
    -- boundary are historical: ingested durably but
    -- never replayed as new commercial actions.
    bootstrap_uidnext BIGINT NULL
        CHECK (bootstrap_uidnext IS NULL
            OR bootstrap_uidnext > 0),
    -- Highest historical UID durably ingested.
    historical_last_uid BIGINT NOT NULL DEFAULT 0
        CHECK (historical_last_uid >= 0),
    bootstrap_completed_at TIMESTAMPTZ NULL,
    last_sync_at TIMESTAMPTZ NULL,
    last_error VARCHAR(100) NULL,
    created_at TIMESTAMPTZ NOT NULL
        DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL
        DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (mailbox_key, folder)
);

CREATE TABLE IF NOT EXISTS sales_inbound_events (
    sales_inbound_event_id SERIAL PRIMARY KEY,
    mailbox_key VARCHAR(255) NOT NULL,
    folder VARCHAR(255) NOT NULL DEFAULT 'INBOX',
    uidvalidity BIGINT NOT NULL CHECK (uidvalidity > 0),
    uid BIGINT NOT NULL CHECK (uid > 0),
    -- Normalized (angle brackets stripped, validated)
    -- provider Message-ID; NULL when missing/malformed.
    provider_message_id_normalized VARCHAR(500) NULL,
    from_email VARCHAR(255) NULL,
    to_email VARCHAR(255) NULL,
    subject VARCHAR(500) NULL,
    email_date_at TIMESTAMPTZ NULL,
    -- Bounded plain-text body used for retry/inspection.
    body_text TEXT NULL
        CHECK (body_text IS NULL
            OR char_length(body_text) <= 100000),
    -- Allowlisted header subset only (bounded values).
    headers JSONB NOT NULL DEFAULT '{}'::jsonb
        CHECK (jsonb_typeof(headers) = 'object'),
    processing_status VARCHAR(20) NOT NULL DEFAULT 'PENDING'
        CHECK (processing_status IN (
            'PENDING', 'PROCESSED', 'QUARANTINED',
            'HISTORICAL', 'DUPLICATE', 'FAILED'
        )),
    match_status VARCHAR(20) NOT NULL
        DEFAULT 'NOT_EVALUATED'
        CHECK (match_status IN (
            'NOT_EVALUATED', 'MATCHED', 'UNMATCHED',
            'AMBIGUOUS', 'DUPLICATE'
        )),
    -- Controlled reason/error category, never raw
    -- provider or message content.
    status_reason VARCHAR(100) NULL,
    conversation_id INTEGER NULL
        REFERENCES sales_conversations(conversation_id)
        ON DELETE SET NULL,
    sales_contact_id INTEGER NULL
        REFERENCES sales_contacts(sales_contact_id)
        ON DELETE SET NULL,
    sales_message_id INTEGER NULL
        REFERENCES sales_messages(sales_message_id)
        ON DELETE SET NULL,
    attempts INTEGER NOT NULL DEFAULT 0
        CHECK (attempts >= 0),
    next_attempt_at TIMESTAMPTZ NULL,
    last_error VARCHAR(100) NULL,
    processed_at TIMESTAMPTZ NULL,
    created_at TIMESTAMPTZ NOT NULL
        DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL
        DEFAULT CURRENT_TIMESTAMP,
    -- Database-enforced ingestion idempotency: one
    -- event per mailbox message identity, even under
    -- concurrent workers or a UIDVALIDITY reset (the
    -- reset starts a new uidvalidity namespace).
    UNIQUE (mailbox_key, folder, uidvalidity, uid)
);

-- Duplicate provider Message-IDs across different UIDs
-- are persisted as separate events and resolved as
-- DUPLICATE during processing; this index supports
-- that lookup without discarding either event.
CREATE INDEX IF NOT EXISTS
    idx_sales_inbound_events_provider_message
ON sales_inbound_events (provider_message_id_normalized)
WHERE provider_message_id_normalized IS NOT NULL;

CREATE INDEX IF NOT EXISTS
    idx_sales_inbound_events_retry
ON sales_inbound_events (next_attempt_at)
WHERE processing_status IN ('PENDING', 'FAILED');

CREATE INDEX IF NOT EXISTS
    idx_sales_inbound_events_status
ON sales_inbound_events (processing_status, match_status);

CREATE INDEX IF NOT EXISTS
    idx_sales_inbound_events_conversation
ON sales_inbound_events (conversation_id)
WHERE conversation_id IS NOT NULL;
