<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Groups\Importing;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Importing\ImportExisting;
use CaptainPbx\CaptainCore\Importing\ImportIssue;
use CaptainPbx\CaptainCore\Importing\ImportMode;
use CaptainPbx\CaptainCore\Importing\ImportOutcome;
use CaptainPbx\CaptainCore\Importing\ImportRefs;
use CaptainPbx\CaptainCore\Importing\ImportTarget;
use CaptainPbx\CaptainCore\Importing\TenantWork;
use CaptainPbx\Modules\Groups\Service\GroupService;

final class TeamImportTarget implements ImportTarget
{
    public function __construct(
        private readonly GroupService $groups,
        private readonly RecordsFactory $factory,
        private readonly TenantWork $tenants,
    ) {
    }

    public function kind(): string
    {
        return 'team';
    }

    public function dependsOn(): array
    {
        return [];
    }

    public function naturalKey(array $record): string
    {
        return 'name:' . mb_strtolower(trim((string) ($record['name'] ?? '')));
    }

    public function findExisting(TenantContext $tenant, string $naturalKey): ?ImportExisting
    {
        return $this->tenants->run($tenant, function () use ($tenant, $naturalKey): ?ImportExisting {
            $name = preg_replace('/^name:/', '', $naturalKey) ?? $naturalKey;
            foreach ($this->factory->tenant('groups_groups', $tenant)->where(['name' => $name]) as $row) {
                return new ImportExisting((string) $row['id'], $row);
            }
            foreach ($this->factory->tenant('groups_groups', $tenant)->filter([['name', 'LIKE', $name]]) as $row) {
                if ($this->naturalKey($row) === $naturalKey) {
                    return new ImportExisting((string) $row['id'], $row);
                }
            }

            return null;
        });
    }

    public function validate(TenantContext $tenant, array $record, ImportRefs $refs): array
    {
        $issues = [];
        if (trim((string) ($record['name'] ?? '')) === '') {
            $issues[] = new ImportIssue(ImportIssue::BLOCKER, 'missing_name', 'name');
        }

        return $issues;
    }

    public function upsert(TenantContext $tenant, array $record, ImportMode $mode, ImportRefs $refs): ImportOutcome
    {
        return $this->tenants->run($tenant, function () use ($tenant, $record, $mode): ImportOutcome {
            if ($mode === ImportMode::Skip) {
                $existing = $this->findExisting($tenant, $this->naturalKey($record));

                return new ImportOutcome(ImportOutcome::SKIPPED, $existing->id ?? '');
            }
            $existing = $this->findExisting($tenant, $this->naturalKey($record));
            if ($existing === null) {
                $created = $this->groups->create([
                    'name' => trim((string) $record['name']),
                    'description' => trim((string) ($record['description'] ?? '')),
                ]);

                return new ImportOutcome(ImportOutcome::CREATED, (string) $created['id']);
            }
            if ($mode === ImportMode::CreateOnly) {
                return new ImportOutcome(ImportOutcome::UNCHANGED, $existing->id);
            }
            $patch = $this->patch($existing->values, $record, $mode);
            if ($patch === []) {
                return new ImportOutcome(ImportOutcome::UNCHANGED, $existing->id);
            }
            $this->groups->update($existing->id, $patch);

            return new ImportOutcome(ImportOutcome::UPDATED, $existing->id);
        });
    }

    public function snapshot(TenantContext $tenant, string $id): array
    {
        return $this->tenants->run($tenant, function () use ($tenant, $id): array {
            return $this->factory->tenant('groups_groups', $tenant)->find($id) ?? [];
        });
    }

    public function restore(TenantContext $tenant, string $id, array $snapshot): void
    {
        $this->tenants->run($tenant, function () use ($id, $snapshot): void {
            $this->groups->update($id, [
                'name' => $snapshot['name'] ?? '',
                'description' => $snapshot['description'] ?? '',
            ]);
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
     * @param array<string, mixed> $existing
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    private function patch(array $existing, array $record, ImportMode $mode): array
    {
        $out = [];
        foreach (['name', 'description'] as $field) {
            if (!array_key_exists($field, $record)) {
                continue;
            }
            $next = $record[$field];
            $cur = $existing[$field] ?? null;
            if ($mode === ImportMode::MergeEmpty && $cur !== null && $cur !== '') {
                continue;
            }
            if ($next !== $cur) {
                $out[$field] = $next;
            }
        }

        return $out;
    }
}
