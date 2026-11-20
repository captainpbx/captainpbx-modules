<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\SystemWatch\Widget;

use CaptainPbx\CaptainCore\Notification\NotificationCenter;
use CaptainPbx\CaptainCore\SystemWatch\WidgetProvider;
use CaptainPbx\CaptainCore\Security\AuthSession;

final class AlertsWidget implements WidgetProvider
{
    public function __construct(
        private readonly NotificationCenter $notifications,
        private readonly AuthSession $session,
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
        return ['system'];
    }

    public function defaultLayout(): array
    {
        return ['order' => 20, 'w' => 6, 'h' => 5];
    }

    public function data(): array
    {
        $identity = $this->session->identity();
        $items = $this->notifications->recentAlertsForWorkspace($identity?->id, null, 12);
        $unread = $this->notifications->unreadCountForWorkspace($identity?->id, null);

        return [
            'unread' => $unread,
            'scope' => 'system',
            'includes_system' => true,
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
}
