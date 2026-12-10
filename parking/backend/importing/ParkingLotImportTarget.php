<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Parking\Importing;

use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Importing\DeferredLink;
use CaptainPbx\CaptainCore\Importing\ImportExisting;
use CaptainPbx\CaptainCore\Importing\ImportIssue;
use CaptainPbx\CaptainCore\Importing\ImportMode;
use CaptainPbx\CaptainCore\Importing\ImportOutcome;
use CaptainPbx\CaptainCore\Importing\ImportRefs;
use CaptainPbx\CaptainCore\Importing\ImportTarget;
use CaptainPbx\CaptainCore\Importing\TenantWork;
use CaptainPbx\Modules\Parking\Service\ParkingService;

final class ParkingLotImportTarget implements ImportTarget
{
    public function __construct(
        private readonly ParkingService $parking,
        private readonly DeferredLink $links,
        private readonly TenantWork $tenants,
    ) {
    }

    public function kind(): string
    {
        return 'parking_lot';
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
        $ext = str_starts_with($naturalKey, 'parking:') && $naturalKey !== 'parking:default' ? substr($naturalKey, 8) : '';
        $default = $naturalKey === 'parking:default' || $name === 'default';

        return $this->tenants->run($tenant, function () use ($name, $ext, $default): ?ImportExisting {
            foreach ($this->parking->list() as $row) {
                if ($default && !empty($row['is_default'])) {
                    return new ImportExisting((string) $row['id'], $row);
                }
                if ($name !== '' && strtolower((string) ($row['name'] ?? '')) === $name) {
                    return new ImportExisting((string) $row['id'], $row);
                }
                if ($ext !== '' && (string) ($row['lot_extension'] ?? '') === $ext) {
                    return new ImportExisting((string) $row['id'], $row);
                }
            }

            return null;
        });
    }

    public function validate(TenantContext $tenant, array $record, ImportRefs $refs): array
    {
        if (!empty($record['dest_blocked']) && empty($record['operator_destination'])) {
            return [new ImportIssue(ImportIssue::BLOCKER, 'dest_unmapped', 'destination', [], ['picker' => true])];
        }

        return [];
    }

    public function upsert(TenantContext $tenant, array $record, ImportMode $mode, ImportRefs $refs): ImportOutcome
    {
        if ($mode === ImportMode::Skip) {
            return new ImportOutcome(ImportOutcome::SKIPPED, '');
        }
        $merge = !empty($record['merge_default']) || trim((string) ($record['source_id'] ?? '')) === 'parking:default';

        return $this->tenants->run($tenant, function () use ($tenant, $record, $mode, $refs, $merge): ImportOutcome {
            $createdDefault = false;
            if ($merge) {
                $createdDefault = $this->parking->ensureDefault($tenant);
            }
            $existing = null;
            foreach ($this->parking->list() as $row) {
                if ($merge && !empty($row['is_default'])) {
                    $existing = (string) $row['id'];
                    break;
                }
                if (!$merge && (string) ($row['lot_extension'] ?? '') === (string) ($record['lot_extension'] ?? '')) {
                    $existing = (string) $row['id'];
                    break;
                }
            }
            $payload = [
                'name' => trim((string) ($record['name'] ?? 'Default')),
                'lot_extension' => trim((string) ($record['lot_extension'] ?? '70')),
                'slot_start' => (int) ($record['slot_start'] ?? 71),
                'slot_count' => (int) ($record['slot_count'] ?? 8),
                'parking_time' => (int) ($record['parking_time'] ?? 90),
                'destination_type' => trim((string) ($record['destination_type'] ?? 'hangup')) ?: 'hangup',
                'is_default' => $merge,
            ];
            if ($existing !== null) {
                if ($mode !== ImportMode::CreateOnly) {
                    $this->parking->update($existing, $payload);
                }
                $this->remember($refs, $record, $existing);

                $action = $createdDefault
                    ? ImportOutcome::CREATED
                    : ($mode === ImportMode::CreateOnly ? ImportOutcome::UNCHANGED : ImportOutcome::UPDATED);

                return new ImportOutcome($action, $existing);
            }
            $created = $this->parking->create($payload);
            $id = (string) $created['id'];
            $this->remember($refs, $record, $id);

            return new ImportOutcome(ImportOutcome::CREATED, $id);
        });
    }

    public function linkDeferred(TenantContext $tenant, string $id, array $record, ImportRefs $refs): ?ImportIssue
    {
        $ref = trim((string) ($record['dest_ref'] ?? ''));
        if ($ref === '' || $id === '') {
            return null;
        }
        $resolved = $this->links->resolve($tenant, $refs, 'extension', $ref);
        if ($resolved === null) {
            return new ImportIssue(ImportIssue::BLOCKER, 'dest_unresolved', 'destination', ['ref' => $ref], ['picker' => true]);
        }
        $this->tenants->run($tenant, function () use ($id, $resolved): void {
            $this->parking->update($id, [
                'destination_type' => $resolved['type'],
                'destination_id' => $resolved['id'],
            ]);
        });

        return null;
    }

    public function snapshot(TenantContext $tenant, string $id): array
    {
        return $this->tenants->run($tenant, function () use ($id): array {
            foreach ($this->parking->list() as $row) {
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
            $this->parking->update($id, $snapshot);
        });
    }

    public function remove(TenantContext $tenant, string $id): void
    {
        $this->tenants->run($tenant, function () use ($id): void {
            $this->parking->delete($id);
        });
    }

    public function finish(TenantContext $tenant): void
    {
    }

    /** @param array<string, mixed> $record */
    private function remember(ImportRefs $refs, array $record, string $id): void
    {
        $source = trim((string) ($record['source_id'] ?? ''));
        if ($source !== '') {
            $refs->put($source, $id);
        }
        $refs->put('parking:default', $id);
    }
}
