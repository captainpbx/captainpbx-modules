<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Extensions\Tests;

use CaptainPbx\CaptainCore\Config\ConfigurationManager;
use CaptainPbx\Tests\Support\ApiTestCase;

final class PjsipGenerateTest extends ApiTestCase
{
    public function testApplyWritesTenantQualifiedPjsip(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $t = $this->api('POST', '/api/v1/tenants', ['name' => 'Demo', 'slug' => 'demo'], [], $csrf);
        $tid = (string) $t['tenant']['id'];
        $csrf = (string) $t['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $t['tenant']['id']], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        // Voicemail is off by default; Alice has a mailbox so her endpoint gets message-waiting.
        $this->api('POST', '/api/v1/extensions', ['number' => '1001', 'display_name' => 'Alice', 'vm_enabled' => true], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $this->api('POST', '/api/v1/extensions', ['number' => '1002', 'display_name' => 'Bob'], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];

        $apply = $this->api('POST', '/api/v1/asterisk/apply', [], [], $csrf);
        self::assertResponseIsSuccessful();
        self::assertSame('applied', $apply['status']);
        $dir = static::getContainer()->get(ConfigurationManager::class)->outputDirectory();
        $pjsip = (string) file_get_contents($dir . '/pjsip_captain.conf');
        self::assertStringContainsString('[1001@demo.sip.example.com]', $pjsip);
        self::assertStringContainsString('[1002@demo.sip.example.com]', $pjsip);
        self::assertStringContainsString('context=tenant-demo-from-internal', $pjsip);
        self::assertStringContainsString("username=1001\n", $pjsip);
        self::assertStringContainsString("username=1002\n", $pjsip);
        self::assertStringContainsString('realm=demo.sip.example.com', $pjsip);
        self::assertStringContainsString('from_domain=demo.sip.example.com', $pjsip);
        self::assertStringContainsString('callerid="Alice" <1001>', $pjsip);
        self::assertDoesNotMatchRegularExpression('/^\[1001\]$/m', $pjsip);
        self::assertStringNotContainsString('username=demo-1001-1', $pjsip);
        self::assertStringContainsString('[1001_at_demo.sip.example.com-auth]', $pjsip);
        self::assertStringContainsString('set_var=CHANNEL(accountcode)=' . $tid, $pjsip);
        self::assertStringContainsString('named_call_group=t-demo', $pjsip);
        self::assertStringContainsString('named_pickup_group=t-demo', $pjsip);
        self::assertStringContainsString('device_state_busy_at=1', $pjsip);
        self::assertStringContainsString('notify_early_inuse_ringing=yes', $pjsip);
        self::assertStringContainsString('allow_transfer=yes', $pjsip);
        self::assertStringContainsString('refer_blind_progress=yes', $pjsip);
        self::assertStringContainsString('moh_passthrough=no', $pjsip);
        self::assertStringContainsString('set_var=__TRANSFER_CONTEXT=tenant-demo-transfer', $pjsip);
        self::assertStringContainsString('set_var=__CAPTAIN_EXTEN=1001', $pjsip);
        self::assertStringContainsString('direct_media=no', $pjsip);
        self::assertStringContainsString('mwi_subscribe_replaces_unsolicited=yes', $pjsip);
    }

    public function testApplyHonorsDeskPhoneDirectMediaYes(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $t = $this->api('POST', '/api/v1/tenants', ['name' => 'MediaYes', 'slug' => 'mediayes'], [], $csrf);
        $csrf = (string) $t['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $t['tenant']['id']], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $ext = $this->api('POST', '/api/v1/extensions', [
            'number' => '1001',
            'display_name' => 'Alice',
            'direct_media' => true,
        ], [], $csrf);
        $csrf = (string) $ext['csrf'];
        $this->api('POST', '/api/v1/asterisk/apply', [], [], $csrf);
        self::assertResponseIsSuccessful();
        $dir = static::getContainer()->get(ConfigurationManager::class)->outputDirectory();
        $pjsip = (string) file_get_contents($dir . '/pjsip_captain.conf');
        self::assertStringContainsString('direct_media=yes', $pjsip);
        self::assertStringNotContainsString('webrtc=yes', $pjsip);
    }

    public function testWebrtcCompileKeepsDirectMediaNo(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $t = $this->api('POST', '/api/v1/tenants', ['name' => 'RtcNo', 'slug' => 'rtcno'], [], $csrf);
        $csrf = (string) $t['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $t['tenant']['id']], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $ext = $this->api('POST', '/api/v1/extensions', [
            'number' => '1001',
            'display_name' => 'Web',
            'device_type' => 'webrtc',
            'direct_media' => true,
            'transport' => 'wss',
        ], [], $csrf);
        $csrf = (string) $ext['csrf'];
        $this->api('POST', '/api/v1/asterisk/apply', [], [], $csrf);
        self::assertResponseIsSuccessful();
        $dir = static::getContainer()->get(ConfigurationManager::class)->outputDirectory();
        $pjsip = (string) file_get_contents($dir . '/pjsip_captain.conf');
        self::assertStringContainsString('webrtc=yes', $pjsip);
        self::assertStringContainsString('rtp_keepalive=1', $pjsip);
        self::assertStringContainsString('direct_media=no', $pjsip);
        self::assertStringNotContainsString('direct_media=yes', $pjsip);
        self::assertFalse($ext['extension']['device']['direct_media']);
    }

    public function testApplyUsesExtensionCallAndPickupGroups(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $t = $this->api('POST', '/api/v1/tenants', ['name' => 'Groups', 'slug' => 'grp'], [], $csrf);
        $csrf = (string) $t['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $t['tenant']['id']], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $ext = $this->api('POST', '/api/v1/extensions', [
            'number' => '1001',
            'display_name' => 'Sales',
        ], [], $csrf);
        $csrf = (string) $ext['csrf'];
        $this->api('PATCH', '/api/v1/extensions/' . $ext['extension']['id'], [
            'call_group' => 'sales',
            'pickup_group' => 'sales',
        ], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $this->api('POST', '/api/v1/asterisk/apply', [], [], $csrf);
        self::assertResponseIsSuccessful();
        $dir = static::getContainer()->get(ConfigurationManager::class)->outputDirectory();
        $pjsip = (string) file_get_contents($dir . '/pjsip_captain.conf');
        self::assertStringContainsString('named_call_group=sales', $pjsip);
        self::assertStringContainsString('named_pickup_group=sales', $pjsip);
        self::assertStringNotContainsString('named_call_group=t-grp', $pjsip);
    }
}
