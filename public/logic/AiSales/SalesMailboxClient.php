<?php

namespace App\AiSales;

use Illuminate\Support\Collection;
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
 *   A missing or non-positive uidnext is reported as
 *   null so the caller can fail closed on bootstrap.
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
 *
 * Ordering/limit (verified against the vendored 6.2
 * Query::fetch()): get() applies limit() to the SEARCH
 * result in server-returned order (only reversing it
 * for desc) and populate() silently omits UIDs whose
 * header fetch returned nothing. Neither is safe for a
 * UID cursor, so this adapter does NOT use
 * limit()+get(). It runs search() first, filters,
 * sorts ascending and slices the UID list, then
 * curate_messages() for exactly that window, and
 * verifies the retrieved UID set equals the selected
 * set. Any missing/extra message is an
 * incomplete_fetch failure: no partial subset is ever
 * returned for the cursor to advance over.
 *
 * Namespace: the folder is EXAMINEd before and after
 * retrieval and both uidvalidity values must equal
 * the caller's expected namespace, including after a
 * reconnect (checkConnection() may reopen the
 * connection). A mismatch discards the batch with
 * category uidvalidity_changed.
 */
class SalesMailboxClient implements SalesInboundMailbox
{
	private ?Client $connectedClient = null;

	/**
	 * @param ?Client $client pre-connected Webklex
	 *                        client (tests inject a
	 *                        mocked IMAP protocol;
	 *                        production connects lazily
	 *                        from IMAP_* configuration)
	 */
	public function __construct(?Client $client = null)
	{
		$this->connectedClient = $client;
	}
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
		$this->connectedClient?->checkConnection();
		$info = $folder->examine();

		$uidvalidity = $info["uidvalidity"] ?? null;

		if (!is_int($uidvalidity) || $uidvalidity <= 0) {
			throw new SalesInboundSyncException(
				'invalid_uidvalidity'
			);
		}

		$uidnext = $info["uidnext"] ?? null;

		return [
			"uidvalidity" => $uidvalidity,
			// Never fabricate a boundary: missing,
			// zero or malformed UIDNEXT is null and
			// bootstrap fails closed upstream.
			"uidnext" => is_int($uidnext)
				&& $uidnext > 0
				? $uidnext
				: null,
			"exists" => max(
				0,
				(int)($info["exists"] ?? 0)
			)
		];
	}

	public function fetchAfterUid(
		int $afterUid,
		int $limit,
		int $expectedUidvalidity
	): array {
		if (
			$afterUid < 0
			|| $limit < 1
			|| $expectedUidvalidity <= 0
		) {
			throw new \InvalidArgumentException(
				"Invalid UID fetch parameters."
			);
		}

		$folder = $this->openFolder();

		// Reconnect first if the connection dropped, so
		// the namespace check below covers the
		// connection that will actually be searched.
		$this->connectedClient?->checkConnection();
		$this->assertNamespace(
			$folder,
			$expectedUidvalidity
		);

		// Keep the EXAMINEd (read-only) folder selected
		// so Query does not SELECT it read-write.
		$this->connectedClient?->setActiveFolder(
			$this->folder()
		);

		$query = $folder
			->messages()
			->setSequence(IMAP::ST_UID)
			->whereUid(($afterUid + 1) . ':*')
			->leaveUnread()
			->setFetchOrderAsc();

		try {
			$searched = $query->search();
		} catch (\Throwable $e) {
			throw new SalesInboundSyncException(
				'fetch_failed'
			);
		}

		// Order and limit the UID list BEFORE any
		// message retrieval. UID range n:* includes the
		// highest UID even when below n; never ingest
		// or count it against the limit.
		$selected = [];

		foreach ($searched as $uid) {
			$uid = (int)$uid;

			if ($uid > $afterUid) {
				$selected[$uid] = $uid;
			}
		}

		$selected = array_values($selected);
		sort($selected, SORT_NUMERIC);
		$selected = array_slice($selected, 0, $limit);

		if ($selected === []) {
			$this->assertNamespace(
				$folder,
				$expectedUidvalidity
			);

			return [];
		}

		try {
			$emails = $query->curate_messages(
				new Collection($selected)
			);
		} catch (\Throwable $e) {
			throw new SalesInboundSyncException(
				'incomplete_fetch'
			);
		}

		if ($query->getErrors() !== []) {
			throw new SalesInboundSyncException(
				'incomplete_fetch'
			);
		}

		$byUid = [];

		foreach ($emails as $email) {
			$uid = (int)$email->uid;

			if (isset($byUid[$uid])) {
				throw new SalesInboundSyncException(
					'incomplete_fetch'
				);
			}

			$byUid[$uid] = $email;
		}

		$retrieved = array_keys($byUid);
		sort($retrieved, SORT_NUMERIC);

		// Exact-set verification: a partial retrieval
		// (e.g. a UID whose header fetch returned
		// nothing, which Webklex populate() omits
		// silently) must never let the cursor advance
		// past the missing UID.
		if ($retrieved !== $selected) {
			throw new SalesInboundSyncException(
				'incomplete_fetch'
			);
		}

		$messages = [];

		foreach ($selected as $uid) {
			try {
				$messages[] = $this->normalizeMessage(
					$uid,
					$byUid[$uid]
				);
			} catch (\Throwable $e) {
				throw new SalesInboundSyncException(
					'incomplete_fetch'
				);
			}
		}

		// The namespace must still be the expected one
		// after retrieval; otherwise discard the batch.
		$this->assertNamespace(
			$folder,
			$expectedUidvalidity
		);

		return $messages;
	}

	private function assertNamespace(
		$folder,
		int $expectedUidvalidity
	): void {
		try {
			$info = $folder->examine();
		} catch (\Throwable $e) {
			throw new SalesInboundSyncException(
				'fetch_failed'
			);
		}

		$uidvalidity = $info["uidvalidity"] ?? null;

		if (!is_int($uidvalidity) || $uidvalidity <= 0) {
			throw new SalesInboundSyncException(
				'invalid_uidvalidity'
			);
		}

		if ($uidvalidity !== $expectedUidvalidity) {
			throw new SalesInboundSyncException(
				'uidvalidity_changed'
			);
		}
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
			"list_id",
			"return_path",
			"reply_to",
			"x_auto_response_suppress",
			"x_failed_recipients",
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