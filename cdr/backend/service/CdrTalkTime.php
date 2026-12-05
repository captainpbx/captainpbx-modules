<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CDR\Service;

/**
 * Customer talk time for one originating channel: bridged intervals when
 * present, otherwise answer→end, minus park wait and hold.
 */
final class CdrTalkTime
{
    /**
     * @param list<array{type: string, occurred_at: string, uniqueid: string}> $events
     */
    public static function seconds(array $events, string $origUniqueid, string $answerAt, string $endAt): int
    {
        $answerTs = self::ts($answerAt);
        $endTs = self::ts($endAt);
        if ($answerTs === null || $endTs === null || $endTs <= $answerTs) {
            return 0;
        }
        $park = self::gaps(
            $events,
            ['call.parked', 'call.park_app'],
            ['call.unparked', 'call.park_giveup', 'call.park_timeout'],
            $origUniqueid,
            false,
            $endTs,
        );
        $hold = self::gaps($events, ['call.hold'], ['call.unhold'], $origUniqueid, true, $endTs);
        $bridges = self::gaps($events, ['call.bridged'], ['call.unbridged'], $origUniqueid, true, $endTs);
        // Talking with a voice agent happens outside any bridge but is still talk time.
        $ai = self::gaps($events, ['call.ai_start'], ['call.ai_end'], $origUniqueid, true, $endTs);
        $exclude = array_merge($park, $hold);
        if ($bridges !== []) {
            $talk = 0;
            foreach (array_merge($bridges, self::outside($ai, $bridges)) as [$from, $to]) {
                $talk += self::minusGaps($from, $to, $exclude);
            }

            return $talk;
        }

        return self::minusGaps($answerTs, $endTs, $exclude);
    }

    /**
     * @param list<string> $starts
     * @param list<string> $ends
     * @param list<array{type: string, occurred_at: string, uniqueid: string}> $events
     * @return list<array{0: int, 1: int}>
     */
    private static function gaps(
        array $events,
        array $starts,
        array $ends,
        string $origUniqueid,
        bool $matchOrig,
        int $endTs,
    ): array {
        $open = null;
        $out = [];
        foreach ($events as $event) {
            $uid = (string) ($event['uniqueid'] ?? '');
            if ($matchOrig && $origUniqueid !== '' && $uid !== '' && $uid !== $origUniqueid) {
                continue;
            }
            $type = (string) ($event['type'] ?? '');
            $ts = self::ts((string) ($event['occurred_at'] ?? ''));
            if ($ts === null) {
                continue;
            }
            if (in_array($type, $starts, true) && $open === null) {
                $open = $ts;
            }
            if (in_array($type, $ends, true) && $open !== null) {
                if ($ts > $open) {
                    $out[] = [$open, $ts];
                }
                $open = null;
            }
        }
        if ($open !== null && $endTs > $open) {
            $out[] = [$open, $endTs];
        }

        return $out;
    }

    /**
     * Parts of $spans that no bridge already covers.
     *
     * @param list<array{0: int, 1: int}> $spans
     * @param list<array{0: int, 1: int}> $bridges
     * @return list<array{0: int, 1: int}>
     */
    private static function outside(array $spans, array $bridges): array
    {
        foreach ($bridges as [$b0, $b1]) {
            $next = [];
            foreach ($spans as [$s0, $s1]) {
                if ($b1 <= $s0 || $b0 >= $s1) {
                    $next[] = [$s0, $s1];
                    continue;
                }
                if ($b0 > $s0) {
                    $next[] = [$s0, $b0];
                }
                if ($b1 < $s1) {
                    $next[] = [$b1, $s1];
                }
            }
            $spans = $next;
        }

        return $spans;
    }

    /**
     * @param list<array{0: int, 1: int}> $gaps
     */
    private static function minusGaps(int $from, int $to, array $gaps): int
    {
        $total = max(0, $to - $from);
        foreach ($gaps as [$g0, $g1]) {
            $a = max($from, $g0);
            $b = min($to, $g1);
            if ($b > $a) {
                $total -= $b - $a;
            }
        }

        return max(0, $total);
    }

    private static function ts(string $when): ?int
    {
        $when = trim($when);
        if ($when === '') {
            return null;
        }
        $t = strtotime($when);

        return $t === false ? null : $t;
    }
}
