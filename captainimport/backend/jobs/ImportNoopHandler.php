<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Jobs;

use CaptainPbx\CaptainCore\Jobs\JobHandler;

abstract class ImportNoopHandler implements JobHandler
{
    public function handle(string $runId, string $scopeKey): string
    {
        return 'noop';
    }
}
