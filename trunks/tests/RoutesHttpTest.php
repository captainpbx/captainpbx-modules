<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Trunks\Tests;

use CaptainPbx\CaptainCore\Asterisk\EndpointName;
use CaptainPbx\Tests\Support\ApiTestCase;

final class RoutesHttpTest extends ApiTestCase
{
    public function testTrunkAndInboundOutboundRoutesCompile(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $tenant = $this->api('POST', '/api/v1/tenants', ['name' => 'Carrier Lab', 'slug' => 'carrier-lab'], [], $csrf);
        $csrf = (string) $tenant['csrf'];
        $selected = $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tenant['tenant']['id']], [], $csrf);
        $csrf = (string) $selected['csrf'];

        $trunk = $this->api('POST', '/api/v1/trunks', [
            'name' => 'Primary carrier',
            'host' => 'sip.example.test',
            'auth_mode' => 'outbound',
            'username' => 'acct-100',
            'secret' => 'correct-horse-secret',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        self::assertNull($trunk['trunk']['secret']);
        self::assertTrue($trunk['trunk']['line']);
        $csrf = (string) $trunk['csrf'];

        $badProxy = $this->api('POST', '/api/v1/trunks', [
            'name' => 'Bad proxy',
            'host' => 'sip.example.test',
            'auth_mode' => 'outbound',
            'username' => 'acct-101',
            'secret' => 'correct-horse-secret',
            'outbound_proxy' => 'not a uri',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(422);
        self::assertContains('This value has the wrong format', $badProxy['fields']['outbound_proxy'] ?? []);

        $proxied = $this->api('POST', '/api/v1/trunks', [
            'name' => 'SBC carrier',
            'host' => 'rrd.example.test',
            'auth_mode' => 'outbound',
            'username' => '3000',
            'secret' => 'correct-horse-secret',
            'outbound_proxy' => '45.32.221.150',
            'outbound_proxy_hide' => true,
            'qualify_frequency' => 0,
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        self::assertSame('sip:45.32.221.150', $proxied['trunk']['outbound_proxy']);
        $csrf = (string) $proxied['csrf'];

        // A gateway that signs in here: no host needed, no REGISTER sent, inbound auth required.
        $noLogin = $this->api('POST', '/api/v1/trunks', ['name' => 'Gateway', 'registration' => 'receive', 'auth_mode' => 'none', 'match_hosts' => ['10.0.0.9']], [], $csrf);
        self::assertResponseStatusCodeSame(422);
        self::assertContains('A trunk that the provider registers to needs a username and password.', $noLogin['fields']['registration'] ?? []);
        $gateway = $this->api('POST', '/api/v1/trunks', [
            'name' => 'Gateway',
            'registration' => 'receive',
            'auth_mode' => 'outbound',
            'username' => 'gw-1',
            'secret' => 'correct-horse-gateway',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        self::assertSame('both', $gateway['trunk']['auth_mode']);
        $csrf = (string) $gateway['csrf'];

        $extension = $this->api('POST', '/api/v1/extensions', ['number' => '1001', 'display_name' => 'Alice'], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $extension['csrf'];

        $catalog = $this->api('GET', '/api/v1/destinations/catalog');
        $types = array_column($catalog['categories'], 'type');
        self::assertContains('extension', $types);
        self::assertContains('ivr', $types);
        self::assertContains('parking', $types);
        self::assertContains('page', $types);

        $inbound = $this->api('POST', '/api/v1/inbound-routes', [
            'name' => 'Main DID',
            'did' => '18005550100',
            'destination_type' => 'extension',
            'destination_id' => $extension['extension']['id'],
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $inbound['csrf'];

        $outbound = $this->api('POST', '/api/v1/outbound-routes', [
            'name' => 'Dial 9',
            'patterns' => [['match' => '9NXXXXXX', 'prefix_remove' => '9']],
            'trunk_ids' => [$trunk['trunk']['id']],
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $outbound['csrf'];
        // Same dial pattern, only for callers whose extension is 10XX: one dialplan entry, caller checked first.
        $boss = $this->api('POST', '/api/v1/outbound-routes', [
            'name' => 'Desks 10XX',
            'priority' => 1,
            'patterns' => [['match' => '9NXXXXXX', 'prefix_remove' => '9', 'match_cid' => '10XX', 'prepend' => '+1 ']],
            'trunk_ids' => [$trunk['trunk']['id']],
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        self::assertSame('10XX', $boss['route']['patterns'][0]['match_cid'] ?? null);
        self::assertSame('+1', $boss['route']['patterns'][0]['prepend'] ?? null);
        $csrf = (string) $boss['csrf'];
        $bad = $this->api('POST', '/api/v1/outbound-routes', [
            'name' => 'Bad caller',
            'patterns' => [['match' => '9NXXXXXX', 'match_cid' => 'not a number']],
            'trunk_ids' => [$trunk['trunk']['id']],
        ], [], $csrf);
        self::assertResponseStatusCodeSame(422);
        $csrf = (string) ($bad['csrf'] ?? $csrf);

        $this->api('POST', '/api/v1/asterisk/apply', [], [], $csrf);
        self::assertResponseIsSuccessful();
        $pjsip = (string) file_get_contents('/tmp/captain-asterisk-test/pjsip_trunks_captain.conf');
        $dialplan = (string) file_get_contents('/tmp/captain-asterisk-test/extensions_captain.conf');
        self::assertStringContainsString('type=auth', $pjsip);
        self::assertStringContainsString('type=registration', $pjsip);
        self::assertStringContainsString('line=yes', $pjsip);
        self::assertStringNotContainsString('line=no', $pjsip);
        self::assertStringContainsString('outbound_auth=', $pjsip);
        self::assertStringContainsString("contact=sip:45.32.221.150:5060\n", $pjsip);
        self::assertStringContainsString('expiration=3600', $pjsip);
        self::assertStringContainsString('retry_interval=60', $pjsip);
        self::assertStringContainsString('max_retries=10', $pjsip);
        self::assertStringContainsString('qualify_frequency=0', $pjsip);
        self::assertStringContainsString("type=aor\nmax_contacts=1\nremove_existing=yes\n", $pjsip);
        self::assertSame(2, substr_count($pjsip, 'type=registration'));
        self::assertStringContainsString('qualify_frequency=60', $pjsip);
        self::assertStringContainsString('qualify_timeout=3', $pjsip);
        self::assertSame(1, substr_count($pjsip, 'outbound_proxy=sip:45.32.221.150:5060'));
        self::assertStringNotContainsString('outbound_proxy="', $pjsip);
        self::assertStringNotContainsString(';lr', $pjsip);
        self::assertStringNotContainsString("outbound_proxy=45.32.221.150\n", $pjsip);
        self::assertStringContainsString('[tenant-carrier-lab-inbound]', $dialplan);
        self::assertStringContainsString('Goto(tenant-carrier-lab-extensions,1001,1)', $dialplan);
        self::assertStringContainsString('[tenant-carrier-lab-outbound]', $dialplan);
        self::assertSame(1, substr_count($dialplan, 'exten => _9NXXXXXX,1,NoOp(CaptainPBX outbound)'));
        self::assertStringContainsString('GotoIf($[${REGEX("^10[0-9][0-9]$" ${IF($["${CAPTAIN_EXTEN}" != ""]?${CAPTAIN_EXTEN}:${CALLERID(num)})})}]?:r1)', $dialplan);
        self::assertStringContainsString('same => n(r1),NoOp(Route Dial 9)', $dialplan);
    }

    public function testDisableAndDeleteTrunkStillApply(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $tenant = $this->api('POST', '/api/v1/tenants', ['name' => 'Two Trunks', 'slug' => 'two-trunks'], [], $csrf);
        $csrf = (string) $tenant['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tenant['tenant']['id']], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];

        $keep = $this->api('POST', '/api/v1/trunks', [
            'name' => 'Keep',
            'host' => 'keep.example.test',
            'auth_mode' => 'outbound',
            'username' => 'keep-user',
            'secret' => 'correct-horse-secret',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $keep['csrf'];
        $drop = $this->api('POST', '/api/v1/trunks', [
            'name' => 'Drop',
            'host' => 'drop.example.test',
            'auth_mode' => 'outbound',
            'username' => 'drop-user',
            'secret' => 'correct-horse-secret',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $drop['csrf'];

        $outbound = $this->api('POST', '/api/v1/outbound-routes', [
            'name' => 'Both trunks',
            'patterns' => [['match' => 'NXXXXXX']],
            'trunk_ids' => [$keep['trunk']['id'], $drop['trunk']['id']],
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $outbound['csrf'];

        $this->api('PATCH', '/api/v1/trunks/' . $drop['trunk']['id'], ['enabled' => false], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $this->api('POST', '/api/v1/asterisk/apply', [], [], $csrf);
        self::assertResponseIsSuccessful();
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $pjsip = (string) file_get_contents('/tmp/captain-asterisk-test/pjsip_trunks_captain.conf');
        $dialplan = (string) file_get_contents('/tmp/captain-asterisk-test/extensions_captain.conf');
        self::assertStringContainsString('keep.example.test', $pjsip);
        self::assertStringNotContainsString('drop.example.test', $pjsip);
        $keepEp = EndpointName::trunk('two-trunks', (string) $keep['trunk']['id']);
        $dropEp = EndpointName::trunk('two-trunks', (string) $drop['trunk']['id']);
        self::assertStringContainsString('Dial(PJSIP/${EXTEN}@' . $keepEp, $dialplan);
        self::assertStringNotContainsString($dropEp, $dialplan);

        $this->api('DELETE', '/api/v1/trunks/' . $drop['trunk']['id'], [], [], $csrf);
        self::assertResponseIsSuccessful();
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $this->api('POST', '/api/v1/asterisk/apply', [], [], $csrf);
        self::assertResponseIsSuccessful();
        $listed = $this->api('GET', '/api/v1/trunks');
        self::assertCount(1, $listed['trunks']);
        self::assertSame('Keep', $listed['trunks'][0]['name']);
    }

    public function testDeleteTrunkApplyDestroysLivePjsipAndReloadsModule(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $tenant = $this->api('POST', '/api/v1/tenants', ['name' => 'Gone Trunk', 'slug' => 'gone-trunk'], [], $csrf);
        $csrf = (string) $tenant['csrf'];
        $selected = $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tenant['tenant']['id']], [], $csrf);
        $csrf = (string) $selected['csrf'];

        $trunk = $this->api('POST', '/api/v1/trunks', [
            'name' => 'Carrier to drop',
            'host' => 'drop.example.test',
            'auth_mode' => 'outbound',
            'username' => 'drop-user',
            'secret' => 'correct-horse-secret',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $trunk['csrf'];
        $ep = EndpointName::trunk('gone-trunk', (string) $trunk['trunk']['id']);

        $this->api('POST', '/api/v1/asterisk/apply', [], [], $csrf);
        self::assertResponseIsSuccessful();
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $ami = static::getContainer()->get(\CaptainPbx\CaptainCore\Asterisk\FakeAmiClient::class);
        $ami->setEndpointState($ep, 'Unavailable');
        $ami->setOutboundRegistration($ep . '-reg', 'Registered', 'sip:drop.example.test', 'sip:drop-user@drop.example.test', $ep);
        $beforeModule = $ami->pjsipModuleReloadCalls;

        $this->api('DELETE', '/api/v1/trunks/' . $trunk['trunk']['id'], [], [], $csrf);
        self::assertResponseIsSuccessful();
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $this->api('POST', '/api/v1/asterisk/apply', [], [], $csrf);
        self::assertResponseIsSuccessful();

        self::assertGreaterThan($beforeModule, $ami->pjsipModuleReloadCalls);
        $destroyedEndpoints = [];
        foreach ($ami->destroyedPjsip as $obj) {
            if ($obj['type'] === 'endpoint') {
                $destroyedEndpoints[] = $obj['id'];
            }
        }
        self::assertContains($ep, $destroyedEndpoints);
        $pjsip = (string) file_get_contents('/tmp/captain-asterisk-test/pjsip_trunks_captain.conf');
        self::assertStringNotContainsString('[' . $ep . ']', $pjsip);
    }
}
