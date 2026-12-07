<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Groups\Tests;

use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Importing\ImportMode;
use CaptainPbx\CaptainCore\Importing\ImportRefs;
use CaptainPbx\CaptainCore\Importing\ImportTarget;
use CaptainPbx\Modules\Groups\Importing\TeamImportTarget;
use CaptainPbx\Modules\Groups\Importing\TeamMemberImportTarget;
use CaptainPbx\Modules\Users\Importing\PersonImportTarget;
use CaptainPbx\Tests\Importing\ImportTargetHttpContractTestCase;

final class TeamMemberImportTargetTest extends ImportTargetHttpContractTestCase
{
    private string $groupA = '';

    private string $groupB = '';

    private string $userA = '';

    private string $userB = '';

    protected function prepare(TenantContext $a, TenantContext $b): void
    {
        $teams = static::getContainer()->get(TeamImportTarget::class);
        $people = static::getContainer()->get(PersonImportTarget::class);
        $this->groupA = $teams->upsert($a, ['name' => 'Import Member Team A'], ImportMode::CreateOnly, new ImportRefs())->id;
        $this->groupB = $teams->upsert($b, ['name' => 'Import Member Team B'], ImportMode::CreateOnly, new ImportRefs())->id;
        $this->userA = $people->upsert($a, [
            'username' => 'imp.member.a',
            'display_name' => 'Member A',
            'password' => 'member-password',
            'role' => 'tenant_user',
        ], ImportMode::CreateOnly, new ImportRefs())->id;
        $this->userB = $people->upsert($b, [
            'username' => 'imp.member.b',
            'display_name' => 'Member B',
            'password' => 'member-password',
            'role' => 'tenant_user',
        ], ImportMode::CreateOnly, new ImportRefs())->id;
    }

    protected function target(): ImportTarget
    {
        return static::getContainer()->get(TeamMemberImportTarget::class);
    }

    protected function sampleRecord(): array
    {
        return ['group_id' => $this->groupA, 'user_id' => $this->userA];
    }

    protected function otherTenantRecord(): array
    {
        return ['group_id' => $this->groupB, 'user_id' => $this->userB];
    }
}
