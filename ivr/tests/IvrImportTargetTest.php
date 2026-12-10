<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Ivr\Tests;

use CaptainPbx\CaptainCore\Importing\ImportTarget;
use CaptainPbx\Modules\Ivr\Importing\IvrImportTarget;
use CaptainPbx\Tests\Importing\ImportTargetHttpContractTestCase;

final class IvrImportTargetTest extends ImportTargetHttpContractTestCase
{
    protected function target(): ImportTarget
    {
        return static::getContainer()->get(IvrImportTarget::class);
    }

    protected function sampleRecord(): array
    {
        return $this->menu('Menu A');
    }

    protected function otherTenantRecord(): array
    {
        return $this->menu('Menu B');
    }

    /** @return array<string, mixed> */
    private function menu(string $name): array
    {
        return [
            'name' => $name,
            'entry' => 'play',
            'enabled' => true,
            'nodes' => [
                ['id' => 'play', 'kind' => 'play', 'label' => 'Play', 'config' => [], 'canvas_x' => 40, 'canvas_y' => 80],
                ['id' => 'menu', 'kind' => 'menu', 'label' => 'Menu', 'config' => ['direct_dial' => false, 'timeout_seconds' => 5], 'canvas_x' => 320, 'canvas_y' => 80],
                ['id' => 'd1', 'kind' => 'destination', 'label' => '1', 'config' => ['destination_type' => 'hangup'], 'canvas_x' => 600, 'canvas_y' => 40],
                ['id' => 'dt', 'kind' => 'destination', 'label' => 't', 'config' => ['destination_type' => 'hangup'], 'canvas_x' => 600, 'canvas_y' => 160],
                ['id' => 'di', 'kind' => 'destination', 'label' => 'i', 'config' => ['destination_type' => 'hangup'], 'canvas_x' => 600, 'canvas_y' => 280],
            ],
            'edges' => [
                ['from' => 'play', 'to' => 'menu', 'match' => 'next'],
                ['from' => 'menu', 'to' => 'd1', 'match' => '1'],
                ['from' => 'menu', 'to' => 'dt', 'match' => 'timeout'],
                ['from' => 'menu', 'to' => 'di', 'match' => 'invalid'],
            ],
        ];
    }
}
