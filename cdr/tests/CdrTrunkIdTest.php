<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CDR\Tests;

use CaptainPbx\CaptainCore\Asterisk\EndpointName;
use CaptainPbx\CaptainCore\Events\CelRow;
use CaptainPbx\CaptainCore\Events\EventManager;
use CaptainPbx\CaptainCore\Events\InMemoryCelSource;
use CaptainPbx\Tests\Support\ApiTestCase;

final class CdrTrunkIdTest extends ApiTestCase
{
    public function testHangupWritesThisTenantTrunkId(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $tenant = $this->api('POST', '/api/v1/tenants', ['name' => 'Trunk Cdr', 'slug' => 'trunkcdr'], [], $csrf);
        $tid = (string) $tenant['tenant']['id'];
        $csrf = (string) $tenant['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tid], [], $csrf);
        $csrf = $this->csrfToken();

        $trunk = $this->api('POST', '/api/v1/trunks', [
            'name' => 'Primary carrier',
            'host' => 'sip.example.test',
            'auth_mode' => 'outbound',
            'username' => 'acct-100',
            'secret' => 'correct-horse-secret',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $trunkId = (string) $trunk['trunk']['id'];
        $endpoint = EndpointName::trunk('trunkcdr', $trunkId);
        $channel = 'PJSIP/' . $endpoint . '-00abcdef';

        $cel = static::getContainer()->get(InMemoryCelSource::class);
        $cel->push($this->cel(1, 'CHAN_START', 't1', 't1', '15551234567', '18005551212', $channel, $tid, '2026-09-18 12:00:00', [
            'Userfield' => 'sip=trunkcdr.sip.example.com;dir=inbound;did=18005551212',
            'Context' => 'tenant-trunkcdr-from-pstn',
        ]));
        $cel->push($this->cel(2, 'ANSWER', 't1', 't1', '15551234567', '18005551212', $channel, $tid, '2026-09-18 12:00:04'));
        $cel->push($this->cel(3, 'HANGUP', 't1', 't1', '15551234567', '18005551212', $channel, $tid, '2026-09-18 12:00:34'));
        static::getContainer()->get(EventManager::class)->runOnce();

        $list = $this->api('GET', '/api/v1/cdr/calls');
        self::assertSame(1, $list['total']);
        $call = $list['items'][0];
        self::assertSame($trunkId, $call['trunk_id'] ?? null);
        self::assertSame('Primary carrier', $call['trunk_name'] ?? null);
    }

    /**
     * @param array<string, mixed> $raw
     */
    private function cel(
        int $id,
        string $type,
        string $uniqueid,
        string $linkedid,
        string $cid,
        string $exten,
        string $channel,
        string $tid,
        string $when,
        array $raw = [],
    ): CelRow {
        return new CelRow($id, $type, $uniqueid, $linkedid, $cid, $exten, $channel, $tid, $when, $raw);
    }
}
