<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Inbound\Tests;

use CaptainPbx\CaptainCore\Importing\ImportTarget;
use CaptainPbx\Modules\Inbound\Importing\InboundRouteImportTarget;
use CaptainPbx\Tests\Importing\ImportTargetHttpContractTestCase;

final class InboundRouteImportTargetTest extends ImportTargetHttpContractTestCase
{
    protected function target(): ImportTarget
    {
        return static::getContainer()->get(InboundRouteImportTarget::class);
    }

    protected function sampleRecord(): array
    {
        return [
            'name' => 'Main A',
            'did' => '18005551001',
            'cid' => '',
            'priority' => 10,
            'destination_type' => 'hangup',
            'record' => 'inherit',
        ];
    }

    protected function otherTenantRecord(): array
    {
        return [
            'name' => 'Main B',
            'did' => '18005551002',
            'cid' => '',
            'priority' => 10,
            'destination_type' => 'hangup',
            'record' => 'inherit',
        ];
    }
}
