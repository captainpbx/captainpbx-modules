<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainAi\Jobs;

use CaptainPbx\CaptainCore\Jobs\JobHandler;
use CaptainPbx\Modules\CaptainAi\Service\CaptainAiProcessor;

final class ProcessJobHandler implements JobHandler
{
    public function __construct(
        private readonly CaptainAiProcessor $processor,
    ) {
    }

    public function jobTypeId(): string
    {
        return 'captainai-process';
    }

    public function handle(string $runId, string $scopeKey): string
    {
        $totalProcessed = 0;
        $totalFailed = 0;
        // Time-budgeted drain for backlog under load
        $deadline = microtime(true) + 50;
        do {
            $r = $this->processor->drain(40);
            $totalProcessed += $r['processed'];
            $totalFailed += $r['failed'];
            if ($r['empty'] || $r['processed'] === 0) {
                break;
            }
        } while (microtime(true) < $deadline);

        return sprintf('processed=%d failed=%d', $totalProcessed, $totalFailed);
    }
}
