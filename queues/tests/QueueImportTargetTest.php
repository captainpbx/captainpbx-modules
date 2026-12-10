<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Queues\Tests;

use CaptainPbx\CaptainCore\Importing\ImportTarget;
use CaptainPbx\Modules\Queues\Importing\QueueImportTarget;
use CaptainPbx\Tests\Importing\ImportTargetHttpContractTestCase;

final class QueueImportTargetTest extends ImportTargetHttpContractTestCase
{
    protected function target(): ImportTarget
    {
        return static::getContainer()->get(QueueImportTarget::class);
    }

    protected function sampleRecord(): array
    {
        return [
            'name' => 'Sales A',
            'number' => '8901',
            'strategy' => 'ringall',
            'members' => [],
            'dest_timeout_type' => 'hangup',
        ];
    }

    protected function otherTenantRecord(): array
    {
        return [
            'name' => 'Sales B',
            'number' => '8902',
            'strategy' => 'ringall',
            'members' => [],
            'dest_timeout_type' => 'hangup',
        ];
    }
}
