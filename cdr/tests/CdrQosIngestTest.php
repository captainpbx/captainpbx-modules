<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CDR\Tests;

use CaptainPbx\CaptainCore\Events\EventManager;
use CaptainPbx\CaptainCore\Events\MemoryAmiEventBus;
use CaptainPbx\Tests\Support\ApiTestCase;

final class CdrQosIngestTest extends ApiTestCase
{
    public function testCaptainQosPatchesMosAndQualityFilter(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $t = $this->api('POST', '/api/v1/tenants', ['name' => 'QosCo', 'slug' => 'qos-co'], [], $csrf);
        $tid = (string) $t['tenant']['id'];
        $csrf = (string) $t['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tid], [], $csrf);

        $bus = static::getContainer()->get(MemoryAmiEventBus::class);
        $this->publishAnsweredCall($bus, $tid, 'qos-poor', '2026-09-21 10:00:00');
        $this->publishQos($bus, $tid, 'qos-poor', '3.21', '2026-09-21 10:00:12');
        $this->publishAnsweredCall($bus, $tid, 'qos-good', '2026-09-21 11:00:00');
        $this->publishQos($bus, $tid, 'qos-good', '4.15', '2026-09-21 11:00:20');
        $this->publishQos($bus, $tid, 'qos-good', '4.40', '2026-09-21 11:00:21');
        $this->publishAnsweredCall($bus, $tid, 'qos-empty', '2026-09-21 12:00:00');
        $this->publishQos($bus, $tid, 'qos-empty', '', '2026-09-21 12:00:10');
        $this->publishAnsweredCall($bus, $tid, 'qos-mes', '2026-09-21 13:00:00');
        $this->publishQos($bus, $tid, 'qos-mes', '82.146141', '2026-09-21 13:00:18');

        static::getContainer()->get(EventManager::class)->runOnce();

        $list = $this->api('GET', '/api/v1/cdr/calls?from=2026-09-21%2000:00:00.000000&to=2026-09-21%2023:59:59.000000');
        self::assertSame(4, $list['total']);
        $byLinked = [];
        foreach ($list['items'] as $item) {
            $byLinked[(string) $item['linkedid']] = $item;
        }
        self::assertEquals(3.21, $byLinked['qos-poor']['mos']);
        self::assertSame('poor', $byLinked['qos-poor']['quality']);
        self::assertEquals(4.15, $byLinked['qos-good']['mos']);
        self::assertSame('good', $byLinked['qos-good']['quality']);
        self::assertEquals(4.11, $byLinked['qos-mes']['mos']);
        self::assertSame('good', $byLinked['qos-mes']['quality']);
        self::assertNull($byLinked['qos-empty']['mos']);
        self::assertNull($byLinked['qos-empty']['quality']);

        $summary = $this->api('GET', '/api/v1/cdr/summary?from=2026-09-21%2000:00:00.000000&to=2026-09-21%2023:59:59.000000');
        self::assertSame(1, $summary['summary']['poor_quality']);

        $poor = $this->api('GET', '/api/v1/cdr/calls?quality=poor&from=2026-09-21%2000:00:00.000000&to=2026-09-21%2023:59:59.000000');
        self::assertSame(1, $poor['total']);
        self::assertSame('qos-poor', $poor['items'][0]['linkedid']);

        $good = $this->api('GET', '/api/v1/cdr/calls?quality=good&from=2026-09-21%2000:00:00.000000&to=2026-09-21%2023:59:59.000000');
        // qos-good and qos-mes both score as good (4.15 and 4.11).
        self::assertSame(2, $good['total']);
        $goodIds = array_column($good['items'], 'linkedid');
        sort($goodIds);
        self::assertSame(['qos-good', 'qos-mes'], $goodIds);

        $flow = $this->api('GET', '/api/v1/cdr/calls/' . $byLinked['qos-poor']['id'] . '/flow');
        $types = array_column($flow['steps'], 'type');
        self::assertContains('call.qos', $types);
        $labels = array_column($flow['steps'], 'label');
        self::assertContains('Quality · MOS 3.21', $labels);
    }

    private function publishAnsweredCall(MemoryAmiEventBus $bus, string $tid, string $id, string $start): void
    {
        $answer = date('Y-m-d H:i:s', strtotime($start) + 1);
        $end = date('Y-m-d H:i:s', strtotime($start) + 10);
        $bus->publish('CEL', [
            'EventName' => 'CHAN_START',
            'AccountCode' => $tid,
            'UniqueID' => $id,
            'LinkedID' => $id,
            'CallerIDnum' => '1001',
            'Exten' => '1002',
            'Channel' => 'PJSIP/qos-1001',
            'EventTime' => $start,
        ], $start);
        $bus->publish('CEL', [
            'EventName' => 'ANSWER',
            'AccountCode' => $tid,
            'UniqueID' => $id,
            'LinkedID' => $id,
            'CallerIDnum' => '1001',
            'Exten' => '1002',
            'Channel' => 'PJSIP/qos-1001',
            'EventTime' => $answer,
        ], $answer);
        $bus->publish('CEL', [
            'EventName' => 'HANGUP',
            'AccountCode' => $tid,
            'UniqueID' => $id,
            'LinkedID' => $id,
            'CallerIDnum' => '1001',
            'Exten' => '1002',
            'Channel' => 'PJSIP/qos-1001',
            'EventTime' => $end,
        ], $end);
    }

    private function publishQos(MemoryAmiEventBus $bus, string $tid, string $id, string $mos, string $when): void
    {
        $bus->publish('UserEvent', [
            'UserEvent' => 'CaptainQos',
            'Tenant' => $tid,
            'Linkedid' => $id,
            'Uniqueid' => $id,
            'Mos' => $mos,
            'Jitter' => '8',
            'Lost' => '1',
            'Rx' => '100',
            'Rtt' => '20',
            'Channel' => 'PJSIP/qos-1001',
        ], $when);
    }
}
