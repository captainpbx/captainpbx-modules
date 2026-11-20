<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Certs\Jobs;

use CaptainPbx\CaptainCore\Jobs\JobType;
use CaptainPbx\CaptainCore\Jobs\JobTypeProvider;

final class CertsJobTypeProvider implements JobTypeProvider
{
    public function jobTypes(): array
    {
        return [
            new JobType(
                id: 'certs-acme-renew',
                module: 'certs',
                description: 'Renew ACME certificates with auto-renew enabled (≤30 days left)',
                defaultSchedule: 'every:1d',
                timeoutSeconds: 600,
                platformOnly: true,
            ),
        ];
    }
}
