<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Asterisk\Tests;

use CaptainPbx\Modules\Asterisk\Repository\SettingsRepository;
use CaptainPbx\Modules\Asterisk\Service\AsteriskService;
use CaptainPbx\Tests\Support\ApiTestCase;
use CaptainPbx\CaptainCore\Security\SecretBox;

final class AsteriskHttpTest extends ApiTestCase
{
    public function testSeedAmiStoresSecretOnceAndNeverEchoes(): void
    {
        $path = sys_get_temp_dir() . '/captain-ami-' . bin2hex(random_bytes(4));
        file_put_contents($path, "installAmiSecretValue\n");
        try {
            $service = static::getContainer()->get(AsteriskService::class);
            self::assertTrue($service->seedPlatformAmiFromFile($path));
            self::assertFalse($service->seedPlatformAmiFromFile($path));
            $row = static::getContainer()->get(SettingsRepository::class)->current();
            self::assertIsArray($row);
            self::assertNotSame('', (string) ($row['ami_secret_enc'] ?? ''));
            self::assertSame(
                'installAmiSecretValue',
                static::getContainer()->get(SecretBox::class)->decrypt((string) $row['ami_secret_enc']),
            );
            self::assertStringNotContainsString('installAmiSecretValue', (string) ($row['ami_secret_enc'] ?? ''));
        } finally {
            @unlink($path);
        }
    }

    public function testDashboardNeverAcceptsOrEchoesAmiSecret(): void
    {
        $path = sys_get_temp_dir() . '/captain-ami-' . bin2hex(random_bytes(4));
        file_put_contents($path, "installOnlySecret99\n");
        try {
            static::getContainer()->get(AsteriskService::class)->seedPlatformAmiFromFile($path);

            $this->createPlatformAdmin();
            $login = $this->login('admin', 'correct-horse-battery');
            $saved = $this->api('PUT', '/api/v1/asterisk/settings', [
                'ami_host' => '127.0.0.1',
                'ami_port' => 5038,
                'ami_username' => 'captain',
                'ami_secret' => 'attacker-try-rotate',
            ], [], (string) $login['csrf']);
            self::assertResponseIsSuccessful();
            self::assertTrue($saved['settings']['ami_secret_set']);
            self::assertArrayNotHasKey('ami_secret', $saved['settings']);
            self::assertArrayNotHasKey('ami_secret_enc', $saved['settings']);
            $body = (string) $this->client->getResponse()->getContent();
            self::assertStringNotContainsString('attacker-try-rotate', $body);
            self::assertStringNotContainsString('installOnlySecret99', $body);

            $row = static::getContainer()->get(SettingsRepository::class)->current();
            self::assertSame(
                'installOnlySecret99',
                static::getContainer()->get(SecretBox::class)->decrypt((string) ($row['ami_secret_enc'] ?? '')),
            );

            $health = $this->api('GET', '/api/v1/asterisk/health');
            self::assertTrue($health['health']['ami_secret_set']);
            self::assertSame('appliance', $health['health']['secret_managed_by']);
            self::assertArrayNotHasKey('ami_secret', $health['health']);
            self::assertTrue($health['health']['ami']);
        } finally {
            @unlink($path);
        }
    }

    public function testApplyStatusUsesConfigApplyPermission(): void
    {
        $this->createPlatformAdmin();
        $this->login('admin', 'correct-horse-battery');

        $status = $this->api('GET', '/api/v1/asterisk/apply-status');
        self::assertResponseIsSuccessful();
        self::assertArrayHasKey('needs_apply', $status['status']);
        self::assertArrayHasKey('apply_state', $status['status']);
        self::assertIsBool($status['status']['needs_apply']);
    }
}
