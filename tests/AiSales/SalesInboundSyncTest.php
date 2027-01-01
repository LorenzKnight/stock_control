<?php

use App\AiSales\SalesInboundMailbox;
use App\AiSales\SalesMailboxProcessor;
use PHPUnit\Framework\TestCase;

/**
 * Phase 5A-1 unit coverage for Message-ID
 * normalization. Durable sync behavior is covered by
 * SalesInboundSyncPostgresTest with real PostgreSQL.
 */
final class SalesInboundSyncTest extends TestCase
{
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
}
