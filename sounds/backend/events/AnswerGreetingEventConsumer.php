<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Sounds\Events;

use CaptainPbx\CaptainCore\Events\DomainEvent;
use CaptainPbx\CaptainCore\Events\DomainEventConsumer;
use CaptainPbx\CaptainCore\Notification\NotificationCenter;
use CaptainPbx\CaptainCore\Notification\NotificationSeverity;

final class AnswerGreetingEventConsumer implements DomainEventConsumer
{
    public static function failDedupeKey(string $tenantId): string
    {
        return 'greeting-failed:' . $tenantId;
    }

    public function __construct(
        private readonly NotificationCenter $notifications,
    ) {
    }

    public function consume(DomainEvent $event): void
    {
        if ($event->type !== 'sounds.greeting') {
            return;
        }
        $state = strtolower((string) ($event->payload['state'] ?? ''));
        if ($state !== 'failed') {
            return;
        }
        $key = self::failDedupeKey($event->tenantId);
        $kind = (string) ($event->payload['kind'] ?? '');
        $where = $kind === 'in' ? 'a call to another desk' : 'an outside call';
        $this->notifications->publish(
            title: 'An answer greeting could not play',
            body: 'The message for ' . $where . ' did not play. The call still connected.',
            severity: NotificationSeverity::Warning,
            category: 'sounds',
            subjectTenantId: $event->tenantId,
            sourceModule: 'sounds',
            dedupeKey: $key,
            meta: ['href' => '/sounds?tab=greetings'],
        );
    }
}
