<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Tests;

use CaptainPbx\Modules\CaptainImport\Map\DestinationTranslator;
use CaptainPbx\Modules\CaptainImport\Map\HandlingMapper;
use PHPUnit\Framework\TestCase;

/** Queue and ring group settings that live on the main row, announcements, music, and break-out keys. */
final class QueueFidelityMapperTest extends TestCase
{
    /** @return array<string, array<string, mixed>> */
    private function map(array $tables): array
    {
        $items = (new HandlingMapper(new DestinationTranslator()))->map($tables + [
            'music' => [['id' => '2', 'category' => 'Jazz', 'type' => 'files']],
        ]);

        return array_column($items, null, 'natural_key');
    }

    public function testQueueRowFieldsAndAnnouncementsCarry(): void
    {
        $items = $this->map([
            'queues_config' => [[
                'extension' => '700', 'descr' => 'Sales', 'grppre' => 'S:', 'ringing' => 1, 'maxwait' => '300',
                'dest' => 'ext-local,1001,1', 'joinannounce_id' => '4', 'agentannounce_id' => '5', 'ivr_id' => 'none',
            ]],
            'queues_details' => [
                ['id' => '700', 'keyword' => 'member', 'data' => 'Local/1001@from-queue/n,2'],
                ['id' => '700', 'keyword' => 'announce-holdtime', 'data' => 'once'],
                ['id' => '700', 'keyword' => 'announce-position', 'data' => 'yes'],
                ['id' => '700', 'keyword' => 'announce-frequency', 'data' => '45'],
                ['id' => '700', 'keyword' => 'min-announce-frequency', 'data' => '20'],
                ['id' => '700', 'keyword' => 'periodic-announce-frequency', 'data' => '60'],
                ['id' => '700', 'keyword' => 'autopausebusy', 'data' => 'yes'],
                ['id' => '700', 'keyword' => 'recording', 'data' => 'always'],
                ['id' => '700', 'keyword' => 'music', 'data' => 'Jazz'],
            ],
        ]);
        $q = $items['queue:700']['payload'];
        self::assertSame(300, $q['max_wait']);
        self::assertSame('S:', $q['cid_prefix']);
        self::assertTrue($q['ring_instead']);
        self::assertSame('number:1001', $q['dest_timeout_ref']);
        self::assertTrue($q['failover_all']);
        self::assertSame('prompt:4', $q['announce_prompt_ref']);
        self::assertSame('prompt:5', $q['agent_announce_prompt_ref']);
        self::assertSame('moh:2', $q['moh_ref']);
        self::assertSame('once', $q['announce_holdtime']);
        self::assertSame('yes', $q['announce_position']);
        self::assertSame(45, $q['announce_frequency']);
        self::assertSame(20, $q['min_announce_frequency']);
        self::assertSame(60, $q['periodic_announce_frequency']);
        self::assertTrue($q['autopausebusy']);
        self::assertSame('always', $q['recording']);
        self::assertSame(2, $q['members'][0]['penalty']);
        self::assertArrayNotHasKey('exit_key', $q);
    }

    public function testBreakoutMenuWithOneKeyBecomesThatKey(): void
    {
        $items = $this->map([
            'queues_config' => [['extension' => '700', 'descr' => 'Sales', 'ivr_id' => '3']],
            'queues_details' => [],
            'ivr_details' => [['id' => '3', 'name' => 'Leave']],
            'ivr_entries' => [
                ['ivr_id' => '3', 'selection' => '1', 'dest' => 'ext-local,1001,1'],
                ['ivr_id' => '3', 'selection' => 't', 'dest' => 'app-blackhole,hangup,1'],
            ],
        ]);
        $q = $items['queue:700']['payload'];
        self::assertSame('1', $q['exit_key']);
        self::assertSame('number:1001', $q['dest_key_ref']);
    }

    public function testBreakoutMenuWithSeveralKeysUsesHashAndCallbackKeyIsDropped(): void
    {
        $items = $this->map([
            'queues_config' => [
                ['extension' => '700', 'descr' => 'Sales', 'ivr_id' => '3'],
                ['extension' => '701', 'descr' => 'Help', 'ivr_id' => '4', 'callback_id' => 'none'],
            ],
            'queues_details' => [],
            'ivr_details' => [['id' => '3', 'name' => 'Leave'], ['id' => '4', 'name' => 'Callback']],
            'ivr_entries' => [
                ['ivr_id' => '3', 'selection' => '1', 'dest' => 'ext-local,1001,1'],
                ['ivr_id' => '3', 'selection' => '2', 'dest' => 'ext-local,1002,1'],
                ['ivr_id' => '4', 'selection' => '1', 'dest' => 'queuecallback-1,request,1'],
            ],
        ]);
        $menu = $items['queue:700'];
        self::assertSame('#', $menu['payload']['exit_key']);
        self::assertSame('ivr:src-3', $menu['payload']['dest_key_ref']);
        self::assertContains('queue_breakout_menu', array_column($menu['issues'], 'code'));
        $callback = $items['queue:701'];
        self::assertArrayNotHasKey('exit_key', $callback['payload']);
        self::assertContains('queue_breakout_dropped', array_column($callback['issues'], 'code'));
    }

    public function testRingGroupMusicAndAnnouncementCarry(): void
    {
        $items = $this->map([
            'ringgroups' => [
                ['grpnum' => '600', 'description' => 'Front', 'grplist' => '1001-1002', 'ringing' => 'Jazz', 'annmsg_id' => '4', 'changecid' => 'fixed'],
                ['grpnum' => '601', 'description' => 'Back', 'grplist' => '1003', 'ringing' => 'Ring'],
            ],
        ]);
        $front = $items['ringgroup:600'];
        self::assertSame('moh:2', $front['payload']['moh_ref']);
        self::assertSame('prompt:4', $front['payload']['announcement_ref']);
        self::assertSame(['number:1001', 'number:1002'], $front['payload']['member_refs']);
        self::assertContains('ring_cid_change', array_column($front['issues'], 'code'));
        self::assertArrayNotHasKey('moh_ref', $items['ringgroup:601']['payload']);
    }
}
