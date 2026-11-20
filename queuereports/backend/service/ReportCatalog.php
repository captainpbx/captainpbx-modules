<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Queuereports\Service;

/**
 * Category → report catalog for Queue Analytics. Labels are i18n keys (tpl.* / cat.*).
 */
final class ReportCatalog
{
    /** @var list<string> */
    public const SECTION_KEYS = [
        'kpis',
        'sl_formula',
        'volume',
        'result_mix',
        'wait_buckets',
        'wait_percentiles',
        'talk_buckets',
        'by_queue',
        'by_agent',
        'agent_kpis',
        'pause',
        'pause_by_agent',
        'calls',
        'missed_rings',
        'by_hour',
        'by_dow',
        'heatmap',
        'peaks',
        'period_delta',
        'breaches',
        'outliers',
        'agent_by_queue',
        'productivity',
    ];

    /**
     * @return list<array{id: string, label_key: string, lede_key: string, reports: list<array<string, mixed>>}>
     */
    public static function categories(): array
    {
        return [
            [
                'id' => 'operations',
                'label_key' => 'cat.operations',
                'lede_key' => 'cat.operations.lede',
                'reports' => [
                    self::report('performance', 'operations', ['kpis', 'volume', 'result_mix', 'wait_buckets', 'by_queue', 'calls']),
                    self::report('abandoned', 'operations', ['kpis', 'wait_buckets', 'calls'], ['call_filter' => 'abandoned']),
                    self::report('ring_offer', 'operations', ['kpis', 'by_agent', 'agent_kpis', 'missed_rings']),
                    self::report('busy_overflow', 'operations', ['kpis', 'result_mix', 'by_queue', 'calls'], ['call_filter' => 'overflow']),
                    self::report('period_peaks', 'operations', ['kpis', 'peaks', 'volume']),
                ],
            ],
            [
                'id' => 'call_detail',
                'label_key' => 'cat.call_detail',
                'lede_key' => 'cat.call_detail.lede',
                'reports' => [
                    self::report('answered_visits', 'call_detail', ['kpis', 'calls'], ['call_filter' => 'answered']),
                    self::report('unanswered_visits', 'call_detail', ['kpis', 'calls'], ['call_filter' => 'unanswered']),
                    self::report('all_visits', 'call_detail', ['kpis', 'result_mix', 'calls']),
                    self::report('call_length', 'call_detail', ['kpis', 'talk_buckets', 'by_agent']),
                ],
            ],
            [
                'id' => 'service_level',
                'label_key' => 'cat.service_level',
                'lede_key' => 'cat.service_level.lede',
                'reports' => [
                    self::report('service_level', 'service_level', ['kpis', 'sl_formula', 'volume', 'by_queue']),
                    self::report('asa_wait', 'service_level', ['kpis', 'wait_percentiles', 'wait_buckets']),
                    self::report('sla_breaches', 'service_level', ['kpis', 'breaches']),
                    self::report('sl_trend', 'service_level', ['kpis', 'volume', 'by_hour']),
                ],
            ],
            [
                'id' => 'distribution',
                'label_key' => 'cat.distribution',
                'lede_key' => 'cat.distribution.lede',
                'reports' => [
                    self::report('by_hour', 'distribution', ['kpis', 'by_hour']),
                    self::report('by_dow', 'distribution', ['kpis', 'by_dow']),
                    self::report('heatmap', 'distribution', ['kpis', 'heatmap']),
                ],
            ],
            [
                'id' => 'agents',
                'label_key' => 'cat.agents',
                'lede_key' => 'cat.agents.lede',
                'reports' => [
                    self::report('agents', 'agents', ['kpis', 'agent_kpis', 'by_agent', 'pause', 'pause_by_agent']),
                    self::report('agent_scorecard', 'agents', ['kpis', 'by_agent', 'pause', 'pause_by_agent', 'calls'], ['needs_agent' => false]),
                    self::report('agent_sessions', 'agents', ['by_agent', 'pause', 'pause_by_agent']),
                    self::report('pause_analysis', 'agents', ['agent_kpis', 'pause', 'pause_by_agent', 'by_agent']),
                    self::report('missed_rings', 'agents', ['missed_rings', 'agent_kpis', 'by_agent']),
                    self::report('agent_multi_queue', 'agents', ['agent_by_queue', 'by_agent']),
                ],
            ],
            [
                'id' => 'management',
                'label_key' => 'cat.management',
                'lede_key' => 'cat.management.lede',
                'reports' => [
                    self::report('executive', 'management', ['kpis', 'period_delta', 'by_queue', 'volume']),
                    self::report('queue_compare', 'management', ['by_queue', 'kpis']),
                    self::report('period_compare', 'management', ['kpis', 'period_delta']),
                    self::report('productivity', 'management', ['productivity', 'by_agent', 'kpis']),
                ],
            ],
            [
                'id' => 'quality',
                'label_key' => 'cat.quality',
                'lede_key' => 'cat.quality.lede',
                'reports' => [
                    self::report('aht_outliers', 'quality', ['outliers', 'by_agent', 'kpis']),
                ],
            ],
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function reportIndex(): array
    {
        $out = [];
        foreach (self::categories() as $cat) {
            foreach ($cat['reports'] as $report) {
                $out[(string) $report['id']] = $report;
            }
        }

        return $out;
    }

    public static function has(string $id): bool
    {
        return isset(self::reportIndex()[$id]);
    }

    /**
     * @param list<string> $sections
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private static function report(string $id, string $category, array $sections, array $extra = []): array
    {
        return array_merge([
            'id' => $id,
            'category' => $category,
            'label_key' => 'tpl.' . $id,
            'lede_key' => 'tpl.' . $id . '.lede',
            'sections' => $sections,
            'call_filter' => 'all',
            'needs_agent' => false,
        ], $extra);
    }
}
