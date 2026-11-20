<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\BusinessHours\Service;

use CaptainPbx\CaptainCore\Asterisk\AmiClient;
use CaptainPbx\CaptainCore\Asterisk\EndpointName;
use CaptainPbx\CaptainCore\Asterisk\FeatureStateRehydrate;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;

/** Seed AstDB business-hours override from MariaDB after Sync & Apply. */
final class BusinessHoursFeatureStateRehydrate implements FeatureStateRehydrate
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly TenantLookup $tenants,
        private readonly AmiClient $ami,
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
            foreach ($this->factory->tenant('businesshours_profiles', $ctx)->all() as $row) {
                $id = (string) ($row['id'] ?? '');
                if ($id === '') {
                    continue;
                }
                $fam = EndpointName::businessHoursFamily();
                $key = EndpointName::businessHoursKey($slug, $id);
                $override = (string) ($row['override'] ?? 'auto');
                if ($override === 'force_open') {
                    $this->ami->databasePut($fam, $key, 'open');
                } elseif ($override === 'force_closed') {
                    $this->ami->databasePut($fam, $key, 'closed');
                } else {
                    $this->ami->databaseDel($fam, $key);
                }
            }
        }
    }
}
