<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CDR\Tests;

use CaptainPbx\CaptainCore\Events\CelRow;
use CaptainPbx\CaptainCore\Events\EventManager;
use CaptainPbx\CaptainCore\Events\InMemoryCelSource;
use CaptainPbx\Tests\Support\ApiTestCase;

final class CdrReportTest extends ApiTestCase
{
    public function testReportsAreTenantScopedAndNeverMentionAsteriskcdrdb(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $t = $this->api('POST', '/api/v1/tenants', ['name' => 'Demo', 'slug' => 'rpt'], [], $csrf);
        $tid = (string) $t['tenant']['id'];
        $csrf = (string) $t['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tid], [], $csrf);

        $source = static::getContainer()->get(InMemoryCelSource::class);
        $uf = 'sip=rpt.sip.example.com;dir=internal';
        $ctx = 'tenant-rpt-from-internal';
        $source->push(new CelRow(10, 'CHAN_START', 'c1', 'c1', '1001', '1002', 'PJSIP/rpt-1001', $tid, '2026-08-28 12:00:00', [
            'Userfield' => $uf,
            'Context' => $ctx,
        ]));
        $source->push(new CelRow(11, 'ANSWER', 'c1', 'c1', '1001', '1002', 'PJSIP/rpt-1001', $tid, '2026-08-28 12:00:01', [
            'Userfield' => $uf,
            'Context' => $ctx,
        ]));
        $source->push(new CelRow(12, 'HANGUP', 'c1', 'c1', '1001', '1002', 'PJSIP/rpt-1001', $tid, '2026-08-28 12:00:11', [
            'Userfield' => $uf,
            'Context' => $ctx,
        ]));
        static::getContainer()->get(EventManager::class)->runOnce();

        $records = $this->api('GET', '/api/v1/cdr');
        self::assertNotEmpty($records['records']);
        self::assertSame('ANSWERED', $records['records'][0]['disposition']);
        self::assertSame('internal', $records['records'][0]['direction']);

        $summary = $this->api('GET', '/api/v1/cdr/summary');
        self::assertSame(1, $summary['summary']['internal']);
        self::assertSame(1, $summary['summary']['answered']);
        self::assertSame(1, $summary['summary']['calls']);

        $reports = $this->api('GET', '/api/v1/cdr/reports');
        self::assertSame(1, $reports['reports']['duration']['answered']);
        self::assertSame(1, $reports['reports']['summary']['internal']);
        self::assertArrayHasKey('volume_by_day', $reports['reports']);
        self::assertSame(1, $reports['reports']['volume_by_day']['2026-08-28']['answered'] ?? 0);
        self::assertArrayHasKey('by_extension', $reports['reports']);
        self::assertSame(1, $reports['reports']['by_extension']['1001']['answered'] ?? 0);
        self::assertSame(1, $reports['reports']['by_destination']['1002']['answered'] ?? 0);
        self::assertArrayHasKey('disposition_mix', $reports['reports']);
        self::assertSame(1, $reports['reports']['disposition_mix']['ANSWERED'] ?? 0);

        $php = '';
        foreach (glob(dirname(__DIR__, 2) . '/modules/cdr/backend/service/*.php') ?: [] as $file) {
            $php .= (string) file_get_contents($file);
        }
        foreach (glob(dirname(__DIR__, 2) . '/modules/cdr/backend/events/*.php') ?: [] as $file) {
            $php .= (string) file_get_contents($file);
        }
        foreach (glob(dirname(__DIR__, 2) . '/modules/cdr/backend/http/*.php') ?: [] as $file) {
            $php .= (string) file_get_contents($file);
        }
        self::assertStringNotContainsString('asteriskcdrdb', $php);
    }

    public function testChartsRespectDateFilter(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $t = $this->api('POST', '/api/v1/tenants', ['name' => 'ChartCo', 'slug' => 'chart-co'], [], $csrf);
        $tid = (string) $t['tenant']['id'];
        $csrf = (string) $t['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tid], [], $csrf);

        $source = static::getContainer()->get(InMemoryCelSource::class);
        $uf = 'sip=chart-co.sip.example.com;dir=internal';
        $ctx = 'tenant-chart-co-from-internal';
        foreach ([
            ['2026-09-01 10:00:00', 100],
            ['2026-09-08 11:00:00', 110],
        ] as [$when, $id]) {
            $source->push(new CelRow($id, 'CHAN_START', 'c' . $id, 'c' . $id, '1001', '1002', 'PJSIP/chart-1001', $tid, $when, [
                'Userfield' => $uf,
                'Context' => $ctx,
            ]));
            $source->push(new CelRow($id + 1, 'ANSWER', 'c' . $id, 'c' . $id, '1001', '1002', 'PJSIP/chart-1001', $tid, $when, [
                'Userfield' => $uf,
                'Context' => $ctx,
            ]));
            $source->push(new CelRow($id + 2, 'HANGUP', 'c' . $id, 'c' . $id, '1001', '1002', 'PJSIP/chart-1001', $tid, $when, [
                'Userfield' => $uf,
                'Context' => $ctx,
            ]));
        }
        static::getContainer()->get(EventManager::class)->runOnce();

        $wide = $this->api('GET', '/api/v1/cdr/charts?from=2026-09-01%2000:00:00.000000&to=2026-09-10%2023:59:59.000000');
        self::assertResponseIsSuccessful();
        $wideCalls = array_sum(array_column($wide['charts']['volume'], 'calls'));
        self::assertSame(2, $wideCalls);

        $narrow = $this->api('GET', '/api/v1/cdr/charts?from=2026-09-07%2000:00:00.000000&to=2026-09-09%2023:59:59.000000');
        self::assertResponseIsSuccessful();
        $narrowCalls = array_sum(array_column($narrow['charts']['volume'], 'calls'));
        self::assertSame(1, $narrowCalls);
        self::assertSame('day', $narrow['charts']['grain']);
        self::assertGreaterThanOrEqual(2, count($narrow['charts']['volume']));
    }

}
