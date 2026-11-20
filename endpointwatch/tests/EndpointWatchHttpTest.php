<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\EndpointWatch\Tests;

use CaptainPbx\CaptainCore\Asterisk\EndpointName;
use CaptainPbx\CaptainCore\Asterisk\FakeAmiClient;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\Tests\Support\ApiTestCase;

final class EndpointWatchHttpTest extends ApiTestCase
{
    public function testAlertSettingsAreTenantIsolated(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $a = $this->api('POST', '/api/v1/tenants', ['name' => 'A', 'slug' => 'ten-a'], [], $csrf);
        $csrf = (string) $a['csrf'];
        $b = $this->api('POST', '/api/v1/tenants', ['name' => 'B', 'slug' => 'ten-b'], [], $csrf);
        $csrf = (string) $b['csrf'];

        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $a['tenant']['id']], [], $csrf);
        $put = $this->api('PUT', '/api/v1/endpointwatch/alert-settings', [
            'settings' => [
                'rtt_warn_ms' => 321,
                'reg_drop_percent' => 33,
                'geoip_enabled' => true,
            ],
        ], [], $this->csrfToken());
        self::assertSame(321, $put['settings']['rtt_warn_ms'] ?? null);
        self::assertSame(33, $put['settings']['reg_drop_percent'] ?? null);
        // GeoIP alert options are retired; country blocking is the firewall.
        self::assertFalse($put['settings']['geoip_enabled'] ?? true);

        $getA = $this->api('GET', '/api/v1/endpointwatch/alert-settings');
        self::assertSame(321, $getA['settings']['rtt_warn_ms'] ?? null);

        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $b['tenant']['id']], [], $this->csrfToken());
        $getB = $this->api('GET', '/api/v1/endpointwatch/alert-settings');
        self::assertSame(500, $getB['settings']['rtt_warn_ms'] ?? null);
        self::assertSame(20, $getB['settings']['reg_drop_percent'] ?? null);
    }

    public function testSnapshotReturnsStructureWithoutAmi(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $tenant = $this->api('POST', '/api/v1/tenants', ['name' => 'Acme', 'slug' => 'acme'], [], $csrf);
        $csrf = (string) $tenant['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tenant['tenant']['id']], [], $csrf);

        $body = $this->api('GET', '/api/v1/endpointwatch/monitor/snapshot');
        self::assertArrayHasKey('snapshot', $body);
        $snap = $body['snapshot'];
        self::assertTrue($snap['cached'] ?? false);
        self::assertArrayHasKey('generated_at', $snap);
        self::assertArrayHasKey('endpoints', $snap);
        self::assertArrayHasKey('trunks', $snap);
        self::assertIsArray($snap['endpoints']);
        self::assertIsArray($snap['trunks']['items'] ?? null);
        self::assertSame(0, $snap['total'] ?? null);
        self::assertSame(0, $snap['online'] ?? null);
        self::assertArrayHasKey('geoip', $snap);
        self::assertFalse($snap['geoip']['ready'] ?? true);

        $summary = $this->api('GET', '/api/v1/endpointwatch/monitor/summary');
        self::assertSame(0, $summary['summary']['total'] ?? null);

        $hist = $this->api('GET', '/api/v1/endpointwatch/monitor/history?range=24h');
        self::assertIsArray($hist['history'] ?? null);
        self::assertIsArray($hist['trunks'] ?? null);
    }

    public function testSnapshotListsOneRowPerExtensionIncludingOffline(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $tenant = $this->api('POST', '/api/v1/tenants', ['name' => 'Acme', 'slug' => 'acme'], [], $csrf);
        $csrf = (string) $tenant['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tenant['tenant']['id']], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];

        $extA = $this->api('POST', '/api/v1/extensions', ['number' => '1001', 'display_name' => 'Alice'], [], $csrf);
        $csrf = (string) $extA['csrf'];
        $this->api('POST', '/api/v1/devices', [
            'extension_id' => $extA['extension']['id'],
            'type' => 'softphone',
            'label' => 'Alice softphone',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];

        $extB = $this->api('POST', '/api/v1/extensions', ['number' => '1002', 'display_name' => 'Bob'], [], $csrf);
        self::assertResponseStatusCodeSame(201);

        $body = $this->api('GET', '/api/v1/endpointwatch/monitor/snapshot');
        $rows = $body['snapshot']['endpoints'] ?? null;
        self::assertIsArray($rows);
        self::assertCount(2, $rows);
        self::assertSame(2, $body['snapshot']['total'] ?? null);

        $byNumber = [];
        foreach ($rows as $row) {
            $byNumber[(string) ($row['number'] ?? '')] = $row;
        }
        self::assertArrayHasKey('1001', $byNumber);
        self::assertArrayHasKey('1002', $byNumber);

        $alice = $byNumber['1001'];
        self::assertSame($extA['extension']['id'], $alice['id'] ?? null);
        self::assertSame($extA['extension']['id'], $alice['extension_id'] ?? null);
        self::assertGreaterThanOrEqual(2, count($alice['instances'] ?? []));

        $bob = $byNumber['1002'];
        self::assertSame($extB['extension']['id'], $bob['id'] ?? null);
        self::assertSame('offline', $bob['status'] ?? null);
    }

    public function testCachedSnapshotKeepsRttAndLocation(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $tenant = $this->api('POST', '/api/v1/tenants', ['name' => 'Acme', 'slug' => 'acme-rtt'], [], $csrf);
        $csrf = (string) $tenant['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tenant['tenant']['id']], [], $csrf);
        $csrf = $this->csrfToken();

        $ext = $this->api('POST', '/api/v1/extensions', ['number' => '1001', 'display_name' => 'Alice'], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) ($ext['csrf'] ?? $csrf);
        $extId = (string) $ext['extension']['id'];

        $devices = $this->api('GET', '/api/v1/devices');
        $endpointId = '';
        foreach ($devices['devices'] ?? [] as $device) {
            if ((string) ($device['extension_id'] ?? '') === $extId) {
                $endpointId = (string) ($device['endpoint'] ?? $device['endpoint_id'] ?? '');
                break;
            }
        }
        self::assertNotSame('', $endpointId);

        $ami = static::getContainer()->get(FakeAmiClient::class);
        $ami->setRegistered($endpointId, true);
        $ami->contacts = [
            $endpointId => [
                'device_ip' => '203.0.113.40',
                'network_ip' => '203.0.113.40',
                'device_ips' => ['203.0.113.40'],
                'network_ips' => ['203.0.113.40'],
                'user_agent' => 'TestPhone/1.0',
                'user_agents' => ['TestPhone/1.0'],
                'rtt_ms' => 42,
                'contact_count' => 1,
                'max_contacts' => 1,
                'items' => [[
                    'device_ip' => '203.0.113.40',
                    'network_ip' => '203.0.113.40',
                    'rtt_ms' => 42,
                    'user_agent' => 'TestPhone/1.0',
                ]],
            ],
        ];

        $live = $this->api('POST', '/api/v1/endpointwatch/refresh', ['range' => '24h'], [], $this->csrfToken());
        $liveRow = $this->endpointByNumber($live['snapshot']['endpoints'] ?? [], '1001');
        self::assertSame(42, $liveRow['rtt_ms'] ?? null);
        self::assertSame('203.0.113.40', $liveRow['device_ip'] ?? null);

        $ami->contacts = [];
        $cached = $this->api('GET', '/api/v1/endpointwatch/monitor/snapshot');
        $row = $this->endpointByNumber($cached['snapshot']['endpoints'] ?? [], '1001');
        self::assertSame('online', $row['status'] ?? null);
        self::assertSame(42, $row['rtt_ms'] ?? null);
        self::assertSame('203.0.113.40', $row['device_ip'] ?? null);
        self::assertSame('203.0.113.40', $row['network_ip'] ?? null);
        $geo = is_array($row['geo'] ?? null) ? $row['geo'] : [];
        self::assertSame('203.0.113.40', $geo['ip'] ?? $row['device_ip'] ?? null);
    }

    public function testActiveAlertsStayInsideSelectedTenant(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $a = $this->api('POST', '/api/v1/tenants', ['name' => 'A', 'slug' => 'ten-a'], [], $csrf);
        $csrf = (string) $a['csrf'];
        $b = $this->api('POST', '/api/v1/tenants', ['name' => 'B', 'slug' => 'ten-b'], [], $csrf);
        $csrf = (string) $b['csrf'];

        $factory = static::getContainer()->get(RecordsFactory::class);
        $ctxA = TenantContext::forTenant((string) $a['tenant']['id']);
        $factory->tenant('endpointwatch_alerts_active', $ctxA)->insert([
            'alert_key' => 'reg_drop',
            'severity' => 'warn',
            'title' => 'Endpoint registration drop',
            'message' => 'Tenant A only',
            'category' => 'endpoints',
            'since' => time() - 120,
            'active_since' => time() - 60,
            'meta_json' => null,
        ]);

        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $a['tenant']['id']], [], $csrf);
        $alertsA = $this->api('GET', '/api/v1/endpointwatch/alerts');
        self::assertCount(1, $alertsA['alerts'] ?? []);
        self::assertSame('reg_drop', $alertsA['alerts'][0]['alert_key'] ?? null);

        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $b['tenant']['id']], [], $this->csrfToken());
        $alertsB = $this->api('GET', '/api/v1/endpointwatch/alerts');
        self::assertSame([], $alertsB['alerts'] ?? null);
    }

    public function testTrunkLiveIgnoresOtherTenantChannels(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $a = $this->api('POST', '/api/v1/tenants', ['name' => 'A', 'slug' => 'ten-a'], [], $csrf);
        $csrf = (string) $a['csrf'];
        $b = $this->api('POST', '/api/v1/tenants', ['name' => 'B', 'slug' => 'ten-b'], [], $csrf);
        $csrf = (string) $b['csrf'];

        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $a['tenant']['id']], [], $csrf);
        $csrf = $this->csrfToken();
        $trunkA = $this->api('POST', '/api/v1/trunks', [
            'name' => 'Carrier A',
            'host' => 'sip-a.example.test',
            'auth_mode' => 'outbound',
            'username' => 'acct-a',
            'secret' => 'correct-horse-secret',
            'max_channels' => 4,
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $trunkA['csrf'];
        $idA = (string) $trunkA['trunk']['id'];

        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $b['tenant']['id']], [], $csrf);
        $csrf = $this->csrfToken();
        $trunkB = $this->api('POST', '/api/v1/trunks', [
            'name' => 'Carrier B',
            'host' => 'sip-b.example.test',
            'auth_mode' => 'outbound',
            'username' => 'acct-b',
            'secret' => 'correct-horse-secret',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $idB = (string) $trunkB['trunk']['id'];

        $epA = EndpointName::trunk('ten-a', $idA);
        $epB = EndpointName::trunk('ten-b', $idB);
        $ami = static::getContainer()->get(FakeAmiClient::class);
        $ami->coreChannels = [
            [
                'channel' => 'PJSIP/' . $epA . '-00abcdef',
                'state' => 'Up',
                'caller_number' => '15551234567',
                'connected_number' => '1001',
                'context' => EndpointName::fromPstn('ten-a'),
                'duration' => 12,
            ],
            [
                'channel' => 'PJSIP/' . $epB . '-00fedcba',
                'state' => 'Ring',
                'caller_number' => '1002',
                'connected_number' => '18005550199',
                'context' => 'tenant-ten-b-from-internal',
                'duration' => 3,
            ],
        ];

        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $a['tenant']['id']], [], $this->csrfToken());
        $liveA = $this->api('GET', '/api/v1/endpointwatch/trunks/live');
        self::assertSame(1, $liveA['overall']['current'] ?? null);
        self::assertSame(1, $liveA['overall']['inbound'] ?? null);
        self::assertSame(0, $liveA['overall']['outbound'] ?? null);
        $rowA = $this->trunkById($liveA['trunks'] ?? [], $idA);
        self::assertSame(1, $rowA['current'] ?? null);
        self::assertSame(25, $rowA['utilization'] ?? null);

        $cached = $this->api('GET', '/api/v1/endpointwatch/monitor/snapshot');
        self::assertTrue($cached['snapshot']['cached'] ?? false);

        $refreshed = $this->api('POST', '/api/v1/endpointwatch/refresh', ['range' => '24h'], [], $this->csrfToken());
        self::assertSame(1, $refreshed['snapshot']['trunks']['overall']['current'] ?? null);
        $summary = $this->api('GET', '/api/v1/endpointwatch/monitor/summary');
        self::assertSame(1, $summary['summary']['trunks_on_a_call'] ?? $refreshed['snapshot']['trunks']['overall']['current'] ?? null);

        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $b['tenant']['id']], [], $this->csrfToken());
        $liveB = $this->api('GET', '/api/v1/endpointwatch/trunks/live');
        self::assertSame(1, $liveB['overall']['current'] ?? null);
        self::assertSame(0, $liveB['overall']['inbound'] ?? null);
        self::assertSame(1, $liveB['overall']['outbound'] ?? null);

        $ami->coreChannels = [];
    }

    public function testTrunkRegistrationHistoryRecordsStateChanges(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $tenant = $this->api('POST', '/api/v1/tenants', ['name' => 'Reg Lab', 'slug' => 'reg-lab'], [], $csrf);
        $csrf = (string) $tenant['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tenant['tenant']['id']], [], $csrf);
        $csrf = $this->csrfToken();
        $trunk = $this->api('POST', '/api/v1/trunks', [
            'name' => 'Register carrier',
            'host' => 'sip.example.test',
            'auth_mode' => 'outbound',
            'username' => '3000',
            'secret' => 'correct-horse-secret',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $id = (string) $trunk['trunk']['id'];
        $reg = EndpointName::trunkRegistration('reg-lab', $id);
        $ami = static::getContainer()->get(FakeAmiClient::class);
        $ami->setOutboundRegistration($reg, 'Registered', 'sip:sip.example.test:5060');

        $up = $this->api('POST', '/api/v1/endpointwatch/refresh', ['range' => '24h'], [], $this->csrfToken());
        $row = $this->trunkById($up['snapshot']['trunks']['items'] ?? [], $id);
        self::assertTrue($row['sends_register'] ?? false);
        self::assertSame('registered', $row['reg_status'] ?? null);
        self::assertSame('online', $row['status'] ?? null);

        $ami->setOutboundRegistration($reg, 'Unregistered', 'sip:sip.example.test:5060');
        $down = $this->api('POST', '/api/v1/endpointwatch/refresh', ['range' => '24h'], [], $this->csrfToken());
        $row = $this->trunkById($down['snapshot']['trunks']['items'] ?? [], $id);
        self::assertSame('unregistered', $row['reg_status'] ?? null);
        self::assertSame('offline', $row['status'] ?? null);

        $detail = $this->api('GET', '/api/v1/endpointwatch/trunks/' . $id . '/history?range=24h');
        self::assertTrue($detail['registration']['sends'] ?? false);
        $events = $detail['registration']['events'] ?? [];
        self::assertGreaterThanOrEqual(2, count($events));
        self::assertSame('unreg', $events[0]['event'] ?? null);
        self::assertSame('reg', $events[1]['event'] ?? null);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array<string, mixed>
     */
    private function endpointByNumber(array $rows, string $number): array
    {
        foreach ($rows as $row) {
            if ((string) ($row['number'] ?? '') === $number) {
                return $row;
            }
        }
        self::fail('missing extension ' . $number);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array<string, mixed>
     */
    private function trunkById(array $rows, string $id): array
    {
        foreach ($rows as $row) {
            if ((string) ($row['id'] ?? '') === $id) {
                return $row;
            }
        }
        self::fail('missing trunk ' . $id);
    }
}
