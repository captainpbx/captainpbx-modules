<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainCode\Jobs;

use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Jobs\JobHandler;
use CaptainPbx\CaptainCore\Module\ModuleManager;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;
use CaptainPbx\Modules\CaptainCode\Service\IncidentService;

final class CaptainCodeWatchJobHandler implements JobHandler
{
    public function __construct(
        private readonly TenantLookup $tenants,
        private readonly ModuleManager $modules,
        private readonly IncidentService $incidents,
    ) {
    }

    public function jobTypeId(): string
    {
        return 'captaincode-watch';
    }

    public function handle(string $runId, string $scopeKey): string
    {
        if (!$this->modules->isEnabled('captaincode')) {
            return 'module off';
        }
        $acts = 0;
        $resp = 0;
        $warned = 0;
        $errors = 0;
        foreach ($this->tenants->activeTenants() as $t) {
            $ctx = TenantContext::forTenant((string) $t['id']);
            try {
                $r = $this->incidents->replayJournal($ctx);
                $acts += $r['activations'];
                $resp += $r['responses'];
                $warned += $this->incidents->warnLongOpen($ctx);
            } catch (\Throwable) {
                ++$errors;
            }
        }

        return sprintf('replayed=%d responses=%d warned=%d errors=%d', $acts, $resp, $warned, $errors);
    }
}
