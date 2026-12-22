<?php

namespace App\AiSales;

/**
 * Shared authentication and error mapping for the
 * asynchronous verified contact-discovery endpoints.
 * Authorization is the same root_access/system_admin gate
 * as discovery and research; job reads are additionally
 * scoped to the owning user in the repository, so another
 * account's job is indistinguishable from a missing one.
 */
class SalesContactDiscoveryEndpoint
{
	public static function authorize(
		callable $requireAuth,
		callable $checkPermission
	): int {
		return SalesDiscoveryEndpoint::authorize(
			$requireAuth,
			$checkPermission
		);
	}

	/**
	 * Manual Find contacts / Re-run eligibility.
	 *
	 * Contact discovery precedes final qualification, so a
	 * completed (or non-LOW) qualification is NOT required:
	 * historical STALE, LOW and not-yet-qualified prospects
	 * are all eligible.  What is required is sufficient
	 * company identity: a name plus an official website /
	 * domain, or a name plus researched identity context
	 * (country/city/industry).  Automatic workflow
	 * restrictions (e.g. SKIPPED for LOW) live elsewhere
	 * and are untouched.
	 */
	public static function assertManualEligibility(
		array $company
	): void {
		$name = trim((string)(
			$company['company_name']
			?? $company['verified_name']
			?? ''
		));
		$website = trim((string)(
			$company['website'] ?? $company['domain'] ?? ''
		));
		$identityContext = trim(
			(string)($company['country'] ?? '') .
			(string)($company['city'] ?? '') .
			(string)($company['industry'] ?? '') .
			(string)($company['business_activity'] ?? '')
		);
		if (
			$name === ''
			|| ($website === '' && $identityContext === '')
		) {
			throw new \DomainException(
				'Company identity or official website ' .
				'information is required before contact ' .
				'discovery.',
				409
			);
		}
	}

	public static function statusFor(\Throwable $error): int
	{
		if (
			$error instanceof \DomainException &&
			in_array($error->getCode(), [403, 409], true)
		) {
			return $error->getCode();
		}
		if ($error instanceof \InvalidArgumentException) {
			return 400;
		}
		return match ($error->getMessage()) {
			'Permission denied.' => 403,
			'Unauthorized access.' => 401,
			'Method not allowed.' => 405,
			'Contact discovery job not found.' => 404,
			'Sales company not found.' => 404,
			default => 500,
		};
	}

	public static function sendError(\Throwable $error): void
	{
		$status = self::statusFor($error);
		http_response_code($status);
		error_log(
			'AI Sales contact discovery failed [' .
			get_class($error) . '] status=' . $status
		);
		$message = $status >= 500
			? 'Could not process contact discovery. ' .
				'Please try again.'
			: $error->getMessage();
		echo json_encode(
			['success' => false, 'message' => $message],
			JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
		);
	}
}
