<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Queuereports\Service;

use CaptainPbx\CaptainCore\Report\Pdf\ReportPdfBrand;
use CaptainPbx\CaptainCore\Report\Pdf\ReportPdfDocument;

/**
 * Queue Analytics PDF - mirrors on-screen sections (meta → KPIs → charts → tables).
 * Layout chrome (header/footer/brand) comes from Captain Core ReportPdfDocument.
 */
final class QueueReportPdf
{
    private const MIX_COLOR = [
        'answered' => '#12805c',
        'abandoned' => '#c2410c',
        'overflow' => '#b45309',
        'other' => '#64748b',
        'open' => '#64748b',
    ];

    /** English titles for PDF (same copy as en.json). */
    private const LABELS = [
        'cat.operations' => 'Operations',
        'cat.call_detail' => 'Call detail',
        'cat.service_level' => 'Service level',
        'cat.distribution' => 'Distribution',
        'cat.agents' => 'Agents',
        'cat.management' => 'Management',
        'cat.quality' => 'Quality',
        'tpl.performance' => 'Queue performance',
        'tpl.abandoned' => 'Abandoned calls',
        'tpl.ring_offer' => 'Ring and offer',
        'tpl.busy_overflow' => 'Busy and overflow',
        'tpl.period_peaks' => 'Period peaks',
        'tpl.answered_visits' => 'Answered visits',
        'tpl.unanswered_visits' => 'Unanswered visits',
        'tpl.all_visits' => 'All visits',
        'tpl.call_length' => 'Call length',
        'tpl.service_level' => 'Service level',
        'tpl.asa_wait' => 'ASA and wait',
        'tpl.sla_breaches' => 'SLA breaches',
        'tpl.sl_trend' => 'Service level trend',
        'tpl.by_hour' => 'By hour of day',
        'tpl.by_dow' => 'By weekday',
        'tpl.heatmap' => 'Hour × weekday',
        'tpl.agents' => 'Agent activity',
        'tpl.agent_scorecard' => 'Agent scorecard',
        'tpl.agent_sessions' => 'Agent sessions',
        'tpl.pause_analysis' => 'Pause analysis',
        'tpl.missed_rings' => 'Missed rings',
        'tpl.agent_multi_queue' => 'Agent by queue',
        'tpl.executive' => 'Executive summary',
        'tpl.queue_compare' => 'Queue compare',
        'tpl.period_compare' => 'Period compare',
        'tpl.productivity' => 'Productivity',
        'tpl.aht_outliers' => 'Handle-time outliers',
    ];

    /**
     * @param array<string, mixed> $report
     */
    public static function render(array $report): string
    {
        $branding = is_array($report['branding'] ?? null) ? $report['branding'] : [];
        $brand = ReportPdfBrand::fromSettings(
            (string) ($branding['product_name'] ?? 'CaptainPBX'),
            isset($branding['logo_path']) && is_string($branding['logo_path']) ? $branding['logo_path'] : null,
        );

        $reportTitle = self::label((string) ($report['label_key'] ?? 'tpl.performance'));
        $category = self::label('cat.' . (string) ($report['category'] ?? 'operations'));
        $doc = new ReportPdfDocument($brand, 'Queue Analytics - ' . $reportTitle);

        $queueLabel = 'All queues';
        $queueId = trim((string) ($report['queue_id'] ?? ''));
        if ($queueId !== '' && is_array($report['queues'] ?? null)) {
            foreach ($report['queues'] as $q) {
                if (is_array($q) && (string) ($q['id'] ?? '') === $queueId) {
                    $queueLabel = trim((string) ($q['name'] ?? '') . ' (' . (string) ($q['number'] ?? '') . ')');
                    break;
                }
            }
        }
        $agentLabel = 'All agents';
        $agentId = trim((string) ($report['agent_id'] ?? ''));
        if ($agentId !== '' && is_array($report['agent_options'] ?? null)) {
            foreach ($report['agent_options'] as $a) {
                if (is_array($a) && (string) ($a['id'] ?? '') === $agentId) {
                    $agentLabel = (string) ($a['label'] ?? $agentId);
                    break;
                }
            }
        }

        $from = self::fmtWhen((string) ($report['from'] ?? ''));
        $to = self::fmtWhen((string) ($report['to'] ?? ''));
        $kpis = is_array($report['kpis'] ?? null) ? $report['kpis'] : [];
        $sla = (int) ($kpis['sla_seconds'] ?? 20);

        $doc->meta([
            ['Category', $category],
            ['Report', $reportTitle],
            ['Period', $from . '  ->  ' . $to],
            ['Queue', $queueLabel],
            ['Agent', $agentLabel],
            ['SLA target', $sla . 's'],
        ]);

        $lede = self::ledeFor((string) ($report['lede_key'] ?? ''), $reportTitle);
        if ($lede !== '') {
            $doc->paragraph($lede);
        }

        $sections = is_array($report['sections'] ?? null) ? $report['sections'] : [];
        foreach ($sections as $section) {
            if (!is_string($section)) {
                continue;
            }
            self::renderSection($doc, $section, $report);
        }

        return $doc->render();
    }

    /**
     * @param array<string, mixed> $report
     */
    private static function renderSection(ReportPdfDocument $doc, string $section, array $report): void
    {
        $kpis = is_array($report['kpis'] ?? null) ? $report['kpis'] : [];
        $charts = is_array($report['charts'] ?? null) ? $report['charts'] : [];

        match ($section) {
            'kpis' => self::sectionKpis($doc, $kpis),
            'sl_formula' => self::sectionSlFormula($doc, $kpis),
            'period_delta' => self::sectionPeriodDelta($doc, $report),
            'wait_percentiles' => self::sectionWaitPercentiles($doc, $report),
            'agent_kpis' => self::sectionAgentKpis($doc, $report),
            'productivity' => self::sectionProductivity($doc, $report),
            'peaks' => self::sectionPeaks($doc, $report),
            'volume' => self::sectionVolume($doc, $charts),
            'result_mix' => self::sectionMix($doc, $charts),
            'wait_buckets' => self::sectionWaitBuckets($doc, $charts),
            'talk_buckets' => self::sectionTalkBuckets($doc, $report),
            'by_hour' => self::sectionByHour($doc, $report),
            'by_dow' => self::sectionByDow($doc, $report),
            'heatmap' => self::sectionHeatmap($doc, $report),
            'by_queue' => self::sectionByQueue($doc, $report),
            'by_agent' => self::sectionByAgent($doc, $report),
            'agent_by_queue' => self::sectionAgentByQueue($doc, $report),
            'pause' => self::sectionPause($doc, $report),
            'pause_by_agent' => self::sectionPauseByAgent($doc, $report),
            'missed_rings' => self::sectionMissed($doc, $report),
            'breaches' => self::sectionBreaches($doc, $report),
            'outliers' => self::sectionOutliers($doc, $report),
            'calls' => self::sectionCalls($doc, $report),
            default => null,
        };
    }

    /** @param array<string, mixed> $kpis */
    private static function sectionKpis(ReportPdfDocument $doc, array $kpis): void
    {
        $doc->heading('Key metrics');
        $doc->kpiGrid([
            ['label' => 'Offered', 'value' => (string) (int) ($kpis['offered'] ?? 0)],
            ['label' => 'Answered', 'value' => (string) (int) ($kpis['answered'] ?? 0), 'hint' => 'Rate ' . self::pct($kpis['answer_rate'] ?? 0)],
            ['label' => 'Abandoned', 'value' => (string) (int) ($kpis['abandoned'] ?? 0), 'hint' => 'Short ' . (string) (int) ($kpis['short_abandoned'] ?? 0)],
            ['label' => 'Service level', 'value' => self::pct($kpis['service_level'] ?? 0)],
            ['label' => 'ASA', 'value' => self::dur((int) ($kpis['asa_seconds'] ?? 0))],
            ['label' => 'AHT', 'value' => self::dur((int) ($kpis['aht_seconds'] ?? 0))],
            ['label' => 'Avg abandon wait', 'value' => self::dur((int) ($kpis['avg_abandon_wait'] ?? 0))],
            ['label' => 'Longest wait', 'value' => self::dur((int) ($kpis['max_wait'] ?? 0))],
        ]);
    }

    /** @param array<string, mixed> $kpis */
    private static function sectionSlFormula(ReportPdfDocument $doc, array $kpis): void
    {
        $n = (int) ($kpis['sla_seconds'] ?? 20);
        $short = (int) ($kpis['short_abandon_seconds'] ?? 5);
        $hit = (int) ($kpis['sl_answered'] ?? 0);
        $offered = (int) ($kpis['offered'] ?? 0);
        $shortN = (int) ($kpis['short_abandoned'] ?? 0);
        $denom = max(0, $offered - $shortN);
        $doc->heading('How service level is calculated');
        $doc->paragraph(sprintf('Answered within %ds ÷ (offered − short hangups).', $n));
        if ($denom > 0) {
            $doc->paragraph(sprintf(
                '%d answered within %ds ÷ (%d offered − %d short hangups) = %d / %d = %s.',
                $hit,
                $n,
                $offered,
                $shortN,
                $hit,
                $denom,
                self::pct($kpis['service_level'] ?? 0),
            ));
        } else {
            $doc->paragraph('No qualifying visits after short hangups are removed, so service level is 0%.');
        }
        $doc->paragraph(sprintf('Short hangups are abandoned under %ds and do not punish the rate.', $short));
    }

    /** @param array<string, mixed> $report */
    private static function sectionPeriodDelta(ReportPdfDocument $doc, array $report): void
    {
        $delta = is_array($report['period_delta'] ?? null) ? $report['period_delta'] : [];
        if ($delta === []) {
            return;
        }
        $doc->heading('Compared to prior period');
        $rows = [];
        foreach ($delta as $metric => $row) {
            if (!is_array($row)) {
                continue;
            }
            $cur = $row['current'] ?? 0;
            $pri = $row['prior'] ?? 0;
            $d = $row['delta'] ?? null;
            $rows[] = [
                self::metricLabel((string) $metric),
                self::metricValue((string) $metric, $cur),
                self::metricValue((string) $metric, $pri),
                $d === null ? '—' : (round(((float) $d) * 100) . '%'),
            ];
        }
        $doc->table(['Metric', 'This period', 'Prior period', 'Change'], $rows, [1.4, 1, 1, 0.8]);
    }

    /** @param array<string, mixed> $report */
    private static function sectionWaitPercentiles(ReportPdfDocument $doc, array $report): void
    {
        $p = is_array($report['wait_percentiles'] ?? null) ? $report['wait_percentiles'] : null;
        if ($p === null) {
            return;
        }
        $doc->heading('Wait percentiles (answered)');
        $doc->kpiGrid([
            ['label' => 'p50', 'value' => self::dur((int) ($p['p50'] ?? 0))],
            ['label' => 'p90', 'value' => self::dur((int) ($p['p90'] ?? 0))],
            ['label' => 'p95', 'value' => self::dur((int) ($p['p95'] ?? 0))],
            ['label' => 'Samples', 'value' => (string) (int) ($p['samples'] ?? 0)],
        ]);
    }

    /** @param array<string, mixed> $report */
    private static function sectionAgentKpis(ReportPdfDocument $doc, array $report): void
    {
        $a = is_array($report['agent_kpis'] ?? null) ? $report['agent_kpis'] : [];
        $pause = is_array($report['pause'] ?? null) ? $report['pause'] : [];
        $doc->heading('Agent totals');
        $doc->kpiGrid([
            ['label' => 'Missed rings', 'value' => (string) (int) ($a['missed'] ?? 0)],
            ['label' => 'Pauses', 'value' => (string) (int) ($a['pauses'] ?? $pause['pauses'] ?? 0)],
            ['label' => 'Time paused', 'value' => self::dur((int) ($a['pause_seconds'] ?? $pause['paused_seconds'] ?? 0))],
            ['label' => 'Ready (unpause)', 'value' => (string) (int) ($a['unpauses'] ?? 0)],
            ['label' => 'Logins', 'value' => (string) (int) ($a['logins'] ?? 0)],
            ['label' => 'Talk time', 'value' => self::dur((int) ($a['talk_seconds'] ?? 0))],
        ], 3);
    }

    /** @param array<string, mixed> $report */
    private static function sectionProductivity(ReportPdfDocument $doc, array $report): void
    {
        $p = is_array($report['productivity'] ?? null) ? $report['productivity'] : null;
        if ($p === null) {
            return;
        }
        $doc->heading('Productivity');
        $doc->kpiGrid([
            ['label' => 'Answered', 'value' => (string) (int) ($p['answered'] ?? 0)],
            ['label' => 'Talk time', 'value' => self::dur((int) ($p['talk_seconds'] ?? 0))],
            ['label' => 'AHT', 'value' => self::dur((int) ($p['aht_seconds'] ?? 0))],
        ]);
    }

    /** @param array<string, mixed> $report */
    private static function sectionPeaks(ReportPdfDocument $doc, array $report): void
    {
        $p = is_array($report['peaks'] ?? null) ? $report['peaks'] : null;
        if ($p === null) {
            return;
        }
        $doc->heading('Period peaks');
        $doc->kpiGrid([
            ['label' => 'Peak volume bucket', 'value' => (string) ($p['peak_offered_bucket'] ?? '—'), 'hint' => 'Offered ' . (string) (int) ($p['peak_offered'] ?? 0)],
            ['label' => 'Peak wait', 'value' => self::dur((int) ($p['peak_wait'] ?? 0))],
            ['label' => 'Peak talk', 'value' => self::dur((int) ($p['peak_talk'] ?? 0))],
        ], 3);
    }

    /** @param array<string, mixed> $charts */
    private static function sectionVolume(ReportPdfDocument $doc, array $charts): void
    {
        $vol = is_array($charts['volume'] ?? null) ? $charts['volume'] : [];
        if ($vol === []) {
            return;
        }
        $grain = (string) ($charts['grain'] ?? 'day');
        $points = [];
        foreach ($vol as $row) {
            if (!is_array($row)) {
                continue;
            }
            $bucket = (string) ($row['bucket'] ?? '');
            $label = $grain === 'hour' ? substr($bucket, 11, 5) : substr($bucket, 5, 5);
            $points[] = [
                'label' => $label !== '' ? $label : $bucket,
                'answered' => (int) ($row['answered'] ?? 0),
                'abandoned' => (int) ($row['abandoned'] ?? 0),
                'overflow' => (int) ($row['overflow'] ?? 0),
            ];
        }
        $doc->heading('Calls over time');
        $doc->paragraph($grain === 'hour' ? 'Stacked by hour.' : 'Stacked by day.');
        $doc->stackedVolumeChart('Volume', $points);
    }

    /** @param array<string, mixed> $charts */
    private static function sectionMix(ReportPdfDocument $doc, array $charts): void
    {
        $mix = is_array($charts['result_mix'] ?? null) ? $charts['result_mix'] : [];
        if ($mix === []) {
            return;
        }
        $parts = [];
        foreach ($mix as $row) {
            if (!is_array($row)) {
                continue;
            }
            $key = (string) ($row['result'] ?? 'other');
            $parts[] = [
                'label' => self::resultLabel($key),
                'value' => (int) ($row['calls'] ?? 0),
                'color' => self::MIX_COLOR[$key] ?? '#64748b',
            ];
        }
        $doc->heading('How calls ended');
        $doc->mixChart('Result mix', $parts);
    }

    /** @param array<string, mixed> $charts */
    private static function sectionWaitBuckets(ReportPdfDocument $doc, array $charts): void
    {
        $buckets = is_array($charts['wait_buckets'] ?? null) ? $charts['wait_buckets'] : [];
        if ($buckets === []) {
            return;
        }
        $bars = [];
        foreach ($buckets as $row) {
            if (!is_array($row)) {
                continue;
            }
            $bars[] = [
                'label' => (string) ($row['label'] ?? $row['id'] ?? ''),
                'value' => (int) ($row['total'] ?? 0),
                'color' => '#2f6fed',
            ];
        }
        $doc->heading('Wait distribution');
        $doc->barChart('Wait before answer or leave', $bars);
    }

    /** @param array<string, mixed> $report */
    private static function sectionTalkBuckets(ReportPdfDocument $doc, array $report): void
    {
        $buckets = is_array($report['talk_buckets'] ?? null) ? $report['talk_buckets'] : [];
        if ($buckets === []) {
            return;
        }
        $bars = [];
        foreach ($buckets as $row) {
            if (!is_array($row)) {
                continue;
            }
            $bars[] = [
                'label' => (string) ($row['label'] ?? ''),
                'value' => (int) ($row['calls'] ?? 0),
                'color' => '#12805c',
            ];
        }
        $doc->heading('Talk distribution');
        $doc->barChart('Talk length of answered visits', $bars);
    }

    /** @param array<string, mixed> $report */
    private static function sectionByHour(ReportPdfDocument $doc, array $report): void
    {
        $rows = is_array($report['by_hour'] ?? null) ? $report['by_hour'] : [];
        if ($rows === []) {
            return;
        }
        $doc->heading('By hour of day');
        $bars = [];
        $table = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $label = sprintf('%02d:00', (int) ($row['hour'] ?? 0));
            $bars[] = ['label' => $label, 'value' => (int) ($row['offered'] ?? 0), 'color' => '#2f6fed'];
            $table[] = [
                $label,
                (string) (int) ($row['offered'] ?? 0),
                (string) (int) ($row['answered'] ?? 0),
                (string) (int) ($row['abandoned'] ?? 0),
                self::pct($row['service_level'] ?? 0),
            ];
        }
        $doc->barChart('Offered by hour', $bars);
        $doc->table(['Hour', 'Offered', 'Answered', 'Abandoned', 'SL'], $table, [0.8, 1, 1, 1, 0.8]);
    }

    /** @param array<string, mixed> $report */
    private static function sectionByDow(ReportPdfDocument $doc, array $report): void
    {
        $rows = is_array($report['by_dow'] ?? null) ? $report['by_dow'] : [];
        if ($rows === []) {
            return;
        }
        $doc->heading('By weekday');
        $bars = [];
        $table = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $label = (string) ($row['label'] ?? '');
            $bars[] = ['label' => $label, 'value' => (int) ($row['offered'] ?? 0)];
            $table[] = [
                $label,
                (string) (int) ($row['offered'] ?? 0),
                (string) (int) ($row['answered'] ?? 0),
                (string) (int) ($row['abandoned'] ?? 0),
                self::pct($row['service_level'] ?? 0),
            ];
        }
        $doc->barChart('Offered by weekday', $bars);
        $doc->table(['Weekday', 'Offered', 'Answered', 'Abandoned', 'SL'], $table, [1.2, 1, 1, 1, 0.8]);
    }

    /** @param array<string, mixed> $report */
    private static function sectionHeatmap(ReportPdfDocument $doc, array $report): void
    {
        $cells = is_array($report['heatmap'] ?? null) ? $report['heatmap'] : [];
        if ($cells === []) {
            return;
        }
        // Flatten to top hours by offered for a readable table (full 7×24 grid is too dense for letter PDF).
        usort($cells, static fn (array $a, array $b): int => ((int) ($b['offered'] ?? 0)) <=> ((int) ($a['offered'] ?? 0)));
        $labels = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
        $doc->heading('Hour × weekday (busiest cells)');
        $table = [];
        foreach (array_slice($cells, 0, 40) as $cell) {
            if (!is_array($cell)) {
                continue;
            }
            $dow = (int) ($cell['dow'] ?? 0);
            $table[] = [
                $labels[$dow] ?? (string) $dow,
                sprintf('%02d:00', (int) ($cell['hour'] ?? 0)),
                (string) (int) ($cell['offered'] ?? 0),
                self::pct($cell['service_level'] ?? 0),
            ];
        }
        $doc->table(['Weekday', 'Hour', 'Offered', 'SL'], $table, [1.2, 0.8, 1, 0.8]);
    }

    /** @param array<string, mixed> $report */
    private static function sectionByQueue(ReportPdfDocument $doc, array $report): void
    {
        $rows = is_array($report['by_queue'] ?? null) ? $report['by_queue'] : [];
        $doc->heading('By queue');
        if ($rows === []) {
            $doc->paragraph('No queue rows in this range.');

            return;
        }
        $table = [];
        foreach (array_slice($rows, 0, 80) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $table[] = [
                (string) ($row['queue'] ?? ''),
                (string) (int) ($row['offered'] ?? 0),
                (string) (int) ($row['answered'] ?? 0),
                (string) (int) ($row['abandoned'] ?? 0),
                self::pct($row['service_level'] ?? 0),
                self::dur((int) ($row['asa_seconds'] ?? 0)),
                self::dur((int) ($row['aht_seconds'] ?? 0)),
                self::dur((int) ($row['max_wait'] ?? 0)),
            ];
        }
        $doc->table(['Queue', 'Offered', 'Answered', 'Abandoned', 'SL', 'ASA', 'AHT', 'Max wait'], $table, [1.4, 0.8, 0.8, 0.9, 0.7, 0.8, 0.8, 0.9]);
    }

    /** @param array<string, mixed> $report */
    private static function sectionByAgent(ReportPdfDocument $doc, array $report): void
    {
        $rows = is_array($report['by_agent'] ?? null) ? $report['by_agent'] : [];
        if ($rows === []) {
            return;
        }
        $doc->heading('By agent');
        $bars = [];
        foreach (array_slice($rows, 0, 12) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $bars[] = [
                'label' => (string) ($row['agent'] ?? ''),
                'value' => (int) ($row['answered'] ?? 0),
                'color' => '#12805c',
            ];
        }
        if ($bars !== []) {
            $doc->barChart('Answered by agent', $bars);
        }
        $pauseBars = [];
        $sorted = $rows;
        usort($sorted, static fn (array $a, array $b): int => ((int) ($b['pause_seconds'] ?? 0)) <=> ((int) ($a['pause_seconds'] ?? 0)));
        foreach (array_slice($sorted, 0, 12) as $row) {
            if (!is_array($row)) {
                continue;
            }
            if ((int) ($row['pause_seconds'] ?? 0) <= 0) {
                continue;
            }
            $pauseBars[] = [
                'label' => (string) ($row['agent'] ?? ''),
                'value' => (int) ($row['pause_seconds'] ?? 0),
                'color' => '#b45309',
            ];
        }
        if ($pauseBars !== []) {
            $doc->barChart('Time paused (seconds)', $pauseBars, 's');
        }
        $table = [];
        foreach (array_slice($rows, 0, 80) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $table[] = [
                (string) ($row['agent'] ?? ''),
                (string) (int) ($row['answered'] ?? 0),
                (string) (int) ($row['missed'] ?? 0),
                self::dur((int) ($row['aht_seconds'] ?? 0)),
                self::dur((int) ($row['talk_seconds'] ?? 0)),
                (string) (int) ($row['pauses'] ?? 0),
                self::dur((int) ($row['pause_seconds'] ?? 0)),
                (string) (int) ($row['unpauses'] ?? 0),
            ];
        }
        $doc->table(['Agent', 'Answered', 'Missed', 'AHT', 'Talk', 'Pauses', 'Paused', 'Unpause'], $table, [1.4, 0.8, 0.7, 0.7, 0.75, 0.7, 0.8, 0.75]);
    }

    /** @param array<string, mixed> $report */
    private static function sectionAgentByQueue(ReportPdfDocument $doc, array $report): void
    {
        $rows = is_array($report['agent_by_queue'] ?? null) ? $report['agent_by_queue'] : [];
        if ($rows === []) {
            return;
        }
        $doc->heading('Agent by queue');
        $table = [];
        foreach (array_slice($rows, 0, 100) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $table[] = [
                (string) ($row['agent'] ?? ''),
                (string) ($row['queue'] ?? ''),
                (string) (int) ($row['answered'] ?? 0),
                self::dur((int) ($row['talk_seconds'] ?? 0)),
            ];
        }
        $doc->table(['Agent', 'Queue', 'Answered', 'Talk'], $table, [1.2, 1.2, 0.8, 0.8]);
    }

    /** @param array<string, mixed> $report */
    private static function sectionPause(ReportPdfDocument $doc, array $report): void
    {
        $pause = is_array($report['pause'] ?? null) ? $report['pause'] : [];
        $reasons = is_array($pause['by_reason'] ?? null) ? $pause['by_reason'] : [];
        $doc->heading('Pause by reason');
        if ($reasons === []) {
            $doc->paragraph('No pause sessions in this range.');

            return;
        }
        $table = [];
        foreach ($reasons as $row) {
            if (!is_array($row)) {
                continue;
            }
            $table[] = [
                (string) (($row['label'] ?? '') !== '' ? $row['label'] : ($row['code'] ?? '')),
                (string) (int) ($row['pauses'] ?? 0),
                self::dur((int) ($row['seconds'] ?? 0)),
            ];
        }
        $doc->table(['Reason', 'Pauses', 'Time'], $table, [2, 0.8, 1]);
    }

    /** @param array<string, mixed> $report */
    private static function sectionPauseByAgent(ReportPdfDocument $doc, array $report): void
    {
        $block = is_array($report['pause_by_agent'] ?? null) ? $report['pause_by_agent'] : [];
        $rows = is_array($block['rows'] ?? null) ? $block['rows'] : [];
        $doc->heading('Pause by agent and reason');
        $doc->paragraph('Each row is one agent and one pause reason, with count and duration.');
        if ($rows === []) {
            $doc->paragraph('No pause sessions in this range.');

            return;
        }
        $table = [];
        foreach (array_slice($rows, 0, 200) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $table[] = [
                (string) ($row['agent'] ?? ''),
                (string) (($row['label'] ?? '') !== '' ? $row['label'] : ($row['code'] ?? '')),
                (string) (int) ($row['pauses'] ?? 0),
                self::dur((int) ($row['seconds'] ?? 0)),
            ];
        }
        $doc->table(['Agent', 'Reason', 'Pauses', 'Time'], $table, [1.4, 1.4, 0.7, 0.9]);
    }

    /** @param array<string, mixed> $report */
    private static function sectionMissed(ReportPdfDocument $doc, array $report): void
    {
        $rows = is_array($report['missed_rings'] ?? null) ? $report['missed_rings'] : [];
        $doc->heading('Missed rings');
        if ($rows === []) {
            $doc->paragraph('No missed rings in this range.');

            return;
        }
        $table = [];
        foreach (array_slice($rows, 0, 100) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $table[] = [
                (string) ($row['agent'] ?? ''),
                (string) ($row['queue_name'] ?? '—'),
                self::fmtWhen((string) ($row['occurred_at'] ?? '')),
                '1',
            ];
        }
        $doc->table(['Agent', 'Queue', 'When', 'Missed'], $table, [1.2, 1.2, 1.4, 0.7]);
    }

    /** @param array<string, mixed> $report */
    private static function sectionBreaches(ReportPdfDocument $doc, array $report): void
    {
        $rows = is_array($report['breaches'] ?? null) ? $report['breaches'] : [];
        $doc->heading('SLA breaches');
        if ($rows === []) {
            $doc->paragraph('No SLA breaches in this range.');

            return;
        }
        $table = [];
        foreach (array_slice($rows, 0, 100) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $table[] = [
                self::fmtWhen((string) ($row['offered_at'] ?? '')),
                (string) ($row['queue_name'] ?? ''),
                (string) (($row['caller'] ?? '') !== '' ? $row['caller'] : '—'),
                (string) (($row['agent'] ?? '') !== '' ? $row['agent'] : '—'),
                self::dur((int) ($row['wait_seconds'] ?? 0)),
            ];
        }
        $doc->table(['Offered', 'Queue', 'Caller', 'Agent', 'Wait'], $table, [1.4, 1, 1, 1, 0.7]);
    }

    /** @param array<string, mixed> $report */
    private static function sectionOutliers(ReportPdfDocument $doc, array $report): void
    {
        $rows = is_array($report['outliers'] ?? null) ? $report['outliers'] : [];
        $doc->heading('Handle-time outliers');
        if ($rows === []) {
            $doc->paragraph('No handle-time outliers in this range.');

            return;
        }
        $table = [];
        foreach (array_slice($rows, 0, 100) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $table[] = [
                self::fmtWhen((string) ($row['offered_at'] ?? '')),
                (string) ($row['queue_name'] ?? ''),
                (string) (($row['agent'] ?? '') !== '' ? $row['agent'] : '—'),
                self::dur((int) ($row['talk_seconds'] ?? 0)),
                self::dur((int) ($row['wait_seconds'] ?? 0)),
            ];
        }
        $doc->table(['Offered', 'Queue', 'Agent', 'Talk', 'Wait'], $table, [1.4, 1, 1, 0.8, 0.8]);
    }

    /** @param array<string, mixed> $report */
    private static function sectionCalls(ReportPdfDocument $doc, array $report): void
    {
        $rows = is_array($report['calls'] ?? null) ? $report['calls'] : [];
        $doc->heading('Call visits');
        if ($rows === []) {
            $doc->paragraph('No queue visits in this range.');

            return;
        }
        $table = [];
        foreach (array_slice($rows, 0, 120) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $table[] = [
                self::fmtWhen((string) ($row['offered_at'] ?? '')),
                (string) ($row['queue_name'] ?? ''),
                (string) (($row['caller'] ?? '') !== '' ? $row['caller'] : '—'),
                (string) (($row['agent'] ?? '') !== '' ? $row['agent'] : '—'),
                self::resultLabel(QueueReportMath::classify((string) ($row['disposition'] ?? ''))),
                self::dur((int) ($row['wait_seconds'] ?? 0)),
                self::dur((int) ($row['talk_seconds'] ?? 0)),
            ];
        }
        $doc->table(['Offered', 'Queue', 'Caller', 'Agent', 'Result', 'Wait', 'Talk'], $table, [1.3, 1, 0.9, 0.9, 0.9, 0.7, 0.7]);
    }

    private static function label(string $key): string
    {
        return self::LABELS[$key] ?? ucwords(str_replace(['tpl.', 'cat.', '_'], ['', '', ' '], $key));
    }

    private static function ledeFor(string $ledeKey, string $fallbackTitle): string
    {
        // Prefer short static ledes aligned with UI; empty is fine.
        $map = [
            'tpl.performance.lede' => 'Offered, answered, abandoned, service level, and wait.',
            'tpl.service_level.lede' => 'Answered within the SLA window, with the formula and counts behind the rate.',
            'tpl.abandoned.lede' => 'Who left, how long they waited, and short hangups.',
            'tpl.agents.lede' => 'Answered, missed rings, pause, and login.',
            'tpl.executive.lede' => 'KPIs, period change, and queue rollup.',
            'tpl.period_compare.lede' => 'This range versus the prior equal window.',
            'tpl.asa_wait.lede' => 'Speed of answer and wait percentiles.',
            'tpl.sla_breaches.lede' => 'Late answers and late abandons past the SLA target.',
        ];

        return $map[$ledeKey] ?? ('Report: ' . $fallbackTitle . '.');
    }

    private static function resultLabel(string $key): string
    {
        return match ($key) {
            'answered' => 'Answered',
            'abandoned' => 'Abandoned',
            'overflow' => 'Left waiting',
            'open' => 'Still waiting',
            default => 'Other',
        };
    }

    private static function metricLabel(string $metric): string
    {
        return match ($metric) {
            'offered' => 'Offered',
            'answered' => 'Answered',
            'abandoned' => 'Abandoned',
            'answer_rate' => 'Answer rate',
            'service_level' => 'Service level',
            'asa_seconds' => 'ASA',
            'aht_seconds' => 'AHT',
            'max_wait' => 'Longest wait',
            default => ucwords(str_replace('_', ' ', $metric)),
        };
    }

    private static function metricValue(string $metric, mixed $value): string
    {
        if ($metric === 'service_level' || $metric === 'answer_rate') {
            return self::pct($value);
        }
        if (str_ends_with($metric, '_seconds') || $metric === 'max_wait') {
            return self::dur((int) $value);
        }

        return (string) $value;
    }

    private static function pct(mixed $value): string
    {
        return round(((float) $value) * 100) . '%';
    }

    private static function dur(int $seconds): string
    {
        $total = max(0, $seconds);
        $h = intdiv($total, 3600);
        $m = intdiv($total % 3600, 60);
        $s = $total % 60;
        if ($h > 0) {
            return sprintf('%dh %dm', $h, $m);
        }
        if ($m > 0) {
            return sprintf('%dm %ds', $m, $s);
        }

        return sprintf('%ds', $s);
    }

    private static function fmtWhen(string $raw): string
    {
        $raw = trim($raw);
        if ($raw === '') {
            return '—';
        }
        if (preg_match('/^(\d{4}-\d{2}-\d{2})[ T](\d{2}:\d{2})/', $raw, $m)) {
            return $m[1] . ' ' . $m[2];
        }

        return $raw;
    }
}
