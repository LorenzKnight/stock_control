-- Phase 5B: manual and template reply drafts.
-- Additive only. Existing drafts keep their history; the
-- one-draft-per-inbound guarantee becomes one *active*
-- (non-discarded) draft per inbound message so an operator
-- can create a new draft after discarding the previous one.

ALTER TABLE sales_messages
    ADD COLUMN IF NOT EXISTS reply_generation_method VARCHAR(20) NULL
        CHECK (
            reply_generation_method IS NULL
            OR reply_generation_method IN ('AI', 'MANUAL', 'TEMPLATE')
        ),
    ADD COLUMN IF NOT EXISTS reply_template_key VARCHAR(60) NULL,
    ADD COLUMN IF NOT EXISTS reply_language VARCHAR(10) NULL
        CHECK (
            reply_language IS NULL
            OR reply_language IN ('es', 'en', 'sv')
        );

-- Backfill only unambiguous existing reply drafts. Legacy
-- rows without a clear origin stay NULL (unknown), never
-- relabeled as manual or AI without evidence.
UPDATE sales_messages
SET reply_generation_method = 'AI'
WHERE reply_generation_method IS NULL
  AND source_inbound_message_id IS NOT NULL
  AND ai_generated = TRUE;

UPDATE sales_messages
SET reply_generation_method = 'MANUAL'
WHERE reply_generation_method IS NULL
  AND source_inbound_message_id IS NOT NULL
  AND sender_type = 'USER'
  AND COALESCE(ai_generated, FALSE) = FALSE;

DROP INDEX IF EXISTS idx_sales_messages_source_inbound_unique;

CREATE UNIQUE INDEX IF NOT EXISTS
    idx_sales_messages_source_inbound_active_unique
ON sales_messages (source_inbound_message_id)
WHERE source_inbound_message_id IS NOT NULL
  AND status <> 'DISCARDED';
