<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainCode\Service;

use CaptainPbx\CaptainCore\Database\Connection;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Report\Pdf\ReportPdfBrand;
use CaptainPbx\CaptainCore\Report\Pdf\ReportPdfDocument;

/**
 * Captain Code Reports (Captain Insights). Every number comes from stored incidents, actions and
 * responses; response figures are only given when response data exists.
 */
final class ReportService
{
    private const LABELS = [
        'active' => 'Active', 'acknowledged' => 'Acknowledged', 'resolved' => 'All clear',
        'false_alarm' => 'False alarm', 'cancelled' => 'Cancelled',
    ];

    public function __construct(
        private readonly Connection $connection,
        private readonly RecordsFactory $factory,
        private readonly IncidentService $incidents,
    ) {
    }

    /**
     * @param array<string, mixed> $f
     * @return array<string, mixed>
     */
    public function summary(TenantContext $ctx, array $f): array
    {
        [$where, $params] = $this->incidents->filterSql($ctx, $f);
        // Plain SQL only (MariaDB in production, SQLite in tests); the sums are done here.
        $rows = $this->connection->select(
            'SELECT i.id, i.status, i.activated_at, i.first_response_at, i.duration_seconds, i.repeat_activations, i.location_name, i.code_snapshot
             FROM captaincode_incidents i WHERE ' . $where . ' ORDER BY i.activated_at DESC LIMIT 20000',
            $params,
        );
        $t = ['incidents' => 0, 'open' => 0, 'resolved' => 0, 'false_alarms' => 0, 'repeat_activations' => 0];
        $durations = [];
        $firsts = [];
        $byCode = [];
        $hours = array_fill(0, 24, 0);
        $heat = [];
        $days = [];
        $tz = IncidentService::zone((string) ($f['tz'] ?? ''));
        $byLocation = [];
        $ids = [];
        foreach ($rows as $r) {
            $ids[] = (string) $r['id'];
            ++$t['incidents'];
            $status = (string) $r['status'];
            if (in_array($status, IncidentService::OPEN, true)) {
                ++$t['open'];
            } elseif ($status === 'resolved') {
                ++$t['resolved'];
            } else {
                ++$t['false_alarms'];
            }
            $t['repeat_activations'] += (int) $r['repeat_activations'];
            if ($r['duration_seconds'] !== null && !in_array($status, IncidentService::OPEN, true)) {
                $durations[] = (int) $r['duration_seconds'];
            }
            $start = strtotime((string) $r['activated_at'] . ' UTC');
            if ($r['first_response_at'] !== null) {
                $firsts[] = max(0, strtotime((string) $r['first_response_at'] . ' UTC') - $start);
            }
            $local = (new \DateTimeImmutable('@' . $start))->setTimezone($tz);
            $hours[(int) $local->format('G')]++;
            $wd = (int) $local->format('N');
            $heat[$wd . '-' . (int) $local->format('G')] = ($heat[$wd . '-' . (int) $local->format('G')] ?? 0) + 1;
            $day = $local->format('Y-m-d');
            $days[$day] ??= ['day' => $day, 'resolved' => 0, 'false_alarm' => 0, 'open' => 0];
            $days[$day][in_array($status, IncidentService::OPEN, true) ? 'open' : ($status === 'resolved' ? 'resolved' : 'false_alarm')]++;
            $snap = is_string($r['code_snapshot']) ? (json_decode($r['code_snapshot'], true) ?: []) : (array) $r['code_snapshot'];
            $key = (string) ($snap['name'] ?? 'Unknown');
            $byCode[$key] ??= ['name' => $key, 'color' => (string) ($snap['color'] ?? 'gray'), 'count' => 0, 'd' => []];
            ++$byCode[$key]['count'];
            if ($r['duration_seconds'] !== null && !in_array($status, IncidentService::OPEN, true)) {
                $byCode[$key]['d'][] = (int) $r['duration_seconds'];
            }
            $loc = (string) ($r['location_name'] ?? '') !== '' ? (string) $r['location_name'] : 'No location';
            $byLocation[$loc] = ($byLocation[$loc] ?? 0) + 1;
        }
        $callouts = 0;
        $answered = 0;
        $failed = 0;
        $channels = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            foreach ($this->factory->tenant('captaincode_incident_actions', $ctx)->filter([['incident_id', 'IN', $chunk]]) as $a) {
                if ((string) $a['kind'] !== 'page') {
                    ++$callouts;
                    if (in_array((string) $a['status'], ['answered', 'responded'], true)) {
                        ++$answered;
                    }
                }
                if (in_array((string) $a['status'], ['failed', 'unanswered'], true)) {
                    ++$failed;
                }
            }
            foreach ($this->factory->tenant('captaincode_incident_responses', $ctx)->filter([['incident_id', 'IN', $chunk], ['late', '=', 0]]) as $resp) {
                $k = (string) $resp['channel'] . '|' . (string) $resp['kind'];
                $channels[$k] = ($channels[$k] ?? 0) + 1;
            }
        }
        $avg = static fn (array $v): ?int => $v === [] ? null : (int) round(array_sum($v) / count($v));
        usort($byCode, static fn (array $a, array $b): int => $b['count'] <=> $a['count']);
        arsort($byLocation);
        arsort($channels);
        $out = [];
        foreach ($channels as $k => $n) {
            [$ch, $kind] = explode('|', $k);
            $out[] = ['channel' => $ch, 'kind' => $kind, 'count' => $n];
        }

        return [
            'totals' => $t + [
                'avg_duration_seconds' => $avg($durations),
                'avg_first_response_seconds' => $avg($firsts),
                'with_response' => count($firsts),
                'callouts' => $callouts,
                'callouts_answered' => $answered,
                'answer_rate' => $callouts > 0 ? round(100 * $answered / $callouts, 1) : null,
                'failed_alerts' => $failed,
            ],
            'by_code' => array_map(static fn (array $c): array => ['name' => $c['name'], 'color' => $c['color'], 'count' => $c['count'], 'avg_duration_seconds' => $avg($c['d'])], array_slice($byCode, 0, 30)),
            'by_hour' => $hours,
            'by_day' => $this->fillDays($days, $f, $tz),
            'heatmap' => array_map(static fn (string $k, int $n): array => ['weekday' => (int) explode('-', $k)[0], 'hour' => (int) explode('-', $k)[1], 'count' => $n], array_keys($heat), array_values($heat)),
            'by_location' => array_map(static fn (string $k, int $n): array => ['name' => $k, 'count' => $n], array_keys(array_slice($byLocation, 0, 15, true)), array_values(array_slice($byLocation, 0, 15, true))),
            'responses_by_channel' => $out,
        ];
    }

    /**
     * Every day of the range (empty days too), so the trend has no gaps.
     *
     * @param array<string, array{day: string, resolved: int, false_alarm: int, open: int}> $days
     * @param array<string, mixed> $f
     * @return list<array{day: string, resolved: int, false_alarm: int, open: int}>
     */
    private function fillDays(array $days, array $f, \DateTimeZone $tz): array
    {
        $from = (string) ($f['from'] ?? '');
        $to = (string) ($f['to'] ?? '');
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) !== 1 || preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) !== 1) {
            ksort($days);

            return array_values($days);
        }
        $out = [];
        $d = new \DateTimeImmutable($from, $tz);
        $end = new \DateTimeImmutable($to, $tz);
        for ($i = 0; $d <= $end && $i < 400; ++$i, $d = $d->modify('+1 day')) {
            $k = $d->format('Y-m-d');
            $out[] = $days[$k] ?? ['day' => $k, 'resolved' => 0, 'false_alarm' => 0, 'open' => 0];
        }

        return $out;
    }

    /** @param array<string, mixed> $f */
    public function exportCsv(TenantContext $ctx, array $f): string
    {
        $fh = fopen('php://temp', 'w+');
        fputcsv($fh, ['Incident', 'Code', 'Priority', 'Status', 'Activated (UTC)', 'Method', 'Extension', 'Called by', 'Location', 'Department', 'First response (s)', 'Duration (s)', 'Closed by', 'Closed (UTC)', 'Test', 'Repeats', 'Notes'], escape: '');
        foreach ($this->all($ctx, $f) as $r) {
            $first = $r['first_response_at'] !== null ? max(0, strtotime((string) $r['first_response_at']) - strtotime($r['activated_at'])) : '';
            fputcsv($fh, [
                $r['number'], (string) ($r['code']['name'] ?? ''), $r['priority'], self::LABELS[$r['status']] ?? $r['status'], $r['activated_at'],
                $r['trigger_method'], $r['trigger_extension'], $r['trigger_user'], $r['location_name'], $r['department'], $first,
                $r['status'] === 'active' || $r['status'] === 'acknowledged' ? '' : $r['duration_seconds'], (string) ($r['resolved_by'] ?? ''),
                (string) ($r['resolved_at'] ?? ''), $r['is_test'] ? 'yes' : 'no', $r['repeat_activations'], $r['resolution_notes'],
            ], escape: '');
        }
        rewind($fh);

        return (string) stream_get_contents($fh);
    }

    /** @param array<string, mixed> $f */
    public function exportJson(TenantContext $ctx, array $f): string
    {
        return (string) json_encode(['summary' => $this->summary($ctx, $f), 'incidents' => $this->all($ctx, $f)], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    }

    /** @param array<string, mixed> $f */
    public function exportPdf(TenantContext $ctx, array $f): string
    {
        $s = $this->summary($ctx, $f);
        $t = $s['totals'];
        $doc = new ReportPdfDocument($this->brand(), 'Captain Code Reports');
        $doc->meta([
            ['label' => 'From', 'value' => (string) ($f['from'] ?? 'All')],
            ['label' => 'To', 'value' => (string) ($f['to'] ?? 'All')],
        ]);
        $kpis = [
            ['label' => 'Incidents', 'value' => (string) $t['incidents']],
            ['label' => 'Open', 'value' => (string) $t['open']],
            ['label' => 'All clear', 'value' => (string) $t['resolved']],
            ['label' => 'False alarms', 'value' => (string) $t['false_alarms']],
            ['label' => 'Average duration', 'value' => self::dur($t['avg_duration_seconds'])],
        ];
        if ($t['avg_first_response_seconds'] !== null) {
            $kpis[] = ['label' => 'Time to first "responding"', 'value' => self::dur($t['avg_first_response_seconds'])];
        }
        if ($t['answer_rate'] !== null) {
            $kpis[] = ['label' => 'Call-outs answered', 'value' => $t['answer_rate'] . '%'];
        }
        $doc->kpiGrid($kpis, 4);
        if ($s['by_code'] !== []) {
            $doc->barChart('Incidents by code', array_map(static fn (array $r): array => ['label' => $r['name'], 'value' => $r['count']], $s['by_code']));
        }
        $rows = [];
        foreach (array_slice($this->all($ctx, $f), 0, 500) as $r) {
            $rows[] = [$r['number'], (string) ($r['code']['name'] ?? ''), $r['activated_at'], $r['location_name'] ?: '—', self::LABELS[$r['status']] ?? $r['status'], self::dur(in_array($r['status'], ['active', 'acknowledged'], true) ? null : $r['duration_seconds'])];
        }
        $doc->subheading('Incidents');
        $doc->table(['Incident', 'Code', 'Activated (UTC)', 'Location', 'Status', 'Duration'], $rows, [0.9, 1.4, 1.2, 1.4, 0.9, 0.8]);

        return $doc->render();
    }

    /** One incident as a printable report: details, actions, responses and the full timeline. */
    public function incidentPdf(TenantContext $ctx, string $id): string
    {
        $d = $this->incidents->detail($ctx, $id);
        $i = $d['incident'];
        $doc = new ReportPdfDocument($this->brand(), 'Incident ' . $i['number']);
        $doc->meta([
            ['label' => 'Code', 'value' => (string) ($i['code']['name'] ?? '')],
            ['label' => 'Status', 'value' => self::LABELS[$i['status']] ?? $i['status']],
            ['label' => 'Activated (UTC)', 'value' => $i['activated_at']],
            ['label' => 'Location', 'value' => $i['location_name'] ?: '—'],
        ]);
        $doc->kpiGrid([
            ['label' => 'Called by', 'value' => trim($i['trigger_user'] . ' ' . ($i['trigger_extension'] !== '' ? '(' . $i['trigger_extension'] . ')' : '')) ?: $i['trigger_method']],
            ['label' => 'Duration', 'value' => self::dur($i['duration_seconds'])],
            ['label' => 'Closed by', 'value' => (string) ($i['resolved_by'] ?? '—')],
            ['label' => 'Repeat calls', 'value' => (string) $i['repeat_activations']],
        ], 4);
        $doc->subheading('Who was alerted');
        $doc->table(['Target', 'Status', 'Attempts', 'Answered by', 'Problem'], array_map(static fn (array $a): array => [
            (string) ($a['target']['name'] ?? $a['ref']), $a['status'], (string) $a['attempts'], (string) ($a['answered_by'] ?? ''), (string) ($a['error'] ?? ''),
        ], $d['actions']), [1.6, 0.9, 0.7, 1, 1.4]);
        if ($d['responses'] !== []) {
            $doc->subheading('Responses');
            $doc->table(['Time (UTC)', 'Who', 'Answer', 'Channel'], array_map(static fn (array $r): array => [
                $r['at'], $r['who'], $r['kind'] . ($r['late'] ? ' (late)' : ''), str_replace('_', ' ', $r['channel']),
            ], $d['responses']), [1.2, 1.6, 1, 1]);
        }
        $doc->subheading('Timeline');
        $doc->table(['Time (UTC)', 'What happened', 'By'], array_map(static fn (array $e): array => [
            $e['at'], self::describe($e), trim($e['actor'] . ' ' . $e['extension']),
        ], $d['timeline']), [1.1, 2.6, 1.1]);
        if ($i['resolution_notes'] !== '') {
            $doc->subheading('Notes');
            $doc->paragraph($i['resolution_notes']);
        }

        return $doc->render();
    }

    /** Plain-language line for a timeline entry (also used by the PDF). */
    public static function describe(array $e): string
    {
        $d = (array) $e['data'];
        $t = (string) ($d['target'] ?? $d['ref'] ?? '');

        return match ((string) $e['type']) {
            'activated' => 'Code called' . match ((string) ($d['method'] ?? 'phone')) { 'web' => ' from the admin screens', 'api' => ' from the API', 'portal' => ' from the web portal', default => ' by phone' } . (($d['late'] ?? false) ? ' (recorded after a delay)' : ''),
            'location_received' => 'Location ' . ($d['number'] ?? '') . (($d['known'] ?? false) ? ': ' . ($d['name'] ?? '') : ' (not in the list)'),
            'repeat_activation' => 'Called again from ' . (($d['extension'] ?? '') !== '' ? 'extension ' . $d['extension'] : 'another phone'),
            'page_started' => 'Overhead page started: ' . $t,
            'page_ended' => 'Overhead page ended: ' . $t,
            'page_failed' => 'Overhead page failed: ' . $t,
            'call_started' => 'Calling ' . $t,
            'call_attempt' => $t . ': ' . ($d['result'] ?? '') . ' (try ' . ($d['try'] ?? 1) . ')',
            'call_answered' => $t . ' answered' . (($d['by'] ?? '') !== '' ? ' by ' . $d['by'] : ''),
            'call_unanswered' => 'Nobody answered ' . $t,
            'announcement_played' => 'Announcement played (' . ($d['count'] ?? 1) . ')',
            'response' => ($d['who'] ?? 'Someone') . ': ' . match ((string) ($d['kind'] ?? '')) {
                'responding' => 'responding', 'cannot' => 'cannot respond', 'acknowledged' => 'acknowledged', default => 'no answer on the keypad',
            } . ' (' . str_replace('_', ' ', (string) ($d['channel'] ?? '')) . ')' . (($d['late'] ?? false) ? ', after closing' : ''),
            'note' => 'Note: ' . ($d['text'] ?? ''),
            'location_changed' => 'Location changed to ' . ($d['to'] ?? '') . (($d['name'] ?? null) ? ' (' . $d['name'] . ')' : ''),
            'repeat_requested' => 'Announcement repeated from the web',
            'retry_requested' => 'Retry: ' . $t,
            'all_clear' => 'All clear declared' . (($d['notes'] ?? '') !== '' ? ': ' . $d['notes'] : ''),
            'false_alarm' => 'Marked as false alarm' . (($d['notes'] ?? '') !== '' ? ': ' . $d['notes'] : ''),
            'allclear_started' => 'All-clear announcement started',
            'allclear_played' => 'All-clear announcement played',
            'allclear_failed' => 'All-clear announcement could not be started',
            default => str_replace('_', ' ', (string) $e['type']),
        };
    }

    /**
     * @param array<string, mixed> $f
     * @return list<array<string, mixed>>
     */
    private function all(TenantContext $ctx, array $f): array
    {
        $out = [];
        for ($page = 1; $page <= 50; ++$page) {
            $res = $this->incidents->list($ctx, $f, $page, 200);
            $out = [...$out, ...$res['rows']];
            if (count($res['rows']) < 200) {
                break;
            }
        }

        return $out;
    }

    private function brand(): ReportPdfBrand
    {
        try {
            $row = $this->factory->system('settings_platform')->all()[0] ?? null;
        } catch (\Throwable) {
            $row = null;
        }
        $logo = isset($row['logo_path']) && is_string($row['logo_path']) && trim($row['logo_path']) !== '' ? trim($row['logo_path']) : 'brand/logo-lockup.png';

        return ReportPdfBrand::fromSettings((string) ($row['product_name'] ?? 'CaptainPBX'), $logo);
    }

    private static function dur(?int $seconds): string
    {
        if ($seconds === null) {
            return '—';
        }
        if ($seconds < 60) {
            return $seconds . ' s';
        }
        if ($seconds < 3600) {
            return intdiv($seconds, 60) . ' min ' . ($seconds % 60) . ' s';
        }

        return intdiv($seconds, 3600) . ' h ' . intdiv($seconds % 3600, 60) . ' min';
    }
}
