<?php

use PHPUnit\Framework\TestCase;

/**
 * UI contract for the Company Research card: every
 * translation key the card asks for must exist in EN, ES
 * and SV and must be delivered by get_sales_companies.php,
 * so no language silently falls back to English.
 */
final class AiSalesResearchUiTranslationsTest extends TestCase
{
	public function testResearchCardKeysAreTranslatedAndDelivered(): void
	{
		$root = dirname(__DIR__, 2);
		$js = file_get_contents(
			$root . '/public/js/sys-admin/aiSales.js'
		);
		$switcher = file_get_contents(
			$root . '/public/logic/mini_language_switcher.php'
		);
		$api = file_get_contents(
			$root . '/public/api/get_sales_companies.php'
		);
		$this->assertIsString($js);
		$this->assertIsString($switcher);
		$this->assertIsString($api);

		preg_match_all(
			"/researchTr\\(\\s*'([a-z_]+)'/",
			$js,
			$matches
		);
		$keys = array_unique($matches[1]);

		// Dynamic keys: field_*, state_* and strength_*.
		foreach (
			[
				'verified_name',
				'country',
				'country_code',
				'city',
				'industry',
				'business_activity',
				'language',
				'description',
			] as $field
		) {
			$keys[] = 'field_' . $field;
		}
		foreach (['verified', 'inferred', 'unknown'] as $state) {
			$keys[] = 'state_' . $state;
		}
		foreach (
			['manual', 'official', 'external', 'inferred', 'unknown']
			as $strength
		) {
			$keys[] = 'strength_' . $strength;
		}

		$this->assertNotEmpty($keys);
		foreach (array_unique($keys) as $key) {
			$this->assertGreaterThanOrEqual(
				3,
				substr_count($switcher, "'ai_sales_{$key}'"),
				"ai_sales_{$key} must exist in EN, ES and SV"
			);
			$this->assertStringContainsString(
				"\"{$key}\" => tr(\"ai_sales_{$key}\"",
				$api,
				"{$key} must be delivered to the research card"
			);
		}
	}
}
