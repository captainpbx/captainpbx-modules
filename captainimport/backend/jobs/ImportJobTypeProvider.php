<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Jobs;

use CaptainPbx\CaptainCore\Jobs\JobType;
use CaptainPbx\CaptainCore\Jobs\JobTypeProvider;

final class ImportJobTypeProvider implements JobTypeProvider
{
    public function jobTypes(): array
    {
        $manual = [
            'captainimport.scan' => 'Classify a legacy PBX backup archive',
            'captainimport.stage' => 'Stage backup tables into SQLite',
            'captainimport.map' => 'Map a wizard step into import items',
            'captainimport.validate' => 'Dry-run validate a wizard step',
            'captainimport.apply_step' => 'Apply an approved import step',
            'captainimport.media' => 'Import voicemail, recordings, or sounds',
            'captainimport.ssh_pull' => 'Pull files from the old server',
            'captainimport.undo' => 'Undo an import step from the ledger',
        ];
        $out = [];
        foreach ($manual as $id => $description) {
            $out[] = new JobType(
                id: $id,
                module: 'captainimport',
                description: $description,
                defaultSchedule: 'every:1h',
                timeoutSeconds: 14400,
                platformOnly: true,
                skipIfRunning: true,
                autoSchedule: false,
                manualOnly: true,
            );
        }
        $out[] = new JobType(
            id: 'captainimport.cleanup',
            module: 'captainimport',
            description: 'Delete finished import working files after retention',
            defaultSchedule: '15 4 * * *',
            timeoutSeconds: 1800,
            platformOnly: true,
            autoSchedule: true,
        );

        return $out;
    }
}
