<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Jobs;

use CaptainPbx\CaptainCore\Jobs\JobHandler;
use CaptainPbx\Modules\CaptainImport\Service\ImportScanService;

final class ImportScanHandler implements JobHandler
{
    public function __construct(
        private readonly ImportScanService $scan,
    ) {
    }

    public function jobTypeId(): string
    {
        return 'captainimport.scan';
    }

    public function handle(string $runId, string $scopeKey): string
    {
        return $this->scan->run($scopeKey);
    }
}
