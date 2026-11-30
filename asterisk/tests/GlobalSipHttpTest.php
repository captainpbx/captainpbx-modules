<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Asterisk\Tests;

use CaptainPbx\Tests\Support\ApiTestCase;

final class GlobalSipHttpTest extends ApiTestCase
{
    public function testGlobalSipDefaultsAndRtpFragment(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) ($login['csrf'] ?? $this->csrfToken());

        $get = $this->api('GET', '/api/v1/asterisk/global-sip');
        self::assertResponseIsSuccessful();
        self::assertTrue($get['settings']['ice_support']);
        self::assertFalse($get['settings']['asterisk_stun']);
        self::assertSame('', $get['settings']['stun_addr']);
        self::assertSame('', $get['settings']['external_media_address']);
        self::assertSame(10000, $get['settings']['rtp_start']);
        self::assertSame(20000, $get['settings']['rtp_end']);
        self::assertSame(5060, $get['settings']['sip_udp_port']);
        self::assertSame(5061, $get['settings']['sip_tls_port']);
        self::assertSame('ip,username,anonymous,header,auth_username', $get['settings']['endpoint_identifier_order']);
        self::assertFalse($get['settings']['tls_ready']);
        self::assertFalse($get['settings']['turn_password_set']);
        self::assertArrayNotHasKey('turn_password', $get['settings']);
        self::assertArrayNotHasKey('turn_password_enc', $get['settings']);

        $this->api('POST', '/api/v1/asterisk/apply', [], [], $csrf);
        self::assertResponseIsSuccessful();
        $off = (string) file_get_contents('/tmp/captain-asterisk-test/rtp_captain.conf');
        self::assertStringContainsString('icesupport=yes', $off);
        self::assertStringContainsString('rtpstart=10000', $off);
        self::assertStringContainsString('rtpend=20000', $off);
        self::assertStringNotContainsString('stunaddr=', $off);
        self::assertStringNotContainsString('[general]', $off);
        $transports = (string) file_get_contents('/tmp/captain-asterisk-test/pjsip_transports_captain.conf');
        self::assertStringContainsString("[global]\ntype=global\n", $transports);
        self::assertMatchesRegularExpression('/^user_agent=CaptainPBX\/\d+\.\d+\.\d+$/m', $transports);
        self::assertStringContainsString('endpoint_identifier_order=ip,username,anonymous,header,auth_username', $transports);
        self::assertStringContainsString('[transport-ws]', $transports);
        self::assertStringContainsString('bind=127.0.0.1:8088', $transports);
        self::assertStringContainsString("protocol=udp\nbind=0.0.0.0:5060\nallow_reload=yes\n", $transports);
        self::assertStringContainsString("protocol=ws\nbind=127.0.0.1:8088\nallow_reload=no\n", $transports);
        self::assertStringNotContainsString('[transport-tls]', $transports);

        $saved = $this->api('PUT', '/api/v1/asterisk/global-sip', [
            'ice_support' => true,
            'asterisk_stun' => true,
            'stun_addr' => 'stun.example.com:3478',
            'turn_addr' => 'turn.example.com:3478',
            'turn_username' => 'webrtc',
            'turn_password' => 'turn-secret-value',
            'external_media_address' => '203.0.113.10',
            'external_signaling_address' => '203.0.113.11',
            'rtp_start' => 10000,
            'rtp_end' => 12000,
            'sip_udp_port' => 5060,
            'sip_tcp_port' => 5060,
            'endpoint_identifier_order' => 'username,ip,anonymous,header,auth_username',
        ], [], $csrf);
        self::assertResponseIsSuccessful();
        $csrf = (string) ($saved['csrf'] ?? $csrf);
        self::assertTrue($saved['settings']['ice_support']);
        self::assertTrue($saved['settings']['asterisk_stun']);
        self::assertSame('stun.example.com:3478', $saved['settings']['stun_addr']);
        self::assertSame('203.0.113.10', $saved['settings']['external_media_address']);
        self::assertSame('203.0.113.11', $saved['settings']['external_signaling_address']);
        self::assertSame('username,ip,anonymous,header,auth_username', $saved['settings']['endpoint_identifier_order']);
        self::assertSame(10000, $saved['settings']['rtp_start']);
        self::assertSame(12000, $saved['settings']['rtp_end']);
        self::assertTrue($saved['settings']['turn_password_set']);
        self::assertArrayNotHasKey('turn_password', $saved['settings']);
        $body = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('turn-secret-value', $body);

        $dataRoot = getenv('CAPTAIN_DATADIR') ?: '/var/lib/captainpbx';
        $rtpDesired = rtrim($dataRoot, '/') . '/captainshield/desired/rtp.json';
        self::assertFileExists($rtpDesired);
        $rtpJson = json_decode((string) file_get_contents($rtpDesired), true);
        self::assertIsArray($rtpJson);
        self::assertSame(10000, $rtpJson['start']);
        self::assertSame(12000, $rtpJson['end']);
        self::assertTrue($rtpJson['always_open']);

        $this->api('POST', '/api/v1/asterisk/apply', [], [], $csrf);
        self::assertResponseIsSuccessful();
        $conf = (string) file_get_contents('/tmp/captain-asterisk-test/rtp_captain.conf');
        self::assertStringContainsString('icesupport=yes', $conf);
        self::assertStringContainsString('rtpstart=10000', $conf);
        self::assertStringContainsString('rtpend=12000', $conf);
        self::assertStringContainsString('stunaddr=stun.example.com:3478', $conf);
        self::assertStringContainsString('turnaddr=turn.example.com:3478', $conf);
        self::assertStringContainsString('turnusername=webrtc', $conf);
        self::assertStringContainsString('turnpassword=turn-secret-value', $conf);
        // Must be bare keys for #tryinclude inside rtp.conf [general].
        self::assertStringNotContainsString('[general]', $conf);
        $transportsOn = (string) file_get_contents('/tmp/captain-asterisk-test/pjsip_transports_captain.conf');
        self::assertStringContainsString('external_media_address=203.0.113.10', $transportsOn);
        self::assertStringContainsString('external_signaling_address=203.0.113.11', $transportsOn);
        self::assertStringContainsString('endpoint_identifier_order=username,ip,anonymous,header,auth_username', $transportsOn);
        self::assertStringNotContainsString('[transport-tls]', $transportsOn);

        $certDir = sys_get_temp_dir() . '/captain-tls-test-' . getmypid();
        mkdir($certDir, 0700, true);
        $cert = $certDir . '/fullchain.pem';
        $key = $certDir . '/privkey.pem';
        file_put_contents($cert, "-----BEGIN CERTIFICATE-----\nTEST\n-----END CERTIFICATE-----\n");
        file_put_contents($key, "-----BEGIN PRIVATE KEY-----\nTEST\n-----END PRIVATE KEY-----\n");

        $tlsSaved = $this->api('PUT', '/api/v1/asterisk/global-sip', [
            'sip_tls_port' => 5061,
            'tls_cert_file' => $cert,
            'tls_privkey_file' => $key,
        ], [], $csrf);
        self::assertResponseIsSuccessful();
        $csrf = (string) ($tlsSaved['csrf'] ?? $csrf);
        self::assertTrue($tlsSaved['settings']['tls_ready']);
        self::assertSame($cert, $tlsSaved['settings']['tls_cert_file']);
        self::assertSame(5061, $tlsSaved['settings']['sip_tls_port']);

        $this->api('POST', '/api/v1/asterisk/apply', [], [], $csrf);
        self::assertResponseIsSuccessful();
        $transportsTls = (string) file_get_contents('/tmp/captain-asterisk-test/pjsip_transports_captain.conf');
        self::assertStringContainsString('[transport-tls]', $transportsTls);
        self::assertStringContainsString('protocol=tls', $transportsTls);
        self::assertStringContainsString('bind=0.0.0.0:5061', $transportsTls);
        self::assertStringContainsString('cert_file=' . $cert, $transportsTls);
        self::assertStringContainsString('priv_key_file=' . $key, $transportsTls);

        @unlink($cert);
        @unlink($key);
        @rmdir($certDir);
    }

    public function testRejectsInvalidExternalMediaAddress(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) ($login['csrf'] ?? $this->csrfToken());

        $this->api('PUT', '/api/v1/asterisk/global-sip', [
            'external_media_address' => 'not-an-ip',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(422);
    }

    public function testRejectsInvalidStunAddr(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) ($login['csrf'] ?? $this->csrfToken());

        $this->api('PUT', '/api/v1/asterisk/global-sip', [
            'stun_addr' => 'bad host with spaces',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(422);
    }

    public function testRejectsInvalidEndpointIdentifierOrder(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) ($login['csrf'] ?? $this->csrfToken());

        $this->api('PUT', '/api/v1/asterisk/global-sip', [
            'endpoint_identifier_order' => 'ip,not-a-method',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(422);
    }

    public function testIdentifierOrderChangeReloadsPjsipModule(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) ($login['csrf'] ?? $this->csrfToken());

        $this->api('POST', '/api/v1/asterisk/apply', [], [], $csrf);
        self::assertResponseIsSuccessful();
        $ami = static::getContainer()->get(\CaptainPbx\CaptainCore\Asterisk\FakeAmiClient::class);
        $before = $ami->pjsipModuleReloadCalls;

        $saved = $this->api('PUT', '/api/v1/asterisk/global-sip', [
            'endpoint_identifier_order' => 'username,ip,anonymous,header,auth_username',
        ], [], $csrf);
        self::assertResponseIsSuccessful();
        $csrf = (string) ($saved['csrf'] ?? $csrf);

        $this->api('POST', '/api/v1/asterisk/apply', [], [], $csrf);
        self::assertResponseIsSuccessful();
        self::assertGreaterThan($before, $ami->pjsipModuleReloadCalls);
        $transports = (string) file_get_contents('/tmp/captain-asterisk-test/pjsip_transports_captain.conf');
        self::assertStringContainsString('endpoint_identifier_order=username,ip,anonymous,header,auth_username', $transports);
    }
}
