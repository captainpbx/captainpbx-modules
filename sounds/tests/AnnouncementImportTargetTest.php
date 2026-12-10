<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Sounds\Tests;

use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Importing\ImportMode;
use CaptainPbx\CaptainCore\Importing\ImportRefs;
use CaptainPbx\CaptainCore\Importing\ImportTarget;
use CaptainPbx\Modules\Sounds\Importing\AnnouncementImportTarget;
use CaptainPbx\Modules\Sounds\Importing\PromptImportTarget;
use CaptainPbx\Tests\Importing\ImportTargetHttpContractTestCase;

final class AnnouncementImportTargetTest extends ImportTargetHttpContractTestCase
{
    private string $promptA = '';

    private string $promptB = '';

    protected function prepare(TenantContext $a, TenantContext $b): void
    {
        $prompts = static::getContainer()->get(PromptImportTarget::class);
        $this->promptA = $prompts->upsert($a, ['name' => 'Hours A', 'audio_status' => 'missing'], ImportMode::CreateOnly, new ImportRefs())->id;
        $this->promptB = $prompts->upsert($b, ['name' => 'Hours B', 'audio_status' => 'missing'], ImportMode::CreateOnly, new ImportRefs())->id;
    }

    protected function target(): ImportTarget
    {
        return static::getContainer()->get(AnnouncementImportTarget::class);
    }

    protected function sampleRecord(): array
    {
        return ['name' => 'Closed A', 'prompt_id' => $this->promptA, 'allow_skip' => true];
    }

    protected function otherTenantRecord(): array
    {
        return ['name' => 'Closed B', 'prompt_id' => $this->promptB, 'allow_skip' => false];
    }
}
