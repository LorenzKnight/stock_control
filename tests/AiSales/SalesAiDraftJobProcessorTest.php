<?php

use App\AiSales\DraftGenerationLockConflictException;
use App\AiSales\SalesAiDraftJobProcessor;
use App\AiSales\SalesAiDraftJobRepository;
use App\AiSales\SalesMessageRepository;
use App\AiSales\SalesMessageService;
use PHPUnit\Framework\TestCase;

final class SalesAiDraftJobProcessorTest extends TestCase
{
	public function testSanitizeErrorRedactsCredentialsAndLimitsLength(): void
	{
		$sanitized = SalesAiDraftJobRepository::sanitizeError(
			'failed password=hunter2 token=abc123 ' .
			str_repeat('x', 1000)
		);

		$this->assertStringNotContainsString(
			'hunter2',
			$sanitized
		);
		$this->assertStringNotContainsString(
			'abc123',
			$sanitized
		);
		$this->assertLessThanOrEqual(
			500,
			strlen($sanitized)
		);
	}

	public function testLockConflictReleasesWithoutAttempt(): void
	{
		$jobs = $this->createMock(
			SalesAiDraftJobRepository::class
		);
		$jobs->method('recoverAbandoned')
			->willReturn(0);
		$jobs->method('claimNext')
			->willReturnOnConsecutiveCalls(
				['source_inbound_message_id' => 7],
				null
			);
		$jobs->expects($this->once())
			->method('releaseWithoutAttempt')
			->with(
				7,
				$this->isType('string')
			)
			->willReturn(true);
		$jobs->expects($this->never())
			->method('recordFailure');

		$messages = $this->createMock(
			SalesMessageRepository::class
		);
		$messages->method('findBySourceInboundMessageId')
			->willReturn(null);
		$messages->method('findById')
			->willReturn([
				'sales_message_id' => 7,
				'conversation_id' => 3,
				'direction' => 'INBOUND',
				'status' => 'RECEIVED'
			]);

		$service = $this->createMock(
			SalesMessageService::class
		);
		$service->method('generateAiDraft')
			->willThrowException(
				new DraftGenerationLockConflictException(
					'AI draft generation is already ' .
					'running for this conversation.'
				)
			);

		$processor = new SalesAiDraftJobProcessor(
			$jobs,
			$messages,
			$service
		);

		$stats = $processor->process(10);

		$this->assertSame(1, $stats['released']);
		$this->assertSame(0, $stats['failed']);
	}

	public function testDiscardedDraftIsNeverRegenerated(): void
	{
		$jobs = $this->createMock(
			SalesAiDraftJobRepository::class
		);
		$jobs->method('recoverAbandoned')
			->willReturn(0);
		$jobs->method('claimNext')
			->willReturnOnConsecutiveCalls(
				['source_inbound_message_id' => 7],
				null
			);
		// Definitive failure: FAILED/draft_discarded, no
		// automatic retry and no completion.
		$jobs->expects($this->once())
			->method('recordFailure')
			->with(
				7,
				$this->isType('string'),
				'draft_discarded',
				true
			)
			->willReturn(['status' => 'FAILED']);
		$jobs->expects($this->never())
			->method('markCompleted');

		$messages = $this->createMock(
			SalesMessageRepository::class
		);
		$messages->method('findById')
			->willReturn([
				'sales_message_id' => 7,
				'conversation_id' => 3,
				'direction' => 'INBOUND',
				'status' => 'RECEIVED'
			]);
		$messages->method('findBySourceInboundMessageId')
			->willReturn([
				'sales_message_id' => 8,
				'direction' => 'OUTBOUND',
				'status' => 'DISCARDED',
				'source_inbound_message_id' => 7
			]);

		$service = $this->createMock(
			SalesMessageService::class
		);
		$service->expects($this->never())
			->method('generateAiDraft');

		$processor = new SalesAiDraftJobProcessor(
			$jobs,
			$messages,
			$service
		);

		$stats = $processor->process(10);

		$this->assertSame(1, $stats['failed']);
		$this->assertSame(0, $stats['completed']);
		$this->assertSame([], $stats['errors']);
	}
}
