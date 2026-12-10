<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\BusinessHours\Tests;

use CaptainPbx\CaptainCore\Importing\ImportTarget;
use CaptainPbx\Modules\BusinessHours\Importing\ScheduleImportTarget;
use CaptainPbx\Tests\Importing\ImportTargetHttpContractTestCase;

final class ScheduleImportTargetTest extends ImportTargetHttpContractTestCase
{
    protected function target(): ImportTarget
    {
        return static::getContainer()->get(ScheduleImportTarget::class);
    }

    protected function sampleRecord(): array
    {
        return [
            'name' => 'Hours A',
            'intervals' => [[
                'time_start' => '09:00',
                'time_finish' => '17:00',
                'weekday_start' => 'mon',
                'weekday_finish' => 'fri',
            ]],
        ];
    }

    protected function otherTenantRecord(): array
    {
        return [
            'name' => 'Hours B',
            'intervals' => [[
                'time_start' => '09:00',
                'time_finish' => '17:00',
                'weekday_start' => 'mon',
                'weekday_finish' => 'fri',
            ]],
        ];
    }
}
