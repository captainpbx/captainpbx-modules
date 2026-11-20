<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Users\Rbac;

use CaptainPbx\CaptainCore\Database\Audit\AuditEvent;
use CaptainPbx\CaptainCore\Database\Audit\AuditHook;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\TableKind;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\Ulid;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Http\NotFoundException;
use CaptainPbx\CaptainCore\Security\AccessDeniedException;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use CaptainPbx\CaptainCore\Security\Identity;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;

/**
 * Per-tenant custom Access roles. Only the platform administrator may create or edit them.
 * Built-ins stay in RoleCatalog. Tenants assign catalog or custom roles on People.
 */
final class TenantRoleService
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly RoleCatalog $catalog,
        private readonly CurrentTenant $current,
        private readonly TenantLookup $tenants,
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
        private readonly AuditHook $audit,
    ) {
    }

    /**
     * @return list<string>
     */
    public function grantable(): array
    {
        $identity = $this->session->requireIdentity();
        if (!$identity->isPlatformAdmin) {
            throw new AccessDeniedException('users.roles.write');
        }

        return $this->catalog->tenantAdminPermissions();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function list(?TenantContext $ctx = null, mixed $tenantId = null): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'users.read');
        $ctx ??= $this->resolveTenant($tenantId, true);
        $out = [];
        foreach ($this->factory->tenant('users_tenant_roles', $ctx)->all() as $row) {
            $out[] = $this->publicRole($row, $ctx);
        }
        usort($out, static fn (array $a, array $b): int => strcmp((string) $a['name'], (string) $b['name']));

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    public function get(string $id, ?TenantContext $ctx = null): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'users.read');
        $ctx ??= $this->resolveTenant(null, true);
        $row = $this->factory->tenant('users_tenant_roles', $ctx)->find($id);
        if ($row === null) {
            throw new NotFoundException('Role not found');
        }

        return $this->publicRole($row, $ctx);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function create(array $payload, ?TenantContext $ctx = null): array
    {
        $this->requirePlatformRoleAdmin();
        $ctx ??= $this->resolveTenant($payload['tenant_id'] ?? null, true);
        $key = $this->normalizeKey((string) ($payload['key'] ?? ''));
        $name = trim((string) ($payload['name'] ?? ''));
        $description = trim((string) ($payload['description'] ?? ''));
        $permissions = $this->normalizePermissions($payload['permissions'] ?? []);
        if ($key === '') {
            throw new ValidationException(['key' => ['required']]);
        }
        if ($name === '') {
            throw new ValidationException(['name' => ['required']]);
        }
        if (in_array($key, RoleCatalog::assignable(), true) || $key === RoleCatalog::PLATFORM_ADMIN) {
            throw new ValidationException(['key' => ['reserved']]);
        }
        $roles = $this->factory->tenant('users_tenant_roles', $ctx);
        if ($roles->where(['key' => $key]) !== []) {
            throw new ValidationException(['key' => ['unique']]);
        }
        $actor = $this->session->requireIdentity()->id;
        $id = $roles->insert([
            'key' => $key,
            'name' => $name,
            'description' => $description === '' ? null : substr($description, 0, 255),
            'created_by' => Ulid::isValid($actor) ? $actor : null,
        ]);
        $this->replacePermissions($id, $permissions, $ctx);
        $role = $this->get($id, $ctx);
        $this->audit->record(new AuditEvent(
            'users.tenant_role.create',
            'users_tenant_roles',
            TableKind::TENANT,
            $id,
            $ctx->tenantId(),
            null,
            ['key' => $key, 'name' => $name, 'permissions' => $permissions],
        ));

        return $role;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function update(string $id, array $payload, ?TenantContext $ctx = null): array
    {
        $this->requirePlatformRoleAdmin();
        $ctx ??= $this->resolveTenant($payload['tenant_id'] ?? null, true);
        $roles = $this->factory->tenant('users_tenant_roles', $ctx);
        $before = $roles->find($id);
        if ($before === null) {
            throw new NotFoundException('Role not found');
        }
        $patch = [];
        if (array_key_exists('name', $payload)) {
            $name = trim((string) $payload['name']);
            if ($name === '') {
                throw new ValidationException(['name' => ['required']]);
            }
            $patch['name'] = $name;
        }
        if (array_key_exists('description', $payload)) {
            $description = trim((string) $payload['description']);
            $patch['description'] = $description === '' ? null : substr($description, 0, 255);
        }
        if ($patch !== []) {
            $roles->update($id, $patch);
        }
        $permissions = null;
        if (array_key_exists('permissions', $payload)) {
            $permissions = $this->normalizePermissions($payload['permissions']);
            $this->replacePermissions($id, $permissions, $ctx);
        }
        $role = $this->get($id, $ctx);
        $this->audit->record(new AuditEvent(
            'users.tenant_role.update',
            'users_tenant_roles',
            TableKind::TENANT,
            $id,
            $ctx->tenantId(),
            [
                'key' => $before['key'],
                'name' => $before['name'],
                'permissions' => $this->permissionKeys($id, $ctx),
            ],
            [
                'key' => $role['key'],
                'name' => $role['name'],
                'permissions' => $role['permissions'],
            ],
        ));

        return $role;
    }

    public function delete(string $id, ?TenantContext $ctx = null, mixed $tenantId = null): void
    {
        $this->requirePlatformRoleAdmin();
        $ctx ??= $this->resolveTenant($tenantId, true);
        $roles = $this->factory->tenant('users_tenant_roles', $ctx);
        $before = $roles->find($id);
        if ($before === null) {
            throw new NotFoundException('Role not found');
        }
        $perms = $this->permissionKeys($id, $ctx);
        $assignments = $this->factory->tenant('users_user_tenant_roles', $ctx);
        foreach ($assignments->where(['role_id' => $id]) as $row) {
            $assignments->delete((string) $row['id']);
        }
        $permRows = $this->factory->tenant('users_tenant_role_permissions', $ctx);
        foreach ($permRows->where(['role_id' => $id]) as $row) {
            $permRows->delete((string) $row['id']);
        }
        $roles->delete($id);
        $this->audit->record(new AuditEvent(
            'users.tenant_role.delete',
            'users_tenant_roles',
            TableKind::TENANT,
            $id,
            $ctx->tenantId(),
            ['key' => $before['key'], 'name' => $before['name'], 'permissions' => $perms],
            null,
        ));
    }

    public function findByKey(string $key, TenantContext $ctx): ?array
    {
        $key = $this->normalizeKey($key);
        if ($key === '') {
            return null;
        }
        $rows = $this->factory->tenant('users_tenant_roles', $ctx)->where(['key' => $key]);

        return $rows[0] ?? null;
    }

    /**
     * @return list<string>
     */
    public function permissionsForRole(string $roleId, TenantContext $ctx): array
    {
        return $this->permissionKeys($roleId, $ctx);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function publicRole(array $row, TenantContext $ctx): array
    {
        $id = (string) $row['id'];

        return [
            'id' => $id,
            'key' => (string) $row['key'],
            'name' => (string) $row['name'],
            'description' => $row['description'] !== null ? (string) $row['description'] : null,
            'source' => 'custom',
            'scope' => 'tenant',
            'permissions' => $this->permissionKeys($id, $ctx),
            'created_by' => $row['created_by'] !== null ? (string) $row['created_by'] : null,
        ];
    }

    /**
     * @return list<string>
     */
    private function permissionKeys(string $roleId, TenantContext $ctx): array
    {
        $perms = [];
        foreach ($this->factory->tenant('users_tenant_role_permissions', $ctx)->where(['role_id' => $roleId]) as $grant) {
            $perms[] = (string) $grant['permission'];
        }
        sort($perms);

        return $perms;
    }

    /**
     * @param list<string> $permissions
     */
    private function replacePermissions(string $roleId, array $permissions, TenantContext $ctx): void
    {
        $records = $this->factory->tenant('users_tenant_role_permissions', $ctx);
        foreach ($records->where(['role_id' => $roleId]) as $row) {
            $records->delete((string) $row['id']);
        }
        foreach ($permissions as $permission) {
            $records->insert([
                'role_id' => $roleId,
                'permission' => $permission,
            ]);
        }
    }

    /**
     * @param mixed $raw
     * @return list<string>
     */
    private function normalizePermissions(mixed $raw): array
    {
        if (!is_array($raw)) {
            throw new ValidationException(['permissions' => ['required']]);
        }
        $ceiling = array_fill_keys($this->catalog->tenantAdminPermissions(), true);
        $out = [];
        foreach ($raw as $item) {
            if (!is_string($item)) {
                continue;
            }
            $perm = trim($item);
            if ($perm === '') {
                continue;
            }
            if (!isset($ceiling[$perm])) {
                throw new ValidationException(['permissions' => ['ceiling']]);
            }
            $out[$perm] = true;
        }
        $list = array_keys($out);
        sort($list);

        return $list;
    }

    private function requirePlatformRoleAdmin(): Identity
    {
        $identity = $this->session->requireIdentity();
        $this->authorizer->authorize($identity, 'users.roles.write');
        if (!$identity->isPlatformAdmin) {
            throw new AccessDeniedException('users.roles.write');
        }

        return $identity;
    }

    private function resolveTenant(mixed $requested, bool $allowCurrent): TenantContext
    {
        $id = is_string($requested) ? trim($requested) : '';
        if ($id !== '') {
            if (!$this->tenants->exists($id)) {
                throw new ValidationException(['tenant_id' => ['unknown']]);
            }

            return TenantContext::forTenant($id);
        }
        if ($allowCurrent && $this->current->context()->isTenant()) {
            return $this->current->requireTenant();
        }

        throw new ValidationException(['tenant_id' => ['required']]);
    }

    private function normalizeKey(string $key): string
    {
        $key = strtolower(trim($key));
        $key = preg_replace('/[^a-z0-9_]+/', '_', $key) ?? '';
        $key = trim($key, '_');

        return substr($key, 0, 64);
    }
}
