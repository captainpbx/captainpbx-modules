<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Queuereports\Service;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Queue\QueueFacts;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;

final class QueueReportsService
{
    public function __construct(
        private readonly QueueFacts $facts,
        private readonly CurrentTenant $current,
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
        private readonly RecordsFactory $factory,
    ) {
    }

    /**
     * @return array{categories: list<array<string, mixed>>, templates: list<array{id: string, label: string, category: string}>}
     */
    public function templates(): array
    {
        $this->authorize();
        $this->current->requireTenant();
        $categories = [];
        $flat = [];
        foreach (ReportCatalog::categories() as $cat) {
            $reports = [];
            foreach ($cat['reports'] as $report) {
                $reports[] = [
                    'id' => $report['id'],
                    'label_key' => $report['label_key'],
                    'lede_key' => $report['lede_key'],
                    'sections' => $report['sections'],
                    'call_filter' => $report['call_filter'] ?? 'all',
                ];
                $flat[] = [
                    'id' => (string) $report['id'],
                    'label' => (string) $report['label_key'],
                    'category' => (string) $cat['id'],
                ];
            }
            $categories[] = [
                'id' => $cat['id'],
                'label_key' => $cat['label_key'],
                'lede_key' => $cat['lede_key'],
                'report_count' => count($reports),
                'reports' => $reports,
            ];
        }

        return ['categories' => $categories, 'templates' => $flat];
    }

    /**
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    public function report(array $query): array
    {
        $this->authorize();
        $ctx = $this->current->requireTenant();
        $parsed = $this->parseQuery($query);
        $meta = ReportCatalog::reportIndex()[$parsed['template']];
        $rows = $this->facts->callFactsFiltered($ctx, [
            'from' => $parsed['from'],
            'to' => $parsed['to'],
            'queue_id' => $parsed['queue_id'],
            'limit' => 8000,
        ]);
        $window = [
            'from' => $parsed['from'],
            'to' => $parsed['to'],
            'queue_id' => $parsed['queue_id'],
        ];
        $pause = $this->facts->pauseSummary($ctx, $window);
        $attempts = $this->facts->attemptFactsFiltered($ctx, $window + ['limit' => 8000]);
        $pauses = $this->facts->pauseSessionsFiltered($ctx, $window + ['limit' => 8000]);
        $members = $this->facts->memberFactsFiltered($ctx, $window + ['limit' => 8000]);
        $directory = $this->facts->agentDirectory($ctx);
        $agentId = $parsed['agent_id'];
        if ($agentId !== '') {
            $pauses = array_values(array_filter(
                $pauses,
                static fn (array $row): bool => (string) ($row['extension_id'] ?? '') === $agentId,
            ));
        }
        $sla = $parsed['sla_seconds'];
        $short = $parsed['short_abandon_seconds'];
        $kpis = QueueReportMath::kpis($rows, $sla, $short);
        $byAgent = QueueReportMath::byAgent($rows, $attempts, $pauses, $members, $directory, $parsed['from'], $parsed['to']);
        if ($agentId !== '') {
            $wantNumber = '';
            $wantLabel = '';
            foreach ($directory as $dir) {
                if ((string) ($dir['id'] ?? '') !== $agentId) {
                    continue;
                }
                $wantNumber = (string) ($dir['number'] ?? '');
                $name = trim((string) ($dir['name'] ?? ''));
                $wantLabel = $name !== '' && $wantNumber !== '' ? $name . ' (' . $wantNumber . ')' : $wantNumber;
                break;
            }
            $byAgent = array_values(array_filter(
                $byAgent,
                static function (array $row) use ($wantNumber, $wantLabel): bool {
                    $agent = (string) ($row['agent'] ?? '');
                    $key = (string) ($row['key'] ?? '');
                    if ($wantLabel !== '' && $agent === $wantLabel) {
                        return true;
                    }
                    if ($wantNumber === '') {
                        return false;
                    }

                    return $key === $wantNumber
                        || $agent === $wantNumber
                        || str_ends_with($agent, '(' . $wantNumber . ')');
                },
            ));
        }

        $reasonLabels = [];
        foreach (is_array($pause['by_reason'] ?? null) ? $pause['by_reason'] : [] as $reasonRow) {
            if (!is_array($reasonRow)) {
                continue;
            }
            $code = strtolower(trim((string) ($reasonRow['code'] ?? '')));
            if ($code !== '') {
                $reasonLabels[$code] = (string) ($reasonRow['label'] ?? $code);
            }
        }
        $pauseByAgent = QueueReportMath::pauseByAgentReason(
            $pauses,
            $directory,
            $parsed['from'],
            $parsed['to'],
            $reasonLabels,
            $agentId,
        );
        // When filtering one agent, rebuild reason rollup from that agent's sessions.
        if ($agentId !== '' && $pauseByAgent['agents'] !== []) {
            $agentPause = $pauseByAgent['agents'][0];
            $pause = [
                'pauses' => (int) ($agentPause['pauses'] ?? 0),
                'paused_seconds' => (int) ($agentPause['pause_seconds'] ?? 0),
                'open' => 0,
                'by_reason' => $agentPause['by_reason'] ?? [],
            ];
        }

        $priorWindow = $this->priorWindow($parsed['from'], $parsed['to']);
        $priorRows = $this->facts->callFactsFiltered($ctx, [
            'from' => $priorWindow['from'],
            'to' => $priorWindow['to'],
            'queue_id' => $parsed['queue_id'],
            'limit' => 8000,
        ]);
        $priorKpis = QueueReportMath::kpis($priorRows, $sla, $short);

        $calls = $this->filterCalls($rows, (string) ($meta['call_filter'] ?? 'all'), $directory, $sla);
        $breaches = array_map(
            static function (array $row) use ($directory): array {
                $row['agent'] = QueueReportMath::agentLabel((string) ($row['agent_interface'] ?? ''), $directory);

                return $row;
            },
            QueueReportMath::slaBreaches($rows, $sla),
        );
        $outliers = array_map(
            static function (array $row) use ($directory): array {
                $row['agent'] = QueueReportMath::agentLabel((string) ($row['agent_interface'] ?? ''), $directory);

                return $row;
            },
            QueueReportMath::ahtOutliers($rows),
        );

        $agentOptions = [];
        foreach ($directory as $dir) {
            $id = (string) ($dir['id'] ?? '');
            if ($id === '') {
                continue;
            }
            $num = (string) ($dir['number'] ?? '');
            $name = trim((string) ($dir['name'] ?? ''));
            $agentOptions[] = [
                'id' => $id,
                'number' => $num,
                'name' => $name,
                'label' => $name !== '' && $num !== '' ? $name . ' (' . $num . ')' : ($num !== '' ? $num : $id),
            ];
        }
        usort($agentOptions, static fn (array $a, array $b): int => ($a['label'] <=> $b['label']));

        $catalog = $this->templates();

        return [
            'template' => $parsed['template'],
            'category' => $meta['category'],
            'sections' => $meta['sections'],
            'label_key' => $meta['label_key'],
            'lede_key' => $meta['lede_key'],
            'categories' => $catalog['categories'],
            'templates' => $catalog['templates'],
            'from' => $parsed['from'],
            'to' => $parsed['to'],
            'prior_from' => $priorWindow['from'],
            'prior_to' => $priorWindow['to'],
            'queue_id' => $parsed['queue_id'],
            'agent_id' => $agentId,
            'queues' => $this->facts->reportQueues($ctx),
            'agent_options' => $agentOptions,
            'kpis' => $kpis,
            'charts' => [
                'grain' => (strtotime($parsed['to']) - strtotime($parsed['from'])) <= 172800 ? 'hour' : 'day',
                'volume' => QueueReportMath::volume($rows, $parsed['from'], $parsed['to'], $sla),
                'result_mix' => QueueReportMath::resultMix($rows),
                'wait_buckets' => QueueReportMath::waitBuckets($rows),
            ],
            'wait_percentiles' => QueueReportMath::waitPercentiles($rows, 'answered'),
            'talk_buckets' => QueueReportMath::talkBuckets($rows),
            'by_queue' => QueueReportMath::byQueue($rows, $sla, $short),
            'by_agent' => $byAgent,
            'agent_kpis' => QueueReportMath::agentRollup($byAgent),
            'agent_by_queue' => QueueReportMath::agentByQueue($rows, $directory),
            'pause' => $pause,
            'pause_by_agent' => $pauseByAgent,
            'calls' => $calls,
            'call_count' => count($rows),
            'missed_rings' => QueueReportMath::missedRingRows($attempts, $directory),
            'by_hour' => QueueReportMath::byHourOfDay($rows, $sla, $short),
            'by_dow' => QueueReportMath::byDayOfWeek($rows, $sla, $short),
            'heatmap' => QueueReportMath::heatmap($rows, $sla, $short),
            'peaks' => QueueReportMath::periodPeaks($rows, $parsed['from'], $parsed['to']),
            'period_delta' => QueueReportMath::periodDelta($kpis, $priorKpis),
            'breaches' => $breaches,
            'outliers' => $outliers,
            'productivity' => QueueReportMath::productivity($byAgent, $kpis),
            'branding' => $this->branding(),
        ];
    }

    /**
     * @param array<string, mixed> $query
     * @return array{body: string, content_type: string, filename: string}
     */
    public function export(array $query): array
    {
        $this->authorize();
        $report = $this->report($query);
        $format = strtolower(trim((string) ($query['format'] ?? 'csv')));
        if ($format === 'json') {
            return [
                'body' => json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n",
                'content_type' => 'application/json; charset=UTF-8',
                'filename' => 'queue-report.json',
            ];
        }
        if ($format === 'pdf') {
            $pdf = QueueReportPdf::render($report);

            return [
                'body' => $pdf,
                'content_type' => 'application/pdf',
                'filename' => 'queue-report.pdf',
            ];
        }
        if ($format !== 'csv') {
            throw new ValidationException(['format' => ['csv_json_or_pdf']]);
        }

        return [
            'body' => $this->toCsv($report),
            'content_type' => 'text/csv; charset=UTF-8',
            'filename' => 'queue-report.csv',
        ];
    }

    /**
     * @param array<string, mixed> $query
     * @return array{template: string, from: string, to: string, queue_id: string, agent_id: string, sla_seconds: int, short_abandon_seconds: int}
     */
    private function parseQuery(array $query): array
    {
        $template = strtolower(trim((string) ($query['template'] ?? 'performance')));
        if (!ReportCatalog::has($template)) {
            $template = 'performance';
        }
        $from = trim((string) ($query['from'] ?? ''));
        $to = trim((string) ($query['to'] ?? ''));
        if ($from === '' || $to === '') {
            $from = date('Y-m-d 00:00:00.000000', strtotime('-6 days'));
            $to = date('Y-m-d 23:59:59.000000');
        }
        $sla = max(5, min(300, (int) ($query['sla_seconds'] ?? 20)));
        $short = max(0, min(60, (int) ($query['short_abandon_seconds'] ?? 5)));

        return [
            'template' => $template,
            'from' => $from,
            'to' => $to,
            'queue_id' => trim((string) ($query['queue_id'] ?? '')),
            'agent_id' => trim((string) ($query['agent_id'] ?? '')),
            'sla_seconds' => $sla,
            'short_abandon_seconds' => $short,
        ];
    }

    /**
     * @return array{from: string, to: string}
     */
    private function priorWindow(string $from, string $to): array
    {
        $a = strtotime($from) ?: time();
        $b = strtotime($to) ?: time();
        $span = max(1, $b - $a);
        $priorTo = $a - 1;
        $priorFrom = $priorTo - $span;

        return [
            'from' => date('Y-m-d H:i:s.000000', $priorFrom),
            'to' => date('Y-m-d H:i:s.000000', $priorTo),
        ];
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param list<array{id?: string, number?: string, name?: string}> $directory
     * @return list<array<string, mixed>>
     */
    private function filterCalls(array $rows, string $filter, array $directory, int $slaSeconds): array
    {
        $filtered = match ($filter) {
            'answered' => array_values(array_filter(
                $rows,
                static fn (array $row): bool => QueueReportMath::classify((string) ($row['disposition'] ?? '')) === 'answered',
            )),
            'abandoned' => array_values(array_filter(
                $rows,
                static fn (array $row): bool => QueueReportMath::classify((string) ($row['disposition'] ?? '')) === 'abandoned',
            )),
            'overflow' => array_values(array_filter(
                $rows,
                static fn (array $row): bool => QueueReportMath::classify((string) ($row['disposition'] ?? '')) === 'overflow',
            )),
            'unanswered' => array_values(array_filter(
                $rows,
                static function (array $row): bool {
                    $c = QueueReportMath::classify((string) ($row['disposition'] ?? ''));

                    return $c === 'abandoned' || $c === 'overflow';
                },
            )),
            default => $rows,
        };
        $calls = array_slice($filtered, 0, 200);

        return array_map(
            static function (array $row) use ($directory, $slaSeconds): array {
                $row['agent'] = QueueReportMath::agentLabel((string) ($row['agent_interface'] ?? ''), $directory);
                $wait = max(0, (int) ($row['wait_seconds'] ?? 0));
                $class = QueueReportMath::classify((string) ($row['disposition'] ?? ''));
                $row['within_sla'] = $class === 'answered' && $wait <= $slaSeconds;

                return $row;
            },
            $calls,
        );
    }

    /**
     * @return array{product_name: string, logo_path: string|null}
     */
    private function branding(): array
    {
        try {
            $row = $this->factory->system('settings_platform')->all()[0] ?? null;
        } catch (\Throwable) {
            $row = null;
        }

        return [
            'product_name' => (string) ($row['product_name'] ?? 'CaptainPBX'),
            'logo_path' => isset($row['logo_path']) && is_string($row['logo_path']) && trim($row['logo_path']) !== ''
                ? trim($row['logo_path'])
                : 'brand/logo-lockup.png',
        ];
    }

    /**
     * @param array<string, mixed> $report
     */
    private function toCsv(array $report): string
    {
        $kpis = is_array($report['kpis'] ?? null) ? $report['kpis'] : [];
        $lines = [];
        $lines[] = ['section', 'metric', 'value'];
        foreach (['offered', 'answered', 'abandoned', 'short_abandoned', 'overflow', 'answer_rate', 'service_level', 'asa_seconds', 'avg_abandon_wait', 'aht_seconds', 'talk_seconds', 'max_wait'] as $key) {
            $lines[] = ['kpi', $key, (string) ($kpis[$key] ?? '')];
        }
        $lines[] = [];
        $lines[] = ['queue', 'offered', 'answered', 'abandoned', 'overflow', 'service_level', 'asa_seconds', 'aht_seconds', 'max_wait'];
        foreach (is_array($report['by_queue'] ?? null) ? $report['by_queue'] : [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $lines[] = [
                (string) ($row['queue'] ?? ''),
                (string) ($row['offered'] ?? 0),
                (string) ($row['answered'] ?? 0),
                (string) ($row['abandoned'] ?? 0),
                (string) ($row['overflow'] ?? 0),
                (string) ($row['service_level'] ?? 0),
                (string) ($row['asa_seconds'] ?? 0),
                (string) ($row['aht_seconds'] ?? 0),
                (string) ($row['max_wait'] ?? 0),
            ];
        }
        $lines[] = [];
        $lines[] = ['agent', 'answered', 'missed', 'talk_seconds', 'aht_seconds', 'avg_wait', 'pauses', 'pause_seconds', 'unpauses', 'logins'];
        foreach (is_array($report['by_agent'] ?? null) ? $report['by_agent'] : [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $lines[] = [
                (string) ($row['agent'] ?? ''),
                (string) ($row['answered'] ?? 0),
                (string) ($row['missed'] ?? 0),
                (string) ($row['talk_seconds'] ?? 0),
                (string) ($row['aht_seconds'] ?? 0),
                (string) ($row['avg_wait'] ?? 0),
                (string) ($row['pauses'] ?? 0),
                (string) ($row['pause_seconds'] ?? 0),
                (string) ($row['unpauses'] ?? 0),
                (string) ($row['logins'] ?? 0),
            ];
        }
        $lines[] = [];
        $lines[] = ['agent', 'reason', 'pauses', 'seconds'];
        $pauseByAgent = is_array($report['pause_by_agent'] ?? null) ? $report['pause_by_agent'] : [];
        foreach (is_array($pauseByAgent['rows'] ?? null) ? $pauseByAgent['rows'] : [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $lines[] = [
                (string) ($row['agent'] ?? ''),
                (string) ($row['label'] ?? $row['code'] ?? ''),
                (string) ($row['pauses'] ?? 0),
                (string) ($row['seconds'] ?? 0),
            ];
        }
        $lines[] = [];
        $lines[] = ['offered_at', 'queue', 'caller', 'agent', 'disposition', 'wait_seconds', 'talk_seconds'];
        foreach (is_array($report['calls'] ?? null) ? $report['calls'] : [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $lines[] = [
                (string) ($row['offered_at'] ?? ''),
                (string) ($row['queue_name'] ?? ''),
                (string) ($row['caller'] ?? ''),
                (string) ($row['agent'] ?? $row['agent_interface'] ?? ''),
                (string) ($row['disposition'] ?? ''),
                (string) ($row['wait_seconds'] ?? 0),
                (string) ($row['talk_seconds'] ?? 0),
            ];
        }
        $out = '';
        foreach ($lines as $row) {
            if ($row === []) {
                $out .= "\n";
                continue;
            }
            $out .= implode(',', array_map(static function (string $cell): string {
                if (str_contains($cell, ',') || str_contains($cell, '"') || str_contains($cell, "\n")) {
                    return '"' . str_replace('"', '""', $cell) . '"';
                }

                return $cell;
            }, $row)) . "\n";
        }

        return $out;
    }

    private function authorize(): void
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'queuereports.read');
    }
}
