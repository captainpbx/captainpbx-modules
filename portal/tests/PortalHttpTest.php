<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Portal\Tests;

use CaptainPbx\CaptainCore\Config\ConfigurationManager;
use CaptainPbx\CaptainCore\Events\CelRow;
use CaptainPbx\CaptainCore\Events\EventManager;
use CaptainPbx\CaptainCore\Events\InMemoryCelSource;
use CaptainPbx\CaptainCore\Media\TenantMediaPaths;
use CaptainPbx\Tests\Support\ApiTestCase;

final class PortalHttpTest extends ApiTestCase
{
    public function testPortalLoginResolverAndOwnScope(): void
    {
        $this->createPlatformAdmin();
        $admin = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $admin['csrf'];

        $a = $this->api('POST', '/api/v1/tenants', ['name' => 'Alpha', 'slug' => 'alpha'], [], $csrf);
        $csrf = (string) $a['csrf'];
        $b = $this->api('POST', '/api/v1/tenants', ['name' => 'Beta', 'slug' => 'beta'], [], $csrf);
        $csrf = (string) $b['csrf'];
        $tidA = (string) $a['tenant']['id'];
        $tidB = (string) $b['tenant']['id'];

        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tidA], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $e1 = $this->api('POST', '/api/v1/extensions', ['number' => '1001', 'display_name' => 'Alice'], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $pass1 = (string) $e1['extension']['web_password'];
        $csrf = (string) $e1['csrf'];
        $ePeer = $this->api('POST', '/api/v1/extensions', ['number' => '1002', 'display_name' => 'Peer'], [], $csrf);
        $csrf = (string) $ePeer['csrf'];

        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tidB], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $e2 = $this->api('POST', '/api/v1/extensions', ['number' => '1001', 'display_name' => 'Other'], [], $csrf);
        $pass2 = (string) $e2['extension']['web_password'];
        $csrf = (string) $e2['csrf'];

        $this->api('POST', '/api/v1/auth/logout', [], [], $csrf);

        $bare = $this->api('POST', '/api/v1/portal/login', [
            'login' => '1001',
            'password' => $pass1,
        ], [], $this->csrfToken('portal'), 'portal');
        self::assertResponseStatusCodeSame(422);
        self::assertSame('validation', $bare['error'] ?? null);

        $wrongTenant = $this->api('POST', '/api/v1/portal/login', [
            'login' => '1001@beta',
            'password' => $pass1,
        ], [], $this->csrfToken('portal'), 'portal');
        self::assertResponseStatusCodeSame(401);

        $ok = $this->api('POST', '/api/v1/portal/login', [
            'login' => '1001@alpha',
            'password' => $pass1,
        ], [], $this->csrfToken('portal'), 'portal');
        self::assertResponseIsSuccessful();
        self::assertContains('portal.read', $ok['user']['permissions']);
        self::assertContains('extensions.self.write', $ok['user']['permissions']);
        self::assertNotContains('asterisk.config.apply', $ok['user']['permissions']);

        $home = $this->api('GET', '/api/v1/portal/home', [], [], null, 'portal');
        self::assertResponseIsSuccessful();
        self::assertSame('1001', $home['extension']['number'] ?? null);
        self::assertSame('alpha', $home['tenant']['slug'] ?? null);
        self::assertFalse($home['extension']['dnd'] ?? true);

        $csrf = (string) $ok['csrf'];
        $feat = $this->api('PATCH', '/api/v1/portal/features', [
            'dnd' => true,
            'fwd_always' => '1002',
        ], [], $csrf, 'portal');
        self::assertResponseIsSuccessful();
        self::assertTrue($feat['extension']['dnd']);
        self::assertSame('1002', $feat['extension']['fwd_always']);
        $csrf = (string) $feat['csrf'];

        $presenceMe = $this->api('GET', '/api/v1/directory/presence/me', [], [], null, 'portal');
        self::assertResponseIsSuccessful();
        self::assertSame('dnd', $presenceMe['presence']['state'] ?? null);

        $this->api('POST', '/api/v1/auth/logout', [], [], $csrf, 'portal');
        $three = $this->api('POST', '/api/v1/portal/login', [
            'extension' => '1001',
            'tenant' => 'beta',
            'password' => $pass2,
        ], [], $this->csrfToken('portal'), 'portal');
        self::assertResponseIsSuccessful();
        $homeB = $this->api('GET', '/api/v1/portal/home', [], [], null, 'portal');
        self::assertSame('beta', $homeB['tenant']['slug'] ?? null);

        $this->api('POST', '/api/v1/auth/logout', [], [], (string) $three['csrf'], 'portal');
        $hostHeaders = ['HTTP_HOST' => 'alpha.sip.example.com'];
        $host = $this->api(
            'POST',
            '/api/v1/portal/login',
            ['login' => '1001', 'password' => $pass1],
            $hostHeaders,
            $this->csrfToken('portal', $hostHeaders),
            'portal',
        );
        self::assertResponseIsSuccessful();
        $homeHost = $this->api('GET', '/api/v1/portal/home', [], [], null, 'portal');
        self::assertSame('alpha', $homeHost['tenant']['slug'] ?? null);
    }

    public function testPortalUserCannotSeePeerCdr(): void
    {
        $this->createPlatformAdmin();
        $admin = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $admin['csrf'];
        $t = $this->api('POST', '/api/v1/tenants', ['name' => 'CdrCo', 'slug' => 'cdrco'], [], $csrf);
        $tid = (string) $t['tenant']['id'];
        $csrf = (string) $t['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tid], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $e1 = $this->api('POST', '/api/v1/extensions', ['number' => '2001', 'display_name' => 'Pat'], [], $csrf);
        $pass = (string) $e1['extension']['web_password'];
        $csrf = (string) $e1['csrf'];
        $this->api('POST', '/api/v1/extensions', ['number' => '2002', 'display_name' => 'Sam'], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];

        $ufOwn = 'sip=cdrco.sip.example.com;dir=internal';
        $source = static::getContainer()->get(InMemoryCelSource::class);
        $source->push(new CelRow(200, 'CHAN_START', 'u-own', 'c-own', '2001', '18005550000', 'PJSIP/cdrco-2001-1', $tid, '2026-09-08 12:00:00', [
            'Userfield' => $ufOwn,
        ]));
        $source->push(new CelRow(201, 'HANGUP', 'u-own', 'c-own', '2001', '18005550000', 'PJSIP/cdrco-2001-1', $tid, '2026-09-08 12:00:10', [
            'Userfield' => $ufOwn,
            'HangupCause' => '16',
        ]));
        $ufPeer = 'sip=cdrco.sip.example.com;dir=internal';
        $source->push(new CelRow(202, 'CHAN_START', 'u-peer', 'c-peer', '2002', '18005559999', 'PJSIP/cdrco-2002-1', $tid, '2026-09-08 12:01:00', [
            'Userfield' => $ufPeer,
        ]));
        $source->push(new CelRow(203, 'HANGUP', 'u-peer', 'c-peer', '2002', '18005559999', 'PJSIP/cdrco-2002-1', $tid, '2026-09-08 12:01:08', [
            'Userfield' => $ufPeer,
            'HangupCause' => '16',
        ]));
        static::getContainer()->get(EventManager::class)->runOnce();

        $asAdmin = $this->api('GET', '/api/v1/cdr/calls');
        self::assertSame(2, $asAdmin['total']);

        $this->api('POST', '/api/v1/auth/logout', [], [], $csrf);
        $this->api('POST', '/api/v1/portal/login', [
            'login' => '2001@cdrco',
            'password' => $pass,
        ], [], $this->csrfToken('portal'), 'portal');
        self::assertResponseIsSuccessful();

        $mine = $this->api('GET', '/api/v1/cdr/calls', [], [], null, 'portal');
        self::assertSame(1, $mine['total']);
        self::assertSame('2001', $mine['items'][0]['source'] ?? null);

        $home = $this->api('GET', '/api/v1/portal/home', [], [], null, 'portal');
        self::assertCount(1, $home['calls'] ?? []);
        self::assertSame('2001', $home['calls'][0]['source'] ?? null);
    }

    public function testPortalTenantAdminSeesOnlyOwnCdrAndRecording(): void
    {
        $this->createPlatformAdmin();
        $admin = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $admin['csrf'];
        $t = $this->api('POST', '/api/v1/tenants', ['name' => 'RecOwn', 'slug' => 'rec-own'], [], $csrf);
        $tid = (string) $t['tenant']['id'];
        $csrf = (string) $t['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tid], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $e1 = $this->api('POST', '/api/v1/extensions', [
            'number' => '1001',
            'display_name' => 'Harsha',
            'role' => 'tenant_admin',
        ], [], $csrf);
        $pass = (string) $e1['extension']['web_password'];
        $csrf = (string) $e1['csrf'];
        $this->api('POST', '/api/v1/extensions', ['number' => '1003', 'display_name' => 'Deepti'], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];

        $ufOwn = 'sip=rec-own.sip.example.com;dir=internal;rec=1';
        $ufPeer = 'sip=rec-own.sip.example.com;dir=internal;rec=1';
        $source = static::getContainer()->get(InMemoryCelSource::class);
        $source->push(new CelRow(300, 'CHAN_START', 'u-own', 'c-own-rec', '1001', '18005551001', 'PJSIP/rec-own-1001-1', $tid, '2026-09-08 12:00:00', [
            'Userfield' => $ufOwn,
        ]));
        $source->push(new CelRow(301, 'HANGUP', 'u-own', 'c-own-rec', '1001', '18005551001', 'PJSIP/rec-own-1001-1', $tid, '2026-09-08 12:00:10', [
            'Userfield' => $ufOwn,
            'HangupCause' => '16',
        ]));
        $source->push(new CelRow(302, 'CHAN_START', 'u-peer', 'c-peer-rec', '1003', '18005551003', 'PJSIP/rec-own-1003-1', $tid, '2026-09-08 12:01:00', [
            'Userfield' => $ufPeer,
        ]));
        $source->push(new CelRow(303, 'HANGUP', 'u-peer', 'c-peer-rec', '1003', '18005551003', 'PJSIP/rec-own-1003-1', $tid, '2026-09-08 12:01:08', [
            'Userfield' => $ufPeer,
            'HangupCause' => '16',
        ]));
        static::getContainer()->get(EventManager::class)->runOnce();

        $asAdmin = $this->api('GET', '/api/v1/cdr/calls');
        self::assertSame(2, $asAdmin['total']);
        $peer = null;
        $own = null;
        foreach ($asAdmin['items'] as $row) {
            if (($row['source'] ?? '') === '1003') {
                $peer = $row;
            }
            if (($row['source'] ?? '') === '1001') {
                $own = $row;
            }
        }
        self::assertIsArray($peer);
        self::assertIsArray($own);
        $peerId = (string) $peer['id'];
        $ownId = (string) $own['id'];
        $peerRel = (string) ($peer['recording']['relative'] ?? '');
        self::assertNotSame('', $peerRel);
        $paths = static::getContainer()->get(TenantMediaPaths::class);
        $full = $paths->recordingsDir($tid) . '/' . $peerRel;
        @mkdir(dirname($full), 0750, true);
        file_put_contents($full, 'RIFF');
        $this->client->request('GET', '/api/v1/cdr/calls/' . $peerId . '/recording');
        self::assertResponseIsSuccessful();

        $this->api('POST', '/api/v1/auth/logout', [], [], $csrf);
        $ok = $this->api('POST', '/api/v1/portal/login', [
            'login' => '1001@rec-own',
            'password' => $pass,
        ], [], $this->csrfToken('portal'), 'portal');
        self::assertResponseIsSuccessful();
        self::assertContains('extensions.write', $ok['user']['permissions'] ?? []);

        $mine = $this->api('GET', '/api/v1/cdr/calls', [], [], null, 'portal');
        self::assertSame(1, $mine['total']);
        self::assertSame('1001', $mine['items'][0]['source'] ?? null);
        self::assertSame($ownId, $mine['items'][0]['id'] ?? null);

        $this->api('GET', '/api/v1/cdr/calls/' . $peerId, [], [], null, 'portal');
        self::assertContains($this->client->getResponse()->getStatusCode(), [403, 404]);
        $this->client->request('GET', '/api/v1/cdr/calls/' . $peerId . '/recording', [], [], ['HTTP_X_CAPTAIN_SURFACE' => 'portal']);
        self::assertContains($this->client->getResponse()->getStatusCode(), [403, 404]);
    }

    public function testOneUserCannotJoinSecondTenant(): void
    {
        $this->createPlatformAdmin();
        $admin = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $admin['csrf'];
        $a = $this->api('POST', '/api/v1/tenants', ['name' => 'One', 'slug' => 'one'], [], $csrf);
        $csrf = (string) $a['csrf'];
        $b = $this->api('POST', '/api/v1/tenants', ['name' => 'Two', 'slug' => 'two'], [], $csrf);
        $csrf = (string) $b['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $a['tenant']['id']], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $user = $this->api('POST', '/api/v1/users', [
            'username' => 'staff-one',
            'password' => 'staff-one-password',
            'role' => 'tenant_user',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $user['csrf'];
        $add = $this->api('POST', '/api/v1/users/' . $user['user']['id'] . '/tenants', [
            'tenant_id' => $b['tenant']['id'],
            'role' => 'tenant_user',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(409);
        unset($add);
    }

    public function testDialplanCompilesFmfm(): void
    {
        $this->createPlatformAdmin();
        $admin = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $admin['csrf'];
        $t = $this->api('POST', '/api/v1/tenants', ['name' => 'FmfmCo', 'slug' => 'fmfmco'], [], $csrf);
        $csrf = (string) $t['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $t['tenant']['id']], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $e1 = $this->api('POST', '/api/v1/extensions', ['number' => '3101', 'display_name' => 'Pat'], [], $csrf);
        $csrf = (string) $e1['csrf'];
        $this->api('POST', '/api/v1/extensions', ['number' => '3102', 'display_name' => 'Sam'], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];

        $this->api('POST', '/api/v1/auth/logout', [], [], $csrf);
        $this->api('POST', '/api/v1/portal/login', [
            'login' => '3101@fmfmco',
            'password' => (string) $e1['extension']['web_password'],
        ], [], $this->csrfToken('portal'), 'portal');
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $this->api('PATCH', '/api/v1/portal/features', [
            'fmfm_enabled' => true,
            'fmfm_strategy' => 'hunt',
            'fmfm_list' => '3102',
            'dnd' => false,
        ], [], $csrf, 'portal');
        self::assertResponseIsSuccessful();

        $dir = static::getContainer()->get(ConfigurationManager::class)->outputDirectory();
        $dp = (string) file_get_contents($dir . '/extensions_captain.conf');
        self::assertStringContainsString('NoOp(CaptainPBX FMFM)', $dp);
    }

    public function testDialplanCompilesOrderedDeviceRing(): void
    {
        $this->createPlatformAdmin();
        $admin = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $admin['csrf'];
        $t = $this->api('POST', '/api/v1/tenants', ['name' => 'RingCo', 'slug' => 'ringco'], [], $csrf);
        $csrf = (string) $t['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $t['tenant']['id']], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $e1 = $this->api('POST', '/api/v1/extensions', ['number' => '4101', 'display_name' => 'Pat'], [], $csrf);
        $csrf = (string) $e1['csrf'];
        $deskId = (string) ($e1['extension']['device']['id'] ?? '');
        $web = $this->api('POST', '/api/v1/devices', [
            'extension_id' => $e1['extension']['id'],
            'type' => 'webrtc',
            'label' => 'Browser',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $webId = (string) ($web['device']['id'] ?? '');
        $csrf = (string) $web['csrf'];

        $this->api('POST', '/api/v1/auth/logout', [], [], $csrf);
        $this->api('POST', '/api/v1/portal/login', [
            'login' => '4101@ringco',
            'password' => (string) $e1['extension']['web_password'],
        ], [], $this->csrfToken('portal'), 'portal');
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $feat = $this->api('PATCH', '/api/v1/portal/features', [
            'device_ring_mode' => 'ordered',
            'device_ring_order' => [$webId, $deskId],
            'device_ring_delay' => 5,
            'dnd' => false,
        ], [], $csrf, 'portal');
        self::assertResponseIsSuccessful();
        self::assertSame('ordered', $feat['extension']['device_ring_mode'] ?? null);
        self::assertSame([$webId, $deskId], $feat['extension']['device_ring_order'] ?? null);
        self::assertSame(5, $feat['extension']['device_ring_delay'] ?? null);
        self::assertCount(2, $feat['extension']['devices'] ?? []);

        $dir = static::getContainer()->get(ConfigurationManager::class)->outputDirectory();
        $dp = (string) file_get_contents($dir . '/extensions_captain.conf');
        self::assertStringContainsString('NoOp(CaptainPBX ring stage 1)', $dp);
        self::assertStringContainsString('NoOp(CaptainPBX ring stage 2)', $dp);
        self::assertStringContainsString(
            'Dial(${CAPTAIN_DIAL:1},5,tTXxWwrb(tenant-ringco-parkinglot^callee^1)U(tenant-ringco-callstate^${CAPTAIN_BLF}))',
            $dp,
        );
        self::assertStringContainsString(
            'Dial(${CAPTAIN_DIAL:1},25,tTXxWwrb(tenant-ringco-parkinglot^callee^1)U(tenant-ringco-callstate^${CAPTAIN_BLF}))',
            $dp,
        );
        $stage1 = strpos($dp, 'NoOp(CaptainPBX ring stage 1)');
        $stage2 = strpos($dp, 'NoOp(CaptainPBX ring stage 2)');
        self::assertNotFalse($stage1);
        self::assertNotFalse($stage2);
        self::assertGreaterThan($stage1, $stage2);
        $between = substr($dp, $stage1, $stage2 - $stage1);
        self::assertStringContainsString('PJSIP_DIAL_CONTACTS(4101-2@ringco.sip.example.com)', $between);
        self::assertStringNotContainsString('PJSIP_DIAL_CONTACTS(4101@ringco.sip.example.com)', $between);
        self::assertStringContainsString(
            'Local/4101-2_at_ringco.sip.example.com@tenant-ringco-ring-device',
            $dp,
        );
        self::assertStringNotContainsString(
            'Local/4101-2_at_ringco.sip.example.com@tenant-ringco-ring-device/n',
            $dp,
        );
        self::assertStringNotContainsString('park-unconfigured', $dp);
        self::assertStringContainsString('[tenant-ringco-parkinglot]', $dp);
        self::assertStringContainsString('Gosub(tenant-ringco-parkinglot,s,1)', $dp);
        self::assertStringContainsString('[tenant-ringco-ring-device]', $dp);
        self::assertStringContainsString('exten => 4101-2_at_ringco.sip.example.com,1', $dp);
        self::assertStringNotContainsString('REPLACE(${EXTEN}', $dp);
        self::assertStringContainsString('Goto(tenant-ringco-parking,70,1)', $dp);
        self::assertStringContainsString('Park(', $dp);
    }

    public function testDialplanCompilesDndAndCallForward(): void
    {
        $this->createPlatformAdmin();
        $admin = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $admin['csrf'];
        $t = $this->api('POST', '/api/v1/tenants', ['name' => 'FwdCo', 'slug' => 'fwdco'], [], $csrf);
        $csrf = (string) $t['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $t['tenant']['id']], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $e1 = $this->api('POST', '/api/v1/extensions', ['number' => '3001', 'display_name' => 'Pat'], [], $csrf);
        $csrf = (string) $e1['csrf'];
        $this->api('POST', '/api/v1/extensions', ['number' => '3002', 'display_name' => 'Sam'], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];

        $this->api('POST', '/api/v1/auth/logout', [], [], $csrf);
        $this->api('POST', '/api/v1/portal/login', [
            'login' => '3001@fwdco',
            'password' => (string) $e1['extension']['web_password'],
        ], [], $this->csrfToken('portal'), 'portal');
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $patched = $this->api('PATCH', '/api/v1/portal/features', ['dnd' => true], [], $csrf, 'portal');
        self::assertResponseIsSuccessful();
        self::assertTrue((bool) ($patched['extension']['dnd'] ?? false));

        // DND is live presence, not a compiled branch: the extension's dialplan checks its
        // presence lamp before ringing, so turning DND on needs no new dialplan text.
        $ami = static::getContainer()->get(\CaptainPbx\CaptainCore\Asterisk\FakeAmiClient::class);
        self::assertGreaterThan(0, $ami->dialplanReloadCalls);
        $dir = static::getContainer()->get(ConfigurationManager::class)->outputDirectory();
        $dp = (string) file_get_contents($dir . '/extensions_captain.conf');
        self::assertStringContainsString('Set(CAPTAIN_PRES=${DEVICE_STATE(Custom:captain-pres-fwdco-3001)})', $dp);
    }

    public function testAdminAndPortalSessionsDoNotCollide(): void
    {
        $this->createPlatformAdmin();
        $admin = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $admin['csrf'];
        $t = $this->api('POST', '/api/v1/tenants', ['name' => 'Split', 'slug' => 'split'], [], $csrf);
        $tid = (string) $t['tenant']['id'];
        $csrf = (string) $t['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tid], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $ext = $this->api('POST', '/api/v1/extensions', ['number' => '4001', 'display_name' => 'Pat'], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $pass = (string) $ext['extension']['web_password'];

        $portal = $this->api('POST', '/api/v1/portal/login', [
            'login' => '4001@split',
            'password' => $pass,
        ], [], $this->csrfToken('portal'), 'portal');
        self::assertResponseIsSuccessful();
        self::assertContains('portal.read', $portal['user']['permissions'] ?? []);

        $jar = $this->client->getCookieJar();
        self::assertNotNull($jar->get('CAPTAINSESSID'));
        self::assertNotNull($jar->get('CAPTAINPORTAL'));

        $adminMe = $this->api('GET', '/api/v1/auth/me');
        self::assertResponseIsSuccessful();
        self::assertSame('admin', $adminMe['user']['username'] ?? null);

        $portalMe = $this->api('GET', '/api/v1/auth/me', [], [], null, 'portal');
        self::assertResponseIsSuccessful();
        self::assertNotSame('admin', $portalMe['user']['username'] ?? 'admin');
        self::assertContains('portal.read', $portalMe['user']['permissions'] ?? []);

        $this->api('POST', '/api/v1/auth/logout', [], [], (string) $portal['csrf'], 'portal');
        self::assertResponseIsSuccessful();

        $adminStill = $this->api('GET', '/api/v1/auth/me');
        self::assertResponseIsSuccessful();
        self::assertSame('admin', $adminStill['user']['username'] ?? null);

        $this->api('GET', '/api/v1/auth/me', [], [], null, 'portal');
        self::assertResponseStatusCodeSame(401);
    }

    public function testAdminLogoutLeavesPortalSession(): void
    {
        $this->createPlatformAdmin();
        $admin = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $admin['csrf'];
        $t = $this->api('POST', '/api/v1/tenants', ['name' => 'Both', 'slug' => 'both'], [], $csrf);
        $tid = (string) $t['tenant']['id'];
        $csrf = (string) $t['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tid], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $ext = $this->api('POST', '/api/v1/extensions', ['number' => '4002', 'display_name' => 'Lee'], [], $csrf);
        self::assertResponseStatusCodeSame(201);

        $portal = $this->api('POST', '/api/v1/portal/login', [
            'login' => '4002@both',
            'password' => (string) $ext['extension']['web_password'],
        ], [], $this->csrfToken('portal'), 'portal');
        self::assertResponseIsSuccessful();

        $this->api('POST', '/api/v1/auth/logout', [], [], $this->csrfToken());
        self::assertResponseIsSuccessful();
        $this->api('GET', '/api/v1/auth/me');
        self::assertResponseStatusCodeSame(401);

        $portalStill = $this->api('GET', '/api/v1/auth/me', [], [], null, 'portal');
        self::assertResponseIsSuccessful();
        self::assertContains('portal.read', $portalStill['user']['permissions'] ?? []);
        self::assertNotNull($this->client->getCookieJar()->get('CAPTAINPORTAL'));
    }

    public function testPortalPhoneSessionBootstrapsSipJs(): void
    {
        $this->createPlatformAdmin();
        $admin = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $admin['csrf'];
        $t = $this->api('POST', '/api/v1/tenants', ['name' => 'PhoneCo', 'slug' => 'phoneco'], [], $csrf);
        $tid = (string) $t['tenant']['id'];
        $csrf = (string) $t['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tid], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $ext = $this->api('POST', '/api/v1/extensions', ['number' => '5001', 'display_name' => 'Kim'], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $pass = (string) $ext['extension']['web_password'];

        $portal = $this->api('POST', '/api/v1/portal/login', [
            'login' => '5001@phoneco',
            'password' => $pass,
        ], [], $this->csrfToken('portal'), 'portal');
        self::assertResponseIsSuccessful();

        self::assertSame('*43', $this->api('GET', '/api/v1/portal/home', [], [], null, 'portal')['echo_code'], 'Test audio dials this.');
        $session = $this->api('POST', '/api/v1/portal/phone/session', [], [], (string) $portal['csrf'], 'portal');
        self::assertResponseIsSuccessful();
        self::assertStringStartsWith('wss://', (string) ($session['session']['wss_url'] ?? ''));
        // Extension create already provisioned desk phone as 5001; browser phone is device 2.
        self::assertSame('5001-2', (string) ($session['session']['sip']['authorization_username'] ?? ''));
        self::assertStringContainsString('5001-2@', (string) ($session['session']['sip']['uri'] ?? ''));
        self::assertStringNotContainsString('phoneco-5001-', (string) ($session['session']['sip']['uri'] ?? ''));
        self::assertNotSame('', $session['session']['sip']['password'] ?? '');
        self::assertSame('Browser phone', $session['session']['device']['label'] ?? null);
    }
}
