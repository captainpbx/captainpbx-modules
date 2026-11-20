<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Directory\Tests;

use CaptainPbx\Tests\Support\ApiTestCase;
use CaptainPbx\CaptainCore\Asterisk\FakeAmiClient;
use CaptainPbx\CaptainCore\Presence\MemoryPresenceBus;
use CaptainPbx\Modules\Directory\Service\CallBlfHotFanout;

final class PresenceHttpTest extends ApiTestCase
{
    public function testPresenceSetTicketAndTenantIsolation(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];

        $a = $this->api('POST', '/api/v1/tenants', ['name' => 'Acme', 'slug' => 'acme'], [], $csrf);
        $csrf = (string) $a['csrf'];
        $b = $this->api('POST', '/api/v1/tenants', ['name' => 'Beta', 'slug' => 'beta'], [], $csrf);
        $csrf = (string) $b['csrf'];
        $tidA = (string) $a['tenant']['id'];
        $tidB = (string) $b['tenant']['id'];

        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tidA], [], $csrf);
        $csrf = (string) json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $e1 = $this->api('POST', '/api/v1/extensions', [
            'number' => '1001',
            'display_name' => 'Alice',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $e1['csrf'];
        $extA = (string) $e1['extension']['id'];
        $passA = (string) $e1['extension']['web_password'];

        $e2 = $this->api('POST', '/api/v1/extensions', [
            'number' => '1002',
            'display_name' => 'Bob',
        ], [], $csrf);
        $csrf = (string) $e2['csrf'];
        $extB = (string) $e2['extension']['id'];

        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tidB], [], $csrf);
        $csrf = (string) json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $eOther = $this->api('POST', '/api/v1/extensions', [
            'number' => '1001',
            'display_name' => 'Other',
        ], [], $csrf);
        $csrf = (string) $eOther['csrf'];
        $passOther = (string) $eOther['extension']['web_password'];

        $this->api('POST', '/api/v1/auth/logout', [], [], $csrf);

        $portal = $this->api('POST', '/api/v1/portal/login', [
            'login' => '1001@acme',
            'password' => $passA,
        ], [], $this->csrfToken('portal'), 'portal');
        self::assertResponseIsSuccessful();
        $csrf = (string) $portal['csrf'];

        $set = $this->api('PUT', '/api/v1/directory/presence/me', [
            'state' => 'away',
            'custom_label' => 'Lunch',
            'note' => 'Back at 1',
        ], [], $csrf, 'portal');
        self::assertResponseIsSuccessful();
        self::assertSame('away', $set['presence']['state'] ?? null);
        self::assertSame('Lunch', $set['presence']['custom_label'] ?? null);
        self::assertSame($extA, strtoupper((string) ($set['presence']['extension_id'] ?? '')));
        $csrf = (string) $set['csrf'];

        /** @var FakeAmiClient $ami */
        $ami = static::getContainer()->get(FakeAmiClient::class);
        $last = $ami->deviceStates[array_key_last($ami->deviceStates)] ?? null;
        self::assertSame('Custom:captain-pres-acme-1001', $last['device'] ?? null);
        self::assertSame('ONHOLD', $last['state'] ?? null);

        $me = $this->api('GET', '/api/v1/directory/presence/me', [], [], null, 'portal');
        self::assertResponseIsSuccessful();
        self::assertSame('away', $me['presence']['state'] ?? null);

        $this->api('POST', '/api/v1/directory/favorites', [
            'refs' => ['extension:' . $extB],
        ], [], $csrf, 'portal');
        $csrf = (string) json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];

        $fav = $this->api('GET', '/api/v1/directory/favorites', [], [], null, 'portal');
        self::assertResponseIsSuccessful();
        self::assertArrayHasKey('presence', $fav['items'][0] ?? []);

        $ticket = $this->api('POST', '/api/v1/portal/events/ticket', [], [], $csrf, 'portal');
        self::assertResponseIsSuccessful();
        self::assertNotEmpty($ticket['ticket'] ?? null);
        self::assertSame('/api/v1/portal/events/ws', $ticket['ws_path'] ?? null);
        $csrf = (string) $ticket['csrf'];

        /** @var MemoryPresenceBus $bus */
        $bus = static::getContainer()->get(MemoryPresenceBus::class);
        $published = $bus->publishedFor($tidA);
        self::assertNotEmpty($published);
        self::assertSame($tidA, $published[array_key_last($published)]['tenant_id'] ?? null);
        self::assertSame([], $bus->publishedFor($tidB));

        $claimed = $bus->takeTicket((string) $ticket['ticket']);
        self::assertNotNull($claimed);
        self::assertSame($tidA, $claimed['tenant_id'] ?? null);
        self::assertContains(strtoupper($extA), array_map('strtoupper', $claimed['extension_ids'] ?? []));
        self::assertContains(strtoupper($extB), array_map('strtoupper', $claimed['extension_ids'] ?? []));
        self::assertNull($bus->takeTicket((string) $ticket['ticket']));

        $beforeBlf = count($bus->publishedFor($tidA));
        $hot = static::getContainer()->get(CallBlfHotFanout::class);
        $hot->handle('DeviceStateChange', [
            'Device' => 'Custom:captain-call-acme-1002',
            'State' => 'INUSE',
        ]);
        $hot->handle('DeviceStateChange', [
            'Device' => 'PJSIP/1002@acme.sip.example.com',
            'State' => 'INUSE',
        ]);
        $hot->handle('DeviceStateChange', [
            'Device' => 'Custom:captain-call-acme-1002',
            'State' => 'INUSE',
        ]);
        $blf = $bus->publishedFor($tidA);
        self::assertCount($beforeBlf + 1, $blf);
        $lastBlf = $blf[array_key_last($blf)] ?? [];
        self::assertSame('busy', $lastBlf['state'] ?? null);
        self::assertSame('inuse', $lastBlf['talk'] ?? null);
        self::assertSame(strtoupper($extB), strtoupper((string) ($lastBlf['extension_id'] ?? '')));

        $hot->handle('DeviceStateChange', [
            'Device' => 'Custom:captain-call-acme-1002',
            'State' => 'NOT_INUSE',
        ]);
        $idle = $bus->publishedFor($tidA);
        self::assertCount($beforeBlf + 2, $idle);
        $lastIdle = $idle[array_key_last($idle)] ?? [];
        self::assertSame('idle', $lastIdle['talk'] ?? null);
        self::assertNotSame('busy', $lastIdle['state'] ?? 'busy');

        $hot->handle('DeviceStateChange', [
            'Device' => 'Custom:captain-call-acme-1002',
            'State' => 'RINGING',
        ]);
        $ringing = $bus->publishedFor($tidA);
        self::assertCount($beforeBlf + 3, $ringing);
        $lastRing = $ringing[array_key_last($ringing)] ?? [];
        self::assertSame('ringing', $lastRing['talk'] ?? null);
        self::assertSame('busy', $lastRing['state'] ?? null);

        $this->api('POST', '/api/v1/auth/logout', [], [], $csrf, 'portal');
        $other = $this->api('POST', '/api/v1/portal/login', [
            'login' => '1001@beta',
            'password' => $passOther,
        ], [], $this->csrfToken('portal'), 'portal');
        self::assertResponseIsSuccessful();
        $batch = $this->api(
            'GET',
            '/api/v1/directory/presence?extension_ids=' . urlencode($extA),
            [],
            [],
            null,
            'portal',
        );
        self::assertResponseIsSuccessful();
        self::assertSame([], $batch['items'] ?? ['x']);
    }
}
