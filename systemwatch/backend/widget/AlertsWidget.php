<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\SystemWatch\Widget;

use CaptainPbx\CaptainCore\Notification\NotificationCenter;
use CaptainPbx\CaptainCore\SystemWatch\WidgetProvider;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;

final class AlertsWidget implements WidgetProvider
{
    public function __construct(
        private readonly NotificationCenter $notifications,
        private readonly AuthSession $session,
        private readonly CurrentTenant $current,
    ) {
    }

    public function id(): string
    {
        return 'alerts';
    }

    public function title(): string
    {
        return 'Alerts';
    }

    public function workspaces(): array
    {
        return ['system', 'tenant'];
    }

    public function defaultLayout(): array
    {
        return ['order' => 20, 'w' => 6, 'h' => 4];
    }

    public function data(): array
    {
        $identity = $this->session->identity();
        $tenantId = $this->tenantId();
        if ($tenantId === null) {
            $items = $this->notifications->recentAlertsForWorkspace($identity?->id, null, 12);
            $unread = $this->notifications->unreadCountForWorkspace($identity?->id, null);
        } else {
            // Organization staff only see their own organization's alerts here, not platform ones.
            $own = static fn (array $row): bool => ($row['subject_tenant_id'] ?? null) === $tenantId;
            $items = array_slice(array_values(array_filter(
                $this->notifications->recentAlertsForWorkspace($identity?->id, $tenantId, 40),
                $own,
            )), 0, 12);
            $unread = count(array_filter(
                $this->notifications->listForWorkspace($identity?->id, $tenantId, 200, true),
                $own,
            ));
        }

        return [
            'unread' => $unread,
            'scope' => $tenantId === null ? 'system' : 'tenant',
            'items' => array_map(static fn (array $row): array => [
                'id' => $row['id'] ?? null,
                'severity' => $row['severity'] ?? 'info',
                'title' => $row['title'] ?? 'Alert',
                'body' => $row['body'] ?? '',
                'read_at' => $row['read_at'] ?? null,
                'tenant' => !empty($row['subject_tenant_id']),
                'href' => $row['href'] ?? null,
                'action' => $row['action'] ?? null,
            ], $items),
        ];
    }

    private function tenantId(): ?string
    {
        return $this->current->context()->tenantIdOrNull();
    }
}
