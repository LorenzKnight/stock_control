<?php

use App\AiSales\SalesOperationalNotifier;
use PHPUnit\Framework\TestCase;

final class SalesOperationalNotifierTest extends TestCase
{
	public function testOperationalPayloadIsMinimalAndWhitelisted(): void
	{
		$payloads = [];
		$notifier = new SalesOperationalNotifier(
			static function (array $payload) use (&$payloads): void {
				$payloads[] = $payload;
			}
		);

		$notifier->notifyOperationalStatus(
			42,
			'draft_job',
			'PROCESSING',
			7
		);
		$notifier->notifyOperationalStatus(
			42,
			'send',
			'SEND_UNCERTAIN',
			9
		);

		$this->assertSame(
			[
				[
					'type' =>
						'ai_sales.operational_status',
					'conversation_id' => 42,
					'kind' => 'draft_job',
					'status' => 'PROCESSING',
					'message_id' => 7
				],
				[
					'type' =>
						'ai_sales.operational_status',
					'conversation_id' => 42,
					'kind' => 'send',
					'status' => 'SEND_UNCERTAIN',
					'message_id' => 9
				]
			],
			$payloads
		);
	}

	public function testInvalidOperationalInputIsNotSent(): void
	{
		$calls = 0;
		$notifier = new SalesOperationalNotifier(
			static function (array $payload) use (&$calls): void {
				$calls++;
			}
		);

		// No conversation, unknown kind and unknown
		// (potentially sensitive) status text must
		// never reach the bridge.
		$notifier->notifyOperationalStatus(
			0,
			'draft_job',
			'PENDING',
			7
		);
		$notifier->notifyOperationalStatus(
			42,
			'email_body',
			'PENDING',
			7
		);
		$notifier->notifyOperationalStatus(
			42,
			'send',
			'token=secret123',
			7
		);

		$this->assertSame(0, $calls);
	}

	public function testSenderFailureNeverThrows(): void
	{
		$notifier = new SalesOperationalNotifier(
			static function (array $payload): void {
				throw new RuntimeException(
					'bridge down token=secret123'
				);
			}
		);

		// Must return normally: the persisted
		// operation stands and is never duplicated
		// because a refresh hint failed.
		$notifier->notifyOperationalStatus(
			42,
			'draft_job',
			'COMPLETED',
			7
		);
		$notifier->notifyNewInboundMessage();

		$this->addToAssertionCount(1);
	}

	public function testNewInboundPayloadIsUnchanged(): void
	{
		$payloads = [];
		$notifier = new SalesOperationalNotifier(
			static function (array $payload) use (&$payloads): void {
				$payloads[] = $payload;
			}
		);

		$notifier->notifyNewInboundMessage();

		$this->assertSame(
			[
				[
					'type' =>
						'ai_sales.new_inbound_message',
					'message' =>
						'AI Sales inbox updated'
				]
			],
			$payloads
		);
	}
}
