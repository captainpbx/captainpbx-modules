<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainRemind\Jobs;

use CaptainPbx\CaptainCore\Jobs\JobType;
use CaptainPbx\CaptainCore\Jobs\JobTypeProvider;

final class CaptainRemindJobTypeProvider implements JobTypeProvider
{
    public function jobTypes(): array
    {
        return [
            new JobType(
                id: 'captainremind-tick',
                module: 'captainremind',
                description: 'Captain Remind: queue due reminder calls, dial within pacing limits, close lost calls',
                defaultSchedule: 'every:1m',
                timeoutSeconds: 90,
                platformOnly: true,
            ),
            new JobType(
                id: 'captainremind-purge',
                module: 'captainremind',
                description: 'Captain Remind: delete reminders and call logs past the retention period',
                defaultSchedule: '40 3 * * *',
                timeoutSeconds: 600,
                platformOnly: true,
            ),
        ];
    }
}
