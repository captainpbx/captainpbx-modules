<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainCode\Jobs;

use CaptainPbx\CaptainCore\Jobs\JobType;
use CaptainPbx\CaptainCore\Jobs\JobTypeProvider;

final class CaptainCodeJobTypeProvider implements JobTypeProvider
{
    public function jobTypes(): array
    {
        return [
            new JobType(
                id: 'captaincode-watch',
                module: 'captaincode',
                description: 'Captain Code: record activations and key presses the event service missed; warn about incidents left open',
                defaultSchedule: 'every:1m',
                timeoutSeconds: 90,
                platformOnly: true,
            ),
        ];
    }
}
