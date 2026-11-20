<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Extensions\Tests;

use CaptainPbx\CaptainCore\Events\EventManager;
use CaptainPbx\CaptainCore\Events\MemoryAmiEventBus;
use CaptainPbx\CaptainCore\Presence\MemoryPresenceBus;
use CaptainPbx\CaptainCore\Presence\PresenceBus;
use CaptainPbx\Tests\Support\ApiTestCase;

final class FeatureCodePersistTest extends ApiTestCase
{
    public function testAmiFeatureCodeUpdatesFwdAlwaysAndFansOut(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $t = $this->api('POST', '/api/v1/tenants', ['name' => 'Fc', 'slug' => 'fc-co'], [], $csrf);
        $tid = (string) $t['tenant']['id'];
        $csrf = (string) $t['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tid], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $ext = $this->api('POST', '/api/v1/extensions', [
            'number' => '1001',
            'display_name' => 'Alice',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $extId = (string) $ext['extension']['id'];

        $bus = static::getContainer()->get(MemoryAmiEventBus::class);
        $bus->publish('UserEvent', [
            'UserEvent' => 'CaptainFeatureCode',
            'Tenant' => 'fc-co',
            'Code' => 'cfa_set',
            'Exten' => '1001',
            'Dest' => '1002',
        ], '2026-09-21 12:00:00');
        static::getContainer()->get(EventManager::class)->runOnce();

        $got = $this->api('GET', '/api/v1/extensions/' . $extId);
        self::assertSame('1002', $got['extension']['fwd_always'] ?? null);

        $presence = static::getContainer()->get(PresenceBus::class);
        self::assertInstanceOf(MemoryPresenceBus::class, $presence);
        $fanouts = array_values(array_filter(
            $presence->publishedFor($tid),
            static fn (array $p): bool => ($p['topic'] ?? '') === 'extension.features',
        ));
        self::assertNotEmpty($fanouts);
        self::assertSame('1002', $fanouts[0]['fwd_always'] ?? null);
        self::assertFalse((bool) ($fanouts[0]['dnd'] ?? true));

        $bus->publish('UserEvent', [
            'UserEvent' => 'CaptainFeatureCode',
            'Tenant' => 'fc-co',
            'Code' => 'cfa_clear',
            'Exten' => '1001',
        ], '2026-09-21 12:00:01');
        $bus->publish('UserEvent', [
            'UserEvent' => 'CaptainFeatureCode',
            'Tenant' => 'fc-co',
            'Code' => 'dnd_on',
            'Exten' => '1001',
        ], '2026-09-21 12:00:02');
        static::getContainer()->get(EventManager::class)->runOnce();

        $got2 = $this->api('GET', '/api/v1/extensions/' . $extId);
        self::assertSame('', (string) ($got2['extension']['fwd_always'] ?? 'x'));
        self::assertTrue((bool) ($got2['extension']['dnd'] ?? false));

        $presenceUpdates = array_values(array_filter(
            $presence->publishedFor($tid),
            static fn (array $p): bool => ($p['topic'] ?? '') === 'presence.update',
        ));
        self::assertNotEmpty($presenceUpdates);
        $lastPresence = $presenceUpdates[array_key_last($presenceUpdates)] ?? [];
        self::assertSame('dnd', $lastPresence['state'] ?? null);
        self::assertSame(strtoupper($extId), strtoupper((string) ($lastPresence['extension_id'] ?? '')));
    }
}
