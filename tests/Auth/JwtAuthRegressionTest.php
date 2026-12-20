<?php

use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use PHPUnit\Framework\TestCase;

/**
 * PR S: authentication regression coverage for the firebase/php-jwt
 * major-version migration. The application issues HS256 access tokens
 * in login.php, refresh_token.php and verify_email.php, and verifies
 * them in public/inc/functions.php via JWT::decode() with an HS256 Key.
 * Refresh tokens and email-verification tokens are opaque random values
 * stored in the database, not JWTs, so they are unaffected by the
 * library upgrade.
 *
 * This suite must pass on firebase/php-jwt ^6.11 (before the upgrade)
 * and on ^7.0 (after it). The fixture token below was issued with
 * v6.11.1 and a test-only key; if a future major version stops
 * verifying it, existing sessions would be invalidated on deploy and
 * that must be reported before merging, never accepted silently.
 */
final class JwtAuthRegressionTest extends TestCase
{
	private const TEST_KEY = 'test-key-for-jwt-regression-test-key-for-jwt-regression-0123456789';

	/** Issued with firebase/php-jwt v6.11.1, HS256, exp 2100-01-01. */
	private const V6_FIXTURE_TOKEN = 'eyJ0eXAiOiJKV1QiLCJhbGciOiJIUzI1NiJ9.eyJpc3MiOiJhbGxzdG9ja2NvbnRyb2wuY29tIiwiaWF0IjoxNzY3MjI1NjAwLCJleHAiOjQxMDI0NDQ4MDAsInVzZXJfaWQiOjQyLCJlbWFpbCI6ImZpeHR1cmVAZXhhbXBsZS5jb20iLCJyYW5rIjoiYWRtaW4iLCJjb21wYW55X2lkIjo3fQ.fSnMH03e5tqEJv72vD_1E6c7y-DTDNd-ORHptL9g-pg';

	private function loginPayload(): array
	{
		$issuedAt = time();
		return [
			'iss' => 'allstockcontrol.com',
			'iat' => $issuedAt,
			'exp' => $issuedAt + 60 * 60 * 24,
			'user_id' => 42,
			'email' => 'fixture@example.com',
			'rank' => 'admin',
			'company_id' => 7,
		];
	}

	public function testLoginTokenRoundTripPreservesClaims(): void
	{
		$token = JWT::encode($this->loginPayload(), self::TEST_KEY, 'HS256');
		$decoded = JWT::decode($token, new Key(self::TEST_KEY, 'HS256'));

		$this->assertSame(42, $decoded->user_id);
		$this->assertSame('fixture@example.com', $decoded->email);
		$this->assertSame('admin', $decoded->rank);
		$this->assertSame(7, $decoded->company_id);
		$this->assertSame('allstockcontrol.com', $decoded->iss);
	}

	public function testTokenIssuedByV6StillVerifies(): void
	{
		$decoded = JWT::decode(
			self::V6_FIXTURE_TOKEN,
			new Key(self::TEST_KEY, 'HS256')
		);

		$this->assertSame(42, $decoded->user_id);
		$this->assertSame('fixture@example.com', $decoded->email);
		$this->assertSame(7, $decoded->company_id);
	}

	public function testExpiredTokenIsRejected(): void
	{
		$payload = $this->loginPayload();
		$payload['iat'] = time() - 7200;
		$payload['exp'] = time() - 3600;
		$token = JWT::encode($payload, self::TEST_KEY, 'HS256');

		$this->expectException(Exception::class);
		JWT::decode($token, new Key(self::TEST_KEY, 'HS256'));
	}

	public function testTamperedPayloadIsRejected(): void
	{
		$token = JWT::encode($this->loginPayload(), self::TEST_KEY, 'HS256');
		$parts = explode('.', $token);
		$payload = json_decode(
			base64_decode(strtr($parts[1], '-_', '+/')),
			true
		);
		$payload['user_id'] = 1;
		$parts[1] = rtrim(strtr(
			base64_encode((string) json_encode($payload)),
			'+/',
			'-_'
		), '=');

		$this->expectException(Exception::class);
		JWT::decode(implode('.', $parts), new Key(self::TEST_KEY, 'HS256'));
	}

	public function testWrongKeyIsRejected(): void
	{
		$token = JWT::encode($this->loginPayload(), self::TEST_KEY, 'HS256');

		$this->expectException(Exception::class);
		JWT::decode(
			$token,
			new Key(str_repeat('wrong-key-', 6) . '0123456789', 'HS256')
		);
	}

	public function testUnexpectedAlgorithmIsRejected(): void
	{
		$header = rtrim(strtr(base64_encode(
			(string) json_encode(['typ' => 'JWT', 'alg' => 'none'])
		), '+/', '-_'), '=');
		$payload = rtrim(strtr(base64_encode(
			(string) json_encode($this->loginPayload())
		), '+/', '-_'), '=');

		$this->expectException(Exception::class);
		JWT::decode(
			$header . '.' . $payload . '.',
			new Key(self::TEST_KEY, 'HS256')
		);
	}

	public function testMalformedTokenIsRejected(): void
	{
		$this->expectException(Exception::class);
		JWT::decode('not-a-jwt', new Key(self::TEST_KEY, 'HS256'));
	}
}
