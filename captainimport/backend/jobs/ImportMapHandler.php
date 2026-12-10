<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Jobs;

use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Jobs\JobHandler;
use CaptainPbx\Modules\CaptainImport\Service\ImportMapService;

final class ImportMapHandler implements JobHandler
{
    public function __construct(
        private readonly ImportMapService $map,
    ) {
    }

    public function jobTypeId(): string
    {
        return 'captainimport.map';
    }

    public function handle(string $runId, string $scopeKey): string
    {
        $parts = explode(':', $scopeKey, 3);
        if (count($parts) < 3) {
            return 'noop';
        }
        $ctx = TenantContext::forTenant($parts[0]);
        if (!$this->map->claimStep($ctx, $parts[1], $parts[2])) {
            return 'noop';
        }
        $result = $this->map->map($ctx, $parts[1], $parts[2]);

        return 'mapped=' . $result['count'];
    }
}
