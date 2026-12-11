<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Directory\Tests;

use CaptainPbx\CaptainCore\Importing\ImportRefs;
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

    public function testOwnerSavedButNotYetWrittenIsNotABlocker(): void
    {
        // People are written first at Go live, so an owner saved in the people step is fine at review time.
        $refs = new ImportRefs();
        $refs->put('login:4001', 'pending');
        $codes = array_map(static fn ($i): string => $i->code, $this->target()->validate($this->ctxA, ['kind' => 'private', 'name' => 'Mine', 'primary_number' => '15550001003', 'owner_ref' => 'login:4001'], $refs));
        self::assertNotContains('waiting_on_person', $codes);
        self::assertNotContains('owner_not_imported', $codes);
    }
}
