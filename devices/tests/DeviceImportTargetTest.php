<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Devices\Tests;

use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Importing\ImportMode;
use CaptainPbx\CaptainCore\Importing\ImportRefs;
use CaptainPbx\CaptainCore\Importing\ImportTarget;
use CaptainPbx\Modules\Devices\Importing\DeviceImportTarget;
use CaptainPbx\Modules\Extensions\Importing\ExtensionImportTarget;
use CaptainPbx\Tests\Importing\ImportTargetHttpContractTestCase;

final class DeviceImportTargetTest extends ImportTargetHttpContractTestCase
{
    private string $extA = '';

    private string $extB = '';

    protected function prepare(TenantContext $a, TenantContext $b): void
    {
        $ext = static::getContainer()->get(ExtensionImportTarget::class);
        $this->extA = $ext->upsert($a, [
            'number' => '3911',
            'display_name' => 'Dev A',
            'create_device' => false,
            'create_user' => false,
        ], ImportMode::CreateOnly, new ImportRefs())->id;
        $this->extB = $ext->upsert($b, [
            'number' => '3912',
            'display_name' => 'Dev B',
            'create_device' => false,
            'create_user' => false,
        ], ImportMode::CreateOnly, new ImportRefs())->id;
    }

    protected function target(): ImportTarget
    {
        return static::getContainer()->get(DeviceImportTarget::class);
    }

    protected function sampleRecord(): array
    {
        return [
            'extension_id' => $this->extA,
            'label' => 'Desk phone A',
            'type' => 'desk_phone',
            'transport' => 'udp',
        ];
    }

    protected function otherTenantRecord(): array
    {
        return [
            'extension_id' => $this->extB,
            'label' => 'Desk phone B',
            'type' => 'desk_phone',
            'transport' => 'udp',
        ];
    }
}
