<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Users\Rbac;

use CaptainPbx\CaptainCore\Database\Connection;
use CaptainPbx\CaptainCore\Database\Repository\Records;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Ulid;

final class RoleCatalog
{
    public const PLATFORM_ADMIN = 'platform_admin';

    /** Never handed to an organization role, also not when a new module is installed. */
    public const PLATFORM_ONLY = ['auth.mfa.read', 'auth.mfa.write', 'users.roles.write', 'captainforge.read', 'captainforge.write'];
    public const TENANT_ADMIN = 'tenant_admin';
    public const TENANT_LIMITED = 'tenant_limited';
    public const TENANT_READONLY = 'tenant_readonly';
    public const TENANT_USER = 'tenant_user';

    /**
     * @return list<string>
     */
    public static function assignable(): array
    {
        return [
            self::TENANT_USER,
            self::TENANT_LIMITED,
            self::TENANT_READONLY,
            self::TENANT_ADMIN,
        ];
    }

    private readonly Records $roles;
    private readonly Records $permissions;

    /** Set once a check finds the built-in roles complete, so later calls in this process skip the 150 lookups. */
    private bool $seeded = false;

    /** True when the running check had to write. A write can still be rolled back, so the check runs again next time. */
    private bool $wrote = false;

    public function __construct(
        RecordsFactory $factory,
        private readonly Connection $connection,
    ) {
        $this->roles = $factory->global('users_roles');
        $this->permissions = $factory->global('users_role_permissions');
    }

    public function ensureSeeded(): void
    {
        if ($this->seeded) {
            return;
        }
        $this->wrote = false;
        $this->seed(self::PLATFORM_ADMIN, 'Platform Administrator', [], 'platform');
        $this->seed(self::TENANT_ADMIN, 'Administrator', [
            'users.read',
            'users.write',
            'users.role.assign',
            'extensions.read',
            'extensions.write',
            'extensions.self.write',
            'extensions.portal_open',
            'portal.read',
            'cdr.read',
            'cdr.export',
            'cdr.reports.read',
            'core.dashboard.read',
            'systemwatch.read',
            'audit.read',
            'settings.read',
            'auth.password.change',
            'devices.read',
            'devices.write',
            'devices.secret.rotate',
            'groups.read',
            'groups.write',
            'directory.read',
            'directory.write',
            'directory.admin',
            'asterisk.config.apply',
            'trunks.read',
            'trunks.write',
            'inbound.read',
            'inbound.write',
            'outbound.read',
            'outbound.write',
            'callingpolicy.read',
            'callingpolicy.write',
            'callingpolicy.reports.read',
            'callingpolicy.reports.export',
            'businesshours.read',
            'businesshours.write',
            'ivr.read',
            'ivr.write',
            'ivr.reports',
            'ivr.admin',
            'sounds.read',
            'sounds.write',
            'sounds.admin',
            'prompts.read',
            'prompts.write',
            'prompts.admin',
            'announcements.read',
            'announcements.write',
            'moh.read',
            'moh.write',
            'recordings.read',
            'recordings.write',
            'recordings.admin',
            'ringgroups.read',
            'ringgroups.write',
            'queues.read',
            'queues.write',
            'queuecommand.operate',
            'queuecommand.wallboard',
            'queuecommand.agent',
            'queuecommand.coach',
            'queuereports.read',
            'queuereports.schedule',
            'parking.read',
            'parking.write',
            'conferences.read',
            'conferences.write',
            'captainremind.read',
            'captainremind.write',
            'captainremind.worklist',
            'captainremind.admin',
            'paging.read',
            'paging.write',
            'voicemail.messages.read',
            'voicemail.messages.write',
            'voicemail.mailboxes.read',
            'voicemail.mailboxes.write',
            'voicemail.templates.read',
            'voicemail.templates.write',
            'voicemail.admin',
            'webrtc.read',
            'webrtc.write',
            'webrtc.admin',
            'endpointwatch.read',
            'endpointwatch.write',
            'endpointwatch.admin',
            'api.tokens.read',
            'api.tokens.write',
            'featurecodes.read',
            'featurecodes.write',
            'captainimport.read',
            'captainimport.write',
            'captainimport.history',
        ]);
        $this->seed(self::TENANT_LIMITED, 'Limited', [
            'captainremind.read',
            'captainremind.worklist',
            'users.read',
            'users.write',
            'users.role.assign',
            'extensions.read',
            'extensions.write',
            'extensions.self.write',
            'portal.read',
            'cdr.read',
            'cdr.reports.read',
            'core.dashboard.read',
            'systemwatch.read',
            'endpointwatch.read',
            'auth.password.change',
            'devices.read',
            'devices.write',
            'groups.read',
            'groups.write',
            'directory.read',
            'directory.write',
            'voicemail.messages.read',
            'voicemail.messages.write',
            'webrtc.read',
            'recordings.read',
        ]);
        $this->seed(self::TENANT_READONLY, 'Read only', [
            'captainremind.read',
            'users.read',
            'extensions.read',
            'portal.read',
            'cdr.read',
            'cdr.reports.read',
            'core.dashboard.read',
            'systemwatch.read',
            'audit.read',
            'settings.read',
            'auth.password.change',
            'devices.read',
            'groups.read',
            'directory.read',
            'trunks.read',
            'inbound.read',
            'outbound.read',
            'callingpolicy.read',
            'callingpolicy.reports.read',
            'businesshours.read',
            'ivr.read',
            'ivr.reports',
            'sounds.read',
            'prompts.read',
            'announcements.read',
            'moh.read',
            'recordings.read',
            'ringgroups.read',
            'queues.read',
            'queuecommand.wallboard',
            'queuereports.read',
            'parking.read',
            'conferences.read',
            'paging.read',
            'voicemail.messages.read',
            'voicemail.mailboxes.read',
            'webrtc.read',
            'endpointwatch.read',
            'featurecodes.read',
        ]);
        $this->seed(self::TENANT_USER, 'Portal only', [
            'users.read',
            'extensions.read',
            'extensions.self.write',
            'portal.read',
            'cdr.read',
            'cdr.reports.read',
            'core.dashboard.read',
            'systemwatch.read',
            'endpointwatch.read',
            'auth.password.change',
            'devices.read',
            'groups.read',
            'directory.read',
            'voicemail.messages.read',
            'voicemail.messages.write',
            'webrtc.read',
            'recordings.read',
            'conferences.read',
        ]);
        $this->purgeRetiredCatalogRoles();
        $this->revokePlatformOnlyFromTenantRoles();
        $this->seeded = !$this->wrote;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function all(): array
    {
        $this->ensureSeeded();
        $rows = $this->roles->all();
        $out = [];
        foreach ($rows as $row) {
            $perms = [];
            foreach ($this->permissions->where(['role_id' => (string) $row['id']]) as $grant) {
                $perms[] = (string) $grant['permission'];
            }
            sort($perms);
            $out[] = [
                'id' => $row['id'],
                'key' => $row['key'],
                'name' => $row['name'],
                'scope' => (string) ($row['scope'] ?? 'tenant'),
                'permissions' => $perms,
            ];
        }

        return $out;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByKey(string $key): ?array
    {
        $this->ensureSeeded();
        $rows = $this->roles->where(['key' => $key]);

        return $rows[0] ?? null;
    }

    /**
     * Permission ceiling for tenant-custom roles (immutable built-in admin grants).
     *
     * @return list<string>
     */
    public function tenantAdminPermissions(): array
    {
        $this->ensureSeeded();
        $role = $this->findByKey(self::TENANT_ADMIN);
        if ($role === null) {
            return [];
        }
        $perms = [];
        foreach ($this->permissions->where(['role_id' => (string) $role['id']]) as $grant) {
            $perms[] = (string) $grant['permission'];
        }
        sort($perms);

        return $perms;
    }

    /**
     * @return array<string, mixed>|null
     */
    /**
     * Give a newly installed module's permissions to the built-in roles: everything to Administrator,
     * read permissions to Limited and Read only. Platform-only permissions are removed again by
     * ensureSeeded().
     *
     * @param list<string> $permissions
     */
    public function grantModulePermissions(array $permissions): void
    {
        $permissions = array_values(array_diff($permissions, self::PLATFORM_ONLY));
        $reads = array_values(array_filter($permissions, static fn (string $p): bool => str_ends_with($p, '.read')));
        foreach ([self::TENANT_ADMIN => $permissions, self::TENANT_LIMITED => $reads, self::TENANT_READONLY => $reads] as $key => $perms) {
            $role = $this->roles->where(['key' => $key])[0] ?? null;
            if ($role === null) {
                continue;
            }
            foreach ($perms as $permission) {
                if ($this->permissions->where(['role_id' => (string) $role['id'], 'permission' => $permission]) === []) {
                    $this->permissions->insert(['role_id' => (string) $role['id'], 'permission' => $permission]);
                }
            }
        }
        $this->ensureSeeded();
    }

    public function findById(string $id): ?array
    {
        $this->ensureSeeded();
        if (!Ulid::isValid($id)) {
            return null;
        }

        return $this->roles->find($id);
    }

    /**
     * @param list<string> $permissions
     */
    private function seed(string $key, string $name, array $permissions, string $scope = 'tenant'): void
    {
        $existing = $this->roles->where(['key' => $key]);
        if ($existing === []) {
            $row = [
                'id' => Ulid::generate(),
                'key' => $key,
                'name' => $name,
            ];
            if ($this->rolesHasScope()) {
                $row['scope'] = $scope;
            }
            $id = $this->roles->insert($row);
            $this->wrote = true;
        } else {
            $id = (string) $existing[0]['id'];
            if ((string) ($existing[0]['name'] ?? '') !== $name) {
                $this->roles->update($id, ['name' => $name]);
                $this->wrote = true;
            }
        }
        foreach ($permissions as $permission) {
            $have = $this->permissions->where(['role_id' => $id, 'permission' => $permission]);
            if ($have === []) {
                $this->permissions->insert([
                    'role_id' => $id,
                    'permission' => $permission,
                ]);
                $this->wrote = true;
            }
        }
    }

    /**
     * Supervisor/agent were access catalog keys; queue desk is separate. Drop leftover rows.
     */
    private function purgeRetiredCatalogRoles(): void
    {
        foreach (['tenant_supervisor', 'tenant_agent'] as $key) {
            $existing = $this->roles->where(['key' => $key]);
            if ($existing === []) {
                continue;
            }
            $roleId = (string) $existing[0]['id'];
            $this->wrote = true;
            $this->connection->execute('DELETE FROM users_user_roles WHERE role_id = ?', [$roleId]);
            foreach ($this->permissions->where(['role_id' => $roleId]) as $row) {
                $this->permissions->delete((string) $row['id']);
            }
            $this->roles->delete($roleId);
        }
    }

    /**
     * Captain Auth policy and custom Access roles are platform-only.
     * Strip leftover grants from built-in tenant roles.
     */
    private function revokePlatformOnlyFromTenantRoles(): void
    {
        foreach (self::assignable() as $key) {
            $existing = $this->roles->where(['key' => $key]);
            if ($existing === []) {
                continue;
            }
            $roleId = (string) $existing[0]['id'];
            foreach (self::PLATFORM_ONLY as $permission) {
                foreach ($this->permissions->where(['role_id' => $roleId, 'permission' => $permission]) as $row) {
                    $this->permissions->delete((string) $row['id']);
                    $this->wrote = true;
                }
            }
        }
    }

    private function rolesHasScope(): bool
    {
        return true;
    }
}
