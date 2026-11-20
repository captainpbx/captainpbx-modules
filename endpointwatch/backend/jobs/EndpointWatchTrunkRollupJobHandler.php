<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\EndpointWatch\Jobs;

use CaptainPbx\Modules\EndpointWatch\Service\TrunkHistoryService;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Jobs\JobHandler;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;

final class EndpointWatchTrunkRollupJobHandler implements JobHandler
{
    public function __construct(
        private readonly TenantLookup $tenants,
        private readonly TrunkHistoryService $history,
    ) {
    }

    public function jobTypeId(): string
    {
        return 'endpointwatch-trunk-rollup';
    }

    public function handle(string $runId, string $scopeKey): string
    {
        $hour = new \DateTimeImmutable('-1 hour');
        $hour = $hour->setTime((int) $hour->format('H'), 0, 0);
        $n = 0;
        foreach ($this->tenants->activeTenants() as $tenant) {
            $this->history->rollupHourForTenant(TenantContext::forTenant((string) $tenant['id']), $hour);
            ++$n;
        }

        return sprintf('endpointwatch trunk rollup tenants=%d hour=%s', $n, $hour->format('Y-m-d H:i'));
    }
}
