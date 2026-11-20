<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Recordings\Jobs;

use CaptainPbx\Modules\Recordings\Service\RecordingsCloud;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Jobs\JobHandler;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;

final class CloudSyncJobHandler implements JobHandler
{
    public function __construct(
        private readonly RecordingsCloud $cloud,
        private readonly TenantLookup $tenants,
    ) {
    }

    public function jobTypeId(): string
    {
        return 'recordings-cloud-sync';
    }

    public function handle(string $runId, string $scopeKey): string
    {
        $n = 0;
        foreach ($this->tenants->activeTenants() as $tenant) {
            $n += $this->cloud->syncTenant(TenantContext::forTenant((string) $tenant['id']));
        }

        return sprintf('uploaded=%d', $n);
    }
}
