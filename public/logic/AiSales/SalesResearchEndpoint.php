<?php

namespace App\AiSales;

/**
 * Shared authentication and error mapping for the
 * asynchronous research-only re-run endpoints. Authorization
 * is the same root_access/system_admin gate as discovery and
 * the synchronous research endpoint; job reads are
 * additionally scoped to the owning user in the repository,
 * so another account's job is indistinguishable from a
 * missing one.
 */
class SalesResearchEndpoint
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
			'Research job not found.' => 404,
			'Sales company not found.' => 404,
			default => 500,
		};
	}

	public static function sendError(\Throwable $error): void
	{
		$status = self::statusFor($error);
		http_response_code($status);
		error_log(
			'AI Sales async research failed [' .
			get_class($error) . '] status=' . $status
		);
		$message = $status >= 500
			? 'Could not process company research. ' .
				'Please try again.'
			: $error->getMessage();
		echo json_encode(
			['success' => false, 'message' => $message],
			JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
		);
	}
}
