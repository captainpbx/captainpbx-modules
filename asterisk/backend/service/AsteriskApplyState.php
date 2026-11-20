<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Asterisk\Service;

use CaptainPbx\Modules\Asterisk\Repository\SettingsRepository;
use CaptainPbx\CaptainCore\Config\ApplyState;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;

final class AsteriskApplyState implements ApplyState
{
    public function __construct(
        private readonly SettingsRepository $settings,
        private readonly RecordsFactory $factory,
        private readonly TenantLookup $tenants,
    ) {
    }

    public function markPending(): void
    {
        $this->writeSettingsState('pending');
    }

    public function markApplied(): void
    {
        $this->writeSettingsState('applied');
        foreach ($this->tenants->activeTenants() as $tenant) {
            $ctx = TenantContext::forTenant((string) $tenant['id']);
            foreach (['devices_devices', 'asterisk_manager_users'] as $table) {
                foreach ($this->factory->tenant($table, $ctx)->all() as $row) {
                    if (($row['apply_state'] ?? '') === 'applied') {
                        continue;
                    }
                    $this->factory->tenant($table, $ctx)->update((string) $row['id'], [
                        'apply_state' => 'applied',
                    ]);
                }
            }
        }
    }

    public function pending(): bool
    {
        $row = $this->settings->current();
        if ($row !== null && ($row['apply_state'] ?? 'pending') !== 'applied') {
            return true;
        }
        foreach ($this->tenants->activeTenants() as $tenant) {
            $ctx = TenantContext::forTenant((string) $tenant['id']);
            foreach (['devices_devices', 'asterisk_manager_users'] as $table) {
                foreach ($this->factory->tenant($table, $ctx)->all() as $row) {
                    if (($row['apply_state'] ?? 'pending') !== 'applied') {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    private function writeSettingsState(string $state): void
    {
        $existing = $this->settings->current();
        if ($existing === null) {
            $this->settings->save([
                'ami_host' => '127.0.0.1',
                'ami_port' => 5038,
                'ami_username' => 'captain',
                'ami_secret_enc' => null,
                'ami_events' => 1,
                'ari_base_url' => 'http://127.0.0.1:8088',
                'ari_username' => 'captain',
                'ari_secret_enc' => null,
                'ari_app' => 'captain',
                'apply_state' => $state,
                'last_error' => null,
            ]);

            return;
        }
        $this->settings->save(['apply_state' => $state]);
    }
}
