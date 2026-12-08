<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Directory\Tests;

use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Importing\ImportMode;
use CaptainPbx\CaptainCore\Importing\ImportRefs;
use CaptainPbx\CaptainCore\Importing\ImportTarget;
use CaptainPbx\Modules\Directory\Importing\ContactImportTarget;
use CaptainPbx\Modules\Directory\Importing\FavoriteImportTarget;
use CaptainPbx\Modules\Directory\Service\ContactRef;
use CaptainPbx\Modules\Users\Importing\PersonImportTarget;
use CaptainPbx\Tests\Importing\ImportTargetHttpContractTestCase;

final class FavoriteImportTargetTest extends ImportTargetHttpContractTestCase
{
    private string $userA = '';

    private string $userB = '';

    private string $contactA = '';

    private string $contactB = '';

    protected function prepare(TenantContext $a, TenantContext $b): void
    {
        $people = static::getContainer()->get(PersonImportTarget::class);
        $contacts = static::getContainer()->get(ContactImportTarget::class);
        $this->userA = $people->upsert($a, [
            'username' => 'imp.fav.a',
            'display_name' => 'Fav A',
            'password' => 'fav-password',
            'role' => 'tenant_user',
        ], ImportMode::CreateOnly, new ImportRefs())->id;
        $this->userB = $people->upsert($b, [
            'username' => 'imp.fav.b',
            'display_name' => 'Fav B',
            'password' => 'fav-password',
            'role' => 'tenant_user',
        ], ImportMode::CreateOnly, new ImportRefs())->id;
        $this->contactA = $contacts->upsert($a, [
            'kind' => 'external',
            'name' => 'Fav Contact A',
            'primary_number' => '15550002001',
        ], ImportMode::CreateOnly, new ImportRefs())->id;
        $this->contactB = $contacts->upsert($b, [
            'kind' => 'external',
            'name' => 'Fav Contact B',
            'primary_number' => '15550002002',
        ], ImportMode::CreateOnly, new ImportRefs())->id;
    }

    protected function target(): ImportTarget
    {
        return static::getContainer()->get(FavoriteImportTarget::class);
    }

    protected function sampleRecord(): array
    {
        return [
            'user_id' => $this->userA,
            'ref_kind' => ContactRef::KIND_CONTACT,
            'ref_id' => $this->contactA,
            'sort_order' => 1,
        ];
    }

    protected function otherTenantRecord(): array
    {
        return [
            'user_id' => $this->userB,
            'ref_kind' => ContactRef::KIND_CONTACT,
            'ref_id' => $this->contactB,
            'sort_order' => 1,
        ];
    }
}
