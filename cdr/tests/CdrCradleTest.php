<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CDR\Tests;

use CaptainPbx\CaptainCore\Events\CelRow;
use CaptainPbx\CaptainCore\Events\EventManager;
use CaptainPbx\CaptainCore\Events\InMemoryCelSource;
use CaptainPbx\CaptainCore\Events\MemoryAmiEventBus;
use CaptainPbx\Tests\Support\ApiTestCase;

final class CdrCradleTest extends ApiTestCase
{
    public function testParkDoesNotEndOriginatingLegAndExcludesLotWait(): void
    {
        $tid = $this->bootTenant('ParkCdr', 'parkcdr');
        $cel = static::getContainer()->get(InMemoryCelSource::class);
        $cel->push($this->cel(1, 'CHAN_START', 'orig-1', 'orig-1', '15551234567', '18005551212', 'PJSIP/trunk-00000000', $tid, '2026-09-18 12:00:00', [
            'Userfield' => 'sip=parkcdr.sip.example.com;dir=inbound;did=18005551212',
            'Context' => 'tenant-parkcdr-inbound',
        ]));
        $cel->push($this->cel(2, 'ANSWER', 'orig-1', 'orig-1', '15551234567', '18005551212', 'PJSIP/trunk-00000000', $tid, '2026-09-18 12:00:04'));
        $cel->push($this->cel(3, 'BRIDGE_ENTER', 'orig-1', 'orig-1', '15551234567', '1005', 'PJSIP/trunk-00000000', $tid, '2026-09-18 12:00:04'));
        $cel->push($this->cel(4, 'PARK_START', 'orig-1', 'orig-1', '15551234567', '71', 'PJSIP/trunk-00000000', $tid, '2026-09-18 12:00:14', [
            'Extra' => '{"parking_space":"71"}',
        ]));
        $cel->push($this->cel(5, 'HANGUP', 'agent-1', 'orig-1', '1005', '71', 'PJSIP/1005-00000001', $tid, '2026-09-18 12:00:14'));
        $cel->push($this->cel(6, 'PARK_END', 'orig-1', 'orig-1', '15551234567', '71', 'PJSIP/trunk-00000000', $tid, '2026-09-18 12:00:44', [
            'Extra' => '{"retriever":"1006","parking_space":"71"}',
        ]));
        $cel->push($this->cel(7, 'BRIDGE_ENTER', 'orig-1', 'orig-1', '15551234567', '1006', 'PJSIP/trunk-00000000', $tid, '2026-09-18 12:00:44'));
        $cel->push($this->cel(8, 'HANGUP', 'orig-1', 'orig-1', '15551234567', '1006', 'PJSIP/trunk-00000000', $tid, '2026-09-18 12:01:14'));
        static::getContainer()->get(EventManager::class)->runOnce();

        $list = $this->api('GET', '/api/v1/cdr/calls');
        self::assertSame(1, $list['total']);
        $call = $list['items'][0];
        self::assertSame('15551234567', $call['source']);
        self::assertSame('18005551212', $call['original_destination']);
        self::assertSame('1006', $call['destination']);
        self::assertSame('ANSWERED', $call['disposition']);
        self::assertSame('orig-1', $call['uniqueid']);
        self::assertSame(40, $call['billsec']);
        self::assertSame(74, $call['duration']);
        self::assertStringContainsString('12:01:14', (string) $call['end_at']);

        $flow = $this->api('GET', '/api/v1/cdr/calls/' . $call['id'] . '/flow');
        $types = array_column($flow['steps'], 'type');
        self::assertContains('call.parked', $types);
        self::assertContains('call.unparked', $types);
        $labels = array_column($flow['steps'], 'label');
        self::assertContains('Parked · 71', $labels);
        $parked = $this->stepByType($flow['steps'], 'call.parked');
        self::assertSame('originator', $parked['role']);
        $agentHangup = null;
        foreach ($flow['steps'] as $step) {
            if ($step['type'] === 'call.hangup' && ($step['uniqueid'] ?? '') === 'agent-1') {
                $agentHangup = $step;
            }
        }
        self::assertNotNull($agentHangup);
        self::assertSame('peer', $agentHangup['role']);
    }

    public function testBlindTransferKeepsOriginatorAndUpdatesFinalDestination(): void
    {
        $tid = $this->bootTenant('XferCdr', 'xfercdr');
        $cel = static::getContainer()->get(InMemoryCelSource::class);
        $cel->push($this->cel(10, 'CHAN_START', 'orig-x', 'orig-x', '1001', '1002', 'PJSIP/1001-00000000', $tid, '2026-09-18 13:00:00', [
            'Context' => 'tenant-xfercdr-from-internal',
            'Userfield' => 'sip=xfercdr.sip.example.com;dir=internal',
        ]));
        $cel->push($this->cel(11, 'ANSWER', 'orig-x', 'orig-x', '1001', '1002', 'PJSIP/1001-00000000', $tid, '2026-09-18 13:00:05'));
        $cel->push($this->cel(12, 'BRIDGE_ENTER', 'orig-x', 'orig-x', '1001', '1002', 'PJSIP/1001-00000000', $tid, '2026-09-18 13:00:05'));
        $cel->push($this->cel(13, 'BLINDTRANSFER', 'orig-x', 'orig-x', '1001', '1003', 'PJSIP/1001-00000000', $tid, '2026-09-18 13:00:25', [
            'Extra' => '{"extension":"1003"}',
        ]));
        $cel->push($this->cel(14, 'BRIDGE_EXIT', 'orig-x', 'orig-x', '1001', '1002', 'PJSIP/1001-00000000', $tid, '2026-09-18 13:00:25'));
        $cel->push($this->cel(15, 'HANGUP', 'agent-x', 'orig-x', '1002', '1003', 'PJSIP/1002-00000001', $tid, '2026-09-18 13:00:25'));
        $cel->push($this->cel(16, 'ANSWER', 'dest-x', 'orig-x', '1003', '1003', 'PJSIP/1003-00000002', $tid, '2026-09-18 13:00:30'));
        $cel->push($this->cel(17, 'BRIDGE_ENTER', 'orig-x', 'orig-x', '1001', '1003', 'PJSIP/1001-00000000', $tid, '2026-09-18 13:00:30'));
        $cel->push($this->cel(18, 'HANGUP', 'orig-x', 'orig-x', '1001', '1003', 'PJSIP/1001-00000000', $tid, '2026-09-18 13:01:30'));
        static::getContainer()->get(EventManager::class)->runOnce();

        $list = $this->api('GET', '/api/v1/cdr/calls');
        self::assertSame(1, $list['total']);
        $call = $list['items'][0];
        self::assertSame('1001', $call['source']);
        self::assertSame('1002', $call['original_destination']);
        self::assertSame('1003', $call['destination']);
        self::assertSame(80, $call['billsec']);
        self::assertStringContainsString('13:01:30', (string) $call['end_at']);
        $flow = $this->api('GET', '/api/v1/cdr/calls/' . $call['id'] . '/flow');
        self::assertContains('Blind transfer · 1003', array_column($flow['steps'], 'label'));
        self::assertSame('originator', $this->stepByType($flow['steps'], 'call.started')['role']);
    }

    public function testAttendedTransferMergesConsultLinkedidOntoOriginator(): void
    {
        $tid = $this->bootTenant('AttCdr', 'attcdr');
        $cel = static::getContainer()->get(InMemoryCelSource::class);
        $cel->push($this->cel(20, 'CHAN_START', 'orig-a', 'orig-a', '15550001111', '1005', 'PJSIP/trunk-a', $tid, '2026-09-18 14:00:00', [
            'Userfield' => 'sip=attcdr.sip.example.com;dir=inbound;did=18005550000',
            'Context' => 'tenant-attcdr-inbound',
        ]));
        $cel->push($this->cel(21, 'ANSWER', 'orig-a', 'orig-a', '15550001111', '1005', 'PJSIP/trunk-a', $tid, '2026-09-18 14:00:04'));
        $cel->push($this->cel(22, 'HOLD', 'orig-a', 'orig-a', '15550001111', '1005', 'PJSIP/trunk-a', $tid, '2026-09-18 14:00:20'));
        $cel->push($this->cel(23, 'CHAN_START', 'consult-a', 'consult-a', '1005', '1006', 'PJSIP/1005-consult', $tid, '2026-09-18 14:00:21', [
            'Context' => 'tenant-attcdr-from-internal',
        ]));
        $cel->push($this->cel(24, 'ANSWER', 'consult-a', 'consult-a', '1005', '1006', 'PJSIP/1005-consult', $tid, '2026-09-18 14:00:23'));
        $cel->push($this->cel(25, 'ATTENDEDTRANSFER', 'consult-a', 'consult-a', '1005', '1006', 'PJSIP/1005-consult', $tid, '2026-09-18 14:00:40', [
            'Extra' => '{"extension":"1006","transferee_channel_linkedid":"orig-a"}',
        ]));
        $cel->push($this->cel(26, 'HANGUP', 'consult-a', 'consult-a', '1005', '1006', 'PJSIP/1005-consult', $tid, '2026-09-18 14:00:40'));
        $cel->push($this->cel(27, 'UNHOLD', 'orig-a', 'orig-a', '15550001111', '1006', 'PJSIP/trunk-a', $tid, '2026-09-18 14:00:40'));
        $cel->push($this->cel(28, 'HANGUP', 'orig-a', 'orig-a', '15550001111', '1006', 'PJSIP/trunk-a', $tid, '2026-09-18 14:01:10'));
        static::getContainer()->get(EventManager::class)->runOnce();

        $list = $this->api('GET', '/api/v1/cdr/calls');
        self::assertSame(1, $list['total']);
        $call = $list['items'][0];
        self::assertSame('15550001111', $call['source']);
        self::assertSame('1005', $call['original_destination']);
        self::assertSame('1006', $call['destination']);
        self::assertSame('orig-a', $call['uniqueid']);
        self::assertSame('inbound', $call['direction']);
        self::assertSame(46, $call['billsec']);
        $flow = $this->api('GET', '/api/v1/cdr/calls/' . $call['id'] . '/flow');
        $types = array_column($flow['steps'], 'type');
        self::assertContains('call.attended_transfer', $types);
        self::assertContains('call.hold', $types);
        self::assertGreaterThan(1, count(array_filter($flow['steps'], static fn (array $s): bool => ($s['role'] ?? '') === 'peer')));
    }

    public function testAmiBlindTransferStillOneCradle(): void
    {
        $tid = $this->bootTenant('AmiXfer', 'amixfer');
        $bus = static::getContainer()->get(MemoryAmiEventBus::class);
        $bus->publish('CEL', [
            'EventName' => 'CHAN_START',
            'AccountCode' => $tid,
            'UniqueID' => 'xfer-1',
            'LinkedID' => 'xfer-1',
            'CallerIDnum' => '1001',
            'Exten' => '1002',
            'Channel' => 'PJSIP/flow-1001',
            'EventTime' => '2026-08-28 13:00:00',
        ], '2026-08-28 13:00:00');
        $bus->publish('BlindTransfer', [
            'AccountCode' => $tid,
            'Uniqueid' => 'xfer-1',
            'Linkedid' => 'xfer-1',
            'Extension' => '1003',
            'Context' => 'tenant-amixfer-transfer',
            'CallerIDNum' => '1001',
            'TransfererChannel' => 'PJSIP/flow-1001',
        ], '2026-08-28 13:00:05');
        $bus->publish('CEL', [
            'EventName' => 'HANGUP',
            'AccountCode' => $tid,
            'UniqueID' => 'xfer-1',
            'LinkedID' => 'xfer-1',
            'CallerIDnum' => '1001',
            'Exten' => '1003',
            'Channel' => 'PJSIP/flow-1001',
            'EventTime' => '2026-08-28 13:00:40',
        ], '2026-08-28 13:00:40');
        static::getContainer()->get(EventManager::class)->runOnce();

        $list = $this->api('GET', '/api/v1/cdr/calls');
        self::assertSame(1, $list['total']);
        self::assertSame('1003', $list['items'][0]['destination']);
        $flow = $this->api('GET', '/api/v1/cdr/calls/' . $list['items'][0]['id'] . '/flow');
        self::assertContains('Blind transfer · 1003', array_column($flow['steps'], 'label'));
    }

    private function bootTenant(string $name, string $slug): string
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $t = $this->api('POST', '/api/v1/tenants', ['name' => $name, 'slug' => $slug], [], $csrf);
        $tid = (string) $t['tenant']['id'];
        $csrf = (string) $t['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tid], [], $csrf);

        return $tid;
    }

    /**
     * @param array<string, mixed> $raw
     */
    private function cel(
        int $id,
        string $type,
        string $uniqueid,
        string $linkedid,
        string $cid,
        string $exten,
        string $channel,
        string $tid,
        string $when,
        array $raw = [],
    ): CelRow {
        return new CelRow($id, $type, $uniqueid, $linkedid, $cid, $exten, $channel, $tid, $when, $raw);
    }

    /**
     * @param list<array<string, mixed>> $steps
     * @return array<string, mixed>
     */
    private function stepByType(array $steps, string $type): array
    {
        foreach ($steps as $step) {
            if (($step['type'] ?? '') === $type) {
                return $step;
            }
        }
        self::fail('missing flow step ' . $type);
    }
}
