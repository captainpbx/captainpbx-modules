<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Queuereports\Tests;

use CaptainPbx\Modules\Queuereports\Service\QueueReportMath;
use PHPUnit\Framework\TestCase;

final class QueueReportMathTest extends TestCase
{
    public function testServiceLevelIgnoresShortAbandons(): void
    {
        $rows = [
            ['disposition' => 'answered', 'wait_seconds' => 10, 'talk_seconds' => 60, 'offered_at' => '2026-09-12 10:00:00', 'queue_name' => 'Sales'],
            ['disposition' => 'answered', 'wait_seconds' => 40, 'talk_seconds' => 30, 'offered_at' => '2026-09-12 10:05:00', 'queue_name' => 'Sales'],
            ['disposition' => 'abandoned', 'wait_seconds' => 2, 'talk_seconds' => 0, 'offered_at' => '2026-09-12 10:06:00', 'queue_name' => 'Sales'],
            ['disposition' => 'abandoned', 'wait_seconds' => 45, 'talk_seconds' => 0, 'offered_at' => '2026-09-12 11:00:00', 'queue_name' => 'Support'],
        ];
        $kpis = QueueReportMath::kpis($rows, 20, 5);
        self::assertSame(4, $kpis['offered']);
        self::assertSame(2, $kpis['answered']);
        self::assertSame(1, $kpis['short_abandoned']);
        self::assertSame(1, $kpis['sl_answered']);
        self::assertEqualsWithDelta(1 / 3, $kpis['service_level'], 0.0001);
        self::assertSame(25, $kpis['asa_seconds']);
        self::assertSame(45, $kpis['aht_seconds']);

        $queues = QueueReportMath::byQueue($rows, 20, 5);
        self::assertSame('Sales', $queues[0]['queue']);
        self::assertSame(3, $queues[0]['offered']);
    }

    public function testTimeoutAndLeftCountAsAbandoned(): void
    {
        $rows = [
            ['disposition' => 'timeout', 'wait_seconds' => 40, 'talk_seconds' => 0, 'offered_at' => '2026-09-21 10:00:00', 'queue_name' => 'Sales'],
            ['disposition' => 'left', 'wait_seconds' => 25, 'talk_seconds' => 0, 'offered_at' => '2026-09-21 10:05:00', 'queue_name' => 'Sales'],
            ['disposition' => 'full', 'wait_seconds' => 0, 'talk_seconds' => 0, 'offered_at' => '2026-09-21 10:06:00', 'queue_name' => 'Sales'],
        ];
        $kpis = QueueReportMath::kpis($rows, 20, 5);
        self::assertSame(3, $kpis['offered']);
        self::assertSame(2, $kpis['abandoned']);
        self::assertSame(1, $kpis['overflow']);
        self::assertSame(0, $kpis['short_abandoned']);
        self::assertSame(33, $kpis['avg_abandon_wait']);
    }

    public function testClassifyAndMix(): void
    {
        self::assertSame('answered', QueueReportMath::classify('complete'));
        self::assertSame('abandoned', QueueReportMath::classify('timeout'));
        self::assertSame('abandoned', QueueReportMath::classify('left'));
        self::assertSame('overflow', QueueReportMath::classify('full'));
        self::assertSame('open', QueueReportMath::classify('waiting'));
        $mix = QueueReportMath::resultMix([
            ['disposition' => 'answered'],
            ['disposition' => 'timeout'],
            ['disposition' => 'abandoned'],
            ['disposition' => 'waiting'],
            ['disposition' => 'full'],
        ]);
        self::assertSame(
            [
                ['result' => 'answered', 'calls' => 1],
                ['result' => 'abandoned', 'calls' => 2],
                ['result' => 'overflow', 'calls' => 1],
                ['result' => 'other', 'calls' => 1],
            ],
            $mix,
        );
    }

    public function testWaitBucketsAndAgents(): void
    {
        $rows = [
            ['disposition' => 'answered', 'wait_seconds' => 8, 'talk_seconds' => 40, 'agent_interface' => 'PJSIP/1001'],
            ['disposition' => 'abandoned', 'wait_seconds' => 90, 'talk_seconds' => 0, 'agent_interface' => ''],
            ['disposition' => 'answered', 'wait_seconds' => 22, 'talk_seconds' => 20, 'agent_interface' => 'PJSIP/1001'],
        ];
        $buckets = QueueReportMath::waitBuckets($rows);
        self::assertSame('0_15', $buckets[0]['id']);
        self::assertSame(1, $buckets[0]['answered']);
        self::assertSame(1, $buckets[1]['answered']);
        self::assertSame(1, $buckets[3]['abandoned']);
        $agents = QueueReportMath::byAgent($rows);
        self::assertCount(1, $agents);
        self::assertSame('1001', $agents[0]['agent']);
        self::assertSame(2, $agents[0]['answered']);
        self::assertSame(30, $agents[0]['aht_seconds']);
    }

    public function testInterfaceNumberStripsQueueAgentLocal(): void
    {
        self::assertSame('1004', QueueReportMath::interfaceNumber('Local/1004@tenant-rrd-queue-agent/n'));
        self::assertSame('1004', QueueReportMath::interfaceNumber('PJSIP/1004-2-0000001a'));
        self::assertSame(
            'Sara (1004)',
            QueueReportMath::agentLabel(
                'Local/1004@tenant-rrd-queue-agent/n',
                [['id' => 'e1', 'number' => '1004', 'name' => 'Sara']],
            ),
        );
        self::assertSame('1004', QueueReportMath::agentLabel('Local/1004@tenant-rrd-queue-agent/n'));
    }

    public function testAgentJoinsPauseMissAndSession(): void
    {
        $dir = [['id' => 'ext1', 'number' => '1001', 'name' => 'Ada']];
        $calls = [
            ['disposition' => 'answered', 'wait_seconds' => 4, 'talk_seconds' => 120, 'agent_interface' => 'PJSIP/1001'],
        ];
        $attempts = [
            ['outcome' => 'miss', 'agent_interface' => 'Local/1001@from-internal'],
            ['outcome' => 'ring', 'agent_interface' => 'PJSIP/1001'],
        ];
        $pauses = [
            ['extension_id' => 'ext1', 'started_at' => '2026-09-12 10:00:00', 'ended_at' => '2026-09-12 10:10:00'],
        ];
        $members = [
            ['kind' => 'login', 'extension_id' => 'ext1', 'interface' => '', 'occurred_at' => '2026-09-12 09:00:00'],
            ['kind' => 'unpause', 'extension_id' => 'ext1', 'interface' => '', 'occurred_at' => '2026-09-12 10:10:00'],
            ['kind' => 'logout', 'extension_id' => 'ext1', 'interface' => '', 'occurred_at' => '2026-09-12 11:00:00'],
        ];
        $agents = QueueReportMath::byAgent(
            $calls,
            $attempts,
            $pauses,
            $members,
            $dir,
            '2026-09-12 09:00:00',
            '2026-09-12 11:00:00',
        );
        self::assertCount(1, $agents);
        self::assertSame('Ada (1001)', $agents[0]['agent']);
        self::assertSame(1, $agents[0]['answered']);
        self::assertSame(1, $agents[0]['missed']);
        self::assertSame(2, $agents[0]['rings']);
        self::assertSame(1, $agents[0]['pauses']);
        self::assertSame(600, $agents[0]['pause_seconds']);
        self::assertSame(1, $agents[0]['unpauses']);
        self::assertSame(1, $agents[0]['logins']);
        self::assertSame(7200, $agents[0]['session_seconds']);
        $roll = QueueReportMath::agentRollup($agents);
        self::assertSame(1, $roll['missed']);
        self::assertSame(1, $roll['unpauses']);
        self::assertSame(120, $roll['talk_seconds']);
    }

    public function testVolumeFillsEmptyHours(): void
    {
        $rows = [
            ['disposition' => 'answered', 'wait_seconds' => 5, 'talk_seconds' => 10, 'offered_at' => '2026-09-12 10:12:00'],
        ];
        $vol = QueueReportMath::volume($rows, '2026-09-12 09:00:00', '2026-09-12 11:30:00', 20);
        self::assertSame(['2026-09-12 09:00', '2026-09-12 10:00', '2026-09-12 11:00'], array_column($vol, 'bucket'));
        self::assertSame(1, $vol[1]['answered']);
        self::assertSame(1, $vol[1]['sl_answered']);
        self::assertSame(0, $vol[0]['offered']);
    }

    public function testWaitPercentilesAndTalkBuckets(): void
    {
        $rows = [
            ['disposition' => 'answered', 'wait_seconds' => 5, 'talk_seconds' => 20],
            ['disposition' => 'answered', 'wait_seconds' => 10, 'talk_seconds' => 45],
            ['disposition' => 'answered', 'wait_seconds' => 40, 'talk_seconds' => 200],
            ['disposition' => 'abandoned', 'wait_seconds' => 90, 'talk_seconds' => 0],
        ];
        $p = QueueReportMath::waitPercentiles($rows, 'answered');
        self::assertSame(3, $p['samples']);
        self::assertSame(10, $p['p50']);
        self::assertSame(40, $p['p95']);
        $talk = QueueReportMath::talkBuckets($rows);
        self::assertSame(1, $talk[0]['calls']);
        self::assertSame(1, $talk[1]['calls']);
        self::assertSame(0, $talk[2]['calls']);
        self::assertSame(1, $talk[3]['calls']);
    }

    public function testPeriodDeltaAndSlaBreaches(): void
    {
        $current = ['offered' => 100, 'answered' => 80, 'abandoned' => 20, 'answer_rate' => 0.8, 'service_level' => 0.7, 'asa_seconds' => 12, 'aht_seconds' => 90, 'max_wait' => 60];
        $prior = ['offered' => 50, 'answered' => 40, 'abandoned' => 10, 'answer_rate' => 0.8, 'service_level' => 0.9, 'asa_seconds' => 10, 'aht_seconds' => 80, 'max_wait' => 40];
        $delta = QueueReportMath::periodDelta($current, $prior);
        self::assertSame(100, $delta['offered']['current']);
        self::assertEqualsWithDelta(1.0, $delta['offered']['delta'], 0.0001);
        $breaches = QueueReportMath::slaBreaches([
            ['disposition' => 'answered', 'wait_seconds' => 25, 'talk_seconds' => 30, 'offered_at' => '2026-09-12 10:00:00'],
            ['disposition' => 'answered', 'wait_seconds' => 5, 'talk_seconds' => 30, 'offered_at' => '2026-09-12 10:01:00'],
            ['disposition' => 'abandoned', 'wait_seconds' => 40, 'talk_seconds' => 0, 'offered_at' => '2026-09-12 10:02:00'],
        ], 20);
        self::assertCount(2, $breaches);
        self::assertSame('late_answer', $breaches[0]['breach']);
    }

    public function testPauseByAgentReason(): void
    {
        $dir = [['id' => 'ext1', 'number' => '1001', 'name' => 'Ada']];
        $pauses = [
            ['extension_id' => 'ext1', 'reason' => 'break', 'started_at' => '2026-09-12 10:00:00', 'ended_at' => '2026-09-12 10:10:00'],
            ['extension_id' => 'ext1', 'reason' => 'break', 'started_at' => '2026-09-12 11:00:00', 'ended_at' => '2026-09-12 11:05:00'],
            ['extension_id' => 'ext1', 'reason' => 'lunch', 'started_at' => '2026-09-12 12:00:00', 'ended_at' => '2026-09-12 12:30:00'],
            ['extension_id' => 'ext2', 'reason' => 'break', 'started_at' => '2026-09-12 10:00:00', 'ended_at' => '2026-09-12 10:20:00'],
        ];
        $out = QueueReportMath::pauseByAgentReason(
            $pauses,
            $dir,
            '2026-09-12 09:00:00',
            '2026-09-12 13:00:00',
            ['break' => 'Break', 'lunch' => 'Lunch'],
        );
        self::assertCount(2, $out['agents']);
        self::assertSame('Ada (1001)', $out['agents'][0]['agent']);
        self::assertSame(3, $out['agents'][0]['pauses']);
        self::assertSame(2700, $out['agents'][0]['pause_seconds']);
        self::assertSame('lunch', $out['agents'][0]['by_reason'][0]['code']);
        self::assertSame(1800, $out['agents'][0]['by_reason'][0]['seconds']);
        self::assertSame('Break', $out['agents'][0]['by_reason'][1]['label']);
        self::assertCount(3, $out['rows']);

        $one = QueueReportMath::pauseByAgentReason(
            $pauses,
            $dir,
            '2026-09-12 09:00:00',
            '2026-09-12 13:00:00',
            ['break' => 'Break', 'lunch' => 'Lunch'],
            'ext1',
        );
        self::assertCount(1, $one['agents']);
        self::assertCount(2, $one['rows']);
    }
}
