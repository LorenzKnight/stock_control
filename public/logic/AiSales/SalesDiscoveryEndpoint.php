<?php

namespace App\AiSales;

/**
 * Shared authentication and error mapping for the asynchronous
 * prospect discovery endpoints.
 */
class SalesDiscoveryEndpoint
{
	public static function authorize(
		callable $requireAuth,
		callable $checkPermission
	): int {
		$authUser = $requireAuth();
		$userId = (int)($authUser['user_id'] ?? 0);
		if ($userId <= 0) {
			throw new \Exception('Unauthorized access.');
		}
		$allowed = $checkPermission($userId, 'root_access') ||
			$checkPermission($userId, 'system_admin');
		if (!$allowed) {
			throw new \Exception('Permission denied.');
		}
		return $userId;
	}

	public static function statusFor(\Throwable $error): int
	{
		$message = $error->getMessage();
		if (
			$error instanceof \DomainException &&
			$error->getCode() === 409
		) {
			return 409;
		}
		if ($error instanceof \InvalidArgumentException) {
			return 400;
		}
		return match ($message) {
			'Permission denied.' => 403,
			'Unauthorized access.' => 401,
			'Method not allowed.' => 405,
			'Discovery job not found.' => 404,
			default => 500,
		};
	}

	public static function sendError(\Throwable $error): void
	{
		$status = self::statusFor($error);
		http_response_code($status);
		error_log(
			'AI Sales discovery failed [' .
			get_class($error) . '] status=' . $status
		);
		$message = $status >= 500
			? 'Could not process prospect discovery. ' .
				'Please try again.'
			: $error->getMessage();
		echo json_encode(
			['success' => false, 'message' => $message],
			JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
		);
	}
}
