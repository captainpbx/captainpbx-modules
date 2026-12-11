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
use CaptainPbx\CaptainCore\Security\AccountDirectory;
use CaptainPbx\Modules\Users\Rbac\RoleCatalog;
use CaptainPbx\Modules\Users\Service\UserService;

final class PersonImportTarget implements ImportTarget
{
    public function __construct(
        private readonly UserService $users,
        private readonly RecordsFactory $factory,
        private readonly TenantWork $tenants,
        private readonly AccountDirectory $accounts,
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
            $userId = $this->userIdForLoginInTenant($tenant, $login);
            if ($userId === '') {
                return null;
            }
            $user = $this->users->get($userId);

            return new ImportExisting($userId, $user);
        });
    }

    public function validate(TenantContext $tenant, array $record, ImportRefs $refs): array
    {
        return $this->tenants->run($tenant, function () use ($tenant, $record, $refs): array {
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
            $existing = $this->findExisting($tenant, $this->naturalKey($record));
            if ($password === '' && !$keepHash && $existing === null) {
                $issues[] = new ImportIssue(ImportIssue::WARNING, 'invite_password', 'password');
            }
            $dropEmail = !empty($record['drop_email']);
            $linkLogin = strtolower(trim((string) ($record['link_login'] ?? '')));
            if ($linkLogin !== '') {
                if ($this->userIdForLoginInTenant($tenant, $linkLogin) === '') {
                    $issues[] = new ImportIssue(ImportIssue::BLOCKER, 'link_login_missing', 'link_login');
                }

                return $issues;
            }
            if ($username !== '' && preg_match('/^[a-z0-9._-]+$/', $username) === 1 && $existing === null) {
                $loginOwner = $this->userIdForLoginInTenant($tenant, $username);
                if ($loginOwner !== '' && !$this->createdByThisImport($refs, $loginOwner)) {
                    $suggest = $this->freeUsername($tenant, $username);
                    $issues[] = new ImportIssue(
                        ImportIssue::BLOCKER,
                        'login_taken',
                        'username',
                        ['username' => $suggest],
                        ['username' => $suggest],
                    );
                }
            }
            $email = $dropEmail ? '' : strtolower(trim((string) ($record['email'] ?? '')));
            if ($email === '') {
                if (!$dropEmail) {
                    $issues[] = new ImportIssue(ImportIssue::WARNING, 'missing_email', 'email');
                }

                return $issues;
            }
            $holder = $this->accounts->findByLogin($email);
            $holderId = is_array($holder) ? (string) ($holder['id'] ?? '') : '';
            $selfId = is_array($existing?->values) ? (string) ($existing->values['identity_id'] ?? '') : '';
            $holderUser = $holderId !== '' ? $this->userIdForIdentityInTenant($tenant, $holderId) : '';
            if ($holderId !== '' && $holderId !== $selfId && !$this->createdByThisImport($refs, $holderUser)) {
                $inOrg = $this->userIdForIdentityInTenant($tenant, $holderId);
                $choices = ['drop_email', 'change_email'];
                $suggestion = ['choices' => $choices];
                if ($inOrg !== '') {
                    $local = $this->usernameForIdentity($tenant, $holderId);
                    $choices[] = 'link_login';
                    $suggestion = [
                        'choices' => $choices,
                        'link_login' => $local !== '' ? $local : (string) ($holder['username'] ?? ''),
                    ];
                }
                $issues[] = new ImportIssue(ImportIssue::BLOCKER, 'email_taken', 'email', [], $suggestion);
            }

            return $issues;
        });
    }

    public function upsert(TenantContext $tenant, array $record, ImportMode $mode, ImportRefs $refs): ImportOutcome
    {
        return $this->tenants->run($tenant, function () use ($tenant, $record, $mode): ImportOutcome {
            $linkLogin = strtolower(trim((string) ($record['link_login'] ?? '')));
            if ($linkLogin !== '') {
                $userId = $this->userIdForLoginInTenant($tenant, $linkLogin);
                if ($userId === '') {
                    throw new \RuntimeException('link_login_missing');
                }

                return new ImportOutcome(ImportOutcome::UNCHANGED, $userId);
            }
            if ($mode === ImportMode::Skip) {
                $existing = $this->findExisting($tenant, $this->naturalKey($record));

                return new ImportOutcome(ImportOutcome::SKIPPED, $existing->id ?? '');
            }
            $existing = $this->findExisting($tenant, $this->naturalKey($record));
            $email = !empty($record['drop_email']) ? null : ($record['email'] ?? null);
            if (is_string($email) && trim($email) === '') {
                $email = null;
            }
            $payload = [
                'username' => strtolower(trim((string) $record['username'])),
                'display_name' => trim((string) ($record['display_name'] ?? $record['username'] ?? '')),
                'email' => $email,
                'password' => (string) ($record['password'] ?? ''),
                'role' => (string) ($record['role'] ?? RoleCatalog::TENANT_USER),
                'status' => (string) ($record['status'] ?? 'active'),
            ];
            foreach (array_keys(UserService::DETAILS) as $field) {
                $value = trim((string) ($record[$field] ?? ''));
                if ($value !== '') {
                    $payload[$field] = $value;
                }
            }
            if ($payload['password'] === '') {
                $payload['password'] = bin2hex(random_bytes(8)) . 'Aa1!';
            }
            if ($existing === null) {
                $created = $this->users->create($payload);
                $this->keepHash((string) $created['id'], $record);

                return new ImportOutcome(ImportOutcome::CREATED, (string) $created['id']);
            }
            if ($mode === ImportMode::CreateOnly) {
                return new ImportOutcome(ImportOutcome::UNCHANGED, $existing->id);
            }
            if ($mode === ImportMode::MergeEmpty) {
                foreach (['display_name', 'email', 'status', ...array_keys(UserService::DETAILS)] as $field) {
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
            $patch = [
                'display_name' => $snapshot['display_name'] ?? '',
                'email' => $snapshot['email'] ?? null,
                'status' => $snapshot['status'] ?? 'active',
            ];
            foreach (array_keys(UserService::DETAILS) as $field) {
                if (array_key_exists($field, $snapshot)) {
                    $patch[$field] = $snapshot[$field];
                }
            }
            $this->users->update($id, $patch);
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

    /**
     * @param array<string, mixed> $record
     */
    private function keepHash(string $userId, array $record): void
    {
        $hash = (string) ($record['password_hash'] ?? '');
        if (preg_match('/^\$2[ayb]\$/', $hash) !== 1) {
            return;
        }
        $user = $this->users->get($userId);
        $aid = (string) ($user['identity_id'] ?? '');
        if ($aid === '') {
            return;
        }
        $this->factory->global('auth_accounts')->update($aid, ['password_hash' => $hash]);
    }

    private function createdByThisImport(ImportRefs $refs, string $userId): bool
    {
        if ($userId === '' || $userId === 'pending') {
            return false;
        }

        return in_array($userId, $refs->all(), true);
    }

    private function userIdForLoginInTenant(TenantContext $tenant, string $login): string
    {
        $login = strtolower(trim($login));
        if ($login === '') {
            return '';
        }
        try {
            foreach ($this->factory->tenant('auth_tenant_logins', $tenant)->where(['username' => $login]) as $row) {
                $uid = $this->userIdForIdentityInTenant($tenant, (string) ($row['identity_id'] ?? ''));
                if ($uid !== '') {
                    return $uid;
                }
            }
        } catch (\Throwable) {
        }
        try {
            $found = $this->users->lookupByUsername($login);
        } catch (\Throwable) {
            return '';
        }
        $id = (string) ($found['id'] ?? '');
        if ($id === '') {
            return '';
        }
        $links = $this->factory->tenant('users_user_tenants', $tenant)->where(['user_id' => $id]);

        return $links === [] ? '' : $id;
    }

    private function userIdForIdentityInTenant(TenantContext $tenant, string $identityId): string
    {
        if ($identityId === '') {
            return '';
        }
        $userId = '';
        foreach ($this->factory->global('users_user_identities')->where(['identity_id' => $identityId]) as $row) {
            $userId = (string) ($row['user_id'] ?? '');
            break;
        }
        if ($userId === '') {
            return '';
        }
        $links = $this->factory->tenant('users_user_tenants', $tenant)->where(['user_id' => $userId]);

        return $links === [] ? '' : $userId;
    }

    private function usernameForIdentity(TenantContext $tenant, string $identityId): string
    {
        try {
            foreach ($this->factory->tenant('auth_tenant_logins', $tenant)->where(['identity_id' => $identityId]) as $row) {
                $name = strtolower(trim((string) ($row['username'] ?? '')));
                if ($name !== '') {
                    return $name;
                }
            }
        } catch (\Throwable) {
        }
        $account = $this->accounts->find($identityId);

        return strtolower(trim((string) ($account['username'] ?? '')));
    }

    private function freeUsername(TenantContext $tenant, string $base): string
    {
        $base = strtolower(trim($base));
        if ($base === '') {
            $base = 'user';
        }
        for ($i = 2; $i < 80; $i++) {
            $try = $base . '.' . (string) $i;
            if ($this->userIdForLoginInTenant($tenant, $try) === '') {
                return $try;
            }
        }

        return $base . '.' . bin2hex(random_bytes(2));
    }
}
