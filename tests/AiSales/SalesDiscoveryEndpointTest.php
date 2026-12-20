<?php

use App\AiSales\SalesDiscoveryEndpoint;
use PHPUnit\Framework\TestCase;

final class SalesDiscoveryEndpointTest extends TestCase
{
	public function testAuthorizeRejectsUnauthenticated(): void
	{
		$this->expectException(Exception::class);
		$this->expectExceptionMessage('Unauthorized access.');
		SalesDiscoveryEndpoint::authorize(
			fn() => [],
			fn() => true
		);
	}

	public function testAuthorizeRejectsWithoutPermission(): void
	{
		$this->expectException(Exception::class);
		$this->expectExceptionMessage('Permission denied.');
		SalesDiscoveryEndpoint::authorize(
			fn() => ['user_id' => 7],
			fn() => false
		);
	}

	public function testAuthorizeAcceptsSystemAdmin(): void
	{
		$userId = SalesDiscoveryEndpoint::authorize(
			fn() => ['user_id' => 7],
			fn($id, $permission) =>
				$permission === 'system_admin'
		);
		$this->assertSame(7, $userId);
	}

	public function testStatusMapping(): void
	{
		$this->assertSame(
			401,
			SalesDiscoveryEndpoint::statusFor(
				new Exception('Unauthorized access.')
			)
		);
		$this->assertSame(
			403,
			SalesDiscoveryEndpoint::statusFor(
				new Exception('Permission denied.')
			)
		);
		$this->assertSame(
			404,
			SalesDiscoveryEndpoint::statusFor(
				new Exception('Discovery job not found.')
			)
		);
		$this->assertSame(
			409,
			SalesDiscoveryEndpoint::statusFor(
				new DomainException('mismatch', 409)
			)
		);
		$this->assertSame(
			500,
			SalesDiscoveryEndpoint::statusFor(
				new RuntimeException('secret detail')
			)
		);
	}
}
