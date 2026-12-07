<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Users\Importing;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Importing\ImportExisting;
use CaptainPbx\CaptainCore\Importing\ImportIssue;
use CaptainPbx\CaptainCore\Importing\ImportMode;
use CaptainPbx\CaptainCore\Importing\ImportOutcome;
use CaptainPbx\CaptainCore\Importing\ImportRefs;
use CaptainPbx\CaptainCore\Importing\ImportTarget;
use CaptainPbx\CaptainCore\Importing\TenantWork;
use CaptainPbx\Modules\Users\Rbac\RoleCatalog;
use CaptainPbx\Modules\Users\Service\UserService;

final class PersonRoleImportTarget implements ImportTarget
{
    public function __construct(
        private readonly UserService $users,
        private readonly RecordsFactory $factory,
        private readonly TenantWork $tenants,
    ) {
    }

    public function kind(): string
    {
        return 'person_role';
    }

    public function dependsOn(): array
    {
        return ['person'];
    }

    public function naturalKey(array $record): string
    {
        return 'role:' . trim((string) ($record['user_id'] ?? '')) . ':' . trim((string) ($record['role'] ?? ''));
    }

    public function findExisting(TenantContext $tenant, string $naturalKey): ?ImportExisting
    {
        return $this->tenants->run($tenant, function () use ($tenant, $naturalKey): ?ImportExisting {
            $raw = preg_replace('/^role:/', '', $naturalKey) ?? '';
            $parts = explode(':', $raw, 2);
            $userId = $parts[0] ?? '';
            if ($userId === '') {
                return null;
            }
            foreach ($this->factory->tenant('users_user_roles', $tenant)->where(['user_id' => $userId]) as $row) {
                $key = 'role:' . $row['user_id'] . ':' . $this->roleKey($tenant, (string) $row['role_id']);
                if ($key === $naturalKey) {
                    return new ImportExisting((string) $row['id'], $row + ['role' => $this->roleKey($tenant, (string) $row['role_id'])]);
                }
            }

            return null;
        });
    }

    public function validate(TenantContext $tenant, array $record, ImportRefs $refs): array
    {
        $issues = [];
        if ($this->userId($record, $refs) === '') {
            $issues[] = new ImportIssue(ImportIssue::BLOCKER, 'missing_person', 'user_id');
        }
        $role = trim((string) ($record['role'] ?? ''));
        if ($role === '') {
            $issues[] = new ImportIssue(ImportIssue::BLOCKER, 'missing_role', 'role');
        }

        return $issues;
    }

    public function upsert(TenantContext $tenant, array $record, ImportMode $mode, ImportRefs $refs): ImportOutcome
    {
        return $this->tenants->run($tenant, function () use ($tenant, $record, $mode, $refs): ImportOutcome {
            $record['user_id'] = $this->userId($record, $refs);
            $record['role'] = trim((string) ($record['role'] ?? RoleCatalog::TENANT_USER));
            if ($mode === ImportMode::Skip) {
                $existing = $this->findExisting($tenant, $this->naturalKey($record));

                return new ImportOutcome(ImportOutcome::SKIPPED, $existing->id ?? '');
            }
            $existing = $this->findExisting($tenant, $this->naturalKey($record));
            if ($existing !== null) {
                return new ImportOutcome(ImportOutcome::UNCHANGED, $existing->id);
            }
            $this->users->assignRole($record['user_id'], ['role' => $record['role']]);
            $created = $this->findExisting($tenant, $this->naturalKey($record));

            return new ImportOutcome(ImportOutcome::CREATED, $created->id ?? '');
        });
    }

    public function snapshot(TenantContext $tenant, string $id): array
    {
        return $this->tenants->run($tenant, function () use ($tenant, $id): array {
            $row = $this->factory->tenant('users_user_roles', $tenant)->find($id) ?? [];
            if ($row !== []) {
                $row['role'] = $this->roleKey($tenant, (string) ($row['role_id'] ?? ''));
            }

            return $row;
        });
    }

    public function restore(TenantContext $tenant, string $id, array $snapshot): void
    {
        $this->tenants->run($tenant, function () use ($tenant, $id, $snapshot): void {
            $table = $this->factory->tenant('users_user_roles', $tenant);
            if ($table->find($id) !== null) {
                return;
            }
            $table->insert([
                'id' => $id,
                'user_id' => (string) ($snapshot['user_id'] ?? ''),
                'role_id' => (string) ($snapshot['role_id'] ?? ''),
            ]);
        });
    }

    public function remove(TenantContext $tenant, string $id): void
    {
        $this->tenants->run($tenant, function () use ($tenant, $id): void {
            $row = $this->factory->tenant('users_user_roles', $tenant)->find($id);
            if ($row !== null) {
                $this->factory->tenant('users_user_roles', $tenant)->delete($id);
            }
        });
    }

    public function finish(TenantContext $tenant): void
    {
    }

    /**
     * @param array<string, mixed> $record
     */
    private function userId(array $record, ImportRefs $refs): string
    {
        $id = trim((string) ($record['user_id'] ?? ''));
        if ($id !== '') {
            return $id;
        }
        $ref = trim((string) ($record['person_ref'] ?? ''));

        return $ref !== '' ? (string) ($refs->get($ref) ?? '') : '';
    }

    private function roleKey(TenantContext $tenant, string $roleId): string
    {
        foreach ($this->factory->global('users_roles')->all() as $role) {
            if ((string) $role['id'] === $roleId) {
                return (string) ($role['key'] ?? '');
            }
        }

        return '';
    }
}
