<?php

use App\AiSales\SalesCompanyRepository;
use App\AiSales\SalesResearchEndpoint;
use App\AiSales\SalesResearchJobRepository;

require_once('../inc/cors.php');
require_once('../logic/stock_be.php');

header('Content-Type: application/json');

/**
 * Queue an asynchronous research-only re-run/retry for an
 * existing prospect and answer HTTP 202 immediately; the
 * browser polls get_sales_research_status.php and
 * disconnecting does not cancel the job. Qualification,
 * contacts, leads and outreach are never started by this
 * path. The synchronous initial workflow
 * (research_sales_company.php) is unchanged: a prospect
 * whose first research has not run yet (PENDING) still
 * starts there.
 *
 * The browser binds its saved idempotency state to the
 * authenticated user before queueing and sends that id as
 * `expected_user_id`. It is never trusted as identity; it
 * is only compared with the session user, so a request
 * saved by one account can never be enqueued by another
 * after a logout/login in the same browser.
 */
try {
	if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
		throw new Exception('Method not allowed.');
	}
	$userId = SalesResearchEndpoint::authorize(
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
		strtoupper(
			trim((string)($company['research_status'] ?? ''))
		) === 'PENDING'
	) {
		throw new DomainException(
			'Initial company research has not run yet; ' .
			'use Start research for the first run.',
			409
		);
	}

	$key = trim((string)($input['idempotency_key'] ?? ''));
	if ($key === '') {
		$key = bin2hex(random_bytes(16));
	}
	$job = (new SalesResearchJobRepository())->enqueue(
		$userId,
		$salesCompanyId,
		$key
	);
	http_response_code(202);
	echo json_encode(
		[
			'success' => true,
			'message' => 'Company research queued.',
			'data' =>
				SalesResearchJobRepository::publicView($job),
		],
		JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
	);
} catch (Throwable $error) {
	SalesResearchEndpoint::sendError($error);
}
exit;
