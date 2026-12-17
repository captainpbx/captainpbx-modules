<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Users\Tests;

use CaptainPbx\Tests\Support\ApiTestCase;

final class UserHttpTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->createPlatformAdmin();
    }

    public function testUsersRequireTenantContext(): void
    {
        $this->login('admin', 'correct-horse-battery');
        $this->api('GET', '/api/v1/users');
        self::assertResponseStatusCodeSame(409);
    }

    public function testPlatformAdminPagesMembersAcrossOrganizations(): void
    {
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $alpha = $this->api('POST', '/api/v1/tenants', ['name' => 'Alpha Org', 'slug' => 'alpha-org-page'], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $alpha['csrf'];
        $beta = $this->api('POST', '/api/v1/tenants', ['name' => 'Beta Org', 'slug' => 'beta-org-page'], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $beta['csrf'];
        $alphaId = (string) $alpha['tenant']['id'];
        $betaId = (string) $beta['tenant']['id'];

        $this->api('POST', '/api/v1/users', [
            'username' => 'alice-alpha',
            'password' => 'alice-password',
            'display_name' => 'Alice Alpha',
            'role' => 'tenant_user',
            'tenant_id' => $alphaId,
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];

        $this->api('POST', '/api/v1/users', [
            'username' => 'bob-beta',
            'password' => 'bob-password',
            'display_name' => 'Bob Beta',
            'role' => 'tenant_admin',
            'tenant_id' => $betaId,
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);

        $this->api('GET', '/api/v1/users');
        self::assertResponseStatusCodeSame(409);

        $all = $this->api('GET', '/api/v1/users?all=1&compact=1');
        self::assertResponseIsSuccessful();
        self::assertSame(2, $all['total']);
        self::assertCount(2, $all['users']);
        $ids = array_column($all['users'], 'tenant_id');
        self::assertContains($alphaId, $ids);
        self::assertContains($betaId, $ids);
        foreach ($all['users'] as $row) {
            self::assertNotSame('', (string) ($row['tenant_name'] ?? ''));
        }

        $page = $this->api('GET', '/api/v1/users?all=1&compact=1&per_page=1&page=2');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $page['users']);
        self::assertSame(2, $page['total']);
        self::assertSame(2, $page['page']);
        self::assertSame(2, $page['page_count']);

        $admins = $this->api('GET', '/api/v1/users?all=1&compact=1&role=tenant_admin');
        self::assertResponseIsSuccessful();
        self::assertSame(1, $admins['total']);
        self::assertSame('bob-beta', $admins['users'][0]['username']);
        self::assertSame($betaId, $admins['users'][0]['tenant_id']);

        $search = $this->api('GET', '/api/v1/users?all=1&compact=1&q=Alpha');
        self::assertResponseIsSuccessful();
        self::assertSame(1, $search['total']);
        self::assertSame('alice-alpha', $search['users'][0]['username']);

        $scoped = $this->api('GET', '/api/v1/users?all=1&compact=1&tenant_id=' . rawurlencode($alphaId));
        self::assertResponseIsSuccessful();
        self::assertSame(1, $scoped['total']);
        self::assertSame('alice-alpha', $scoped['users'][0]['username']);
    }

    public function testAllOrganizationsListShowsExtensionNumbers(): void
    {
        $csrf = $this->asAdminInNewTenant('num-one', 'Num One');
        $user = $this->api('POST', '/api/v1/users', [
            'username' => 'num-alice',
            'password' => 'alice-password',
            'role' => 'tenant_user',
        ], [], $csrf);
        $ext = $this->api('POST', '/api/v1/extensions', [
            'number' => '1001',
            'display_name' => 'Alice',
        ], [], (string) $user['csrf']);
        $linked = $this->api('POST', '/api/v1/users/' . $user['user']['id'] . '/extensions', [
            'extension_id' => $ext['extension']['id'],
            'relation' => 'owner',
        ], [], (string) $ext['csrf']);
        self::assertResponseIsSuccessful();

        // Back to the platform view, where no organization is selected.
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => null], [], (string) $linked['csrf']);
        self::assertResponseIsSuccessful();

        $all = $this->api('GET', '/api/v1/users?all=1&q=num-alice');
        self::assertResponseIsSuccessful();
        self::assertSame(1, $all['total']);
        self::assertSame('1001', $all['users'][0]['extensions'][0]['number']);
    }

    public function testAllOrganizationsListDeniedForOfficeAdmin(): void
    {
        $csrf = $this->asAdminInNewTenant('office-all', 'Office All');
        $this->api('POST', '/api/v1/users', [
            'username' => 'office-all-admin',
            'password' => 'office-password',
            'role' => 'tenant_admin',
        ], [], $csrf);
        $csrf = (string) json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $this->api('POST', '/api/v1/auth/logout', [], [], $csrf);

        $this->login('office-all-admin', 'office-password');
        self::assertResponseIsSuccessful();
        $this->api('GET', '/api/v1/users?all=1');
        self::assertResponseStatusCodeSame(403);
    }

    public function testMemberListFiltersRoleInSql(): void
    {
        $csrf = $this->asAdminInNewTenant('role-page', 'Role Page');
        $this->api('POST', '/api/v1/users', [
            'username' => 'role-user',
            'password' => 'role-user-password',
            'display_name' => 'Role User',
            'role' => 'tenant_user',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $this->api('POST', '/api/v1/users', [
            'username' => 'role-admin',
            'password' => 'role-admin-password',
            'display_name' => 'Role Admin',
            'role' => 'tenant_admin',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);

        $admins = $this->api('GET', '/api/v1/users?role=tenant_admin&compact=1');
        self::assertResponseIsSuccessful();
        $names = array_column($admins['users'], 'username');
        self::assertContains('role-admin', $names);
        self::assertNotContains('role-user', $names);
    }

    public function testPlatformAdminCreatesTenantUserAndTenantAdmin(): void
    {
        $csrf = $this->asAdminInNewTenant('acme', 'Acme');

        $alice = $this->api('POST', '/api/v1/users', [
            'username' => 'alice',
            'email' => 'alice@acme.test',
            'password' => 'alice-password',
            'display_name' => 'Alice',
            'role' => 'tenant_user',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        self::assertSame('alice', $alice['user']['username']);
        self::assertContains('tenant_user', $alice['user']['roles']);
        self::assertFalse($alice['user']['is_platform_admin']);
        self::assertNotSame($alice['user']['id'], $alice['user']['identity_id']);
        $csrf = (string) $alice['csrf'];

        $bob = $this->api('POST', '/api/v1/users', [
            'username' => 'bob',
            'email' => 'bob@acme.test',
            'password' => 'bob-password',
            'display_name' => 'Bob',
            'role' => 'tenant_admin',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        self::assertContains('tenant_admin', $bob['user']['roles']);

        $list = $this->api('GET', '/api/v1/users');
        self::assertCount(2, $list['users']);
        self::assertSame(2, $list['total']);
        $page = $this->api('GET', '/api/v1/users?per_page=1&page=2');
        self::assertCount(1, $page['users']);
        self::assertSame(2, $page['page']);
        self::assertSame(2, $page['page_count']);
        $found = $this->api('GET', '/api/v1/users?q=alice');
        self::assertCount(1, $found['users']);
        self::assertSame('alice', $found['users'][0]['username']);
    }

    public function testPeopleListIncludesMfaStatusWhenPolicyEnabled(): void
    {
        $csrf = $this->asAdminInNewTenant('mfa-people', 'Mfa People');
        $alice = $this->api('POST', '/api/v1/users', [
            'username' => 'alice',
            'password' => 'alice-password',
            'display_name' => 'Alice',
            'role' => 'tenant_user',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $alice['csrf'];

        $off = $this->api('GET', '/api/v1/users');
        self::assertResponseIsSuccessful();
        self::assertSame('off', $off['mfa']['mode'] ?? null);
        self::assertArrayHasKey('mfa_enabled', $off['users'][0]);

        $this->api('PUT', '/api/v1/auth/mfa/tenant', [
            'mode' => 'required',
            'surfaces' => 'portal',
        ], [], $csrf);
        self::assertResponseIsSuccessful();
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];

        $list = $this->api('GET', '/api/v1/users');
        self::assertResponseIsSuccessful();
        self::assertSame('required', $list['mfa']['mode'] ?? null);
        self::assertGreaterThanOrEqual(1, $list['mfa']['missing'] ?? 0);
        self::assertFalse($list['users'][0]['mfa_enabled'] ?? true);

        // Required sends anyone not enrolled to the portal first (admin console included), so the
        // office admin below reads the roster under Optional.
        $this->api('PUT', '/api/v1/auth/mfa/tenant', [
            'mode' => 'optional',
            'surfaces' => 'portal',
        ], [], $csrf);
        self::assertResponseIsSuccessful();
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];

        $this->api('POST', '/api/v1/users', [
            'username' => 'office-admin',
            'password' => 'office-admin-password',
            'display_name' => 'Office Admin',
            'role' => 'tenant_admin',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $this->api('POST', '/api/v1/auth/logout', [], [], $csrf);

        $office = $this->login('office-admin', 'office-admin-password');
        self::assertResponseIsSuccessful();
        $asOffice = $this->api('GET', '/api/v1/users');
        self::assertResponseIsSuccessful();
        self::assertSame('optional', $asOffice['mfa']['mode'] ?? null);
        self::assertContains(false, array_column($asOffice['users'], 'mfa_enabled'));
    }

    public function testPeopleListIncludesTeamsAndFiltersByTeam(): void
    {
        $csrf = $this->asAdminInNewTenant('roster', 'Roster');
        $alice = $this->api('POST', '/api/v1/users', [
            'username' => 'alice',
            'password' => 'alice-password',
            'display_name' => 'Alice',
            'role' => 'tenant_user',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $alice['csrf'];
        $bob = $this->api('POST', '/api/v1/users', [
            'username' => 'bob',
            'password' => 'bob-password',
            'display_name' => 'Bob',
            'role' => 'tenant_user',
        ], [], $csrf);
        $csrf = (string) $bob['csrf'];
        $groups = $this->api('GET', '/api/v1/groups');
        self::assertResponseIsSuccessful();
        $sales = null;
        foreach ($groups['groups'] as $row) {
            if (($row['seed_key'] ?? '') === 'sales' || $row['name'] === 'Sales') {
                $sales = $row;
                break;
            }
        }
        self::assertIsArray($sales);
        $added = $this->api('POST', '/api/v1/groups/' . $sales['id'] . '/members', [
            'user_ids' => [$alice['user']['id']],
        ], [], $csrf);
        self::assertResponseStatusCodeSame(200);
        $csrf = (string) $added['csrf'];

        $listed = $this->api('GET', '/api/v1/users');
        $byName = [];
        foreach ($listed['users'] as $row) {
            $byName[$row['username']] = $row;
        }
        self::assertSame(['Sales'], array_column($byName['alice']['teams'], 'name'));
        self::assertSame([], $byName['bob']['teams']);

        $filtered = $this->api('GET', '/api/v1/users?team_id=' . $sales['id']);
        self::assertSame(1, $filtered['total']);
        self::assertSame('alice', $filtered['users'][0]['username']);

        $removed = $this->api('POST', '/api/v1/groups/' . $sales['id'] . '/members/remove', [
            'user_ids' => [$alice['user']['id']],
        ], [], $csrf);
        self::assertResponseStatusCodeSame(200);
        $after = $this->api('GET', '/api/v1/users?team_id=' . $sales['id']);
        self::assertSame(0, $after['total']);
        $all = $this->api('GET', '/api/v1/users');
        $aliceRow = null;
        foreach ($all['users'] as $row) {
            if ($row['username'] === 'alice') {
                $aliceRow = $row;
                break;
            }
        }
        self::assertIsArray($aliceRow);
        self::assertSame([], $aliceRow['teams']);
    }

    public function testTenantUserCannotCreateTenantsOrSeeOtherTenantUsers(): void
    {
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $a = $this->api('POST', '/api/v1/tenants', ['name' => 'A', 'slug' => 'ten-a'], [], $csrf);
        $csrf = (string) $a['csrf'];
        $b = $this->api('POST', '/api/v1/tenants', ['name' => 'B', 'slug' => 'ten-b'], [], $csrf);
        $csrf = (string) $b['csrf'];
        $idA = (string) $a['tenant']['id'];
        $idB = (string) $b['tenant']['id'];

        $sel = $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $idA], [], $csrf);
        $csrf = (string) $sel['csrf'];
        $created = $this->api('POST', '/api/v1/users', [
            'username' => 'alice',
            'password' => 'alice-password',
            'role' => 'tenant_user',
        ], [], $csrf);
        $csrf = (string) $created['csrf'];

        $selB = $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $idB], [], $csrf);
        $csrf = (string) $selB['csrf'];
        $this->api('POST', '/api/v1/users', [
            'username' => 'carol',
            'password' => 'carol-password',
            'role' => 'tenant_user',
        ], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $this->api('POST', '/api/v1/auth/logout', [], [], $csrf);

        $aliceLogin = $this->login('alice', 'alice-password');
        self::assertResponseIsSuccessful();
        self::assertFalse($aliceLogin['user']['is_platform_admin']);
        self::assertContains('extensions.read', $aliceLogin['user']['permissions']);
        self::assertNotContains('tenants.write', $aliceLogin['user']['permissions']);

        $this->api('POST', '/api/v1/tenants', ['name' => 'Evil', 'slug' => 'evil'], [], (string) $aliceLogin['csrf']);
        self::assertResponseStatusCodeSame(403);

        $this->api('GET', '/api/v1/users', [], ['HTTP_X_CAPTAIN_TENANT' => $idB]);
        self::assertResponseStatusCodeSame(403);

        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => null], [], (string) $aliceLogin['csrf']);
        self::assertResponseStatusCodeSame(403);

        $ctx = $this->api('GET', '/api/v1/tenants/context');
        $ids = array_column($ctx['selectable'], 'id');
        self::assertContains($idA, $ids);
        self::assertNotContains($idB, $ids);
        self::assertSame($idA, $ctx['tenant']['id']);
    }

    public function testTenantAdminCanCreateUsersOnlyInOwnTenant(): void
    {
        $csrf = $this->asAdminInNewTenant('shop', 'Shop');
        $this->api('POST', '/api/v1/users', [
            'username' => 'shopadmin',
            'password' => 'shop-password',
            'role' => 'tenant_admin',
        ], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $this->api('POST', '/api/v1/auth/logout', [], [], $csrf);

        $adminLogin = $this->login('shopadmin', 'shop-password');
        $csrf = (string) $adminLogin['csrf'];
        self::assertContains('users.write', $adminLogin['user']['permissions']);
        $dave = $this->api('POST', '/api/v1/users', [
            'username' => 'dave',
            'password' => 'dave-password',
            'role' => 'tenant_user',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        self::assertSame('dave', $dave['user']['username']);
    }

    public function testAccessRolesAreAssignable(): void
    {
        $csrf = $this->asAdminInNewTenant('roles', 'Roles');
        $roles = $this->api('GET', '/api/v1/users/roles');
        $keys = array_column($roles['roles'], 'key');
        self::assertContains('tenant_admin', $keys);
        self::assertContains('tenant_limited', $keys);
        self::assertContains('tenant_readonly', $keys);
        self::assertContains('tenant_user', $keys);
        self::assertNotContains('tenant_supervisor', $keys);
        self::assertNotContains('tenant_agent', $keys);
        self::assertNotContains('platform_admin', $keys);

        $limited = $this->api('POST', '/api/v1/users', [
            'username' => 'limited1',
            'password' => 'limited-password',
            'role' => 'tenant_limited',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        self::assertContains('tenant_limited', $limited['user']['roles']);
        $csrf = (string) $limited['csrf'];

        $readonly = $this->api('POST', '/api/v1/users', [
            'username' => 'reader1',
            'password' => 'reader-password',
            'role' => 'tenant_readonly',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        self::assertContains('tenant_readonly', $readonly['user']['roles']);
    }

    public function testTenantUserCannotManagePlatformAdmins(): void
    {
        $csrf = $this->asAdminInNewTenant('plat-ops', 'Plat Ops');
        $alice = $this->api('POST', '/api/v1/users', [
            'username' => 'alice',
            'password' => 'alice-password',
            'role' => 'tenant_admin',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $this->api('POST', '/api/v1/auth/logout', [], [], (string) $alice['csrf']);

        $login = $this->login('alice', 'alice-password');
        self::assertResponseIsSuccessful();
        $this->api('GET', '/api/v1/auth/platform-admins');
        self::assertResponseStatusCodeSame(403);

        $this->api('POST', '/api/v1/auth/platform-admins', [
            'username' => 'eve',
            'password' => 'eve-horse-battery',
        ], [], (string) $login['csrf']);
        self::assertResponseStatusCodeSame(403);
        $this->api('PATCH', '/api/v1/auth/platform-admins/not-an-id', [
            'password' => 'eve-horse-battery',
        ], [], (string) $login['csrf']);
        self::assertResponseStatusCodeSame(403);
        $this->api('DELETE', '/api/v1/auth/platform-admins/not-an-id', [], [], (string) $login['csrf']);
        self::assertResponseStatusCodeSame(403);
    }

    public function testAssignExtensionAndAddUserToSecondTenant(): void
    {
        $csrf = $this->asAdminInNewTenant('map', 'Map');
        $alice = $this->api('POST', '/api/v1/users', [
            'username' => 'alice',
            'password' => 'alice-password',
            'role' => 'tenant_user',
        ], [], $csrf);
        $csrf = (string) $alice['csrf'];
        $ext = $this->api('POST', '/api/v1/extensions', [
            'number' => '1001',
            'display_name' => 'Alice',
        ], [], $csrf);
        $csrf = (string) $ext['csrf'];
        $linked = $this->api('POST', '/api/v1/users/' . $alice['user']['id'] . '/extensions', [
            'extension_id' => $ext['extension']['id'],
            'relation' => 'owner',
        ], [], $csrf);
        self::assertSame('owner', $linked['user']['extensions'][0]['relation']);
        $csrf = (string) $linked['csrf'];

        $other = $this->api('POST', '/api/v1/tenants', ['name' => 'Other', 'slug' => 'other-map'], [], $csrf);
        $csrf = (string) $other['csrf'];
        $found = $this->api('GET', '/api/v1/users/lookup?username=alice');
        self::assertSame($alice['user']['id'], $found['user']['id']);
        $this->api('POST', '/api/v1/users/' . $alice['user']['id'] . '/tenants', [
            'tenant_id' => $other['tenant']['id'],
            'role' => 'tenant_user',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(409);

        $this->api('POST', '/api/v1/auth/logout', [], [], $csrf);
        $aliceLogin = $this->login('alice', 'alice-password');
        $ctx = $this->api('GET', '/api/v1/tenants/context');
        $ids = array_column($ctx['selectable'], 'id');
        self::assertNotContains($other['tenant']['id'], $ids);
        self::assertFalse($aliceLogin['user']['is_platform_admin']);
    }

    public function testUserSeatCapReturnsConflict(): void
    {
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $tenant = $this->api('POST', '/api/v1/tenants', [
            'name' => 'Tiny',
            'slug' => 'tiny',
            'max_users' => 1,
        ], [], $csrf);
        $csrf = (string) $tenant['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tenant['tenant']['id']], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $this->api('POST', '/api/v1/users', [
            'username' => 'only',
            'password' => 'only-password',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $this->api('POST', '/api/v1/users', [
            'username' => 'overflow',
            'password' => 'overflow-password',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(409);
    }

    public function testAssignToSecondTenantKeepsRolePerTenantWithoutCrossLeak(): void
    {
        $csrf = $this->asAdminInNewTenant('home', 'Home');
        $alice = $this->api('POST', '/api/v1/users', [
            'username' => 'alice-mem',
            'password' => 'alice-password',
            'role' => 'tenant_admin',
        ], [], $csrf);
        $csrf = (string) $alice['csrf'];
        $other = $this->api('POST', '/api/v1/tenants', ['name' => 'Other Mem', 'slug' => 'other-mem'], [], $csrf);
        $csrf = (string) $other['csrf'];
        $assigned = $this->api('POST', '/api/v1/users/' . $alice['user']['id'] . '/tenants', [
            'tenant_id' => $other['tenant']['id'],
            'role' => 'tenant_limited',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(409);
        unset($assigned);
        $again = $this->api('GET', '/api/v1/users/' . $alice['user']['id']);
        self::assertResponseIsSuccessful();
        self::assertSame([], $again['user']['memberships'] ?? []);
        self::assertContains('tenant_admin', $again['user']['roles']);
        self::assertNotContains('tenant_limited', $again['user']['roles']);
    }

    public function testPlatformAdminCreatesUserIntoTenantWithoutSelecting(): void
    {
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $tenant = $this->api('POST', '/api/v1/tenants', ['name' => 'Assign Ctx', 'slug' => 'assign-ctx'], [], $csrf);
        $csrf = (string) $tenant['csrf'];
        $created = $this->api('POST', '/api/v1/users', [
            'username' => 'pat',
            'password' => 'pat-password',
            'role' => 'tenant_admin',
            'tenant_id' => $tenant['tenant']['id'],
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        self::assertContains('tenant_admin', $created['user']['roles']);
        $csrf = (string) $created['csrf'];

        $this->api('GET', '/api/v1/users');
        self::assertResponseStatusCodeSame(409);

        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tenant['tenant']['id']], [], $csrf);
        $list = $this->api('GET', '/api/v1/users');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $list['users']);
        self::assertSame('pat', $list['users'][0]['username']);
    }

    public function testTenantAdminCannotCreateUserInAnotherTenant(): void
    {
        $csrf = $this->asAdminInNewTenant('shop-x', 'Shop X');
        $this->api('POST', '/api/v1/users', [
            'username' => 'shopxadmin',
            'password' => 'shop-password',
            'role' => 'tenant_admin',
        ], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $other = $this->api('POST', '/api/v1/tenants', ['name' => 'Other Shop', 'slug' => 'other-shop'], [], $csrf);
        $csrf = (string) $other['csrf'];
        $this->api('POST', '/api/v1/auth/logout', [], [], $csrf);

        $adminLogin = $this->login('shopxadmin', 'shop-password');
        $this->api('POST', '/api/v1/users', [
            'username' => 'intruder',
            'password' => 'intruder-password',
            'role' => 'tenant_user',
            'tenant_id' => $other['tenant']['id'],
        ], [], (string) $adminLogin['csrf']);
        self::assertResponseStatusCodeSame(403);
    }

    public function testDeleteUserRemovesLinkedExtension(): void
    {
        $csrf = $this->asAdminInNewTenant('del-user', 'Del User');
        $ext = $this->api('POST', '/api/v1/extensions', ['number' => '6001', 'display_name' => 'Del Me'], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $extId = (string) $ext['extension']['id'];
        $userId = (string) $ext['extension']['user']['id'];
        $csrf = (string) $ext['csrf'];

        $this->api('DELETE', '/api/v1/users/' . $userId, [], [], $csrf);
        self::assertResponseIsSuccessful();

        $users = $this->api('GET', '/api/v1/users');
        self::assertCount(0, $users['users']);
        $this->api('GET', '/api/v1/extensions/' . $extId);
        self::assertResponseStatusCodeSame(404);
    }

    public function testBulkDeleteUsersRemovesSelected(): void
    {
        $csrf = $this->asAdminInNewTenant('bulk-del', 'Bulk Del');
        $a = $this->api('POST', '/api/v1/extensions', ['number' => '6101', 'display_name' => 'A'], [], $csrf);
        $csrf = (string) $a['csrf'];
        $b = $this->api('POST', '/api/v1/extensions', ['number' => '6102', 'display_name' => 'B'], [], $csrf);
        $csrf = (string) $b['csrf'];
        $c = $this->api('POST', '/api/v1/extensions', ['number' => '6103', 'display_name' => 'C'], [], $csrf);
        $ids = [
            (string) $a['extension']['user']['id'],
            (string) $c['extension']['user']['id'],
        ];
        $csrf = (string) $c['csrf'];
        $deleted = $this->api('POST', '/api/v1/users/bulk-delete', ['ids' => $ids], [], $csrf);
        self::assertResponseIsSuccessful();
        self::assertSame(2, $deleted['deleted']);
        $users = $this->api('GET', '/api/v1/users');
        self::assertCount(1, $users['users']);
        self::assertSame('6102', $users['users'][0]['username']);
        $exts = $this->api('GET', '/api/v1/extensions');
        self::assertCount(1, $exts['extensions']);
        self::assertSame('6102', $exts['extensions'][0]['number']);
    }

    public function testUpdateUserProfileDoesNotChangeExtension(): void
    {
        $csrf = $this->asAdminInNewTenant('edit-user', 'Edit User');
        $ext = $this->api('POST', '/api/v1/extensions', [
            'number' => '6201',
            'display_name' => 'Pat Desk',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $extId = (string) $ext['extension']['id'];
        $userId = (string) $ext['extension']['user']['id'];
        $csrf = (string) $ext['csrf'];

        $updated = $this->api('PATCH', '/api/v1/users/' . $userId, [
            'display_name' => 'Patricia Lee',
            'username' => 'pat.lee',
            'email' => 'pat@edit.test',
            'password' => 'web-pass-xx1',
            'status' => 'active',
            'role' => 'tenant_limited',
        ], [], $csrf);
        self::assertResponseIsSuccessful();
        self::assertSame('Patricia Lee', $updated['user']['display_name']);
        self::assertSame('pat.lee', $updated['user']['username']);
        self::assertSame('pat@edit.test', $updated['user']['email']);
        self::assertContains('tenant_limited', $updated['user']['roles']);
        self::assertSame('active', $updated['user']['status']);
        $csrf = (string) $updated['csrf'];

        $again = $this->api('GET', '/api/v1/extensions/' . $extId);
        self::assertSame('Pat Desk', $again['extension']['display_name']);
        self::assertSame('6201', $again['extension']['number']);

        $this->api('POST', '/api/v1/auth/logout', [], [], $csrf);
        $login = $this->login('pat.lee', 'web-pass-xx1');
        self::assertResponseIsSuccessful();
        self::assertSame('pat.lee', $login['user']['username'] ?? null);
    }

    public function testProfileDetailsSaveSearchAndClear(): void
    {
        $csrf = $this->asAdminInNewTenant('details-org', 'Details Org');
        $created = $this->api('POST', '/api/v1/users', [
            'username' => 'robin.ng',
            'password' => 'web-pass-xx1',
            'first_name' => 'Robin',
            'last_name' => 'Ng',
            'title' => 'Dispatcher',
            'department' => 'Operations',
            'mobile_phone' => '+44 7700 900123',
            'locale' => 'en_GB',
            'timezone' => 'Europe/London',
            'notes' => 'Night shift.',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $user = $created['user'];
        self::assertSame('Robin Ng', $user['display_name']);
        self::assertSame('Robin', $user['first_name']);
        self::assertSame('Dispatcher', $user['title']);
        self::assertSame('en-GB', $user['locale']);
        self::assertSame('Europe/London', $user['timezone']);
        self::assertNull($user['work_phone']);
        $csrf = (string) $created['csrf'];

        $found = $this->api('GET', '/api/v1/users?q=dispatch');
        self::assertContains('robin.ng', array_column($found['users'] ?? $found['items'] ?? [], 'username'));

        $this->api('PATCH', '/api/v1/users/' . $user['id'], ['timezone' => 'Nowhere/City'], [], $csrf);
        self::assertResponseStatusCodeSame(422);
        $this->api('PATCH', '/api/v1/users/' . $user['id'], ['mobile_phone' => 'call me'], [], $csrf);
        self::assertResponseStatusCodeSame(422);

        $cleared = $this->api('PATCH', '/api/v1/users/' . $user['id'], ['title' => '', 'department' => 'Support'], [], $csrf);
        self::assertResponseIsSuccessful();
        self::assertNull($cleared['user']['title']);
        self::assertSame('Support', $cleared['user']['department']);
        self::assertSame('Robin', $cleared['user']['first_name']);
    }

        public function testUpdateUserRejectsDuplicateUsername(): void
    {
        $csrf = $this->asAdminInNewTenant('dup-user', 'Dup User');
        $alice = $this->api('POST', '/api/v1/users', [
            'username' => 'alice-dup',
            'password' => 'alice-password',
            'role' => 'tenant_user',
        ], [], $csrf);
        $csrf = (string) $alice['csrf'];
        $bob = $this->api('POST', '/api/v1/users', [
            'username' => 'bob-dup',
            'password' => 'bob-password',
            'role' => 'tenant_user',
        ], [], $csrf);
        $csrf = (string) $bob['csrf'];
        $this->api('PATCH', '/api/v1/users/' . $bob['user']['id'], [
            'username' => 'alice-dup',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(422);
        $denied = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame(['This value is already in use'], $denied['fields']['username'] ?? null);
        self::assertSame(['unique'], $denied['codes']['username'] ?? null);
    }

    public function testTwoTenantsMayShareUsernameAndLoginWithSlug(): void
    {
        $csrf = $this->asAdminInNewTenant('acme-login', 'Acme Login');
        $alice = $this->api('POST', '/api/v1/users', [
            'username' => 'alice',
            'password' => 'alice-password',
            'role' => 'tenant_user',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $alice['csrf'];
        $other = $this->api('POST', '/api/v1/tenants', ['name' => 'Globex Login', 'slug' => 'globex-login'], [], $csrf);
        $csrf = (string) $other['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $other['tenant']['id']], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $alice2 = $this->api('POST', '/api/v1/users', [
            'username' => 'alice',
            'password' => 'other-password',
            'role' => 'tenant_user',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $alice2['csrf'];

        $this->api('POST', '/api/v1/auth/logout', [], [], $csrf);
        $bare = $this->login('alice', 'alice-password');
        self::assertResponseStatusCodeSame(401);
        self::assertSame('Use username@tenant-slug to sign in', $bare['message'] ?? null);

        $one = $this->login('alice@acme-login', 'alice-password');
        self::assertResponseIsSuccessful();
        self::assertSame('alice', $one['user']['username'] ?? null);
        $this->api('POST', '/api/v1/auth/logout', [], [], (string) $one['csrf']);

        $two = $this->login('alice@globex-login', 'other-password');
        self::assertResponseIsSuccessful();
        self::assertSame('alice', $two['user']['username'] ?? null);
        $this->api('POST', '/api/v1/auth/logout', [], [], (string) $two['csrf']);

        $platform = $this->login('admin', 'correct-horse-battery');
        self::assertResponseIsSuccessful();
        self::assertTrue($platform['user']['is_platform_admin'] ?? false);
    }

    public function testTenantCannotReusePlatformUsername(): void
    {
        $csrf = $this->asAdminInNewTenant('plat-unique', 'Plat Unique');
        $this->api('POST', '/api/v1/users', [
            'username' => 'admin',
            'password' => 'tenant-password',
            'role' => 'tenant_user',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(422);
        $denied = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame(['This value is already in use'], $denied['fields']['username'] ?? null);
    }

    private function asAdminInNewTenant(string $slug, string $name): string
    {
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $tenant = $this->api('POST', '/api/v1/tenants', ['name' => $name, 'slug' => $slug], [], $csrf);
        $csrf = (string) $tenant['csrf'];
        $sel = $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tenant['tenant']['id']], [], $csrf);

        return (string) $sel['csrf'];
    }
}
