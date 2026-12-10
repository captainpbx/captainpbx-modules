<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Jobs;

use CaptainPbx\CaptainCore\Jobs\JobHandler;
use CaptainPbx\Modules\CaptainImport\Service\ImportSshService;

final class ImportSshPullHandler implements JobHandler
{
    public function __construct(
        private readonly ImportSshService $ssh,
    ) {
    }

    public function jobTypeId(): string
    {
        return 'captainimport.ssh_pull';
    }

    public function handle(string $runId, string $scopeKey): string
    {
        return $this->ssh->run($scopeKey);
    }
}
