<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Outbound\Importing;

use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Importing\ImportExisting;
use CaptainPbx\CaptainCore\Importing\ImportIssue;
use CaptainPbx\CaptainCore\Importing\ImportMode;
use CaptainPbx\CaptainCore\Importing\ImportOutcome;
use CaptainPbx\CaptainCore\Importing\ImportRefs;
use CaptainPbx\CaptainCore\Importing\ImportTarget;
use CaptainPbx\CaptainCore\Importing\TenantWork;
use CaptainPbx\Modules\Outbound\Service\OutboundService;

final class OutboundRouteImportTarget implements ImportTarget
{
    public function __construct(
        private readonly OutboundService $routes,
        private readonly TenantWork $tenants,
    ) {
    }

    public function kind(): string
    {
        return 'outbound_route';
    }

    public function dependsOn(): array
    {
        return ['trunk'];
    }

    public function naturalKey(array $record): string
    {
        $source = trim((string) ($record['source_id'] ?? ''));
        if ($source !== '') {
            return $source;
        }

        return 'name:' . strtolower(trim((string) ($record['name'] ?? '')));
    }

    public function findExisting(TenantContext $tenant, string $naturalKey): ?ImportExisting
    {
        $name = str_starts_with($naturalKey, 'name:') ? substr($naturalKey, 5) : '';

        return $this->tenants->run($tenant, function () use ($name): ?ImportExisting {
            foreach ($this->routes->list() as $row) {
                if ($name !== '' && strtolower((string) ($row['name'] ?? '')) === $name) {
                    return new ImportExisting((string) $row['id'], $row);
                }
            }

            return null;
        });
    }

    public function validate(TenantContext $tenant, array $record, ImportRefs $refs): array
    {
        $issues = [];
        $patterns = $record['patterns'] ?? [];
        if (!is_array($patterns) || $patterns === []) {
            $issues[] = new ImportIssue(ImportIssue::BLOCKER, 'pattern_invalid', 'patterns');
        }
        $refsIn = is_array($record['trunk_refs'] ?? null) ? $record['trunk_refs'] : [];
        $resolved = count(array_filter((array) ($record['trunk_ids'] ?? []), static fn (mixed $id): bool => trim((string) $id) !== ''));
        foreach ($refsIn as $ref) {
            $id = $refs->get(trim((string) $ref));
            // 'pending' = a trunk an earlier, saved import step creates before routes are written.
            if ($id !== null && $id !== '') {
                $resolved++;
            }
        }
        if ($resolved === 0) {
            $issues[] = new ImportIssue(ImportIssue::WARNING, 'no_trunk', 'trunk_ids');
        }

        return $issues;
    }

    public function upsert(TenantContext $tenant, array $record, ImportMode $mode, ImportRefs $refs): ImportOutcome
    {
        if ($mode === ImportMode::Skip) {
            return new ImportOutcome(ImportOutcome::SKIPPED, '');
        }
        $name = trim((string) ($record['name'] ?? ''));
        $patterns = is_array($record['patterns'] ?? null) ? $record['patterns'] : [];
        $trunkIds = [];
        foreach ((array) ($record['trunk_ids'] ?? []) as $id) {
            $id = trim((string) $id);
            if ($id !== '') {
                $trunkIds[] = $id;
            }
        }
        foreach ((array) ($record['trunk_refs'] ?? []) as $ref) {
            $id = $refs->get(trim((string) $ref)) ?? '';
            if ($id !== '' && $id !== 'pending') {
                $trunkIds[] = $id;
            }
        }
        if ($name === '' || $patterns === [] || $trunkIds === []) {
            return new ImportOutcome(ImportOutcome::SKIPPED, '');
        }

        return $this->tenants->run($tenant, function () use ($record, $name, $patterns, $trunkIds, $mode): ImportOutcome {
            foreach ($this->routes->list() as $row) {
                if ((string) ($row['name'] ?? '') === $name) {
                    return new ImportOutcome(
                        $mode === ImportMode::CreateOnly ? ImportOutcome::UNCHANGED : ImportOutcome::UPDATED,
                        (string) $row['id'],
                    );
                }
            }
            $created = $this->routes->create([
                'name' => $name,
                'patterns' => $patterns,
                'trunk_ids' => $trunkIds,
                'enabled' => true,
                'emergency' => !empty($record['emergency']),
                'priority' => max(1, (int) ($record['priority'] ?? 100)),
                'outbound_cid' => trim((string) ($record['outbound_cid'] ?? '')),
                'cid_mode' => (string) ($record['cid_mode'] ?? 'keep_extension'),
            ]);

            return new ImportOutcome(ImportOutcome::CREATED, (string) $created['id']);
        });
    }

    public function snapshot(TenantContext $tenant, string $id): array
    {
        return $this->tenants->run($tenant, function () use ($id): array {
            foreach ($this->routes->list() as $row) {
                if ((string) ($row['id'] ?? '') === $id) {
                    return $row;
                }
            }

            return [];
        });
    }

    public function restore(TenantContext $tenant, string $id, array $snapshot): void
    {
        $this->tenants->run($tenant, function () use ($id, $snapshot): void {
            $this->routes->update($id, [
                'name' => (string) ($snapshot['name'] ?? ''),
                'patterns' => $snapshot['patterns'] ?? [],
                'trunk_ids' => $snapshot['trunk_ids'] ?? [],
            ]);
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
}
