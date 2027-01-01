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
        ),
    ADD COLUMN IF NOT EXISTS reply_recipient_contact_id
        INTEGER NULL
        REFERENCES sales_contacts(sales_contact_id)
        ON DELETE SET NULL,
    ADD COLUMN IF NOT EXISTS reply_recipient_email
        VARCHAR(320) NULL;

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

-- Backfill the recipient snapshot for existing reply
-- drafts from the exact conversation contact (never the
-- lead primary). Drafts whose conversation has no
-- contact keep a NULL snapshot and are blocked
-- fail-closed at edit/approval/send; the operator must
-- discard and recreate them once the conversation
-- recipient is established. No snapshot is fabricated
-- from mutable lead data.
UPDATE sales_messages m
SET reply_recipient_contact_id = conv.sales_contact_id,
    reply_recipient_email = lower(trim(c.email))
FROM sales_conversations conv
JOIN sales_contacts c
  ON c.sales_contact_id = conv.sales_contact_id
WHERE m.conversation_id = conv.conversation_id
  AND m.source_inbound_message_id IS NOT NULL
  AND m.reply_recipient_contact_id IS NULL
  AND conv.sales_contact_id IS NOT NULL
  AND trim(COALESCE(c.email, '')) <> '';
