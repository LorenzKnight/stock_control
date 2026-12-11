<?php

use PHPUnit\Framework\TestCase;

/**
 * The pricing cards must not render signup buttons until the selected
 * package can be preserved through signup into checkout. The buttons
 * and their click handler were removed temporarily; this guards
 * against reintroducing them without that integration.
 */
final class PricingCardTemplateTest extends TestCase
{
	public function testPricingCardsHaveNoSignupButtons(): void
	{
		$actions = (string) file_get_contents(
			dirname(__DIR__, 2) . '/public/js/actions.js'
		);

		$this->assertStringNotContainsString('access-btn', $actions);
	}

	public function testPackageCacheAndPreloadRemain(): void
	{
		$actions = (string) file_get_contents(
			dirname(__DIR__, 2) . '/public/js/actions.js'
		);

		$this->assertStringContainsString('packagesCache', $actions);
		$this->assertStringContainsString('fetchPackagesHtml', $actions);
	}
}
