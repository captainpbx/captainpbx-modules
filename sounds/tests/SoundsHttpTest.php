<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Sounds\Tests;

use CaptainPbx\Tests\Support\ApiTestCase;

final class SoundsHttpTest extends ApiTestCase
{
    public function testListAndSetDefaultLanguage(): void
    {
        $sounds = sys_get_temp_dir() . '/captain-sounds-test-' . getmypid();
        @mkdir($sounds . '/en', 0750, true);
        @mkdir($sounds . '/es', 0750, true);
        putenv('CAPTAIN_ASTERISK_SOUNDS=' . $sounds);
        $_ENV['CAPTAIN_ASTERISK_SOUNDS'] = $sounds;

        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) ($login['csrf'] ?? $this->csrfToken());
        $tenant = $this->api('POST', '/api/v1/tenants', ['name' => 'Sounds Lab', 'slug' => 'sounds-lab'], [], $csrf);
        $csrf = (string) $tenant['csrf'];
        $selected = $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tenant['tenant']['id']], [], $csrf);
        $csrf = (string) $selected['csrf'];

        $overview = $this->api('GET', '/api/v1/sounds');
        self::assertResponseIsSuccessful();
        $codes = array_column($overview['languages'] ?? [], 'code');
        self::assertContains('en', $codes);
        self::assertContains('es', $codes);

        $saved = $this->api('PUT', '/api/v1/sounds/default-language', ['default_language' => 'es'], [], $csrf);
        self::assertResponseIsSuccessful();
        self::assertSame('es', $saved['default_language'] ?? null);
    }
}
