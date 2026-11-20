<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\EndpointWatch\Service;

/**
 * Interval walk over answered CDR rows for one tenant. +1 at start, -1 at hangup+1s.
 */
final class TrunkConcurrencySweep
{
    /**
     * @param list<array{start_ts: int, end_ts: int, trunk_id: string, inbound?: bool}> $rows
     * @return array{
     *   overall_peak: int,
     *   overall_peak_at: int|null,
     *   per_trunk: array<string, int>,
     *   per_trunk_peak_at: array<string, int|null>
     * }
     */
    public function walk(array $rows): array
    {
        $events = [];
        foreach ($rows as $row) {
            $start = (int) $row['start_ts'];
            $end = (int) $row['end_ts'];
            if ($start <= 0 || $end <= $start) {
                continue;
            }
            if (($end - $start) > 86400) {
                $end = $start + 86400;
            }
            $name = (string) $row['trunk_id'];
            if ($name === '') {
                continue;
            }
            $events[] = [$start, 1, $name];
            $events[] = [$end + 1, -1, $name];
        }
        usort($events, static function (array $a, array $b): int {
            if ($a[0] === $b[0]) {
                return $b[1] <=> $a[1];
            }

            return $a[0] <=> $b[0];
        });

        $current = [];
        $max = [];
        $maxAt = [];
        $overall = 0;
        $overallPeak = 0;
        $overallPeakAt = null;
        $i = 0;
        $n = count($events);
        while ($i < $n) {
            $ts = $events[$i][0];
            while ($i < $n && $events[$i][0] === $ts) {
                $name = $events[$i][2];
                $current[$name] = ($current[$name] ?? 0) + $events[$i][1];
                if ($current[$name] < 0) {
                    $current[$name] = 0;
                }
                $overall += $events[$i][1];
                if ($overall < 0) {
                    $overall = 0;
                }
                if (!isset($max[$name]) || $current[$name] > $max[$name]) {
                    $max[$name] = $current[$name];
                    $maxAt[$name] = $ts;
                }
                $i++;
            }
            if ($overall > $overallPeak) {
                $overallPeak = $overall;
                $overallPeakAt = $ts;
            }
        }

        return [
            'overall_peak' => $overallPeak,
            'overall_peak_at' => $overallPeakAt,
            'per_trunk' => $max,
            'per_trunk_peak_at' => $maxAt,
        ];
    }
}
