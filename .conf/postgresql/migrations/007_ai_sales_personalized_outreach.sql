-- Migration: 007_ai_sales_personalized_outreach
-- Phase 4 personalized evidence-based outreach.
-- Additive only: outreach snapshot/claim metadata on
-- sales_messages, a durable outreach generation job queue,
-- and an email suppression (opt-out) table. No existing row
-- is rewritten; historical messages keep NULL metadata.
-- Rollback is code rollback; never drop suppression rows.

ALTER TABLE sales_messages
    ADD COLUMN IF NOT EXISTS outreach_kind VARCHAR(30) NULL
        CHECK (outreach_kind IS NULL OR outreach_kind IN ('INITIAL')),
    ADD COLUMN IF NOT EXISTS outreach_snapshot JSONB NULL
        CHECK (outreach_snapshot IS NULL
            OR jsonb_typeof(outreach_snapshot) = 'object'),
    ADD COLUMN IF NOT EXISTS outreach_claim_refs JSONB NULL
        CHECK (outreach_claim_refs IS NULL
            OR jsonb_typeof(outreach_claim_refs) = 'array'),
    ADD COLUMN IF NOT EXISTS outreach_language VARCHAR(10) NULL,
    ADD COLUMN IF NOT EXISTS outreach_recipient_contact_id INTEGER NULL
        REFERENCES sales_contacts(sales_contact_id)
        ON DELETE SET NULL,
    ADD COLUMN IF NOT EXISTS outreach_product_knowledge_version VARCHAR(64) NULL,
    ADD COLUMN IF NOT EXISTS outreach_snapshot_hash VARCHAR(64) NULL,
    ADD COLUMN IF NOT EXISTS outreach_company_id INTEGER NULL
        REFERENCES sales_companies(sales_company_id)
        ON DELETE SET NULL,
    ADD COLUMN IF NOT EXISTS outreach_channel VARCHAR(20) NULL
        CHECK (outreach_channel IS NULL
            OR outreach_channel IN ('EMAIL')),
    ADD COLUMN IF NOT EXISTS outreach_assertions JSONB NULL
        CHECK (outreach_assertions IS NULL
            OR jsonb_typeof(outreach_assertions) = 'array'),
    ADD COLUMN IF NOT EXISTS outreach_approved_hash VARCHAR(64) NULL;

CREATE UNIQUE INDEX IF NOT EXISTS
    idx_sales_messages_initial_outreach_unique
ON sales_messages (conversation_id)
WHERE outreach_kind = 'INITIAL'
  AND status <> 'DISCARDED';

-- One initial outreach per company/contact/channel, across
-- conversations. Legacy rows without scope metadata keep
-- NULLs and are blocked at approve/send until reviewed.
CREATE UNIQUE INDEX IF NOT EXISTS
    idx_sales_messages_initial_outreach_scope_unique
ON sales_messages (
    outreach_company_id,
    outreach_recipient_contact_id,
    outreach_channel
)
WHERE outreach_kind = 'INITIAL'
  AND status <> 'DISCARDED'
  AND outreach_company_id IS NOT NULL
  AND outreach_recipient_contact_id IS NOT NULL
  AND outreach_channel IS NOT NULL;

CREATE TABLE IF NOT EXISTS sales_contact_suppressions (
    sales_contact_suppression_id SERIAL PRIMARY KEY,
    email VARCHAR(255) NOT NULL,
    reason VARCHAR(100) NOT NULL DEFAULT 'OPT_OUT',
    source VARCHAR(100) NULL,
    sales_company_id INTEGER NULL
        REFERENCES sales_companies(sales_company_id)
        ON DELETE SET NULL,
    sales_contact_id INTEGER NULL
        REFERENCES sales_contacts(sales_contact_id)
        ON DELETE SET NULL,
    created_by INTEGER NULL
        REFERENCES users(user_id) ON DELETE SET NULL,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE UNIQUE INDEX IF NOT EXISTS
    idx_sales_contact_suppressions_email_lower
ON sales_contact_suppressions (lower(email));

CREATE TABLE IF NOT EXISTS sales_outreach_jobs (
    sales_outreach_job_id SERIAL PRIMARY KEY,
    user_id INTEGER NOT NULL
        REFERENCES users(user_id) ON DELETE CASCADE,
    sales_company_id INTEGER NOT NULL
        REFERENCES sales_companies(sales_company_id)
        ON DELETE CASCADE,
    conversation_id INTEGER NOT NULL
        REFERENCES sales_conversations(conversation_id)
        ON DELETE CASCADE,
    sales_contact_id INTEGER NOT NULL
        REFERENCES sales_contacts(sales_contact_id)
        ON DELETE CASCADE,
    kind VARCHAR(20) NOT NULL DEFAULT 'INITIAL'
        CHECK (kind IN ('INITIAL', 'REGENERATE')),
    channel VARCHAR(20) NOT NULL DEFAULT 'EMAIL'
        CHECK (channel IN ('EMAIL')),
    target_message_id INTEGER NULL
        REFERENCES sales_messages(sales_message_id)
        ON DELETE CASCADE,
    expected_updated_at TIMESTAMP NULL,
    request_key VARCHAR(128) NOT NULL,
    request_payload JSONB NOT NULL DEFAULT '{}'::jsonb
        CHECK (jsonb_typeof(request_payload) = 'object'),
    status VARCHAR(20) NOT NULL DEFAULT 'PENDING'
        CHECK (status IN (
            'PENDING', 'PROCESSING', 'COMPLETED', 'FAILED'
        )),
    attempts INTEGER NOT NULL DEFAULT 0 CHECK (attempts >= 0),
    next_attempt_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    claimed_at TIMESTAMPTZ NULL,
    claim_token VARCHAR(64) NULL,
    sales_message_id INTEGER NULL
        REFERENCES sales_messages(sales_message_id)
        ON DELETE SET NULL,
    last_error TEXT NULL,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (user_id, request_key)
);

CREATE UNIQUE INDEX IF NOT EXISTS
    idx_sales_outreach_jobs_active_conversation
ON sales_outreach_jobs (conversation_id)
WHERE status IN ('PENDING', 'PROCESSING');

CREATE UNIQUE INDEX IF NOT EXISTS
    idx_sales_outreach_jobs_active_scope
ON sales_outreach_jobs (
    sales_company_id, sales_contact_id, channel
)
WHERE status IN ('PENDING', 'PROCESSING');

CREATE INDEX IF NOT EXISTS idx_sales_outreach_jobs_pending
ON sales_outreach_jobs (next_attempt_at)
WHERE status = 'PENDING';
