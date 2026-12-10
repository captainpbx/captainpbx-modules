<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Outbound\Tests;

use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Importing\ImportMode;
use CaptainPbx\CaptainCore\Importing\ImportRefs;
use CaptainPbx\CaptainCore\Importing\ImportTarget;
use CaptainPbx\Modules\Outbound\Importing\OutboundRouteImportTarget;
use CaptainPbx\Modules\Trunks\Importing\TrunkImportTarget;
use CaptainPbx\Tests\Importing\ImportTargetHttpContractTestCase;

final class OutboundRouteImportTargetTest extends ImportTargetHttpContractTestCase
{
    private string $trunkA = '';

    private string $trunkB = '';

    protected function prepare(TenantContext $a, TenantContext $b): void
    {
        $trunks = static::getContainer()->get(TrunkImportTarget::class);
        $this->trunkA = $trunks->upsert($a, [
            'name' => 'Carrier A',
            'host' => 'sip.example.test',
            'username' => 'line-a',
            'secret' => 'kept-secret-a',
        ], ImportMode::CreateOnly, new ImportRefs())->id;
        $this->trunkB = $trunks->upsert($b, [
            'name' => 'Carrier B',
            'host' => 'sip.example.test',
            'username' => 'line-b',
            'secret' => 'kept-secret-b',
        ], ImportMode::CreateOnly, new ImportRefs())->id;
    }

    protected function target(): ImportTarget
    {
        return static::getContainer()->get(OutboundRouteImportTarget::class);
    }

    protected function sampleRecord(): array
    {
        return [
            'name' => 'Local A',
            'patterns' => [['match' => 'NXXNXXXXXX', 'prepend' => '', 'prefix_remove' => '']],
            'trunk_ids' => [$this->trunkA],
        ];
    }

    protected function otherTenantRecord(): array
    {
        return [
            'name' => 'Local B',
            'patterns' => [['match' => 'NXXNXXXXXX', 'prepend' => '', 'prefix_remove' => '']],
            'trunk_ids' => [$this->trunkB],
        ];
    }
}
