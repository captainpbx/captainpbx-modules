<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainCode\Events;

use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Events\DomainEvent;
use CaptainPbx\CaptainCore\Events\DomainEventConsumer;
use CaptainPbx\CaptainCore\Logging\AppLogger;
use CaptainPbx\Modules\CaptainCode\Service\IncidentService;

/**
 * Turns the phone system's Captain Code events (app.captaincode.*) into incident records. Anything
 * this misses is replayed from the phone system's journal by the captaincode-watch job.
 */
final class CaptainCodeEventConsumer implements DomainEventConsumer
{
    public function __construct(
        private readonly IncidentService $incidents,
        private readonly AppLogger $log,
    ) {
    }

    public function consume(DomainEvent $event): void
    {
        if (!str_starts_with($event->type, 'app.captaincode.')) {
            return;
        }
        try {
            $this->incidents->onEvent(
                TenantContext::forTenant($event->tenantId),
                substr($event->type, strlen('app.captaincode.')),
                array_map('strval', $event->payload),
                $event->ts,
            );
        } catch (\Throwable $e) {
            // Never stop event ingest; the journal replay picks up activations and key presses.
            $this->log->error('captaincode', 'event', $event->type . ': ' . $e->getMessage());
        }
    }
}
