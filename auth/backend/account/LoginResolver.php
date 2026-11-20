<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Auth\Account;

use CaptainPbx\CaptainCore\Database\Connection;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\Ulid;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Security\AuthenticationException;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;

/**
 * Platform usernames are unique appliance-wide. Tenant usernames are unique per tenant.
 * Admin/portal login may use optional username@tenant-slug (same shape as the user portal).
 */
final class LoginResolver
{
    public const AMBIGUOUS = 'Use username@tenant-slug to sign in';

    private bool $sawTenantLoginTable = false;

    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly Connection $connection,
        private readonly TenantLookup $tenants,
    ) {
    }

    /**
     * @return array<string, mixed>|null auth_accounts row
     */
    public function findAccount(string $login, ?string $hostTenantId = null): ?array
    {
        try {
            $hit = $this->resolve($login, $hostTenantId);
        } catch (AuthenticationException) {
            return null;
        }

        return $hit['account'] ?? null;
    }

    /**
     * @return array{account: array<string, mixed>, tenant_id: ?string}|null
     */
    public function resolve(string $login, ?string $hostTenantId = null): ?array
    {
        $login = strtolower(trim($login));
        if ($login === '') {
            return null;
        }

        [$local, $tenantId, $asEmail] = $this->parse($login, $hostTenantId);
        if ($asEmail) {
            $byEmail = $this->accounts()->where(['email' => $login]);

            return $byEmail === [] ? null : ['account' => $byEmail[0], 'tenant_id' => $hostTenantId];
        }
        if ($tenantId !== null) {
            $identityId = $this->identityIdInTenant($tenantId, $local);
            if ($identityId === null) {
                return null;
            }
            $account = $this->accounts()->find($identityId);

            return $account === null ? null : ['account' => $account, 'tenant_id' => $tenantId];
        }

        $platform = $this->platformByUsername($local);
        if ($platform !== null) {
            return ['account' => $platform, 'tenant_id' => null];
        }

        $matches = $this->tenantMatches($local);
        if ($matches === []) {
            return null;
        }
        if (count($matches) > 1) {
            throw new AuthenticationException(self::AMBIGUOUS);
        }

        $account = $this->accounts()->find($matches[0]['identity_id']);
        if ($account === null) {
            return null;
        }

        return ['account' => $account, 'tenant_id' => $matches[0]['tenant_id']];
    }

    public function assertTenantUsernameAvailable(string $tenantId, string $username, ?string $exceptIdentityId = null): void
    {
        $username = strtolower(trim($username));
        if ($username === '') {
            throw new ValidationException(['username' => ['required']]);
        }
        $this->assertNotTakenByPlatform($username, $exceptIdentityId);
        $identityId = $this->identityIdInTenant($tenantId, $username);
        if ($identityId !== null && $identityId !== $exceptIdentityId) {
            throw new ValidationException(['username' => ['unique']]);
        }
    }

    public function assertPlatformUsernameAvailable(string $username, ?string $exceptIdentityId = null): void
    {
        $username = strtolower(trim($username));
        $this->assertNotTakenByPlatform($username, $exceptIdentityId);
        foreach ($this->tenantMatches($username) as $match) {
            if ($match['identity_id'] !== (string) $exceptIdentityId) {
                throw new ValidationException(['username' => ['unique']]);
            }
        }
    }

    private function assertNotTakenByPlatform(string $username, ?string $exceptIdentityId): void
    {
        $row = $this->platformByUsername($username);
        if ($row !== null && (string) $row['id'] !== (string) $exceptIdentityId) {
            throw new ValidationException(['username' => ['unique']]);
        }
    }

    public function assertEmailAvailable(?string $email, ?string $exceptIdentityId = null): void
    {
        if ($email === null) {
            return;
        }
        $email = strtolower(trim($email));
        if ($email === '') {
            return;
        }
        $rows = $this->accounts()->where(['email' => $email]);
        if ($rows !== [] && (string) $rows[0]['id'] !== (string) $exceptIdentityId) {
            throw new ValidationException(['email' => ['unique']]);
        }
    }

    public function bindTenantLogin(string $tenantId, string $identityId, string $username, ?string $email): void
    {
        $ctx = TenantContext::forTenant($tenantId);
        $rows = $this->factory->tenant('auth_tenant_logins', $ctx)->where(['identity_id' => $identityId]);
        $payload = [
            'identity_id' => $identityId,
            'username' => strtolower(trim($username)),
            'email' => $email,
        ];
        if ($rows === []) {
            $this->factory->tenant('auth_tenant_logins', $ctx)->insert($payload);

            return;
        }
        $this->factory->tenant('auth_tenant_logins', $ctx)->update((string) $rows[0]['id'], $payload);
    }

    public function unbindTenantLogin(string $tenantId, string $identityId): void
    {
        $ctx = TenantContext::forTenant($tenantId);
        $rows = $this->factory->tenant('auth_tenant_logins', $ctx);
        foreach ($rows->where(['identity_id' => $identityId]) as $row) {
            $rows->delete((string) $row['id']);
        }
    }

    public function deleteForIdentity(string $identityId): void
    {
        if (!$this->connection->isConfigured() || $identityId === '' || !Ulid::isValid($identityId)) {
            return;
        }
        if (!$this->hasTenantLoginTable()) {
            return;
        }
        $this->connection->execute('DELETE FROM auth_tenant_logins WHERE identity_id = ?', [$identityId]);
    }

    /**
     * @return array{0: string, 1: ?string, 2: bool} local, tenantId, isEmail
     */
    private function parse(string $login, ?string $hostTenantId): array
    {
        if (!str_contains($login, '@')) {
            return [$login, $hostTenantId, false];
        }
        [$left, $right] = explode('@', $login, 2);
        $left = trim($left);
        $right = strtolower(trim($right));
        $fromRhs = $this->tenants->idBySlugOrDomain($right);
        if ($fromRhs !== null) {
            if ($hostTenantId !== null && $hostTenantId !== $fromRhs) {
                throw new AuthenticationException('Invalid credentials');
            }

            return [$left, $fromRhs, false];
        }

        return [$login, $hostTenantId, true];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function platformByUsername(string $username): ?array
    {
        foreach ($this->accounts()->where(['username' => $username]) as $row) {
            if ((int) ($row['is_platform_admin'] ?? 0) === 1) {
                return $row;
            }
        }

        return null;
    }

    private function identityIdInTenant(string $tenantId, string $username): ?string
    {
        if (!$this->hasTenantLoginTable()) {
            return null;
        }
        $ctx = TenantContext::forTenant($tenantId);
        $rows = $this->factory->tenant('auth_tenant_logins', $ctx)->where(['username' => $username]);
        if ($rows === []) {
            return null;
        }

        return (string) $rows[0]['identity_id'];
    }

    /**
     * @return list<array{tenant_id: string, identity_id: string}>
     */
    private function tenantMatches(string $username): array
    {
        if (!$this->hasTenantLoginTable()) {
            return [];
        }
        $rows = $this->connection->select(
            'SELECT tenant_id, identity_id FROM auth_tenant_logins WHERE username = ?',
            [$username],
        );
        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'tenant_id' => (string) $row['tenant_id'],
                'identity_id' => (string) $row['identity_id'],
            ];
        }

        return $out;
    }

    private function accounts(): \CaptainPbx\CaptainCore\Database\Repository\Records
    {
        return $this->factory->global('auth_accounts');
    }

    private function hasTenantLoginTable(): bool
    {
        if ($this->sawTenantLoginTable === true) {
            return true;
        }
        $this->sawTenantLoginTable = $this->connection->selectOne(
            $this->connection->driver() === 'mysql'
                ? 'SELECT TABLE_NAME AS n FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
                : "SELECT name AS n FROM sqlite_master WHERE type = 'table' AND name = ?",
            ['auth_tenant_logins'],
        ) !== null;

        return $this->sawTenantLoginTable;
    }
}
