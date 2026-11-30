<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Recordings\Tests;

use CaptainPbx\Tests\Support\ApiTestCase;

final class RecordingsHttpTest extends ApiTestCase
{
    public function testReportPlaySettingsAndPortalOwnOnly(): void
    {
        $dir = sys_get_temp_dir() . '/captain-rec-test-' . getmypid();
        @mkdir($dir, 0750, true);
        putenv('CAPTAIN_DATADIR=' . $dir);
        $_ENV['CAPTAIN_DATADIR'] = $dir;

        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) ($login['csrf'] ?? $this->csrfToken());
        $tenant = $this->api('POST', '/api/v1/tenants', ['name' => 'Rec Lab', 'slug' => 'rec-lab'], [], $csrf);
        $csrf = (string) $tenant['csrf'];
        $tenantId = (string) $tenant['tenant']['id'];
        $selected = $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tenantId], [], $csrf);
        $csrf = (string) $selected['csrf'];

        $recDir = $dir . '/tenants/' . $tenantId . '/recordings/2026/09';
        @mkdir($recDir, 0777, true);
        file_put_contents($recDir . '/1730000000.1.wav', str_repeat('R', 2048));
        file_put_contents($recDir . '/tiny.wav', 'RIFF');

        $before = $this->api('GET', '/api/v1/recordings');
        self::assertResponseIsSuccessful();
        self::assertSame([], $before['items'] ?? ['x']);
        self::assertTrue(is_file($recDir . '/tiny.wav'));

        $index = $this->api('POST', '/api/v1/recordings/index', [], [], $csrf);
        self::assertResponseIsSuccessful();
        self::assertGreaterThan(0, (int) ($index['indexed'] ?? 0));
        $csrf = (string) ($index['csrf'] ?? $csrf);

        $list = $this->api('GET', '/api/v1/recordings');
        self::assertResponseIsSuccessful();
        self::assertNotEmpty($list['items'] ?? []);
        $ids = array_column($list['items'], 'linkedid');
        self::assertContains('1730000000.1', $ids);
        self::assertNotContains('tiny', $ids);
        $ready = null;
        foreach (($list['items'] ?? []) as $item) {
            if (($item['linkedid'] ?? '') === '1730000000.1') {
                $ready = $item;
                break;
            }
        }
        self::assertIsArray($ready);
        self::assertFalse((bool) ($ready['playable'] ?? true));
        self::assertNull($ready['stream_url'] ?? null);

        $summary = $this->api('GET', '/api/v1/recordings/summary');
        self::assertResponseIsSuccessful();
        self::assertGreaterThan(0, (int) ($summary['storage']['ready'] ?? 0));
        self::assertGreaterThan(0, (int) ($summary['storage']['bytes_ready'] ?? 0));
        self::assertSame(1, (int) ($summary['storage']['discarded'] ?? -1));

        $discarded = $this->api('GET', '/api/v1/recordings/files?status=discarded');
        self::assertResponseIsSuccessful();
        self::assertContains('tiny', array_column($discarded['items'] ?? [], 'linkedid'));
        self::assertFalse(is_file($recDir . '/tiny.wav'));

        $settings = $this->api('PUT', '/api/v1/recordings/settings', [
            'discard_empty' => false,
            'min_bytes' => 1024,
            'retain_count' => 2,
            'retain_unit' => 'weeks',
            'archive_tar' => false,
            'tar_keep' => 12,
            'notice' => 'tone',
        ], [], $csrf);
        self::assertResponseIsSuccessful();
        self::assertFalse((bool) ($settings['settings']['discard_empty'] ?? true));
        self::assertSame('weeks', $settings['settings']['retain_unit'] ?? null);
        self::assertSame(14, (int) ($settings['settings']['retain_days'] ?? 0));
        self::assertFalse((bool) ($settings['settings']['split_channels'] ?? true));
        self::assertFalse((bool) ($settings['settings']['archive_tar'] ?? true));
        $csrf = (string) ($settings['csrf'] ?? $csrf);

        file_put_contents($recDir . '/small.wav', 'RIFF');
        $reindex = $this->api('POST', '/api/v1/recordings/index', [], [], $csrf);
        self::assertResponseIsSuccessful();
        $csrf = (string) ($reindex['csrf'] ?? $csrf);
        $empty = $this->api('GET', '/api/v1/recordings/files?status=empty');
        self::assertResponseIsSuccessful();
        self::assertContains('small', array_column($empty['items'] ?? [], 'linkedid'));
        self::assertTrue(is_file($recDir . '/small.wav'));

        $cloud = $this->api('PUT', '/api/v1/recordings/cloud', [
            'enabled' => true,
            'provider' => 's3_compatible',
            'endpoint' => 'https://s3.example',
            'bucket' => 'captain',
            'prefix' => 'rec/',
        ], [], $csrf);
        self::assertResponseIsSuccessful();
        self::assertTrue((bool) ($cloud['cloud']['enabled'] ?? false));
        self::assertSame('needs_credentials', $cloud['cloud']['sync_status'] ?? null);
        $csrf = (string) ($cloud['csrf'] ?? $csrf);

        $this->client->request('GET', '/api/v1/recordings/1730000000.1');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('audio', (string) $this->client->getResponse()->headers->get('Content-Type'));

        $e1 = $this->api('POST', '/api/v1/extensions', [
            'number' => '1001',
            'display_name' => 'Harsha',
            'role' => 'tenant_admin',
        ], [], $csrf);
        $pass = (string) $e1['extension']['web_password'];
        $this->api('POST', '/api/v1/auth/logout', [], [], (string) ($e1['csrf'] ?? $csrf));
        $this->api('POST', '/api/v1/portal/login', [
            'login' => '1001@rec-lab',
            'password' => $pass,
        ], [], $this->csrfToken('portal'), 'portal');
        self::assertResponseIsSuccessful();
        $portalList = $this->api('GET', '/api/v1/recordings', [], [], null, 'portal');
        self::assertResponseIsSuccessful();
        self::assertSame([], $portalList['items'] ?? null);
        $this->api('GET', '/api/v1/recordings/settings', [], [], null, 'portal');
        self::assertSame(403, $this->client->getResponse()->getStatusCode());
        $this->client->request('GET', '/api/v1/recordings/1730000000.1', [], [], [
            'HTTP_X_CAPTAIN_SURFACE' => 'portal',
        ]);
        self::assertContains($this->client->getResponse()->getStatusCode(), [403, 404]);
    }
}
