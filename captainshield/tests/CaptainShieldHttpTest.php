<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainShield\Tests;

use CaptainPbx\Tests\Support\ApiTestCase;

final class CaptainShieldHttpTest extends ApiTestCase
{
    public function testPortsSaveRejectsForbiddenAndKeepsExtraSip(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];

        $status = $this->api('GET', '/api/v1/captainshield/status');
        self::assertResponseIsSuccessful();
        self::assertSame(22, $status['firewall']['listen_ports']['ssh']);
        self::assertSame(5060, $status['firewall']['listen_ports']['sip_udp']);

        $bad = $this->api('PUT', '/api/v1/captainshield/ports', [
            'ssh' => 22,
            'http' => 80,
            'https' => 8088,
            'sip_udp' => 5060,
            'sip_tcp' => 5060,
            'sip_tls' => 5061,
            'extra' => [],
        ], [], $csrf);
        self::assertResponseStatusCodeSame(409);

        $csrf = (string) ($bad['csrf'] ?? $csrf);
        $saved = $this->api('PUT', '/api/v1/captainshield/ports', [
            'ssh' => 22,
            'http' => 80,
            'https' => 443,
            'sip_udp' => 5060,
            'sip_tcp' => 5060,
            'sip_tls' => 5061,
            'extra' => [
                [
                    'label' => 'Alt SIP',
                    'proto' => 'udp',
                    'port' => 5065,
                    'group' => 'sip',
                ],
                [
                    'label' => 'Custom UDP',
                    'proto' => 'udp',
                    'port' => 5070,
                    'group' => 'sip',
                    'bind' => 'none',
                ],
            ],
        ], [], $csrf);
        self::assertResponseIsSuccessful();
        $csrf = (string) ($saved['csrf'] ?? $csrf);
        self::assertSame(5065, $saved['firewall']['listen_ports']['extra'][0]['port']);
        self::assertSame('sip', $saved['firewall']['listen_ports']['extra'][0]['group']);
        self::assertSame('none', $saved['firewall']['listen_ports']['extra'][1]['bind']);

        $this->api('POST', '/api/v1/asterisk/apply', [], [], $csrf);
        self::assertResponseIsSuccessful();
        $transports = (string) file_get_contents('/tmp/captain-asterisk-test/pjsip_transports_captain.conf');
        self::assertStringContainsString('[transport-udp-5065]', $transports);
        self::assertStringContainsString("protocol=udp\nbind=0.0.0.0:5065\n", $transports);
        self::assertStringNotContainsString('[transport-udp-5070]', $transports);
    }

    public function testReapplyDoesNotReturnServerErrorInTestEnv(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];

        $applied = $this->api('POST', '/api/v1/captainshield/apply', [
            'have_console' => true,
        ], [], $csrf);
        self::assertResponseIsSuccessful();
        self::assertArrayNotHasKey('error', $applied);
        self::assertIsArray($applied['firewall'] ?? null);
    }
}
