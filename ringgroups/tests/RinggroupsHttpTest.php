<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Ringgroups\Tests;

use CaptainPbx\Tests\Support\ApiTestCase;

final class RinggroupsHttpTest extends ApiTestCase
{
    public function testCreateCatalogAndDialplan(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) ($login['csrf'] ?? $this->csrfToken());
        $tenant = $this->api('POST', '/api/v1/tenants', ['name' => 'RG Lab', 'slug' => 'rg-lab'], [], $csrf);
        $csrf = (string) $tenant['csrf'];
        $selected = $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tenant['tenant']['id']], [], $csrf);
        $csrf = (string) $selected['csrf'];

        $e1 = $this->api('POST', '/api/v1/extensions', ['number' => '1001', 'display_name' => 'Alice'], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $e1['csrf'];
        $e2 = $this->api('POST', '/api/v1/extensions', ['number' => '1002', 'display_name' => 'Bob'], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $e2['csrf'];

        $list = $this->api('GET', '/api/v1/ringgroups');
        self::assertResponseIsSuccessful();
        $strategyIds = array_column($list['strategies'] ?? [], 'id');
        self::assertContains('ringall', $strategyIds);
        self::assertNotContains('ringall-prim', $strategyIds);
        self::assertNotContains('hunt-prim', $strategyIds);
        self::assertNotContains('memoryhunt-prim', $strategyIds);
        self::assertContains('firstavailable', $strategyIds);
        self::assertArrayHasKey('recording_modes', $list);
        self::assertArrayHasKey('moh_classes', $list);
        self::assertArrayHasKey('prompts', $list);

        $created = $this->api('POST', '/api/v1/ringgroups', [
            'name' => 'Sales',
            'extension' => '600',
            'strategy' => 'ringall',
            'ring_time' => 25,
            'skip_busy' => false,
            'cid_prefix' => 'Sales:',
            'recording' => 'always',
            'alert_info' => 'info=ring2',
            'member_ids' => [
                (string) $e1['extension']['id'],
                (string) $e2['extension']['id'],
            ],
            'destination_type' => 'hangup',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $created['csrf'];
        self::assertSame('600', $created['ringgroup']['extension'] ?? null);
        self::assertSame('always', $created['ringgroup']['recording'] ?? null);
        self::assertCount(2, $created['ringgroup']['members'] ?? []);

        $one = $this->api('GET', '/api/v1/ringgroups/' . (string) $created['ringgroup']['id']);
        self::assertResponseIsSuccessful();
        self::assertSame('Sales', $one['ringgroup']['name'] ?? null);

        $this->api('POST', '/api/v1/ringgroups', [
            'name' => 'Dup',
            'extension' => '1001',
            'strategy' => 'hunt',
            'member_ids' => [(string) $e1['extension']['id']],
            'destination_type' => 'hangup',
        ], [], $csrf);
        self::assertFalse($this->client->getResponse()->isSuccessful());
        $dupBody = json_decode((string) $this->client->getResponse()->getContent(), true);
        if (is_array($dupBody) && isset($dupBody['csrf'])) {
            $csrf = (string) $dupBody['csrf'];
        }

        $hunt = $this->api('POST', '/api/v1/ringgroups', [
            'name' => 'Support',
            'extension' => '601',
            'strategy' => 'firstavailable',
            'ring_time' => 15,
            'recording' => 'never',
            'member_ids' => [
                (string) $e1['extension']['id'],
                (string) $e2['extension']['id'],
            ],
            'destination_type' => 'hangup',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $hunt['csrf'];

        $catalog = $this->api('GET', '/api/v1/destinations/catalog');
        self::assertContains('ringgroup', array_column($catalog['categories'] ?? [], 'type'));

        $this->api('POST', '/api/v1/asterisk/apply', [], [], $csrf);
        self::assertResponseIsSuccessful();
        $dialplan = (string) file_get_contents('/tmp/captain-asterisk-test/extensions_captain.conf');
        self::assertStringContainsString('[tenant-rg-lab-ringgroups]', $dialplan);
        self::assertStringContainsString('exten => 600,1,', $dialplan);
        self::assertStringContainsString('UserEvent(CaptainCallStep,Kind: ringgroup', $dialplan);
        self::assertStringContainsString('include => tenant-rg-lab-ringgroups', $dialplan);
        self::assertStringContainsString('Set(CALLERID(name)=Sales:${CALLERID(name)})', $dialplan);
        self::assertStringContainsString('Set(__ALERT_INFO=info=ring2)', $dialplan);
        self::assertStringContainsString('MixMonitor(', $dialplan);
        self::assertStringContainsString('DEVICE_STATE(Custom:captain-pres-rg-lab-1001)', $dialplan);
        self::assertStringContainsString('DEVICE_STATE(Custom:captain-pres-rg-lab-1002)', $dialplan);
        self::assertStringContainsString('GotoIf($["${CAPTAIN_PRES}" = "INUSE"]?', $dialplan);
        self::assertStringContainsString('Dial(${CAPTAIN_RG_DIAL},25,tTXxWw)', $dialplan);
        self::assertStringContainsString('DEVICE_STATE(PJSIP/1001\@rg-lab.sip.example.com)', $dialplan);
        self::assertStringContainsString('exten => 601,1,', $dialplan);
    }
}
