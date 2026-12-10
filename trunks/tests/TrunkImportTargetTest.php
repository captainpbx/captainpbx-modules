<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Trunks\Tests;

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
