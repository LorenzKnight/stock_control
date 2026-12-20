<?php

use App\AiSales\SalesDiscoveryEndpoint;
use App\AiSales\SalesDiscoveryJobRepository;

require_once('../inc/cors.php');
require_once('../logic/stock_be.php');

header('Content-Type: application/json');

try {
	if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
		throw new Exception('Method not allowed.');
	}
	$userId = SalesDiscoveryEndpoint::authorize(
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
	$searches = $input['searches'] ?? null;
	$suggestions = $input['suggestions'] ?? [];
	if (!is_array($searches) || empty($searches)) {
		throw new InvalidArgumentException(
			'At least one company search is required.'
		);
	}
	if (!is_array($suggestions)) {
		throw new InvalidArgumentException(
			'Company suggestions must be an array.'
		);
	}
	$key = trim((string)($input['idempotency_key'] ?? ''));
	if ($key === '') {
		$key = bin2hex(random_bytes(16));
	}
	$job = (new SalesDiscoveryJobRepository())->enqueue(
		$userId,
		$key,
		[
			'searches' => array_values($searches),
			'suggestions' => array_values($suggestions),
		]
	);
	http_response_code(202);
	echo json_encode(
		[
			'success' => true,
			'message' => 'Prospect discovery queued.',
			'data' => SalesDiscoveryJobRepository::publicView($job),
		],
		JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
	);
} catch (Throwable $error) {
	SalesDiscoveryEndpoint::sendError($error);
}
exit;
