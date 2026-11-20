<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CDR\Tests;

use CaptainPbx\Modules\CDR\Service\CdrQos;
use PHPUnit\Framework\TestCase;

final class CdrQosTest extends TestCase
{
    public function testEmptyRtcpIsIgnored(): void
    {
        self::assertNull(CdrQos::fromPayload(['mos' => '']));
        self::assertNull(CdrQos::fromPayload(['mos' => '0']));
        self::assertNull(CdrQos::fromPayload(['mos' => '0.000000']));
        self::assertNull(CdrQos::fromPayload(['mos' => '150']));
        self::assertSame('unknown', CdrQos::quality(null));
        self::assertNull(CdrQos::mosFloat(null));
    }

    public function testParsesMosAndLossPercent(): void
    {
        $sample = CdrQos::fromPayload([
            'mos' => '3.21',
            'jitter' => '12.4',
            'lost' => '2',
            'rx' => '200',
            'rtt' => '41.6',
        ]);
        self::assertNotNull($sample);
        self::assertSame(321, $sample['mos_x100']);
        self::assertSame(12, $sample['rtp_jitter_ms']);
        self::assertSame(100, $sample['rtp_lost_x100']);
        self::assertSame(42, $sample['rtp_rtt_ms']);
        self::assertSame('poor', CdrQos::quality(321));
        self::assertSame('fair', CdrQos::quality(350));
        self::assertSame('good', CdrQos::quality(400));
        self::assertSame(3.21, CdrQos::mosFloat(321));
    }

    public function testConvertsAsteriskMesToMos(): void
    {
        $sample = CdrQos::fromPayload(['mos' => '82.146141', 'jitter' => '0', 'lost' => '16', 'rx' => '965']);
        self::assertNotNull($sample);
        self::assertSame(411, $sample['mos_x100']);
        self::assertSame(4.11, CdrQos::mosFloat(411));
        self::assertSame('good', CdrQos::quality(411));
        $poor = CdrQos::fromPayload(['mos' => '9.9']);
        self::assertNotNull($poor);
        self::assertSame(100, $poor['mos_x100']);
    }

    public function testMergeKeepsLowestMosAndHighestRtp(): void
    {
        $row = [
            'mos_x100' => 412,
            'rtp_jitter_ms' => 4,
            'rtp_lost_x100' => 10,
            'rtp_rtt_ms' => 8,
        ];
        $worse = CdrQos::fromPayload(['mos' => '3.10', 'jitter' => '20', 'lost' => '5', 'rx' => '100', 'rtt' => '50']);
        self::assertNotNull($worse);
        $patch = CdrQos::mergeIntoRow($row, $worse);
        self::assertSame(310, $patch['mos_x100']);
        self::assertSame(20, $patch['rtp_jitter_ms']);
        self::assertSame(500, $patch['rtp_lost_x100']);
        self::assertSame(50, $patch['rtp_rtt_ms']);

        $better = CdrQos::fromPayload(['mos' => '4.40', 'jitter' => '1', 'lost' => '0', 'rx' => '80', 'rtt' => '2']);
        self::assertNotNull($better);
        self::assertArrayNotHasKey('mos_x100', CdrQos::mergeIntoRow($row, $better));
    }
}
