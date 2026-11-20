<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Directory\Service;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Presence\PresenceRehydrate;
use CaptainPbx\CaptainCore\Presence\PresenceTelephony;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;

/** Push every extension’s stored presence into Asterisk after Sync & Apply. */
final class DirectoryPresenceRehydrate implements PresenceRehydrate
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly TenantLookup $tenants,
        private readonly PresenceTelephony $telephony,
    ) {
    }

    public function rehydrateIntoAsterisk(): void
    {
        foreach ($this->tenants->activeTenants() as $tenant) {
            $slug = (string) ($tenant['slug'] ?? '');
            $tenantId = (string) ($tenant['id'] ?? '');
            if ($slug === '' || $tenantId === '') {
                continue;
            }
            $ctx = TenantContext::forTenant($tenantId);
            $byExtId = [];
            foreach ($this->factory->tenant('directory_extension_presence', $ctx)->all() as $row) {
                $eid = (string) ($row['extension_id'] ?? '');
                if ($eid !== '') {
                    $byExtId[$eid] = strtolower((string) ($row['state'] ?? 'available'));
                }
            }
            foreach ($this->factory->tenant('extensions_extensions', $ctx)->all() as $ext) {
                $num = trim((string) ($ext['number'] ?? ''));
                if ($num === '') {
                    continue;
                }
                $state = $byExtId[(string) $ext['id']] ?? 'available';
                if ((int) ($ext['dnd'] ?? 0) === 1) {
                    $state = 'dnd';
                }
                $this->telephony->publishDeviceState($slug, $num, $state);
            }
        }
    }
}
