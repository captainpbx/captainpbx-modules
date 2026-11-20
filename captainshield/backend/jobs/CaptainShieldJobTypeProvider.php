<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainShield\Jobs;

use CaptainPbx\CaptainCore\Jobs\JobType;
use CaptainPbx\CaptainCore\Jobs\JobTypeProvider;

final class CaptainShieldJobTypeProvider implements JobTypeProvider
{
    public function jobTypes(): array
    {
        return [
            new JobType(
                id: 'captainshield-ids-poll',
                module: 'captainshield',
                description: 'Poll SSH and Asterisk auth failures into Captain Shield IDS bans',
                defaultSchedule: 'every:1m',
                timeoutSeconds: 60,
                platformOnly: true,
            ),
        ];
    }
}
