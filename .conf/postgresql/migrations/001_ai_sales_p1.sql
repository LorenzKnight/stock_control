-- Migration: 001_ai_sales_p1
-- Description: AI Sales P1 final schema (production readiness, PR G).
--
-- Origin: feature/database-migrations commit
-- 232e3247d3be081b0ec2e11bf5b3cce2e971184e, completed against the
-- final AI Sales schema of feature/ai-sales-p1-completion
-- (dedf6d542a7ecee6f1389b759b74676a7d3e6dba) and
-- .conf/postgresql/postgresql-dump.sql.
--
-- Safe starting points (all inside the runner transaction; any
-- failure rolls the whole migration back):
--   a) production without the AI Sales tables (only core tables
--      such as users must exist);
--   b) AI Sales P0 tables without the P1 columns/indexes/jobs;
--   c) a database already initialized from postgresql-dump.sql
--      (every statement below is then a no-op);
--   d) a partially upgraded database (IF NOT EXISTS throughout).
--
-- This migration is additive only: it never drops tables or
-- columns and never rewrites existing rows. Duplicate data that
-- would violate the new unique indexes aborts the migration in
-- the preflight section with counts only; resolve duplicates
-- manually (see docs/ai-sales-production-readiness.md) and rerun.
-- There is no down migration: rollback is code rollback (the
-- schema is backward compatible) or restore from backup.

CREATE TABLE IF NOT EXISTS sales_companies (
	sales_company_id SERIAL PRIMARY KEY,
	company_name VARCHAR(255) NOT NULL,
	website VARCHAR(500) NULL,
	domain VARCHAR(255) NULL,
	market VARCHAR(20) NULL, -- LATAM | SWEDEN | OTHER
	country VARCHAR(100) NULL,
	country_code VARCHAR(10) NULL,
	city VARCHAR(150) NULL,
	industry VARCHAR(150) NULL,
	language VARCHAR(10) NULL,
	description TEXT NULL,
	source VARCHAR(100) NULL, -- AI | MANUAL | WEB | LINKEDIN | OTHER
	source_url TEXT NULL,
	ai_researched BOOLEAN DEFAULT FALSE,
	research_status VARCHAR(20) DEFAULT 'PENDING', -- PENDING | RESEARCHING | COMPLETED | FAILED
	research_summary TEXT NULL,
	research_inventory_context TEXT NULL,
	research_sources TEXT NULL,
	researched_at TIMESTAMP NULL,
	qualification_status VARCHAR(20) DEFAULT 'PENDING', -- PENDING | QUALIFYING | COMPLETED | FAILED
	qualification_score INTEGER NULL, -- 0 - 100
	qualification_level VARCHAR(20) NULL, -- LOW | MEDIUM | HIGH
	qualification_reason TEXT NULL,
	qualified_at TIMESTAMP NULL,
	contact_search_status VARCHAR(20) DEFAULT 'PENDING', -- PENDING | SEARCHING | COMPLETED | NOT_FOUND | FAILED | SKIPPED
	contact_searched_at TIMESTAMP NULL,
	created_by INTEGER NULL,
	created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
	updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);


-- Contacts found inside potential client companies
CREATE TABLE IF NOT EXISTS sales_contacts (
	sales_contact_id SERIAL PRIMARY KEY,
	sales_company_id INTEGER NOT NULL,
	first_name VARCHAR(150) NULL,
	last_name VARCHAR(150) NULL,
	job_title VARCHAR(255) NULL,
	email VARCHAR(255) NULL,
	phone VARCHAR(100) NULL,
	linkedin_url TEXT NULL,
	source_url TEXT NULL,
	source_type VARCHAR(30) NULL,
	language VARCHAR(10) NULL,
	is_primary BOOLEAN DEFAULT FALSE,
	do_not_contact BOOLEAN DEFAULT FALSE,
	created_by INTEGER NULL,
	created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
	updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
	CONSTRAINT fk_sales_contact_company
		FOREIGN KEY (sales_company_id) REFERENCES sales_companies(sales_company_id)
		ON DELETE CASCADE
);


-- Potential clients and sales pipeline
CREATE TABLE IF NOT EXISTS sales_leads (
	sales_lead_id SERIAL PRIMARY KEY,
	sales_company_id INTEGER NOT NULL,
	primary_contact_id INTEGER NULL,
	market VARCHAR(20) NULL, -- LATAM | SWEDEN | OTHER
	country VARCHAR(100) NULL,
	language VARCHAR(10) NULL,
	stage VARCHAR(30) DEFAULT 'NEW', -- NEW | RESEARCHING | CONTACTED | REPLIED | INTERESTED | DEMO | NEGOTIATION | WON | LOST
	score INTEGER DEFAULT 0, -- 0 - 100
	score_reason TEXT NULL,
	source VARCHAR(100) NULL,
	next_action VARCHAR(255) NULL,
	next_action_at TIMESTAMP NULL,
	last_contact_at TIMESTAMP NULL,
	notes TEXT NULL,
	ai_summary TEXT NULL,
	created_by INTEGER NULL,
	created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
	updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
	CONSTRAINT fk_sales_lead_company
		FOREIGN KEY (sales_company_id) REFERENCES sales_companies(sales_company_id)
		ON DELETE CASCADE,
	CONSTRAINT fk_sales_lead_contact
		FOREIGN KEY (primary_contact_id) REFERENCES sales_contacts(sales_contact_id)
		ON DELETE SET NULL
);


-- Conversations with potential clients
CREATE TABLE IF NOT EXISTS sales_conversations (
	conversation_id SERIAL PRIMARY KEY,
	sales_lead_id INTEGER NOT NULL,
	sales_contact_id INTEGER NULL,
	channel VARCHAR(30) DEFAULT 'EMAIL', -- EMAIL | LINKEDIN | WHATSAPP | PHONE | OTHER
	subject VARCHAR(500) NULL,
	external_thread_id VARCHAR(500) NULL,
	status VARCHAR(30) DEFAULT 'OPEN', -- OPEN | WAITING_REPLY | CLOSED
	started_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
	last_message_at TIMESTAMP NULL,
	created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
	updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
	CONSTRAINT fk_sales_conversation_lead
		FOREIGN KEY (sales_lead_id) REFERENCES sales_leads(sales_lead_id)
		ON DELETE CASCADE,
	CONSTRAINT fk_sales_conversation_contact
		FOREIGN KEY (sales_contact_id) REFERENCES sales_contacts(sales_contact_id)
		ON DELETE SET NULL
);


-- Messages sent and received
CREATE TABLE IF NOT EXISTS sales_messages (
	sales_message_id SERIAL PRIMARY KEY,
	conversation_id INTEGER NOT NULL,
	direction VARCHAR(20) NOT NULL, -- INBOUND | OUTBOUND
	sender_type VARCHAR(20) NOT NULL, -- AI | USER | CONTACT | SYSTEM
	subject VARCHAR(500) NULL,
	message TEXT NOT NULL,
	provider_message_id VARCHAR(500) NULL,
	in_reply_to_provider_message_id VARCHAR(500) NULL,
	email_references TEXT NULL,
	send_claimed_at TIMESTAMP NULL,
	send_claim_token VARCHAR(64) NULL,
	send_error TEXT NULL,
	send_resolved_by_user_id INTEGER NULL
		REFERENCES users(user_id) ON DELETE SET NULL,
	send_resolved_at TIMESTAMP NULL,
	send_resolution_evidence TEXT NULL,
	send_attempt_history TEXT NULL,
	post_send_pending BOOLEAN NOT NULL DEFAULT FALSE,
	send_attempt_started_at TIMESTAMP NULL,
	smtp_accepted_at TIMESTAMP NULL,
	source_inbound_message_id INTEGER NULL
		REFERENCES sales_messages(sales_message_id)
		ON DELETE SET NULL,
	status VARCHAR(30) DEFAULT 'DRAFT', -- DRAFT | PENDING_APPROVAL | APPROVED | SENDING | SEND_UNCERTAIN | SENT | DELIVERED | RECEIVED | FAILED
	ai_generated BOOLEAN DEFAULT FALSE,
	ai_model VARCHAR(100) NULL,
	approved BOOLEAN DEFAULT FALSE,
	approved_by_user_id INTEGER NULL,
	approved_at TIMESTAMP NULL,
	sent_at TIMESTAMP NULL,
	received_at TIMESTAMP NULL,
	created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
	updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
	CONSTRAINT fk_sales_message_conversation
		FOREIGN KEY (conversation_id) REFERENCES sales_conversations(conversation_id)
		ON DELETE CASCADE,
	CONSTRAINT fk_sales_message_approved_user
		FOREIGN KEY (approved_by_user_id) REFERENCES users(user_id)
		ON DELETE SET NULL
);




-- AI SALES: Automatic AI draft generation jobs
CREATE TABLE IF NOT EXISTS sales_ai_draft_jobs (
    source_inbound_message_id INTEGER PRIMARY KEY
        REFERENCES sales_messages(sales_message_id)
        ON DELETE CASCADE,

    status VARCHAR(20) NOT NULL DEFAULT 'PENDING'
        CHECK (
            status IN (
                'PENDING', 'PROCESSING',
                'COMPLETED', 'FAILED'
            )
        ),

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
        DEFAULT CURRENT_TIMESTAMP
);




-- Complete activity history for every lead
CREATE TABLE IF NOT EXISTS sales_activities (
	activity_id SERIAL PRIMARY KEY,
	sales_lead_id INTEGER NOT NULL,
	activity_type VARCHAR(100) NOT NULL, -- lead_created | research | message_generated | email_sent | reply_received | stage_changed | etc.
	description TEXT NULL,
	metadata JSONB NULL,
	created_by_type VARCHAR(20) DEFAULT 'SYSTEM', -- USER | AI | SYSTEM
	created_by_user_id INTEGER NULL,
	created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
	CONSTRAINT fk_sales_activity_lead
		FOREIGN KEY (sales_lead_id) REFERENCES sales_leads(sales_lead_id)
		ON DELETE CASCADE,
	CONSTRAINT fk_sales_activity_user
		FOREIGN KEY (created_by_user_id) REFERENCES users(user_id)
		ON DELETE SET NULL
);


-- AI SALES MODULE INDEXES

-- Prevent duplicate AI Sales email messages

-- Prevent multiple AI drafts for the same inbound message.



-- AI SALES MODULE: Message read status per administrator
CREATE TABLE IF NOT EXISTS sales_message_reads (
    sales_message_id INTEGER NOT NULL
        REFERENCES sales_messages(sales_message_id)
        ON DELETE CASCADE,

    user_id INTEGER NOT NULL
        REFERENCES users(user_id)
        ON DELETE CASCADE,

    read_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (sales_message_id, user_id)
);

-- ------------------------------------------------------------------
-- Upgrade existing AI Sales tables: add every final-schema column
-- that an older table may be missing. CREATE TABLE IF NOT EXISTS
-- above does not add columns to existing tables.
-- Core NOT NULL columns without defaults (company_name,
-- conversation_id, direction, sender_type, message, ...) are not
-- re-added here; the preflight section verifies they exist.
-- ------------------------------------------------------------------

ALTER TABLE sales_companies
	ADD COLUMN IF NOT EXISTS website VARCHAR(500),
	ADD COLUMN IF NOT EXISTS domain VARCHAR(255),
	ADD COLUMN IF NOT EXISTS market VARCHAR(20),
	ADD COLUMN IF NOT EXISTS country VARCHAR(100),
	ADD COLUMN IF NOT EXISTS country_code VARCHAR(10),
	ADD COLUMN IF NOT EXISTS city VARCHAR(150),
	ADD COLUMN IF NOT EXISTS industry VARCHAR(150),
	ADD COLUMN IF NOT EXISTS language VARCHAR(10),
	ADD COLUMN IF NOT EXISTS description TEXT,
	ADD COLUMN IF NOT EXISTS source VARCHAR(100),
	ADD COLUMN IF NOT EXISTS source_url TEXT,
	ADD COLUMN IF NOT EXISTS ai_researched BOOLEAN DEFAULT FALSE,
	ADD COLUMN IF NOT EXISTS research_status VARCHAR(20) DEFAULT 'PENDING',
	ADD COLUMN IF NOT EXISTS research_summary TEXT,
	ADD COLUMN IF NOT EXISTS research_inventory_context TEXT,
	ADD COLUMN IF NOT EXISTS research_sources TEXT,
	ADD COLUMN IF NOT EXISTS researched_at TIMESTAMP,
	ADD COLUMN IF NOT EXISTS qualification_status VARCHAR(20) DEFAULT 'PENDING',
	ADD COLUMN IF NOT EXISTS qualification_score INTEGER,
	ADD COLUMN IF NOT EXISTS qualification_level VARCHAR(20),
	ADD COLUMN IF NOT EXISTS qualification_reason TEXT,
	ADD COLUMN IF NOT EXISTS qualified_at TIMESTAMP,
	ADD COLUMN IF NOT EXISTS contact_search_status VARCHAR(20) DEFAULT 'PENDING',
	ADD COLUMN IF NOT EXISTS contact_searched_at TIMESTAMP,
	ADD COLUMN IF NOT EXISTS created_by INTEGER,
	ADD COLUMN IF NOT EXISTS created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
	ADD COLUMN IF NOT EXISTS updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP;

ALTER TABLE sales_contacts
	ADD COLUMN IF NOT EXISTS first_name VARCHAR(150),
	ADD COLUMN IF NOT EXISTS last_name VARCHAR(150),
	ADD COLUMN IF NOT EXISTS job_title VARCHAR(255),
	ADD COLUMN IF NOT EXISTS email VARCHAR(255),
	ADD COLUMN IF NOT EXISTS phone VARCHAR(100),
	ADD COLUMN IF NOT EXISTS linkedin_url TEXT,
	ADD COLUMN IF NOT EXISTS source_url TEXT,
	ADD COLUMN IF NOT EXISTS source_type VARCHAR(30),
	ADD COLUMN IF NOT EXISTS language VARCHAR(10),
	ADD COLUMN IF NOT EXISTS is_primary BOOLEAN DEFAULT FALSE,
	ADD COLUMN IF NOT EXISTS do_not_contact BOOLEAN DEFAULT FALSE,
	ADD COLUMN IF NOT EXISTS created_by INTEGER,
	ADD COLUMN IF NOT EXISTS created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
	ADD COLUMN IF NOT EXISTS updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP;

ALTER TABLE sales_leads
	ADD COLUMN IF NOT EXISTS primary_contact_id INTEGER
		REFERENCES sales_contacts(sales_contact_id) ON DELETE SET NULL,
	ADD COLUMN IF NOT EXISTS market VARCHAR(20),
	ADD COLUMN IF NOT EXISTS country VARCHAR(100),
	ADD COLUMN IF NOT EXISTS language VARCHAR(10),
	ADD COLUMN IF NOT EXISTS stage VARCHAR(30) DEFAULT 'NEW',
	ADD COLUMN IF NOT EXISTS score INTEGER DEFAULT 0,
	ADD COLUMN IF NOT EXISTS score_reason TEXT,
	ADD COLUMN IF NOT EXISTS source VARCHAR(100),
	ADD COLUMN IF NOT EXISTS next_action VARCHAR(255),
	ADD COLUMN IF NOT EXISTS next_action_at TIMESTAMP,
	ADD COLUMN IF NOT EXISTS last_contact_at TIMESTAMP,
	ADD COLUMN IF NOT EXISTS notes TEXT,
	ADD COLUMN IF NOT EXISTS ai_summary TEXT,
	ADD COLUMN IF NOT EXISTS created_by INTEGER,
	ADD COLUMN IF NOT EXISTS created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
	ADD COLUMN IF NOT EXISTS updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP;

ALTER TABLE sales_conversations
	ADD COLUMN IF NOT EXISTS sales_contact_id INTEGER
		REFERENCES sales_contacts(sales_contact_id) ON DELETE SET NULL,
	ADD COLUMN IF NOT EXISTS channel VARCHAR(30) DEFAULT 'EMAIL',
	ADD COLUMN IF NOT EXISTS subject VARCHAR(500),
	ADD COLUMN IF NOT EXISTS external_thread_id VARCHAR(500),
	ADD COLUMN IF NOT EXISTS status VARCHAR(30) DEFAULT 'OPEN',
	ADD COLUMN IF NOT EXISTS started_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
	ADD COLUMN IF NOT EXISTS last_message_at TIMESTAMP,
	ADD COLUMN IF NOT EXISTS created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
	ADD COLUMN IF NOT EXISTS updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP;

-- P1 message integrity columns (threading, atomic send claim,
-- uncertain-send resolution, post-send reconciliation).
ALTER TABLE sales_messages
	ADD COLUMN IF NOT EXISTS provider_message_id VARCHAR(500),
	ADD COLUMN IF NOT EXISTS in_reply_to_provider_message_id VARCHAR(500),
	ADD COLUMN IF NOT EXISTS email_references TEXT,
	ADD COLUMN IF NOT EXISTS send_claimed_at TIMESTAMP,
	ADD COLUMN IF NOT EXISTS send_claim_token VARCHAR(64),
	ADD COLUMN IF NOT EXISTS send_error TEXT,
	ADD COLUMN IF NOT EXISTS send_resolved_by_user_id INTEGER
		REFERENCES users(user_id) ON DELETE SET NULL,
	ADD COLUMN IF NOT EXISTS send_resolved_at TIMESTAMP,
	ADD COLUMN IF NOT EXISTS send_resolution_evidence TEXT,
	ADD COLUMN IF NOT EXISTS send_attempt_history TEXT,
	ADD COLUMN IF NOT EXISTS post_send_pending BOOLEAN NOT NULL DEFAULT FALSE,
	ADD COLUMN IF NOT EXISTS send_attempt_started_at TIMESTAMP,
	ADD COLUMN IF NOT EXISTS smtp_accepted_at TIMESTAMP,
	ADD COLUMN IF NOT EXISTS source_inbound_message_id INTEGER
		REFERENCES sales_messages(sales_message_id) ON DELETE SET NULL,
	ADD COLUMN IF NOT EXISTS status VARCHAR(30) DEFAULT 'DRAFT',
	ADD COLUMN IF NOT EXISTS ai_generated BOOLEAN DEFAULT FALSE,
	ADD COLUMN IF NOT EXISTS ai_model VARCHAR(100),
	ADD COLUMN IF NOT EXISTS approved BOOLEAN DEFAULT FALSE,
	ADD COLUMN IF NOT EXISTS approved_by_user_id INTEGER
		REFERENCES users(user_id) ON DELETE SET NULL,
	ADD COLUMN IF NOT EXISTS approved_at TIMESTAMP,
	ADD COLUMN IF NOT EXISTS sent_at TIMESTAMP,
	ADD COLUMN IF NOT EXISTS received_at TIMESTAMP,
	ADD COLUMN IF NOT EXISTS created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
	ADD COLUMN IF NOT EXISTS updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP;

ALTER TABLE sales_ai_draft_jobs
	ADD COLUMN IF NOT EXISTS status VARCHAR(20) NOT NULL DEFAULT 'PENDING',
	ADD COLUMN IF NOT EXISTS attempts INTEGER NOT NULL DEFAULT 0,
	ADD COLUMN IF NOT EXISTS next_attempt_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
	ADD COLUMN IF NOT EXISTS claimed_at TIMESTAMP,
	ADD COLUMN IF NOT EXISTS claim_token VARCHAR(64),
	ADD COLUMN IF NOT EXISTS last_error TEXT,
	ADD COLUMN IF NOT EXISTS created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
	ADD COLUMN IF NOT EXISTS updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP;

ALTER TABLE sales_activities
	ADD COLUMN IF NOT EXISTS activity_type VARCHAR(100),
	ADD COLUMN IF NOT EXISTS description TEXT,
	ADD COLUMN IF NOT EXISTS metadata JSONB,
	ADD COLUMN IF NOT EXISTS created_by_type VARCHAR(20) DEFAULT 'SYSTEM',
	ADD COLUMN IF NOT EXISTS created_by_user_id INTEGER,
	ADD COLUMN IF NOT EXISTS created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP;

ALTER TABLE sales_message_reads
	ADD COLUMN IF NOT EXISTS read_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP;


-- ------------------------------------------------------------------
-- Preflight: fail with counts only (never message content) before
-- creating unique indexes or constraints, so duplicate or orphan
-- production data is resolved manually instead of being merged,
-- deleted or silently rewritten by the migration.
-- ------------------------------------------------------------------
DO $$
DECLARE
	missing TEXT;
	dup_provider INTEGER;
	dup_source INTEGER;
	invalid_jobs INTEGER;
	orphans INTEGER;
BEGIN
	SELECT string_agg(required.table_name || '.' || required.column_name, ', ')
	INTO missing
	FROM (VALUES
		('users', 'user_id'),
		('sales_companies', 'company_name'),
		('sales_contacts', 'sales_company_id'),
		('sales_leads', 'sales_company_id'),
		('sales_conversations', 'sales_lead_id'),
		('sales_messages', 'conversation_id'),
		('sales_messages', 'direction'),
		('sales_messages', 'sender_type'),
		('sales_messages', 'message'),
		('sales_activities', 'sales_lead_id')
	) AS required(table_name, column_name)
	WHERE NOT EXISTS (
		SELECT 1 FROM information_schema.columns c
		WHERE c.table_schema = 'public'
		  AND c.table_name = required.table_name
		  AND c.column_name = required.column_name
	);
	IF missing IS NOT NULL THEN
		RAISE EXCEPTION 'AI Sales migration preflight: missing core columns: %', missing;
	END IF;

	SELECT count(*) INTO dup_provider FROM (
		SELECT trim(both '<>' from provider_message_id) AS normalized
		FROM sales_messages
		WHERE provider_message_id IS NOT NULL
		GROUP BY normalized HAVING count(*) > 1
	) duplicates;
	IF dup_provider > 0 THEN
		RAISE EXCEPTION 'AI Sales migration preflight: % duplicated provider_message_id value(s) (normalized); resolve duplicates manually and rerun', dup_provider;
	END IF;

	SELECT count(*) INTO dup_source FROM (
		SELECT source_inbound_message_id
		FROM sales_messages
		WHERE source_inbound_message_id IS NOT NULL
		GROUP BY source_inbound_message_id HAVING count(*) > 1
	) duplicates;
	IF dup_source > 0 THEN
		RAISE EXCEPTION 'AI Sales migration preflight: % duplicated source_inbound_message_id value(s); resolve duplicates manually and rerun', dup_source;
	END IF;

	SELECT count(*) INTO invalid_jobs
	FROM sales_ai_draft_jobs
	WHERE status NOT IN ('PENDING', 'PROCESSING', 'COMPLETED', 'FAILED')
	   OR attempts < 0;
	IF invalid_jobs > 0 THEN
		RAISE EXCEPTION 'AI Sales migration preflight: % draft job(s) with invalid status/attempts; fix manually and rerun', invalid_jobs;
	END IF;

	SELECT
		(SELECT count(*) FROM sales_messages m
		 WHERE m.source_inbound_message_id IS NOT NULL
		   AND NOT EXISTS (SELECT 1 FROM sales_messages s
						   WHERE s.sales_message_id = m.source_inbound_message_id))
		+ (SELECT count(*) FROM sales_ai_draft_jobs j
		   WHERE NOT EXISTS (SELECT 1 FROM sales_messages s
						 WHERE s.sales_message_id = j.source_inbound_message_id))
		+ (SELECT count(*) FROM sales_message_reads r
		   WHERE NOT EXISTS (SELECT 1 FROM sales_messages s
						 WHERE s.sales_message_id = r.sales_message_id)
			  OR NOT EXISTS (SELECT 1 FROM users u
						 WHERE u.user_id = r.user_id))
	INTO orphans;
	IF orphans > 0 THEN
		RAISE EXCEPTION 'AI Sales migration preflight: % orphan AI Sales row(s); fix manually and rerun', orphans;
	END IF;
END $$;


-- ------------------------------------------------------------------
-- Constraints and indexes (identical names/definitions to
-- postgresql-dump.sql so fresh and migrated databases converge).
-- ------------------------------------------------------------------

ALTER TABLE sales_ai_draft_jobs
	DROP CONSTRAINT IF EXISTS sales_ai_draft_jobs_status_check;

ALTER TABLE sales_ai_draft_jobs
	ADD CONSTRAINT sales_ai_draft_jobs_status_check
	CHECK (status IN ('PENDING', 'PROCESSING', 'COMPLETED', 'FAILED'));

ALTER TABLE sales_ai_draft_jobs
	DROP CONSTRAINT IF EXISTS sales_ai_draft_jobs_attempts_check;

ALTER TABLE sales_ai_draft_jobs
	ADD CONSTRAINT sales_ai_draft_jobs_attempts_check
	CHECK (attempts >= 0);

CREATE UNIQUE INDEX IF NOT EXISTS
	idx_sales_messages_provider_message_unique
ON sales_messages (trim(both '<>' from provider_message_id))
WHERE provider_message_id IS NOT NULL;

CREATE UNIQUE INDEX IF NOT EXISTS
	idx_sales_messages_provider_message_id_unique
ON sales_messages (provider_message_id)
WHERE provider_message_id IS NOT NULL;

CREATE UNIQUE INDEX IF NOT EXISTS
	idx_sales_messages_source_inbound_unique
ON sales_messages (source_inbound_message_id)
WHERE source_inbound_message_id IS NOT NULL;

CREATE INDEX IF NOT EXISTS idx_sales_ai_draft_jobs_pending
ON sales_ai_draft_jobs (next_attempt_at)
WHERE status = 'PENDING';

CREATE INDEX IF NOT EXISTS idx_sales_ai_draft_jobs_processing
ON sales_ai_draft_jobs (claimed_at)
WHERE status = 'PROCESSING';

CREATE INDEX IF NOT EXISTS idx_sales_message_reads_user
ON sales_message_reads (user_id);
