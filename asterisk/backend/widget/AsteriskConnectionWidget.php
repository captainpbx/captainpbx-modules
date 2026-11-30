<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Asterisk\Widget;

use CaptainPbx\Modules\Asterisk\Service\AsteriskService;
use CaptainPbx\CaptainCore\SystemWatch\WidgetProvider;
use CaptainPbx\CaptainCore\Security\AccessDeniedException;

final class AsteriskConnectionWidget implements WidgetProvider
{
    public function __construct(
        private readonly AsteriskService $asterisk,
    ) {
    }

    public function id(): string
    {
        return 'asterisk_connection';
    }

    public function title(): string
    {
        return 'Asterisk connection';
    }

    public function workspaces(): array
    {
        return ['system'];
    }

    public function defaultLayout(): array
    {
        return ['order' => 50, 'w' => 6, 'h' => 3];
    }

    public function data(): array
    {
        try {
            $health = $this->asterisk->health();
        } catch (AccessDeniedException) {
            return ['error' => 'unavailable', 'scope' => 'system'];
        }

        return [
            'scope' => 'system',
            'ami' => (bool) ($health['ami'] ?? false),
            'ami_secret_set' => (bool) ($health['ami_secret_set'] ?? false),
            'ami_events_enabled' => (bool) ($health['ami_events_enabled'] ?? false),
            'ami_host' => (string) ($health['ami_host'] ?? '127.0.0.1'),
            'ami_port' => (int) ($health['ami_port'] ?? 5038),
            'ami_username' => (string) ($health['ami_username'] ?? 'captain'),
            'event_lag' => $health['event_lag'] ?? 0,
            'apply_state' => (string) ($health['apply_state'] ?? '—'),
            'needs_apply' => (bool) ($health['needs_apply'] ?? false),
            'configured' => (bool) ($health['configured'] ?? false),
        ];
    }
}
