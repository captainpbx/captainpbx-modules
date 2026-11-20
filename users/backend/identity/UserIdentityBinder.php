<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Users\Identity;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Ulid;
use CaptainPbx\CaptainCore\Security\UserIdentityDirectory;
use CaptainPbx\Modules\Users\Rbac\RoleCatalog;
use CaptainPbx\Modules\Users\Repository\ProfileRepository;

final class UserIdentityBinder implements UserIdentityDirectory
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly ProfileRepository $profiles,
        private readonly RoleCatalog $roles,
    ) {
    }

    public function userIdForIdentity(string $identityId): ?string
    {
        if (!Ulid::isValid($identityId)) {
            return null;
        }
        $rows = $this->factory->global('users_user_identities')->where(['identity_id' => $identityId]);
        if ($rows === []) {
            $profile = $this->profiles->findByAccount($identityId);

            return $profile !== null ? (string) $profile['id'] : null;
        }

        return (string) $rows[0]['user_id'];
    }

    public function identityIdForUser(string $userId): ?string
    {
        if (!Ulid::isValid($userId)) {
            return null;
        }
        $rows = $this->factory->global('users_user_identities')->where(['user_id' => $userId]);
        if ($rows !== []) {
            return (string) $rows[0]['identity_id'];
        }
        $profile = $this->profiles->find($userId);
        if ($profile !== null && isset($profile['auth_account_id'])) {
            return (string) $profile['auth_account_id'];
        }

        return null;
    }

    public function provisionUser(string $identityId, string $displayName, bool $platformAdmin): string
    {
        $existing = $this->userIdForIdentity($identityId);
        if ($existing !== null) {
            if ($platformAdmin) {
                $this->grantPlatformAdmin($existing);
            }

            return $existing;
        }
        $userId = Ulid::generate();
        $this->profiles->insert([
            'id' => $userId,
            'auth_account_id' => $identityId,
            'display_name' => $displayName !== '' ? $displayName : $identityId,
            'status' => 'active',
        ]);
        $this->factory->global('users_user_identities')->insert([
            'user_id' => $userId,
            'identity_id' => $identityId,
            'is_primary' => 1,
        ]);
        if ($platformAdmin) {
            $this->grantPlatformAdmin($userId);
        }

        return $userId;
    }

    public function isPlatformAdmin(string $userId): bool
    {
        $rows = $this->factory->global('users_user_platform_roles')->where(['user_id' => $userId]);

        return $rows !== [];
    }

    public function purgeForIdentity(string $identityId): void
    {
        $userId = $this->userIdForIdentity($identityId);
        $identities = $this->factory->global('users_user_identities');
        foreach ($identities->where(['identity_id' => $identityId]) as $row) {
            $identities->delete((string) $row['id']);
            if ($userId === null) {
                $userId = (string) $row['user_id'];
            }
        }
        if ($userId === null) {
            return;
        }
        foreach ($identities->where(['user_id' => $userId]) as $row) {
            $identities->delete((string) $row['id']);
        }
        $roles = $this->factory->global('users_user_platform_roles');
        foreach ($roles->where(['user_id' => $userId]) as $row) {
            $roles->delete((string) $row['id']);
        }
        if ($this->profiles->find($userId) !== null) {
            $this->profiles->delete($userId);
        }
    }

    private function grantPlatformAdmin(string $userId): void
    {
        $role = $this->roles->findByKey(RoleCatalog::PLATFORM_ADMIN);
        if ($role === null) {
            return;
        }
        $have = $this->factory->global('users_user_platform_roles')->where([
            'user_id' => $userId,
            'role_id' => $role['id'],
        ]);
        if ($have === []) {
            $this->factory->global('users_user_platform_roles')->insert([
                'user_id' => $userId,
                'role_id' => $role['id'],
            ]);
        }
    }
}
