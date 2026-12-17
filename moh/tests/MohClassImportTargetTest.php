<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Moh\Tests;

use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Importing\ImportMode;
use CaptainPbx\CaptainCore\Importing\ImportRefs;
use CaptainPbx\CaptainCore\Importing\ImportTarget;
use CaptainPbx\Modules\Moh\Importing\MohClassImportTarget;
use CaptainPbx\Tests\Importing\ImportTargetHttpContractTestCase;

final class MohClassImportTargetTest extends ImportTargetHttpContractTestCase
{
    private string $dataDir = '';

    protected function target(): ImportTarget
    {
        return static::getContainer()->get(MohClassImportTarget::class);
    }

    protected function sampleRecord(): array
    {
        return ['name' => 'Lobby A', 'class_key' => 'lobby-a', 'sort' => 'alpha', 'is_default' => false];
    }

    public function testFailedTrackLeavesNoClassAndKeepsTheDefault(): void
    {
        $this->dataDir = sys_get_temp_dir() . '/moh-import-' . bin2hex(random_bytes(4));
        $before = getenv('CAPTAIN_DATADIR');
        mkdir($this->dataDir . '/import', 0700, true);
        putenv('CAPTAIN_DATADIR=' . $this->dataDir);
        $_ENV['CAPTAIN_DATADIR'] = $this->dataDir;
        try {
            $target = $this->target();
            $refs = new ImportRefs();
            $kept = $target->upsert($this->ctxA, ['name' => 'Kept', 'class_key' => 'kept', 'is_default' => true], ImportMode::CreateOnly, $refs);
            self::assertTrue((bool) $target->snapshot($this->ctxA, $kept->id)['is_default']);

            // Without the system agent only WAV converts, so this track fails.
            $track = $this->dataDir . '/import/track.mp3';
            file_put_contents($track, 'not audio');
            $record = $this->sampleRecord();
            $record['is_default'] = true;
            $record['files'] = [['path' => $track, 'name' => 'track.wav']];
            try {
                $target->upsert($this->ctxA, $record, ImportMode::CreateOnly, $refs);
                self::fail('A track that cannot convert must fail the row');
            } catch (ValidationException) {
            }
            self::assertNull($target->findExisting($this->ctxA, $target->naturalKey($record)));
            self::assertTrue((bool) $target->snapshot($this->ctxA, $kept->id)['is_default']);
        } finally {
            exec('rm -rf ' . escapeshellarg($this->dataDir));
            putenv($before === false ? 'CAPTAIN_DATADIR' : 'CAPTAIN_DATADIR=' . $before);
            if ($before === false) {
                unset($_ENV['CAPTAIN_DATADIR']);
            } else {
                $_ENV['CAPTAIN_DATADIR'] = $before;
            }
        }
    }

    protected function otherTenantRecord(): array
    {
        return ['name' => 'Lobby B', 'class_key' => 'lobby-b', 'sort' => 'alpha', 'is_default' => false];
    }
}
