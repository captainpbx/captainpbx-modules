<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainSystem\Http;

use CaptainPbx\Modules\CaptainSystem\Service\LocaleService;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * PHP-FPM pool pins date.timezone=UTC. Apply the appliance timezone in-process
 * so clocks match Captain Bridge without PHP running as root.
 */
final class ApplianceTimezoneSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly LocaleService $locale,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST => ['onRequest', 512],
            ConsoleEvents::COMMAND => ['onCommand', 512],
        ];
    }

    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $this->apply();
    }

    public function onCommand(ConsoleCommandEvent $event): void
    {
        $this->apply();
    }

    private function apply(): void
    {
        try {
            date_default_timezone_set($this->locale->timezone());
        } catch (\Throwable) {
            date_default_timezone_set('UTC');
        }
    }
}
