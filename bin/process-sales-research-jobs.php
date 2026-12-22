<?php
declare(strict_types=1);

use App\AiSales\AiSalesAgentClient;
use App\AiSales\SalesCompanyRepository;
use App\AiSales\SalesCompanyService;
use App\AiSales\SalesResearchJobProcessor;
use App\AiSales\SalesResearchJobRepository;

chdir(__DIR__ . '/../public/api');
require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../public/inc/env.php';
require_once __DIR__ . '/../public/logic/stock_be.php';

/**
 * Asynchronous research-only re-run worker. Run from a
 * dedicated PM2/cron worker every minute, separate from the
 * discovery and inbox workers, so a research run (PHP
 * timeout 100s) cannot block them. Apply migration
 * 004_ai_sales_research_jobs.sql before deploying code
 * that enqueues jobs. The script has its own non-blocking
 * lock; job claiming is additionally atomic in PostgreSQL,
 * so overlapping workers are safe.
 */
$lock = fopen(
	sys_get_temp_dir() .
		'/allstockcontrol-ai-sales-research.lock',
	'c'
);
if ($lock === false) {
	throw new RuntimeException('Could not open research lock.');
}
if (!flock($lock, LOCK_EX | LOCK_NB)) {
	echo 'AI Sales research worker already running.' . PHP_EOL;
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
	$companies = new SalesCompanyRepository();
	$processor = new SalesResearchJobProcessor(
		new SalesResearchJobRepository(),
		$companies,
		new SalesCompanyService($companies),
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
		'[AI Sales Research] worker failed (' .
		(new ReflectionClass($error))->getShortName() . ').'
	);
	exit(1);
}
