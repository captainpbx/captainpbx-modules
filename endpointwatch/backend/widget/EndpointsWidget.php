<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\EndpointWatch\Widget;

use CaptainPbx\CaptainCore\Database\Exception\MissingTenantContextException;
use CaptainPbx\CaptainCore\Security\AccessDeniedException;
use CaptainPbx\CaptainCore\SystemWatch\WidgetProvider;
use CaptainPbx\Modules\EndpointWatch\Service\AlertService;
use CaptainPbx\Modules\EndpointWatch\Service\MonitorService;

/**
 * Tenant Watch tile: live endpoint counts (same KPIs as Endpoint Watch) plus alerts.
 */
final class EndpointsWidget implements WidgetProvider
{
    public function __construct(
        private readonly MonitorService $monitor,
        private readonly AlertService $alerts,
    ) {
    }

    public function id(): string
    {
        return 'endpoints';
    }

    public function title(): string
    {
        return 'Endpoints';
    }

    public function workspaces(): array
    {
        return ['tenant'];
    }

    public function defaultLayout(): array
    {
        return ['order' => 10, 'w' => 6, 'h' => 4];
    }

    public function data(): array
    {
        $counts = [
            'total' => 0,
            'online' => 0,
            'offline' => 0,
            'scoped' => false,
        ];
        try {
            $snap = $this->monitor->collect(null, authorize: false, persist: false);
            $counts = [
                'total' => (int) ($snap['total'] ?? 0),
                'online' => (int) ($snap['online'] ?? 0),
                'offline' => (int) ($snap['offline'] ?? 0),
                'scoped' => true,
            ];
        } catch (MissingTenantContextException | AccessDeniedException) {
            // Stay on zeros when Watch is open without a tenant.
        }

        $items = [];
        try {
            $items = $this->alerts->listActive();
            $counts['scoped'] = true;
        } catch (MissingTenantContextException | AccessDeniedException) {
            $items = [];
        }

        return $counts + [
            'count' => count($items),
            'items' => $items,
        ];
    }
}
