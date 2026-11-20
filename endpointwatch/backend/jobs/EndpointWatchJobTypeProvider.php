<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\EndpointWatch\Jobs;

use CaptainPbx\CaptainCore\Jobs\JobType;
use CaptainPbx\CaptainCore\Jobs\JobTypeProvider;

final class EndpointWatchJobTypeProvider implements JobTypeProvider
{
    public function jobTypes(): array
    {
        return [
            new JobType(
                id: 'endpointwatch-collect',
                module: 'endpointwatch',
                description: 'Collect EndpointWatch snapshots and evaluate alerts per tenant',
                defaultSchedule: 'every:1m',
                timeoutSeconds: 120,
                platformOnly: true,
            ),
            new JobType(
                id: 'endpointwatch-trunk-rollup',
                module: 'endpointwatch',
                description: 'Hourly per-tenant trunk peak and traffic pattern from answered calls',
                defaultSchedule: '0 * * * *',
                timeoutSeconds: 300,
                platformOnly: true,
            ),
        ];
    }
}
