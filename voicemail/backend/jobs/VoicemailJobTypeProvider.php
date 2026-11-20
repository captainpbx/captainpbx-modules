<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Voicemail\Jobs;

use CaptainPbx\CaptainCore\Jobs\JobType;
use CaptainPbx\CaptainCore\Jobs\JobTypeProvider;

final class VoicemailJobTypeProvider implements JobTypeProvider
{
    public function jobTypes(): array
    {
        return [
            new JobType(
                id: 'voicemail-email-send',
                module: 'voicemail',
                description: 'Retry pending/failed voicemail-to-email deliveries',
                defaultSchedule: 'every:1m',
                timeoutSeconds: 120,
                platformOnly: true,
            ),
            new JobType(
                id: 'voicemail-ingest-scan',
                module: 'voicemail',
                description: 'Reconcile Asterisk spool ↔ CaptainPBX store (catch-up; live path is AMI MessageWaiting)',
                defaultSchedule: 'every:15m',
                timeoutSeconds: 300,
                platformOnly: true,
            ),
            new JobType(
                id: 'voicemail-purge',
                module: 'voicemail',
                description: 'Hard-delete soft-deleted voicemail audio and rows',
                defaultSchedule: 'every:1h',
                timeoutSeconds: 300,
                platformOnly: true,
            ),
        ];
    }
}
