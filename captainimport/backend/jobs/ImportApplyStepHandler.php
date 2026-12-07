<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Jobs;

use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Jobs\JobHandler;
use CaptainPbx\Modules\CaptainImport\Service\ImportWorkerAuth;

final class ImportApplyStepHandler implements JobHandler
{
    public function __construct(
        private readonly ImportWorkerAuth $auth,
    ) {
    }

    public function jobTypeId(): string
    {
        return 'captainimport.apply_step';
    }

    public function handle(string $runId, string $scopeKey): string
    {
        $parts = explode(':', $scopeKey, 3);
        if (count($parts) < 3) {
            return 'noop';
        }
        $this->auth->bindApproved(TenantContext::forTenant($parts[0]), $parts[1], $parts[2]);

        return 'bound';
    }
}
