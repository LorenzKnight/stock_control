<?php

namespace App\AiSales;

/**
 * Controlled inbound synchronization failure.
 *
 * The category is a stable, allowlisted code that is
 * safe to persist in sales_mailbox_sync_state.last_error
 * and to expose in scheduler stats. Raw IMAP, database
 * or provider messages are never stored in it.
 */
class SalesInboundSyncException
    extends \RuntimeException
{
    /** @var array<int,string> */
    public const CATEGORIES = [
        'invalid_uidvalidity',
        'invalid_uidnext',
        'uidvalidity_changed',
        'sync_state_missing',
        'sync_state_invalid',
        'mailbox_status_failed',
        'fetch_failed',
        'fetch_order_invalid',
        'incomplete_fetch',
        'event_persistence_failed',
        'historical_persistence_failed',
        'event_processing_failed',
        'sync_failed'
    ];

    public readonly string $category;

    public function __construct(string $category)
    {
        $this->category = in_array(
            $category,
            self::CATEGORIES,
            true
        ) ? $category : 'sync_failed';

        parent::__construct(
            'Inbound synchronization failed ('
            . $this->category . ').'
        );
    }

    public static function categoryOf(
        \Throwable $e,
        string $fallback = 'sync_failed'
    ): string {
        if ($e instanceof self) {
            return $e->category;
        }

        return in_array(
            $fallback,
            self::CATEGORIES,
            true
        ) ? $fallback : 'sync_failed';
    }
}
