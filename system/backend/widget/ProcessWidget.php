<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\System\Widget;

use CaptainPbx\Modules\System\Service\HealthService;
use CaptainPbx\CaptainCore\SystemWatch\WidgetProvider;

final class ProcessWidget implements WidgetProvider
{
    public function __construct(
        private readonly HealthService $health,
    ) {
    }

    public function id(): string
    {
        return 'process_status';
    }

    public function title(): string
    {
        return 'Process health';
    }

    public function workspaces(): array
    {
        return ['system'];
    }

    public function defaultLayout(): array
    {
        return ['order' => 30, 'w' => 6, 'h' => 4];
    }

    public function data(): array
    {
        $snap = $this->health->collect();

        return [
            'scope' => 'system',
            'processes' => $snap['processes'] ?? [],
        ];
    }
}
