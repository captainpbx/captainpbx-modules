<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Tests;

use CaptainPbx\Modules\CaptainImport\Service\CoverageRegistry;
use CaptainPbx\Modules\CaptainImport\Service\ImportPlanService;
use CaptainPbx\Modules\CaptainImport\Source\ModuleJsonStager;
use PHPUnit\Framework\TestCase;

final class ImportPlanTest extends TestCase
{
    public function testEveryModuleGetsAnHonestStatus(): void
    {
        $plan = ImportPlanService::build(
            [
                'modules' => ['Core', 'Ringgroups', 'Dynroute', 'Fax', 'Firewall', 'Acmewidget', 'Queues'],
                'classes' => ['vm' => 12, 'cdr_db' => 1, 'custom_tree' => 4, 'custom_conf' => 1],
                'media_counts' => ['sound' => 3, 'moh_customer' => 0],
            ],
            [
                'tables' => ['core_users' => 20, 'ringgroups' => 2, 'queues_config' => 0],
                'module_rows' => ['core' => 25, 'ringgroups' => 2],
                'dropped' => [
                    'core' => ['settings' => 40, 'Dahdichannels' => 2],
                    'dynroute' => ['entries' => 4],
                    'fax' => ['settings' => 0, 'fax_details' => 0],
                    'firewall' => ['rfw' => 9],
                    'acmewidget' => ['data' => 7],
                    'queues' => ['kvstore' => 3],
                ],
            ],
        );
        $by = array_column($plan['modules'], null, 'id');

        self::assertSame('partial', $by['core']['status']);
        self::assertSame(['Dahdichannels' => 2], $by['core']['left_behind']);
        self::assertSame(40, $by['core']['options_left']);
        self::assertSame('imported', $by['ringgroups']['status']);
        self::assertSame('imported', $by['queues']['status'], 'dropped options alone do not make a module partial');
        self::assertSame('not_supported', $by['dynroute']['status']);
        self::assertSame(['entries' => 4], $by['dynroute']['left_behind']);
        self::assertSame('empty', $by['fax']['status'], 'installed but nothing set up');
        self::assertSame('not_needed', $by['firewall']['status']);
        self::assertSame('not_supported', $by['acmewidget']['status']);
        self::assertFalse($by['acmewidget']['known']);
        self::assertSame('partial', $plan['modules'][0]['status'], 'gaps are listed first');
        self::assertSame(7, array_sum($plan['summary']));

        $areas = array_column($plan['areas'], null, 'key');
        self::assertSame(20, $areas['extensions']['count']);
        self::assertSame('desks', $areas['extensions']['step']);
        self::assertArrayNotHasKey('queues', $areas, 'areas with nothing in them are not listed');
        self::assertSame(12, $areas['voicemail_files']['count']);
        self::assertArrayHasKey('call_history', $areas);
        self::assertSame(['files' => 4, 'dialplan' => 1], $plan['custom']);
    }

    public function testOlderStagingWithKeyNamesOnlyStillShowsGaps(): void
    {
        $plan = ImportPlanService::build(['modules' => ['Dynroute', 'Core']], ['skipped_keys' => ['dynroute' => ['entries'], 'core' => ['settings']]]);
        $by = array_column($plan['modules'], null, 'id');
        self::assertFalse($plan['detail']);
        self::assertSame(['entries' => null], $by['dynroute']['left_behind']);
        self::assertSame('not_supported', $by['dynroute']['status']);
        self::assertSame('imported', $by['core']['status']);
    }

    public function testSizesCountRowsAndValues(): void
    {
        self::assertSame(0, ModuleJsonStager::size(null));
        self::assertSame(0, ModuleJsonStager::size([]));
        self::assertSame(2, ModuleJsonStager::size([['a' => 1], ['b' => 2], []]));
        self::assertSame(2, ModuleJsonStager::size(['x' => 'on', 'y' => '', 'z' => '5']));
        self::assertSame(1, ModuleJsonStager::size('yes'));
        self::assertTrue(CoverageRegistry::isOptionKey('KVSettings'));
        self::assertFalse(CoverageRegistry::isOptionKey('entries'));
    }
}
