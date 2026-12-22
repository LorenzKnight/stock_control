<?php

use App\AiSales\SalesResearchEndpoint;
use App\AiSales\SalesResearchJobRepository;

require_once('../inc/cors.php');
require_once('../logic/stock_be.php');

header('Content-Type: application/json');

/**
 * Poll one asynchronous research job by job_id, or recover
 * the caller's latest job for a company by
 * sales_company_id (refresh recovery when browser state was
 * cleared). Reads are scoped to the authenticated owner:
 * another account's job returns the same 404 as a missing
 * one, with no diagnostics or status leaked.
 */
try {
	if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
		throw new Exception('Method not allowed.');
	}
	$userId = SalesResearchEndpoint::authorize(
		'requireAuth',
		'check_user_permission'
	);
	$repository = new SalesResearchJobRepository();
	$jobId = (int)($_GET['job_id'] ?? 0);
	$salesCompanyId =
		(int)($_GET['sales_company_id'] ?? 0);

	if ($jobId > 0) {
		$job = $repository->findForUser($jobId, $userId);
	} elseif ($salesCompanyId > 0) {
		$job = $repository->findLatestForUserCompany(
			$userId,
			$salesCompanyId
		);
	} else {
		throw new InvalidArgumentException(
			'Invalid research job ID.'
		);
	}

	if ($job === null) {
		throw new Exception('Research job not found.');
	}
	echo json_encode(
		[
			'success' => true,
			'data' =>
				SalesResearchJobRepository::publicView($job),
		],
		JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
	);
} catch (Throwable $error) {
	SalesResearchEndpoint::sendError($error);
}
exit;
