<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Trunks\Tests;

use CaptainPbx\CaptainCore\Importing\ImportMode;
use CaptainPbx\CaptainCore\Importing\ImportOutcome;
use CaptainPbx\CaptainCore\Importing\ImportRefs;
use CaptainPbx\CaptainCore\Importing\ImportTarget;
use CaptainPbx\Modules\Trunks\Importing\TrunkImportTarget;
use CaptainPbx\Tests\Importing\ImportTargetHttpContractTestCase;

final class TrunkImportTargetTest extends ImportTargetHttpContractTestCase
{
    protected function target(): ImportTarget
    {
        return static::getContainer()->get(TrunkImportTarget::class);
    }

    protected function sampleRecord(): array
    {
        return [
            'name' => 'Carrier A',
            'host' => 'sip.example.test',
            'username' => 'line-a',
            'secret' => 'kept-secret-a',
            'auth_mode' => 'outbound',
            'registration' => 'send',
        ];
    }

    public function testTrunkKnownByAddressNeedsNoLogin(): void
    {
        $record = [
            'name' => 'Carrier by address',
            'host' => '192.0.2.10',
            'username' => '',
            'secret' => '',
            'auth_mode' => 'none',
            'registration' => 'none',
            'match_hosts' => ['192.0.2.10'],
        ];
        $refs = new ImportRefs();
        self::assertSame([], $this->target()->validate($this->ctxA, $record, $refs));
        $outcome = $this->target()->upsert($this->ctxA, $record, ImportMode::CreateOnly, $refs);
        self::assertSame(ImportOutcome::CREATED, $outcome->action);

        $record['auth_mode'] = 'outbound';
        self::assertSame('trunk_secret_missing', $this->target()->validate($this->ctxA, $record, $refs)[0]->code);
    }

    protected function otherTenantRecord(): array
    {
        return [
            'name' => 'Carrier B',
            'host' => 'sip.example.test',
            'username' => 'line-b',
            'secret' => 'kept-secret-b',
            'auth_mode' => 'outbound',
            'registration' => 'send',
        ];
    }
}
