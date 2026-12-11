<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Directory\Tests;

use CaptainPbx\CaptainCore\Importing\ImportRefs;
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

    public function testOwnerSavedButNotYetWrittenIsNotABlocker(): void
    {
        // People are written first at Go live, so an owner saved in the people step is fine at review time.
        $refs = new ImportRefs();
        $refs->put('login:4001', 'pending');
        $codes = array_map(static fn ($i): string => $i->code, $this->target()->validate($this->ctxA, ['name' => 'Mine', 'list_type' => 'private', 'owner_ref' => 'login:4001'], $refs));
        self::assertNotContains('waiting_on_person', $codes);
        self::assertNotContains('owner_not_imported', $codes);
    }
}
