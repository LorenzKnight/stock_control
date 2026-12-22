-- Migration: 004_ai_sales_research_jobs
-- Description: asynchronous research-only re-run/retry jobs
-- (AI Sales async research).
--
-- Additive only: a new durable job table plus one nullable
-- fencing-token column on sales_companies. No existing row
-- is rewritten and no table or column is dropped. Safe to
-- run after 001-003 and on a database created from
-- postgresql-dump.sql (every statement is then a no-op).
-- No down migration: rollback is code rollback (stop the
-- research worker; queued jobs stay inert) or restore from
-- backup. Never drop the table during rollback: queued and
-- completed jobs carry the audit state and diagnostics.
--
-- sales_research_jobs columns:
--   user_id                  owner; status reads are scoped
--                            to this user (cross-account
--                            isolation)
--   sales_company_id         prospect being re-researched
--   request_key              client idempotency key,
--                            UNIQUE per user
--   request_payload          {sales_company_id,
--                            research_only,
--                            execution_profile}
--   result_payload           {outcome, research_only} on
--                            completion
--   diagnostics              structured, sanitized,
--                            secret-free reasons/counters
--                            (JSON object) or NULL
--   status                   PENDING | PROCESSING |
--                            COMPLETED | FAILED
--   outcome                  COMPLETED |
--                            INSUFFICIENT_EVIDENCE; set only
--                            when status is COMPLETED (an
--                            insufficient-evidence research
--                            is a valid completed job, not
--                            a failure)
--   previous_research_status company research_status before
--                            the worker claimed it, restored
--                            on retry/terminal failure so
--                            historical evidence stays
--                            visible
--   attempts                 failed/interrupted attempts
--   next_attempt_at          retry backoff gate
--   claimed_at / claim_token worker claim + fencing token;
--                            claim_token is set exactly
--                            while PROCESSING
--   last_error               sanitized, human-readable
--                            failure summary or NULL
--
-- A partial unique index allows at most one active
-- (PENDING/PROCESSING) research job per company across all
-- users, so duplicate clicks and concurrent admins cannot
-- start two re-runs for the same prospect.
--
-- sales_companies.research_claim_token holds the claim
-- token of the async worker currently researching the
-- company. Finalization and status restoration only apply
-- while the company row still carries the worker's token,
-- so a stale worker that lost its claim can never
-- overwrite a newer run.

CREATE TABLE IF NOT EXISTS sales_research_jobs (
    sales_research_job_id SERIAL PRIMARY KEY,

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
                'COMPLETED', 'INSUFFICIENT_EVIDENCE'
            )
        ),

    previous_research_status VARCHAR(30) NULL,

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
    uq_sales_research_jobs_active_company
ON sales_research_jobs (sales_company_id)
WHERE status IN ('PENDING', 'PROCESSING');

CREATE INDEX IF NOT EXISTS idx_sales_research_jobs_pending
ON sales_research_jobs (
    next_attempt_at,
    sales_research_job_id
)
WHERE status = 'PENDING';

CREATE INDEX IF NOT EXISTS idx_sales_research_jobs_processing
ON sales_research_jobs (claimed_at)
WHERE status = 'PROCESSING';

CREATE INDEX IF NOT EXISTS idx_sales_research_jobs_user_company
ON sales_research_jobs (
    user_id,
    sales_company_id,
    created_at DESC
);

ALTER TABLE sales_companies
    ADD COLUMN IF NOT EXISTS
        research_claim_token VARCHAR(64) NULL;
