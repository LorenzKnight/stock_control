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
     * uidnext is null when the provider did not report
     * a valid (positive) boundary; callers must fail
     * closed if a bootstrap boundary is required.
     *
     * @return array{uidvalidity:int,uidnext:?int,exists:int}
     */
    public function status(): array;

    /**
     * Fetch up to $limit messages with UID greater than
     * $afterUid, in strictly ascending UID order,
     * leaving them unread where the provider supports
     * it.
     *
     * $expectedUidvalidity is the namespace the caller
     * persisted its cursor under. Implementations must
     * verify the folder still belongs to that namespace
     * before and after retrieval (including after any
     * reconnect) and throw SalesInboundSyncException
     * with category uidvalidity_changed instead of
     * returning messages from another namespace.
     *
     * Retrieval must be complete for the selected UID
     * window: if any selected message cannot be
     * retrieved, throw (category incomplete_fetch)
     * rather than returning a subset, so the caller can
     * never advance its cursor past an unretrieved UID.
     * UID ordering and the limit must be applied to the
     * UID list before message retrieval, not only to
     * the retrieved messages.
     *
     * @return array<int,array<string,mixed>>
     */
    public function fetchAfterUid(
        int $afterUid,
        int $limit,
        int $expectedUidvalidity
    ): array;

    public function disconnect(): void;
}
