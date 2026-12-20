-- Read-only AI Sales production preflight (PR G).
-- Run BEFORE migrating; it never writes. It tolerates a database
-- where the AI Sales tables/columns do not exist yet and reports
-- counts only (no message content, no credentials).
--
--   psql -h <host> -U <user> -d <db> -v ON_ERROR_STOP=1 \
--     -f bin/ai-sales-preflight.sql
--
-- Interpretation: see docs/ai-sales-production-readiness.md.
-- Any duplicated_* / orphan_* / invalid_* count above zero must
-- be resolved manually before bin/migrate-database.sh will pass.

SELECT 'users_table' AS check_name,
       to_regclass('public.users') IS NOT NULL AS present;

SELECT 'sales_messages_table' AS check_name,
       to_regclass('public.sales_messages') IS NOT NULL AS present;

SELECT 'sales_ai_draft_jobs_table' AS check_name,
       to_regclass('public.sales_ai_draft_jobs') IS NOT NULL AS present;

SELECT 'sales_message_reads_table' AS check_name,
       to_regclass('public.sales_message_reads') IS NOT NULL AS present;

SELECT 'schema_migrations_table' AS check_name,
       to_regclass('public.schema_migrations') IS NOT NULL AS present;

-- Applied migrations, when the tracking table already exists.
DO $$
DECLARE
    applied TEXT;
BEGIN
    IF to_regclass('public.schema_migrations') IS NULL THEN
        RAISE NOTICE 'applied_migrations: (none, schema_migrations absent)';
    ELSE
        SELECT COALESCE(string_agg(version, ', ' ORDER BY version), '(none)')
        INTO applied FROM schema_migrations;
        RAISE NOTICE 'applied_migrations: %', applied;
    END IF;
END $$;

-- Duplicate provider ids would block the unique indexes.
DO $$
DECLARE
    duplicates INTEGER;
BEGIN
    IF to_regclass('public.sales_messages') IS NULL THEN
        RAISE NOTICE 'duplicated_provider_message_id: n/a (no sales_messages)';
        RETURN;
    END IF;
    SELECT count(*) INTO duplicates FROM (
        SELECT trim(both '<>' from provider_message_id) AS normalized
        FROM sales_messages
        WHERE provider_message_id IS NOT NULL
        GROUP BY normalized HAVING count(*) > 1
    ) d;
    RAISE NOTICE 'duplicated_provider_message_id: %', duplicates;
END $$;

-- Duplicate draft-per-source and orphans (P1 columns may not
-- exist yet on a P0 database).
DO $$
DECLARE
    duplicates INTEGER;
    orphans INTEGER;
BEGIN
    IF to_regclass('public.sales_messages') IS NULL
       OR NOT EXISTS (
           SELECT 1 FROM information_schema.columns
           WHERE table_schema = 'public'
             AND table_name = 'sales_messages'
             AND column_name = 'source_inbound_message_id'
       ) THEN
        RAISE NOTICE 'duplicated_source_inbound_message_id: n/a (P1 column absent)';
        RAISE NOTICE 'orphan_source_inbound_message_id: n/a (P1 column absent)';
        RETURN;
    END IF;
    SELECT count(*) INTO duplicates FROM (
        SELECT source_inbound_message_id
        FROM sales_messages
        WHERE source_inbound_message_id IS NOT NULL
        GROUP BY source_inbound_message_id HAVING count(*) > 1
    ) d;
    RAISE NOTICE 'duplicated_source_inbound_message_id: %', duplicates;
    SELECT count(*) INTO orphans
    FROM sales_messages m
    WHERE m.source_inbound_message_id IS NOT NULL
      AND NOT EXISTS (
          SELECT 1 FROM sales_messages s
          WHERE s.sales_message_id = m.source_inbound_message_id
      );
    RAISE NOTICE 'orphan_source_inbound_message_id: %', orphans;
END $$;

-- Draft job states that need attention before/after deploy.
DO $$
DECLARE
    invalid_jobs INTEGER;
    stale_processing INTEGER;
    failed_jobs INTEGER;
BEGIN
    IF to_regclass('public.sales_ai_draft_jobs') IS NULL THEN
        RAISE NOTICE 'draft_jobs: n/a (table absent)';
        RETURN;
    END IF;
    SELECT count(*) INTO invalid_jobs FROM sales_ai_draft_jobs
    WHERE status NOT IN ('PENDING', 'PROCESSING', 'COMPLETED', 'FAILED')
       OR attempts < 0;
    RAISE NOTICE 'invalid_draft_jobs: %', invalid_jobs;
    IF EXISTS (
        SELECT 1 FROM information_schema.columns
        WHERE table_schema = 'public'
          AND table_name = 'sales_ai_draft_jobs'
          AND column_name = 'claimed_at'
    ) THEN
        SELECT count(*) INTO stale_processing FROM sales_ai_draft_jobs
        WHERE status = 'PROCESSING'
          AND claimed_at < CURRENT_TIMESTAMP - INTERVAL '15 minutes';
        RAISE NOTICE 'stale_processing_draft_jobs_over_15m: %', stale_processing;
    END IF;
    SELECT count(*) INTO failed_jobs FROM sales_ai_draft_jobs
    WHERE status = 'FAILED';
    RAISE NOTICE 'failed_draft_jobs: %', failed_jobs;
END $$;

-- Uncertain sends always need manual, audited resolution; the
-- scheduler never retries them automatically.
DO $$
DECLARE
    uncertain INTEGER;
BEGIN
    IF to_regclass('public.sales_messages') IS NULL THEN
        RAISE NOTICE 'send_uncertain_messages: n/a (no sales_messages)';
        RETURN;
    END IF;
    SELECT count(*) INTO uncertain FROM sales_messages
    WHERE status = 'SEND_UNCERTAIN';
    RAISE NOTICE 'send_uncertain_messages: %', uncertain;
END $$;
