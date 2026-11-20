<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Extensions\Service;

use CaptainPbx\CaptainCore\Asterisk\AmiClient;
use CaptainPbx\CaptainCore\Asterisk\EndpointName;
use CaptainPbx\CaptainCore\Asterisk\FeatureStateRehydrate;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Presence\PresenceTelephony;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;

/** Seed AstDB CFA + presence DND from MariaDB after Sync & Apply. */
final class ExtensionFeatureStateRehydrate implements FeatureStateRehydrate
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly TenantLookup $tenants,
        private readonly AmiClient $ami,
        private readonly PresenceTelephony $telephony,
    ) {
    }

    public function rehydrateIntoAsterisk(): void
    {
        foreach ($this->tenants->activeTenants() as $tenant) {
            $slug = (string) ($tenant['slug'] ?? '');
            if ($slug === '') {
                continue;
            }
            $ctx = TenantContext::forTenant((string) $tenant['id']);
            foreach ($this->factory->tenant('extensions_extensions', $ctx)->all() as $row) {
                $num = trim((string) ($row['number'] ?? ''));
                if ($num === '' || preg_match('/^[0-9]{2,8}$/', $num) !== 1) {
                    continue;
                }
                $fwd = trim((string) ($row['fwd_always'] ?? ''));
                $fam = EndpointName::callForwardFamily();
                $key = EndpointName::callForwardKey($slug, $num);
                if ($fwd !== '' && preg_match('/^[0-9]{2,8}$/', $fwd) === 1 && $fwd !== $num) {
                    $this->ami->databasePut($fam, $key, $fwd);
                } else {
                    $this->ami->databaseDel($fam, $key);
                }
                $dnd = (int) ($row['dnd'] ?? 0) === 1;
                $this->telephony->publishDeviceState($slug, $num, $dnd ? 'dnd' : 'available');
            }
        }
    }
}
