<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Voicemail\Tests;

use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Importing\ImportMode;
use CaptainPbx\CaptainCore\Importing\ImportRefs;
use CaptainPbx\CaptainCore\Importing\ImportTarget;
use CaptainPbx\Modules\Extensions\Importing\ExtensionImportTarget;
use CaptainPbx\Modules\Voicemail\Importing\MailboxImportTarget;
use CaptainPbx\Modules\Voicemail\Importing\VmGreetingImportTarget;
use CaptainPbx\Tests\Importing\ImportTargetHttpContractTestCase;

final class VmGreetingImportTargetTest extends ImportTargetHttpContractTestCase
{
    private string $audio = '';

    protected function prepare(TenantContext $a, TenantContext $b): void
    {
        $ext = static::getContainer()->get(ExtensionImportTarget::class);
        $box = static::getContainer()->get(MailboxImportTarget::class);
        $idA = $ext->upsert($a, [
            'number' => '4101',
            'display_name' => 'A',
            'create_device' => false,
            'create_user' => false,
        ], ImportMode::CreateOnly, new ImportRefs())->id;
        $idB = $ext->upsert($b, [
            'number' => '4102',
            'display_name' => 'B',
            'create_device' => false,
            'create_user' => false,
        ], ImportMode::CreateOnly, new ImportRefs())->id;
        $box->upsert($a, ['extension_id' => $idA, 'pin' => '1234'], ImportMode::CreateOnly, new ImportRefs());
        $box->upsert($b, ['extension_id' => $idB, 'pin' => '1234'], ImportMode::CreateOnly, new ImportRefs());
        $this->audio = sys_get_temp_dir() . '/ci-vmgreet-' . bin2hex(random_bytes(3)) . '.wav';
        file_put_contents($this->audio, 'RIFF');
    }

    protected function target(): ImportTarget
    {
        return static::getContainer()->get(VmGreetingImportTarget::class);
    }

    protected function sampleRecord(): array
    {
        return [
            'mailbox' => '4101',
            'slot' => 'unavailable',
            'audio_path' => $this->audio,
        ];
    }

    protected function otherTenantRecord(): array
    {
        return [
            'mailbox' => '4102',
            'slot' => 'busy',
            'audio_path' => $this->audio,
        ];
    }
}
