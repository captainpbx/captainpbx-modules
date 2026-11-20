<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainConnect\Events;

use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Events\DomainEvent;
use CaptainPbx\CaptainCore\Events\DomainEventConsumer;
use CaptainPbx\CaptainCore\Logging\AppLogger;
use CaptainPbx\CaptainCore\Module\ModuleManager;
use CaptainPbx\Modules\CaptainConnect\Service\EventCatalog;
use CaptainPbx\Modules\CaptainConnect\Service\EventStore;
use CaptainPbx\Modules\CaptainConnect\Service\ScreenPop;

/**
 * Phone system events → public Captain Connect events (stored, queued for webhooks, pushed live).
 * Never slows down or stops the event service: errors are logged and the event is skipped.
 */
final class ConnectEventConsumer implements DomainEventConsumer
{
    private ?bool $on = null;

    private int $checkedAt = 0;

    public function __construct(
        private readonly EventCatalog $catalog,
        private readonly EventStore $store,
        private readonly ScreenPop $pop,
        private readonly ModuleManager $modules,
        private readonly AppLogger $log,
    ) {
    }

    public function consume(DomainEvent $event): void
    {
        if (!$this->enabled() || $event->tenantId === null || $event->tenantId === '') {
            return;
        }
        $public = $this->catalog->fromDomain($event);
        if ($public === null) {
            return;
        }
        $ctx = TenantContext::forTenant((string) $event->tenantId);
        try {
            $this->store->record($ctx, $public, gmdate('Y-m-d H:i:s', (int) strtotime((string) $event->ts) ?: time()));
            if ($public['type'] === 'call.ringing') {
                $d = $public['data'];
                $this->pop->ringing($ctx, (string) ($d['extension'] ?? ''), (string) ($d['from'] ?? ''), (string) ($d['call_id'] ?? ''));
            }
        } catch (\Throwable $e) {
            $this->log->error('captainconnect', 'event', $public['type'] . ': ' . $e->getMessage());
        }
    }

    private function enabled(): bool
    {
        if ($this->on === null || time() - $this->checkedAt > 30) {
            try {
                $this->on = $this->modules->isEnabled('captainconnect');
            } catch (\Throwable) {
                $this->on = false;
            }
            $this->checkedAt = time();
        }

        return $this->on;
    }
}
