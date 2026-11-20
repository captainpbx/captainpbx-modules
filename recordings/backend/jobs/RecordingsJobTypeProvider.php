<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Recordings\Jobs;

use CaptainPbx\CaptainCore\Jobs\JobType;
use CaptainPbx\CaptainCore\Jobs\JobTypeProvider;

final class RecordingsJobTypeProvider implements JobTypeProvider
{
    public function jobTypes(): array
    {
        return [
            new JobType(
                id: 'recordings-reconcile',
                module: 'recordings',
                description: 'Find new call recordings, discard empty files, sync cloud',
                defaultSchedule: 'every:15m',
                timeoutSeconds: 300,
                platformOnly: true,
            ),
            new JobType(
                id: 'recordings-purge',
                module: 'recordings',
                description: 'Pack recordings older than the keep window into tar balls',
                defaultSchedule: 'every:1h',
                timeoutSeconds: 600,
                platformOnly: true,
            ),
            new JobType(
                id: 'recordings-cloud-sync',
                module: 'recordings',
                description: 'Upload ready recordings to the S3-compatible archive',
                defaultSchedule: 'every:15m',
                timeoutSeconds: 300,
                platformOnly: true,
            ),
        ];
    }
}
