<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Tests;

use CaptainPbx\Modules\CaptainImport\Map\HandlingMapper;
use CaptainPbx\Modules\CaptainImport\Map\InboundMapper;
use PHPUnit\Framework\TestCase;

final class Block8MapperTest extends TestCase
{
    public function testOneOfEachObject(): void
    {
        $handling = (new HandlingMapper(new \CaptainPbx\Modules\CaptainImport\Map\DestinationTranslator()))->map([
            'timegroups_groups' => [['id' => '1', 'description' => 'Week']],
            'timegroups_details' => [['timegroupid' => '1', 'time' => '09:00-17:00|mon-fri|*|*']],
            'timeconditions' => [
                ['timeconditions_id' => '4', 'displayname' => 'Open', 'time' => '1', 'truegoto' => 'ext-local,1001,1', 'falsegoto' => 'app-blackhole,hangup,1', 'timezone' => 'UTC', 'fcc_password' => '12'],
                ['timeconditions_id' => '9', 'displayname' => 'Holiday', 'mode' => 'calendar', 'calendar_id' => '2'],
            ],
            'daynight' => [['ext' => '2', 'displayname' => 'Toggle', 'password' => '7', 'day' => 'ext-local,1001,1', 'night' => 'app-blackhole,busy,1']],
            'ringgroups' => [[
                'grpnum' => '600',
                'description' => 'Front',
                'strategy' => 'ringall-prim',
                'grptime' => '15',
                'grplist' => '1001-555#',
                'postdest' => 'ext-local,1001,1',
                'needsconf' => '1',
            ]],
            'queues_config' => [['extension' => '700', 'descr' => 'Sales']],
            'queues_details' => [
                ['id' => '700', 'keyword' => 'strategy', 'data' => 'rrordered'],
                ['id' => '700', 'keyword' => 'member', 'data' => 'Local/1001@from-queue/n,0'],
                ['id' => '700', 'keyword' => 'dest', 'data' => 'ivr-3,s,1'],
                ['id' => '700', 'keyword' => 'timeout', 'data' => '20'],
            ],
            'ivr_details' => [['id' => '3', 'name' => 'Main', 'directdial' => 'ext-local', 'timeout_time' => '5']],
            'ivr_entries' => [
                ['ivr_id' => '3', 'selection' => '1', 'dest' => 'ext-group,600,1'],
                ['ivr_id' => '3', 'selection' => 't', 'dest' => 'app-blackhole,hangup,1'],
                ['ivr_id' => '3', 'selection' => 'i', 'dest' => 'app-blackhole,hangup,1'],
                ['ivr_id' => '3', 'selection' => '2', 'dest' => 'ext-miscdests,5,1'],
            ],
            'meetme' => [['exten' => '800', 'description' => 'Room', 'userpin' => '1111', 'adminpin' => '2222', 'options' => 'wM', 'users' => '10']],
            'paging_config' => [['page_group' => '900', 'description' => 'All', 'duplex' => '1', 'force_page' => 'whisper']],
            'paging_groups' => [['page_number' => '900', 'ext' => '1001']],
            'parkplus' => [['parkext' => '70', 'parkpos' => '71', 'numslots' => '8', 'parkingtime' => '120']],
            'featurecodes' => [[
                'modulename' => 'voicemail',
                'featurename' => 'dialvoicemail',
                'defaultcode' => '*97',
                'customcode' => '*96',
                'enabled' => '1',
            ]],
            'outbound_routes' => [[
                'route_id' => '8',
                'name' => 'Day',
                'time_group_id' => '1',
                'patterns' => [['match_pattern_prefix' => '', 'match_pattern_pass' => 'NXXNXXXXXX', 'prepend_digits' => '']],
                'trunks' => ['1'],
            ], [
                // Time group 0 = no time restriction: the Outbound step owns this route; no hours copy, no policy.
                'route_id' => '9',
                'name' => 'Always',
                'time_group_id' => 0,
                'patterns' => [['match_pattern_prefix' => '', 'match_pattern_pass' => 'NXXNXXXXXX', 'prepend_digits' => '']],
                'trunks' => ['1'],
            ]],
            'miscdests' => [['id' => '5', 'destdial' => '5551212']],
        ], ['600' => 'desk']);

        $byKind = [];
        foreach ($handling as $item) {
            $byKind[$item['kind']][] = $item;
        }
        self::assertSame('09:00', $byKind['businesshours_schedule'][0]['payload']['intervals'][0]['time_start']);
        self::assertSame('mon', $byKind['businesshours_schedule'][0]['payload']['intervals'][0]['weekday_start']);
        $profiles = [];
        foreach ($byKind['businesshours_profile'] as $item) {
            $profiles[$item['payload']['name']] = $item;
        }
        self::assertSame('calendar_mode', $profiles['Holiday']['issues'][0]['code']);
        self::assertSame('skip', $profiles['Holiday']['status']);
        self::assertSame('schedule:1', $profiles['Open']['payload']['schedule_ref']);
        self::assertFalse($profiles['Open']['payload']['enabled']);
        $ring = $byKind['ringgroup'][0];
        self::assertSame('blocked', $ring['status']);
        self::assertSame('number_conflict', $ring['issues'][0]['code'] === 'number_conflict' ? 'number_conflict' : $ring['issues'][array_key_last($ring['issues'])]['code']);
        $codes = array_column($ring['issues'], 'code');
        self::assertContains('external_member', $codes);
        self::assertContains('strategy_nearest', $codes);
        self::assertContains('number_conflict', $codes);
        self::assertSame('ringall', $ring['payload']['strategy']);
        $queue = $byKind['queue'][0];
        self::assertSame('rrmemory', $queue['payload']['strategy']);
        self::assertSame('static', $queue['payload']['members'][0]['mode']);
        self::assertSame('ivr:src-3', $queue['payload']['dest_timeout_ref']);
        self::assertFalse($queue['payload']['enabled']);
        $ivr = $byKind['ivr'][0];
        self::assertSame('blocked', $ivr['status']);
        $matches = array_column($ivr['payload']['edges'], 'match');
        self::assertContains('t' === 't' ? 'timeout' : '', $matches);
        self::assertContains('invalid', $matches);
        self::assertContains('1', $matches);
        self::assertSame('1111', $byKind['conference'][0]['payload']['user_pin']);
        self::assertSame('2222', $byKind['conference'][0]['payload']['admin_pin']);
        self::assertTrue($byKind['conference'][0]['payload']['leader_wait']);
        self::assertSame('force', $byKind['page'][0]['payload']['busy_mode']);
        self::assertTrue($byKind['parking_lot'][0]['payload']['merge_default']);
        self::assertSame('feature:voicemail.check', $byKind['feature_code'][0]['natural_key']);
        self::assertSame('*96', $byKind['feature_code'][0]['payload']['pattern']);
        self::assertSame(['hours:route:8'], array_column($byKind['outbound_route'], 'natural_key'));
        self::assertCount(1, $byKind['calling_policy']);
        self::assertSame('profile:4', $byKind['calling_policy'][0]['payload']['profile_ref']);
        self::assertTrue($byKind['calling_policy'][0]['payload']['hours_only']);

        $inbound = (new InboundMapper(new \CaptainPbx\Modules\CaptainImport\Map\DestinationTranslator()))->map(
            [
                ['id' => '1', 'extension' => '18005550100', 'cidnum' => '1555', 'description' => 'Vip', 'destination' => 'ext-group,600,1', 'pricid' => '1', 'grppre' => 'Sales'],
                ['id' => '2', 'extension' => '18005550100', 'cidnum' => '', 'description' => 'Main', 'destination' => 'ivr-3,s,1'],
                ['id' => '3', 'extension' => '', 'cidnum' => '', 'description' => 'Any', 'destination' => 'app-blackhole,hangup,1'],
                ['id' => '4', 'extension' => '18005550199', 'cidnum' => '', 'description' => 'Misc', 'destination' => 'ext-miscdests,5,1'],
                ['id' => '5', 'extension' => '18005550198', 'cidnum' => '', 'description' => 'Custom', 'destination' => 'customdests,1,1'],
            ],
            [['number' => '15550001111']],
            [['id' => '1', 'description' => 'Lookup']],
            ['miscdests' => [['id' => '5', 'destdial' => '5551212']]],
        );
        $routes = array_values(array_filter($inbound, static fn (array $item): bool => $item['status'] !== 'skip'));
        self::assertSame('blocked:15550001111', $routes[0]['natural_key']);
        self::assertSame('hangup', $routes[0]['payload']['destination_type']);
        self::assertLessThan($routes[1]['payload']['priority'], $routes[0]['payload']['priority']);
        self::assertLessThan($routes[2]['payload']['priority'], $routes[1]['payload']['priority']);
        self::assertSame('blocked', $routes[3]['status']);
        self::assertSame('dest_unmapped', $routes[3]['issues'][0]['code']);
        self::assertSame('', $routes[3]['payload']['destination_type']);
        self::assertSame('blocked', $routes[4]['status']);
        self::assertSame('skip', $inbound[array_key_last($inbound)]['status']);
        self::assertSame('cidlookup_report', $inbound[array_key_last($inbound)]['issues'][0]['code']);
        $vip = $routes[1];
        self::assertContains('grppre', array_column($vip['issues'], 'code'));
    }
}
