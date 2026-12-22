-- Migration: 003_ai_sales_verified_research
-- Description: verified company research identity and evidence
-- (AI Sales verified research, Phase 1).
--
-- Additive only: adds nullable identity/evidence columns to
-- sales_companies, widens research_status so it can hold
-- 'INSUFFICIENT_EVIDENCE' (21 chars), and adds value checks for
-- the new columns. Existing rows are never rewritten; the new
-- manually_verified_fields column defaults to an empty JSON
-- array. Safe to run after 001/002 and on a database created
-- from postgresql-dump.sql (every statement is then a no-op or
-- re-applies the same column type). No down migration: rollback
-- is code rollback or restore from backup.
--
-- New columns:
--   verified_name            identity name backed by evidence
--   business_activity        what the company actually does
--   research_evidence        JSONB {claims, unknowns, evidence}
--   research_model           model that produced the research
--   identity_source          MANUAL | VERIFIED | INFERRED
--   manually_verified_fields JSONB array of column names a
--                            human verified; research must not
--                            overwrite those fields
-- research_status values gain INSUFFICIENT_EVIDENCE:
--   PENDING | RESEARCHING | COMPLETED |
--   INSUFFICIENT_EVIDENCE | FAILED

ALTER TABLE sales_companies
	ADD COLUMN IF NOT EXISTS verified_name VARCHAR(255) NULL,
	ADD COLUMN IF NOT EXISTS business_activity TEXT NULL,
	ADD COLUMN IF NOT EXISTS research_evidence JSONB NULL,
	ADD COLUMN IF NOT EXISTS research_model VARCHAR(255) NULL,
	ADD COLUMN IF NOT EXISTS identity_source VARCHAR(20) NULL,
	ADD COLUMN IF NOT EXISTS manually_verified_fields JSONB
		NOT NULL DEFAULT '[]'::jsonb;

ALTER TABLE sales_companies
	ALTER COLUMN research_status TYPE VARCHAR(30);

DO $$
BEGIN
	IF NOT EXISTS (
		SELECT 1
		FROM pg_constraint
		WHERE conname =
			'chk_sales_companies_identity_source'
	) THEN
		ALTER TABLE sales_companies
			ADD CONSTRAINT
				chk_sales_companies_identity_source
			CHECK (
				identity_source IS NULL
				OR identity_source IN (
					'MANUAL', 'VERIFIED', 'INFERRED'
				)
			);
	END IF;

	IF NOT EXISTS (
		SELECT 1
		FROM pg_constraint
		WHERE conname =
			'chk_sales_companies_manually_verified_fields'
	) THEN
		ALTER TABLE sales_companies
			ADD CONSTRAINT
				chk_sales_companies_manually_verified_fields
			CHECK (
				jsonb_typeof(
					manually_verified_fields
				) = 'array'
			);
	END IF;
END $$;
