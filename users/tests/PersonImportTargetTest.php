<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Users\Tests;

use CaptainPbx\CaptainCore\Importing\ImportTarget;
use CaptainPbx\Modules\Users\Importing\PersonImportTarget;
use CaptainPbx\Tests\Importing\ImportTargetHttpContractTestCase;

final class PersonImportTargetTest extends ImportTargetHttpContractTestCase
{
    protected function target(): ImportTarget
    {
        return static::getContainer()->get(PersonImportTarget::class);
    }

    protected function sampleRecord(): array
    {
        return [
            'username' => 'imp.jane',
            'display_name' => 'Jane Import',
            'password' => 'jane-password',
            'role' => 'tenant_user',
        ];
    }

    protected function otherTenantRecord(): array
    {
        return [
            'username' => 'imp.jon',
            'display_name' => 'Jon Import',
            'password' => 'jon-password',
            'role' => 'tenant_user',
        ];
    }
}
