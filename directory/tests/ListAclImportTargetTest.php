<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Directory\Tests;

use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Importing\ImportMode;
use CaptainPbx\CaptainCore\Importing\ImportRefs;
use CaptainPbx\CaptainCore\Importing\ImportTarget;
use CaptainPbx\Modules\Directory\Importing\ContactListImportTarget;
use CaptainPbx\Modules\Directory\Importing\ListAclImportTarget;
use CaptainPbx\Modules\Users\Importing\PersonImportTarget;
use CaptainPbx\Tests\Importing\ImportTargetHttpContractTestCase;

final class ListAclImportTargetTest extends ImportTargetHttpContractTestCase
{
    private string $listA = '';

    private string $listB = '';

    private string $userA = '';

    private string $userB = '';

    protected function prepare(TenantContext $a, TenantContext $b): void
    {
        $lists = static::getContainer()->get(ContactListImportTarget::class);
        $people = static::getContainer()->get(PersonImportTarget::class);
        $this->listA = $lists->upsert($a, ['name' => 'Acl Book A', 'list_type' => 'shared'], ImportMode::CreateOnly, new ImportRefs())->id;
        $this->listB = $lists->upsert($b, ['name' => 'Acl Book B', 'list_type' => 'shared'], ImportMode::CreateOnly, new ImportRefs())->id;
        $this->userA = $people->upsert($a, [
            'username' => 'imp.acl.a',
            'display_name' => 'Acl A',
            'password' => 'acl-password',
            'role' => 'tenant_user',
        ], ImportMode::CreateOnly, new ImportRefs())->id;
        $this->userB = $people->upsert($b, [
            'username' => 'imp.acl.b',
            'display_name' => 'Acl B',
            'password' => 'acl-password',
            'role' => 'tenant_user',
        ], ImportMode::CreateOnly, new ImportRefs())->id;
    }

    protected function target(): ImportTarget
    {
        return static::getContainer()->get(ListAclImportTarget::class);
    }

    protected function sampleRecord(): array
    {
        return [
            'list_id' => $this->listA,
            'subject_kind' => 'user',
            'subject_id' => $this->userA,
        ];
    }

    protected function otherTenantRecord(): array
    {
        return [
            'list_id' => $this->listB,
            'subject_kind' => 'user',
            'subject_id' => $this->userB,
        ];
    }
}
