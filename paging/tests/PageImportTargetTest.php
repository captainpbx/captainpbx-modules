<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Paging\Tests;

use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Importing\ImportMode;
use CaptainPbx\CaptainCore\Importing\ImportRefs;
use CaptainPbx\CaptainCore\Importing\ImportTarget;
use CaptainPbx\Modules\Extensions\Importing\ExtensionImportTarget;
use CaptainPbx\Modules\Paging\Importing\PageImportTarget;
use CaptainPbx\Tests\Importing\ImportTargetHttpContractTestCase;

final class PageImportTargetTest extends ImportTargetHttpContractTestCase
{
    private string $extA = '';

    private string $extB = '';

    protected function prepare(TenantContext $a, TenantContext $b): void
    {
        $desks = static::getContainer()->get(ExtensionImportTarget::class);
        $this->extA = $desks->upsert($a, [
            'number' => '3921',
            'display_name' => 'Page Desk A',
            'create_device' => false,
            'create_user' => false,
        ], ImportMode::CreateOnly, new ImportRefs())->id;
        $this->extB = $desks->upsert($b, [
            'number' => '3922',
            'display_name' => 'Page Desk B',
            'create_device' => false,
            'create_user' => false,
        ], ImportMode::CreateOnly, new ImportRefs())->id;
    }

    protected function target(): ImportTarget
    {
        return static::getContainer()->get(PageImportTarget::class);
    }

    protected function sampleRecord(): array
    {
        return [
            'name' => 'Page A',
            'extension' => '8701',
            'busy_mode' => 'skip',
            'member_ids' => [$this->extA],
        ];
    }

    protected function otherTenantRecord(): array
    {
        return [
            'name' => 'Page B',
            'extension' => '8702',
            'busy_mode' => 'skip',
            'member_ids' => [$this->extB],
        ];
    }
}
