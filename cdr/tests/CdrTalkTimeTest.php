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

    public function testTalkingWithAiBeforeATransferIsTalkTime(): void
    {
        $e = static fn (string $type, int $at): array => ['type' => $type, 'occurred_at' => gmdate('Y-m-d H:i:s', 1000 + $at), 'uniqueid' => 'u1'];
        $events = [$e('call.ai_start', 2), $e('call.ai_end', 62), $e('call.bridged', 80), $e('call.unbridged', 110)];
        $at = static fn (int $s): string => gmdate('Y-m-d H:i:s', 1000 + $s);
        self::assertSame(90, CdrTalkTime::seconds($events, 'u1', $at(0), $at(115)));
        self::assertSame(115, CdrTalkTime::seconds([$events[0], $events[1]], 'u1', $at(0), $at(115)));
        $covered = [$e('call.bridged', 0), $e('call.ai_start', 10), $e('call.ai_end', 20), $e('call.unbridged', 50)];
        self::assertSame(50, CdrTalkTime::seconds($covered, 'u1', $at(0), $at(50)));
    }
}
