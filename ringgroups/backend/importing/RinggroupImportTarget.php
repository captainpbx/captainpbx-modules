<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Ringgroups\Importing;

use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Importing\DeferredLink;
use CaptainPbx\CaptainCore\Importing\ImportExisting;
use CaptainPbx\CaptainCore\Importing\ImportIssue;
use CaptainPbx\CaptainCore\Importing\ImportMode;
use CaptainPbx\CaptainCore\Importing\ImportOutcome;
use CaptainPbx\CaptainCore\Importing\ImportRefs;
use CaptainPbx\CaptainCore\Importing\ImportTarget;
use CaptainPbx\CaptainCore\Importing\TenantWork;
use CaptainPbx\CaptainCore\Telephony\ReservedDialNumbers;
use CaptainPbx\Modules\Ringgroups\Service\RinggroupsService;

final class RinggroupImportTarget implements ImportTarget
{
    public function __construct(
        private readonly RinggroupsService $groups,
        private readonly DeferredLink $links,
        private readonly ReservedDialNumbers $reserved,
        private readonly TenantWork $tenants,
    ) {
    }

    public function kind(): string
    {
        return 'ringgroup';
    }

    public function dependsOn(): array
    {
        return [];
    }

    public function naturalKey(array $record): string
    {
        $source = trim((string) ($record['source_id'] ?? ''));

        return $source !== '' ? $source : 'name:' . strtolower(trim((string) ($record['name'] ?? '')));
    }

    public function findExisting(TenantContext $tenant, string $naturalKey): ?ImportExisting
    {
        $name = str_starts_with($naturalKey, 'name:') ? substr($naturalKey, 5) : '';
        $ext = str_starts_with($naturalKey, 'ringgroup:') ? substr($naturalKey, 10) : '';

        return $this->tenants->run($tenant, function () use ($name, $ext): ?ImportExisting {
            foreach ($this->groups->list() as $row) {
                if ($name !== '' && strtolower((string) ($row['name'] ?? '')) === $name) {
                    return new ImportExisting((string) $row['id'], $row);
                }
                if ($ext !== '' && (string) ($row['extension'] ?? '') === $ext) {
                    return new ImportExisting((string) $row['id'], $row);
                }
            }

            return null;
        });
    }

    public function validate(TenantContext $tenant, array $record, ImportRefs $refs): array
    {
        $issues = [];
        if (!empty($record['dest_blocked']) && empty($record['operator_destination'])) {
            $issues[] = new ImportIssue(ImportIssue::BLOCKER, 'dest_unmapped', 'destination', [], ['picker' => true]);
        }
        $number = trim((string) ($record['extension'] ?? ''));
        $owner = $number !== '' ? $this->reserved->ownerOf($tenant, $number) : null;
        if ($owner !== null && $owner !== 'ringgroup') {
            $issues[] = new ImportIssue(ImportIssue::BLOCKER, 'number_conflict', 'extension', ['number' => $number, 'owner' => $owner], ['picker' => true]);
        }

        return $issues;
    }

    public function upsert(TenantContext $tenant, array $record, ImportMode $mode, ImportRefs $refs): ImportOutcome
    {
        if ($mode === ImportMode::Skip) {
            return new ImportOutcome(ImportOutcome::SKIPPED, '');
        }
        $name = trim((string) ($record['name'] ?? ''));
        $extension = trim((string) ($record['extension'] ?? ''));
        $members = $this->members($record, $refs);
        if ($name === '' || $extension === '' || $members === []) {
            return new ImportOutcome(ImportOutcome::SKIPPED, '');
        }
        $payload = [
            'name' => $name,
            'extension' => $extension,
            'strategy' => (string) ($record['strategy'] ?? 'ringall'),
            'ring_time' => (int) ($record['ring_time'] ?? 20),
            'skip_busy' => !empty($record['skip_busy']),
            'cid_prefix' => (string) ($record['cid_prefix'] ?? ''),
            'alert_info' => (string) ($record['alert_info'] ?? ''),
            'recording' => (string) ($record['recording'] ?? 'never'),
            'announcement_prompt_id' => $this->ref($record, 'announcement_ref', $refs),
            'moh_class_id' => $this->ref($record, 'moh_ref', $refs),
            'member_ids' => $members,
            'destination_type' => $this->destType($record),
            'destination_id' => $this->destId($tenant, $record, $refs),
            'enabled' => empty($record['dest_deferred']) || !empty($record['operator_destination']),
        ];

        return $this->tenants->run($tenant, function () use ($payload, $mode, $record, $refs, $extension): ImportOutcome {
            foreach ($this->groups->list() as $row) {
                if ((string) ($row['extension'] ?? '') === $extension || strtolower((string) ($row['name'] ?? '')) === strtolower($payload['name'])) {
                    $id = (string) $row['id'];
                    $this->remember($refs, $record, $id);
                    if ($mode === ImportMode::CreateOnly) {
                        return new ImportOutcome(ImportOutcome::UNCHANGED, $id);
                    }
                    $this->groups->update($id, $payload);

                    return new ImportOutcome(ImportOutcome::UPDATED, $id);
                }
            }
            $created = $this->groups->create($payload);
            $id = (string) $created['id'];
            $this->remember($refs, $record, $id);

            return new ImportOutcome(ImportOutcome::CREATED, $id);
        });
    }

    public function linkDeferred(TenantContext $tenant, string $id, array $record, ImportRefs $refs): ?ImportIssue
    {
        if (!empty($record['operator_destination'])) {
            $this->tenants->run($tenant, function () use ($id, $record): void {
                $this->groups->update($id, [
                    'destination_type' => (string) ($record['destination_type'] ?? 'hangup'),
                    'destination_id' => (string) ($record['destination_id'] ?? '') ?: null,
                    'enabled' => true,
                ]);
            });

            return null;
        }
        $ref = trim((string) ($record['dest_ref'] ?? ''));
        if ($ref === '' || $id === '') {
            return null;
        }
        $resolved = $this->links->resolve($tenant, $refs, $this->typeFor($ref), $ref, (string) ($record['destination_arg'] ?? ''));
        if ($resolved === null) {
            return new ImportIssue(ImportIssue::BLOCKER, 'dest_unresolved', 'destination', ['ref' => $ref], ['picker' => true]);
        }
        $this->tenants->run($tenant, function () use ($id, $resolved): void {
            $this->groups->update($id, [
                'destination_type' => $resolved['type'],
                'destination_id' => $resolved['id'],
                'destination_arg' => $resolved['arg'],
                'enabled' => true,
            ]);
        });

        return null;
    }

    public function snapshot(TenantContext $tenant, string $id): array
    {
        return $this->tenants->run($tenant, function () use ($id): array {
            foreach ($this->groups->list() as $row) {
                if ((string) $row['id'] === $id) {
                    return $row;
                }
            }

            return [];
        });
    }

    public function restore(TenantContext $tenant, string $id, array $snapshot): void
    {
        $this->tenants->run($tenant, function () use ($id, $snapshot): void {
            $this->groups->update($id, $snapshot);
        });
    }

    public function remove(TenantContext $tenant, string $id): void
    {
        $this->tenants->run($tenant, function () use ($id): void {
            $this->groups->delete($id);
        });
    }

    public function finish(TenantContext $tenant): void
    {
    }

    /**
     * @param array<string, mixed> $record
     * @return list<string>
     */
    private function members(array $record, ImportRefs $refs): array
    {
        $ids = [];
        foreach ((array) ($record['member_ids'] ?? []) as $id) {
            $id = trim((string) $id);
            if ($id !== '') {
                $ids[] = $id;
            }
        }
        foreach ((array) ($record['member_refs'] ?? []) as $ref) {
            $id = $refs->get(trim((string) $ref)) ?? '';
            if ($id !== '' && $id !== 'pending') {
                $ids[] = $id;
            }
        }

        return array_values(array_unique($ids));
    }

    /** @param array<string, mixed> $record */
    private function ref(array $record, string $key, ImportRefs $refs): ?string
    {
        $ref = trim((string) ($record[$key] ?? ''));
        $id = $ref !== '' ? (string) ($refs->get($ref) ?? '') : '';

        return $id !== '' && $id !== 'pending' ? $id : null;
    }

    /** @param array<string, mixed> $record */
    private function destType(array $record): string
    {
        if (!empty($record['operator_destination'])) {
            return (string) ($record['destination_type'] ?? 'hangup');
        }
        $type = trim((string) ($record['destination_type'] ?? 'hangup'));

        return $type !== '' ? $type : 'hangup';
    }

    /** @param array<string, mixed> $record */
    private function destId(TenantContext $tenant, array $record, ImportRefs $refs): ?string
    {
        if (!empty($record['operator_destination'])) {
            $id = trim((string) ($record['destination_id'] ?? ''));

            return $id !== '' ? $id : null;
        }
        $ref = trim((string) ($record['dest_ref'] ?? ''));
        if ($ref === '') {
            return null;
        }
        $resolved = $this->links->resolve($tenant, $refs, $this->typeFor($ref), $ref);

        return $resolved['id'] ?? null;
    }

    /** @param array<string, mixed> $record */
    private function remember(ImportRefs $refs, array $record, string $id): void
    {
        $source = trim((string) ($record['source_id'] ?? ''));
        if ($source !== '') {
            $refs->put($source, $id);
        }
        $ext = trim((string) ($record['extension'] ?? ''));
        if ($ext !== '') {
            $refs->put('ringgroup:' . $ext, $id);
        }
    }

    private function typeFor(string $ref): string
    {
        return match (true) {
            str_starts_with($ref, 'number:') => 'extension',
            str_starts_with($ref, 'queue:') => 'queue',
            str_starts_with($ref, 'ivr:') => 'ivr',
            str_starts_with($ref, 'conference:') => 'conference',
            str_starts_with($ref, 'page:') => 'page',
            str_starts_with($ref, 'announcement:') => 'announcement',
            str_starts_with($ref, 'profile:') => 'businesshours',
            str_starts_with($ref, 'parking:') => 'parking',
            str_starts_with($ref, 'ringgroup:') => 'ringgroup',
            default => 'hangup',
        };
    }
}
