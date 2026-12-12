<?php

namespace App\AiSales;

class SalesMailboxProcessor
{
    private SalesAiDraftJobRepository $draftJobs;

    public function __construct(
        private SalesMailboxClient $mailbox,
        private SalesMessageRepository $messages,
        private SalesConversationRepository $conversations,
        private SalesContactRepository $contacts,
        private SalesMessageService $service,
        ?SalesAiDraftJobRepository $draftJobs = null
    ) {
        $this->draftJobs = $draftJobs
            ?? new SalesAiDraftJobRepository();
    }

    public function process(
        int $limit = 30,
        bool $dryRun = true
    ): array {
        global $sql;

        if ($limit < 1 || $limit > 100) {
            throw new \InvalidArgumentException(
                "Limit must be between 1 and 100."
            );
        }

        $stats = [
            "scanned" => 0,
            "matched" => 0,
            "processed" => 0,
            "skipped" => 0,
            "errors" => []
        ];

        $client = $this->mailbox->connect();

        try {
            $folder = $client->getFolderByPath("INBOX");

            if ($folder === null) {
                throw new \RuntimeException(
                    "INBOX not found."
                );
            }

            $emails = $folder
                ->messages()
                ->all()
                ->leaveUnread()
                ->setFetchOrderDesc()
                ->limit($limit)
                ->get();

            foreach ($emails as $email) {
                $stats["scanned"]++;

                $headers = $email->getHeader();

                $messageId = $this->normalizeId(
                    (string)$headers->get("message_id")
                );

                $inReplyTo = $this->normalizeId(
                    (string)$headers->get("in_reply_to")
                );

                $references = trim(
                    (string)$headers->get("references")
                );

                if (
                    $messageId === '' ||
                    ($inReplyTo === '' &&
                     $references === '')
                ) {
                    $stats["skipped"]++;
                    continue;
                }

                try {
                    // Headers are manipulable: only a
                    // message we actually sent can anchor
                    // a conversation, the sender must
                    // match the contact below, and From
                    // alone never proves authenticity.
                    // Search In-Reply-To first, then the
                    // References chain newest-first,
                    // continuing past invalid anchors.
                    $candidateIds = [];

                    if ($inReplyTo !== '') {
                        $candidateIds[] = $inReplyTo;
                    }

                    $referenceIds = preg_split(
                        '/\s+/',
                        $references
                    ) ?: [];

                    foreach (
                        array_reverse($referenceIds)
                        as $referenceId
                    ) {
                        $candidateIds[] =
                            $this->normalizeId(
                                $referenceId
                            );
                    }

                    $original = null;
                    $anchorConversations = [];

                    foreach (
                        array_unique($candidateIds)
                        as $candidateId
                    ) {
                        if ($candidateId === '') {
                            continue;
                        }

                        $candidate = $this->messages
                            ->findByProviderMessageId(
                                $candidateId
                            );

                        if (
                            $candidate === null ||
                            !$this->isSentOutbound(
                                $candidate
                            )
                        ) {
                            continue;
                        }

                        $anchorConversations[
                            (int)$candidate[
                                "conversation_id"
                            ]
                        ] = $candidate;
                    }

                    if (
                        count($anchorConversations) === 1
                    ) {
                        $original = reset(
                            $anchorConversations
                        );
                    }
                    // Zero anchors: no association.
                    // Multiple conversations: ambiguous,
                    // reject rather than guess.

                    if ($original === null) {
                        // Fall back to the References
                        // chain, newest first.
                        $referenceIds = preg_split(
                            '/\s+/',
                            $references
                        ) ?: [];

                        foreach (
                            array_reverse($referenceIds)
                            as $referenceId
                        ) {
                            $candidate = $this->messages
                                ->findByProviderMessageId(
                                    $this->normalizeId(
                                        $referenceId
                                    )
                                );

                            if ($candidate !== null) {
                                $original = $candidate;
                                break;
                            }
                        }
                    }

                    // Headers are manipulable: only a
                    // message we actually sent can anchor
                    // a conversation, and the sender check
                    // below must also pass.
                    if (
                        $original !== null &&
                        !$this->isSentOutbound($original)
                    ) {
                        $original = null;
                    }

                    if ($original === null) {
						$stats["skipped"]++;
						continue;
					}

                    $conversationId = (int)
                        $original["conversation_id"];

                    $conversation = $this->conversations
                        ->findById($conversationId);

                    if (
                        $conversation === null ||
                        strtoupper(
                            (string)$conversation["channel"]
                        ) !== "EMAIL"
                    ) {
                        $stats["skipped"]++;
                        continue;
                    }

                    $contactId = (int)(
                        $conversation["sales_contact_id"] ?? 0
                    );

                    $contact = $this->contacts
                        ->findById($contactId);

                    if ($contact === null) {
                        $stats["skipped"]++;
                        continue;
                    }

                    $from = $email->getFrom()->first();
                    $senderEmail = strtolower(
                        trim((string)($from->mail ?? ""))
                    );

                    $expectedEmail = strtolower(
                        trim((string)($contact["email"] ?? ""))
                    );

                    if (
                        $senderEmail === '' ||
                        $senderEmail !== $expectedEmail
                    ) {
                        $stats["skipped"]++;
                        continue;
                    }

                    $existing = $this->messages
                        ->findByProviderMessageId(
                            $messageId
                        );

                    if ($existing !== null) {
                        $stats["skipped"]++;
                        continue;
                    }

                    $stats["matched"]++;

                    if ($dryRun) {
                        echo "MATCHED: {$messageId}" . PHP_EOL;
                        echo "Conversation: {$conversationId}" .
                            PHP_EOL;
                        continue;
                    }

                    $body = trim(
                        (string)$email->getTextBody()
                    );

                    if ($body === '') {
                        $body = trim(
                            strip_tags(
                                (string)$email->getHTMLBody()
                            )
                        );
                    }

                    $body = $this->extractReplyText($body);

                    if ($body === '') {
                        throw new \RuntimeException(
                            "Email body is empty."
                        );
                    }

                    $subject = (string)
                        $email->get("subject");

                    $received = $this
                        ->registerInboundMessage(
                            $conversationId,
                            $body,
                            $subject,
                            $messageId,
                            $inReplyTo !== ''
                                ? $inReplyTo
                                : null,
                            $references !== ''
                                ? $references
                                : null
                        );

                    if ($received === null) {
                        $stats["skipped"]++;
                        continue;
                    }

                    $stats["processed"]++;

                    try {
                        $this->notifyNewInboundMessage();
                    } catch (\Throwable $e) {
                        error_log(
                            '[AI Sales WS] notification ' .
                            'failed (' .
                            (new \ReflectionClass($e))
                                ->getShortName() . ').'
                        );
                    }

                } catch (\Throwable $e) {
                    $stats["errors"][] = [
                        "message_id" => $messageId,
                        "error" => "Mailbox message " .
                            "processing failed (" .
                            (new \ReflectionClass($e))
                                ->getShortName() . ")."
                    ];
                }
            }

        } finally {
            if ($client->isConnected()) {
                $client->disconnect();
            }
        }

        return $stats;
    }



    /**
     * Register an inbound message and its draft job in
     * one transaction. Any failure, including enqueue,
     * rolls back the message and every related change.
     * Returns null when the message already exists.
     */
    public function registerInboundMessage(
        int $conversationId,
        string $body,
        string $subject,
        string $messageId,
        ?string $inReplyTo = null,
        ?string $references = null
    ): ?array {
        global $sql;

        if (!$sql) {
            throw new \RuntimeException(
                "PostgreSQL connection unavailable."
            );
        }

        if (!pg_query($sql, "BEGIN")) {
            throw new \RuntimeException(
                "Could not begin transaction."
            );
        }

        try {
            // Prevent concurrent workers from processing
            // the same email.
            $lock = pg_query_params(
                $sql,
                "SELECT pg_advisory_xact_lock(
                    hashtext($1)
                )",
                [$messageId]
            );

            if ($lock === false) {
                throw new \RuntimeException(
                    "Could not acquire message lock."
                );
            }

            $existing = $this->messages
                ->findByProviderMessageId($messageId);

            if ($existing !== null) {
                pg_query($sql, "ROLLBACK");
                return null;
            }

            $received = $this->service->receiveMessage(
                $conversationId,
                $body,
                $subject,
                "<{$messageId}>",
                $inReplyTo,
                $references
            );

            $this->draftJobs->enqueue(
                (int)$received["sales_message_id"]
            );

            if (!pg_query($sql, "COMMIT")) {
                throw new \RuntimeException(
                    "Could not commit transaction."
                );
            }

            return $received;
        } catch (\Throwable $e) {
            pg_query($sql, "ROLLBACK");
            throw $e;
        }
    }

	private function notifyNewInboundMessage(): void
	{
		$url = getenv('AI_SALES_WS_BRIDGE_URL');

		if (!$url) {
			return;
		}

		$payload = json_encode([
			'type' => 'ai_sales.new_inbound_message',
			'message' => 'AI Sales inbox updated'
		], JSON_THROW_ON_ERROR);

		$headers = [
			'Content-Type: application/json'
		];

		$token = getenv('NOTIFY_TOKEN');

		if ($token !== false && $token !== '') {
			$headers[] = 'X-Notify-Token: ' . $token;
		}

		$context = stream_context_create([
			'http' => [
				'method' => 'POST',
				'header' => implode("\r\n", $headers),
				'content' => $payload,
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
				'[AI Sales WS] Notification delivery failed: ' .
				$statusLine
			);
		}
	}


	private function extractReplyText(string $body): string
	{
		$body = trim(
			str_replace(
				["\r\n", "\r"],
				"\n",
				$body
			)
		);

		if ($body === '') {
			return '';
		}

		// Common email reply separators.
		$patterns = [
			// Gmail in Spanish:
			// El dom, 1 nov 2026 ... escribió:
			'/^El[^\n]*(?:\n[^\n]*){0,2}\bescribi[oó]:[ \t]*$/miu',

			// Gmail in English:
			// On Sun, Nov 1, 2026 ... wrote:
			'/^On\s.+\bwrote:\s*$/mi',

			// Original message separator.
			'/^-{2,}\s*Original Message\s*-{2,}$/mi',

			// Quoted lines starting with >.
			'/^\s*>/m'
		];

		$cutPosition = strlen($body);

		foreach ($patterns as $pattern) {
			if (
				preg_match(
					$pattern,
					$body,
					$matches,
					PREG_OFFSET_CAPTURE
				) === 1
			) {
				$position = $matches[0][1];

				$cutPosition = min(
					$cutPosition,
					$position
				);
			}
		}

		$cleanBody = trim(
			substr(
				$body,
				0,
				$cutPosition
			)
		);

		// Preserve the original body if no
		// safe content was extracted.
		return $cleanBody !== ''
			? $cleanBody
			: $body;
	}


    public function isSentOutbound(array $message): bool
    {
        return ($message["direction"] ?? '') === "OUTBOUND"
            && in_array(
                $message["status"] ?? '',
                ["SENT", "DELIVERED"],
                true
            );
    }

    private function normalizeId(string $id): string
    {
        return trim($id, " <> \t\n\r");
    }
}
