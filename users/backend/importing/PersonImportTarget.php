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

final class PersonImportTarget implements ImportTarget
{
    public function __construct(
        private readonly UserService $users,
        private readonly RecordsFactory $factory,
        private readonly TenantWork $tenants,
    ) {
    }

    public function kind(): string
    {
        return 'person';
    }

    public function dependsOn(): array
    {
        return [];
    }

    public function naturalKey(array $record): string
    {
        return 'login:' . strtolower(trim((string) ($record['username'] ?? '')));
    }

    public function findExisting(TenantContext $tenant, string $naturalKey): ?ImportExisting
    {
        return $this->tenants->run($tenant, function () use ($tenant, $naturalKey): ?ImportExisting {
            $login = strtolower(preg_replace('/^login:/', '', $naturalKey) ?? '');
            if ($login === '') {
                return null;
            }
            try {
                $found = $this->users->lookupByUsername($login);
            } catch (\Throwable) {
                return null;
            }
            $id = (string) ($found['id'] ?? '');
            if ($id === '') {
                return null;
            }
            $links = $this->factory->tenant('users_user_tenants', $tenant)->where(['user_id' => $id]);
            if ($links === []) {
                return null;
            }
            $user = $this->users->get($id);

            return new ImportExisting($id, $user);
        });
    }

    public function validate(TenantContext $tenant, array $record, ImportRefs $refs): array
    {
        $issues = [];
        $username = strtolower(trim((string) ($record['username'] ?? '')));
        if ($username === '' || preg_match('/^[a-z0-9._-]+$/', $username) !== 1) {
            $clean = strtolower(trim((string) preg_replace('/[^a-z0-9._-]+/', '.', (string) ($record['username'] ?? '')), '.'));
            $issues[] = new ImportIssue(
                ImportIssue::BLOCKER,
                'invalid_login',
                'username',
                [],
                ['username' => $clean !== '' ? $clean : 'user'],
            );
        }
        $hash = (string) ($record['password_hash'] ?? '');
        $keepHash = (bool) preg_match('/^\$2[ayb]\$/', $hash);
        $password = trim((string) ($record['password'] ?? ''));
        if ($password === '' && !$keepHash && $this->findExisting($tenant, $this->naturalKey($record)) === null) {
            $issues[] = new ImportIssue(ImportIssue::BLOCKER, 'missing_password', 'password');
        }
        if (trim((string) ($record['email'] ?? '')) === '') {
            $issues[] = new ImportIssue(ImportIssue::WARNING, 'missing_email', 'email');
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
            $payload = [
                'username' => strtolower(trim((string) $record['username'])),
                'display_name' => trim((string) ($record['display_name'] ?? $record['username'] ?? '')),
                'email' => $record['email'] ?? null,
                'password' => (string) ($record['password'] ?? ''),
                'role' => (string) ($record['role'] ?? RoleCatalog::TENANT_USER),
                'status' => (string) ($record['status'] ?? 'active'),
            ];
            if ($existing === null) {
                $created = $this->users->create($payload);

                return new ImportOutcome(ImportOutcome::CREATED, (string) $created['id']);
            }
            if ($mode === ImportMode::CreateOnly) {
                return new ImportOutcome(ImportOutcome::UNCHANGED, $existing->id);
            }
            if ($mode === ImportMode::MergeEmpty) {
                foreach (['display_name', 'email', 'status'] as $field) {
                    $cur = $existing->values[$field] ?? null;
                    if ($cur !== null && $cur !== '') {
                        unset($payload[$field]);
                    }
                }
            }
            unset($payload['password']);
            if (($record['password'] ?? '') !== '' && $mode === ImportMode::Replace) {
                $payload['password'] = $record['password'];
            }
            $this->users->update($existing->id, $payload);

            return new ImportOutcome(ImportOutcome::UPDATED, $existing->id);
        });
    }

    public function snapshot(TenantContext $tenant, string $id): array
    {
        return $this->tenants->run($tenant, function () use ($id): array {
            $user = $this->users->get($id);
            unset($user['created_at'], $user['updated_at']);

            return $user;
        });
    }

    public function restore(TenantContext $tenant, string $id, array $snapshot): void
    {
        $this->tenants->run($tenant, function () use ($id, $snapshot): void {
            $this->users->update($id, [
                'display_name' => $snapshot['display_name'] ?? '',
                'email' => $snapshot['email'] ?? null,
                'status' => $snapshot['status'] ?? 'active',
            ]);
        });
    }

    public function remove(TenantContext $tenant, string $id): void
    {
        $this->tenants->run($tenant, function () use ($id): void {
            $this->users->delete($id);
        });
    }

    public function finish(TenantContext $tenant): void
    {
    }
}
