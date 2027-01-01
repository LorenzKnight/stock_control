<?php

namespace App\AiSales;

use Webklex\PHPIMAP\Client;
use Webklex\PHPIMAP\ClientManager;
use Webklex\PHPIMAP\IMAP;

/**
 * Webklex (webklex/php-imap ^6.2) mailbox adapter.
 *
 * How this version exposes the sync primitives:
 * - Folder::examine() returns the EXAMINE response
 *   parsed by ImapProtocol::examineOrSelect(), which
 *   includes integer 'uidvalidity' and 'uidnext' keys.
 * - Query::setSequence(IMAP::ST_UID) makes searches
 *   return UIDs instead of message numbers; without it
 *   the default sequence is ST_MSGN.
 * - WhereQuery::whereUid('n:*') issues a UID SEARCH
 *   range. Per RFC 3501 the range n:* always includes
 *   the highest UID even when it is below n, so results
 *   are filtered to uid > afterUid here.
 * - Query::leaveUnread() sets FT_PEEK so fetching does
 *   not set \Seen. Nothing here deletes, moves or
 *   expunges messages.
 * - Message UID is available as $message->uid once the
 *   query sequence is ST_UID.
 */
class SalesMailboxClient implements SalesInboundMailbox
{
	private ?Client $connectedClient = null;
	public function mailboxKey(): string
	{
		$user = strtolower(
			trim((string)($_ENV["IMAP_USER"] ?? ""))
		);
		$host = strtolower(
			trim((string)($_ENV["IMAP_HOST"] ?? ""))
		);

		if ($user === '' || $host === '') {
			throw new \RuntimeException(
				"Missing mailbox configuration."
			);
		}

		return $user . '@' . $host;
	}

	public function folder(): string
	{
		$folder = trim(
			(string)($_ENV["IMAP_FOLDER"] ?? "INBOX")
		);

		return $folder !== '' ? $folder : "INBOX";
	}

	public function status(): array
	{
		$folder = $this->openFolder();
		$info = $folder->examine();

		$uidvalidity = (int)($info["uidvalidity"] ?? 0);

		if ($uidvalidity <= 0) {
			throw new \RuntimeException(
				"Mailbox folder did not report UIDVALIDITY."
			);
		}

		return [
			"uidvalidity" => $uidvalidity,
			"uidnext" => isset($info["uidnext"])
				? (int)$info["uidnext"]
				: null,
			"exists" => (int)($info["exists"] ?? 0)
		];
	}

	public function fetchAfterUid(
		int $afterUid,
		int $limit
	): array {
		if ($afterUid < 0 || $limit < 1) {
			throw new \InvalidArgumentException(
				"Invalid UID fetch parameters."
			);
		}

		$folder = $this->openFolder();

		$emails = $folder
			->messages()
			->setSequence(IMAP::ST_UID)
			->whereUid(($afterUid + 1) . ':*')
			->leaveUnread()
			->setFetchOrderAsc()
			->limit($limit)
			->get();

		$messages = [];

		foreach ($emails as $email) {
			$uid = (int)$email->uid;

			// UID range n:* includes the highest UID
			// even when below n; never re-ingest it.
			if ($uid <= $afterUid) {
				continue;
			}

			$messages[] = $this->normalizeMessage(
				$uid,
				$email
			);
		}

		usort(
			$messages,
			static fn (array $a, array $b): int =>
				$a["uid"] <=> $b["uid"]
		);

		return array_slice($messages, 0, $limit);
	}

	public function disconnect(): void
	{
		if (
			$this->connectedClient !== null
			&& $this->connectedClient->isConnected()
		) {
			$this->connectedClient->disconnect();
		}

		$this->connectedClient = null;
	}

	private function openFolder()
	{
		if (
			$this->connectedClient === null
			|| !$this->connectedClient->isConnected()
		) {
			$this->connectedClient = $this->connect();
		}

		$folder = $this->connectedClient
			->getFolderByPath($this->folder());

		if ($folder === null) {
			throw new \RuntimeException(
				"Sales mailbox folder could not be found."
			);
		}

		return $folder;
	}

	/**
	 * @param mixed $email Webklex Message
	 * @return array<string,mixed>
	 */
	private function normalizeMessage(
		int $uid,
		$email
	): array {
		$headers = $email->getHeader();

		$header = static function (string $name) use (
			$headers
		): ?string {
			if ($headers === null) {
				return null;
			}

			$value = trim((string)$headers->get($name));

			return $value !== '' ? $value : null;
		};

		$from = $email->getFrom()->first();
		$to = $email->getTo()->first();

		$allowlisted = [];

		foreach ([
			"message_id",
			"in_reply_to",
			"references",
			"from",
			"to",
			"cc",
			"date",
			"subject",
			"auto_submitted",
			"precedence",
			"list_unsubscribe",
			"content_type"
		] as $name) {
			$value = $header($name);

			if ($value !== null) {
				$allowlisted[$name] = $value;
			}
		}

		$date = $header("date");
		$emailDateAt = null;

		if ($date !== null) {
			$timestamp = strtotime($date);

			if ($timestamp !== false) {
				$emailDateAt = gmdate(
					"Y-m-d H:i:sP",
					$timestamp
				);
			}
		}

		return [
			"uid" => $uid,
			"message_id" => $header("message_id"),
			"in_reply_to" => $header("in_reply_to"),
			"references" => $header("references"),
			"from_email" => isset($from->mail)
				? strtolower(trim((string)$from->mail))
				: null,
			"to_email" => isset($to->mail)
				? strtolower(trim((string)$to->mail))
				: null,
			"subject" => $header("subject"),
			"email_date_at" => $emailDateAt,
			"headers" => $allowlisted,
			"body_text" => (string)$email->getTextBody(),
			"body_html" => (string)$email->getHTMLBody()
		];
	}

	public function connect(): Client
	{
		$requiredEnv = [
			"IMAP_HOST",
			"IMAP_PORT",
			"IMAP_ENCRYPTION",
			"IMAP_USER",
			"IMAP_PASS"
		];


		foreach ($requiredEnv as $key) {

			if (
				empty(
					$_ENV[$key]
				)
			) {
				throw new \RuntimeException(
					"Missing mailbox configuration: {$key}."
				);
			}
		}


		$validateCert =
			filter_var(
				$_ENV["IMAP_VALIDATE_CERT"] ?? true,
				FILTER_VALIDATE_BOOLEAN
			);


		try {

			$clientManager =
				new ClientManager(
					[]
				);


			$client =
				$clientManager->make([
					"host" =>
						trim(
							(string)$_ENV["IMAP_HOST"]
						),

					"port" =>
						(int)$_ENV["IMAP_PORT"],

					"encryption" =>
						trim(
							(string)$_ENV["IMAP_ENCRYPTION"]
						),

					"validate_cert" =>
						$validateCert,

					"username" =>
						trim(
							(string)$_ENV["IMAP_USER"]
						),

					"password" =>
						(string)$_ENV["IMAP_PASS"],

					"protocol" =>
						"imap"
				]);


			$client->connect();


			return $client;

		} catch (\Throwable $e) {

			throw new \RuntimeException(
				"Sales mailbox connection failed: " .
				$e->getMessage(),
				0,
				$e
			);
		}
	}


	public function checkInbox(): array
	{
		$client =
			$this->connect();


		try {

			$folder =
				$client->getFolderByPath(
					"INBOX"
				);


			if ($folder === null) {
				throw new \RuntimeException(
					"Sales mailbox INBOX could not be found."
				);
			}


			$info =
				$folder->examine();


			return [
				"connected" =>
					$client->isConnected(),

				"folder" =>
					"INBOX",

				"messages" =>
					(int)($info["exists"] ?? 0)
			];

		} catch (\Throwable $e) {

			throw new \RuntimeException(
				"Sales mailbox INBOX check failed: " .
				$e->getMessage(),
				0,
				$e
			);

		} finally {

			if ($client->isConnected()) {
				$client->disconnect();
			}
		}
	}
}