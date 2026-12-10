<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CallingPolicy\Tests;

use CaptainPbx\CaptainCore\Importing\ImportTarget;
use CaptainPbx\Modules\CallingPolicy\Importing\CallingPolicyImportTarget;
use CaptainPbx\Tests\Importing\ImportTargetHttpContractTestCase;

final class CallingPolicyImportTargetTest extends ImportTargetHttpContractTestCase
{
    protected function target(): ImportTarget
    {
        return static::getContainer()->get(CallingPolicyImportTarget::class);
    }

    protected function sampleRecord(): array
    {
        return ['name' => 'Route PIN A', 'pin' => '1234', 'pin_scope' => 'all_non_emergency'];
    }

    protected function otherTenantRecord(): array
    {
        return ['name' => 'Route PIN B', 'pin' => '2345', 'pin_scope' => 'all_non_emergency'];
    }
}
