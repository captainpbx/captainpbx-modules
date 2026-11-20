<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CDR\Tests;

use CaptainPbx\Modules\CDR\Service\CdrUserfield;
use CaptainPbx\CaptainCore\Events\CelRow;
use CaptainPbx\CaptainCore\Events\EventManager;
use CaptainPbx\CaptainCore\Events\InMemoryCelSource;
use CaptainPbx\Tests\Support\ApiTestCase;

final class CdrEnrichmentTest extends ApiTestCase
{
    public function testUserfieldParserAcceptsLegacyAndKeyed(): void
    {
        self::assertSame('internal', CdrUserfield::inferDirectionFromContext('tenant-rpt-from-internal'));
        self::assertSame('inbound', CdrUserfield::inferDirectionFromContext('tenant-rpt-inbound'));
        self::assertSame('outbound', CdrUserfield::inferDirectionFromContext('tenant-rpt-outbound'));
        self::assertSame('unknown', CdrUserfield::inferDirectionFromContext(''));
        self::assertSame('acme.sip.example.com', CdrUserfield::parse('acme.sip.example.com')['sip']);
        $p = CdrUserfield::parse('sip=acme.sip.example.com;dir=inbound;did=+18005551212;rec=1');
        self::assertSame('inbound', $p['dir']);
        self::assertSame('+18005551212', $p['did']);
        self::assertTrue($p['rec']);
        self::assertSame('2026/09/c1.wav', CdrUserfield::recordingRelative('c1', '2026-09-08 12:00:00'));
    }

    public function testIngestStampsDirectionDidRingsecAndRecording(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $t = $this->api('POST', '/api/v1/tenants', ['name' => 'Enrich', 'slug' => 'enrich'], [], $csrf);
        $tid = (string) $t['tenant']['id'];
        $csrf = (string) $t['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tid], [], $csrf);

        $uf = 'sip=enrich.sip.example.com;dir=inbound;did=18005551212;rec=1';
        $source = static::getContainer()->get(InMemoryCelSource::class);
        $source->push(new CelRow(100, 'CHAN_START', 'u1', 'c1', '15551234567', '18005551212', 'PJSIP/trunk', $tid, '2026-09-08 12:00:00', [
            'Userfield' => $uf,
            'Context' => 'tenant-enrich-inbound',
        ]));
        $source->push(new CelRow(101, 'ANSWER', 'u1', 'c1', '15551234567', '18005551212', 'PJSIP/trunk', $tid, '2026-09-08 12:00:04', [
            'Userfield' => $uf,
        ]));
        $source->push(new CelRow(102, 'HANGUP', 'u1', 'c1', '15551234567', '18005551212', 'PJSIP/trunk', $tid, '2026-09-08 12:00:54', [
            'Userfield' => $uf,
            'HangupCause' => '16',
        ]));
        static::getContainer()->get(EventManager::class)->runOnce();

        $list = $this->api('GET', '/api/v1/cdr/calls');
        self::assertSame(1, $list['total']);
        $call = $list['items'][0];
        self::assertSame('inbound', $call['direction']);
        self::assertSame('18005551212', $call['did']);
        self::assertSame('ANSWERED', $call['disposition']);
        self::assertSame(4, $call['ringsec']);
        self::assertSame(50, $call['billsec']);
        self::assertNotNull($call['recording']);
        self::assertSame('2026/09/c1.wav', $call['recording']['relative']);

        $summary = $this->api('GET', '/api/v1/cdr/summary');
        self::assertSame(1, $summary['summary']['incoming']);
        self::assertSame(1, $summary['summary']['answered']);

        $flow = $this->api('GET', '/api/v1/cdr/calls/' . $call['id'] . '/flow');
        self::assertGreaterThanOrEqual(3, count($flow['steps']));
        self::assertSame('call.started', $flow['steps'][0]['type']);
        self::assertSame('Entered · 18005551212 from 15551234567', $flow['steps'][0]['label']);
        self::assertSame('CHAN_START', $flow['steps'][0]['cel_name']);

        $csv = $this->client->request('GET', '/api/v1/cdr/export?format=csv');
        self::assertResponseIsSuccessful();
        $body = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('direction', $body);
        self::assertStringContainsString('inbound', $body);
    }

    public function testIngestInfersDirectionFromContextWhenUserfieldEmpty(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $t = $this->api('POST', '/api/v1/tenants', ['name' => 'CtxDir', 'slug' => 'ctxdir'], [], $csrf);
        $tid = (string) $t['tenant']['id'];
        $csrf = (string) $t['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tid], [], $csrf);

        $source = static::getContainer()->get(InMemoryCelSource::class);
        $source->push(new CelRow(200, 'CHAN_START', 'u2', 'c2', '1001', '1002', 'PJSIP/ctx-1001', $tid, '2026-09-08 13:00:00', [
            'Context' => 'tenant-ctxdir-from-internal',
        ]));
        $source->push(new CelRow(201, 'HANGUP', 'u2', 'c2', '1001', '1002', 'PJSIP/ctx-1001', $tid, '2026-09-08 13:00:08', [
            'Context' => 'tenant-ctxdir-from-internal',
        ]));
        static::getContainer()->get(EventManager::class)->runOnce();

        $list = $this->api('GET', '/api/v1/cdr/calls');
        self::assertSame(1, $list['total']);
        self::assertSame('internal', $list['items'][0]['direction']);
        $summary = $this->api('GET', '/api/v1/cdr/summary');
        self::assertSame(1, $summary['summary']['internal']);
    }

    public function testHangupFirstCalleeEventIsCorrectedByLaterCallerEvent(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $t = $this->api('POST', '/api/v1/tenants', ['name' => 'Fixup', 'slug' => 'fixup'], [], $csrf);
        $tid = (string) $t['tenant']['id'];
        $csrf = (string) $t['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tid], [], $csrf);

        $source = static::getContainer()->get(InMemoryCelSource::class);
        $source->push(new CelRow(300, 'HANGUP', 'u3', 'c3', '1002', '1002', 'PJSIP/1002@fixup.sip.example.com-00000001', $tid, '2026-09-10 14:00:10', [
            'Context' => 'tenant-fixup-extensions',
        ]));
        $source->push(new CelRow(301, 'STREAM_BEGIN', 'u4', 'c3', '1001', '1002', 'PJSIP/1001-2@fixup.sip.example.com-00000000', $tid, '2026-09-10 14:00:11', [
            'Context' => 'tenant-fixup-from-internal',
            'Userfield' => 'sip=fixup.sip.example.com;dir=internal',
        ]));
        static::getContainer()->get(EventManager::class)->runOnce();

        $list = $this->api('GET', '/api/v1/cdr/calls');
        self::assertSame(1, $list['total']);
        self::assertSame('1001', $list['items'][0]['source']);
        self::assertSame('1002', $list['items'][0]['destination']);
        self::assertNotNull($list['items'][0]['start_at']);
        self::assertSame('internal', $list['items'][0]['direction']);
    }
}
