<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Users\Repository;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\Ulid;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Http\ConflictException;
use CaptainPbx\CaptainCore\Security\AccountDirectory;
use CaptainPbx\CaptainCore\Security\AccountProvisioner;
use CaptainPbx\CaptainCore\Security\LinkedUserDirectory;
use CaptainPbx\CaptainCore\Security\SecretBox;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;
use CaptainPbx\Modules\Users\Rbac\RoleCatalog;

/**
 * Owner user rows without ExtensionLookup - keeps Extensions ↔ Users acyclic.
 */
final class LinkedUserStore implements LinkedUserDirectory
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly ProfileRepository $profiles,
        private readonly AccountProvisioner $provisioner,
        private readonly AccountDirectory $accounts,
        private readonly RoleCatalog $roles,
        private readonly CurrentTenant $current,
        private readonly TenantLookup $tenants,
        private readonly SecretBox $secrets,
    ) {
    }

    public function provisionOwner(string $extensionId, string $number, string $displayName, array $opts = []): array
    {
        $ctx = $this->current->requireTenant();
        $this->assertUserCapacity($ctx);
        $username = strtolower(trim((string) ($opts['username'] ?? '')));
        if ($username === '') {
            $username = strtolower($number);
        }
        $email = isset($opts['email']) ? strtolower(trim((string) $opts['email'])) : null;
        if ($email === '') {
            $email = null;
        }
        $provided = trim((string) ($opts['password'] ?? ''));
        $password = $provided !== '' ? $provided : bin2hex(random_bytes(8));
        $roleKey = (string) ($opts['role'] ?? RoleCatalog::TENANT_USER);
        $role = $this->roles->findByKey($roleKey);
        if ($role === null || !in_array($roleKey, RoleCatalog::assignable(), true)) {
            throw new ValidationException(['role' => ['invalid']]);
        }
        $accountId = $this->provisioner->createAccount(
            $username,
            $email,
            $password,
            $ctx->tenantId(),
            $provided === '',
        );
        $userId = Ulid::generate();
        $this->profiles->insert([
            'id' => $userId,
            'auth_account_id' => $accountId,
            'display_name' => $displayName,
            'status' => 'active',
        ]);
        $this->factory->global('users_user_identities')->insert([
            'user_id' => $userId,
            'identity_id' => $accountId,
            'is_primary' => 1,
        ]);
        $this->factory->tenant('users_user_tenants', $ctx)->insert([
            'user_id' => $userId,
        ]);
        $this->factory->tenant('users_user_roles', $ctx)->insert([
            'user_id' => $userId,
            'role_id' => $role['id'],
        ]);
        $this->factory->tenant('users_user_extensions', $ctx)->insert([
            'user_id' => $userId,
            'extension_id' => $extensionId,
            'relation' => 'owner',
            'password_enc' => $this->secrets->encrypt($password),
        ]);

        return [
            'user_id' => $userId,
            'username' => $username,
            'web_password' => $password,
            'role' => $roleKey,
        ];
    }

    public function setOwnerPassword(string $extensionId, string $password): void
    {
        $password = trim($password);
        if ($password === '') {
            return;
        }
        if ($this->revealOwnerPassword($extensionId) === $password) {
            return;
        }
        if (strlen($password) < 10) {
            return;
        }
        $owner = $this->ownerForExtension($extensionId);
        if ($owner === null) {
            throw new ValidationException(['password' => ['no_user']]);
        }
        $identityId = null;
        foreach ($this->factory->global('users_user_identities')->where(['user_id' => $owner['id']]) as $row) {
            $identityId = (string) $row['identity_id'];
            break;
        }
        if ($identityId === null || $identityId === '') {
            throw new ValidationException(['password' => ['no_user']]);
        }
        $this->provisioner->setPassword($identityId, $password);
        $this->storeOwnerPasswordEnc($extensionId, $password);
    }

    public function revealOwnerPassword(string $extensionId): ?string
    {
        $ctx = $this->current->context();
        if (!$ctx->isTenant()) {
            return null;
        }
        foreach ($this->factory->tenant('users_user_extensions', $ctx)->where(['extension_id' => $extensionId]) as $row) {
            if ((string) $row['relation'] !== 'owner') {
                continue;
            }
            $enc = (string) ($row['password_enc'] ?? '');
            if ($enc === '') {
                return null;
            }
            try {
                return $this->secrets->decrypt($enc);
            } catch (\Throwable) {
                return null;
            }
        }

        return null;
    }

    public function rememberUserPassword(string $userId, string $password): void
    {
        $ctx = $this->current->context();
        if (!$ctx->isTenant() || $userId === '' || $password === '') {
            return;
        }
        $records = $this->factory->tenant('users_user_extensions', $ctx);
        $cipher = $this->secrets->encrypt($password);
        foreach ($records->where(['user_id' => $userId]) as $row) {
            if ((string) $row['relation'] !== 'owner') {
                continue;
            }
            $records->update((string) $row['id'], ['password_enc' => $cipher]);
        }
    }

    public function revealUserPassword(string $userId): ?string
    {
        $ctx = $this->current->context();
        if (!$ctx->isTenant() || $userId === '') {
            return null;
        }
        foreach ($this->factory->tenant('users_user_extensions', $ctx)->where(['user_id' => $userId]) as $row) {
            if ((string) $row['relation'] !== 'owner') {
                continue;
            }
            $enc = (string) ($row['password_enc'] ?? '');
            if ($enc === '') {
                continue;
            }
            try {
                return $this->secrets->decrypt($enc);
            } catch (\Throwable) {
                return null;
            }
        }

        return null;
    }

    public function syncDisplayName(string $extensionId, string $displayName): void
    {
        $ctx = $this->current->context();
        if (!$ctx->isTenant() || $displayName === '') {
            return;
        }
        foreach ($this->factory->tenant('users_user_extensions', $ctx)->where(['extension_id' => $extensionId]) as $link) {
            if ((string) $link['relation'] !== 'owner') {
                continue;
            }
            $this->profiles->update((string) $link['user_id'], ['display_name' => $displayName]);
        }
    }

    public function ownerForExtension(string $extensionId): ?array
    {
        $ctx = $this->current->context();
        if (!$ctx->isTenant()) {
            return null;
        }
        $links = $this->factory->tenant('users_user_extensions', $ctx)->where(['extension_id' => $extensionId]);
        $owner = null;
        foreach ($links as $link) {
            if ((string) $link['relation'] === 'owner') {
                $owner = $link;
                break;
            }
        }
        if ($owner === null) {
            return null;
        }
        $userId = (string) $owner['user_id'];
        $profile = $this->profiles->find($userId);
        if ($profile === null) {
            return null;
        }
        $username = $userId;
        $identityRows = $this->factory->global('users_user_identities')->where(['user_id' => $userId]);
        if ($identityRows !== []) {
            $account = $this->accounts->find((string) $identityRows[0]['identity_id']);
            if ($account !== null) {
                $username = (string) $account['username'];
            }
        }
        $roleKey = RoleCatalog::TENANT_USER;
        foreach ($this->factory->tenant('users_user_roles', $ctx)->where(['user_id' => $userId]) as $row) {
            foreach ($this->roles->all() as $r) {
                if ($r['id'] === $row['role_id']) {
                    $roleKey = (string) $r['key'];
                    break 2;
                }
            }
        }

        return [
            'id' => $userId,
            'username' => $username,
            'display_name' => (string) $profile['display_name'],
            'role' => $roleKey,
        ];
    }

    public function unlinkExtension(string $extensionId): void
    {
        $ctx = $this->current->context();
        if (!$ctx->isTenant()) {
            return;
        }
        $records = $this->factory->tenant('users_user_extensions', $ctx);
        foreach ($records->where(['extension_id' => $extensionId]) as $row) {
            $records->delete((string) $row['id']);
        }
    }

    public function deleteOwnerForExtension(string $extensionId): void
    {
        $ctx = $this->current->context();
        if (!$ctx->isTenant()) {
            return;
        }
        $userId = null;
        foreach ($this->factory->tenant('users_user_extensions', $ctx)->where(['extension_id' => $extensionId]) as $link) {
            if ((string) $link['relation'] === 'owner') {
                $userId = (string) $link['user_id'];
                break;
            }
        }
        if ($userId === null) {
            $this->unlinkExtension($extensionId);

            return;
        }
        $this->purgeFromTenant($userId);
    }

    public function purgeFromTenant(string $userId): void
    {
        $ctx = $this->current->requireTenant();
        $extLinks = $this->factory->tenant('users_user_extensions', $ctx);
        foreach ($extLinks->where(['user_id' => $userId]) as $row) {
            $extLinks->delete((string) $row['id']);
        }
        $roles = $this->factory->tenant('users_user_roles', $ctx);
        foreach ($roles->where(['user_id' => $userId]) as $row) {
            $roles->delete((string) $row['id']);
        }
        $members = $this->factory->tenant('users_user_tenants', $ctx);
        foreach ($members->where(['user_id' => $userId]) as $row) {
            $members->delete((string) $row['id']);
        }
        $groups = $this->factory->tenant('groups_memberships', $ctx);
        foreach ($groups->where(['user_id' => $userId]) as $row) {
            $groups->delete((string) $row['id']);
        }
        $identityId = null;
        foreach ($this->factory->global('users_user_identities')->where(['user_id' => $userId]) as $row) {
            $identityId = (string) $row['identity_id'];
            break;
        }
        if ($identityId !== null && $identityId !== '') {
            $this->provisioner->releaseTenantLogin($identityId, $ctx->tenantId());
        }
        if (!$this->hasTenantMembership($userId)) {
            $this->purgeGlobalUser($userId);
        }
    }

    private function hasTenantMembership(string $userId): bool
    {
        foreach ($this->tenants->activeTenants() as $tenant) {
            $ctx = TenantContext::forTenant((string) $tenant['id']);
            if ($this->factory->tenant('users_user_tenants', $ctx)->where(['user_id' => $userId]) !== []) {
                return true;
            }
        }

        return false;
    }

    private function purgeGlobalUser(string $userId): void
    {
        $identityId = null;
        foreach ($this->factory->global('users_user_identities')->where(['user_id' => $userId]) as $row) {
            if ($identityId === null) {
                $identityId = (string) $row['identity_id'];
            }
            $this->factory->global('users_user_identities')->delete((string) $row['id']);
        }
        $profile = $this->profiles->find($userId);
        if ($profile !== null && $identityId === null && isset($profile['auth_account_id'])) {
            $identityId = (string) $profile['auth_account_id'];
        }
        foreach ($this->factory->global('users_user_platform_roles')->where(['user_id' => $userId]) as $row) {
            $this->factory->global('users_user_platform_roles')->delete((string) $row['id']);
        }
        if ($profile !== null) {
            $this->profiles->delete($userId);
        }
        if ($identityId !== null && $identityId !== '') {
            $this->provisioner->deleteAccount($identityId);
        }
    }

    private function storeOwnerPasswordEnc(string $extensionId, string $password): void
    {
        $ctx = $this->current->requireTenant();
        $records = $this->factory->tenant('users_user_extensions', $ctx);
        foreach ($records->where(['extension_id' => $extensionId]) as $row) {
            if ((string) $row['relation'] !== 'owner') {
                continue;
            }
            $records->update((string) $row['id'], [
                'password_enc' => $this->secrets->encrypt($password),
            ]);

            return;
        }
    }

    private function assertUserCapacity(TenantContext $ctx): void
    {
        $license = $this->tenants->license($ctx->tenantId());
        $used = count($this->factory->tenant('users_user_tenants', $ctx)->all());
        if ($used >= $license['max_users']) {
            throw new ConflictException(sprintf(
                'This tenant has no user seats left (limit %d). Raise the limit under Tenants, or shorten the range.',
                $license['max_users'],
            ));
        }
    }
}
