<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Voicemail\Tests;

use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Importing\ImportMode;
use CaptainPbx\CaptainCore\Importing\ImportRefs;
use CaptainPbx\CaptainCore\Importing\ImportTarget;
use CaptainPbx\Modules\Extensions\Importing\ExtensionImportTarget;
use CaptainPbx\Modules\Voicemail\Importing\MailboxImportTarget;
use CaptainPbx\Tests\Importing\ImportTargetHttpContractTestCase;

final class MailboxImportTargetTest extends ImportTargetHttpContractTestCase
{
    private string $extA = '';

    private string $extB = '';

    protected function prepare(TenantContext $a, TenantContext $b): void
    {
        $ext = static::getContainer()->get(ExtensionImportTarget::class);
        $this->extA = $ext->upsert($a, [
            'number' => '3921',
            'display_name' => 'Vm A',
            'create_device' => false,
            'create_user' => false,
        ], ImportMode::CreateOnly, new ImportRefs())->id;
        $this->extB = $ext->upsert($b, [
            'number' => '3922',
            'display_name' => 'Vm B',
            'create_device' => false,
            'create_user' => false,
        ], ImportMode::CreateOnly, new ImportRefs())->id;
    }

    protected function target(): ImportTarget
    {
        return static::getContainer()->get(MailboxImportTarget::class);
    }

    protected function sampleRecord(): array
    {
        return [
            'extension_id' => $this->extA,
            'pin' => '1234',
        ];
    }

    protected function otherTenantRecord(): array
    {
        return [
            'extension_id' => $this->extB,
            'pin' => '2345',
        ];
    }
}
