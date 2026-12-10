<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Tenants\Tests;

use CaptainPbx\CaptainCore\Database\Connection;
use CaptainPbx\CaptainCore\Jobs\JobRepository;
use CaptainPbx\CaptainCore\Jobs\JobTypeCatalog;
use CaptainPbx\Modules\CaptainRemind\Service\CaptainRemindSettingsService;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Media\TenantMediaPaths;
use CaptainPbx\CaptainCore\Tenancy\TenantDataPurge;
use CaptainPbx\CaptainCore\Database\Schema\Blueprint;
use CaptainPbx\CaptainCore\Database\Schema\Schema;
use CaptainPbx\CaptainCore\Database\TableKind;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\Ulid;
use CaptainPbx\CaptainCore\Security\PasswordHasher;
use CaptainPbx\Modules\Auth\Account\AccountRepository;
use CaptainPbx\Tests\Support\ApiTestCase;

final class TenantHttpTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->createPlatformAdmin();
    }

    public function testDeleteOrganizationReleasesThePersonEmail(): void
    {
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $created = $this->api('POST', '/api/v1/tenants', [
            'name' => 'Temp Org',
            'slug' => 'temp-org',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $id = (string) $created['tenant']['id'];
        $csrf = (string) $created['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $id], [], $csrf);
        self::assertResponseIsSuccessful();
        $this->api('POST', '/api/v1/users', [
            'username' => 'pat',
            'email' => 'pat@example.com',
            'password' => 'pat-password-1',
            'role' => 'tenant_user',
        ], [], $this->csrfToken());
        self::assertResponseStatusCodeSame(201);

        $this->api('DELETE', '/api/v1/tenants/' . $id, [], [], $this->csrfToken());
        self::assertResponseIsSuccessful();
        $this->api('GET', '/api/v1/tenants/' . $id);
        self::assertResponseStatusCodeSame(404);

        $again = $this->api('POST', '/api/v1/tenants', [
            'name' => 'Temp Org 2',
            'slug' => 'temp-org-2',
        ], [], $this->csrfToken());
        self::assertResponseStatusCodeSame(201);
        $id2 = (string) $again['tenant']['id'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $id2], [], $this->csrfToken());
        self::assertResponseIsSuccessful();
        $this->api('POST', '/api/v1/users', [
            'username' => 'pat',
            'email' => 'pat@example.com',
            'password' => 'pat-password-1',
            'role' => 'tenant_user',
        ], [], $this->csrfToken());
        self::assertResponseStatusCodeSame(201);
    }

    public function testDeleteOrganizationRemovesEveryTenantTable(): void
    {
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $created = $this->api('POST', '/api/v1/tenants', [
            'name' => 'Purge Org',
            'slug' => 'purge-org',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $id = (string) $created['tenant']['id'];
        $csrf = (string) $created['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $id], [], $csrf);
        $this->api('POST', '/api/v1/users', [
            'username' => 'leftover',
            'email' => 'leftover@example.com',
            'password' => 'leftover-password-1',
            'role' => 'tenant_user',
        ], [], $this->csrfToken());
        self::assertResponseStatusCodeSame(201);
        $ctx = TenantContext::forTenant($id);
        static::getContainer()->get(RecordsFactory::class)->tenant('groups_groups', $ctx)->insert([
            'name' => 'Left behind',
            'description' => '',
            'status' => 'active',
        ]);
        $root = static::getContainer()->get(TenantMediaPaths::class)->tenantRoot($id);
        if (!is_dir($root) && !mkdir($root, 0750, true) && !is_dir($root)) {
            self::fail('media dir');
        }
        file_put_contents($root . '/leftover.txt', 'x');
        $jobs = static::getContainer()->get(JobRepository::class);
        $scanType = static::getContainer()->get(JobTypeCatalog::class)->get('captainimport.scan');
        self::assertNotNull($scanType);
        $schedule = $jobs->ensureSchedule($scanType, $id . ':' . Ulid::generate());
        $jobs->createRun($schedule);
        $scheduleId = (string) $schedule['id'];

        $this->api('DELETE', '/api/v1/tenants/' . $id, [], [], $this->csrfToken());
        self::assertResponseIsSuccessful();
        self::assertDirectoryDoesNotExist($root);

        $purge = static::getContainer()->get(TenantDataPurge::class);
        $connection = static::getContainer()->get(Connection::class);
        $schema = static::getContainer()->get(Schema::class);
        $tables = $purge->tenantTables();
        self::assertNotSame([], $tables);
        self::assertContains('groups_groups', $tables);
        self::assertContains('auth_tenant_logins', $tables);
        foreach ($tables as $table) {
            if (!$schema->hasTable($table)) {
                continue;
            }
            $row = $connection->selectOne(
                'SELECT COUNT(*) AS n FROM ' . $connection->quoteIdentifier($table) . ' WHERE tenant_id = ?',
                [$id],
            );
            self::assertSame(0, (int) ($row['n'] ?? 0), $table);
        }
        self::assertNull($jobs->schedules()->find($scheduleId));
        $runs = $connection->selectOne('SELECT COUNT(*) AS n FROM captaincore_job_runs WHERE schedule_id = ?', [$scheduleId]);
        self::assertSame(0, (int) ($runs['n'] ?? 0));
    }

    public function testDeleteOrganizationDoesNotFollowAMediaSymlink(): void
    {
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $created = $this->api('POST', '/api/v1/tenants', [
            'name' => 'Link Org',
            'slug' => 'link-org',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $id = (string) $created['tenant']['id'];
        $root = static::getContainer()->get(TenantMediaPaths::class)->tenantRoot($id);
        $outside = sys_get_temp_dir() . '/captain-purge-outside-' . bin2hex(random_bytes(4));
        $kept = $outside . '/keep.txt';
        try {
            if (!is_dir($root) && !mkdir($root, 0750, true) && !is_dir($root)) {
                self::fail('media dir');
            }
            if (!mkdir($outside, 0750, true) && !is_dir($outside)) {
                self::fail('outside dir');
            }
            file_put_contents($kept, 'kept');
            self::assertTrue(symlink($outside, $root . '/linked'));

            $this->api('DELETE', '/api/v1/tenants/' . $id, [], [], $this->csrfToken());
            self::assertResponseIsSuccessful();
            self::assertFileExists($kept);
            self::assertSame('kept', (string) file_get_contents($kept));
            self::assertDirectoryDoesNotExist($root);
        } finally {
            if (is_file($kept)) {
                unlink($kept);
            }
            if (is_dir($outside)) {
                rmdir($outside);
            }
        }
    }

    public function testSettingsAreNotCreatedForAMissingOrganization(): void
    {
        $id = Ulid::generate();
        $row = static::getContainer()->get(CaptainRemindSettingsService::class)->get(TenantContext::forTenant($id));
        self::assertSame('', $row['id']);
        $connection = static::getContainer()->get(Connection::class);
        $count = $connection->selectOne(
            'SELECT COUNT(*) AS n FROM captainremind_settings WHERE tenant_id = ?',
            [$id],
        );
        self::assertSame(0, (int) ($count['n'] ?? 0));
    }

    public function testAnonymousCannotListTenants(): void
    {
        $this->client->request('GET', '/api/v1/tenants');
        self::assertResponseStatusCodeSame(401);
    }

    public function testCsrfIsRequiredToCreateTenant(): void
    {
        $this->login('admin', 'correct-horse-battery');
        $this->client->jsonRequest('POST', '/api/v1/tenants', [
            'name' => 'Demo A',
            'slug' => 'demo-a',
        ]);
        self::assertResponseStatusCodeSame(403);
        $data = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame('csrf', $data['error']);
    }

    public function testPlatformAdminCrudEnableDisableAndSelect(): void
    {
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];

        $created = $this->api('POST', '/api/v1/tenants', [
            'name' => 'Demo A',
            'slug' => 'demo-a',
            'timezone' => 'UTC',
            'language' => 'en',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $idA = (string) $created['tenant']['id'];
        self::assertTrue(Ulid::isValid($idA));
        self::assertSame('demo-a.sip.example.com', $created['tenant']['sip_domain']);
        self::assertSame('01', $created['tenant']['short_code']);
        self::assertSame(20, $created['tenant']['max_users']);
        self::assertSame(20, $created['tenant']['max_extensions']);
        self::assertSame(20, $created['tenant']['max_devices']);
        self::assertSame(5, $created['tenant']['max_supervisors']);
        self::assertSame(4, $created['tenant']['max_concurrent_calls']);
        self::assertFalse($created['tenant']['accept_unidentified_sip']);
        $csrf = (string) $created['csrf'];

        $createdB = $this->api('POST', '/api/v1/tenants', [
            'name' => 'Demo B',
            'slug' => 'demo-b',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $idB = (string) $createdB['tenant']['id'];
        $csrf = (string) $createdB['csrf'];
        self::assertNotSame($idA, $idB);
        self::assertSame('demo-b.sip.example.com', $createdB['tenant']['sip_domain']);
        self::assertSame('02', $createdB['tenant']['short_code']);

        $list = $this->api('GET', '/api/v1/tenants');
        self::assertResponseIsSuccessful();
        self::assertCount(2, $list['tenants']);

        $patched = $this->api('PATCH', '/api/v1/tenants/' . $idA, ['name' => 'Demo Alpha'], [], $csrf);
        self::assertResponseIsSuccessful();
        self::assertSame('Demo Alpha', $patched['tenant']['name']);
        $csrf = (string) $patched['csrf'];

        $disabled = $this->api('POST', '/api/v1/tenants/' . $idA . '/disable', [], [], $csrf);
        self::assertSame('disabled', $disabled['tenant']['status']);
        $csrf = (string) $disabled['csrf'];

        $enabled = $this->api('POST', '/api/v1/tenants/' . $idA . '/enable', [], [], $csrf);
        self::assertSame('active', $enabled['tenant']['status']);
        $csrf = (string) $enabled['csrf'];

        $selected = $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $idB], [], $csrf);
        self::assertResponseIsSuccessful();
        self::assertSame('tenant', $selected['scope']);
        self::assertSame($idB, $selected['tenant']['id']);

        $ctx = $this->api('GET', '/api/v1/tenants/context');
        self::assertSame($idB, $ctx['tenant']['id']);

        $header = $this->api('GET', '/api/v1/tenants/context', [], ['HTTP_X_CAPTAIN_TENANT' => $idA]);
        self::assertSame($idA, $header['tenant']['id']);
    }

    public function testDuplicateSlugIsRejected(): void
    {
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $this->api('POST', '/api/v1/tenants', ['name' => 'One', 'slug' => 'same-slug'], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $this->api('POST', '/api/v1/tenants', ['name' => 'Two', 'slug' => 'same-slug'], [], $csrf);
        self::assertResponseStatusCodeSame(422);
    }

    public function testReservedSlugIsRejected(): void
    {
        $login = $this->login('admin', 'correct-horse-battery');
        $this->api('POST', '/api/v1/tenants', ['name' => 'System', 'slug' => 'system'], [], (string) $login['csrf']);
        self::assertResponseStatusCodeSame(422);
    }

    public function testNonAdminCannotWriteTenants(): void
    {
        // An account that is neither a platform admin nor in any organization cannot sign in.
        $hasher = static::getContainer()->get(PasswordHasher::class);
        static::getContainer()->get(AccountRepository::class)->insert([
            'id' => Ulid::generate(),
            'username' => 'stray',
            'email' => 'stray@example.com',
            'password_hash' => $hasher->hash('correct-horse-battery'),
            'status' => 'active',
            'is_platform_admin' => 0,
            'failed_login_count' => 0,
            'locked_until' => null,
            'last_login_at' => null,
            'password_changed_at' => null,
        ]);
        $this->api('POST', '/api/v1/auth/login', ['login' => 'stray', 'password' => 'correct-horse-battery'], [], $this->csrfToken());
        self::assertResponseStatusCodeSame(401);

        // An organization user signs in but cannot list or create organizations.
        $admin = $this->login('admin', 'correct-horse-battery');
        $acme = $this->api('POST', '/api/v1/tenants', ['name' => 'Acme', 'slug' => 'acme'], [], (string) $admin['csrf']);
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $acme['tenant']['id']], [], (string) $acme['csrf']);
        $this->api('POST', '/api/v1/users', [
            'username' => 'alice',
            'password' => 'alice-password',
            'role' => 'tenant_user',
        ], [], $this->csrfToken());
        self::assertResponseStatusCodeSame(201);
        $this->api('POST', '/api/v1/auth/logout', [], [], $this->csrfToken());

        $login = $this->login('alice@acme', 'alice-password');
        self::assertResponseIsSuccessful();
        $this->api('GET', '/api/v1/tenants');
        self::assertResponseStatusCodeSame(403);
        $this->api('POST', '/api/v1/tenants', ['name' => 'Nope', 'slug' => 'nope'], [], (string) $login['csrf']);
        self::assertResponseStatusCodeSame(403);
    }

    public function testNavIncludesTenantsForPlatformAdmin(): void
    {
        $this->login('admin', 'correct-horse-battery');
        $nav = $this->api('GET', '/api/v1/captaincore/nav');
        self::assertResponseIsSuccessful();
        $ids = array_column($nav['items'], 'id');
        self::assertContains('tenants', $ids);
        self::assertContains('audit', $ids);
        self::assertSame('system', $nav['view']);
    }

    public function testTenantViewHidesPlatformNav(): void
    {
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $t = $this->api('POST', '/api/v1/tenants', ['name' => 'Nav Scope', 'slug' => 'nav-scope'], [], $csrf);
        $csrf = (string) $t['csrf'];
        $sel = $this->api('POST', '/api/v1/tenants/select', [
            'tenant_id' => $t['tenant']['id'],
        ], [], $csrf);
        self::assertResponseIsSuccessful();
        self::assertSame('tenant', $sel['scope']);
        self::assertSame('tenant', $sel['nav']['view']);
        $ids = array_column($sel['nav']['items'], 'id');
        self::assertNotContains('tenants', $ids);
        self::assertNotContains('captainsystem', $ids);
        self::assertNotContains('captainshield', $ids);
        self::assertNotContains('audit', $ids);
        self::assertNotContains('settings', $ids);
        self::assertNotContains('asterisk-users', $ids);
        self::assertNotContains('asterisk-connectivity', $ids);
        self::assertNotContains('captain-auth', $ids);
        self::assertContains('extensions', $ids);
        self::assertContains('users', $ids);
        self::assertNotContains('users-roles', $ids);
        self::assertContains('systemwatch', $ids);

        $sys = $this->api('POST', '/api/v1/tenants/select', [
            'tenant_id' => null,
        ], [], (string) $sel['csrf']);
        self::assertSame('system', $sys['nav']['view']);
        $sysIds = array_column($sys['nav']['items'], 'id');
        self::assertContains('tenants', $sysIds);
        self::assertContains('users-roles', $sysIds);
        self::assertContains('captain-auth', $sysIds);
        self::assertContains('asterisk-users', $sysIds);
        self::assertContains('audit', $sysIds);
        self::assertNotContains('extensions', $sysIds);
    }

    public function testViewSwitchKeepsSessionCookie(): void
    {
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $created = $this->api('POST', '/api/v1/tenants', ['name' => 'View Keep', 'slug' => 'view-keep'], [], $csrf);
        $csrf = (string) $created['csrf'];
        $before = $this->client->getCookieJar()->get('CAPTAINSESSID')?->getValue();
        self::assertNotEmpty($before);

        $this->api('POST', '/api/v1/tenants/select', [
            'tenant_id' => $created['tenant']['id'],
        ], [], $csrf);
        self::assertResponseIsSuccessful();
        self::assertSame($before, $this->client->getCookieJar()->get('CAPTAINSESSID')?->getValue());

        $me = $this->api('GET', '/api/v1/auth/me');
        self::assertResponseIsSuccessful();
        self::assertSame('admin', $me['user']['username'] ?? null);
    }

    public function testTwoTenantsMayShareVisibleExtensionNumberAtDataLayer(): void
    {
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $a = $this->api('POST', '/api/v1/tenants', ['name' => 'Iso A', 'slug' => 'iso-a'], [], $csrf);
        $csrf = (string) $a['csrf'];
        $b = $this->api('POST', '/api/v1/tenants', ['name' => 'Iso B', 'slug' => 'iso-b'], [], $csrf);
        $idA = (string) $a['tenant']['id'];
        $idB = (string) $b['tenant']['id'];

        $schema = static::getContainer()->get(Schema::class);
        $schema->create('probe_extensions', TableKind::TENANT, function (Blueprint $table): void {
            $table->string('extension_number', 16);
            $table->unique(['tenant_id', 'extension_number']);
        });
        $factory = static::getContainer()->get(RecordsFactory::class);
        $ctxA = TenantContext::forTenant($idA);
        $ctxB = TenantContext::forTenant($idB);
        $factory->tenant('probe_extensions', $ctxA)->insert(['extension_number' => '1001']);
        $factory->tenant('probe_extensions', $ctxB)->insert(['extension_number' => '1001']);

        $inA = $factory->tenant('probe_extensions', $ctxA)->where(['extension_number' => '1001']);
        $inB = $factory->tenant('probe_extensions', $ctxB)->where(['extension_number' => '1001']);
        self::assertCount(1, $inA);
        self::assertCount(1, $inB);
        self::assertSame($idA, $inA[0]['tenant_id']);
        self::assertSame($idB, $inB[0]['tenant_id']);
        self::assertNotSame($inA[0]['id'], $inB[0]['id']);
    }

    public function testUnknownTenantHeaderIsNotFound(): void
    {
        $this->login('admin', 'correct-horse-battery');
        $this->api('GET', '/api/v1/tenants/context', [], [
            'HTTP_X_CAPTAIN_TENANT' => '01ARZ3NDEKTSV4RRFFQ69G5FAV',
        ]);
        self::assertResponseStatusCodeSame(404);
    }

    public function testSipDomainAndShortCodeMustBeUnique(): void
    {
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $first = $this->api('POST', '/api/v1/tenants', [
            'name' => 'Custom',
            'slug' => 'custom-a',
            'sip_domain' => 'pbx.acme.test',
            'short_code' => '77',
            'max_users' => 3,
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        self::assertSame('pbx.acme.test', $first['tenant']['sip_domain']);
        self::assertSame('77', $first['tenant']['short_code']);
        self::assertSame(3, $first['tenant']['max_users']);
        $csrf = (string) $first['csrf'];

        $this->api('POST', '/api/v1/tenants', [
            'name' => 'Clash domain',
            'slug' => 'custom-b',
            'sip_domain' => 'pbx.acme.test',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(422);

        $this->api('POST', '/api/v1/tenants', [
            'name' => 'Clash code',
            'slug' => 'custom-c',
            'short_code' => '77',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(422);
    }

    public function testCannotLowerMaxUsersBelowSeatCount(): void
    {
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $t = $this->api('POST', '/api/v1/tenants', [
            'name' => 'Seats',
            'slug' => 'seats',
            'max_users' => 2,
        ], [], $csrf);
        $csrf = (string) $t['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $t['tenant']['id']], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $this->api('POST', '/api/v1/users', [
            'username' => 'seat1',
            'password' => 'seat1-password',
        ], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $this->api('POST', '/api/v1/users', [
            'username' => 'seat2',
            'password' => 'seat2-password',
        ], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $this->api('PATCH', '/api/v1/tenants/' . $t['tenant']['id'], ['max_users' => 1], [], $csrf);
        self::assertResponseStatusCodeSame(422);
    }
}
