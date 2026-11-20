<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CDR\Tests;

use CaptainPbx\CaptainCore\Events\CelRow;
use CaptainPbx\CaptainCore\Events\EventManager;
use CaptainPbx\CaptainCore\Events\InMemoryCelSource;
use CaptainPbx\Tests\Support\ApiTestCase;

final class CdrPaginationTest extends ApiTestCase
{
    public function testCallsAreServerPaginated(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $t = $this->api('POST', '/api/v1/tenants', ['name' => 'Page', 'slug' => 'pagecdr'], [], $csrf);
        $tid = (string) $t['tenant']['id'];
        $csrf = (string) $t['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tid], [], $csrf);

        $source = static::getContainer()->get(InMemoryCelSource::class);
        for ($i = 1; $i <= 30; $i++) {
            $linked = 'c' . $i;
            $uf = 'sip=pagecdr.sip.example.com;dir=inbound;did=1800555' . str_pad((string) $i, 4, '0', STR_PAD_LEFT);
            $ts = sprintf('2026-09-08 12:%02d:00', $i % 60);
            $source->push(new CelRow(1000 + $i, 'CHAN_START', 'u' . $i, $linked, '1555000' . $i, '1001', 'PJSIP/t', $tid, $ts, [
                'Userfield' => $uf,
            ]));
            $source->push(new CelRow(2000 + $i, 'HANGUP', 'u' . $i, $linked, '1555000' . $i, '1001', 'PJSIP/t', $tid, $ts, [
                'Userfield' => $uf,
            ]));
        }
        static::getContainer()->get(EventManager::class)->runOnce();

        $page1 = $this->api('GET', '/api/v1/cdr/calls?per_page=10&page=1');
        self::assertTrue((bool) $page1['has_more']);
        self::assertSame(10, $page1['per_page']);
        self::assertSame(1, $page1['page']);
        self::assertCount(10, $page1['items']);
        self::assertNull($page1['total']);

        $counted = $this->api('GET', '/api/v1/cdr/calls?per_page=10&page=1&include_total=1');
        self::assertSame(30, $counted['total']);
        self::assertSame(3, $counted['page_count']);

        $page3 = $this->api('GET', '/api/v1/cdr/calls?per_page=10&page=3');
        self::assertSame(3, $page3['page']);
        self::assertCount(10, $page3['items']);
        self::assertFalse((bool) $page3['has_more']);
        self::assertNotSame($page1['items'][0]['id'], $page3['items'][0]['id']);

        $summary = $this->api('GET', '/api/v1/cdr/summary');
        self::assertSame(30, $summary['summary']['calls']);
        self::assertSame(30, $summary['summary']['incoming']);

        $newest = $this->api('GET', '/api/v1/cdr/calls?per_page=5&sort=start&dir=desc');
        $oldest = $this->api('GET', '/api/v1/cdr/calls?per_page=5&sort=start&dir=asc');
        self::assertNotSame($newest['items'][0]['id'], $oldest['items'][0]['id']);
        self::assertGreaterThan($oldest['items'][0]['start_at'], $newest['items'][0]['start_at']);
        $ignored = $this->api('GET', '/api/v1/cdr/calls?per_page=5&sort=start_at%3Bdrop&dir=down');
        self::assertSame($newest['items'][0]['id'], $ignored['items'][0]['id']);
    }
}
