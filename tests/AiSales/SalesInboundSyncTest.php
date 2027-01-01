<?php

use App\AiSales\SalesInboundMailbox;
use App\AiSales\SalesInboundSyncException;
use App\AiSales\SalesMailboxClient;
use App\AiSales\SalesMailboxProcessor;
use PHPUnit\Framework\TestCase;
use Webklex\PHPIMAP\ClientManager;
use Webklex\PHPIMAP\Connection\Protocols\ProtocolInterface;
use Webklex\PHPIMAP\Connection\Protocols\Response;

/**
 * Phase 5A-1 unit coverage: Message-ID normalization
 * and the Webklex adapter against a mocked IMAP
 * protocol (no real mailbox). Durable sync behavior
 * is covered by SalesInboundSyncPostgresTest with
 * real PostgreSQL.
 */
final class SalesInboundSyncTest extends TestCase
{
	private array $savedEnv = [];

	protected function setUp(): void
	{
		foreach (['IMAP_USER', 'IMAP_HOST', 'IMAP_FOLDER'] as $key) {
			$this->savedEnv[$key] = $_ENV[$key] ?? null;
		}
		$_ENV['IMAP_USER'] = 'sales@example.com';
		$_ENV['IMAP_HOST'] = 'imap.example.com';
		$_ENV['IMAP_FOLDER'] = 'INBOX';
	}

	protected function tearDown(): void
	{
		foreach ($this->savedEnv as $key => $value) {
			if ($value === null) {
				unset($_ENV[$key]);
			} else {
				$_ENV[$key] = $value;
			}
		}
	}

	private function processor(): SalesMailboxProcessor
	{
		return new SalesMailboxProcessor(
			$this->createMock(SalesInboundMailbox::class),
			$this->createMock(
				\App\AiSales\SalesMessageRepository::class
			),
			$this->createMock(
				\App\AiSales\SalesConversationRepository::class
			),
			$this->createMock(
				\App\AiSales\SalesContactRepository::class
			),
			$this->createMock(
				\App\AiSales\SalesMessageService::class
			)
		);
	}

	public function testNormalizeMessageId(): void
	{
		$processor = $this->processor();

		$this->assertSame(
			'abc@example.com',
			$processor->normalizeMessageId(
				'<abc@example.com>'
			)
		);
		$this->assertSame(
			'abc@example.com',
			$processor->normalizeMessageId(
				'  abc@example.com  '
			)
		);
		$this->assertNull(
			$processor->normalizeMessageId(null)
		);
		$this->assertNull(
			$processor->normalizeMessageId('')
		);
		$this->assertNull(
			$processor->normalizeMessageId(
				'<not a valid id>'
			)
		);
		$this->assertNull(
			$processor->normalizeMessageId(
				'<' . str_repeat('a', 501) . '>'
			)
		);
		$this->assertNull(
			$processor->normalizeMessageId(
				"<abc@example.com>\r\nBcc: x@example.com"
			)
		);
	}

	private function response(mixed $result): Response
	{
		return (new Response(1))->setResult($result);
	}

	private function rawHeader(int $uid): string
	{
		return "Message-ID: <msg-{$uid}@example.com>\r\n"
			. "From: buyer@example.com\r\n"
			. "To: sales@example.com\r\n"
			. "Subject: Re: Hola {$uid}\r\n"
			. "Date: Fri, 01 Jan 2027 10:00:00 +0000\r\n"
			. "Content-Type: text/plain; charset=utf-8\r\n"
			. "\r\n";
	}

	/**
	 * Build the adapter over a mocked Webklex IMAP
	 * protocol. $examineResults is consumed in order
	 * (last value repeats); $headerUids === null means
	 * every requested UID returns a header.
	 *
	 * @param array<int,int> $searchUids
	 * @param array<int,array> $examineResults
	 * @param ?array<int,int> $headerUids
	 * @param array<string,array> $captured by-ref log
	 *        of protocol retrieval requests
	 */
	private function adapter(
		array $searchUids,
		array $examineResults,
		?array $headerUids = null,
		array &$captured = []
	): SalesMailboxClient {
		$protocol = $this->createMock(
			ProtocolInterface::class
		);
		$protocol->method('connected')
			->willReturn(true);
		$protocol->method('folders')->willReturn(
			$this->response([
				'INBOX' => [
					'delimiter' => '/',
					'flags' => []
				]
			])
		);

		$examineIndex = 0;
		$protocol->method('examineFolder')
			->willReturnCallback(
				function () use (
					$examineResults,
					&$examineIndex
				) {
					$result = $examineResults[
						min(
							$examineIndex,
							count($examineResults) - 1
						)
					];
					$examineIndex++;
					return $this->response($result);
				}
			);

		$protocol->method('search')->willReturn(
			$this->response($searchUids)
		);
		$protocol->method('headers')
			->willReturnCallback(
				function ($uids) use (
					$headerUids,
					&$captured
				) {
					$captured['headers'][] =
						array_values((array)$uids);
					$headers = [];
					foreach ((array)$uids as $uid) {
						if (
							$headerUids !== null
							&& !in_array(
								(int)$uid,
								$headerUids,
								true
							)
						) {
							continue;
						}
						$headers[(int)$uid] =
							$this->rawHeader((int)$uid);
					}
					return $this->response($headers);
				}
			);
		$protocol->method('content')
			->willReturnCallback(
				function ($uids) use (&$captured) {
					$captured['content'][] =
						array_values((array)$uids);
					$contents = [];
					foreach ((array)$uids as $uid) {
						$contents[(int)$uid] =
							'Gracias, me interesa.';
					}
					return $this->response($contents);
				}
			);
		$protocol->method('flags')
			->willReturnCallback(
				function ($uids) use (&$captured) {
					$captured['flags'][] =
						array_values((array)$uids);
					$flags = [];
					foreach ((array)$uids as $uid) {
						$flags[(int)$uid] = [];
					}
					return $this->response($flags);
				}
			);
		$protocol->method('store')
			->willReturn($this->response(true));

		$client = (new ClientManager([]))->make([
			'host' => 'imap.example.com',
			'port' => 993,
			'encryption' => 'ssl',
			'validate_cert' => true,
			'username' => 'sales@example.com',
			'password' => 'unused-in-tests',
			'protocol' => 'imap'
		]);
		$client->connection = $protocol;

		return new SalesMailboxClient($client);
	}

	/**
	 * UID order and limit are applied to the SEARCH
	 * result before retrieval: with an unordered
	 * server response, the oldest UIDs above the
	 * cursor are fetched, never the newest first.
	 */
	public function testAdapterOrdersAndLimitsUidsBeforeRetrieval(): void
	{
		$captured = [];
		$adapter = $this->adapter(
			[30, 10, 20, 9],
			[['uidvalidity' => 111, 'uidnext' => 31]],
			null,
			$captured
		);

		$messages = $adapter->fetchAfterUid(9, 2, 111);

		$this->assertSame(
			[10, 20],
			array_column($messages, 'uid')
		);
		// Retrieval was requested for exactly the
		// selected ascending window.
		$this->assertSame([[10, 20]], $captured['headers']);
		$this->assertSame([[10, 20]], $captured['content']);
		$this->assertSame(
			'msg-10@example.com',
			$messages[0]['message_id']
		);
		$this->assertSame(
			'buyer@example.com',
			$messages[0]['from_email']
		);
	}

	public function testAdapterPartialRetrievalThrows(): void
	{
		// Header fetch returns nothing for UID 20;
		// Webklex populate() would omit it silently.
		$adapter = $this->adapter(
			[10, 20],
			[['uidvalidity' => 111, 'uidnext' => 21]],
			[10]
		);

		try {
			$adapter->fetchAfterUid(9, 10, 111);
			$this->fail(
				'Partial retrieval must not return '
				. 'a subset.'
			);
		} catch (SalesInboundSyncException $e) {
			$this->assertSame(
				'incomplete_fetch',
				$e->category
			);
		}
	}

	public function testAdapterNamespaceChangeAfterRetrievalThrows(): void
	{
		$adapter = $this->adapter(
			[10],
			[
				['uidvalidity' => 111, 'uidnext' => 11],
				['uidvalidity' => 222, 'uidnext' => 5]
			]
		);

		try {
			$adapter->fetchAfterUid(9, 10, 111);
			$this->fail(
				'Namespace change must discard batch.'
			);
		} catch (SalesInboundSyncException $e) {
			$this->assertSame(
				'uidvalidity_changed',
				$e->category
			);
		}
	}

	public function testAdapterNamespaceMismatchBeforeRetrievalThrows(): void
	{
		$captured = [];
		$adapter = $this->adapter(
			[10],
			[['uidvalidity' => 222, 'uidnext' => 5]],
			null,
			$captured
		);

		try {
			$adapter->fetchAfterUid(9, 10, 111);
			$this->fail(
				'Stale namespace must not be fetched.'
			);
		} catch (SalesInboundSyncException $e) {
			$this->assertSame(
				'uidvalidity_changed',
				$e->category
			);
		}
		$this->assertSame([], $captured);
	}

	public function testAdapterHighestUidBelowCursorIsEmpty(): void
	{
		$captured = [];
		// RFC 3501 n:* includes the highest UID (50)
		// even though the cursor is already at 50.
		$adapter = $this->adapter(
			[50],
			[['uidvalidity' => 111, 'uidnext' => 51]],
			null,
			$captured
		);

		$this->assertSame(
			[],
			$adapter->fetchAfterUid(50, 10, 111)
		);
		$this->assertSame([], $captured);
	}

	public function testAdapterStatusInvalidUidnextIsNull(): void
	{
		foreach (
			[
				['uidvalidity' => 111],
				['uidvalidity' => 111, 'uidnext' => 0],
				['uidvalidity' => 111, 'uidnext' => -3]
			] as $examine
		) {
			$adapter = $this->adapter([], [$examine]);
			$status = $adapter->status();
			$this->assertSame(111, $status['uidvalidity']);
			$this->assertNull($status['uidnext']);
		}

		$adapter = $this->adapter(
			[],
			[['uidvalidity' => 111, 'uidnext' => 42]]
		);
		$this->assertSame(42, $adapter->status()['uidnext']);
	}

	public function testAdapterStatusInvalidUidvalidityThrows(): void
	{
		$adapter = $this->adapter(
			[],
			[['uidnext' => 42]]
		);

		try {
			$adapter->status();
			$this->fail('Missing UIDVALIDITY must fail.');
		} catch (SalesInboundSyncException $e) {
			$this->assertSame(
				'invalid_uidvalidity',
				$e->category
			);
		}
	}
}
