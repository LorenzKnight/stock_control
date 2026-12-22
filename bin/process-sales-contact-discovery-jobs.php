<?php
declare(strict_types=1);

use App\AiSales\AiSalesAgentClient;
use App\AiSales\SalesCompanyRepository;
use App\AiSales\SalesContactRepository;
use App\AiSales\SalesContactService;
use App\AiSales\SalesContactDiscoveryJobProcessor;
use App\AiSales\SalesContactDiscoveryJobRepository;

chdir(__DIR__ . '/../public/api');
require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../public/inc/env.php';
require_once __DIR__ . '/../public/logic/stock_be.php';

/**
 * Asynchronous verified contact-discovery worker. Run
 * from a dedicated PM2/cron worker every minute, separate
 * from the discovery, research and inbox workers, so a
 * contact-discovery run (PHP timeout 100s) cannot block
 * them. Apply migration
 * 005_ai_sales_contact_discovery.sql before deploying
 * code that enqueues jobs. The script has its own
 * non-blocking lock; job claiming is additionally atomic
 * in PostgreSQL, so overlapping workers are safe.
 */
$lock = fopen(
	sys_get_temp_dir() .
		'/allstockcontrol-ai-sales-contact-discovery.lock',
	'c'
);
if ($lock === false) {
	throw new RuntimeException('Could not open contact discovery lock.');
}
if (!flock($lock, LOCK_EX | LOCK_NB)) {
	echo 'AI Sales contact discovery worker already running.' . PHP_EOL;
	exit(0);
}

try {
	$limit = 10;
	foreach ($argv as $arg) {
		if (str_starts_with($arg, '--limit=')) {
			$limit = max(
				1,
				min(50, (int)substr($arg, 8))
			);
		}
	}
	$processor = new SalesContactDiscoveryJobProcessor(
		new SalesContactDiscoveryJobRepository(),
		new SalesCompanyRepository(),
		new SalesContactService(
			new SalesContactRepository()
		),
		new AiSalesAgentClient()
	);
	$stats = $processor->process($limit);
	echo json_encode(
		$stats,
		JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
	) . PHP_EOL;
	exit($stats['errors'] === [] ? 0 : 1);
} catch (Throwable $error) {
	error_log(
		'[AI Sales Contact Discovery] worker failed (' .
		(new ReflectionClass($error))->getShortName() . ').'
	);
	exit(1);
}
