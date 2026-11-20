<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\EndpointWatch\Jobs;

use CaptainPbx\Modules\EndpointWatch\Service\AlertService;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Jobs\JobHandler;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;

final class EndpointWatchCollectJobHandler implements JobHandler
{
    public function __construct(
        private readonly TenantLookup $tenants,
        private readonly AlertService $alerts,
    ) {
    }

    public function jobTypeId(): string
    {
        return 'endpointwatch-collect';
    }

    public function handle(string $runId, string $scopeKey): string
    {
        $n = 0;
        $alertCount = 0;
        foreach ($this->tenants->activeTenants() as $tenant) {
            $ctx = TenantContext::forTenant((string) $tenant['id']);
            $result = $this->alerts->collectAndEvaluate($ctx, authorize: false);
            ++$n;
            $alertCount += count($result['alerts']);
        }

        return sprintf('endpointwatch tenants=%d alerts=%d', $n, $alertCount);
    }
}
