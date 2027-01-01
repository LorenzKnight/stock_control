<?php

namespace App\AiSales;

/**
 * Read-only inbound mailbox boundary for Phase 5A-1
 * reliable synchronization.
 *
 * Implementations must never delete, move, expunge or
 * mark messages as read. Fetching is UID based and
 * ascending; UIDs are not assumed contiguous.
 *
 * Message shape returned by fetchAfterUid():
 * array{
 *   uid:int, message_id:?string, in_reply_to:?string,
 *   references:?string, from_email:?string,
 *   to_email:?string, subject:?string,
 *   email_date_at:?string, headers:array<string,string>,
 *   body_text:string, body_html:string
 * }
 */
interface SalesInboundMailbox
{
    /** Stable mailbox identity (never credentials). */
    public function mailboxKey(): string;

    public function folder(): string;

    /**
     * Folder status without fetching messages.
     *
     * @return array{uidvalidity:int,uidnext:?int,exists:int}
     */
    public function status(): array;

    /**
     * Fetch up to $limit messages with UID greater than
     * $afterUid, in ascending UID order, leaving them
     * unread where the provider supports it.
     *
     * @return array<int,array<string,mixed>>
     */
    public function fetchAfterUid(
        int $afterUid,
        int $limit
    ): array;

    public function disconnect(): void;
}
