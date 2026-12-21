<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainForge\Service;

use CaptainPbx\CaptainCore\Config\ConfigurationManager;
use CaptainPbx\CaptainCore\Notification\NotificationCenter;
use CaptainPbx\CaptainCore\Notification\NotificationSeverity;
use CaptainPbx\CaptainCore\Notification\PlatformHealthAlert;
use CaptainPbx\Modules\CaptainForge\Config\CustomFileRenderer;
use CaptainPbx\Modules\CaptainForge\Config\CustomFiles;

/** Tells platform admins when Sync & Apply had to leave out some of their own settings. */
final class LeftOutAlert implements PlatformHealthAlert
{
    public const DEDUPE = 'captainforge.left_out';

    public function __construct(
        private readonly ConfigurationManager $config,
        private readonly NotificationCenter $notifications,
    ) {
    }

    public function sync(): void
    {
        $dir = rtrim($this->config->outputDirectory(), '/');
        $files = [];
        foreach (array_keys(CustomFiles::ALL) as $file) {
            $path = $dir . '/' . $file . '_custom.conf';
            if (is_readable($path) && str_contains((string) file_get_contents($path), "\n" . CustomFileRenderer::LEFT_OUT)) {
                $files[] = $file . '_custom.conf';
            }
        }
        if ($files === []) {
            $this->notifications->dismissByDedupeKey(self::DEDUPE);

            return;
        }
        $this->notifications->publish(
            title: 'Some of your own Asterisk settings are not in use',
            body: 'They are for a phone, trunk or section that no longer exists. Open Asterisk Config and check: ' . implode(', ', $files) . '.',
            severity: NotificationSeverity::Warning,
            category: 'captainforge',
            recipientUserId: null,
            subjectTenantId: null,
            sourceModule: 'captainforge',
            dedupeKey: self::DEDUPE,
            meta: ['href' => '/captain-forge/config'],
        );
    }
}
