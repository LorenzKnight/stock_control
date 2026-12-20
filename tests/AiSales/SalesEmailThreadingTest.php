<?php

use App\AiSales\EmailSendUncertainException;
use App\AiSales\SalesEmailSender;
use App\AiSales\SalesMailboxProcessor;
use PHPUnit\Framework\TestCase;

final class SalesEmailThreadingTest extends TestCase
{
	public function testNormalizeAndGenerateMessageId(): void
	{
		$this->assertSame(
			'<abc@example.com>',
			SalesEmailSender::normalizeMessageId(
				' abc@example.com '
			)
		);
		$this->assertNull(
			SalesEmailSender::normalizeMessageId('  ')
		);

		$first = SalesEmailSender::generateMessageId(
			'sales@allstockcontrol.com'
		);
		$second = SalesEmailSender::generateMessageId(
			'sales@allstockcontrol.com'
		);

		$this->assertNotSame($first, $second);
		$this->assertStringEndsWith(
			'@allstockcontrol.com>',
			$first
		);
	}

	public function testBuildReferencesChain(): void
	{
		$this->assertSame(
			'<a@x> <b@x> <c@x>',
			SalesEmailSender::buildReferences(
				'<a@x> b@x',
				'<c@x>'
			)
		);
		$this->assertSame(
			'<a@x>',
			SalesEmailSender::buildReferences(
				'<a@x>',
				'a@x'
			)
		);
		$this->assertNull(
			SalesEmailSender::buildReferences(null, null)
		);
	}

	public function testOnlySentOutboundAnchorsConversation(): void
	{
		$processor = new SalesMailboxProcessor(
			$this->createMock(
				\App\AiSales\SalesMailboxClient::class
			),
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

		$this->assertTrue($processor->isSentOutbound([
			'direction' => 'OUTBOUND',
			'status' => 'SENT'
		]));
		$this->assertFalse($processor->isSentOutbound([
			'direction' => 'INBOUND',
			'status' => 'RECEIVED'
		]));
		$this->assertFalse($processor->isSentOutbound([
			'direction' => 'OUTBOUND',
			'status' => 'PENDING_APPROVAL'
		]));
	}

	public function testInvalidMessageIdsAreRejected(): void
	{
		foreach (
			[
				"bad id@example.com",
				"a@example.com\r\nBcc: x@example.com",
				"<a@example.com> <b@example.com>",
				"a@@example.com",
				".a@example.com",
				"a..b@example.com"
			] as $invalid
		) {
			$this->assertNull(
				SalesEmailSender::normalizeMessageId(
					$invalid
				),
				$invalid
			);
		}

		$this->assertSame(
			'<historical-id-123>',
			SalesEmailSender::normalizeMessageId(
				'historical-id-123'
			)
		);
	}

	public function testAmbiguousSmtpFailureIsUncertain(): void
	{
		$this->assertSame(
			'confirmed',
			SalesEmailSender::classifySmtpFailure(
				'connect'
			)
		);
		$this->assertSame(
			'uncertain',
			SalesEmailSender::classifySmtpFailure(
				'send'
			)
		);
		$this->assertSame(
			'uncertain',
			SalesEmailSender::classifySmtpFailure(
				'unknown'
			)
		);
	}
}
