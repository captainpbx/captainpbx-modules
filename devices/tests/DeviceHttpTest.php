<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Devices\Tests;

use CaptainPbx\CaptainCore\Asterisk\FakeAmiClient;
use CaptainPbx\CaptainCore\Config\ConfigurationManager;
use CaptainPbx\Tests\Support\ApiTestCase;

final class DeviceHttpTest extends ApiTestCase
{
    public function testCreateExtensionProvisionsSipThenApplyWritesPjsip(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $t = $this->api('POST', '/api/v1/tenants', ['name' => 'Acme', 'slug' => 'acme'], [], $csrf);
        $csrf = (string) $t['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $t['tenant']['id']], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];

        $e1 = $this->api('POST', '/api/v1/extensions', ['number' => '1001', 'display_name' => 'Alice'], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        self::assertSame(1, $e1['extension']['device_count']);
        self::assertSame('1001@acme.sip.example.com', $e1['extension']['endpoint']);
        self::assertSame('1001', $e1['extension']['sip_username']);
        self::assertSame('acme.sip.example.com', $e1['extension']['sip_domain']);
        self::assertNotEmpty($e1['extension']['sip_secret']);
        $csrf = (string) $e1['csrf'];
        $e2 = $this->api('POST', '/api/v1/extensions', ['number' => '1002', 'display_name' => 'Bob'], [], $csrf);
        $csrf = (string) $e2['csrf'];

        $this->api('POST', '/api/v1/asterisk/apply', [], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $dir = static::getContainer()->get(ConfigurationManager::class)->outputDirectory();
        $pjsip = (string) file_get_contents($dir . '/pjsip_captain.conf');
        self::assertStringContainsString('[1001@acme.sip.example.com]', $pjsip);
        self::assertStringContainsString('[1002@acme.sip.example.com]', $pjsip);
        self::assertStringContainsString('context=tenant-acme-from-internal', $pjsip);
        self::assertStringContainsString("username=1001\n", $pjsip);
        self::assertStringContainsString('realm=acme.sip.example.com', $pjsip);
        self::assertStringContainsString('qualify_frequency=60', $pjsip);
        self::assertStringContainsString('qualify_timeout=3', $pjsip);
        self::assertStringContainsString('force_rport=yes', $pjsip);
        self::assertStringContainsString('rewrite_contact=yes', $pjsip);
        self::assertStringContainsString('rtp_symmetric=yes', $pjsip);
        self::assertStringContainsString('direct_media=no', $pjsip);

        $listed = $this->api('GET', '/api/v1/devices');
        self::assertCount(2, $listed['devices']);
        self::assertNull($listed['devices'][0]['sip_secret']);

        $dExtra = $this->api('POST', '/api/v1/devices', [
            'extension_id' => $e1['extension']['id'],
            'type' => 'softphone',
            'label' => 'Alice softphone',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        self::assertSame('1001-2@acme.sip.example.com', $dExtra['device']['endpoint']);
        self::assertSame('1001-2', $dExtra['device']['sip_username']);

        static::getContainer()->get(FakeAmiClient::class)->setRegistered('1001@acme.sip.example.com', true);
        $rows = $this->api('GET', '/api/v1/devices');
        $registered = array_column($rows['devices'], 'registered');
        self::assertContains(true, $registered);
    }

    public function testApplyCompilesCfCwFmfmDialplan(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $t = $this->api('POST', '/api/v1/tenants', ['name' => 'DialCo', 'slug' => 'dialco'], [], $csrf);
        $csrf = (string) $t['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $t['tenant']['id']], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];

        $e1 = $this->api('POST', '/api/v1/extensions', ['number' => '2001', 'display_name' => 'Pat'], [], $csrf);
        $csrf = (string) $e1['csrf'];
        $e2 = $this->api('POST', '/api/v1/extensions', ['number' => '2002', 'display_name' => 'Sam'], [], $csrf);
        $csrf = (string) $e2['csrf'];
        $e3 = $this->api('POST', '/api/v1/extensions', ['number' => '2003', 'display_name' => 'Kim'], [], $csrf);
        $csrf = (string) $e3['csrf'];

        $this->api('PATCH', '/api/v1/extensions/' . $e1['extension']['id'], [
            'call_waiting' => false,
            'record_inbound' => 'yes',
            'fwd_busy' => '2002',
            'fwd_noanswer' => '2003',
            'fwd_unavailable' => '2002',
            'fmfm_enabled' => true,
            'fmfm_strategy' => 'hunt',
            'fmfm_list' => '2002,2003',
            'ring_timeout' => 25,
        ], [], $csrf);
        self::assertResponseIsSuccessful();
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];

        $this->api('PATCH', '/api/v1/extensions/' . $e2['extension']['id'], [
            'fwd_always' => '2003',
        ], [], $csrf);
        self::assertResponseIsSuccessful();
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];

        $this->api('POST', '/api/v1/asterisk/apply', [], [], $csrf);
        $dir = static::getContainer()->get(ConfigurationManager::class)->outputDirectory();
        $dp = (string) file_get_contents($dir . '/extensions_captain.conf');

        // CFA
        self::assertStringContainsString('NoOp(CaptainPBX CFA 2002)', $dp);
        // The forward target comes from AstDB (*72) or the saved setting, then one Goto uses it.
        self::assertStringContainsString('Set(CAPTAIN_CF=2003)', $dp);
        self::assertStringContainsString('Goto(tenant-dialco-extensions,${CAPTAIN_CF},1)', $dp);

        // CW off + preserve status + CFB/CFNA/CFU + FMFM
        self::assertStringContainsString('DEVICE_STATE(Custom:captain-call-dialco-2001)', $dp);
        self::assertStringContainsString('NoOp(CaptainPBX CW off busy 2001)', $dp);
        self::assertStringNotContainsString('GROUP_COUNT(cw-2001)', $dp);
        self::assertStringContainsString('Ringing()', $dp);
        self::assertStringContainsString(
            'Dial(${CAPTAIN_DIAL:1},25,tTXxWwrb(tenant-dialco-parkinglot^callee^1)U(tenant-dialco-callstate^${CAPTAIN_BLF}))',
            $dp,
        );
        self::assertStringContainsString('GotoIf($["${CAPTAIN_STATUS}" = "DONTCALL"]?as_busy)', $dp);
        self::assertStringContainsString('GotoIf($["${CAPTAIN_STATUS}" = "CONGESTION"]?as_busy)', $dp);
        self::assertStringContainsString('GotoIf($["${HANGUPCAUSE}" = "17"]?as_busy)', $dp);
        self::assertStringContainsString('GotoIf($["${HANGUPCAUSE}" = "21"]?as_busy)', $dp);
        self::assertStringContainsString('Set(CAPTAIN_STATUS=BUSY)', $dp);
        self::assertStringContainsString('GotoIf($["${CAPTAIN_STATUS}" = "BUSY"]?tenant-dialco-extensions,2002,1)', $dp);
        self::assertStringContainsString('GotoIf($["${CAPTAIN_STATUS}" = "NOANSWER"]?tenant-dialco-extensions,2003,1)', $dp);
        self::assertStringContainsString('GotoIf($["${CAPTAIN_STATUS}" = "CHANUNAVAIL"]?tenant-dialco-extensions,2002,1)', $dp);
        self::assertStringContainsString('NoOp(CaptainPBX FMFM)', $dp);
        self::assertStringContainsString('PJSIP_DIAL_CONTACTS(2002@dialco.sip.example.com)', $dp);
        self::assertStringContainsString('PJSIP_DIAL_CONTACTS(2003@dialco.sip.example.com)', $dp);
        self::assertStringContainsString('Dial(${CAPTAIN_DIAL:1},25,', $dp);
        self::assertStringNotContainsString('Dial(PJSIP/2002\\@dialco.sip.example.com,25,tTXxWwr)', $dp);
        self::assertStringNotContainsString('Dial(PJSIP/2003\\@dialco.sip.example.com,25,tTXxWwr)', $dp);
        self::assertStringContainsString('[tenant-dialco-record]', $dp);
        self::assertStringContainsString('Gosub(tenant-dialco-record,s,1(2001))', $dp);
        self::assertStringContainsString('MixMonitor(', $dp);
        self::assertStringContainsString('exten => 2001,1,Set(CAPTAIN_REC_HIT=yes)', $dp);
        self::assertStringContainsString('Progress()', $dp);
        self::assertStringContainsString('Busy(8)', $dp);
        self::assertStringContainsString('Playback(vm-theperson)', $dp);
        self::assertStringContainsString('Playback(vm-isunavail)', $dp);
        self::assertStringContainsString('include => tenant-dialco-unmatched', $dp);
        self::assertStringContainsString('[tenant-dialco-unmatched]', $dp);
        self::assertStringContainsString('cannot-complete-as-dialed', $dp);
        self::assertStringContainsString(
            'exten => 2001,hint,Custom:captain-call-dialco-2001&Custom:captain-pres-dialco-2001',
            $dp,
        );
        self::assertStringContainsString('DEVICE_STATE(Custom:captain-pres-dialco-2001)', $dp);
        self::assertStringContainsString('[tenant-dialco-queue-agent]', $dp);
        self::assertStringContainsString('NoOp(CaptainPBX queue agent 2001)', $dp);
        self::assertStringContainsString('NoOp(CaptainPBX presence busy 2001)', $dp);
        self::assertStringContainsString('GotoIf($["${CAPTAIN_PRES}" = "ONHOLD"]?presunavail)', $dp);
        self::assertStringContainsString('Set(__PICKUPMARK=2001)', $dp);
        self::assertStringContainsString('Pickup()', $dp);
    }

    public function testDeviceRejectedForOtherTenantExtension(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $a = $this->api('POST', '/api/v1/tenants', ['name' => 'A', 'slug' => 'ten-a'], [], $csrf);
        $csrf = (string) $a['csrf'];
        $b = $this->api('POST', '/api/v1/tenants', ['name' => 'B', 'slug' => 'ten-b'], [], $csrf);
        $csrf = (string) $b['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $a['tenant']['id']], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $ext = $this->api('POST', '/api/v1/extensions', ['number' => '1001', 'display_name' => 'A'], [], $csrf);
        $csrf = (string) $ext['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $b['tenant']['id']], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $this->api('POST', '/api/v1/devices', [
            'extension_id' => $ext['extension']['id'],
            'type' => 'desk_phone',
            'label' => 'leak',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(422);
    }

    public function testSipDomainChangeRewritesEndpointsAndRetiresOldPjsip(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $t = $this->api('POST', '/api/v1/tenants', ['name' => 'Acme', 'slug' => 'acme'], [], $csrf);
        $csrf = (string) $t['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $t['tenant']['id']], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $e1 = $this->api('POST', '/api/v1/extensions', ['number' => '1001', 'display_name' => 'Alice'], [], $csrf);
        $csrf = (string) $e1['csrf'];
        $extra = $this->api('POST', '/api/v1/devices', [
            'extension_id' => $e1['extension']['id'],
            'type' => 'softphone',
            'label' => 'Alice mobile',
        ], [], $csrf);
        self::assertSame('1001-2@acme.sip.example.com', $extra['device']['endpoint']);
        $csrf = (string) $extra['csrf'];

        $this->api('POST', '/api/v1/asterisk/apply', [], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $dir = static::getContainer()->get(ConfigurationManager::class)->outputDirectory();
        $before = (string) file_get_contents($dir . '/pjsip_captain.conf');
        self::assertStringContainsString('[1001@acme.sip.example.com]', $before);

        /** @var FakeAmiClient $ami */
        $ami = static::getContainer()->get(FakeAmiClient::class);
        $ami->destroyedPjsip = [];

        $patched = $this->api('PATCH', '/api/v1/tenants/' . $t['tenant']['id'], [
            'sip_domain' => 'pbx.acme.test',
        ], [], $csrf);
        self::assertResponseIsSuccessful();
        self::assertSame('pbx.acme.test', $patched['tenant']['sip_domain']);
        $csrf = (string) $patched['csrf'];

        $devices = $this->api('GET', '/api/v1/devices');
        $endpoints = array_column($devices['devices'], 'endpoint');
        sort($endpoints);
        self::assertSame(['1001-2@pbx.acme.test', '1001@pbx.acme.test'], $endpoints);

        $retired = array_column($ami->destroyedPjsip, 'id');
        self::assertContains('1001@acme.sip.example.com', $retired);
        self::assertContains('1001-2@acme.sip.example.com', $retired);
        self::assertContains('1001_at_acme.sip.example.com-auth', $retired);

        $status = $this->api('GET', '/api/v1/asterisk/apply-status');
        self::assertTrue($status['status']['needs_apply']);

        $this->api('POST', '/api/v1/asterisk/apply', [], [], $csrf);
        self::assertResponseIsSuccessful();
        $after = (string) file_get_contents($dir . '/pjsip_captain.conf');
        self::assertStringContainsString('[1001@pbx.acme.test]', $after);
        self::assertStringContainsString('[1001-2@pbx.acme.test]', $after);
        self::assertStringContainsString('realm=pbx.acme.test', $after);
        self::assertStringNotContainsString('[1001@acme.sip.example.com]', $after);
    }

    public function testExtensionRewriteContactOffWritesNo(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $t = $this->api('POST', '/api/v1/tenants', ['name' => 'Nat', 'slug' => 'natco'], [], $csrf);
        $csrf = (string) $t['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $t['tenant']['id']], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];

        $created = $this->api('POST', '/api/v1/extensions', [
            'number' => '3101',
            'display_name' => 'Lan Phone',
            'rewrite_contact' => false,
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        self::assertFalse($created['extension']['device']['rewrite_contact'] ?? true);
        $csrf = (string) $created['csrf'];

        $applied = $this->api('POST', '/api/v1/asterisk/apply', [], [], $csrf);
        self::assertResponseIsSuccessful();
        $csrf = (string) $applied['csrf'];
        $dir = static::getContainer()->get(ConfigurationManager::class)->outputDirectory();
        $pjsip = (string) file_get_contents($dir . '/pjsip_captain.conf');
        self::assertStringContainsString('[3101@natco.sip.example.com]', $pjsip);
        self::assertStringContainsString('rewrite_contact=no', $pjsip);

        $patched = $this->api('PATCH', '/api/v1/extensions/' . $created['extension']['id'], [
            'rewrite_contact' => true,
        ], [], $csrf);
        self::assertResponseIsSuccessful();
        self::assertTrue($patched['extension']['device']['rewrite_contact'] ?? false);
        $csrf = (string) $patched['csrf'];
        $this->api('POST', '/api/v1/asterisk/apply', [], [], $csrf);
        self::assertResponseIsSuccessful();
        $after = (string) file_get_contents($dir . '/pjsip_captain.conf');
        self::assertStringContainsString('rewrite_contact=yes', $after);
        self::assertStringNotContainsString('rewrite_contact=no', $after);
    }
}
