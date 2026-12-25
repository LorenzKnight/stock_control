<?php

use App\AiSales\SalesCompanyRepository;
use App\AiSales\SalesContactDiscoveryEndpoint;
use App\AiSales\SalesContactDiscoveryJobRepository;

require_once('../inc/cors.php');
require_once('../logic/stock_be.php');

header('Content-Type: application/json');

/**
 * Poll one asynchronous contact-discovery job by job_id, or recover
 * the caller's latest job for a company by
 * sales_company_id (refresh recovery when browser state was
 * cleared). Reads are scoped to the authenticated owner:
 * an explicit job_id that is missing or another account's
 * returns the same 404, with no diagnostics or status
 * leaked. A company-level lookup for an existing company
 * with no job for this user yet is not an error: it
 * answers HTTP 200 with the explicit empty view
 * (has_job=false, job_id/status null). A nonexistent
 * company is a 404.
 *
 * `?current_user=1` returns only the authenticated user id.
 * The browser calls it immediately before queueing so the
 * saved idempotency state is bound to that account before
 * the enqueue POST; a lost 202 can then only ever be
 * resubmitted by the same account.
 */
try {
	if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
		throw new Exception('Method not allowed.');
	}
	$userId = SalesContactDiscoveryEndpoint::authorize(
		'requireAuth',
		'check_user_permission'
	);
	if (($_GET['current_user'] ?? '') === '1') {
		echo json_encode(
			[
				'success' => true,
				'data' => ['user_id' => $userId],
			],
			JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
		);
		exit;
	}
	$repository = new SalesContactDiscoveryJobRepository();
	$jobId = (int)($_GET['job_id'] ?? 0);
	$salesCompanyId =
		(int)($_GET['sales_company_id'] ?? 0);

	if ($jobId > 0) {
		$job = $repository->findForUser($jobId, $userId);
	} elseif ($salesCompanyId > 0) {
		$company = (new SalesCompanyRepository())
			->findById($salesCompanyId);
		if ($company === null) {
			throw new Exception(
				'Sales company not found.'
			);
		}
		$job = $repository->findLatestForUserCompany(
			$userId,
			$salesCompanyId
		);
	} else {
		throw new InvalidArgumentException(
			'Invalid contact discovery job ID.'
		);
	}

	$data = SalesContactDiscoveryEndpoint::statusData(
		$job,
		$jobId > 0,
		$salesCompanyId,
		$userId
	);
	http_response_code(200);
	echo json_encode(
		[
			'success' => true,
			'data' => $data,
		],
		JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
	);
} catch (Throwable $error) {
	SalesContactDiscoveryEndpoint::sendError($error);
}
exit;
