<?php

use PHPUnit\Framework\Attributes\DataProvider;

require_once __DIR__ . '/HttpTestCase.php';

/**
 * HTTP integration tests for the pricing section on the home page.
 *
 * The employee-size selector must cover every company size without
 * gaps or overlaps: Business covers up to 10 members and Growth up
 * to 20, so the second group is "11+", not "20+" (a company with
 * 11-19 employees previously matched neither label).
 */
final class PricingSectionHttpTest extends HttpTestCase
{
	#[DataProvider('homeProvider')]
	public function testPricingSelectorCoversAllCompanySizes(string $path): void
	{
		[$status, $body] = self::get($path);

		$this->assertSame(200, $status, 'GET ' . $path . ' should respond 200');
		$this->assertStringContainsString('>0 - 10</label>', $body);
		$this->assertStringContainsString('>11+</label>', $body);
		$this->assertStringNotContainsString('>20+</label>', $body);
		$this->assertStringContainsString(
			'id="group-pack-2" name="group-pack" value="11"',
			$body
		);
	}

	public static function homeProvider(): array
	{
		return [
			'home in Swedish' => ['/sv'],
			'home in English' => ['/en'],
			'home in Spanish' => ['/es'],
		];
	}
}
