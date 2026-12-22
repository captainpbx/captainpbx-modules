<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Extensions\Tests;

use CaptainPbx\CaptainCore\Tenancy\TenantSip;
use CaptainPbx\Tests\Support\ApiTestCase;

final class ExtensionHttpTest extends ApiTestCase
{
    public function testCreateProvisionsUserAndSipAndTwoTenantsMayShare1001(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $a = $this->api('POST', '/api/v1/tenants', ['name' => 'A', 'slug' => 'alpha'], [], $csrf);
        $csrf = (string) $a['csrf'];
        $b = $this->api('POST', '/api/v1/tenants', ['name' => 'B', 'slug' => 'beta'], [], $csrf);
        $csrf = (string) $b['csrf'];

        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $a['tenant']['id']], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $e1 = $this->api('POST', '/api/v1/extensions', ['number' => '1001', 'display_name' => 'Alice'], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $e1['extension']['sip_secret']);
        self::assertNotEmpty($e1['extension']['web_password']);
        self::assertSame(1, $e1['extension']['device_count']);
        self::assertSame('1001', $e1['extension']['user']['username']);
        self::assertSame('Alice', $e1['extension']['user']['display_name']);
        $csrf = (string) $e1['csrf'];
        $listed = $this->api('GET', '/api/v1/extensions/' . $e1['extension']['id']);
        self::assertNull($listed['extension']['sip_secret']);
        self::assertNull($listed['extension']['web_password']);

        $revealed = $this->api('GET', '/api/v1/extensions/' . $e1['extension']['id'] . '/sip-secret');
        self::assertResponseIsSuccessful();
        self::assertNotEmpty($revealed['extension']['sip_secret']);
        self::assertSame($e1['extension']['sip_secret'], $revealed['extension']['sip_secret']);

        $set = $this->api('PUT', '/api/v1/extensions/' . $e1['extension']['id'] . '/sip-secret', [
            'sip_secret' => 'CustomSip99',
        ], [], $csrf);
        self::assertResponseIsSuccessful();
        self::assertSame('CustomSip99', $set['sip_secret']);
        $csrf = (string) $set['csrf'];
        $revealedAgain = $this->api('GET', '/api/v1/extensions/' . $e1['extension']['id'] . '/sip-secret');
        self::assertSame('CustomSip99', $revealedAgain['extension']['sip_secret']);

        $pending = $this->api('GET', '/api/v1/extensions');
        self::assertTrue($pending['needs_apply'] ?? false);
        $applied = $this->api('POST', '/api/v1/asterisk/apply', [], [], $csrf);
        self::assertResponseIsSuccessful();
        $csrf = (string) $applied['csrf'];
        $clean = $this->api('GET', '/api/v1/extensions');
        self::assertFalse($clean['needs_apply'] ?? true);

        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $b['tenant']['id']], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $e2 = $this->api('POST', '/api/v1/extensions', ['number' => '1001', 'display_name' => 'Other Alice'], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        self::assertNotSame($e1['extension']['id'], $e2['extension']['id']);
        self::assertSame('1001', $e2['extension']['user']['username']);
    }

    public function testVirtualCreateSkipsSipDevice(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $t = $this->api('POST', '/api/v1/tenants', ['name' => 'Virt', 'slug' => 'virt'], [], $csrf);
        $csrf = (string) $t['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $t['tenant']['id']], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $ext = $this->api('POST', '/api/v1/extensions', [
            'number' => '1500',
            'display_name' => 'Shared VM',
            'virtual' => true,
            'vm_enabled' => true,
            'vm_pin' => '1500',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        self::assertTrue($ext['extension']['virtual']);
        self::assertSame(0, $ext['extension']['device_count']);
        self::assertNull($ext['extension']['sip_secret']);
        self::assertNotEmpty($ext['extension']['web_password']);
        self::assertTrue($ext['extension']['vm_enabled']);
        $csrf = (string) $ext['csrf'];
        $list = $this->api('GET', '/api/v1/extensions');
        $row = null;
        foreach ($list['extensions'] as $item) {
            if (($item['number'] ?? '') === '1500') {
                $row = $item;
                break;
            }
        }
        self::assertNotNull($row);
        self::assertTrue($row['virtual']);
        self::assertSame(0, $row['device_count']);
    }

    public function testDisplayNameSyncsBetweenExtensionAndUser(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $t = $this->api('POST', '/api/v1/tenants', ['name' => 'Sync', 'slug' => 'sync'], [], $csrf);
        $csrf = (string) $t['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $t['tenant']['id']], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $ext = $this->api('POST', '/api/v1/extensions', ['number' => '2001', 'display_name' => 'Pat'], [], $csrf);
        $csrf = (string) $ext['csrf'];
        $userId = (string) $ext['extension']['user']['id'];

        $upd = $this->api('PATCH', '/api/v1/extensions/' . $ext['extension']['id'], ['display_name' => 'Patricia'], [], $csrf);
        self::assertSame('Patricia', $upd['extension']['display_name']);
        self::assertSame('Patricia', $upd['extension']['user']['display_name']);
        $csrf = (string) $upd['csrf'];
        $user = $this->api('GET', '/api/v1/users/' . $userId);
        self::assertSame('Patricia', $user['user']['display_name']);

        $back = $this->api('PATCH', '/api/v1/users/' . $userId, ['display_name' => 'Pat Lee'], [], $csrf);
        self::assertSame('Pat Lee', $back['user']['display_name']);
        $again = $this->api('GET', '/api/v1/extensions/' . $ext['extension']['id']);
        self::assertSame('Patricia', $again['extension']['display_name']);
    }

    public function testCreateSetsUserPasswordAndSipSecretAndUpdateUserPassword(): void
    {
        $this->createPlatformAdmin();
        $admin = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $admin['csrf'];
        $t = $this->api('POST', '/api/v1/tenants', ['name' => 'Pwd', 'slug' => 'pwdco'], [], $csrf);
        $csrf = (string) $t['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $t['tenant']['id']], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];

        $ext = $this->api('POST', '/api/v1/extensions', [
            'number' => '2101',
            'display_name' => 'Kim',
            'password' => 'portal-pass-xx',
            'sip_secret' => 'SipSecret99',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        self::assertSame('portal-pass-xx', $ext['extension']['web_password']);
        self::assertSame('SipSecret99', $ext['extension']['sip_secret']);
        $csrf = (string) $ext['csrf'];
        $createdSecret = $this->api('GET', '/api/v1/extensions/' . $ext['extension']['id'] . '/web-password');
        self::assertSame('portal-pass-xx', $createdSecret['extension']['web_password'] ?? null);

        $this->api('POST', '/api/v1/auth/logout', [], [], $csrf);
        $desk = $this->login('2101', 'portal-pass-xx');
        self::assertResponseIsSuccessful();
        self::assertSame('2101', $desk['user']['username'] ?? null);

        $this->api('POST', '/api/v1/auth/logout', [], [], (string) $desk['csrf']);
        $admin = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $admin['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $t['tenant']['id']], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $upd = $this->api('PATCH', '/api/v1/extensions/' . $ext['extension']['id'], [
            'password' => 'portal-pass-yy',
        ], [], $csrf);
        self::assertResponseIsSuccessful();
        $csrf = (string) $upd['csrf'];

        $revealed = $this->api('GET', '/api/v1/extensions/' . $ext['extension']['id'] . '/web-password');
        self::assertResponseIsSuccessful();
        self::assertSame('portal-pass-yy', $revealed['extension']['web_password'] ?? null);
        $one = $this->api('GET', '/api/v1/extensions/' . $ext['extension']['id']);
        self::assertNull($one['extension']['web_password']);

        $this->api('POST', '/api/v1/auth/logout', [], [], $csrf);
        $again = $this->login('2101', 'portal-pass-yy');
        self::assertResponseIsSuccessful();
        $this->login('2101', 'portal-pass-xx');
        self::assertResponseStatusCodeSame(401);
        unset($again);
    }

    public function testExpressBulkCreatesARange(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $t = $this->api('POST', '/api/v1/tenants', ['name' => 'Bulk', 'slug' => 'bulk'], [], $csrf);
        $csrf = (string) $t['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $t['tenant']['id']], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $bulk = $this->api('POST', '/api/v1/extensions/bulk', [
            'start' => 1010,
            'end' => 1012,
            'name_prefix' => 'Desk',
            'vm_enabled' => true,
            'vm_pin' => '12{number}',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        self::assertSame(3, $bulk['count']);
        self::assertSame('1010', $bulk['extensions'][0]['number']);
        self::assertSame('Desk 1010', $bulk['extensions'][0]['display_name']);
        self::assertCount(3, array_unique(array_column($bulk['extensions'], 'sip_secret')));
        self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $bulk['extensions'][0]['sip_secret']);
        self::assertTrue($bulk['extensions'][0]['vm_enabled']);
        self::assertSame('121010', $bulk['extensions'][0]['vm_pin']);
        self::assertSame('121012', $bulk['extensions'][2]['vm_pin']);
        self::assertSame('off', $bulk['extensions'][0]['vm_email_mode']);
        $csrf = (string) $bulk['csrf'];
        $emailBulk = $this->api('POST', '/api/v1/extensions/bulk', [
            'start' => 1030,
            'end' => 1030,
            'name_prefix' => 'Mail',
            'vm_enabled' => true,
            'vm_pin' => '{number}',
            'vm_email_mode' => 'attach',
            'vm_attach_format' => 'mp3',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        self::assertSame('attach', $emailBulk['extensions'][0]['vm_email_mode']);
        self::assertSame('mp3', $emailBulk['extensions'][0]['vm_attach_format']);
        $csrf = (string) $emailBulk['csrf'];
        $rev = $this->api('POST', '/api/v1/extensions/bulk', [
            'start' => 1024,
            'end' => 1024,
            'name_prefix' => 'Rev',
            'vm_enabled' => true,
            'vm_pin' => '{reverse}',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        self::assertSame('4201', $rev['extensions'][0]['vm_pin']);
        $list = $this->api('GET', '/api/v1/extensions');
        self::assertCount(5, $list['extensions']);
        self::assertTrue($list['needs_apply'] ?? false);
        self::assertSame(5, $list['seats']['used'] ?? null);
        self::assertSame(TenantSip::DEFAULT_MAX_EXTENSIONS - 5, $list['seats']['remaining'] ?? null);
    }

    public function testExpressBulkSetsSipSecretAndUserPassword(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $t = $this->api('POST', '/api/v1/tenants', ['name' => 'SipBulk', 'slug' => 'sipbulk'], [], $csrf);
        $csrf = (string) $t['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $t['tenant']['id']], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $bulk = $this->api('POST', '/api/v1/extensions/bulk', [
            'start' => 2010,
            'end' => 2011,
            'name_prefix' => 'Desk',
            'sip_secret' => 'desk{number}sip',
            'sip_same_as_user_password' => true,
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        self::assertSame('desk2010sip', $bulk['extensions'][0]['sip_secret']);
        self::assertSame('desk2010sip', $bulk['extensions'][0]['web_password']);
        self::assertSame('desk2011sip', $bulk['extensions'][1]['sip_secret']);
        self::assertSame('desk2011sip', $bulk['extensions'][1]['web_password']);
        $csrf = (string) $bulk['csrf'];
        $shared = $this->api('POST', '/api/v1/extensions/bulk', [
            'start' => 2020,
            'end' => 2020,
            'name_prefix' => 'Rand',
            'sip_secret' => '{number}',
            'sip_same_as_user_password' => true,
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        self::assertSame('2020', $shared['extensions'][0]['sip_secret']);
        self::assertSame('2020', $shared['extensions'][0]['web_password']);
        $csrf = (string) $shared['csrf'];
        $shortId = (string) $shared['extensions'][0]['id'];
        $keepShort = $this->api('PATCH', '/api/v1/extensions/' . $shortId, [
            'display_name' => 'Rand 2020',
            'password' => '2020',
        ], [], $csrf);
        self::assertResponseIsSuccessful();
        $csrf = (string) $keepShort['csrf'];
        $sameSip = $this->api('PUT', '/api/v1/extensions/' . $shortId . '/sip-secret', [
            'sip_secret' => '2020',
        ], [], $csrf);
        self::assertResponseIsSuccessful();
        $csrf = (string) $sameSip['csrf'];
        $kept = $this->api('GET', '/api/v1/extensions/' . $shortId . '/web-password');
        self::assertSame('2020', $kept['extension']['web_password'] ?? null);
        $changeShort = $this->api('PATCH', '/api/v1/extensions/' . $shortId, [
            'display_name' => 'Rand 2020 sip',
            'password' => '2021',
            'transport' => 'tcp',
        ], [], $csrf);
        self::assertResponseIsSuccessful();
        $csrf = (string) $changeShort['csrf'];
        $still = $this->api('GET', '/api/v1/extensions/' . $shortId . '/web-password');
        self::assertSame('2020', $still['extension']['web_password'] ?? null);
        $unique = $this->api('POST', '/api/v1/extensions/bulk', [
            'start' => 2030,
            'end' => 2031,
            'name_prefix' => 'Sep',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $unique['extensions'][0]['sip_secret']);
        self::assertNotSame($unique['extensions'][0]['sip_secret'], $unique['extensions'][1]['sip_secret']);
        self::assertNotSame($unique['extensions'][0]['sip_secret'], $unique['extensions'][0]['web_password']);
        $csrf = (string) $unique['csrf'];
        $same = $this->api('POST', '/api/v1/extensions/bulk', [
            'start' => 2040,
            'end' => 2040,
            'sip_secret' => '',
            'sip_same_as_user_password' => true,
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $same['extensions'][0]['sip_secret']);
        self::assertSame($same['extensions'][0]['sip_secret'], $same['extensions'][0]['web_password']);
    }

    public function testExpressBulkDoesNotCreateWhenANumberIsTaken(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $t = $this->api('POST', '/api/v1/tenants', ['name' => 'Taken', 'slug' => 'taken'], [], $csrf);
        $csrf = (string) $t['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $t['tenant']['id']], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $one = $this->api('POST', '/api/v1/extensions', ['number' => '1011', 'display_name' => 'Existing'], [], $csrf);
        $csrf = (string) $one['csrf'];
        $bulk = $this->api('POST', '/api/v1/extensions/bulk', [
            'start' => 1011,
            'end' => 1013,
            'name_prefix' => 'Desk',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(409);
        self::assertStringContainsString('1011', (string) ($bulk['message'] ?? ''));
        $list = $this->api('GET', '/api/v1/extensions');
        self::assertCount(1, $list['extensions']);
        self::assertSame('1011', $list['extensions'][0]['number']);
    }

    public function testExpressBulkRollsBackWhenUserSeatsRunOut(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $t = $this->api('POST', '/api/v1/tenants', [
            'name' => 'Tiny',
            'slug' => 'tiny',
            'max_users' => 2,
            'max_extensions' => 10,
            'max_devices' => 10,
        ], [], $csrf);
        $csrf = (string) $t['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $t['tenant']['id']], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $bulk = $this->api('POST', '/api/v1/extensions/bulk', [
            'start' => 2001,
            'end' => 2003,
            'name_prefix' => 'Seat',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(409);
        self::assertStringContainsString('user seats', (string) ($bulk['message'] ?? ''));
        $list = $this->api('GET', '/api/v1/extensions');
        self::assertCount(0, $list['extensions']);
        self::assertSame(10, $list['seats']['remaining'] ?? null);
    }

    public function testListIsPaginatedAndLightweight(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $t = $this->api('POST', '/api/v1/tenants', [
            'name' => 'Pages',
            'slug' => 'pages',
            'max_users' => 50,
            'max_extensions' => 50,
            'max_devices' => 50,
        ], [], $csrf);
        $csrf = (string) $t['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $t['tenant']['id']], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $bulk = $this->api('POST', '/api/v1/extensions/bulk', [
            'start' => 3001,
            'end' => 3030,
            'name_prefix' => 'Page',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $bulk['csrf'];

        $page1 = $this->api('GET', '/api/v1/extensions?page=1&per_page=10');
        self::assertResponseIsSuccessful();
        self::assertCount(10, $page1['extensions']);
        self::assertSame(30, $page1['total']);
        self::assertSame(3, $page1['page_count']);
        self::assertSame('3001', $page1['extensions'][0]['number']);
        self::assertArrayHasKey('vm_enabled', $page1['extensions'][0]);
        self::assertArrayHasKey('cf_enabled', $page1['extensions'][0]);
        self::assertArrayNotHasKey('registered', $page1['extensions'][0]);
        self::assertArrayNotHasKey('device', $page1['extensions'][0]);

        $page3 = $this->api('GET', '/api/v1/extensions?page=3&per_page=10');
        self::assertSame('3021', $page3['extensions'][0]['number']);

        $search = $this->api('GET', '/api/v1/extensions?q=Page%203005');
        self::assertSame(1, $search['total']);
        self::assertSame('3005', $search['extensions'][0]['number']);
    }

    public function testBulkDeleteRemovesSelectedExtensions(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $t = $this->api('POST', '/api/v1/tenants', ['name' => 'Del', 'slug' => 'del'], [], $csrf);
        $csrf = (string) $t['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $t['tenant']['id']], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $bulk = $this->api('POST', '/api/v1/extensions/bulk', [
            'start' => 4001,
            'end' => 4005,
            'name_prefix' => 'Del',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $ids = array_map(static fn (array $row): string => (string) $row['id'], $bulk['extensions']);
        $csrf = (string) $bulk['csrf'];
        $deleted = $this->api('POST', '/api/v1/extensions/bulk-delete', ['ids' => [$ids[0], $ids[2]]], [], $csrf);
        self::assertResponseIsSuccessful();
        self::assertSame(2, $deleted['deleted']);
        $list = $this->api('GET', '/api/v1/extensions');
        self::assertCount(3, $list['extensions']);
        self::assertSame('4002', $list['extensions'][0]['number']);
    }

    public function testDeleteExtensionRemovesLinkedUser(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $t = $this->api('POST', '/api/v1/tenants', ['name' => 'Pair', 'slug' => 'pair'], [], $csrf);
        $csrf = (string) $t['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $t['tenant']['id']], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $ext = $this->api('POST', '/api/v1/extensions', ['number' => '5001', 'display_name' => 'Pair User'], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $extId = (string) $ext['extension']['id'];
        $userId = (string) $ext['extension']['user']['id'];
        $csrf = (string) $ext['csrf'];

        $this->api('DELETE', '/api/v1/extensions/' . $extId, [], [], $csrf);
        self::assertResponseIsSuccessful();
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];

        $list = $this->api('GET', '/api/v1/extensions');
        self::assertCount(0, $list['extensions']);
        $users = $this->api('GET', '/api/v1/users', [], [], $csrf);
        self::assertCount(0, $users['users']);
        $this->api('GET', '/api/v1/users/' . $userId, [], [], $csrf);
        self::assertResponseStatusCodeSame(404);
    }
}
