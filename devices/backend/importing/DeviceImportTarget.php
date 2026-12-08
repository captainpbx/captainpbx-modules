<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Devices\Importing;

use CaptainPbx\CaptainCore\Config\ApplyState;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Importing\ImportExisting;
use CaptainPbx\CaptainCore\Importing\ImportIssue;
use CaptainPbx\CaptainCore\Importing\ImportMode;
use CaptainPbx\CaptainCore\Importing\ImportOutcome;
use CaptainPbx\CaptainCore\Importing\ImportRefs;
use CaptainPbx\CaptainCore\Importing\ImportTarget;
use CaptainPbx\CaptainCore\Importing\TenantWork;
use CaptainPbx\Modules\Devices\Service\DeviceService;

final class DeviceImportTarget implements ImportTarget
{
    public function __construct(
        private readonly DeviceService $devices,
        private readonly RecordsFactory $factory,
        private readonly TenantWork $tenants,
        private readonly ApplyState $apply,
    ) {
    }

    public function kind(): string
    {
        return 'device';
    }

    public function dependsOn(): array
    {
        return ['extension'];
    }

    public function naturalKey(array $record): string
    {
        $label = trim((string) ($record['label'] ?? ''));
        $ext = trim((string) ($record['extension_id'] ?? ''));

        return 'device:' . $ext . ':' . $label;
    }

    public function findExisting(TenantContext $tenant, string $naturalKey): ?ImportExisting
    {
        return $this->tenants->run($tenant, function () use ($tenant, $naturalKey): ?ImportExisting {
            $raw = preg_replace('/^device:/', '', $naturalKey) ?? '';
            $parts = explode(':', $raw, 2);
            if (count($parts) === 2) {
                foreach ($this->factory->tenant('devices_devices', $tenant)->where([
                    'extension_id' => $parts[0],
                    'label' => $parts[1],
                ]) as $row) {
                    return new ImportExisting((string) $row['id'], $row);
                }
            }

            return null;
        });
    }

    public function validate(TenantContext $tenant, array $record, ImportRefs $refs): array
    {
        $issues = [];
        if ($this->extensionId($record, $refs) === '') {
            $issues[] = new ImportIssue(ImportIssue::BLOCKER, 'missing_extension', 'extension_id');
        }
        if (trim((string) ($record['label'] ?? '')) === '') {
            $issues[] = new ImportIssue(ImportIssue::BLOCKER, 'missing_label', 'label');
        }

        return $issues;
    }

    public function upsert(TenantContext $tenant, array $record, ImportMode $mode, ImportRefs $refs): ImportOutcome
    {
        return $this->tenants->run($tenant, function () use ($tenant, $record, $mode, $refs): ImportOutcome {
            $record['extension_id'] = $this->extensionId($record, $refs);
            if ($mode === ImportMode::Skip) {
                $existing = $this->findExisting($tenant, $this->naturalKey($record));

                return new ImportOutcome(ImportOutcome::SKIPPED, $existing->id ?? '');
            }
            $existing = $this->findExisting($tenant, $this->naturalKey($record));
            if ($existing === null) {
                $created = $this->devices->create($record, false);

                return new ImportOutcome(ImportOutcome::CREATED, (string) $created['id']);
            }
            if ($mode === ImportMode::CreateOnly) {
                return new ImportOutcome(ImportOutcome::UNCHANGED, $existing->id);
            }
            $patch = [];
            foreach (['label', 'transport', 'dtmf_mode', 'codecs', 'type', 'max_contacts'] as $field) {
                if (!array_key_exists($field, $record)) {
                    continue;
                }
                $cur = $existing->values[$field] ?? null;
                if ($mode === ImportMode::MergeEmpty && $cur !== null && $cur !== '') {
                    continue;
                }
                $patch[$field] = $record[$field];
            }
            foreach (['force_rport', 'rewrite_contact', 'rtp_symmetric', 'direct_media'] as $flag) {
                if (!array_key_exists($flag, $record)) {
                    continue;
                }
                $cur = $existing->values[$flag] ?? null;
                if ($mode === ImportMode::MergeEmpty && $cur !== null && $cur !== '') {
                    continue;
                }
                $patch[$flag] = $record[$flag];
            }
            if ($patch !== []) {
                $this->devices->update($existing->id, $patch, false);
            }

            return new ImportOutcome($patch === [] ? ImportOutcome::UNCHANGED : ImportOutcome::UPDATED, $existing->id);
        });
    }

    public function snapshot(TenantContext $tenant, string $id): array
    {
        return $this->tenants->run($tenant, function () use ($tenant, $id): array {
            return $this->factory->tenant('devices_devices', $tenant)->find($id) ?? [];
        });
    }

    public function restore(TenantContext $tenant, string $id, array $snapshot): void
    {
        $this->tenants->run($tenant, function () use ($tenant, $id, $snapshot): void {
            $owned = [];
            foreach ([
                'label', 'transport', 'dtmf_mode', 'codecs', 'type', 'max_contacts',
                'force_rport', 'rewrite_contact', 'rtp_symmetric', 'direct_media',
            ] as $field) {
                if (array_key_exists($field, $snapshot)) {
                    $owned[$field] = $snapshot[$field];
                }
            }
            if ($owned !== []) {
                $this->devices->update($id, $owned, false);
            }
        });
    }

    public function remove(TenantContext $tenant, string $id): void
    {
        $this->tenants->run($tenant, function () use ($id): void {
            $this->devices->delete($id, false);
        });
    }

    public function finish(TenantContext $tenant): void
    {
        $this->apply->markPending();
    }

    /**
     * @param array<string, mixed> $record
     */
    private function extensionId(array $record, ImportRefs $refs): string
    {
        $id = trim((string) ($record['extension_id'] ?? ''));
        if ($id !== '') {
            return $id;
        }

        return (string) ($refs->get(trim((string) ($record['extension_ref'] ?? ''))) ?? '');
    }
}
