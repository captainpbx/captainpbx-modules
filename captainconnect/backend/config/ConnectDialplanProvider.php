<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainConnect\Config;

use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Dialplan\DialplanFragment;
use CaptainPbx\CaptainCore\Dialplan\DialplanProvider;
use CaptainPbx\CaptainCore\Logging\AppLogger;
use CaptainPbx\CaptainCore\Module\ModuleManager;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;

/** Writes each organization's Captain Connect dialplan; nothing when the module is off. */
final class ConnectDialplanProvider implements DialplanProvider
{
    public function __construct(
        private readonly TenantLookup $tenants,
        private readonly ModuleManager $modules,
        private readonly ConnectDialplan $dialplan,
        private readonly AppLogger $log,
    ) {
    }

    public function fragments(): array
    {
        try {
            if (!$this->modules->isEnabled('captainconnect')) {
                return [];
            }
        } catch (\Throwable) {
            return [];
        }
        $out = [];
        foreach ($this->tenants->activeTenants() as $t) {
            $slug = (string) $t['slug'];
            if (preg_match('/^[a-z0-9-]+$/', $slug) !== 1) {
                continue;
            }
            try {
                foreach ($this->dialplan->build(TenantContext::forTenant((string) $t['id']), $slug) as $context => $body) {
                    $out[] = new DialplanFragment($context, $body, 'captainconnect');
                }
            } catch (\Throwable $e) {
                $this->log->error('captainconnect', 'dialplan', 'Captain Connect dialplan skipped for ' . $slug . ': ' . $e->getMessage());
            }
        }

        return $out;
    }
}
