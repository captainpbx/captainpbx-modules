<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Groups\Tests;

use CaptainPbx\CaptainCore\Importing\ImportTarget;
use CaptainPbx\Modules\Groups\Importing\TeamImportTarget;
use CaptainPbx\Tests\Importing\ImportTargetHttpContractTestCase;

final class TeamImportTargetTest extends ImportTargetHttpContractTestCase
{
    protected function target(): ImportTarget
    {
        return static::getContainer()->get(TeamImportTarget::class);
    }

    protected function sampleRecord(): array
    {
        return ['name' => 'Import Desk Team', 'description' => 'from backup'];
    }

    protected function otherTenantRecord(): array
    {
        return ['name' => 'Import Other Team', 'description' => 'b'];
    }
}
