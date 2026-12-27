<?php

namespace App\AiSales;

class SalesMailboxProcessor
{
    private SalesAiDraftJobRepository $draftJobs;

    private SalesOperationalNotifier $notifier;

    public function __construct(
        private SalesMailboxClient $mailbox,
        private SalesMessageRepository $messages,
        private SalesConversationRepository $conversations,
        private SalesContactRepository $contacts,
        private SalesMessageService $service,
        ?SalesAiDraftJobRepository $draftJobs = null,
        ?SalesOperationalNotifier $notifier = null
    ) {
        $this->draftJobs = $draftJobs
            ?? new SalesAiDraftJobRepository();
        $this->notifier = $notifier
            ?? new SalesOperationalNotifier();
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
                    $original = $this->resolveAnchor(
                        $inReplyTo !== ''
                            ? $inReplyTo
                            : null,
                        $references !== ''
                            ? $references
                            : null
                    );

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

                    // registerInboundMessage() has
                    // already committed the message and
                    // its PENDING draft job. Both
                    // notifications are best effort and
                    // never throw.
                    $this->notifier
                        ->notifyNewInboundMessage();
                    $this->notifier
                        ->notifyOperationalStatus(
                            $conversationId,
                            'draft_job',
                            'PENDING',
                            (int)(
                                $received[
                                    "sales_message_id"
                                ] ?? 0
                            )
                        );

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

            // Serialize with send claim per conversation
            // (namespace 6955, acquired after message lock).
            // Global order is 6954 -> 6958 -> 6955 for
            // claim/approval/suppression; reception never
            // acquires 6954/6958 after 6955, so holding the
            // message-id lock before 6955 cannot cycle.
            $convLock = pg_query_params(
                $sql,
                "SELECT pg_advisory_xact_lock(6955, $1)",
                [$conversationId]
            );
            if ($convLock === false) {
                throw new \RuntimeException(
                    "Could not acquire conversation lock."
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



    /**
     * Resolve the conversation anchor from threading
     * headers. Headers are manipulable: only a message
     * we actually sent can anchor, invalid references
     * are skipped, and anchors spanning multiple
     * conversations are ambiguous and rejected.
     */
    public function resolveAnchor(
        ?string $inReplyTo,
        ?string $references
    ): ?array {
        $candidateIds = [];

        if ($inReplyTo !== null && $inReplyTo !== '') {
            $candidateIds[] = $this->normalizeId(
                $inReplyTo
            );
        }

        $referenceIds = preg_split(
            '/\s+/',
            trim((string)$references)
        ) ?: [];

        foreach (
            array_reverse($referenceIds) as $referenceId
        ) {
            $candidateIds[] = $this->normalizeId(
                $referenceId
            );
        }

        $anchorConversations = [];

        foreach (
            array_unique($candidateIds) as $candidateId
        ) {
            if ($candidateId === '') {
                continue;
            }

            $candidate = $this->messages
                ->findByProviderMessageId($candidateId);

            if (
                $candidate === null ||
                !$this->isSentOutbound($candidate)
            ) {
                continue;
            }

            $anchorConversations[
                (int)$candidate["conversation_id"]
            ] = $candidate;
        }

        if (count($anchorConversations) !== 1) {
            return null;
        }

        return reset($anchorConversations);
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
