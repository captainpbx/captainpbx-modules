<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Directory\Tests;

use CaptainPbx\CaptainCore\Importing\ImportTarget;
use CaptainPbx\Modules\Directory\Importing\ContactImportTarget;
use CaptainPbx\Tests\Importing\ImportTargetHttpContractTestCase;

final class ContactImportTargetTest extends ImportTargetHttpContractTestCase
{
    protected function target(): ImportTarget
    {
        return static::getContainer()->get(ContactImportTarget::class);
    }

    protected function sampleRecord(): array
    {
        return [
            'kind' => 'external',
            'name' => 'Import Contact A',
            'primary_number' => '15550001001',
            'email' => 'imp-contact-a@example.com',
        ];
    }

    protected function otherTenantRecord(): array
    {
        return [
            'kind' => 'external',
            'name' => 'Import Contact B',
            'primary_number' => '15550001002',
            'email' => 'imp-contact-b@example.com',
        ];
    }
}
