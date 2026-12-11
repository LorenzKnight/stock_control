<?php

use PHPUnit\Framework\Attributes\DataProvider;

require_once __DIR__ . '/HttpTestCase.php';

/**
 * HTTP integration tests for the public legal pages.
 *
 * The test router emulates the production nginx routing WITHOUT the
 * dedicated legal-page location, proving that /terms, /gdpr and their
 * /{lang}/ variants work on the current production config through the
 * public/terms.php and public/gdpr.php entry points, with no nginx
 * change or reload required.
 */
final class LegalPagesHttpTest extends HttpTestCase
{
	#[DataProvider('legalPageProvider')]
	public function testLegalPageRespondsInExpectedLanguage(
		string $path,
		string $lang,
		string $title,
		string $heading
	): void {
		[$status, $body] = self::get($path);

		$this->assertSame(200, $status, 'GET ' . $path . ' should respond 200');
		$this->assertStringContainsString('lang="' . $lang . '"', $body);
		$this->assertStringContainsString($title, $body);
		$this->assertStringContainsString($heading, $body);
	}

	public static function legalPageProvider(): array
	{
		return [
			'terms without language prefix' => ['/terms', 'en', 'Terms of Use', '1. Introduction'],
			'terms in English' => ['/en/terms', 'en', 'Terms of Use', '1. Introduction'],
			'terms in Spanish' => ['/es/terms', 'es', 'Términos de uso', '1. Introducción'],
			'terms in Swedish' => ['/sv/terms', 'sv', 'Användarvillkor', '1. Inledning'],
			'terms in Swedish with trailing slash' => ['/sv/terms/', 'sv', 'Användarvillkor', '1. Inledning'],
			'gdpr without language prefix' => ['/gdpr', 'en', 'GDPR-policy', '1. Introduction'],
			'gdpr in English' => ['/en/gdpr', 'en', 'GDPR-policy', '1. Introduction'],
			'gdpr in Spanish' => ['/es/gdpr', 'es', 'Política del RGPD / DPA', '1. Introducción'],
			'gdpr in Swedish' => ['/sv/gdpr', 'sv', 'Integritetspolicy / GDPR', '1. Introduktion'],
		];
	}

	public function testUnknownSlugStillReturns404(): void
	{
		[$status] = self::get('/sv/does-not-exist');

		$this->assertSame(404, $status);
	}
}
