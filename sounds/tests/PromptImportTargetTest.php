<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Sounds\Tests;

use CaptainPbx\CaptainCore\Importing\ImportTarget;
use CaptainPbx\Modules\Sounds\Importing\PromptImportTarget;
use CaptainPbx\Tests\Importing\ImportTargetHttpContractTestCase;

final class PromptImportTargetTest extends ImportTargetHttpContractTestCase
{
    protected function target(): ImportTarget
    {
        return static::getContainer()->get(PromptImportTarget::class);
    }

    protected function sampleRecord(): array
    {
        return ['name' => 'Hours', 'audio_status' => 'missing'];
    }

    protected function otherTenantRecord(): array
    {
        return ['name' => 'Closed', 'audio_status' => 'missing'];
    }
}
