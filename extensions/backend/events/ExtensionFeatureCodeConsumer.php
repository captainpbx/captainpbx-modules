<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Extensions\Events;

use CaptainPbx\CaptainCore\Asterisk\AmiClient;
use CaptainPbx\CaptainCore\Asterisk\EndpointName;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Events\DomainEvent;
use CaptainPbx\CaptainCore\Events\DomainEventConsumer;
use CaptainPbx\CaptainCore\Logging\AppLogger;
use CaptainPbx\CaptainCore\Presence\PresenceBlfMirror;
use CaptainPbx\CaptainCore\Presence\PresenceBus;
use CaptainPbx\CaptainCore\Presence\PresenceTelephony;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;

/** UserEvent CaptainFeatureCode → MariaDB CFA / DND for the calling extension. */
final class ExtensionFeatureCodeConsumer implements DomainEventConsumer
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly TenantLookup $tenants,
        private readonly PresenceTelephony $telephony,
        private readonly PresenceBlfMirror $presenceBlf,
        private readonly PresenceBus $presenceBus,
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
        if (!in_array($action, ['cfa_set', 'cfa_clear', 'dnd_on', 'dnd_off'], true)) {
            return;
        }
        $number = trim((string) ($event->payload['exten'] ?? ''));
        if ($number === '' || preg_match('/^[0-9]{2,8}$/', $number) !== 1) {
            return;
        }
        $ctx = TenantContext::forTenant($event->tenantId);
        $slug = $this->tenants->slug($event->tenantId) ?? '';
        $ext = $this->findExtension($ctx, $number);
        if ($ext === null) {
            return;
        }
        try {
            match ($action) {
                'cfa_set' => $this->cfaSet($ctx, $slug, $number, $ext, (string) ($event->payload['dest'] ?? ''), $event->tenantId),
                'cfa_clear' => $this->cfaClear($ctx, $slug, $number, $ext, $event->tenantId),
                'dnd_on' => $this->dnd($ctx, $slug, $number, $ext, true, $event->tenantId),
                'dnd_off' => $this->dnd($ctx, $slug, $number, $ext, false, $event->tenantId),
                default => null,
            };
        } catch (\Throwable $e) {
            $this->log->error('Extensions', 'feature.code', $action . ' failed: ' . $e->getMessage());
        }
    }

    /** @param array<string, mixed> $ext */
    private function cfaSet(TenantContext $ctx, string $slug, string $number, array $ext, string $dest, string $tenantId): void
    {
        $dest = trim($dest);
        if ($dest === '' || preg_match('/^[0-9]{2,8}$/', $dest) !== 1 || $dest === $number) {
            return;
        }
        $extId = (string) $ext['id'];
        $this->factory->tenant('extensions_extensions', $ctx)->update($extId, ['fwd_always' => $dest]);
        if ($slug !== '') {
            $this->ami->databasePut(EndpointName::callForwardFamily(), EndpointName::callForwardKey($slug, $number), $dest);
        }
        $this->fanoutFeatures($tenantId, $extId, $number, (int) ($ext['dnd'] ?? 0) === 1, $dest);
    }

    /** @param array<string, mixed> $ext */
    private function cfaClear(TenantContext $ctx, string $slug, string $number, array $ext, string $tenantId): void
    {
        $extId = (string) $ext['id'];
        $this->factory->tenant('extensions_extensions', $ctx)->update($extId, ['fwd_always' => '']);
        if ($slug !== '') {
            $this->ami->databaseDel(EndpointName::callForwardFamily(), EndpointName::callForwardKey($slug, $number));
        }
        $this->fanoutFeatures($tenantId, $extId, $number, (int) ($ext['dnd'] ?? 0) === 1, '');
    }

    /** @param array<string, mixed> $ext */
    private function dnd(TenantContext $ctx, string $slug, string $number, array $ext, bool $on, string $tenantId): void
    {
        $extId = (string) $ext['id'];
        $this->factory->tenant('extensions_extensions', $ctx)->update($extId, ['dnd' => $on ? 1 : 0]);
        if ($slug !== '') {
            $this->telephony->publishDeviceState($slug, $number, $on ? 'dnd' : 'available');
        }
        $this->presenceBlf->mirrorAfterFeatureChange($tenantId, $extId, $number, $on);
        $this->fanoutFeatures($tenantId, $extId, $number, $on, trim((string) ($ext['fwd_always'] ?? '')));
    }

    private function fanoutFeatures(string $tenantId, string $extensionId, string $number, bool $dnd, string $fwdAlways): void
    {
        $this->presenceBus->fanout($tenantId, [
            'topic' => 'extension.features',
            'tenant_id' => $tenantId,
            'extension_id' => $extensionId,
            'number' => $number,
            'dnd' => $dnd,
            'fwd_always' => $fwdAlways,
        ]);
    }

    /** @return array<string, mixed>|null */
    private function findExtension(TenantContext $ctx, string $number): ?array
    {
        foreach ($this->factory->tenant('extensions_extensions', $ctx)->where(['number' => $number]) as $row) {
            return $row;
        }

        return null;
    }
}
