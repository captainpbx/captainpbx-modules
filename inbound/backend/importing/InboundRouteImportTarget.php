<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Inbound\Importing;

use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Importing\DeferredLink;
use CaptainPbx\CaptainCore\Importing\ImportExisting;
use CaptainPbx\CaptainCore\Importing\ImportIssue;
use CaptainPbx\CaptainCore\Importing\ImportMode;
use CaptainPbx\CaptainCore\Importing\ImportOutcome;
use CaptainPbx\CaptainCore\Importing\ImportRefs;
use CaptainPbx\CaptainCore\Importing\ImportTarget;
use CaptainPbx\CaptainCore\Importing\TenantWork;
use CaptainPbx\Modules\Inbound\Service\InboundService;

final class InboundRouteImportTarget implements ImportTarget
{
    public function __construct(
        private readonly InboundService $routes,
        private readonly DeferredLink $links,
        private readonly TenantWork $tenants,
    ) {
    }

    public function kind(): string
    {
        return 'inbound_route';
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

        return $this->tenants->run($tenant, function () use ($name, $naturalKey): ?ImportExisting {
            foreach ($this->routes->list() as $row) {
                if ($name !== '' && strtolower((string) ($row['name'] ?? '')) === $name) {
                    return new ImportExisting((string) $row['id'], $row);
                }
                if ($naturalKey !== '' && (string) ($row['name'] ?? '') === $naturalKey) {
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
        $name = trim((string) ($record['name'] ?? ''));
        if ($name === '') {
            return new ImportOutcome(ImportOutcome::SKIPPED, '');
        }
        $type = trim((string) ($record['destination_type'] ?? 'hangup'));
        if ($type === '') {
            $type = 'hangup';
        }
        $payload = [
            'name' => $name,
            'did' => (string) ($record['did'] ?? ''),
            'cid' => (string) ($record['cid'] ?? ''),
            'cid_priority' => !empty($record['cid_priority']),
            'priority' => max(1, (int) ($record['priority'] ?? 100)),
            'destination_type' => $type,
            'destination_id' => null,
            'record' => (string) ($record['record'] ?? 'inherit'),
            'enabled' => !array_key_exists('enabled', $record) || !empty($record['enabled']),
        ];
        if (!empty($record['operator_destination'])) {
            $payload['destination_type'] = (string) ($record['destination_type'] ?? 'hangup');
            $payload['destination_id'] = trim((string) ($record['destination_id'] ?? '')) ?: null;
            $payload['enabled'] = true;
        }

        return $this->tenants->run($tenant, function () use ($payload, $mode, $name): ImportOutcome {
            foreach ($this->routes->list() as $row) {
                if (strtolower((string) ($row['name'] ?? '')) === strtolower($name)) {
                    $id = (string) $row['id'];
                    if ($mode === ImportMode::CreateOnly) {
                        return new ImportOutcome(ImportOutcome::UNCHANGED, $id);
                    }
                    $this->routes->update($id, $payload);

                    return new ImportOutcome(ImportOutcome::UPDATED, $id);
                }
            }
            $created = $this->routes->create($payload);

            return new ImportOutcome(ImportOutcome::CREATED, (string) $created['id']);
        });
    }

    public function linkDeferred(TenantContext $tenant, string $id, array $record, ImportRefs $refs): ?ImportIssue
    {
        if ($id === '') {
            return null;
        }
        if (!empty($record['operator_destination'])) {
            $this->tenants->run($tenant, function () use ($id, $record): void {
                $this->routes->update($id, [
                    'destination_type' => (string) ($record['destination_type'] ?? 'hangup'),
                    'destination_id' => trim((string) ($record['destination_id'] ?? '')) ?: null,
                    'enabled' => true,
                ]);
            });

            return null;
        }
        $ref = trim((string) ($record['dest_ref'] ?? ''));
        if ($ref === '') {
            return null;
        }
        $resolved = $this->links->resolve($tenant, $refs, $this->typeFor($ref), $ref, (string) ($record['destination_arg'] ?? ''));
        if ($resolved === null) {
            return new ImportIssue(ImportIssue::BLOCKER, 'dest_unresolved', 'destination', ['ref' => $ref], ['picker' => true]);
        }
        $this->tenants->run($tenant, function () use ($id, $resolved): void {
            $this->routes->update($id, [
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
            foreach ($this->routes->list() as $row) {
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
            $this->routes->update($id, $snapshot);
        });
    }

    public function remove(TenantContext $tenant, string $id): void
    {
        $this->tenants->run($tenant, function () use ($id): void {
            $this->routes->delete($id);
        });
    }

    public function finish(TenantContext $tenant): void
    {
    }

    private function typeFor(string $ref): string
    {
        return match (true) {
            str_starts_with($ref, 'number:') => 'extension',
            str_starts_with($ref, 'ringgroup:') => 'ringgroup',
            str_starts_with($ref, 'queue:') => 'queue',
            str_starts_with($ref, 'ivr:') => 'ivr',
            str_starts_with($ref, 'conference:') => 'conference',
            str_starts_with($ref, 'page:') => 'page',
            str_starts_with($ref, 'announcement:') => 'announcement',
            str_starts_with($ref, 'profile:') => 'businesshours',
            str_starts_with($ref, 'parking:') => 'parking',
            default => 'hangup',
        };
    }
}
