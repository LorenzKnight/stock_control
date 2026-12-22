<?php

use PHPUnit\Framework\TestCase;

/**
 * UI asset contract for AI Sales on system-admin.php.
 *
 * styles.css @imports sys-admin.css without a version and
 * is itself versioned only by its own mtime, so a
 * sys-admin.css-only change used to keep serving the
 * cached stylesheet next to freshly versioned JS (new
 * markup, stale CSS, oversized unstyled SVG icons).
 * sys-admin.css must therefore be linked explicitly,
 * versioned by its own mtime, after styles.css.
 *
 * Every inline SVG in aiSales.js must carry explicit
 * width/height attributes and a scoped icon class, and
 * sys-admin.css must cap those classes, so icons stay
 * 16-24px even with a stale or global stylesheet.
 */
final class AiSalesUiAssetsTest extends TestCase
{
	public function testSysAdminCssIsVersionedByOwnMtime(): void
	{
		$root = dirname(__DIR__, 2);
		$page = file_get_contents(
			$root . '/public/system-admin.php'
		);
		$this->assertIsString($page);

		$this->assertStringContainsString(
			"filemtime(\$_SERVER['DOCUMENT_ROOT']" .
				" . '/css/sys-admin.css')",
			$page,
			'sys-admin.css must be versioned by its own mtime'
		);
		$stylesPos = strpos(
			$page,
			'href="css/styles.css?v='
		);
		$sysAdminPos = strpos(
			$page,
			'href="css/sys-admin.css?v='
		);
		$this->assertNotFalse($stylesPos);
		$this->assertNotFalse(
			$sysAdminPos,
			'sys-admin.css must be linked explicitly'
		);
		$this->assertGreaterThan(
			$stylesPos,
			$sysAdminPos,
			'versioned sys-admin.css must load after ' .
				'styles.css so it wins over the stale ' .
				'@import copy'
		);
	}

	public function testEveryAiSalesSvgHasExplicitSize(): void
	{
		$root = dirname(__DIR__, 2);
		$js = file_get_contents(
			$root . '/public/js/sys-admin/aiSales.js'
		);
		$this->assertIsString($js);

		preg_match_all('/<svg\b[^>]*>/', $js, $matches);
		$this->assertNotEmpty($matches[0]);
		foreach ($matches[0] as $tag) {
			$this->assertMatchesRegularExpression(
				'/\bwidth="\d+"/',
				$tag,
				'SVG without explicit width: ' . $tag
			);
			$this->assertMatchesRegularExpression(
				'/\bheight="\d+"/',
				$tag,
				'SVG without explicit height: ' . $tag
			);
			$this->assertMatchesRegularExpression(
				'/class="ai-sales-(research-)?icon"/',
				$tag,
				'SVG without scoped icon class: ' . $tag
			);
		}
	}

	public function testIconCssCapsScopedSizes(): void
	{
		$root = dirname(__DIR__, 2);
		$css = file_get_contents(
			$root . '/public/css/sys-admin.css'
		);
		$this->assertIsString($css);

		$this->assertMatchesRegularExpression(
			'/\.ai-sales-icon,\s*\.ai-sales-research-icon\s*\{[^}]*' .
				'max-width:\s*24px;[^}]*max-height:\s*24px;[^}]*' .
				'flex:\s*0 0 auto;/s',
			$css,
			'scoped icon guard with 24px caps is required'
		);
		// No research icon rule may exceed the section cap.
		preg_match_all(
			'/\.ai-sales-research[^{]*\{([^}]*)\}/',
			$css,
			$rules
		);
		foreach ($rules[1] as $body) {
			if (
				preg_match_all(
					'/(?:^|;)\s*(?:width|height):\s*(\d+)px/',
					$body,
					$sizes
				) > 0
			) {
				foreach ($sizes[1] as $size) {
					$this->assertLessThanOrEqual(
						40,
						(int) $size,
						'research rule size too large: ' .
							trim($body)
					);
				}
			}
		}
	}
}
