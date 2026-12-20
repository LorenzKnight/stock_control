<?php
declare(strict_types=1);

use App\AiSales\AiSalesAgentClient;
use App\AiSales\SalesDiscoveryJobProcessor;
use App\AiSales\SalesDiscoveryJobRepository;

chdir(__DIR__ . '/../public/api');
require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../public/inc/env.php';
require_once __DIR__ . '/../public/logic/stock_be.php';

$lock = fopen(
	sys_get_temp_dir() .
		'/allstockcontrol-ai-sales-discovery.lock',
	'c'
);
if ($lock === false) {
	throw new RuntimeException('Could not open discovery lock.');
}
if (!flock($lock, LOCK_EX | LOCK_NB)) {
	echo 'AI Sales discovery worker already running.' . PHP_EOL;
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
	$processor = new SalesDiscoveryJobProcessor(
		new SalesDiscoveryJobRepository(),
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
		'[AI Sales Discovery] worker failed (' .
		(new ReflectionClass($error))->getShortName() . ').'
	);
	exit(1);
}
