<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainRemind\Service;

use CaptainPbx\CaptainCore\Database\Connection;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\Modules\CaptainRemind\Engine\Port\OutreachSpeech;
use CaptainPbx\Modules\CaptainRemind\Service\CaptainRemindSettingsService;
use CaptainPbx\Modules\CaptainRemind\Service\TypeService;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Reminder Analytics in Insights. The unit is the reminder (what was due), not the call, so the
 * headline is the success rate: how many people turned up, paid or acknowledged.
 */
final class ReminderAnalyticsService
{
    /** Responses that do not come from a key press. */
    private const ENGINE_RESPONSES = ['no_response', 'message_left', 'unreachable', 'wrong_person'];

    private const MAX_ROWS = 50000;

    public function __construct(
        private readonly Connection $connection,
        private readonly TypeService $types,
        private readonly CaptainRemindSettingsService $settings,
        private readonly OutreachSpeech $speech,
    ) {
    }

    /**
     * @param array<string, mixed> $q from, to (local Y-m-d), type_id, provider, location
     * @return array<string, mixed>
     */
    public function report(TenantContext $ctx, array $q): array
    {
        $settings = $this->settings->get($ctx);
        $tz = new DateTimeZone((string) $settings['timezone']);
        $utc = new DateTimeZone('UTC');
        $today = new DateTimeImmutable('today', $tz);
        $from = $this->day((string) ($q['from'] ?? ''), $tz) ?? $today->modify('-29 days');
        $to = $this->day((string) ($q['to'] ?? ''), $tz) ?? $today;
        if ($to < $from) {
            [$from, $to] = [$to, $from];
        }
        $fromUtc = $from->setTime(0, 0)->setTimezone($utc)->format('Y-m-d H:i:s');
        $toUtc = $to->setTime(23, 59, 59)->setTimezone($utc)->format('Y-m-d H:i:s');
        $nowUtc = gmdate('Y-m-d H:i:s');

        $types = [];
        foreach ($this->types->list($ctx) as $t) {
            $types[$t['id']] = $t;
        }
        $where = 'tenant_id = ? AND due_at BETWEEN ? AND ?';
        $params = [$ctx->tenantId(), $fromUtc, $toUtc];
        foreach (['type_id', 'provider', 'location'] as $f) {
            $v = trim((string) ($q[$f] ?? ''));
            if ($v !== '') {
                $where .= ' AND ' . $f . ' = ?';
                $params[] = $v;
            }
        }
        $rows = $this->connection->select(
            'SELECT id, type_id, due_at, response, outcome, provider, location, attention FROM captainremind_reminders WHERE '
            . $where . ' ORDER BY due_at ASC LIMIT ' . self::MAX_ROWS,
            $params,
        );
        $called = [];
        if ($rows !== []) {
            foreach ($this->connection->select(
                'SELECT reminder_id, SUM(attempts) AS calls FROM captainremind_touches WHERE tenant_id = ? AND reminder_id IN ('
                . 'SELECT id FROM captainremind_reminders WHERE ' . $where . ') GROUP BY reminder_id',
                [$ctx->tenantId(), ...$params],
            ) as $c) {
                $called[(string) $c['reminder_id']] = (int) $c['calls'];
            }
        }

        $k = ['due' => 0, 'called' => 0, 'reached' => 0, 'responded' => 0, 'confirmed' => 0, 'cancelled' => 0,
            'change_requested' => 0, 'opted_out' => 0, 'unreachable' => 0, 'past_due' => 0, 'with_outcome' => 0, 'success' => 0];
        $trend = [];
        $byType = [];
        $byProvider = [];
        $byLocation = [];
        $groups = ['confirmed' => [0, 0], 'other_reply' => [0, 0], 'no_reply' => [0, 0], 'not_reached' => [0, 0]];
        foreach ($rows as $r) {
            $type = $types[(string) $r['type_id']] ?? null;
            $response = (string) ($r['response'] ?? '');
            $key = $this->keyFor($type, $response);
            $isCalled = ($called[(string) $r['id']] ?? 0) > 0;
            $reached = $response !== '' && !in_array($response, ['unreachable', 'message_left'], true);
            $responded = $key !== null;
            $confirmed = $key !== null && !empty($key['positive']);
            $cancelled = $key !== null && ($key['attention'] ?? '') === 'cancelled';
            $change = $key !== null && ($key['attention'] ?? '') === 'change_requested';
            $past = (string) $r['due_at'] < $nowUtc;
            $outcome = (string) ($r['outcome'] ?? '');
            $success = $outcome !== '' && $this->isSuccess($type, $outcome);

            $k['due']++;
            $k['called'] += $isCalled ? 1 : 0;
            $k['reached'] += $reached ? 1 : 0;
            $k['responded'] += $responded ? 1 : 0;
            $k['confirmed'] += $confirmed ? 1 : 0;
            $k['cancelled'] += $cancelled ? 1 : 0;
            $k['change_requested'] += $change ? 1 : 0;
            $k['opted_out'] += $response === 'opted_out' ? 1 : 0;
            $k['unreachable'] += $response === 'unreachable' ? 1 : 0;
            $k['past_due'] += $past ? 1 : 0;
            $k['with_outcome'] += $outcome !== '' ? 1 : 0;
            $k['success'] += $success ? 1 : 0;

            if ($outcome !== '') {
                $g = $confirmed ? 'confirmed' : ($responded ? 'other_reply' : ($reached ? 'no_reply' : 'not_reached'));
                $groups[$g][0]++;
                $groups[$g][1] += $success ? 1 : 0;
            }

            $day = (new DateTimeImmutable((string) $r['due_at'] . ' UTC'))->setTimezone($tz)->format('Y-m-d');
            $trend[$day] ??= ['day' => $day, 'due' => 0, 'confirmed' => 0, 'cancelled' => 0, 'other' => 0, 'no_reply' => 0, 'unreachable' => 0];
            $trend[$day]['due']++;
            $bucket = $confirmed ? 'confirmed' : ($cancelled ? 'cancelled' : ($responded ? 'other' : ($response === 'unreachable' || !$reached ? 'unreachable' : 'no_reply')));
            $trend[$day][$bucket]++;

            $line = ['reached' => $reached, 'confirmed' => $confirmed, 'cancelled' => $cancelled, 'outcome' => $outcome !== '', 'success' => $success];
            $this->bump($byType, (string) $r['type_id'], (string) ($type['name'] ?? '-'), $line);
            $this->bump($byProvider, (string) ($r['provider'] ?? ''), (string) ($r['provider'] ?? ''), $line);
            $this->bump($byLocation, (string) ($r['location'] ?? ''), (string) ($r['location'] ?? ''), $line);
        }

        $calls = $this->calls($ctx, $fromUtc, $toUtc, $tz);
        $pct = static fn (int $a, int $b): ?float => $b > 0 ? round(100 * $a / $b, 1) : null;

        return [
            'range' => ['from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d'), 'timezone' => $tz->getName()],
            'truncated' => count($rows) >= self::MAX_ROWS,
            'kpis' => [
                'due' => $k['due'],
                'called' => $k['called'],
                'reach_rate' => $pct($k['reached'], $k['called']),
                'response_rate' => $pct($k['responded'], $k['called']),
                'confirmation_rate' => $pct($k['confirmed'], $k['called']),
                'cancelled' => $k['cancelled'],
                'change_requested' => $k['change_requested'],
                'opted_out' => $k['opted_out'],
                'unreachable' => $k['unreachable'],
                'success_rate' => $pct($k['success'], $k['with_outcome']),
                'outcome_coverage' => $pct($k['with_outcome'], $k['past_due']),
                'attempts' => $calls['attempts'],
                'minutes' => (int) ceil($calls['seconds'] / 60),
                'attempts_per_confirmation' => $k['confirmed'] > 0 ? round($calls['attempts'] / $k['confirmed'], 1) : null,
                'speech_chars' => $this->speech->charsSince($ctx, $fromUtc),
            ],
            'funnel' => [
                ['step' => 'due', 'value' => $k['due']],
                ['step' => 'called', 'value' => $k['called']],
                ['step' => 'reached', 'value' => $k['reached']],
                ['step' => 'responded', 'value' => $k['responded']],
                ['step' => 'confirmed', 'value' => $k['confirmed']],
                ['step' => 'success', 'value' => $k['success']],
            ],
            'success_by_response' => array_map(
                static fn (string $g, array $v): array => ['group' => $g, 'with_outcome' => $v[0], 'success' => $v[1], 'rate' => $pct($v[1], $v[0])],
                array_keys($groups),
                array_values($groups),
            ),
            'trend' => array_values($trend),
            'by_type' => $this->finish($byType, $pct),
            'by_provider' => $this->finish($byProvider, $pct),
            'by_location' => $this->finish($byLocation, $pct),
            'heatmap' => $calls['heatmap'],
            'failures' => $calls['failures'],
            'types' => array_map(static fn (array $t): array => ['id' => $t['id'], 'name' => $t['name']], array_values($types)),
            'providers' => $this->distinct($ctx, 'provider'),
            'locations' => $this->distinct($ctx, 'location'),
        ];
    }

    /** @return array{attempts: int, seconds: int, heatmap: list<array{weekday: int, hour: int, calls: int, reached: int}>, failures: list<array{result: string, count: int}>} */
    private function calls(TenantContext $ctx, string $fromUtc, string $toUtc, DateTimeZone $tz): array
    {
        $rows = $this->connection->select(
            "SELECT started_at, answered_at, amd, result, seconds FROM outreach_attempts WHERE tenant_id = ? AND is_test = 0"
            . " AND request_tag LIKE 'remind:%' AND state = 'done' AND started_at BETWEEN ? AND ? LIMIT " . self::MAX_ROWS,
            [$ctx->tenantId(), $fromUtc, $toUtc],
        );
        $heat = [];
        $fail = [];
        $seconds = 0;
        foreach ($rows as $a) {
            $seconds += (int) $a['seconds'];
            $local = (new DateTimeImmutable((string) $a['started_at'] . ' UTC'))->setTimezone($tz);
            $key = $local->format('N') . '-' . $local->format('G');
            $heat[$key] ??= ['weekday' => (int) $local->format('N'), 'hour' => (int) $local->format('G'), 'calls' => 0, 'reached' => 0];
            $heat[$key]['calls']++;
            $human = (string) ($a['answered_at'] ?? '') !== '' && !in_array((string) $a['result'], ['machine', 'machine_message'], true);
            $heat[$key]['reached'] += $human ? 1 : 0;
            $result = (string) ($a['result'] ?? '');
            if (in_array($result, ['no_answer', 'busy', 'failed', 'lost', 'machine', 'machine_message', 'suppressed', 'wrong_person'], true)) {
                $fail[$result] = ($fail[$result] ?? 0) + 1;
            }
        }
        arsort($fail);

        return [
            'attempts' => count($rows),
            'seconds' => $seconds,
            'heatmap' => array_values($heat),
            'failures' => array_map(static fn (string $r, int $c): array => ['result' => $r, 'count' => $c], array_keys($fail), array_values($fail)),
        ];
    }

    /**
     * @param array<string, array<string, mixed>> $acc
     * @param array<string, bool> $line
     */
    private function bump(array &$acc, string $id, string $label, array $line): void
    {
        if ($id === '') {
            return;
        }
        $acc[$id] ??= ['id' => $id, 'label' => $label, 'due' => 0, 'reached' => 0, 'confirmed' => 0, 'cancelled' => 0, 'with_outcome' => 0, 'success' => 0];
        $acc[$id]['due']++;
        foreach (['reached', 'confirmed', 'cancelled', 'success'] as $f) {
            $acc[$id][$f] += $line[$f] ? 1 : 0;
        }
        $acc[$id]['with_outcome'] += $line['outcome'] ? 1 : 0;
    }

    /**
     * @param array<string, array<string, mixed>> $acc
     * @return list<array<string, mixed>>
     */
    private function finish(array $acc, callable $pct): array
    {
        $out = [];
        foreach ($acc as $row) {
            $row['reach_rate'] = $pct($row['reached'], $row['due']);
            $row['confirmation_rate'] = $pct($row['confirmed'], $row['due']);
            $row['success_rate'] = $pct($row['success'], $row['with_outcome']);
            $out[] = $row;
        }
        usort($out, static fn (array $a, array $b): int => $b['due'] <=> $a['due']);

        return array_slice($out, 0, 50);
    }

    /** @return list<string> */
    private function distinct(TenantContext $ctx, string $column): array
    {
        $rows = $this->connection->select(
            'SELECT DISTINCT ' . $column . ' AS v FROM captainremind_reminders WHERE tenant_id = ? AND ' . $column . ' IS NOT NULL ORDER BY ' . $column . ' LIMIT 200',
            [$ctx->tenantId()],
        );

        return array_values(array_filter(array_map(static fn (array $r): string => (string) $r['v'], $rows)));
    }

    /** @param array<string, mixed>|null $type @return array<string, mixed>|null */
    private function keyFor(?array $type, string $response): ?array
    {
        if ($type === null || $response === '' || in_array($response, self::ENGINE_RESPONSES, true)) {
            return null;
        }
        foreach ($type['keys'] as $k) {
            if ((string) $k['response'] === $response) {
                return $k;
            }
        }

        return $response === 'opted_out' ? ['attention' => 'opted_out'] : null;
    }

    /** @param array<string, mixed>|null $type */
    private function isSuccess(?array $type, string $outcome): bool
    {
        foreach ($type['outcomes'] ?? [] as $o) {
            if ((string) $o['key'] === $outcome) {
                return !empty($o['success']);
            }
        }

        return false;
    }

    private function day(string $value, DateTimeZone $tz): ?DateTimeImmutable
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($value)) !== 1) {
            return null;
        }

        return new DateTimeImmutable(trim($value) . ' 00:00', $tz);
    }
}
