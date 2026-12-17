<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Tests;

use CaptainPbx\Modules\CaptainImport\Map\OutboundMapper;
use CaptainPbx\Modules\CaptainImport\Map\SoundsMapper;
use CaptainPbx\Modules\CaptainImport\Map\TrunksMapper;
use PHPUnit\Framework\TestCase;

final class Block7MapperTest extends TestCase
{
    public function testSoundsSplitMissingAndSkipStreaming(): void
    {
        $items = (new SoundsMapper())->map(
            [[
                'id' => '4',
                'displayname' => 'Hours',
                'filename' => 'hours-en&hours-es',
                'description' => 'Open hours',
                'missing' => '1',
            ]],
            [[
                'announcement_id' => '8',
                'description' => 'Closed',
                'recording_id' => '4',
                'allowskip' => '1',
            ]],
            [
                ['id' => '1', 'category' => 'Default', 'type' => 'files', 'random' => '0'],
                ['id' => '2', 'category' => 'Stream', 'type' => 'custom', 'application' => 'quiet'],
            ],
        );
        $byKind = [];
        foreach ($items as $item) {
            $byKind[$item['kind']][] = $item;
        }
        self::assertCount(2, $byKind['prompt']);
        self::assertSame('missing', $byKind['prompt'][0]['payload']['audio_status']);
        self::assertSame('prompt:4', $byKind['announcement'][0]['payload']['prompt_ref']);
        self::assertSame('new', $byKind['announcement'][0]['status']);
        self::assertSame('dest_later', $byKind['announcement'][0]['issues'][0]['code']);
        $classes = [];
        foreach ($byKind['moh_class'] as $item) {
            $classes[$item['status']] = $item;
        }
        self::assertSame('default', $classes['new']['payload']['class_key']);
        self::assertTrue($classes['new']['payload']['is_default']);
        self::assertSame('streaming_moh', $classes['skip']['issues'][0]['code']);
    }

    public function testTrunksKeepSipSecretAndSkipOtherTech(): void
    {
        $items = (new TrunksMapper())->map(
            [
                ['trunkid' => '3', 'tech' => 'pjsip', 'name' => 'Main', 'channelid' => 'main', 'disabled' => 'off', 'outcid' => ''],
                ['trunkid' => '9', 'tech' => 'iax2', 'name' => 'Old radio', 'channelid' => 'old'],
            ],
            [
                ['id' => '3', 'keyword' => 'sip_server', 'data' => 'sip.example.test'],
                ['id' => '3', 'keyword' => 'username', 'data' => 'line'],
                ['id' => '3', 'keyword' => 'secret', 'data' => 'kept-secret'],
            ],
            [],
        );
        self::assertSame('new', $items[0]['status']);
        self::assertSame('sip.example.test', $items[0]['payload']['host']);
        self::assertSame('kept-secret', $items[0]['payload']['secret']);
        self::assertSame('skip', $items[1]['status']);
        self::assertSame('unsupported_trunk', $items[1]['issues'][0]['code']);
    }

    public function testOutboundDefersTimeRoutesAndBuildsPinPolicy(): void
    {
        $items = (new OutboundMapper())->map(
            [
                [
                    'route_id' => '1',
                    'name' => 'Local',
                    'emergency_route' => '0',
                    'seq' => '4',
                    'outcid' => '5550100',
                    'outcid_mode' => 'override_extension',
                    'password' => '1234',
                    'patterns' => [[
                        'match_pattern_prefix' => '',
                        'match_pattern_pass' => 'NXXNXXXXXX',
                        'match_cid' => '200',
                        'prepend_digits' => '',
                    ]],
                    'trunks' => [3],
                ],
                [
                    'route_id' => '2',
                    'name' => 'After hours',
                    'time_group_id' => '5',
                    'patterns' => [],
                    'trunks' => [],
                ],
            ],
            [['id' => '7', 'description' => 'Shared', 'passwords' => "1111\n2222"]],
            [],
        );
        $route = $items[0];
        self::assertSame('outbound_route', $route['kind']);
        self::assertSame('NXXNXXXXXX', $route['payload']['patterns'][0]['match']);
        self::assertSame(['trunk:3'], $route['payload']['trunk_refs']);
        self::assertSame(5, $route['payload']['priority']);
        self::assertFalse($route['payload']['emergency']);
        self::assertSame('force', $route['payload']['cid_mode']);
        self::assertSame('5550100', $route['payload']['outbound_cid']);
        // Caller-ID-matched lines come across as they are.
        self::assertSame('200', $route['payload']['patterns'][0]['match_cid']);
        self::assertNotContains('match_cid', array_column($route['issues'], 'code'));
        $policy = $items[1];
        self::assertSame('calling_policy', $policy['kind']);
        self::assertSame('1234', $policy['payload']['pin']);
        self::assertSame('route:1', $policy['payload']['route_ref']);
        self::assertSame('skip', $items[2]['status']);
        self::assertSame('time_group_deferred', $items[2]['issues'][0]['code']);
        self::assertSame(['1111', '2222'], $items[3]['payload']['pin']);
        self::assertSame('emergency_missing', $items[4]['issues'][0]['code']);
    }

    public function testExtensionLimitedRouteBecomesOneLinePerExtension(): void
    {
        $items = (new OutboundMapper())->map(
            [[
                'route_id' => 4,
                'name' => 'Managers',
                'patterns' => [
                    ['match_pattern_prefix' => '9', 'match_pattern_pass' => 'NXXXXXX'],
                    ['match_pattern_pass' => '00.', 'match_cid' => '300'],
                ],
                'trunks' => [['trunk_id' => 1]],
            ], [
                'route_id' => 6,
                'name' => 'Emergency',
                'emergency_route' => 'YES',
                'patterns' => [['match_pattern_pass' => '911']],
                'trunks' => [['trunk_id' => 1]],
            ], [
                'route_id' => 5,
                'name' => 'Everyone',
                'patterns' => [['match_pattern_pass' => 'NXXXXXX']],
                'trunks' => [['trunk_id' => 1]],
            ]],
            [],
            [],
            [['exten' => '201', 'route_id' => 4], ['exten' => '202', 'route_id' => 4], ['exten' => 'x', 'route_id' => 4], ['exten' => '201', 'route_id' => 6]],
        );
        $byKey = array_column($items, null, 'natural_key');
        $limited = $byKey['route:4'];
        self::assertSame(
            [['9NXXXXXX', '201'], ['9NXXXXXX', '202'], ['00.', '300']],
            array_map(static fn (array $p): array => [$p['match'], $p['match_cid']], $limited['payload']['patterns']),
        );
        self::assertContains('route_limited_to_extensions', array_column($limited['issues'], 'code'));
        self::assertSame([''], array_column($byKey['route:5']['payload']['patterns'], 'match_cid'));
        // Emergency numbers stay open to every phone.
        self::assertSame([''], array_column($byKey['route:6']['payload']['patterns'], 'match_cid'));
        self::assertContains('emergency_route_open_to_all', array_column($byKey['route:6']['issues'], 'code'));
    }

    public function testRecordingFileBeatsTheMissingFlagAndInboundTrunkComesIn(): void
    {
        $sounds = (new SoundsMapper())->map(
            [[
                'id' => '4',
                'displayname' => 'Hours',
                'filename' => 'custom/hours',
                'missing' => '1',
            ]],
            [],
            [['id' => '1', 'category' => 'Default', 'type' => 'files']],
            [
                ['kind' => 'sound', 'base' => 'hours', 'rel' => 'sounds/en_GB/custom/hours.wav', 'language' => 'en_GB', 'ext' => 'wav', 'local' => '/var/lib/captainpbx/import/job/media/sounds/en_GB/custom/hours.wav', 'skip' => false],
                ['kind' => 'moh', 'base' => 'macroform-cold_day', 'class' => '', 'stock' => true, 'skip' => false, 'local' => '/x'],
                ['kind' => 'moh', 'base' => 'welcome', 'class' => 'Lobby', 'stock' => false, 'skip' => false, 'local' => '/var/lib/captainpbx/import/job/media/moh/Lobby/welcome.wav'],
            ],
        );
        $prompt = $sounds[0];
        self::assertSame('ready', $prompt['payload']['audio_status']);
        self::assertSame([], $prompt['issues']);
        self::assertArrayHasKey('media_path', $prompt['payload']);
        $classes = [];
        foreach ($sounds as $item) {
            if ($item['kind'] === 'moh_class') {
                $classes[$item['payload']['class_key']] = $item;
            }
        }
        self::assertSame('builtin_moh', $classes['default']['issues'][0]['code']);
        self::assertSame([], $classes['default']['payload']['files']);
        self::assertCount(1, $classes['lobby']['payload']['files']);

        $moh = static fn (string $base, string $ext): array => [
            'kind' => 'moh', 'base' => $base, 'ext' => $ext, 'class' => 'Lobby', 'rel' => 'moh/Lobby/' . $base . '.' . $ext,
            'stock' => false, 'skip' => false, 'local' => '/media/' . $base . '.' . $ext,
        ];
        $many = (new SoundsMapper())->map([], [], [], [
            $moh('welcome', 'ulaw'), $moh('welcome', 'sln16'), $moh('welcome', 'gsm'), $moh('closing', 'alaw'),
        ]);
        self::assertSame(['/media/welcome.sln16', '/media/closing.alaw'], array_column($many[0]['payload']['files'], 'path'));

        $absent = (new SoundsMapper())->map(
            [['id' => '9', 'displayname' => 'Gone', 'filename' => 'custom/gone', 'missing' => '0']],
            [],
            [],
            [],
        );
        self::assertSame('sound_missing', $absent[0]['issues'][0]['code']);

        $trunks = (new TrunksMapper())->map(
            [['trunkid' => '8', 'tech' => 'pjsip', 'name' => 'Gateway', 'disabled' => 'off']],
            [
                ['id' => '8', 'keyword' => 'registration', 'data' => 'receive'],
                ['id' => '8', 'keyword' => 'authentication', 'data' => 'both'],
                ['id' => '8', 'keyword' => 'username', 'data' => 'gw8'],
                ['id' => '8', 'keyword' => 'secret', 'data' => 'kept-secret'],
            ],
            [],
        );
        // The gateway signs in here, so it comes in (switched off) with its login, not skipped.
        self::assertSame('new', $trunks[0]['status']);
        self::assertSame('receive', $trunks[0]['payload']['registration']);
        self::assertSame('both', $trunks[0]['payload']['auth_mode']);
        self::assertSame('kept-secret', $trunks[0]['payload']['secret']);
        $codes = array_column($trunks[0]['issues'], 'code');
        self::assertContains('trunk_receives_registration', $codes);
        self::assertNotContains('trunk_host_missing', $codes);

        $noHost = (new TrunksMapper())->map(
            [['trunkid' => '4', 'tech' => 'pjsip', 'name' => 'Open', 'disabled' => 'off']],
            [
                ['id' => '4', 'keyword' => 'registration', 'data' => 'send'],
                ['id' => '4', 'keyword' => 'username', 'data' => 'line'],
                ['id' => '4', 'keyword' => 'secret', 'data' => 'kept-secret'],
            ],
            [],
        );
        self::assertSame('trunk_host_missing', $noHost[0]['issues'][0]['code']);
    }

    public function testTrunkMapsPortTransportAndAutoDtmf(): void
    {
        $items = (new TrunksMapper())->map(
            [[
                'trunkid' => '3',
                'tech' => 'pjsip',
                'name' => 'Main',
                'disabled' => 'off',
                'outcid' => '15550001111',
                'keepcid' => 'on',
                'maxchans' => '4',
                'dialoutprefix' => '9',
            ]],
            [
                ['id' => '3', 'keyword' => 'sip_server', 'data' => 'sip.example.test'],
                ['id' => '3', 'keyword' => 'sip_server_port', 'data' => '5080'],
                ['id' => '3', 'keyword' => 'transport', 'data' => 'tcp'],
                ['id' => '3', 'keyword' => 'username', 'data' => 'line'],
                ['id' => '3', 'keyword' => 'secret', 'data' => 'kept-secret'],
                ['id' => '3', 'keyword' => 'registration', 'data' => 'send'],
                ['id' => '3', 'keyword' => 'dtmfmode', 'data' => 'auto'],
                ['id' => '3', 'keyword' => 'codecs', 'data' => 'ulaw,alaw'],
                ['id' => '3', 'keyword' => 'qualify_frequency', 'data' => '30'],
                ['id' => '3', 'keyword' => 'sendrpid', 'data' => 'both'],
                ['id' => '3', 'keyword' => 'trust_rpid', 'data' => 'yes'],
                ['id' => '3', 'keyword' => 'from_domain', 'data' => 'example.test'],
                ['id' => '3', 'keyword' => 'from_user', 'data' => 'desk'],
                ['id' => '3', 'keyword' => 'contact_user', 'data' => 'line'],
            ],
            [],
        );
        $row = $items[0]['payload'];
        self::assertFalse($row['enabled']);
        self::assertContains('trunk_starts_off', array_column($items[0]['issues'], 'code'));
        self::assertSame(5080, $row['port']);
        self::assertSame('tcp', $row['transport']);
        self::assertSame('rfc4733', $row['dtmf_mode']);
        self::assertSame('dtmf_auto', $items[0]['issues'][0]['code']);
        self::assertSame('ulaw,alaw', $row['codecs']);
        self::assertSame(30, $row['qualify_frequency']);
        self::assertTrue($row['send_rpid']);
        self::assertTrue($row['send_pai']);
        self::assertTrue($row['trust_id_inbound']);
        self::assertSame('15550001111', $row['outbound_cid']);
        self::assertTrue($row['callerid_as_received']);
        self::assertSame(4, $row['max_channels']);
        self::assertSame('9', $row['dial_prefix']);
        self::assertSame('example.test', $row['from_domain']);
        self::assertSame('desk', $row['from_user']);
        self::assertSame('line', $row['contact_user']);
    }
}
