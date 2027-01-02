<?php
declare(strict_types=1);

use App\AiSales\AiSalesAgentClient;
use App\AiSales\SalesCompanyRepository;
use App\AiSales\SalesContactRepository;
use App\AiSales\SalesConversationRepository;
use App\AiSales\SalesLeadRepository;
use App\AiSales\SalesMessageRepository;
use App\AiSales\SalesMessageService;
use App\AiSales\SalesOutreachJobProcessor;
use App\AiSales\SalesOutreachJobRepository;

chdir(__DIR__ . '/../public/api');
require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../public/inc/env.php';
require_once __DIR__ . '/../public/logic/stock_be.php';

/**
 * Asynchronous outreach generation worker (initial,
 * regenerate and deterministic follow-up scheduling/
 * generation in the same cycle).
 * Run via dedicated PM2/cron every minute. Apply
 * migrations 007 and 011 before deploying code that
 * enqueues jobs. Generates PENDING_APPROVAL drafts
 * only; never approves or sends.
 */
$lock = fopen(
	sys_get_temp_dir()
		. '/allstockcontrol-ai-sales-outreach.lock',
	'c'
);
if ($lock === false) {
	throw new RuntimeException('Could not open outreach lock.');
}
if (!flock($lock, LOCK_EX | LOCK_NB)) {
	echo 'AI Sales outreach worker already running.' . PHP_EOL;
	exit(0);
}

try {
	$limit = 10;
	foreach ($argv as $arg) {
		if (str_starts_with($arg, '--limit=')) {
			$limit = max(1, min(50, (int)substr($arg, 8)));
		}
	}
	$messages = new SalesMessageService(
		new SalesMessageRepository(),
		new SalesConversationRepository(),
		new SalesLeadRepository(),
		new SalesCompanyRepository(),
		new SalesContactRepository(),
		new AiSalesAgentClient()
	);
	$processor = new SalesOutreachJobProcessor(
		new SalesOutreachJobRepository(),
		$messages
	);
	$stats = $processor->process($limit);
	echo json_encode(
		$stats,
		JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
	) . PHP_EOL;
	exit($stats['errors'] === [] ? 0 : 1);
} catch (Throwable $error) {
	error_log(
		'[AI Sales Outreach] worker failed ('
		. (new ReflectionClass($error))->getShortName() . ').'
	);
	exit(1);
}
