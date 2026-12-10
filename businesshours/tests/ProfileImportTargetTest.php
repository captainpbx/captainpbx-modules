<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\BusinessHours\Tests;

use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Importing\ImportMode;
use CaptainPbx\CaptainCore\Importing\ImportRefs;
use CaptainPbx\CaptainCore\Importing\ImportTarget;
use CaptainPbx\Modules\BusinessHours\Importing\ProfileImportTarget;
use CaptainPbx\Modules\BusinessHours\Importing\ScheduleImportTarget;
use CaptainPbx\Tests\Importing\ImportTargetHttpContractTestCase;

final class ProfileImportTargetTest extends ImportTargetHttpContractTestCase
{
    private string $scheduleA = '';

    private string $scheduleB = '';

    protected function prepare(TenantContext $a, TenantContext $b): void
    {
        $schedules = static::getContainer()->get(ScheduleImportTarget::class);
        $this->scheduleA = $schedules->upsert($a, [
            'name' => 'Week A',
            'intervals' => [['time_start' => '09:00', 'time_finish' => '17:00', 'weekday_start' => 'mon', 'weekday_finish' => 'fri']],
        ], ImportMode::CreateOnly, new ImportRefs())->id;
        $this->scheduleB = $schedules->upsert($b, [
            'name' => 'Week B',
            'intervals' => [['time_start' => '09:00', 'time_finish' => '17:00', 'weekday_start' => 'mon', 'weekday_finish' => 'fri']],
        ], ImportMode::CreateOnly, new ImportRefs())->id;
    }

    protected function target(): ImportTarget
    {
        return static::getContainer()->get(ProfileImportTarget::class);
    }

    protected function sampleRecord(): array
    {
        return [
            'name' => 'Open A',
            'schedule_id' => $this->scheduleA,
            'open_destination_type' => 'hangup',
            'closed_destination_type' => 'hangup',
            'enabled' => true,
        ];
    }

    protected function otherTenantRecord(): array
    {
        return [
            'name' => 'Open B',
            'schedule_id' => $this->scheduleB,
            'open_destination_type' => 'hangup',
            'closed_destination_type' => 'hangup',
            'enabled' => true,
        ];
    }
}
