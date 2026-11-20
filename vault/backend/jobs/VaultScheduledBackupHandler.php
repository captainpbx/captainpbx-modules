<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Vault\Jobs;

use CaptainPbx\CaptainCore\Jobs\JobHandler;
use CaptainPbx\Modules\Vault\Service\VaultRunService;
use CaptainPbx\Modules\Vault\Service\VaultScheduleService;

final class VaultScheduledBackupHandler implements JobHandler
{
    public function __construct(
        private readonly VaultScheduleService $schedules,
        private readonly VaultRunService $runs,
    ) {
    }

    public function jobTypeId(): string
    {
        return 'vault-scheduled-backup';
    }

    public function handle(string $runId, string $scopeKey): string
    {
        $n = 0;
        foreach ($this->schedules->dueEnabled() as $schedule) {
            $packs = is_array($schedule['packs'] ?? null) ? $schedule['packs'] : null;
            $historyDays = isset($schedule['history_days']) ? (int) $schedule['history_days'] : 30;
            $this->runs->queueBackup((string) $schedule['destination_id'], $packs, 'schedule', $historyDays);
            if (!empty($schedule['id'])) {
                $this->schedules->touchLastRun((string) $schedule['id']);
            }
            $n++;
        }

        return 'vault schedules enqueued=' . $n;
    }
}
