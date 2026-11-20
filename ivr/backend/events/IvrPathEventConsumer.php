<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Ivr\Events;

use CaptainPbx\Modules\Ivr\Service\IvrPathEventService;
use CaptainPbx\CaptainCore\Events\DomainEvent;
use CaptainPbx\CaptainCore\Events\DomainEventConsumer;

final class IvrPathEventConsumer implements DomainEventConsumer
{
    public function __construct(private readonly IvrPathEventService $paths)
    {
    }

    public function consume(DomainEvent $event): void
    {
        if ($event->type !== 'ivr.path_step') {
            return;
        }
        $p = $event->payload;
        $this->paths->recordFromAmi([
            'tenant_id' => $event->tenantId,
            'tenant_slug' => (string) ($p['tenant_slug'] ?? ''),
            'flow_id' => (string) ($p['flow_id'] ?? ''),
            'flow_version' => (string) ($p['flow_version'] ?? ''),
            'session_id' => (string) ($p['session_id'] ?? ''),
            'seq' => (int) ($p['seq'] ?? 0),
            'node_id' => (string) ($p['node_id'] ?? ''),
            'node_kind' => (string) ($p['node_kind'] ?? ''),
            'node_label' => (string) ($p['node_label'] ?? ''),
            'outcome' => (string) ($p['outcome'] ?? ''),
            'input' => (string) ($p['input'] ?? ''),
            'uniqueid' => (string) ($p['uniqueid'] ?? ''),
            'linkedid' => (string) ($p['linkedid'] ?? ''),
            'entered_at' => $event->ts,
        ]);
    }
}
