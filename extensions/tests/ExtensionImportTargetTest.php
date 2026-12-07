<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Extensions\Tests;

use CaptainPbx\CaptainCore\Importing\ImportTarget;
use CaptainPbx\Modules\Extensions\Importing\ExtensionImportTarget;
use CaptainPbx\Tests\Importing\ImportTargetHttpContractTestCase;

final class ExtensionImportTargetTest extends ImportTargetHttpContractTestCase
{
    protected function target(): ImportTarget
    {
        return static::getContainer()->get(ExtensionImportTarget::class);
    }

    protected function sampleRecord(): array
    {
        return [
            'number' => '3901',
            'display_name' => 'Import Desk A',
            'create_device' => false,
            'create_user' => false,
        ];
    }

    protected function otherTenantRecord(): array
    {
        return [
            'number' => '3902',
            'display_name' => 'Import Desk B',
            'create_device' => false,
            'create_user' => false,
        ];
    }
}
