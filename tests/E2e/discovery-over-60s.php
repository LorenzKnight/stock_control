<?php
declare(strict_types=1);

/**
 * Reproducible end-to-end check: discovery taking longer
 * than 60 seconds completes even though the initiating
 * client disconnects immediately after enqueueing.
 *
 * Scope: this uses a simulated (fake) provider that sleeps
 * in a separate worker process. It exercises the durable
 * PostgreSQL job, worker claiming and result persistence,
 * but it does NOT exercise actual browser HTTP requests,
 * the enqueue/status endpoints, or external providers.
 *
 * Requires the guarded isolated test database:
 *   AI_SALES_PG_TESTS=1 AI_SALES_PG_HOST=127.0.0.1 \
 *   AI_SALES_PG_PORT=55432 AI_SALES_PG_DB=allstockcontrol_test \
 *   AI_SALES_PG_USER=postgres AI_SALES_PG_PASSWORD=test \
 *   php tests/E2e/discovery-over-60s.php
 *
 * Optional: DISCOVERY_E2E_DELAY_SECONDS (default 65).
 * The schema dump must already be applied to the test DB.
 */

use App\AiSales\AiSalesAgentClient;
use App\AiSales\SalesDiscoveryJobProcessor;
use App\AiSales\SalesDiscoveryJobRepository;

$allowedHosts = [
	'127.0.0.1',
	'localhost',
	'::1',
	'postgres',
	'postgres-db',
];
$requiredEnv = [
	'AI_SALES_PG_HOST',
	'AI_SALES_PG_PORT',
	'AI_SALES_PG_DB',
	'AI_SALES_PG_USER',
	'AI_SALES_PG_PASSWORD',
];
$missingEnv = array_filter(
	$requiredEnv,
	fn($name) => !getenv($name)
);
if (getenv('AI_SALES_PG_TESTS') !== '1' ||
	getenv('AI_SALES_PG_DB') !== 'allstockcontrol_test' ||
	$missingEnv ||
	!in_array(
		getenv('AI_SALES_PG_HOST'),
		$allowedHosts,
		true
	)) {
	fwrite(
		STDERR,
		"Refusing: isolated/local guarded test DB " .
		"required.\n"
	);
	exit(2);
}

require_once __DIR__ . '/../../vendor/autoload.php';

$connection = pg_connect(sprintf(
	'host=%s port=%s dbname=%s user=%s password=%s',
	getenv('AI_SALES_PG_HOST'),
	getenv('AI_SALES_PG_PORT'),
	getenv('AI_SALES_PG_DB'),
	getenv('AI_SALES_PG_USER'),
	getenv('AI_SALES_PG_PASSWORD')
));
if ($connection === false) {
	fwrite(STDERR, "Could not connect to test DB.\n");
	exit(2);
}
$GLOBALS['sql'] = $connection;
$delay = max(
	1,
	(int)(getenv('DISCOVERY_E2E_DELAY_SECONDS') ?: 65)
);

// Worker mode: separate process, slow fake provider.
if (($argv[1] ?? '') === '--worker') {
	$client = new class($delay) extends AiSalesAgentClient {
		public function __construct(private int $delay)
		{
		}

		public function discoverCompanies(array $request, ?int $timeout = null): array
		{
			sleep($this->delay);
			return [['name' => 'Slow Discovery Co']];
		}
	};
	$processor = new SalesDiscoveryJobProcessor(
		new SalesDiscoveryJobRepository(),
		$client,
		fn() => null
	);
	$stats = $processor->process(1);
	echo json_encode($stats) . PHP_EOL;
	exit($stats['completed'] === 1 ? 0 : 1);
}

$user = pg_fetch_assoc(pg_query(
	$connection,
	"INSERT INTO users (name) VALUES ('E2E Discovery') " .
	'RETURNING user_id'
));
$userId = (int)$user['user_id'];
$repository = new SalesDiscoveryJobRepository();
$started = microtime(true);
$job = $repository->enqueue(
	$userId,
	'e2e-' . bin2hex(random_bytes(8)),
	[
		'searches' => [[
			'country' => 'Mexico',
			'city' => 'Guadalajara',
			'industry' => 'Logistics',
			'limit' => 5,
		]],
		'suggestions' => [],
	]
);
$enqueueSeconds = microtime(true) - $started;
echo 'Enqueued job ' . $job['sales_discovery_job_id'] .
	' in ' . number_format($enqueueSeconds, 3) . "s\n";

// Start the worker, then "disconnect": this process only
// polls the durable job afterwards, like a later browser.
$process = proc_open(
	[PHP_BINARY, __FILE__, '--worker'],
	[1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
	$pipes,
	null,
	array_merge(getenv(), [
		'DISCOVERY_E2E_DELAY_SECONDS' => (string)$delay,
	])
);
if (!is_resource($process)) {
	fwrite(STDERR, "Could not start worker.\n");
	exit(1);
}
$deadline = time() + $delay + 60;
$completed = null;
while (time() < $deadline) {
	$current = $repository->findForUser(
		(int)$job['sales_discovery_job_id'],
		$userId
	);
	if ($current['status'] === 'COMPLETED') {
		$completed = $current;
		break;
	}
	if ($current['status'] === 'FAILED') {
		break;
	}
	sleep(3);
}
$workerOutput = stream_get_contents($pipes[1]);
fclose($pipes[1]);
fclose($pipes[2]);
$workerExit = proc_close($process);
$total = microtime(true) - $started;
echo 'Worker: ' . trim((string)$workerOutput) . PHP_EOL;
echo 'Total: ' . number_format($total, 1) . "s\n";
if ($completed === null || $workerExit !== 0) {
	fwrite(STDERR, "E2E FAILED\n");
	exit(1);
}
$name = $completed['result_payload']['companies'][0]['name'];
echo "E2E OK: {$name}\n";
