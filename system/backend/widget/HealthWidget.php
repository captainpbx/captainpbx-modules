<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\System\Widget;

use CaptainPbx\Modules\System\Service\HealthService;
use CaptainPbx\CaptainCore\SystemWatch\WidgetProvider;

final class HealthWidget implements WidgetProvider
{
    public function __construct(
        private readonly HealthService $health,
    ) {
    }

    public function id(): string
    {
        return 'system_health';
    }

    public function title(): string
    {
        return 'System health';
    }

    public function workspaces(): array
    {
        return ['system'];
    }

    public function defaultLayout(): array
    {
        return ['order' => 10, 'w' => 12, 'h' => 3];
    }

    public function data(): array
    {
        $snap = $this->health->collect();
        $res = is_array($snap['resources'] ?? null) ? $snap['resources'] : [];
        $history = $this->health->historyRanges();

        return [
            'scope' => 'system',
            'overall' => $snap['overall'] ?? 'unknown',
            'checked_at' => gmdate('c'),
            'uptime_sec' => $snap['uptime_sec'] ?? null,
            'mem_total_kb' => $snap['mem_total_kb'] ?? null,
            'mem_available_kb' => $snap['mem_available_kb'] ?? null,
            'range_default' => 'today',
            'history' => $history,
            'metrics' => [
                [
                    'id' => 'cpu',
                    'name' => 'CPU',
                    'value' => $res['cpu_used_pct'] ?? null,
                    'unit' => '%',
                    'status' => $res['cpu_status'] ?? 'unknown',
                ],
                [
                    'id' => 'memory',
                    'name' => 'Memory',
                    'value' => $res['mem_used_pct'] ?? null,
                    'unit' => '%',
                    'status' => $res['mem_status'] ?? 'unknown',
                ],
                [
                    'id' => 'load',
                    'name' => 'Load',
                    'value' => $res['load1'] ?? null,
                    'unit' => '',
                    'status' => $res['load_status'] ?? 'unknown',
                ],
                [
                    'id' => 'disk',
                    'name' => 'Disk',
                    'value' => $res['disk_used_pct'] ?? null,
                    'unit' => '%',
                ],
                [
                    'id' => 'network',
                    'name' => 'Network',
                    'value' => $res['net_used_pct'] ?? null,
                    'unit' => '%',
                    'detail' => isset($res['net_bps']) && is_numeric($res['net_bps']) ? (float) $res['net_bps'] : null,
                ],
                [
                    'id' => 'disk_io',
                    'name' => 'Disk I/O',
                    'value' => $res['disk_io_used_pct'] ?? null,
                    'unit' => '%',
                    'status' => $res['disk_io_status'] ?? 'unknown',
                ],
            ],
        ];
    }
}
