<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Sounds\Tests;

use CaptainPbx\Tests\Support\ApiTestCase;

final class AnnouncementsHttpTest extends ApiTestCase
{
    public function testAnnouncementCatalogAndDialplan(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) ($login['csrf'] ?? $this->csrfToken());
        $tenant = $this->api('POST', '/api/v1/tenants', ['name' => 'Ann Lab', 'slug' => 'ann-lab'], [], $csrf);
        $csrf = (string) $tenant['csrf'];
        $selected = $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tenant['tenant']['id']], [], $csrf);
        $csrf = (string) $selected['csrf'];

        $prompt = $this->api('POST', '/api/v1/prompts', ['name' => 'Greeting'], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $prompt['csrf'];
        $promptId = (string) $prompt['prompt']['id'];

        $created = $this->api('POST', '/api/v1/announcements', [
            'name' => 'After hours',
            'prompt_id' => $promptId,
            'destination_type' => 'hangup',
            'allow_skip' => true,
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $created['csrf'];
        $annId = (string) $created['announcement']['id'];

        $catalog = $this->api('GET', '/api/v1/destinations/catalog');
        self::assertContains('announcement', array_column($catalog['categories'], 'type'));

        $this->api('POST', '/api/v1/asterisk/apply', [], [], $csrf);
        self::assertResponseIsSuccessful();
        $dialplan = (string) file_get_contents('/tmp/captain-asterisk-test/extensions_captain.conf');
        self::assertStringContainsString('[tenant-ann-lab-announcement-', $dialplan);
        self::assertStringContainsString(strtolower($annId), $dialplan);
        self::assertStringContainsString('Playback(silence/1)', $dialplan);
    }
}
