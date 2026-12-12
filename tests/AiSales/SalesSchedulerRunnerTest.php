<?php

use App\AiSales\SalesSchedulerRunner;
use PHPUnit\Framework\TestCase;

final class SalesSchedulerRunnerTest extends TestCase
{
	public function testImapFailureDoesNotBlockJobs(): void
	{
		$outcome = (new SalesSchedulerRunner())->run(
			function (bool $dryRun): array {
				throw new RuntimeException(
					'IMAP unavailable password=hunter2'
				);
			},
			fn (): array => [
				'completed' => 2,
				'errors' => []
			],
			false
		);

		$this->assertSame(
			2,
			$outcome['result']['draft_jobs']['completed']
		);
		$this->assertSame(1, $outcome['exit_code']);
		$this->assertStringNotContainsString(
			'hunter2',
			json_encode($outcome['result'])
		);
	}

	public function testJobFailureKeepsMailboxResult(): void
	{
		$outcome = (new SalesSchedulerRunner())->run(
			fn (bool $dryRun): array => [
				'processed' => 3,
				'errors' => []
			],
			function (): array {
				throw new RuntimeException(
					'Queue unavailable'
				);
			},
			false
		);

		$this->assertSame(
			3,
			$outcome['result']['mailbox']['processed']
		);
		$this->assertSame(1, $outcome['exit_code']);
	}

	public function testDryRunNeverProcessesJobs(): void
	{
		$jobsCalled = false;

		$outcome = (new SalesSchedulerRunner())->run(
			fn (bool $dryRun): array => [
				'matched' => 1,
				'errors' => []
			],
			function () use (&$jobsCalled): array {
				$jobsCalled = true;
				return ['errors' => []];
			},
			true
		);

		$this->assertFalse($jobsCalled);
		$this->assertArrayNotHasKey(
			'draft_jobs',
			$outcome['result']
		);
		$this->assertSame(0, $outcome['exit_code']);
	}
}
