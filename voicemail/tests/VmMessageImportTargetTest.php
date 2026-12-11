<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Voicemail\Tests;

use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Importing\ImportMode;
use CaptainPbx\CaptainCore\Importing\ImportRefs;
use CaptainPbx\CaptainCore\Importing\ImportTarget;
use CaptainPbx\Modules\Extensions\Importing\ExtensionImportTarget;
use CaptainPbx\Modules\Voicemail\Importing\MailboxImportTarget;
use CaptainPbx\Modules\Voicemail\Importing\VmMessageImportTarget;
use CaptainPbx\Tests\Importing\ImportTargetHttpContractTestCase;

final class VmMessageImportTargetTest extends ImportTargetHttpContractTestCase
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
        $this->audio = sys_get_temp_dir() . '/ci-vmmsg-' . bin2hex(random_bytes(3)) . '.wav';
        file_put_contents($this->audio, $this->wav());
    }

    protected function target(): ImportTarget
    {
        return static::getContainer()->get(VmMessageImportTarget::class);
    }

    protected function sampleRecord(): array
    {
        return [
            'source_id' => 'vmmsg:4101:INBOX:msg0000',
            'mailbox' => '4101',
            'caller_id' => '2025550100',
            'caller_name' => 'Ada',
            'duration_ms' => 12000,
            'folder' => 'new',
            'received_at' => '2024-06-01 10:00:00',
            'audio_path' => $this->audio,
            'email_status' => 'imported',
            'transcript_status' => 'none',
        ];
    }

    protected function otherTenantRecord(): array
    {
        return [
            'source_id' => 'vmmsg:4102:INBOX:msg0000',
            'mailbox' => '4102',
            'caller_id' => '2025550101',
            'caller_name' => 'Bea',
            'duration_ms' => 1000,
            'folder' => 'new',
            'received_at' => '2024-06-01 11:00:00',
            'audio_path' => $this->audio,
        ];
    }

    public function testImportDoesNotEmailOrTranscribe(): void
    {
        $target = $this->target();
        $created = $target->upsert($this->ctxA, $this->sampleRecord(), ImportMode::CreateOnly, new ImportRefs());
        $row = $target->snapshot($this->ctxA, $created->id);
        self::assertSame('imported', $row['email_status']);
        self::assertSame('none', $row['transcript_status']);
        self::assertSame(0, (int) $row['email_attempts']);
        self::assertSame('new', $row['folder']);
    }

    public function testMailboxFromASavedImportStepIsNotABlocker(): void
    {
        $target = $this->target();
        $record = ['mailbox' => '4999', 'extension_ref' => 'number:4999', 'folder' => 'INBOX'];
        self::assertSame(['mailbox_not_imported'], array_map(static fn ($i): string => $i->code, $target->validate($this->ctxA, $record, new ImportRefs())));
        $refs = new ImportRefs();
        $refs->put('mailbox:number:4999', 'pending');
        self::assertSame([], $target->validate($this->ctxA, $record, $refs));
    }

    private function wav(): string
    {
        $pcm = str_repeat("\0", 160);
        $dataLen = strlen($pcm);

        return 'RIFF' . pack('V', 36 + $dataLen) . 'WAVEfmt ' . pack('V', 16) . pack('v', 1)
            . pack('v', 1) . pack('V', 8000) . pack('V', 16000) . pack('v', 2) . pack('v', 16)
            . 'data' . pack('V', $dataLen) . $pcm;
    }
}
