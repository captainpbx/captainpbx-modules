<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\BusinessHours\Events;

use CaptainPbx\CaptainCore\Asterisk\AmiClient;
use CaptainPbx\CaptainCore\Asterisk\EndpointName;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Events\DomainEvent;
use CaptainPbx\CaptainCore\Events\DomainEventConsumer;
use CaptainPbx\CaptainCore\Logging\AppLogger;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;

/** UserEvent CaptainFeatureCode → MariaDB businesshours_profiles.override. */
final class BusinessHoursFeatureCodeConsumer implements DomainEventConsumer
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly TenantLookup $tenants,
        private readonly AmiClient $ami,
        private readonly AppLogger $log,
    ) {
    }

    public function consume(DomainEvent $event): void
    {
        if ($event->type !== 'feature.code') {
            return;
        }
        $action = (string) ($event->payload['action'] ?? '');
        if (!in_array($action, ['bh_open', 'bh_closed', 'bh_auto'], true)) {
            return;
        }
        $profileId = trim((string) ($event->payload['profile'] ?? ''));
        if ($profileId === '') {
            return;
        }
        $ctx = TenantContext::forTenant($event->tenantId);
        $row = $this->factory->tenant('businesshours_profiles', $ctx)->find($profileId);
        if ($row === null) {
            return;
        }
        $override = match ($action) {
            'bh_open' => 'force_open',
            'bh_closed' => 'force_closed',
            default => 'auto',
        };
        try {
            $this->factory->tenant('businesshours_profiles', $ctx)->update($profileId, ['override' => $override]);
            $slug = $this->tenants->slug($event->tenantId) ?? '';
            if ($slug === '') {
                return;
            }
            $fam = EndpointName::businessHoursFamily();
            $key = EndpointName::businessHoursKey($slug, $profileId);
            if ($override === 'auto') {
                $this->ami->databaseDel($fam, $key);
            } else {
                $this->ami->databasePut($fam, $key, $override === 'force_open' ? 'open' : 'closed');
            }
        } catch (\Throwable $e) {
            $this->log->error('BusinessHours', 'feature.code', $action . ' failed: ' . $e->getMessage());
        }
    }
}
