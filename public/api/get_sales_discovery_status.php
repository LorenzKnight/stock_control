<?php

use App\AiSales\SalesDiscoveryEndpoint;
use App\AiSales\SalesDiscoveryJobRepository;

require_once('../inc/cors.php');
require_once('../logic/stock_be.php');

header('Content-Type: application/json');

try {
	if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
		throw new Exception('Method not allowed.');
	}
	$userId = SalesDiscoveryEndpoint::authorize(
		'requireAuth',
		'check_user_permission'
	);
	$jobId = (int)($_GET['job_id'] ?? 0);
	if ($jobId <= 0) {
		throw new InvalidArgumentException(
			'Invalid discovery job ID.'
		);
	}
	$job = (new SalesDiscoveryJobRepository())
		->findForUser($jobId, $userId);
	if ($job === null) {
		throw new Exception('Discovery job not found.');
	}
	echo json_encode(
		[
			'success' => true,
			'data' => SalesDiscoveryJobRepository::publicView($job),
		],
		JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
	);
} catch (Throwable $error) {
	SalesDiscoveryEndpoint::sendError($error);
}
exit;
