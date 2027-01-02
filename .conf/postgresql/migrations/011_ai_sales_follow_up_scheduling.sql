-- Phase 5C-1: deterministic commercial follow-up
-- scheduling. Additive only; migrations 001-010 are
-- untouched and no historical conversation is enrolled
-- by this migration (no backfill of jobs or drafts).
--
-- The existing outreach job queue is extended instead of
-- creating a parallel queue:
--   kind FOLLOW_UP, sequence_step, anchor_message_id,
--   recipient_email snapshot, due_at (when the follow-up
--   becomes due, separate from next_attempt_at retry
--   backoff), cancellation audit columns.
-- Job lifecycle for FOLLOW_UP reuses the queue states:
--   SCHEDULED  waiting for due_at
--   PENDING    due, waiting for a worker claim
--   PROCESSING claimed by a worker (fenced)
--   COMPLETED  deterministic draft prepared
--              (PENDING_APPROVAL, never auto-approved)
--   CANCELLED  invalidated, with cancellation_reason
--   FAILED     bounded retries exhausted
-- user_id becomes nullable so the system can schedule
-- the next follow-up after a confirmed send without
-- fabricating an operator; manual scheduling records
-- the operator in user_id.

ALTER TABLE sales_messages
    DROP CONSTRAINT IF EXISTS
        sales_messages_outreach_kind_check;

ALTER TABLE sales_messages
    ADD CONSTRAINT sales_messages_outreach_kind_check
        CHECK (
            outreach_kind IS NULL
            OR outreach_kind IN ('INITIAL', 'FOLLOW_UP')
        ),
    ADD COLUMN IF NOT EXISTS follow_up_step INTEGER NULL
        CHECK (
            follow_up_step IS NULL OR follow_up_step >= 1
        ),
    ADD COLUMN IF NOT EXISTS follow_up_anchor_message_id
        INTEGER NULL
        REFERENCES sales_messages(sales_message_id)
        ON DELETE SET NULL,
    ADD COLUMN IF NOT EXISTS follow_up_recipient_email
        VARCHAR(320) NULL,
    -- Terminal cancellation/discard audit on the draft
    -- itself: a cancelled prepared follow-up becomes
    -- DISCARDED (the existing terminal draft state, so
    -- the partial unique indexes above free the step for
    -- an explicit re-schedule) and keeps its reason here
    -- as well as on the cancelled job. Sent/uncertain
    -- drafts are never moved to this state.
    ADD COLUMN IF NOT EXISTS follow_up_terminal_reason
        VARCHAR(100) NULL,
    ADD COLUMN IF NOT EXISTS follow_up_terminal_at
        TIMESTAMPTZ NULL;

ALTER TABLE sales_messages
    DROP CONSTRAINT IF EXISTS
        sales_messages_follow_up_terminal_shape;

ALTER TABLE sales_messages
    ADD CONSTRAINT
        sales_messages_follow_up_terminal_shape
        CHECK (
            follow_up_terminal_reason IS NULL
            OR status = 'DISCARDED'
        );

-- One non-discarded follow-up draft per sequence step
-- and conversation, and per exact anchor message. A
-- sent follow-up is non-discarded forever, so its step
-- can never be prepared or sent a second time; only an
-- unsent cancelled/discarded draft frees the step.
CREATE UNIQUE INDEX IF NOT EXISTS
    idx_sales_messages_follow_up_step_unique
ON sales_messages (conversation_id, follow_up_step)
WHERE outreach_kind = 'FOLLOW_UP'
  AND status <> 'DISCARDED';

CREATE UNIQUE INDEX IF NOT EXISTS
    idx_sales_messages_follow_up_anchor_unique
ON sales_messages (
    follow_up_anchor_message_id, follow_up_step
)
WHERE outreach_kind = 'FOLLOW_UP'
  AND status <> 'DISCARDED'
  AND follow_up_anchor_message_id IS NOT NULL;

ALTER TABLE sales_outreach_jobs
    ALTER COLUMN user_id DROP NOT NULL;

ALTER TABLE sales_outreach_jobs
    DROP CONSTRAINT IF EXISTS
        sales_outreach_jobs_kind_check;

ALTER TABLE sales_outreach_jobs
    DROP CONSTRAINT IF EXISTS
        sales_outreach_jobs_status_check;

ALTER TABLE sales_outreach_jobs
    ADD CONSTRAINT sales_outreach_jobs_kind_check
        CHECK (kind IN ('INITIAL', 'REGENERATE', 'FOLLOW_UP')),
    ADD CONSTRAINT sales_outreach_jobs_status_check
        CHECK (status IN (
            'SCHEDULED', 'PENDING', 'PROCESSING',
            'COMPLETED', 'CANCELLED', 'FAILED'
        )),
    ADD COLUMN IF NOT EXISTS sequence_step INTEGER NULL
        CHECK (
            sequence_step IS NULL OR sequence_step >= 1
        ),
    ADD COLUMN IF NOT EXISTS anchor_message_id INTEGER NULL
        REFERENCES sales_messages(sales_message_id)
        ON DELETE SET NULL,
    ADD COLUMN IF NOT EXISTS recipient_email
        VARCHAR(320) NULL,
    ADD COLUMN IF NOT EXISTS due_at TIMESTAMPTZ NULL,
    ADD COLUMN IF NOT EXISTS cancelled_at TIMESTAMPTZ NULL,
    ADD COLUMN IF NOT EXISTS cancellation_reason
        VARCHAR(100) NULL;

-- A follow-up job always carries its exact identity:
-- step, anchor outbound message, recipient snapshot and
-- due date. A cancelled job always carries its reason.
ALTER TABLE sales_outreach_jobs
    DROP CONSTRAINT IF EXISTS
        sales_outreach_jobs_follow_up_shape;

ALTER TABLE sales_outreach_jobs
    DROP CONSTRAINT IF EXISTS
        sales_outreach_jobs_cancelled_reason;

ALTER TABLE sales_outreach_jobs
    ADD CONSTRAINT sales_outreach_jobs_follow_up_shape
        CHECK (
            kind <> 'FOLLOW_UP'
            OR (
                sequence_step IS NOT NULL
                AND anchor_message_id IS NOT NULL
                AND recipient_email IS NOT NULL
                AND due_at IS NOT NULL
            )
        ),
    ADD CONSTRAINT sales_outreach_jobs_cancelled_reason
        CHECK (
            status <> 'CANCELLED'
            OR cancellation_reason IS NOT NULL
        );

-- One live (or draft-prepared) follow-up per sequence
-- step and conversation. Cancelled/failed jobs stay as
-- audit history and do not block an operator reschedule
-- that revalidates eligibility from scratch.
CREATE UNIQUE INDEX IF NOT EXISTS
    idx_sales_outreach_jobs_follow_up_step_unique
ON sales_outreach_jobs (conversation_id, sequence_step)
WHERE kind = 'FOLLOW_UP'
  AND status IN (
      'SCHEDULED', 'PENDING', 'PROCESSING', 'COMPLETED'
  );

-- Deterministic request identity for system-scheduled
-- follow-ups (user_id NULL makes the composite unique
-- inapplicable), so concurrent schedulers cannot create
-- two jobs for the same sequence step.
CREATE UNIQUE INDEX IF NOT EXISTS
    idx_sales_outreach_jobs_follow_up_request_unique
ON sales_outreach_jobs (request_key)
WHERE kind = 'FOLLOW_UP'
  AND status IN (
      'SCHEDULED', 'PENDING', 'PROCESSING', 'COMPLETED'
  );

CREATE INDEX IF NOT EXISTS
    idx_sales_outreach_jobs_follow_up_due
ON sales_outreach_jobs (due_at)
WHERE kind = 'FOLLOW_UP' AND status = 'SCHEDULED';

CREATE INDEX IF NOT EXISTS
    idx_sales_outreach_jobs_follow_up_conversation
ON sales_outreach_jobs (conversation_id, sequence_step)
WHERE kind = 'FOLLOW_UP';
