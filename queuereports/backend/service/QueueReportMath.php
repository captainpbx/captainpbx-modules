<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Queuereports\Service;

/**
 * Supervisor KPIs from queue call-visit facts (not a live board).
 */
final class QueueReportMath
{
    public const WAIT_BUCKETS = [
        ['id' => '0_15', 'label' => '0–15s', 'min' => 0, 'max' => 15],
        ['id' => '15_30', 'label' => '15–30s', 'min' => 15, 'max' => 30],
        ['id' => '30_60', 'label' => '30–60s', 'min' => 30, 'max' => 60],
        ['id' => '60_120', 'label' => '60–120s', 'min' => 60, 'max' => 120],
        ['id' => '120_plus', 'label' => '120s+', 'min' => 120, 'max' => null],
    ];

    public static function classify(string $disposition): string
    {
        $d = strtolower(trim($disposition));

        return match ($d) {
            'answered', 'complete' => 'answered',
            'abandoned', 'timeout', 'left' => 'abandoned',
            'full', 'empty', 'key', 'dumped' => 'overflow',
            'waiting' => 'open',
            default => 'other',
        };
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array<string, mixed>
     */
    public static function kpis(array $rows, int $slaSeconds, int $shortAbandonSeconds): array
    {
        $offered = 0;
        $answered = 0;
        $abandoned = 0;
        $short = 0;
        $overflow = 0;
        $slHit = 0;
        $waitAnswered = 0;
        $waitAbandoned = 0;
        $talkAnswered = 0;
        $maxWait = 0;
        foreach ($rows as $row) {
            ++$offered;
            $wait = max(0, (int) ($row['wait_seconds'] ?? 0));
            $talk = max(0, (int) ($row['talk_seconds'] ?? 0));
            $maxWait = max($maxWait, $wait);
            $class = self::classify((string) ($row['disposition'] ?? ''));
            if ($class === 'answered') {
                ++$answered;
                $waitAnswered += $wait;
                $talkAnswered += $talk;
                if ($wait <= $slaSeconds) {
                    ++$slHit;
                }
            } elseif ($class === 'abandoned') {
                ++$abandoned;
                if ($wait < $shortAbandonSeconds) {
                    ++$short;
                } else {
                    $waitAbandoned += $wait;
                }
            } elseif ($class === 'overflow') {
                ++$overflow;
            }
        }
        $denom = max(0, $offered - $short);
        $longAbandon = max(0, $abandoned - $short);

        return [
            'offered' => $offered,
            'answered' => $answered,
            'abandoned' => $abandoned,
            'short_abandoned' => $short,
            'overflow' => $overflow,
            'answer_rate' => $offered > 0 ? round($answered / $offered, 4) : 0.0,
            'service_level' => $denom > 0 ? round($slHit / $denom, 4) : 0.0,
            'sl_answered' => $slHit,
            'asa_seconds' => $answered > 0 ? (int) round($waitAnswered / $answered) : 0,
            'avg_abandon_wait' => $longAbandon > 0 ? (int) round($waitAbandoned / $longAbandon) : 0,
            'aht_seconds' => $answered > 0 ? (int) round($talkAnswered / $answered) : 0,
            'talk_seconds' => $talkAnswered,
            'max_wait' => $maxWait,
            'sla_seconds' => $slaSeconds,
            'short_abandon_seconds' => $shortAbandonSeconds,
        ];
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array{bucket: string, answered: int, abandoned: int, overflow: int, offered: int, sl_answered: int}>
     */
    public static function volume(array $rows, string $from, string $to, int $slaSeconds): array
    {
        $start = strtotime($from) ?: time();
        $end = strtotime($to) ?: time();
        $hourly = ($end - $start) <= 172800;
        $fmt = $hourly ? 'Y-m-d H:00' : 'Y-m-d';
        $step = $hourly ? '+1 hour' : '+1 day';
        $map = [];
        $cursor = $hourly ? strtotime(date('Y-m-d H:00:00', $start)) : strtotime(date('Y-m-d', $start));
        $last = $hourly ? strtotime(date('Y-m-d H:00:00', $end)) : strtotime(date('Y-m-d', $end));
        while ($cursor !== false && $cursor <= $last) {
            $key = date($fmt, $cursor);
            $map[$key] = ['bucket' => $key, 'answered' => 0, 'abandoned' => 0, 'overflow' => 0, 'offered' => 0, 'sl_answered' => 0];
            $cursor = strtotime($step, $cursor);
        }
        foreach ($rows as $row) {
            $ts = strtotime((string) ($row['offered_at'] ?? '')) ?: $start;
            $key = date($fmt, $ts);
            if (!isset($map[$key])) {
                $map[$key] = ['bucket' => $key, 'answered' => 0, 'abandoned' => 0, 'overflow' => 0, 'offered' => 0, 'sl_answered' => 0];
            }
            ++$map[$key]['offered'];
            $class = self::classify((string) ($row['disposition'] ?? ''));
            $wait = max(0, (int) ($row['wait_seconds'] ?? 0));
            if ($class === 'answered') {
                ++$map[$key]['answered'];
                if ($wait <= $slaSeconds) {
                    ++$map[$key]['sl_answered'];
                }
            } elseif ($class === 'abandoned') {
                ++$map[$key]['abandoned'];
            } elseif ($class === 'overflow') {
                ++$map[$key]['overflow'];
            }
        }
        ksort($map);

        return array_values($map);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array{id: string, label: string, answered: int, abandoned: int, total: int}>
     */
    public static function waitBuckets(array $rows): array
    {
        $out = [];
        foreach (self::WAIT_BUCKETS as $bucket) {
            $out[$bucket['id']] = [
                'id' => $bucket['id'],
                'label' => $bucket['label'],
                'answered' => 0,
                'abandoned' => 0,
                'total' => 0,
            ];
        }
        foreach ($rows as $row) {
            $wait = max(0, (int) ($row['wait_seconds'] ?? 0));
            $class = self::classify((string) ($row['disposition'] ?? ''));
            $id = self::bucketId($wait);
            if ($class === 'answered') {
                ++$out[$id]['answered'];
            } elseif ($class === 'abandoned') {
                ++$out[$id]['abandoned'];
            }
            ++$out[$id]['total'];
        }

        return array_values($out);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array{result: string, calls: int}>
     */
    public static function resultMix(array $rows): array
    {
        $counts = ['answered' => 0, 'abandoned' => 0, 'overflow' => 0, 'other' => 0];
        foreach ($rows as $row) {
            $class = self::classify((string) ($row['disposition'] ?? ''));
            if (!isset($counts[$class])) {
                $class = 'other';
            }
            ++$counts[$class];
        }
        $out = [];
        foreach ($counts as $result => $calls) {
            if ($calls > 0) {
                $out[] = ['result' => $result, 'calls' => $calls];
            }
        }

        return $out;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    public static function byQueue(array $rows, int $slaSeconds, int $shortAbandonSeconds): array
    {
        $groups = [];
        foreach ($rows as $row) {
            $name = (string) ($row['queue_name'] ?? '');
            if ($name === '') {
                $name = '—';
            }
            $groups[$name][] = $row;
        }
        $out = [];
        foreach ($groups as $name => $group) {
            $kpis = self::kpis($group, $slaSeconds, $shortAbandonSeconds);
            $out[] = array_merge(['queue' => $name], $kpis);
        }
        usort($out, static fn (array $a, array $b): int => $b['offered'] <=> $a['offered']);

        return $out;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param list<array<string, mixed>> $attempts
     * @param list<array<string, mixed>> $pauses
     * @param list<array<string, mixed>> $members
     * @param list<array{id?: string, number?: string, name?: string}> $directory
     * @return list<array<string, mixed>>
     */
    public static function byAgent(
        array $rows,
        array $attempts = [],
        array $pauses = [],
        array $members = [],
        array $directory = [],
        string $from = '',
        string $to = '',
    ): array {
        $index = self::directoryIndex($directory);
        $agents = [];
        $waitBy = [];
        $eventsBy = [];
        foreach ($rows as $row) {
            if (self::classify((string) ($row['disposition'] ?? '')) !== 'answered') {
                continue;
            }
            $id = self::agentIdentity((string) ($row['agent_interface'] ?? ''), '', $index);
            $bucket = self::agentBucket($agents, $id);
            ++$bucket['answered'];
            $bucket['talk_seconds'] += max(0, (int) ($row['talk_seconds'] ?? 0));
            $waitBy[$id['key']] = ($waitBy[$id['key']] ?? 0) + max(0, (int) ($row['wait_seconds'] ?? 0));
            $agents[$id['key']] = $bucket;
        }
        foreach ($attempts as $row) {
            $id = self::agentIdentity((string) ($row['agent_interface'] ?? ''), '', $index);
            $bucket = self::agentBucket($agents, $id);
            $outcome = strtolower(trim((string) ($row['outcome'] ?? '')));
            ++$bucket['rings'];
            if ($outcome === 'miss') {
                ++$bucket['missed'];
            }
            $agents[$id['key']] = $bucket;
        }
        $now = time();
        foreach ($pauses as $row) {
            $id = self::agentIdentity('', (string) ($row['extension_id'] ?? ''), $index);
            $bucket = self::agentBucket($agents, $id);
            $ended = $row['ended_at'] ?? null;
            $open = $ended === null || $ended === '';
            $seconds = self::overlapSeconds((string) ($row['started_at'] ?? ''), $open ? null : (string) $ended, $from, $to, $now);
            if ($seconds <= 0 && !$open) {
                continue;
            }
            ++$bucket['pauses'];
            $bucket['pause_seconds'] += $seconds;
            if ($open) {
                ++$bucket['open_pauses'];
            }
            $agents[$id['key']] = $bucket;
        }
        foreach ($members as $row) {
            $id = self::agentIdentity((string) ($row['interface'] ?? ''), (string) ($row['extension_id'] ?? ''), $index);
            $bucket = self::agentBucket($agents, $id);
            $kind = strtolower(trim((string) ($row['kind'] ?? '')));
            if ($kind === 'unpause') {
                ++$bucket['unpauses'];
            } elseif ($kind === 'login') {
                ++$bucket['logins'];
            } elseif ($kind === 'logout') {
                ++$bucket['logouts'];
            }
            if ($kind === 'login' || $kind === 'logout') {
                $eventsBy[$id['key']][] = ['kind' => $kind, 'at' => (string) ($row['occurred_at'] ?? '')];
            }
            $agents[$id['key']] = $bucket;
        }
        $out = [];
        foreach ($agents as $key => $bucket) {
            $n = (int) $bucket['answered'];
            $bucket['aht_seconds'] = $n > 0 ? (int) round($bucket['talk_seconds'] / $n) : 0;
            $bucket['avg_wait'] = $n > 0 ? (int) round(($waitBy[$key] ?? 0) / $n) : 0;
            $bucket['session_seconds'] = self::sessionSeconds($eventsBy[$key] ?? [], $from, $to, $now);
            $out[] = $bucket;
        }
        usort($out, static function (array $a, array $b): int {
            return $b['answered'] <=> $a['answered']
                ?: $b['pause_seconds'] <=> $a['pause_seconds']
                ?: $b['missed'] <=> $a['missed'];
        });

        return $out;
    }

    /**
     * @param list<array<string, mixed>> $agents
     * @return array{missed: int, pauses: int, pause_seconds: int, open_pauses: int, unpauses: int, logins: int, talk_seconds: int}
     */
    public static function agentRollup(array $agents): array
    {
        $missed = 0;
        $pauses = 0;
        $pauseSeconds = 0;
        $open = 0;
        $unpauses = 0;
        $logins = 0;
        $talk = 0;
        foreach ($agents as $row) {
            $missed += (int) ($row['missed'] ?? 0);
            $pauses += (int) ($row['pauses'] ?? 0);
            $pauseSeconds += (int) ($row['pause_seconds'] ?? 0);
            $open += (int) ($row['open_pauses'] ?? 0);
            $unpauses += (int) ($row['unpauses'] ?? 0);
            $logins += (int) ($row['logins'] ?? 0);
            $talk += (int) ($row['talk_seconds'] ?? 0);
        }

        return [
            'missed' => $missed,
            'pauses' => $pauses,
            'pause_seconds' => $pauseSeconds,
            'open_pauses' => $open,
            'unpauses' => $unpauses,
            'logins' => $logins,
            'talk_seconds' => $talk,
        ];
    }

    /**
     * @param list<array{id?: string, number?: string, name?: string}> $directory
     * @return array{by_id: array<string, array{id: string, number: string, name: string}>, by_number: array<string, array{id: string, number: string, name: string}>}
     */
    private static function directoryIndex(array $directory): array
    {
        $byId = [];
        $byNumber = [];
        foreach ($directory as $row) {
            $item = [
                'id' => (string) ($row['id'] ?? ''),
                'number' => (string) ($row['number'] ?? ''),
                'name' => (string) ($row['name'] ?? ''),
            ];
            if ($item['id'] !== '') {
                $byId[$item['id']] = $item;
            }
            if ($item['number'] !== '') {
                $byNumber[$item['number']] = $item;
            }
        }

        return ['by_id' => $byId, 'by_number' => $byNumber];
    }

    /**
     * @param array{by_id: array<string, array{id: string, number: string, name: string}>, by_number: array<string, array{id: string, number: string, name: string}>} $index
     * @return array{key: string, agent: string}
     */
    public static function agentIdentity(string $interface, string $extensionId, array $index): array
    {
        $ext = trim($extensionId);
        if ($ext !== '' && isset($index['by_id'][$ext])) {
            return self::identityFromDir($index['by_id'][$ext], $ext);
        }
        $num = self::interfaceNumber($interface);
        if ($num !== '' && isset($index['by_number'][$num])) {
            return self::identityFromDir($index['by_number'][$num], $num);
        }
        if ($num !== '') {
            return ['key' => $num, 'agent' => $num];
        }
        if ($ext !== '') {
            return ['key' => $ext, 'agent' => $ext];
        }

        return ['key' => '—', 'agent' => '—'];
    }

    public static function interfaceNumber(string $interface): string
    {
        $iface = trim($interface);
        if ($iface === '') {
            return '';
        }
        // Local/1004@tenant-rrd-queue-agent/n  ·  PJSIP/1004-2-…
        if (preg_match('#(?:PJSIP|SIP|Local)/([^@/;]+)#i', $iface, $match) === 1) {
            $token = $match[1];
            // Optional device index (-2) and Asterisk's 8-hex channel id (-0000001a).
            if (preg_match('/^([0-9]{2,8})(?:-\d{1,3})?(?:-[0-9a-f]{8})?$/i', $token, $num) === 1) {
                return $num[1];
            }

            return $token;
        }
        if (preg_match('/^([0-9]{2,8})$/', $iface, $num) === 1) {
            return $num[1];
        }

        return $iface;
    }

    /**
     * Human label for a stored AMI interface (extension number or directory name).
     *
     * @param list<array{id?: string, number?: string, name?: string}> $directory
     */
    public static function agentLabel(string $interface, array $directory = []): string
    {
        return self::agentIdentity($interface, '', self::directoryIndex($directory))['agent'];
    }

    /**
     * @param array{id: string, number: string, name: string} $row
     * @return array{key: string, agent: string}
     */
    private static function identityFromDir(array $row, string $fallback): array
    {
        $number = $row['number'] !== '' ? $row['number'] : $fallback;
        $name = trim($row['name']);
        $label = $name !== '' && $name !== $number ? $name . ' (' . $number . ')' : $number;

        return ['key' => $number, 'agent' => $label];
    }

    /**
     * @param array<string, array<string, mixed>> $agents
     * @param array{key: string, agent: string} $id
     * @return array<string, mixed>
     */
    private static function agentBucket(array $agents, array $id): array
    {
        if (isset($agents[$id['key']])) {
            return $agents[$id['key']];
        }

        return [
            'key' => $id['key'],
            'agent' => $id['agent'],
            'answered' => 0,
            'missed' => 0,
            'rings' => 0,
            'talk_seconds' => 0,
            'aht_seconds' => 0,
            'avg_wait' => 0,
            'pauses' => 0,
            'pause_seconds' => 0,
            'open_pauses' => 0,
            'unpauses' => 0,
            'logins' => 0,
            'logouts' => 0,
            'session_seconds' => 0,
        ];
    }

    public static function overlapSeconds(string $start, ?string $end, string $from, string $to, int $now): int
    {
        $a = strtotime($start) ?: 0;
        if ($a <= 0) {
            return 0;
        }
        $b = ($end === null || $end === '') ? $now : (strtotime($end) ?: $now);
        $fromTs = $from !== '' ? (strtotime($from) ?: $a) : $a;
        $toTs = $to !== '' ? (strtotime($to) ?: $b) : $b;
        $lo = max($a, $fromTs);
        $hi = min($b, $toTs);

        return max(0, $hi - $lo);
    }

    /**
     * @param list<array{kind: string, at: string}> $events
     */
    private static function sessionSeconds(array $events, string $from, string $to, int $now): int
    {
        usort($events, static fn (array $a, array $b): int => strcmp($a['at'], $b['at']));
        $open = null;
        $total = 0;
        foreach ($events as $event) {
            $at = (string) $event['at'];
            if ($event['kind'] === 'login') {
                $open = $at;
            } elseif ($event['kind'] === 'logout' && $open !== null) {
                $total += self::overlapSeconds($open, $at, $from, $to, $now);
                $open = null;
            }
        }
        if ($open !== null) {
            $total += self::overlapSeconds($open, null, $from, $to, $now);
        }

        return $total;
    }

    private static function bucketId(int $wait): string
    {
        foreach (self::WAIT_BUCKETS as $bucket) {
            $max = $bucket['max'];
            if ($wait >= $bucket['min'] && ($max === null || $wait < $max)) {
                return $bucket['id'];
            }
        }

        return '120_plus';
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array{p50: int, p90: int, p95: int, samples: int}
     */
    public static function waitPercentiles(array $rows, string $classFilter = 'answered'): array
    {
        $waits = [];
        foreach ($rows as $row) {
            $class = self::classify((string) ($row['disposition'] ?? ''));
            if ($classFilter === 'answered' && $class !== 'answered') {
                continue;
            }
            if ($classFilter === 'abandoned' && $class !== 'abandoned') {
                continue;
            }
            $waits[] = max(0, (int) ($row['wait_seconds'] ?? 0));
        }
        sort($waits);
        $n = count($waits);
        if ($n === 0) {
            return ['p50' => 0, 'p90' => 0, 'p95' => 0, 'samples' => 0];
        }

        return [
            'p50' => self::percentile($waits, 0.50),
            'p90' => self::percentile($waits, 0.90),
            'p95' => self::percentile($waits, 0.95),
            'samples' => $n,
        ];
    }

    /** @param list<int> $sorted */
    private static function percentile(array $sorted, float $p): int
    {
        $n = count($sorted);
        if ($n === 0) {
            return 0;
        }
        $idx = (int) max(0, min($n - 1, (int) ceil($p * $n) - 1));

        return $sorted[$idx];
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array{id: string, label: string, calls: int}>
     */
    public static function talkBuckets(array $rows): array
    {
        $defs = [
            ['id' => '0_30', 'label' => '0–30s', 'min' => 0, 'max' => 30],
            ['id' => '30_60', 'label' => '30–60s', 'min' => 30, 'max' => 60],
            ['id' => '60_180', 'label' => '1–3m', 'min' => 60, 'max' => 180],
            ['id' => '180_600', 'label' => '3–10m', 'min' => 180, 'max' => 600],
            ['id' => '600_plus', 'label' => '10m+', 'min' => 600, 'max' => null],
        ];
        $out = [];
        foreach ($defs as $d) {
            $out[$d['id']] = ['id' => $d['id'], 'label' => $d['label'], 'calls' => 0];
        }
        foreach ($rows as $row) {
            if (self::classify((string) ($row['disposition'] ?? '')) !== 'answered') {
                continue;
            }
            $talk = max(0, (int) ($row['talk_seconds'] ?? 0));
            foreach ($defs as $d) {
                if ($talk >= $d['min'] && ($d['max'] === null || $talk < $d['max'])) {
                    ++$out[$d['id']]['calls'];
                    break;
                }
            }
        }

        return array_values($out);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array{hour: int, label: string, offered: int, answered: int, abandoned: int, overflow: int, sl_answered: int, service_level: float}>
     */
    public static function byHourOfDay(array $rows, int $slaSeconds, int $shortAbandonSeconds): array
    {
        $map = [];
        for ($h = 0; $h < 24; ++$h) {
            $map[$h] = ['hour' => $h, 'label' => sprintf('%02d:00', $h), 'rows' => []];
        }
        foreach ($rows as $row) {
            $ts = strtotime((string) ($row['offered_at'] ?? '')) ?: 0;
            $h = $ts > 0 ? (int) date('G', $ts) : 0;
            $map[$h]['rows'][] = $row;
        }
        $out = [];
        foreach ($map as $h => $bucket) {
            $kpis = self::kpis($bucket['rows'], $slaSeconds, $shortAbandonSeconds);
            $out[] = [
                'hour' => $h,
                'label' => $bucket['label'],
                'offered' => $kpis['offered'],
                'answered' => $kpis['answered'],
                'abandoned' => $kpis['abandoned'],
                'overflow' => $kpis['overflow'],
                'sl_answered' => $kpis['sl_answered'],
                'service_level' => $kpis['service_level'],
            ];
        }

        return $out;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array{dow: int, label: string, offered: int, answered: int, abandoned: int, overflow: int, service_level: float}>
     */
    public static function byDayOfWeek(array $rows, int $slaSeconds, int $shortAbandonSeconds): array
    {
        $labels = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
        $map = [];
        for ($d = 0; $d < 7; ++$d) {
            $map[$d] = ['dow' => $d, 'label' => $labels[$d], 'rows' => []];
        }
        foreach ($rows as $row) {
            $ts = strtotime((string) ($row['offered_at'] ?? '')) ?: 0;
            $d = $ts > 0 ? (int) date('w', $ts) : 0;
            $map[$d]['rows'][] = $row;
        }
        $out = [];
        foreach ($map as $d => $bucket) {
            $kpis = self::kpis($bucket['rows'], $slaSeconds, $shortAbandonSeconds);
            $out[] = [
                'dow' => $d,
                'label' => $bucket['label'],
                'offered' => $kpis['offered'],
                'answered' => $kpis['answered'],
                'abandoned' => $kpis['abandoned'],
                'overflow' => $kpis['overflow'],
                'service_level' => $kpis['service_level'],
            ];
        }

        return $out;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array{dow: int, hour: int, offered: int, service_level: float}>
     */
    public static function heatmap(array $rows, int $slaSeconds, int $shortAbandonSeconds): array
    {
        $cells = [];
        for ($d = 0; $d < 7; ++$d) {
            for ($h = 0; $h < 24; ++$h) {
                $cells[$d][$h] = [];
            }
        }
        foreach ($rows as $row) {
            $ts = strtotime((string) ($row['offered_at'] ?? '')) ?: 0;
            if ($ts <= 0) {
                continue;
            }
            $d = (int) date('w', $ts);
            $h = (int) date('G', $ts);
            $cells[$d][$h][] = $row;
        }
        $out = [];
        for ($d = 0; $d < 7; ++$d) {
            for ($h = 0; $h < 24; ++$h) {
                $kpis = self::kpis($cells[$d][$h], $slaSeconds, $shortAbandonSeconds);
                $out[] = [
                    'dow' => $d,
                    'hour' => $h,
                    'offered' => $kpis['offered'],
                    'service_level' => $kpis['service_level'],
                ];
            }
        }

        return $out;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array{peak_offered_bucket: string, peak_offered: int, peak_wait: int, peak_talk: int}
     */
    public static function periodPeaks(array $rows, string $from, string $to): array
    {
        $volume = self::volume($rows, $from, $to, 20);
        $peakBucket = '';
        $peakOffered = 0;
        foreach ($volume as $point) {
            if ((int) $point['offered'] > $peakOffered) {
                $peakOffered = (int) $point['offered'];
                $peakBucket = (string) $point['bucket'];
            }
        }
        $maxWait = 0;
        $maxTalk = 0;
        foreach ($rows as $row) {
            $maxWait = max($maxWait, max(0, (int) ($row['wait_seconds'] ?? 0)));
            if (self::classify((string) ($row['disposition'] ?? '')) === 'answered') {
                $maxTalk = max($maxTalk, max(0, (int) ($row['talk_seconds'] ?? 0)));
            }
        }

        return [
            'peak_offered_bucket' => $peakBucket,
            'peak_offered' => $peakOffered,
            'peak_wait' => $maxWait,
            'peak_talk' => $maxTalk,
        ];
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    public static function slaBreaches(array $rows, int $slaSeconds, int $limit = 200): array
    {
        $out = [];
        foreach ($rows as $row) {
            $wait = max(0, (int) ($row['wait_seconds'] ?? 0));
            $class = self::classify((string) ($row['disposition'] ?? ''));
            $lateAnswer = $class === 'answered' && $wait > $slaSeconds;
            $lateAbandon = $class === 'abandoned' && $wait > $slaSeconds;
            if (!$lateAnswer && !$lateAbandon) {
                continue;
            }
            $row['breach'] = $lateAnswer ? 'late_answer' : 'late_abandon';
            $out[] = $row;
            if (count($out) >= $limit) {
                break;
            }
        }

        return $out;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    public static function ahtOutliers(array $rows, int $limit = 100): array
    {
        $answered = [];
        foreach ($rows as $row) {
            if (self::classify((string) ($row['disposition'] ?? '')) === 'answered') {
                $answered[] = $row;
            }
        }
        if ($answered === []) {
            return [];
        }
        $talks = array_map(static fn (array $r): int => max(0, (int) ($r['talk_seconds'] ?? 0)), $answered);
        sort($talks);
        $p10 = self::percentile($talks, 0.10);
        $p90 = self::percentile($talks, 0.90);
        $out = [];
        foreach ($answered as $row) {
            $talk = max(0, (int) ($row['talk_seconds'] ?? 0));
            if ($talk <= $p10 || $talk >= $p90) {
                $row['outlier'] = $talk <= $p10 ? 'short' : 'long';
                $out[] = $row;
            }
        }
        usort($out, static fn (array $a, array $b): int => ((int) ($b['talk_seconds'] ?? 0)) <=> ((int) ($a['talk_seconds'] ?? 0)));

        return array_slice($out, 0, $limit);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param list<array{id?: string, number?: string, name?: string}> $directory
     * @return list<array{agent: string, queue: string, answered: int, talk_seconds: int, aht_seconds: int}>
     */
    public static function agentByQueue(array $rows, array $directory = []): array
    {
        $index = self::directoryIndex($directory);
        $map = [];
        foreach ($rows as $row) {
            if (self::classify((string) ($row['disposition'] ?? '')) !== 'answered') {
                continue;
            }
            $id = self::agentIdentity((string) ($row['agent_interface'] ?? ''), '', $index);
            $queue = (string) ($row['queue_name'] ?? '—');
            if ($queue === '') {
                $queue = '—';
            }
            $key = $id['key'] . "\0" . $queue;
            if (!isset($map[$key])) {
                $map[$key] = [
                    'agent' => $id['agent'],
                    'queue' => $queue,
                    'answered' => 0,
                    'talk_seconds' => 0,
                    'aht_seconds' => 0,
                ];
            }
            ++$map[$key]['answered'];
            $map[$key]['talk_seconds'] += max(0, (int) ($row['talk_seconds'] ?? 0));
        }
        $out = array_values($map);
        foreach ($out as &$row) {
            $n = (int) $row['answered'];
            $row['aht_seconds'] = $n > 0 ? (int) round($row['talk_seconds'] / $n) : 0;
        }
        unset($row);
        usort($out, static fn (array $a, array $b): int => $b['answered'] <=> $a['answered']);

        return $out;
    }

    /**
     * @param array<string, mixed> $current
     * @param array<string, mixed> $prior
     * @return array<string, array{current: float|int, prior: float|int, delta: float|null}>
     */
    public static function periodDelta(array $current, array $prior): array
    {
        $keys = ['offered', 'answered', 'abandoned', 'answer_rate', 'service_level', 'asa_seconds', 'aht_seconds', 'max_wait'];
        $out = [];
        foreach ($keys as $key) {
            $c = $current[$key] ?? 0;
            $p = $prior[$key] ?? 0;
            $delta = null;
            if (is_numeric($p) && (float) $p != 0.0) {
                $delta = round((((float) $c - (float) $p) / (float) $p), 4);
            } elseif (is_numeric($c) && (float) $c != 0.0 && (float) $p == 0.0) {
                $delta = 1.0;
            }
            $out[$key] = ['current' => $c, 'prior' => $p, 'delta' => $delta];
        }

        return $out;
    }

    /**
     * @param list<array<string, mixed>> $agents
     * @return array{talk_seconds: int, answered: int, aht_seconds: int, staffed_seconds: int}
     */
    public static function productivity(array $agents, array $kpis): array
    {
        $talk = (int) ($kpis['talk_seconds'] ?? 0);
        $answered = (int) ($kpis['answered'] ?? 0);
        $staffed = 0;
        foreach ($agents as $row) {
            $staffed += (int) ($row['session_seconds'] ?? 0);
        }

        return [
            'talk_seconds' => $talk,
            'answered' => $answered,
            'aht_seconds' => (int) ($kpis['aht_seconds'] ?? 0),
            'staffed_seconds' => $staffed,
        ];
    }

    /**
     * @param list<array<string, mixed>> $attempts
     * @param list<array{id?: string, number?: string, name?: string}> $directory
     * @return list<array<string, mixed>>
     */
    public static function missedRingRows(array $attempts, array $directory = [], int $limit = 200): array
    {
        $index = self::directoryIndex($directory);
        $out = [];
        foreach ($attempts as $row) {
            if (strtolower(trim((string) ($row['outcome'] ?? ''))) !== 'miss') {
                continue;
            }
            $id = self::agentIdentity((string) ($row['agent_interface'] ?? ''), '', $index);
            $out[] = [
                'agent' => $id['agent'],
                'queue_name' => (string) ($row['queue_name'] ?? ''),
                'outcome' => 'miss',
                'occurred_at' => (string) ($row['occurred_at'] ?? $row['created_at'] ?? ''),
                'agent_interface' => (string) ($row['agent_interface'] ?? ''),
            ];
            if (count($out) >= $limit) {
                break;
            }
        }

        return $out;
    }

    /**
     * Per-agent pause totals broken down by reason (code + label + count + duration).
     *
     * @param list<array<string, mixed>> $pauses sessions with extension_id, reason, started_at, ended_at
     * @param list<array{id?: string, number?: string, name?: string}> $directory
     * @param array<string, string> $reasonLabels code => label
     * @return array{
     *   agents: list<array{agent: string, extension_id: string, pauses: int, pause_seconds: int, by_reason: list<array{code: string, label: string, pauses: int, seconds: int}>}>,
     *   rows: list<array{agent: string, extension_id: string, code: string, label: string, pauses: int, seconds: int}>
     * }
     */
    public static function pauseByAgentReason(
        array $pauses,
        array $directory,
        string $from,
        string $to,
        array $reasonLabels = [],
        string $agentExtensionId = '',
    ): array {
        $index = self::directoryIndex($directory);
        $now = time();
        $filterExt = trim($agentExtensionId);
        /** @var array<string, array{agent: string, extension_id: string, pauses: int, pause_seconds: int, reasons: array<string, array{code: string, label: string, pauses: int, seconds: int}>}> $map */
        $map = [];
        foreach ($pauses as $row) {
            $extId = (string) ($row['extension_id'] ?? '');
            if ($filterExt !== '' && $extId !== $filterExt) {
                continue;
            }
            $id = self::agentIdentity('', $extId, $index);
            $ended = $row['ended_at'] ?? null;
            $open = $ended === null || $ended === '';
            $seconds = self::overlapSeconds((string) ($row['started_at'] ?? ''), $open ? null : (string) $ended, $from, $to, $now);
            if ($seconds <= 0 && !$open) {
                continue;
            }
            if ($seconds <= 0) {
                continue;
            }
            $code = strtolower(trim((string) ($row['reason'] ?? 'other')));
            if ($code === '') {
                $code = 'other';
            }
            $key = $id['key'];
            if (!isset($map[$key])) {
                $map[$key] = [
                    'agent' => $id['agent'],
                    'extension_id' => $extId !== '' ? $extId : $key,
                    'pauses' => 0,
                    'pause_seconds' => 0,
                    'reasons' => [],
                ];
            }
            ++$map[$key]['pauses'];
            $map[$key]['pause_seconds'] += $seconds;
            if (!isset($map[$key]['reasons'][$code])) {
                $map[$key]['reasons'][$code] = [
                    'code' => $code,
                    'label' => $reasonLabels[$code] ?? $code,
                    'pauses' => 0,
                    'seconds' => 0,
                ];
            }
            ++$map[$key]['reasons'][$code]['pauses'];
            $map[$key]['reasons'][$code]['seconds'] += $seconds;
        }

        $agents = [];
        $flat = [];
        foreach ($map as $bucket) {
            $reasons = array_values($bucket['reasons']);
            usort($reasons, static fn (array $a, array $b): int => $b['seconds'] <=> $a['seconds']);
            $agents[] = [
                'agent' => $bucket['agent'],
                'extension_id' => $bucket['extension_id'],
                'pauses' => $bucket['pauses'],
                'pause_seconds' => $bucket['pause_seconds'],
                'by_reason' => $reasons,
            ];
            foreach ($reasons as $reason) {
                $flat[] = [
                    'agent' => $bucket['agent'],
                    'extension_id' => $bucket['extension_id'],
                    'code' => $reason['code'],
                    'label' => $reason['label'],
                    'pauses' => $reason['pauses'],
                    'seconds' => $reason['seconds'],
                ];
            }
        }
        usort($agents, static fn (array $a, array $b): int => $b['pause_seconds'] <=> $a['pause_seconds']);
        usort($flat, static function (array $a, array $b): int {
            return $a['agent'] <=> $b['agent']
                ?: $b['seconds'] <=> $a['seconds'];
        });

        return ['agents' => $agents, 'rows' => $flat];
    }
}

