<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Ringgroups\Tests;

use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Importing\ImportMode;
use CaptainPbx\CaptainCore\Importing\ImportRefs;
use CaptainPbx\CaptainCore\Importing\ImportTarget;
use CaptainPbx\Modules\Extensions\Importing\ExtensionImportTarget;
use CaptainPbx\Modules\Ringgroups\Importing\RinggroupImportTarget;
use CaptainPbx\Tests\Importing\ImportTargetHttpContractTestCase;

final class RinggroupImportTargetTest extends ImportTargetHttpContractTestCase
{
    private string $extA = '';

    private string $extB = '';

    protected function prepare(TenantContext $a, TenantContext $b): void
    {
        $desks = static::getContainer()->get(ExtensionImportTarget::class);
        $this->extA = $desks->upsert($a, [
            'number' => '3911',
            'display_name' => 'Desk A',
            'create_device' => false,
            'create_user' => false,
        ], ImportMode::CreateOnly, new ImportRefs())->id;
        $this->extB = $desks->upsert($b, [
            'number' => '3912',
            'display_name' => 'Desk B',
            'create_device' => false,
            'create_user' => false,
        ], ImportMode::CreateOnly, new ImportRefs())->id;
    }

    protected function target(): ImportTarget
    {
        return static::getContainer()->get(RinggroupImportTarget::class);
    }

    protected function sampleRecord(): array
    {
        return [
            'name' => 'Front A',
            'extension' => '8601',
            'strategy' => 'ringall',
            'member_ids' => [$this->extA],
            'destination_type' => 'hangup',
        ];
    }

    protected function otherTenantRecord(): array
    {
        return [
            'name' => 'Front B',
            'extension' => '8602',
            'strategy' => 'ringall',
            'member_ids' => [$this->extB],
            'destination_type' => 'hangup',
        ];
    }
}
