<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainForge\Service;

use CaptainPbx\CaptainCore\Notification\NotificationCenter;
use CaptainPbx\CaptainCore\Notification\NotificationSeverity;
use CaptainPbx\CaptainCore\Notification\PlatformHealthAlert;
use CaptainPbx\Modules\CaptainForge\Config\ForgeItems;

/** Tells platform admins when scripts cannot run, or when one fails call after call. */
final class FailingScriptsAlert implements PlatformHealthAlert
{
    public const DOWN = 'captainforge.scripts_down';
    public const FAILING = 'captainforge.scripts_failing';
    private const IN_A_ROW = 5;

    public function __construct(
        private readonly ForgeItems $items,
        private readonly ScriptRunner $runner,
        private readonly NotificationCenter $notifications,
    ) {
    }

    public function sync(): void
    {
        $scripts = $this->items->all('agi');
        $health = $scripts === [] ? ['failing' => []] : $this->runner->ask(['op' => 'health']);
        $this->say(self::DOWN, $health === null, NotificationSeverity::Critical, 'AGI scripts cannot run', 'The script service does not answer, so IVR steps with a script take the way for failed. Open Services and start AGI scripts.');
        $failing = [];
        foreach ($scripts as $script) {
            if ((int) ($health['failing'][strtolower($script['id'])] ?? 0) >= self::IN_A_ROW) {
                $failing[] = $script['name'];
            }
        }
        $this->say(self::FAILING, $failing !== [], NotificationSeverity::Warning, 'A script fails on every call', 'The last ' . self::IN_A_ROW . ' calls or more failed. Open AGI Scripts and look at the last calls of: ' . implode(', ', $failing) . '.');
    }

    private function say(string $key, bool $on, NotificationSeverity $severity, string $title, string $body): void
    {
        if (!$on) {
            $this->notifications->dismissByDedupeKey($key);

            return;
        }
        $this->notifications->publish(
            title: $title,
            body: $body,
            severity: $severity,
            category: 'captainforge',
            recipientUserId: null,
            subjectTenantId: null,
            sourceModule: 'captainforge',
            dedupeKey: $key,
            meta: ['href' => '/captain-forge/scripts'],
        );
    }
}
