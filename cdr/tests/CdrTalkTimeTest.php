<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CDR\Tests;

use CaptainPbx\Modules\CDR\Service\CdrTalkTime;
use PHPUnit\Framework\TestCase;

final class CdrTalkTimeTest extends TestCase
{
    public function testAnswerToHangupWithoutGaps(): void
    {
        self::assertSame(
            50,
            CdrTalkTime::seconds([], 'u1', '2026-09-18 12:00:04', '2026-09-18 12:00:54'),
        );
    }

    public function testSubtractsParkWait(): void
    {
        $events = [
            ['type' => 'call.parked', 'occurred_at' => '2026-09-18 12:00:14', 'uniqueid' => 'u1'],
            ['type' => 'call.unparked', 'occurred_at' => '2026-09-18 12:00:44', 'uniqueid' => 'u1'],
        ];
        self::assertSame(
            40,
            CdrTalkTime::seconds($events, 'u1', '2026-09-18 12:00:04', '2026-09-18 12:01:14'),
        );
    }

    public function testBridgesExcludeHold(): void
    {
        $events = [
            ['type' => 'call.bridged', 'occurred_at' => '2026-09-18 13:00:05', 'uniqueid' => 'u1'],
            ['type' => 'call.unbridged', 'occurred_at' => '2026-09-18 13:00:25', 'uniqueid' => 'u1'],
            ['type' => 'call.hold', 'occurred_at' => '2026-09-18 13:00:25', 'uniqueid' => 'u1'],
            ['type' => 'call.unhold', 'occurred_at' => '2026-09-18 13:00:40', 'uniqueid' => 'u1'],
            ['type' => 'call.bridged', 'occurred_at' => '2026-09-18 13:00:40', 'uniqueid' => 'u1'],
            ['type' => 'call.unbridged', 'occurred_at' => '2026-09-18 13:01:10', 'uniqueid' => 'u1'],
        ];
        self::assertSame(
            50,
            CdrTalkTime::seconds($events, 'u1', '2026-09-18 13:00:05', '2026-09-18 13:01:10'),
        );
    }
}
