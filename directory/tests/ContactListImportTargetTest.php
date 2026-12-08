<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Directory\Tests;

use CaptainPbx\CaptainCore\Importing\ImportTarget;
use CaptainPbx\Modules\Directory\Importing\ContactListImportTarget;
use CaptainPbx\Tests\Importing\ImportTargetHttpContractTestCase;

final class ContactListImportTargetTest extends ImportTargetHttpContractTestCase
{
    protected function target(): ImportTarget
    {
        return static::getContainer()->get(ContactListImportTarget::class);
    }

    protected function sampleRecord(): array
    {
        return [
            'name' => 'Import Book A',
            'list_type' => 'shared',
            'visibility' => 'all',
            'description' => 'From import',
        ];
    }

    protected function otherTenantRecord(): array
    {
        return [
            'name' => 'Import Book B',
            'list_type' => 'shared',
            'visibility' => 'all',
        ];
    }
}
