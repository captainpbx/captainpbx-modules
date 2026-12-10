<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Recordings\Tests;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Importing\ImportMode;
use CaptainPbx\CaptainCore\Importing\ImportRefs;
use CaptainPbx\CaptainCore\Importing\ImportTarget;
use CaptainPbx\CaptainCore\Media\TenantMediaPaths;
use CaptainPbx\Modules\Cdr\Importing\CdrRecordImportTarget;
use CaptainPbx\Modules\Recordings\Importing\RecordingItemImportTarget;
use CaptainPbx\Tests\Importing\ImportTargetHttpContractTestCase;

final class RecordingItemImportTargetTest extends ImportTargetHttpContractTestCase
{
    private string $audio = '';

    protected function prepare(TenantContext $a, TenantContext $b): void
    {
        $this->audio = sys_get_temp_dir() . '/ci-rec-' . bin2hex(random_bytes(3)) . '.wav';
        file_put_contents($this->audio, 'RIFF' . str_repeat("\0", 40));
        $cdr = static::getContainer()->get(CdrRecordImportTarget::class);
        $cdr->upsert($a, [
            'uniqueid' => '1700003600.2',
            'linkedid' => '1700003600.2',
            'sequence' => 0,
            'source' => '2025550100',
            'destination' => '4101',
            'start_at' => '2024-01-15 16:00:00',
            'duration' => 15,
            'billsec' => 10,
            'disposition' => 'ANSWERED',
            'direction' => 'inbound',
        ], ImportMode::CreateOnly, new ImportRefs());
    }

    protected function target(): ImportTarget
    {
        return static::getContainer()->get(RecordingItemImportTarget::class);
    }

    protected function sampleRecord(): array
    {
        return [
            'uniqueid' => '1700003600.2',
            'linkedid' => '1700003600.2',
            'cdr_uniqueid' => '1700003600.2',
            'sequence' => 0,
            'audio_path' => $this->audio,
            'bytes' => 44,
        ];
    }

    protected function otherTenantRecord(): array
    {
        return [
            'uniqueid' => '1700009999.9',
            'linkedid' => '1700009999.9',
            'cdr_uniqueid' => '',
            'sequence' => 0,
            'audio_path' => $this->audio,
            'bytes' => 44,
        ];
    }

    public function testLinksTheCallAndUndoRemovesTheFile(): void
    {
        $target = $this->target();
        $created = $target->upsert($this->ctxA, $this->sampleRecord(), ImportMode::CreateOnly, new ImportRefs());
        $row = $target->snapshot($this->ctxA, $created->id);
        self::assertSame('none', $row['transcript_status']);
        self::assertSame(0, (int) $row['legal_hold']);
        self::assertSame('ready', $row['status']);
        self::assertNotSame('', (string) $row['cdr_record_id']);
        $path = static::getContainer()->get(TenantMediaPaths::class)->recordingsDir($this->ctxA->tenantId()) . '/' . $row['relative_path'];
        self::assertFileExists($path);
        $target->remove($this->ctxA, $created->id);
        self::assertFileDoesNotExist($path);
    }

    public function testEncryptsWhenTheOrgSettingIsOn(): void
    {
        static::getContainer()->get(RecordsFactory::class)->tenant('recordings_settings', $this->ctxA)->insert([
            'discard_empty' => 0,
            'min_bytes' => 0,
            'retain_count' => 0,
            'retain_unit' => 'days',
            'auto_rotate' => 0,
            'notice' => 'off',
            'notice_prompt_id' => null,
            'split_channels' => 0,
            'encrypt_at_rest' => 1,
            'keep_local_after_cloud' => 1,
            'transcribe' => 0,
            'file_key_enc' => null,
        ]);
        $target = $this->target();
        $record = $this->otherTenantRecord();
        $record['uniqueid'] = '1700003600.3';
        $record['linkedid'] = '1700003600.3';
        $created = $target->upsert($this->ctxA, $record, ImportMode::CreateOnly, new ImportRefs());
        $row = $target->snapshot($this->ctxA, $created->id);
        self::assertSame(1, (int) $row['encrypted']);
        $path = static::getContainer()->get(TenantMediaPaths::class)->recordingsDir($this->ctxA->tenantId()) . '/' . $row['relative_path'];
        self::assertNotSame('RIFF', substr((string) file_get_contents($path), 0, 4));
        self::assertNull($row['cloud_key']);
    }
}
