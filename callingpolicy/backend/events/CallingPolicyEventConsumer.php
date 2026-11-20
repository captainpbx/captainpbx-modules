<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CallingPolicy\Events;

use CaptainPbx\CaptainCore\Events\DomainEvent;
use CaptainPbx\CaptainCore\Events\DomainEventConsumer;
use CaptainPbx\Modules\CallingPolicy\Service\CallingPolicyService;

final class CallingPolicyEventConsumer implements DomainEventConsumer
{
    public function __construct(private readonly CallingPolicyService $service)
    {
    }

    public function consume(DomainEvent $event): void
    {
        if ($event->type !== 'callingpolicy.event') {
            return;
        }
        $this->service->recordEvent([
            'tenant_id' => $event->tenantId,
            'event_type' => (string) ($event->payload['event_type'] ?? 'unknown'),
            'policy_id' => (string) ($event->payload['policy_id'] ?? '') ?: null,
            'caller_ext' => (string) ($event->payload['caller_ext'] ?? ''),
            'peer_or_dialed' => (string) ($event->payload['peer_or_dialed'] ?? ''),
            'detail' => '',
        ]);
    }
}
