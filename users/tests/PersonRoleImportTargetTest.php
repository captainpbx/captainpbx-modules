<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Users\Tests;

use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Importing\ImportMode;
use CaptainPbx\CaptainCore\Importing\ImportRefs;
use CaptainPbx\CaptainCore\Importing\ImportTarget;
use CaptainPbx\Modules\Users\Importing\PersonImportTarget;
use CaptainPbx\Modules\Users\Importing\PersonRoleImportTarget;
use CaptainPbx\Tests\Importing\ImportTargetHttpContractTestCase;

final class PersonRoleImportTargetTest extends ImportTargetHttpContractTestCase
{
    private string $userA = '';

    private string $userB = '';

    protected function prepare(TenantContext $a, TenantContext $b): void
    {
        $people = static::getContainer()->get(PersonImportTarget::class);
        $this->userA = $people->upsert($a, [
            'username' => 'imp.role.a',
            'display_name' => 'Role A',
            'password' => 'role-password',
            'role' => 'tenant_user',
        ], ImportMode::CreateOnly, new ImportRefs())->id;
        $this->userB = $people->upsert($b, [
            'username' => 'imp.role.b',
            'display_name' => 'Role B',
            'password' => 'role-password',
            'role' => 'tenant_user',
        ], ImportMode::CreateOnly, new ImportRefs())->id;
    }

    protected function target(): ImportTarget
    {
        return static::getContainer()->get(PersonRoleImportTarget::class);
    }

    protected function sampleRecord(): array
    {
        return ['user_id' => $this->userA, 'role' => 'tenant_limited'];
    }

    protected function otherTenantRecord(): array
    {
        return ['user_id' => $this->userB, 'role' => 'tenant_limited'];
    }
}
