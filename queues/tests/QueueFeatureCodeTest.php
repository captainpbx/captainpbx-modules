<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Queues\Tests;

use CaptainPbx\CaptainCore\Asterisk\ConfigurationManager;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Events\EventManager;
use CaptainPbx\CaptainCore\Events\MemoryAmiEventBus;
use CaptainPbx\CaptainCore\Queue\QueueMembership;
use CaptainPbx\Tests\Support\ApiTestCase;

final class QueueFeatureCodeTest extends ApiTestCase
{
    public function testDialplanCompilesQueueAgentCodes(): void
    {
        [$csrf] = $this->seedTenant('qfc-lab');
        $this->api('POST', '/api/v1/asterisk/apply', [], [], $csrf);
        self::assertResponseIsSuccessful();
        $dir = static::getContainer()->get(ConfigurationManager::class)->outputDirectory();
        $dp = (string) file_get_contents($dir . '/extensions_captain.conf');
        self::assertStringContainsString('exten => _*45.,1,NoOp(CaptainPBX queue_login', $dp);
        self::assertStringContainsString('exten => *45,1,NoOp(CaptainPBX queue_login', $dp);
        self::assertStringContainsString('exten => _*47.,1,NoOp(CaptainPBX queue_pause', $dp);
        self::assertStringContainsString('exten => *47,1,NoOp(CaptainPBX queue_pause', $dp);
        self::assertStringNotContainsString('exten => _*46.', $dp);
        self::assertStringNotContainsString('exten => _*48.', $dp);
        self::assertStringContainsString('Code: queue_login', $dp);
        self::assertStringContainsString('Code: queue_pause', $dp);
        self::assertStringContainsString('Playback(agent-loginok)', $dp);
        self::assertStringContainsString('Playback(agent-loggedoff)', $dp);
        self::assertStringContainsString('Playback(de-activated)', $dp);
        self::assertStringContainsString('Playback(activated)', $dp);
        self::assertStringContainsString('captain-qlogin-', $dp);
        self::assertStringContainsString('captain-qpause-', $dp);
    }

    public function testDynamicMembersAreNotWrittenToQueuesConf(): void
    {
        [$csrf, $tid, $queueId, $extId] = $this->seedQueueWithDynamicAgent('qfc-dyn');
        static::getContainer()->get(QueueMembership::class)->login(
            TenantContext::forTenant($tid),
            $queueId,
            $extId,
        );
        $this->api('POST', '/api/v1/asterisk/apply', [], [], $csrf);
        self::assertResponseIsSuccessful();
        $dir = static::getContainer()->get(ConfigurationManager::class)->outputDirectory();
        $queues = (string) file_get_contents($dir . '/queues_captain.conf');
        self::assertStringNotContainsString('Local/5101@', $queues);
    }

    public function testPhoneLoginPauseUnpauseLogout(): void
    {
        [$csrf, $tid, $queueId, $extId] = $this->seedQueueWithDynamicAgent('qfc-act');
        $bus = static::getContainer()->get(MemoryAmiEventBus::class);

        $bus->publish('UserEvent', [
            'UserEvent' => 'CaptainFeatureCode',
            'Code' => 'queue_login',
            'Exten' => '5101',
            'Dest' => '0',
            'Tenant' => 'qfc-act',
        ], '2026-09-21 12:00:00');
        static::getContainer()->get(EventManager::class)->runOnce();

        $member = $this->memberRow($tid, $queueId, $extId);
        self::assertSame(1, (int) ($member['logged_in'] ?? 0));

        $bus->publish('UserEvent', [
            'UserEvent' => 'CaptainFeatureCode',
            'Code' => 'queue_pause',
            'Exten' => '5101',
            'Dest' => '0',
            'Tenant' => 'qfc-act',
        ], '2026-09-21 12:00:01');
        static::getContainer()->get(EventManager::class)->runOnce();
        $member = $this->memberRow($tid, $queueId, $extId);
        self::assertSame(1, (int) ($member['paused'] ?? 0));
        self::assertSame('break', (string) ($member['paused_reason'] ?? ''));

        $bus->publish('UserEvent', [
            'UserEvent' => 'CaptainFeatureCode',
            'Code' => 'queue_unpause',
            'Exten' => '5101',
            'Dest' => '610',
            'Tenant' => 'qfc-act',
        ], '2026-09-21 12:00:02');
        static::getContainer()->get(EventManager::class)->runOnce();
        $member = $this->memberRow($tid, $queueId, $extId);
        self::assertSame(0, (int) ($member['paused'] ?? 1));

        $bus->publish('UserEvent', [
            'UserEvent' => 'CaptainFeatureCode',
            'Code' => 'queue_logout',
            'Exten' => '5101',
            'Dest' => '0',
            'Tenant' => 'qfc-act',
        ], '2026-09-21 12:00:03');
        static::getContainer()->get(EventManager::class)->runOnce();
        $member = $this->memberRow($tid, $queueId, $extId);
        self::assertSame(0, (int) ($member['logged_in'] ?? 1));

        $bus->publish('UserEvent', [
            'UserEvent' => 'CaptainFeatureCode',
            'Code' => 'queue_login',
            'Exten' => '5101',
            'Dest' => '0',
            'Tenant' => 'qfc-act',
        ], '2026-09-21 12:00:04');
        static::getContainer()->get(EventManager::class)->runOnce();
        $member = $this->memberRow($tid, $queueId, $extId);
        self::assertSame(1, (int) ($member['logged_in'] ?? 0));

        $bus->publish('UserEvent', [
            'UserEvent' => 'CaptainFeatureCode',
            'Code' => 'queue_login',
            'Exten' => '5101',
            'Dest' => '0',
            'Tenant' => 'qfc-act',
        ], '2026-09-21 12:00:05');
        static::getContainer()->get(EventManager::class)->runOnce();
        $member = $this->memberRow($tid, $queueId, $extId);
        self::assertSame(0, (int) ($member['logged_in'] ?? 1));

        $bus->publish('UserEvent', [
            'UserEvent' => 'CaptainFeatureCode',
            'Code' => 'queue_pause',
            'Exten' => '5101',
            'Dest' => '0',
            'Tenant' => 'qfc-act',
        ], '2026-09-21 12:00:06');
        static::getContainer()->get(EventManager::class)->runOnce();
        $member = $this->memberRow($tid, $queueId, $extId);
        self::assertSame(1, (int) ($member['paused'] ?? 0));

        $bus->publish('UserEvent', [
            'UserEvent' => 'CaptainFeatureCode',
            'Code' => 'queue_pause',
            'Exten' => '5101',
            'Dest' => '0',
            'Tenant' => 'qfc-act',
        ], '2026-09-21 12:00:07');
        static::getContainer()->get(EventManager::class)->runOnce();
        $member = $this->memberRow($tid, $queueId, $extId);
        self::assertSame(0, (int) ($member['paused'] ?? 1));

        unset($csrf);
        self::assertInstanceOf(QueueMembership::class, static::getContainer()->get(QueueMembership::class));
    }

    /** @return array{0: string, 1: string, 2: string, 3: string} */
    private function seedQueueWithDynamicAgent(string $slug): array
    {
        [$csrf, $tid] = $this->seedTenant($slug);
        $ext = $this->api('POST', '/api/v1/extensions', [
            'number' => '5101',
            'display_name' => 'Agent',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) ($ext['csrf'] ?? $csrf);
        $extId = (string) ($ext['extension']['id'] ?? '');
        $created = $this->api('POST', '/api/v1/queues', [
            'name' => 'Support',
            'number' => '610',
            'members' => [
                [
                    'extension_id' => $extId,
                    'mode' => 'dynamic',
                    'desk' => 'agent',
                    'penalty' => 0,
                ],
            ],
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $queueId = (string) ($created['queue']['id'] ?? '');
        $csrf = (string) ($created['csrf'] ?? $csrf);

        return [$csrf, $tid, $queueId, $extId];
    }

    /** @return array{0: string, 1: string} */
    private function seedTenant(string $slug): array
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) ($login['csrf'] ?? $this->csrfToken());
        $tenant = $this->api('POST', '/api/v1/tenants', ['name' => $slug . ' Co', 'slug' => $slug], [], $csrf);
        $tid = (string) $tenant['tenant']['id'];
        $csrf = (string) $tenant['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tid], [], $csrf);
        $csrf = (string) json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];

        return [$csrf, $tid];
    }

    /** @return array<string, mixed> */
    private function memberRow(string $tid, string $queueId, string $extId): array
    {
        $rows = static::getContainer()->get(RecordsFactory::class)
            ->tenant('queue_members', TenantContext::forTenant($tid))
            ->where(['queue_id' => $queueId, 'extension_id' => $extId]);

        return $rows[0] ?? [];
    }
}
