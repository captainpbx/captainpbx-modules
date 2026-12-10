<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Parking\Tests;

use CaptainPbx\CaptainCore\Importing\ImportTarget;
use CaptainPbx\Modules\Parking\Importing\ParkingLotImportTarget;
use CaptainPbx\Tests\Importing\ImportTargetHttpContractTestCase;

final class ParkingLotImportTargetTest extends ImportTargetHttpContractTestCase
{
    protected function target(): ImportTarget
    {
        return static::getContainer()->get(ParkingLotImportTarget::class);
    }

    protected function sampleRecord(): array
    {
        return [
            'name' => 'Default',
            'merge_default' => true,
            'lot_extension' => '70',
            'slot_start' => 71,
            'slot_count' => 8,
            'parking_time' => 45,
            'destination_type' => 'hangup',
        ];
    }

    protected function otherTenantRecord(): array
    {
        return [
            'name' => 'Default',
            'merge_default' => true,
            'lot_extension' => '70',
            'slot_start' => 71,
            'slot_count' => 8,
            'parking_time' => 50,
            'destination_type' => 'hangup',
        ];
    }
}
