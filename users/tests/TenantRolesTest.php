<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Users\Tests;

use CaptainPbx\Tests\Support\ApiTestCase;
use CaptainPbx\CaptainCore\Database\Connection;
use CaptainPbx\CaptainCore\Security\PermissionResolver;

final class TenantRolesTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->createPlatformAdmin();
    }

    public function testCustomRoleCeilingAssignResolveAndAudit(): void
    {
        $csrf = $this->asAdminInNewTenant('custroles', 'Custom Roles Co');

        $created = $this->api('POST', '/api/v1/users/tenant-roles', [
            'key' => 'sales_lead',
            'name' => 'Sales Lead',
            'description' => 'Limited CDR + extensions',
            'permissions' => ['cdr.read', 'extensions.read', 'users.read'],
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $roleId = (string) $created['role']['id'];
        self::assertSame('custom', $created['role']['source']);
        self::assertContains('cdr.read', $created['role']['permissions']);
        $csrf = (string) $created['csrf'];

        $bad = $this->api('POST', '/api/v1/users/tenant-roles', [
            'key' => 'evil',
            'name' => 'Evil',
            'permissions' => ['tenants.write'],
        ], [], $csrf);
        self::assertResponseStatusCodeSame(422);

        $user = $this->api('POST', '/api/v1/users', [
            'username' => 'lead1',
            'password' => 'lead1-password-xx',
            'role' => 'tenant_user',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $userId = (string) $user['user']['id'];
        $csrf = (string) $user['csrf'];

        $assigned = $this->api('POST', '/api/v1/users/' . $userId . '/roles', [
            'role' => 'sales_lead',
        ], [], $csrf);
        self::assertResponseIsSuccessful();
        self::assertContains('sales_lead', $assigned['user']['roles']);
        self::assertNotContains('tenant_user', $assigned['user']['roles']);
        $csrf = (string) $assigned['csrf'];

        $ctx = $this->api('GET', '/api/v1/tenants/context');
        $tid = (string) ($ctx['tenant']['id'] ?? '');
        self::assertNotSame('', $tid);

        /** @var PermissionResolver $resolver */
        $resolver = static::getContainer()->get(PermissionResolver::class);
        $perms = $resolver->resolve($userId, false, $tid);
        self::assertContains('cdr.read', $perms);
        self::assertContains('extensions.read', $perms);
        self::assertNotContains('users.write', $perms);

        /** @var Connection $db */
        $db = static::getContainer()->get(Connection::class);
        $auditCreate = $db->select(
            'SELECT action, subject_tenant_id FROM audit_events WHERE action = ? ORDER BY created_at DESC LIMIT 5',
            ['users.tenant_role.create'],
        );
        self::assertNotEmpty($auditCreate);
        self::assertSame($tid, (string) $auditCreate[0]['subject_tenant_id']);

        $auditAssign = $db->select(
            'SELECT action, subject_tenant_id, before_json, after_json FROM audit_events WHERE action = ? ORDER BY created_at DESC LIMIT 5',
            ['users.role.assign'],
        );
        self::assertNotEmpty($auditAssign);
        self::assertSame($tid, (string) $auditAssign[0]['subject_tenant_id']);

        $this->api('DELETE', '/api/v1/users/tenant-roles/' . $roleId, [], [], $csrf);
        self::assertResponseIsSuccessful();
        $again = $this->api('GET', '/api/v1/users/' . $userId);
        self::assertResponseIsSuccessful();
        self::assertSame([], $again['user']['roles']);
    }

    public function testSystemViewListAndCreateTenantAdminWithTenantId(): void
    {
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $tenant = $this->api('POST', '/api/v1/tenants', [
            'name' => 'Sys Staff',
            'slug' => 'sys-staff',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $tenantId = (string) $tenant['tenant']['id'];
        $csrf = (string) $tenant['csrf'];

        // Stay on SYSTEM (no select).
        $created = $this->api('POST', '/api/v1/users', [
            'username' => 'tadmin1',
            'password' => 'tadmin1-password',
            'role' => 'tenant_admin',
            'tenant_id' => $tenantId,
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        self::assertContains('tenant_admin', $created['user']['roles']);
        $csrf = (string) $created['csrf'];

        $list = $this->api('GET', '/api/v1/users?tenant_id=' . rawurlencode($tenantId));
        self::assertResponseIsSuccessful();
        self::assertCount(1, $list['users']);
        self::assertSame('tadmin1', $list['users'][0]['username']);

        /** @var Connection $db */
        $db = static::getContainer()->get(Connection::class);
        $audit = $db->select(
            'SELECT action, subject_tenant_id FROM audit_events WHERE action = ? ORDER BY created_at DESC LIMIT 5',
            ['users.staff.create'],
        );
        self::assertNotEmpty($audit);
        self::assertSame($tenantId, (string) $audit[0]['subject_tenant_id']);
    }

    public function testTenantRolesHiddenFromPlatformCatalogInTenantView(): void
    {
        $csrf = $this->asAdminInNewTenant('hidplat', 'Hide Plat');
        $roles = $this->api('GET', '/api/v1/users/roles');
        self::assertResponseIsSuccessful();
        $keys = array_column($roles['roles'], 'key');
        self::assertNotContains('platform_admin', $keys);
        self::assertContains('tenant_admin', $keys);
        self::assertNotContains('users.roles.write', $this->api('GET', '/api/v1/users/roles/grantable')['permissions'] ?? []);
    }

    public function testTenantAdminCannotCreateCustomRoles(): void
    {
        $csrf = $this->asAdminInNewTenant('noroles', 'No Custom');
        $this->api('POST', '/api/v1/users', [
            'username' => 'office-admin',
            'password' => 'office-admin-password',
            'display_name' => 'Office Admin',
            'role' => 'tenant_admin',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $this->api('POST', '/api/v1/auth/logout', [], [], $csrf);

        $login = $this->login('office-admin', 'office-admin-password');
        self::assertResponseIsSuccessful();
        self::assertNotContains('users.roles.write', $login['user']['permissions'] ?? []);
        $csrf = (string) $login['csrf'];
        $nav = $this->api('GET', '/api/v1/captaincore/nav');
        self::assertNotContains('users-roles', array_column($nav['items'] ?? [], 'id'));
        $this->api('POST', '/api/v1/users/tenant-roles', [
            'key' => 'sales_lead',
            'name' => 'Sales Lead',
            'permissions' => ['users.read'],
        ], [], $csrf);
        self::assertResponseStatusCodeSame(403);
    }

    public function testSystemViewCreatesCustomRoleWithTenantId(): void
    {
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $tenant = $this->api('POST', '/api/v1/tenants', [
            'name' => 'Sys Roles',
            'slug' => 'sys-roles',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $tenantId = (string) $tenant['tenant']['id'];
        $csrf = (string) $tenant['csrf'];

        $created = $this->api('POST', '/api/v1/users/tenant-roles', [
            'key' => 'desk_lead',
            'name' => 'Desk Lead',
            'permissions' => ['users.read', 'extensions.read'],
            'tenant_id' => $tenantId,
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        self::assertSame('custom', $created['role']['source']);
        $csrf = (string) $created['csrf'];

        $roles = $this->api('GET', '/api/v1/users/roles?tenant_id=' . rawurlencode($tenantId));
        self::assertResponseIsSuccessful();
        self::assertContains('desk_lead', array_column($roles['roles'], 'key'));
    }

    private function asAdminInNewTenant(string $slug, string $name): string
    {
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) ($login['csrf'] ?? '');
        $tenant = $this->api('POST', '/api/v1/tenants', ['name' => $name, 'slug' => $slug], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) ($tenant['csrf'] ?? $csrf);
        $sel = $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tenant['tenant']['id']], [], $csrf);
        self::assertResponseIsSuccessful();

        return (string) ($sel['csrf'] ?? $csrf);
    }
}
