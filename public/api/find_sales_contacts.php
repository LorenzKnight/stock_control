<?php

use App\AiSales\SalesCompanyRepository;
use App\AiSales\SalesContactDiscoveryEndpoint;
use App\AiSales\SalesContactDiscoveryJobRepository;

require_once('../inc/cors.php');
require_once('../logic/stock_be.php');

header('Content-Type: application/json');

/**
 * Queue asynchronous verified contact discovery for an
 * existing prospect and answer HTTP 202 immediately; the
 * browser polls get_sales_contact_discovery_status.php and
 * disconnecting does not cancel the job.
 *
 * This replaces the former synchronous contact search,
 * which also created a lead/conversation and generated
 * outreach inline. Discovery now only finds and persists
 * verified contacts: lead creation and outreach are never
 * started by this path (human approval still gates any
 * commercial email).
 *
 * Request compatibility: POST JSON {sales_company_id,
 * idempotency_key?, expected_user_id?}. The browser binds
 * its saved idempotency state to the authenticated user
 * before queueing and sends that id as `expected_user_id`.
 * It is never trusted as identity; it is only compared
 * with the session user, so a request saved by one
 * account can never be enqueued by another after a
 * logout/login in the same browser.
 */
try {
	if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
		throw new Exception('Method not allowed.');
	}
	$userId = SalesContactDiscoveryEndpoint::authorize(
		'requireAuth',
		'check_user_permission'
	);
	$input = json_decode(
		file_get_contents('php://input'),
		true
	);
	if (!is_array($input)) {
		throw new InvalidArgumentException(
			'Invalid JSON input.'
		);
	}
	if (
		array_key_exists('expected_user_id', $input) &&
		(int)$input['expected_user_id'] !== $userId
	) {
		throw new DomainException(
			'Permission denied.',
			403
		);
	}
	$salesCompanyId =
		(int)($input['sales_company_id'] ?? 0);
	if ($salesCompanyId <= 0) {
		throw new InvalidArgumentException(
			'Invalid sales company ID.'
		);
	}

	$company = (new SalesCompanyRepository())
		->findById($salesCompanyId);
	if ($company === null) {
		throw new Exception('Sales company not found.');
	}
	if (
		($company['qualification_status'] ?? null)
			!== 'COMPLETED'
	) {
		throw new DomainException(
			'Company qualification must be completed ' .
			'before contact discovery.',
			409
		);
	}
	if (
		($company['qualification_level'] ?? null)
			=== 'LOW'
	) {
		throw new DomainException(
			'Low-qualified companies are not eligible ' .
			'for automatic contact discovery.',
			409
		);
	}

	$key = trim((string)($input['idempotency_key'] ?? ''));
	if ($key === '') {
		$key = bin2hex(random_bytes(16));
	}
	$job = (new SalesContactDiscoveryJobRepository())
		->enqueue(
			$userId,
			$salesCompanyId,
			$key
		);
	http_response_code(202);
	echo json_encode(
		[
			'success' => true,
			'message' => 'Contact discovery queued.',
			'data' =>
				SalesContactDiscoveryJobRepository::publicView(
					$job
				),
		],
		JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
	);
} catch (Throwable $error) {
	SalesContactDiscoveryEndpoint::sendError($error);
}
exit;
