<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\SystemWatch\Jobs;

use CaptainPbx\CaptainCore\Jobs\JobType;
use CaptainPbx\CaptainCore\Jobs\JobTypeProvider;

final class SystemWatchJobTypeProvider implements JobTypeProvider
{
    public function jobTypes(): array
    {
        return [
            new JobType(
                id: 'systemwatch-collect',
                module: 'systemwatch',
                description: 'Pull SystemWatch host and telephony samples',
                defaultSchedule: 'every:1m',
                timeoutSeconds: 60,
                platformOnly: true,
            ),
        ];
    }
}
