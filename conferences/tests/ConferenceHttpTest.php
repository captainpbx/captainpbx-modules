<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Conferences\Tests;

use CaptainPbx\Tests\Support\ApiTestCase;

final class ConferenceHttpTest extends ApiTestCase
{
    public function testCreateCatalogAndDialplan(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) ($login['csrf'] ?? $this->csrfToken());
        $tenant = $this->api('POST', '/api/v1/tenants', ['name' => 'Conf Lab', 'slug' => 'conf-lab'], [], $csrf);
        $csrf = (string) $tenant['csrf'];
        $selected = $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tenant['tenant']['id']], [], $csrf);
        $csrf = (string) $selected['csrf'];

        $this->api('POST', '/api/v1/extensions', ['number' => '1001', 'display_name' => 'Alice'], [], $csrf);
        self::assertResponseStatusCodeSame(201);

        $created = $this->api('POST', '/api/v1/conferences', [
            'name' => 'Sales',
            'number' => '8000',
            'user_pin' => '1234',
            'admin_pin' => '9999',
            'leader_wait' => true,
            'allow_menu' => true,
            'record_mix' => true,
            'dest_closed_type' => 'hangup',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) ($created['csrf'] ?? $csrf);
        self::assertSame('8000', $created['room']['number'] ?? null);
        self::assertSame('1234', $created['room']['user_pin'] ?? null);

        $dup = $this->api('POST', '/api/v1/conferences', [
            'name' => 'Taken',
            'number' => '1001',
            'dest_closed_type' => 'hangup',
        ], [], $csrf);
        self::assertFalse($this->client->getResponse()->isSuccessful());
        if (is_array($dup) && isset($dup['csrf'])) {
            $csrf = (string) $dup['csrf'];
        }

        $dir = $this->api('POST', '/api/v1/conferences/directories', [
            'name' => 'Meetings',
            'number' => '8500',
            'digits' => 4,
            'dest_invalid_type' => 'hangup',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) ($dir['csrf'] ?? $csrf);

        $catalog = $this->api('GET', '/api/v1/destinations/catalog');
        self::assertContains('conference', array_column($catalog['categories'] ?? [], 'type'));
        self::assertContains('conference_directory', array_column($catalog['categories'] ?? [], 'type'));

        $this->api('POST', '/api/v1/asterisk/apply', [], [], $csrf);
        self::assertResponseIsSuccessful();
        $dialplan = (string) file_get_contents('/tmp/captain-asterisk-test/extensions_captain.conf');
        self::assertStringContainsString('[tenant-conf-lab-conferences]', $dialplan);
        self::assertStringContainsString('include => tenant-conf-lab-conferences', $dialplan);
        self::assertStringContainsString('ConfBridge(conf-conf-lab-8000', $dialplan);
        self::assertStringContainsString(',c-conf-lab-8000-admin,c-conf-lab-8000-amenu)', $dialplan);
        self::assertStringContainsString(',c-conf-lab-8000-user,c-conf-lab-8000-umenu)', $dialplan);
        self::assertStringContainsString('UserEvent(CaptainCallStep,Kind: conference', $dialplan);
        $conf = (string) file_get_contents('/tmp/captain-asterisk-test/confbridge_captain.conf');
        self::assertStringContainsString('[c-conf-lab-8000-bridge]', $conf);
        self::assertStringContainsString('type=bridge', $conf);
        self::assertStringContainsString('record_conference=yes', $conf);
        self::assertStringNotContainsString('menu=', $conf);
    }
}
