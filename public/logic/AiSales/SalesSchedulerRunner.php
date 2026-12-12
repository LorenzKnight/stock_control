<?php
namespace App\AiSales;

/**
 * Runs one scheduler cycle: mailbox synchronization and
 * draft job processing are independent operations. A
 * failure in one never prevents the other, and already
 * registered inbound messages are never invalidated by
 * a job-processing failure.
 */
class SalesSchedulerRunner
{
    /**
     * @param callable $mailboxProcess fn(bool $dryRun): array
     * @param callable $jobProcess fn(): array
     * @return array{result: array, exit_code: int}
     */
    public function run(
        callable $mailboxProcess,
        callable $jobProcess,
        bool $dryRun
    ): array {
        $result = [];
        $errors = [];

        try {
            $result['mailbox'] = $mailboxProcess($dryRun);
            $errors = array_merge(
                $errors,
                $result['mailbox']['errors'] ?? []
            );
        } catch (\Throwable $e) {
            $result['mailbox'] = [
                'errors' => [[
                    'error' => 'Mailbox synchronization ' .
                        'failed (' .
                        (new \ReflectionClass($e))
                            ->getShortName() . ').'
                ]]
            ];
            $errors[] = $result['mailbox']['errors'][0];
        }

        // Dry runs never register or generate jobs.
        if (!$dryRun) {
            try {
                $result['draft_jobs'] = $jobProcess();
                $errors = array_merge(
                    $errors,
                    $result['draft_jobs']['errors'] ?? []
                );
            } catch (\Throwable $e) {
                $result['draft_jobs'] = [
                    'errors' => [[
                        'error' => 'Draft job processing ' .
                            'failed (' .
                            (new \ReflectionClass($e))
                                ->getShortName() . ').'
                    ]]
                ];
                $errors[] =
                    $result['draft_jobs']['errors'][0];
            }
        }

        $result['errors'] = $errors;

        return [
            'result' => $result,
            'exit_code' => $errors === [] ? 0 : 1
        ];
    }
}
