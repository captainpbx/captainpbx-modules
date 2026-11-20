<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Users\Rbac;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Security\PermissionCatalog;
use CaptainPbx\CaptainCore\Security\PermissionResolver;
use CaptainPbx\CaptainCore\Tenancy\TenantMembershipChecker;

final class TenantPermissionResolver implements PermissionResolver
{
    public function __construct(
        private readonly PermissionCatalog $catalog,
        private readonly TenantMembershipChecker $memberships,
        private readonly RecordsFactory $factory,
        private readonly RoleCatalog $roles,
    ) {
    }

    public function resolve(string $accountId, bool $isPlatformAdmin, ?string $tenantId): array
    {
        if ($isPlatformAdmin) {
            return $this->catalog->all();
        }
        // Pick up newly shipped module permissions on next resolve/login.
        $this->roles->ensureSeeded();
        $found = ['auth.password.change' => true];
        if ($tenantId === null || !$this->memberships->belongs($accountId, $tenantId)) {
            return array_keys($found);
        }
        $ctx = TenantContext::forTenant($tenantId);
        $rolePerms = $this->factory->global('users_role_permissions');
        foreach ($this->factory->tenant('users_user_roles', $ctx)->where(['user_id' => $accountId]) as $row) {
            foreach ($rolePerms->where(['role_id' => (string) $row['role_id']]) as $grant) {
                $found[(string) $grant['permission']] = true;
            }
        }
        $customPerms = $this->factory->tenant('users_tenant_role_permissions', $ctx);
        foreach ($this->factory->tenant('users_user_tenant_roles', $ctx)->where(['user_id' => $accountId]) as $row) {
            foreach ($customPerms->where(['role_id' => (string) $row['role_id']]) as $grant) {
                $found[(string) $grant['permission']] = true;
            }
        }
        $list = array_keys($found);
        $list = array_values(array_filter(
            $list,
            static fn (string $perm): bool => $perm !== 'auth.mfa.read'
                && $perm !== 'auth.mfa.write'
                && $perm !== 'users.roles.write',
        ));
        sort($list);

        return $list;
    }
}
