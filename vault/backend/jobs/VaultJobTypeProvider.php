<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Vault\Jobs;

use CaptainPbx\CaptainCore\Jobs\JobType;
use CaptainPbx\CaptainCore\Jobs\JobTypeProvider;

final class VaultJobTypeProvider implements JobTypeProvider
{
    public function jobTypes(): array
    {
        return [
            new JobType(
                id: 'vault-pending-runs',
                module: 'vault',
                description: 'Execute queued Captain Vault backup and restore runs',
                defaultSchedule: 'every:1m',
                timeoutSeconds: 28800,
                platformOnly: true,
                skipIfRunning: true,
            ),
            new JobType(
                id: 'vault-scheduled-backup',
                module: 'vault',
                description: 'Enqueue enabled Captain Vault backup schedules',
                defaultSchedule: 'every:1h',
                timeoutSeconds: 600,
                platformOnly: true,
            ),
        ];
    }
}
