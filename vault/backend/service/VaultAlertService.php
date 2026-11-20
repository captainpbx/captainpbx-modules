<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Vault\Service;

use CaptainPbx\CaptainCore\Notification\NotificationCenter;
use CaptainPbx\CaptainCore\Notification\NotificationSeverity;

final class VaultAlertService
{
    public function __construct(
        private readonly NotificationCenter $notifications,
    ) {
    }

    public function runFailed(string $kind, string $runId, string $message): void
    {
        $this->notifications->publish(
            title: 'Captain Vault ' . $kind . ' failed',
            body: $message,
            severity: NotificationSeverity::Critical,
            category: 'vault',
            recipientUserId: null,
            subjectTenantId: null,
            sourceModule: 'vault',
            dedupeKey: 'vault.run.' . $runId,
            meta: ['href' => '/captain-vault', 'action' => 'Open Captain Vault', 'run_id' => $runId],
        );
    }

    public function destinationTestFailed(string $destinationId, string $name, string $error): void
    {
        $this->notifications->publish(
            title: 'Vault destination test failed',
            body: $name . ': ' . $error,
            severity: NotificationSeverity::Warning,
            category: 'vault',
            recipientUserId: null,
            subjectTenantId: null,
            sourceModule: 'vault',
            dedupeKey: 'vault.destination.' . $destinationId,
            meta: ['href' => '/captain-vault', 'action' => 'Open Captain Vault', 'destination_id' => $destinationId],
        );
    }

    public function clearRun(string $runId): void
    {
        $this->notifications->dismissByDedupeKey('vault.run.' . $runId);
    }
}
