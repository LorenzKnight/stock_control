<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * HTTP integration tests for the public legal pages.
 *
 * Boots the PHP built-in server with tests/PublicPages/nginx_router.php,
 * which emulates the production nginx routing WITHOUT the dedicated
 * legal-page location added in this PR. Passing here proves that
 * /terms, /gdpr and their /{lang}/ variants already work on the current
 * production config through the public/terms.php and public/gdpr.php
 * entry points, with no nginx change or reload required.
 *
 * No new dependencies: requests use PHP streams, and the legal pages
 * render without database access (the DB connection is lazy).
 */
final class LegalPagesHttpTest extends TestCase
{
	/** @var resource|null */
	private static $serverProcess;

	private static string $baseUrl = '';

	private static string $serverLog = '';

	private static bool $createdEnvFile = false;

	public static function setUpBeforeClass(): void
	{
		$repoRoot = dirname(__DIR__, 2);

		try {
			self::ensureEnvFile($repoRoot);

			$port = self::freePort();
			self::$baseUrl = 'http://127.0.0.1:' . $port;
			self::$serverLog = (string) tempnam(sys_get_temp_dir(), 'asc-http-test-');

			$command = [
				PHP_BINARY,
				'-S',
				'127.0.0.1:' . $port,
				'-t',
				$repoRoot . '/public',
				__DIR__ . '/nginx_router.php',
			];

			$descriptors = [
				0 => ['file', '/dev/null', 'r'],
				1 => ['file', self::$serverLog, 'a'],
				2 => ['file', self::$serverLog, 'a'],
			];

			$env = array_merge(getenv() ?: [], ['APP_ENV' => 'local']);

			$process = proc_open($command, $descriptors, $pipes, $repoRoot, $env);
			if (!is_resource($process)) {
				self::fail('Could not start the PHP built-in server for HTTP tests.');
			}
			self::$serverProcess = $process;

			self::waitForServer($port);
		} catch (Throwable $e) {
			self::tearDownAfterClass();
			throw $e;
		}
	}

	public static function tearDownAfterClass(): void
	{
		if (is_resource(self::$serverProcess)) {
			proc_terminate(self::$serverProcess);
			proc_close(self::$serverProcess);
			self::$serverProcess = null;
		}

		if (self::$createdEnvFile) {
			@unlink(dirname(__DIR__, 2) . '/.env');
			self::$createdEnvFile = false;
		}

		if (self::$serverLog !== '' && is_file(self::$serverLog)) {
			@unlink(self::$serverLog);
		}
	}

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

	/**
	 * @return array{0: int, 1: string}
	 */
	private static function get(string $path): array
	{
		$context = stream_context_create([
			'http' => [
				'method' => 'GET',
				'header' => "Accept-Language: en\r\n",
				'ignore_errors' => true,
				'follow_location' => 0,
				'timeout' => 10,
			],
		]);

		$body = @file_get_contents(self::$baseUrl . $path, false, $context);

		$status = 0;
		foreach ($http_response_header ?? [] as $header) {
			if (preg_match('#^HTTP/\S+ (\d{3})#', $header, $matches)) {
				$status = (int) $matches[1];
			}
		}

		return [$status, (string) $body];
	}

	private static function freePort(): int
	{
		$socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
		if ($socket === false) {
			self::fail('Could not reserve a free port: ' . $errstr);
		}
		$name = (string) stream_socket_get_name($socket, false);
		fclose($socket);

		return (int) substr(strrchr($name, ':'), 1);
	}

	private static function waitForServer(int $port): void
	{
		$deadline = microtime(true) + 10;
		while (microtime(true) < $deadline) {
			$connection = @fsockopen('127.0.0.1', $port, $errno, $errstr, 1);
			if ($connection !== false) {
				fclose($connection);
				return;
			}
			usleep(100_000);
		}

		$log = is_file(self::$serverLog) ? (string) file_get_contents(self::$serverLog) : '';
		self::fail("PHP built-in server did not start on port $port. Log: $log");
	}

	/**
	 * public/inc/env.php throws when .env is missing (e.g. in CI).
	 * Create a minimal dummy one for the test run; the legal pages
	 * never open a database connection. An existing .env (local dev)
	 * is left untouched.
	 */
	private static function ensureEnvFile(string $repoRoot): void
	{
		$envPath = $repoRoot . '/.env';
		if (is_file($envPath)) {
			return;
		}

		$lines = [
			'DB_HOST_LOCAL=127.0.0.1',
			'DB_PORT_LOCAL=5432',
			'DB_NAME_LOCAL=allstockcontrol_test',
			'DB_USER_LOCAL=test',
			'DB_PASSWORD_LOCAL=test',
			'DB_HOST_PROD=127.0.0.1',
			'DB_PORT_PROD=5432',
			'DB_NAME_PROD=allstockcontrol_test',
			'DB_USER_PROD=test',
			'DB_PASSWORD_PROD=test',
		];

		if (file_put_contents($envPath, implode("\n", $lines) . "\n") === false) {
			self::fail('Could not create a temporary .env for HTTP tests.');
		}
		self::$createdEnvFile = true;
	}
}
