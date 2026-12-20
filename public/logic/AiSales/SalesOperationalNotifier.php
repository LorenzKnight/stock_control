<?php
namespace App\AiSales;

/**
 * Post-commit operational notifications for AI Sales.
 *
 * Reuses the existing WebSocket bridge channel that
 * SalesMailboxProcessor already used for new inbound
 * messages (AI_SALES_WS_BRIDGE_URL + NOTIFY_TOKEN).
 * Payloads are minimal identifiers and whitelisted
 * status names only: never message bodies, subjects,
 * email addresses, errors, credentials or tokens.
 *
 * A notification is a best-effort refresh hint, never
 * part of the persisted operation: this class never
 * throws, so a bridge failure cannot roll back a
 * committed transition or duplicate a send/generation.
 * Callers must invoke it only after COMMIT (or after
 * an autocommit statement); as a second line of
 * defence, delivery is skipped while the shared
 * PostgreSQL connection is inside a transaction, so a
 * notification can never announce uncommitted state.
 */
class SalesOperationalNotifier
{
    public const TYPE_OPERATIONAL =
        'ai_sales.operational_status';
    public const TYPE_NEW_INBOUND =
        'ai_sales.new_inbound_message';

    private const KINDS = ['draft_job', 'send'];

    private const STATUSES = [
        'PENDING',
        'PROCESSING',
        'COMPLETED',
        'FAILED',
        'SENDING',
        'SEND_UNCERTAIN',
        'POST_SEND_PENDING',
        'SENT',
        'APPROVED'
    ];

    /** @var null|callable(array): void */
    private $sender;

    /**
     * @param null|callable(array): void $sender
     *        Injectable transport for tests; receives
     *        the exact payload array. Production uses
     *        the WebSocket bridge POST below.
     */
    public function __construct(?callable $sender = null)
    {
        $this->sender = $sender;
    }

    public function notifyOperationalStatus(
        int $conversationId,
        string $kind,
        string $status,
        ?int $messageId = null
    ): void {
        if (
            $conversationId <= 0 ||
            !in_array($kind, self::KINDS, true) ||
            !in_array($status, self::STATUSES, true)
        ) {
            return;
        }

        $payload = [
            'type' => self::TYPE_OPERATIONAL,
            'conversation_id' => $conversationId,
            'kind' => $kind,
            'status' => $status
        ];

        if ($messageId !== null && $messageId > 0) {
            $payload['message_id'] = $messageId;
        }

        $this->deliver($payload);
    }

    /**
     * Same payload the mailbox processor has always
     * sent, so existing realtimeClient behaviour for
     * unread dots and company refresh is unchanged.
     */
    public function notifyNewInboundMessage(): void
    {
        $this->deliver([
            'type' => self::TYPE_NEW_INBOUND,
            'message' => 'AI Sales inbox updated'
        ]);
    }

    private function deliver(array $payload): void
    {
        // Never announce state that is not committed
        // yet. Callers notify after COMMIT; if the
        // shared connection is still inside a
        // transaction, skip instead of leaking
        // pre-commit state to the UI.
        global $sql;

        if (
            $sql &&
            pg_transaction_status($sql) !==
                PGSQL_TRANSACTION_IDLE
        ) {
            error_log(
                '[AI Sales WS] Notification skipped: ' .
                'transaction not committed yet.'
            );
            return;
        }

        try {
            if ($this->sender !== null) {
                ($this->sender)($payload);
                return;
            }

            $this->sendViaBridge($payload);
        } catch (\Throwable $e) {
            // Best effort only: the persisted operation
            // stands, and the UI resyncs on reconnect
            // or on the next refresh. Log the category
            // only, never payloads or credentials.
            error_log(
                '[AI Sales WS] Notification failed (' .
                (new \ReflectionClass($e))
                    ->getShortName() . ').'
            );
        }
    }

    private function sendViaBridge(array $payload): void
    {
        $url = getenv('AI_SALES_WS_BRIDGE_URL');

        if (!$url) {
            return;
        }

        $body = json_encode(
            $payload,
            JSON_THROW_ON_ERROR
        );

        $headers = ['Content-Type: application/json'];

        $token = getenv('NOTIFY_TOKEN');

        if ($token !== false && $token !== '') {
            $headers[] = 'X-Notify-Token: ' . $token;
        }

        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => implode("\r\n", $headers),
                'content' => $body,
                'timeout' => 2,
                'ignore_errors' => true
            ]
        ]);

        $response = @file_get_contents(
            $url,
            false,
            $context
        );

        $statusLine = $http_response_header[0] ?? '';

        if (
            $response === false ||
            !preg_match(
                '~^HTTP/\S+\s+2\d\d\b~',
                $statusLine
            )
        ) {
            error_log(
                '[AI Sales WS] Notification delivery ' .
                'failed: ' .
                substr((string)$statusLine, 0, 200)
            );
        }
    }
}
