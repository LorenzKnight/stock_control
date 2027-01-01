-- Migration: 009_ai_sales_inbound_classification
-- Phase 5A-2: deterministic inbound classification,
-- operator review state and reversible communication
-- holds.
--
-- Additive only. Migration 008 is not modified.
-- Existing inbound events keep NULL classification
-- (ingested before this policy existed); they are
-- never reclassified or replayed by this migration.
--
-- sales_communication_holds is the reversible
-- pending-review block used when an opt-out or bounce
-- cannot yet be trusted as an irreversible
-- suppression (From and Authentication-Results are
-- forgeable, and a DSN quoting our Message-ID is not
-- authenticated either). An active hold blocks
-- approval/sending exactly like a suppression until
-- an authorized operator resolves every blocking
-- event associated with it.
--
-- Exact blocking identity: affected_recipient is the
-- DSN Final-Recipient snapshot and blocking_email is
-- the exact address the hold blocks, both captured
-- at routing time. Review never reconstructs either
-- from the mutable contact row or the sender.
-- sales_communication_hold_events durably associates
-- EVERY unresolved blocking event with the single
-- active hold for its email, so resolving one event
-- cannot release restrictions created by another.
-- Rollback is code rollback; never drop these objects
-- while holds or review state may still be needed.

ALTER TABLE sales_inbound_events
    ADD COLUMN IF NOT EXISTS classification
        VARCHAR(30) NULL
        CHECK (classification IS NULL OR classification IN (
            'COMMERCIAL_REPLY', 'OPT_OUT',
            'OUT_OF_OFFICE', 'AUTO_REPLY',
            'HARD_BOUNCE', 'SOFT_BOUNCE',
            'AMBIGUOUS', 'UNCLASSIFIED'
        )),
    ADD COLUMN IF NOT EXISTS classification_reason
        VARCHAR(100) NULL,
    ADD COLUMN IF NOT EXISTS
        classification_policy_version VARCHAR(50) NULL,
    -- Controlled signal codes only, never raw headers
    -- or message content.
    ADD COLUMN IF NOT EXISTS classification_signals
        JSONB NOT NULL DEFAULT '[]'::jsonb
        CHECK (jsonb_typeof(classification_signals)
            = 'array'),
    ADD COLUMN IF NOT EXISTS review_status
        VARCHAR(20) NOT NULL DEFAULT 'NOT_REQUIRED'
        CHECK (review_status IN (
            'NOT_REQUIRED', 'PENDING_REVIEW', 'RESOLVED'
        )),
    ADD COLUMN IF NOT EXISTS reviewed_by INTEGER NULL
        REFERENCES users(user_id) ON DELETE SET NULL,
    ADD COLUMN IF NOT EXISTS reviewed_at TIMESTAMPTZ NULL,
    ADD COLUMN IF NOT EXISTS review_action
        VARCHAR(50) NULL,
    ADD COLUMN IF NOT EXISTS classification_override_by
        INTEGER NULL
        REFERENCES users(user_id) ON DELETE SET NULL,
    ADD COLUMN IF NOT EXISTS classification_override_at
        TIMESTAMPTZ NULL,
    ADD COLUMN IF NOT EXISTS classification_override_reason
        VARCHAR(255) NULL,
    -- Exact identity snapshots (lower-cased). Never
    -- reconstructed from sales_contacts at review time:
    -- the contact email may have changed, the sender
    -- may differ from the contact, and a DSN affected
    -- recipient may differ from both.
    ADD COLUMN IF NOT EXISTS affected_recipient
        VARCHAR(255) NULL
        CHECK (affected_recipient IS NULL
            OR affected_recipient
                = lower(affected_recipient)),
    ADD COLUMN IF NOT EXISTS blocking_email
        VARCHAR(255) NULL
        CHECK (blocking_email IS NULL
            OR blocking_email = lower(blocking_email));

CREATE TABLE IF NOT EXISTS sales_communication_holds (
    sales_communication_hold_id SERIAL PRIMARY KEY,
    email VARCHAR(255) NOT NULL,
    reason VARCHAR(100) NOT NULL
        CHECK (reason IN (
            'OPT_OUT_PENDING_REVIEW',
            'BOUNCE_PENDING_REVIEW',
            'AMBIGUOUS_PENDING_REVIEW'
        )),
    status VARCHAR(30) NOT NULL DEFAULT 'ACTIVE'
        CHECK (status IN (
            'ACTIVE', 'RELEASED', 'CONVERTED_SUPPRESSION'
        )),
    source_inbound_event_id INTEGER NULL
        REFERENCES sales_inbound_events(
            sales_inbound_event_id)
        ON DELETE SET NULL,
    sales_company_id INTEGER NULL
        REFERENCES sales_companies(sales_company_id)
        ON DELETE SET NULL,
    sales_contact_id INTEGER NULL
        REFERENCES sales_contacts(sales_contact_id)
        ON DELETE SET NULL,
    created_by INTEGER NULL
        REFERENCES users(user_id) ON DELETE SET NULL,
    released_by INTEGER NULL
        REFERENCES users(user_id) ON DELETE SET NULL,
    released_at TIMESTAMPTZ NULL,
    release_reason VARCHAR(255) NULL,
    created_at TIMESTAMPTZ NOT NULL
        DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL
        DEFAULT CURRENT_TIMESTAMP
);

-- One active hold per recipient: retrying the same
-- inbound event can never stack duplicate holds.
CREATE UNIQUE INDEX IF NOT EXISTS
    idx_sales_communication_holds_active_email
ON sales_communication_holds (lower(email))
WHERE status = 'ACTIVE';

CREATE INDEX IF NOT EXISTS
    idx_sales_inbound_events_review
ON sales_inbound_events (review_status, created_at)
WHERE review_status = 'PENDING_REVIEW';

CREATE INDEX IF NOT EXISTS
    idx_sales_inbound_events_classification
ON sales_inbound_events (classification)
WHERE classification IS NOT NULL;

CREATE TABLE IF NOT EXISTS
    sales_communication_hold_events (
    sales_communication_hold_event_id SERIAL PRIMARY KEY,
    sales_communication_hold_id INTEGER NOT NULL
        REFERENCES sales_communication_holds(
            sales_communication_hold_id)
        ON DELETE CASCADE,
    sales_inbound_event_id INTEGER NOT NULL
        REFERENCES sales_inbound_events(
            sales_inbound_event_id)
        ON DELETE CASCADE,
    -- Snapshot of the exact blocked address for this
    -- event; must equal the hold email and the event
    -- blocking_email while the association is ACTIVE.
    email VARCHAR(255) NOT NULL
        CHECK (email = lower(email)),
    reason VARCHAR(100) NOT NULL
        CHECK (reason IN (
            'OPT_OUT_PENDING_REVIEW',
            'BOUNCE_PENDING_REVIEW',
            'AMBIGUOUS_PENDING_REVIEW'
        )),
    status VARCHAR(20) NOT NULL DEFAULT 'ACTIVE'
        CHECK (status IN ('ACTIVE', 'RESOLVED')),
    resolved_by INTEGER NULL
        REFERENCES users(user_id) ON DELETE SET NULL,
    resolved_at TIMESTAMPTZ NULL,
    resolution_action VARCHAR(50) NULL,
    created_at TIMESTAMPTZ NOT NULL
        DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL
        DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (sales_communication_hold_id,
            sales_inbound_event_id)
);

-- One ACTIVE blocking association per event: an event
-- can never block two addresses at once, and a retry
-- reuses the same association instead of stacking.
CREATE UNIQUE INDEX IF NOT EXISTS
    idx_sales_hold_events_active_event
ON sales_communication_hold_events
    (sales_inbound_event_id)
WHERE status = 'ACTIVE';

CREATE INDEX IF NOT EXISTS
    idx_sales_hold_events_hold_status
ON sales_communication_hold_events
    (sales_communication_hold_id, status);

CREATE INDEX IF NOT EXISTS
    idx_sales_hold_events_email_status
ON sales_communication_hold_events
    (lower(email), status);
