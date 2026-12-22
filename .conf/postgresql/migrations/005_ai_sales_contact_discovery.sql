-- Migration: 005_ai_sales_contact_discovery
-- Description: asynchronous verified contact discovery
-- (AI Sales Phase 2): a durable contact-discovery job
-- queue plus additive verified-contact columns on
-- sales_contacts.
--
-- Additive only: a new job table, one nullable
-- fencing-token column on sales_companies and nullable
-- columns on sales_contacts. No existing row is rewritten
-- (historical contacts keep NULL in the new columns and
-- are never deleted or downgraded by discovery) and no
-- table or column is dropped. Safe to run after 001-004
-- and on a database created from postgresql-dump.sql
-- (every statement is then a no-op). No down migration:
-- rollback is code rollback (stop the contact-discovery
-- worker; queued jobs stay inert) or restore from backup.
-- Never drop the table during rollback: queued and
-- completed jobs carry the audit state and diagnostics.
--
-- sales_contact_discovery_jobs columns:
--   user_id                  owner; status reads are scoped
--                            to this user (cross-account
--                            isolation)
--   sales_company_id         prospect whose contacts are
--                            being discovered
--   request_key              client idempotency key,
--                            UNIQUE per user
--   request_payload          {sales_company_id,
--                            contact_discovery_only,
--                            execution_profile}
--   result_payload           {outcome,
--                            contact_discovery_only,
--                            contacts_returned,
--                            contacts_created,
--                            contacts_updated,
--                            contacts_skipped} on
--                            completion
--   diagnostics              structured, sanitized,
--                            secret-free reasons/counters
--                            (JSON object) or NULL
--   status                   PENDING | PROCESSING |
--                            COMPLETED | FAILED
--   outcome                  COMPLETED |
--                            NO_CONTACTS_FOUND |
--                            INSUFFICIENT_EVIDENCE; set only
--                            when status is COMPLETED (a
--                            genuine no-contacts or
--                            insufficient-evidence result
--                            is a valid completed job, not
--                            a failure)
--   previous_contact_search_status
--                            company contact_search_status
--                            before the worker claimed it,
--                            restored on retry/terminal
--                            failure so the previous state
--                            stays visible
--   attempts                 failed/interrupted attempts
--   next_attempt_at          retry backoff gate
--   claimed_at / claim_token worker claim + fencing token;
--                            claim_token is set exactly
--                            while PROCESSING
--   last_error               sanitized, human-readable
--                            failure summary or NULL
--
-- A partial unique index allows at most one active
-- (PENDING/PROCESSING) contact-discovery job per company
-- across all users, so duplicate clicks and concurrent
-- admins cannot start two runs for the same prospect.
--
-- sales_companies.contact_discovery_claim_token holds the
-- claim token of the async worker currently discovering
-- contacts for the company. Finalization and status
-- restoration only apply while the company row still
-- carries the worker's token, so a stale worker that lost
-- its claim can never overwrite a newer run.
--
-- sales_contacts new columns (all nullable; NULL means
-- "not recorded", e.g. historical/manual rows):
--   contact_type             PERSON | GENERIC | DEPARTMENT
--                            | ... (agent vocabulary, kept
--                            free-form VARCHAR)
--   department               department the contact belongs
--                            to, when known
--   whatsapp                 WhatsApp number (normalized
--                            digits/+country by the agent;
--                            deduplicated on digits)
--   contact_form_url         official contact-form URL when
--                            no direct channel was verified
--   verification_status      VERIFIED | UNVERIFIED |
--                            INFERRED | MANUAL | REJECTED;
--                            MANUAL/VERIFIED rows are never
--                            downgraded by discovery
--   confidence_score         0-100: how sure we are this
--                            contact/channel is real and
--                            belongs to the company
--   relevance_score          0-100: how relevant this
--                            contact is as a sales target
--                            (ranking; independent from
--                            confidence)
--   evidence                 short human-readable evidence
--                            summary backing the contact
--                            (source-backed, sanitized)
--   discovered_at            when discovery first verified
--                            this contact
--   channel_provenance       JSONB object field ->
--                            {verification_status,
--                            source_url, source_type,
--                            confidence_score}; an official
--                            email never verifies a
--                            different phone/WhatsApp/
--                            title/LinkedIn channel
--
-- Lookup indexes support service-level deduplication by
-- normalized email / phone within a company. They are
-- intentionally NOT unique: historical duplicates may
-- exist and discovery must merge, never fail or delete.

CREATE TABLE IF NOT EXISTS sales_contact_discovery_jobs (
    sales_contact_discovery_job_id SERIAL PRIMARY KEY,

    user_id INTEGER NOT NULL
        REFERENCES users(user_id)
        ON DELETE CASCADE,

    sales_company_id INTEGER NOT NULL
        REFERENCES sales_companies(sales_company_id)
        ON DELETE CASCADE,

    request_key VARCHAR(64) NOT NULL,

    request_payload JSONB NOT NULL,

    result_payload JSONB NULL,

    diagnostics JSONB NULL
        CHECK (
            diagnostics IS NULL
            OR jsonb_typeof(diagnostics) = 'object'
        ),

    status VARCHAR(20) NOT NULL DEFAULT 'PENDING'
        CHECK (
            status IN (
                'PENDING', 'PROCESSING',
                'COMPLETED', 'FAILED'
            )
        ),

    outcome VARCHAR(30) NULL
        CHECK (
            outcome IS NULL
            OR outcome IN (
                'COMPLETED', 'NO_CONTACTS_FOUND',
                'INSUFFICIENT_EVIDENCE'
            )
        ),

    previous_contact_search_status VARCHAR(30) NULL,

    attempts INTEGER NOT NULL DEFAULT 0
        CHECK (attempts >= 0),

    next_attempt_at TIMESTAMP NOT NULL
        DEFAULT CURRENT_TIMESTAMP,

    claimed_at TIMESTAMP NULL,

    claim_token VARCHAR(64) NULL,

    last_error TEXT NULL,

    created_at TIMESTAMP NOT NULL
        DEFAULT CURRENT_TIMESTAMP,

    updated_at TIMESTAMP NOT NULL
        DEFAULT CURRENT_TIMESTAMP,

    completed_at TIMESTAMP NULL,

    UNIQUE (user_id, request_key),

    CHECK (
        (status = 'COMPLETED') = (outcome IS NOT NULL)
    ),

    CHECK (
        (status = 'PROCESSING') = (claim_token IS NOT NULL)
    )
);

CREATE UNIQUE INDEX IF NOT EXISTS
    uq_sales_contact_discovery_jobs_active_company
ON sales_contact_discovery_jobs (sales_company_id)
WHERE status IN ('PENDING', 'PROCESSING');

CREATE INDEX IF NOT EXISTS
    idx_sales_contact_discovery_jobs_pending
ON sales_contact_discovery_jobs (
    next_attempt_at,
    sales_contact_discovery_job_id
)
WHERE status = 'PENDING';

CREATE INDEX IF NOT EXISTS
    idx_sales_contact_discovery_jobs_processing
ON sales_contact_discovery_jobs (claimed_at)
WHERE status = 'PROCESSING';

CREATE INDEX IF NOT EXISTS
    idx_sales_contact_discovery_jobs_user_company
ON sales_contact_discovery_jobs (
    user_id,
    sales_company_id,
    created_at DESC
);

ALTER TABLE sales_companies
    ADD COLUMN IF NOT EXISTS
        contact_discovery_claim_token VARCHAR(64) NULL;

ALTER TABLE sales_contacts
    ADD COLUMN IF NOT EXISTS
        contact_type VARCHAR(30) NULL,
    ADD COLUMN IF NOT EXISTS
        department VARCHAR(150) NULL,
    ADD COLUMN IF NOT EXISTS
        whatsapp VARCHAR(100) NULL,
    ADD COLUMN IF NOT EXISTS
        contact_form_url TEXT NULL,
    ADD COLUMN IF NOT EXISTS
        verification_status VARCHAR(30) NULL
        CHECK (
            verification_status IS NULL
            OR verification_status IN (
                'VERIFIED', 'UNVERIFIED', 'INFERRED',
                'OFFICIAL_PUBLISHED',
                'EXTERNALLY_CORROBORATED',
                'UNVERIFIED_SUGGESTION',
                'MANUAL', 'REJECTED'
            )
        ),
    ADD COLUMN IF NOT EXISTS
        confidence_score INTEGER NULL
        CHECK (
            confidence_score IS NULL
            OR confidence_score BETWEEN 0 AND 100
        ),
    ADD COLUMN IF NOT EXISTS
        relevance_score INTEGER NULL
        CHECK (
            relevance_score IS NULL
            OR relevance_score BETWEEN 0 AND 100
        ),
    ADD COLUMN IF NOT EXISTS
        evidence TEXT NULL,
    ADD COLUMN IF NOT EXISTS
        discovered_at TIMESTAMP NULL,
    ADD COLUMN IF NOT EXISTS
        channel_provenance JSONB NULL
        CHECK (
            channel_provenance IS NULL
            OR jsonb_typeof(channel_provenance) = 'object'
        );

CREATE INDEX IF NOT EXISTS
    idx_sales_contacts_company_email_lower
ON sales_contacts (sales_company_id, lower(email))
WHERE email IS NOT NULL;

CREATE INDEX IF NOT EXISTS
    idx_sales_contacts_company_phone
ON sales_contacts (sales_company_id, phone)
WHERE phone IS NOT NULL;
