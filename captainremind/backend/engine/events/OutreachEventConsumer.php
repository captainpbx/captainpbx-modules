<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainRemind\Engine\Events;

use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Events\DomainEvent;
use CaptainPbx\CaptainCore\Events\DomainEventConsumer;
use CaptainPbx\Modules\CaptainRemind\Engine\OutreachEngine;

final class OutreachEventConsumer implements DomainEventConsumer
{
    public function __construct(
        private readonly OutreachEngine $engine,
    ) {
    }

    public function consume(DomainEvent $event): void
    {
        if (!str_starts_with($event->type, 'outreach.')) {
            return;
        }
        try {
            $this->engine->onEvent(TenantContext::forTenant($event->tenantId), substr($event->type, 9), $event->payload);
        } catch (\Throwable) {
            // Never stop event ingest because one attempt could not be updated; the reaper closes it later.
        }
    }
}
