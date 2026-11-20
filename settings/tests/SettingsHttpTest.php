<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Settings\Tests;

use CaptainPbx\Tests\Support\ApiTestCase;

final class SettingsHttpTest extends ApiTestCase
{
    public function testPlatformAdminReadsAndSavesBrandingWithoutLocaleWrites(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];

        $got = $this->api('GET', '/api/v1/settings');
        self::assertResponseIsSuccessful();
        self::assertSame('CaptainPBX', $got['settings']['product_name'] ?? null);
        self::assertSame('UTC', $got['settings']['timezone'] ?? null);
        self::assertSame('en', $got['settings']['language'] ?? null);
        self::assertTrue($got['settings']['gtag_enabled'] ?? false);
        self::assertArrayNotHasKey('timezone_apply', $got['settings']);

        $saved = $this->api('PUT', '/api/v1/settings', [
            'product_name' => 'White Label PBX',
            'timezone' => 'Asia/Kolkata',
            'language' => 'en-GB',
        ], [], $csrf);
        self::assertResponseIsSuccessful();
        self::assertSame('White Label PBX', $saved['settings']['product_name'] ?? null);
        self::assertSame('UTC', $saved['settings']['timezone'] ?? null);
        self::assertSame('en', $saved['settings']['language'] ?? null);
        self::assertTrue($saved['settings']['gtag_enabled'] ?? false);

        $off = $this->api('PUT', '/api/v1/settings', [
            'gtag_enabled' => false,
        ], [], $csrf);
        self::assertResponseIsSuccessful();
        self::assertFalse($off['settings']['gtag_enabled'] ?? true);

        $snap = $this->api('GET', '/api/v1/telemetry/snapshot');
        self::assertResponseIsSuccessful();
        self::assertFalse($snap['enabled'] ?? true);
        self::assertSame('G-L9S5G6DLBJ', $snap['measurement_id'] ?? null);
        self::assertArrayHasKey('os', $snap);
        self::assertArrayHasKey('tenants', $snap);
        self::assertArrayHasKey('users', $snap);
    }

    public function testTelemetrySnapshotIsPublic(): void
    {
        $this->client->request('GET', '/api/v1/telemetry/snapshot');
        self::assertResponseIsSuccessful();
        $snap = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertTrue($snap['enabled'] ?? false);
        self::assertSame('G-L9S5G6DLBJ', $snap['measurement_id'] ?? null);
        self::assertSame(0, $snap['tenants'] ?? null);
        self::assertSame(0, $snap['users'] ?? null);
    }
}
