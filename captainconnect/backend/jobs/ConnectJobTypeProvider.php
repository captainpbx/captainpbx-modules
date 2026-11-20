<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainConnect\Jobs;

use CaptainPbx\CaptainCore\Jobs\JobType;
use CaptainPbx\CaptainCore\Jobs\JobTypeProvider;

final class ConnectJobTypeProvider implements JobTypeProvider
{
    public function jobTypes(): array
    {
        return [
            new JobType(
                id: 'captainconnect-deliver',
                module: 'captainconnect',
                description: 'Captain Connect: send webhook events to apps, retry failures, add call records, remove history older than 7 days',
                defaultSchedule: 'every:1m',
                timeoutSeconds: 90,
                platformOnly: true,
            ),
        ];
    }
}
