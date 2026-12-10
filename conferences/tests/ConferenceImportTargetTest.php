<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Conferences\Tests;

use CaptainPbx\CaptainCore\Importing\ImportTarget;
use CaptainPbx\Modules\Conferences\Importing\ConferenceImportTarget;
use CaptainPbx\Tests\Importing\ImportTargetHttpContractTestCase;

final class ConferenceImportTargetTest extends ImportTargetHttpContractTestCase
{
    protected function target(): ImportTarget
    {
        return static::getContainer()->get(ConferenceImportTarget::class);
    }

    protected function sampleRecord(): array
    {
        return [
            'name' => 'Room A',
            'number' => '8801',
            'user_pin' => '1111',
            'admin_pin' => '2222',
            'leader_wait' => true,
            'enabled' => true,
        ];
    }

    protected function otherTenantRecord(): array
    {
        return [
            'name' => 'Room B',
            'number' => '8802',
            'user_pin' => '3333',
            'admin_pin' => '4444',
            'enabled' => true,
        ];
    }
}
