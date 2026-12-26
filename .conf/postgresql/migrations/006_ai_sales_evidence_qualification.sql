-- Migration: 006_ai_sales_evidence_qualification
-- Description: deterministic, evidence-based company
-- qualification (no external AI score). Adds the
-- three-dimension result (business fit, evidence
-- confidence, contact readiness) plus breakdown and
-- input snapshot to sales_companies, and an append-only
-- sales_qualification_history audit table so every
-- qualification attempt -- including INSUFFICIENT_EVIDENCE
-- attempts that must not erase a historical score -- is
-- preserved.
--
-- Additive only: nullable columns on sales_companies and
-- one new table. No existing row is rewritten (historical
-- qualifications keep NULL in the new columns and their
-- qualification_score/level/reason/qualified_at are never
-- touched by this migration) and no table or column is
-- dropped or renamed. Safe to run after 001-005 and on a
-- database created from postgresql-dump.sql (every
-- statement is then a no-op). No down migration: rollback
-- is code rollback (stop calling the qualification
-- endpoint; the columns and history stay inert) or restore
-- from backup. Never drop the history table during
-- rollback: it carries the audit trail of past scores.
--
-- sales_companies new columns (all nullable; NULL means
-- "not recorded", e.g. historical AI-scored rows):
--   qualification_model_version
--                            deterministic scorer model
--                            version that produced the
--                            current score, e.g.
--                            'evidence-v1'
--   business_fit_score       0-100; mirrored into the
--                            legacy qualification_score so
--                            existing UI keeps working
--   evidence_confidence_score
--                            0-100; how well verified the
--                            underlying research evidence is
--   contact_readiness_score  0-100; whether an actionable,
--                            verified contact channel exists
--   qualification_breakdown  JSONB object with the scorer
--                            outcome, reason_code,
--                            contributions, flags and caps
--                            for the latest attempt
--   qualification_snapshot   JSONB object fingerprinting
--                            the inputs (research evidence
--                            hash, researched_at, identity
--                            fields, contact ids/markers)
--                            that produced the current
--                            score; used for staleness
--                            detection. Not overwritten by
--                            an insufficient-evidence
--                            attempt, so it always describes
--                            the preserved score.
--
-- qualification_status stays VARCHAR(20) with the existing
-- PENDING | QUALIFYING | COMPLETED | FAILED vocabulary
-- plus 'INSUFFICIENT' (12 chars; the full outcome name
-- INSUFFICIENT_EVIDENCE is 21 chars and does not fit).
-- There is intentionally no CHECK constraint on
-- qualification_status, matching the existing schema.
--
-- sales_qualification_history: one row per qualification
-- attempt, written in the same transaction as the
-- sales_companies update. outcome is the scorer outcome
-- (COMPLETED | INSUFFICIENT_EVIDENCE today;
-- kept free-form VARCHAR like other agent vocabularies in
-- this schema, so a future model version can add outcomes
-- without a migration). Dimension scores and level are
-- nullable because an insufficient-evidence attempt may
-- not produce them. qualified_by records the admin who
-- ran the explicit qualification (NULL if that user is
-- later deleted).

ALTER TABLE sales_companies
    ADD COLUMN IF NOT EXISTS
        qualification_model_version VARCHAR(64) NULL,
    ADD COLUMN IF NOT EXISTS
        business_fit_score INTEGER NULL
        CHECK (
            business_fit_score IS NULL
            OR business_fit_score BETWEEN 0 AND 100
        ),
    ADD COLUMN IF NOT EXISTS
        evidence_confidence_score INTEGER NULL
        CHECK (
            evidence_confidence_score IS NULL
            OR evidence_confidence_score BETWEEN 0 AND 100
        ),
    ADD COLUMN IF NOT EXISTS
        contact_readiness_score INTEGER NULL
        CHECK (
            contact_readiness_score IS NULL
            OR contact_readiness_score BETWEEN 0 AND 100
        ),
    ADD COLUMN IF NOT EXISTS
        qualification_breakdown JSONB NULL
        CHECK (
            qualification_breakdown IS NULL
            OR jsonb_typeof(qualification_breakdown) = 'object'
        ),
    ADD COLUMN IF NOT EXISTS
        qualification_snapshot JSONB NULL
        CHECK (
            qualification_snapshot IS NULL
            OR jsonb_typeof(qualification_snapshot) = 'object'
        );

CREATE TABLE IF NOT EXISTS sales_qualification_history (
    sales_qualification_history_id SERIAL PRIMARY KEY,

    sales_company_id INTEGER NOT NULL
        REFERENCES sales_companies(sales_company_id)
        ON DELETE CASCADE,

    qualified_by INTEGER NULL
        REFERENCES users(user_id)
        ON DELETE SET NULL,

    model_version VARCHAR(64) NOT NULL,

    outcome VARCHAR(30) NOT NULL,

    business_fit INTEGER NULL
        CHECK (
            business_fit IS NULL
            OR business_fit BETWEEN 0 AND 100
        ),

    evidence_confidence INTEGER NULL
        CHECK (
            evidence_confidence IS NULL
            OR evidence_confidence BETWEEN 0 AND 100
        ),

    contact_readiness INTEGER NULL
        CHECK (
            contact_readiness IS NULL
            OR contact_readiness BETWEEN 0 AND 100
        ),

    level VARCHAR(20) NULL
        CHECK (
            level IS NULL
            OR level IN ('LOW', 'MEDIUM', 'HIGH')
        ),

    reason_code VARCHAR(64) NULL,

    reason TEXT NULL,

    breakdown JSONB NULL
        CHECK (
            breakdown IS NULL
            OR jsonb_typeof(breakdown) = 'object'
        ),

    snapshot JSONB NULL
        CHECK (
            snapshot IS NULL
            OR jsonb_typeof(snapshot) = 'object'
        ),

    qualified_at TIMESTAMPTZ NOT NULL
        DEFAULT CURRENT_TIMESTAMP,

    created_at TIMESTAMPTZ NOT NULL
        DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX IF NOT EXISTS
    idx_sales_qualification_history_company
ON sales_qualification_history (
    sales_company_id,
    qualified_at DESC,
    sales_qualification_history_id DESC
);
