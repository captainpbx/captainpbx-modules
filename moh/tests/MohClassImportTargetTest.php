<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Moh\Tests;

use CaptainPbx\CaptainCore\Importing\ImportTarget;
use CaptainPbx\Modules\Moh\Importing\MohClassImportTarget;
use CaptainPbx\Tests\Importing\ImportTargetHttpContractTestCase;

final class MohClassImportTargetTest extends ImportTargetHttpContractTestCase
{
    protected function target(): ImportTarget
    {
        return static::getContainer()->get(MohClassImportTarget::class);
    }

    protected function sampleRecord(): array
    {
        return ['name' => 'Lobby A', 'class_key' => 'lobby-a', 'sort' => 'alpha', 'is_default' => false];
    }

    protected function otherTenantRecord(): array
    {
        return ['name' => 'Lobby B', 'class_key' => 'lobby-b', 'sort' => 'alpha', 'is_default' => false];
    }
}
