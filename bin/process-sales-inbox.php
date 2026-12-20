<?php
declare(strict_types=1);

use App\AiSales\SalesMailboxClient;
use App\AiSales\SalesMailboxProcessor;
use App\AiSales\SalesMessageRepository;
use App\AiSales\SalesConversationRepository;
use App\AiSales\SalesLeadRepository;
use App\AiSales\SalesContactRepository;
use App\AiSales\SalesMessageService;
use App\AiSales\SalesAiDraftJobRepository;
use App\AiSales\SalesAiDraftJobProcessor;
use App\AiSales\SalesSchedulerRunner;

chdir(__DIR__ . '/../public/api');

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../public/inc/env.php';
require_once __DIR__ . '/../public/logic/stock_be.php';


$lockFile = fopen(
    sys_get_temp_dir() . '/allstockcontrol-ai-sales-inbox.lock',
    'c'
);

if ($lockFile === false) {
    throw new RuntimeException(
        'Could not open AI Sales inbox lock file.'
    );
}

if (!flock($lockFile, LOCK_EX | LOCK_NB)) {
    echo "AI Sales inbox synchronization already running." .
        PHP_EOL;
    fclose($lockFile);
    exit(0);
}


try {
    $messages = new SalesMessageRepository();
    $conversations = new SalesConversationRepository();
    $leads = new SalesLeadRepository();
    $contacts = new SalesContactRepository();

    $service = new SalesMessageService(
        $messages,
        $conversations,
        $leads
    );

    $processor = new SalesMailboxProcessor(
        new SalesMailboxClient(),
        $messages,
        $conversations,
        $contacts,
        $service
    );

    $dryRun = in_array(
        '--dry-run',
        $argv,
        true
    );

    $jobProcessor = new SalesAiDraftJobProcessor(
        new SalesAiDraftJobRepository(),
        $messages,
        $service
    );

    // Mailbox sync and job processing fail independently:
    // an IMAP failure never blocks pending jobs, and a
    // job failure never invalidates registered messages.
    $outcome = (new SalesSchedulerRunner())->run(
        fn (bool $dry) => $processor->process(50, $dry),
        function () use ($jobProcessor, $messages, $service) {
            // Recover interrupted sends to
            // SEND_UNCERTAIN; never initiates a send.
            $recovered = $messages->recoverStaleSending();

            $stats = $jobProcessor->process(50);
            $stats['post_send_reconciled'] =
                $service->reconcilePostSendPending();
            $stats['recovered_uncertain_sends'] =
                $recovered;

            return $stats;
        },
        $dryRun
    );

    echo json_encode(
        $outcome['result'],
        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
    ) . PHP_EOL;

    exit($outcome['exit_code']);

} catch (Throwable $e) {
    error_log(
        '[AI Sales Inbox] scheduler failed (' .
        (new ReflectionClass($e))->getShortName() . ').'
    );

    exit(1);
}