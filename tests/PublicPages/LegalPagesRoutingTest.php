<?php

use PHPUnit\Framework\TestCase;

/**
 * Regression tests for the public legal pages and pricing copy.
 *
 * /{lang}/terms and /{lang}/gdpr returned the raw nginx 404 because the
 * generic language rewrite pointed at public/terms.php / public/gdpr.php,
 * which did not exist (content lives in public/pages/). The pricing label
 * also implied a per-employee price, while checkout charges the flat
 * package_price once per month (quantity 1 in Stripe).
 */
final class LegalPagesRoutingTest extends TestCase
{
	private function repoPath(string $relative): string
	{
		return dirname(__DIR__, 2) . '/' . $relative;
	}

	public function testLegalEntryPointsDelegateToFrontController(): void
	{
		foreach (['terms', 'gdpr'] as $page) {
			$entryPoint = $this->repoPath('public/' . $page . '.php');
			$this->assertFileExists($entryPoint);
			$this->assertStringContainsString(
				"require __DIR__ . '/stock.php';",
				(string) file_get_contents($entryPoint)
			);
			$this->assertFileExists($this->repoPath('public/pages/' . $page . '.php'));
		}
	}

	public function testNginxRoutesLegalPagesBeforeGenericLanguageSlug(): void
	{
		$conf = (string) file_get_contents($this->repoPath('.conf/nginx/default.conf'));

		$legalPos = strpos($conf, 'location ~ ^/(es|en|sv)/(terms|gdpr)/?$');
		$genericPos = strpos($conf, 'location ~ ^/(es|en|sv)/([a-zA-Z0-9_-]+)/?$');

		$this->assertNotFalse($legalPos);
		$this->assertNotFalse($genericPos);
		$this->assertLessThan($genericPos, $legalPos);
	}

	public function testPricingLabelSaysMonthlyTotalInEveryLanguage(): void
	{
		$i18n = (string) file_get_contents(
			$this->repoPath('public/logic/mini_language_switcher.php')
		);

		$this->assertStringContainsString("'per month in total'", $i18n);
		$this->assertStringContainsString("'por mes en total'", $i18n);
		$this->assertStringContainsString("'per månad totalt'", $i18n);

		$this->assertStringNotContainsString('per month and employees', $i18n);
		$this->assertStringNotContainsString('por mes y empleados', $i18n);
		$this->assertStringNotContainsString('per månad och anställda', $i18n);
	}
}
