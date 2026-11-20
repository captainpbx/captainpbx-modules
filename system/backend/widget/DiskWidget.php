<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\System\Widget;

use CaptainPbx\Modules\System\Service\HealthService;
use CaptainPbx\CaptainCore\SystemWatch\WidgetProvider;

final class DiskWidget implements WidgetProvider
{
    public function __construct(
        private readonly HealthService $health,
    ) {
    }

    public function id(): string
    {
        return 'disk_usage';
    }

    public function title(): string
    {
        return 'Filesystem usage';
    }

    public function workspaces(): array
    {
        return ['system'];
    }

    public function defaultLayout(): array
    {
        return ['order' => 40, 'w' => 6, 'h' => 5];
    }

    public function data(): array
    {
        $snap = $this->health->collect();
        $res = is_array($snap['resources'] ?? null) ? $snap['resources'] : [];

        return [
            'scope' => 'system',
            'mount' => is_string($snap['disk_mount'] ?? null) ? $snap['disk_mount'] : '/',
            'used_pct' => $res['disk_used_pct'] ?? null,
            'used_bytes' => (is_numeric($snap['disk_total_bytes'] ?? null) && is_numeric($snap['disk_free_bytes'] ?? null))
                ? ((float) $snap['disk_total_bytes'] - (float) $snap['disk_free_bytes'])
                : null,
            'free_bytes' => $snap['disk_free_bytes'] ?? $res['disk_free_bytes'] ?? null,
            'total_bytes' => $snap['disk_total_bytes'] ?? null,
            'io_used_pct' => $res['disk_io_used_pct'] ?? null,
            'io_bps' => $res['disk_io_bps'] ?? null,
            'filesystems' => is_array($snap['filesystems'] ?? null) ? $snap['filesystems'] : [],
        ];
    }
}
