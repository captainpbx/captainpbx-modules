<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\BusinessHours\Tests;

use CaptainPbx\Tests\Support\ApiTestCase;

final class BusinessHoursHttpTest extends ApiTestCase
{
    public function testScheduleProfileCatalogAndDialplan(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $tenant = $this->api('POST', '/api/v1/tenants', ['name' => 'Hours Lab', 'slug' => 'hours-lab'], [], $csrf);
        $csrf = (string) $tenant['csrf'];
        $selected = $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tenant['tenant']['id']], [], $csrf);
        $csrf = (string) $selected['csrf'];

        $clock = $this->api('GET', '/api/v1/businesshours/clock');
        self::assertResponseIsSuccessful();
        self::assertNotEmpty($clock['clock']['timezone'] ?? null);
        self::assertNotEmpty($clock['clock']['now_local'] ?? null);

        $schedule = $this->api('POST', '/api/v1/businesshours/schedules', [
            'name' => 'Weekday open',
            'intervals' => [[
                'time_start' => '09:00',
                'time_finish' => '17:00',
                'weekday_start' => 'mon',
                'weekday_finish' => 'fri',
            ]],
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $schedule['csrf'];

        $profile = $this->api('POST', '/api/v1/businesshours/profiles', [
            'name' => 'Main hours',
            'schedule_id' => $schedule['schedule']['id'],
            'code' => '1',
            'open_destination_type' => 'hangup',
            'closed_destination_type' => 'busy',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $profile['csrf'];
        self::assertSame('1', (string) ($profile['profile']['code'] ?? ''));

        $sales = $this->api('POST', '/api/v1/businesshours/profiles', [
            'name' => 'Sales hours',
            'schedule_id' => $schedule['schedule']['id'],
            'code' => '2',
            'open_destination_type' => 'hangup',
            'closed_destination_type' => 'busy',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $sales['csrf'];

        $catalog = $this->api('GET', '/api/v1/destinations/catalog');
        self::assertContains('businesshours', array_column($catalog['categories'], 'type'));
        $bh = null;
        foreach ($catalog['categories'] as $cat) {
            if (($cat['type'] ?? '') === 'businesshours') {
                $bh = $cat;
                break;
            }
        }
        self::assertNotNull($bh);
        self::assertContains($profile['profile']['id'], array_column($bh['targets'], 'id'));

        // IVR destination node can target a Business Hours profile (DestinationRegistry).
        $ivr = $this->api('POST', '/api/v1/ivr/flows', [
            'name' => 'Hours gate',
            'template' => 'classic_menu',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $ivr['csrf'];
        $flowId = (string) $ivr['flow']['id'];
        $graph = $ivr['flow']['graph'];
        self::assertIsArray($graph);
        foreach ($graph['nodes'] as &$node) {
            if (($node['kind'] ?? '') === 'destination') {
                $node['config'] = [
                    'destination_type' => 'businesshours',
                    'destination_id' => $profile['profile']['id'],
                    'destination_arg' => null,
                ];
            }
        }
        unset($node);
        $saved = $this->api('PUT', '/api/v1/ivr/flows/' . $flowId . '/graph', $graph, [], $csrf);
        self::assertResponseIsSuccessful();
        $csrf = (string) $saved['csrf'];
        $published = $this->api('POST', '/api/v1/ivr/flows/' . $flowId . '/publish', [], [], $csrf);
        self::assertResponseIsSuccessful();
        $csrf = (string) $published['csrf'];

        $forced = $this->api('POST', '/api/v1/businesshours/profiles/' . $profile['profile']['id'] . '/override', [
            'override' => 'force_open',
        ], [], $csrf);
        self::assertResponseIsSuccessful();
        $csrf = (string) ($forced['csrf'] ?? $csrf);

        $this->api('POST', '/api/v1/asterisk/apply', [], [], $csrf);
        self::assertResponseIsSuccessful();
        $dialplan = (string) file_get_contents('/tmp/captain-asterisk-test/extensions_captain.conf');
        self::assertStringContainsString('[tenant-hours-lab-businesshours-', $dialplan);
        self::assertStringContainsString('GotoIfTime(', $dialplan);
        self::assertStringNotContainsString("same => n,Goto(open)\n", $dialplan);
        self::assertStringContainsString(
            'Goto(tenant-hours-lab-businesshours-' . strtolower((string) $profile['profile']['id']) . ',s,1)',
            $dialplan,
        );
        self::assertStringContainsString('exten => _*28.,1,NoOp(CaptainPBX businesshours bh_open toggle', $dialplan);
        self::assertStringContainsString('exten => *28,1,NoOp(CaptainPBX businesshours bh_open toggle', $dialplan);
        self::assertStringContainsString('GotoIf($["${CAPTAIN_BH_DEST}" = "2"]?p1)', $dialplan);
    }
}
