<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainCode\Config;

use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Dialplan\DialplanFragment;
use CaptainPbx\CaptainCore\Dialplan\DialplanProvider;
use CaptainPbx\CaptainCore\Dialplan\InternalDialInclude;
use CaptainPbx\CaptainCore\Logging\AppLogger;
use CaptainPbx\CaptainCore\Module\ModuleManager;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;

/**
 * Writes each organization's Captain Code dialplan and makes its numbers dialable from the
 * organization's phones. Writes nothing when the module is turned off.
 */
final class CaptainCodeDialplanProvider implements DialplanProvider, InternalDialInclude
{
    public function __construct(
        private readonly TenantLookup $tenants,
        private readonly ModuleManager $modules,
        private readonly CodeDialplan $dialplan,
        private readonly AppLogger $log,
    ) {
    }

    public function fragments(): array
    {
        if (!$this->enabled()) {
            return [];
        }
        $out = [];
        foreach ($this->tenants->activeTenants() as $t) {
            $slug = (string) $t['slug'];
            if (preg_match('/^[a-z0-9-]+$/', $slug) !== 1) {
                continue;
            }
            try {
                $body = $this->dialplan->build(TenantContext::forTenant((string) $t['id']), $slug);
            } catch (\Throwable $e) {
                // One organization's bad data must not stop everyone else's dialplan.
                $this->log->error('captaincode', 'dialplan', 'Captain Code dialplan skipped for ' . $slug . ': ' . $e->getMessage());
                $body = '[' . CodeDialplan::context($slug) . "]\n; Captain Code could not be built for this organization\n";
            }
            $out[] = new DialplanFragment(CodeDialplan::context($slug), $body, 'captaincode');
        }

        return $out;
    }

    public function contexts(string $tenantSlug, string $tenantId): array
    {
        return $this->enabled() ? [CodeDialplan::context($tenantSlug)] : [];
    }

    private function enabled(): bool
    {
        try {
            return $this->modules->isEnabled('captaincode');
        } catch (\Throwable) {
            return false;
        }
    }
}
