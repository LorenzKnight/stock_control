-- Migration: 001_ai_sales_p1
-- Description: AI Sales P1 database schema upgrade.

-- Sales message source and email delivery integrity.

ALTER TABLE sales_messages
	ADD COLUMN IF NOT EXISTS source_inbound_message_id INTEGER
		REFERENCES sales_messages(sales_message_id)
		ON DELETE SET NULL,
	ADD COLUMN IF NOT EXISTS in_reply_to_provider_message_id VARCHAR(500),
	ADD COLUMN IF NOT EXISTS email_references TEXT,
	ADD COLUMN IF NOT EXISTS send_claimed_at TIMESTAMP,
	ADD COLUMN IF NOT EXISTS send_claim_token VARCHAR(64),
	ADD COLUMN IF NOT EXISTS send_error TEXT,
	ADD COLUMN IF NOT EXISTS send_resolved_by_user_id INTEGER
		REFERENCES users(user_id)
		ON DELETE SET NULL,
	ADD COLUMN IF NOT EXISTS send_resolved_at TIMESTAMP,
	ADD COLUMN IF NOT EXISTS send_resolution_evidence TEXT,
	ADD COLUMN IF NOT EXISTS send_attempt_history TEXT,
	ADD COLUMN IF NOT EXISTS post_send_pending BOOLEAN NOT NULL DEFAULT FALSE,
	ADD COLUMN IF NOT EXISTS send_attempt_started_at TIMESTAMP,
	ADD COLUMN IF NOT EXISTS smtp_accepted_at TIMESTAMP;


-- Prevent duplicate messages and drafts.

CREATE UNIQUE INDEX IF NOT EXISTS
	idx_sales_messages_provider_message_id_unique
ON sales_messages (provider_message_id)
WHERE provider_message_id IS NOT NULL;

CREATE UNIQUE INDEX IF NOT EXISTS
	idx_sales_messages_provider_message_unique
ON sales_messages (
	trim(both '<>' from provider_message_id)
)
WHERE provider_message_id IS NOT NULL;

CREATE UNIQUE INDEX IF NOT EXISTS
	idx_sales_messages_source_inbound_unique
ON sales_messages (source_inbound_message_id)
WHERE source_inbound_message_id IS NOT NULL;


-- Automatic AI draft generation jobs.

CREATE TABLE IF NOT EXISTS sales_ai_draft_jobs (
	source_inbound_message_id INTEGER PRIMARY KEY
		REFERENCES sales_messages(sales_message_id)
		ON DELETE CASCADE,

	status VARCHAR(20) NOT NULL DEFAULT 'PENDING',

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


-- Upgrade existing draft job tables.

ALTER TABLE sales_ai_draft_jobs
	ADD COLUMN IF NOT EXISTS claimed_at TIMESTAMP,
	ADD COLUMN IF NOT EXISTS claim_token VARCHAR(64);

ALTER TABLE sales_ai_draft_jobs
	DROP CONSTRAINT IF EXISTS sales_ai_draft_jobs_status_check;

ALTER TABLE sales_ai_draft_jobs
	ADD CONSTRAINT sales_ai_draft_jobs_status_check
	CHECK (
		status IN (
			'PENDING',
			'PROCESSING',
			'COMPLETED',
			'FAILED'
		)
	);


-- Draft job processing indexes.

CREATE INDEX IF NOT EXISTS
	idx_sales_ai_draft_jobs_pending
ON sales_ai_draft_jobs (next_attempt_at)
WHERE status = 'PENDING';

CREATE INDEX IF NOT EXISTS
	idx_sales_ai_draft_jobs_processing
ON sales_ai_draft_jobs (claimed_at)
WHERE status = 'PROCESSING';


-- Message read status per administrator.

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

CREATE INDEX IF NOT EXISTS idx_sales_message_reads_user
ON sales_message_reads (user_id);