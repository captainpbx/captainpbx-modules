<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainAi\Jobs;

use CaptainPbx\CaptainCore\Jobs\JobType;
use CaptainPbx\CaptainCore\Jobs\JobTypeProvider;

final class CaptainAiJobTypeProvider implements JobTypeProvider
{
    public function jobTypes(): array
    {
        return [
            new JobType(
                id: 'captainai-process',
                module: 'captainai',
                description: 'Drain Captain AI transcription queue',
                defaultSchedule: 'every:1m',
                timeoutSeconds: 300,
                platformOnly: true,
            ),
        ];
    }
}
