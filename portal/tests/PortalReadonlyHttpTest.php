<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Portal\Tests;

use CaptainPbx\Tests\Support\ApiTestCase;

/** CAPTAIN_PORTAL_READONLY=1: the portal can view, but cannot change anything or call. */
final class PortalReadonlyHttpTest extends ApiTestCase
{
    protected function setUp(): void
    {
        $_SERVER['CAPTAIN_PORTAL_READONLY'] = $_ENV['CAPTAIN_PORTAL_READONLY'] = '1';
        parent::setUp();
    }

    protected function tearDown(): void
    {
        unset($_SERVER['CAPTAIN_PORTAL_READONLY'], $_ENV['CAPTAIN_PORTAL_READONLY']);
        parent::tearDown();
    }

    public function testReadonlyPortalViewsButCannotChangeOrCall(): void
    {
        $this->createPlatformAdmin();
        $admin = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $admin['csrf'];
        $t = $this->api('POST', '/api/v1/tenants', ['name' => 'DemoCo', 'slug' => 'democo'], [], $csrf);
        $tid = (string) $t['tenant']['id'];
        $csrf = (string) $t['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tid], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $ext = $this->api('POST', '/api/v1/extensions', ['number' => '5101', 'display_name' => 'Ana'], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $pass = (string) $ext['extension']['web_password'];

        $portal = $this->api('POST', '/api/v1/portal/login', [
            'login' => '5101@democo',
            'password' => $pass,
        ], [], $this->csrfToken('portal'), 'portal');
        self::assertResponseIsSuccessful();
        self::assertTrue($portal['user']['portal_readonly'] ?? null);
        $portalCsrf = (string) $portal['csrf'];

        $me = $this->api('GET', '/api/v1/auth/me', [], [], null, 'portal');
        self::assertResponseIsSuccessful();
        self::assertTrue($me['user']['portal_readonly'] ?? null);

        $this->api('POST', '/api/v1/portal/phone/session', [], [], $portalCsrf, 'portal');
        self::assertResponseStatusCodeSame(403);
        $this->api('PATCH', '/api/v1/portal/features', ['dnd' => true], [], $portalCsrf, 'portal');
        self::assertResponseStatusCodeSame(403);

        // Admin sign-in is not affected.
        $adminMe = $this->api('GET', '/api/v1/auth/me');
        self::assertResponseIsSuccessful();
        self::assertFalse($adminMe['user']['portal_readonly'] ?? null);

        // The portal sign-in stays view-only on the admin side too.
        $this->api('POST', '/api/v1/auth/logout', [], [], $this->csrfToken());
        $user = $this->login('5101@democo', $pass);
        self::assertResponseIsSuccessful();
        $this->api('PUT', '/api/v1/auth/preferences', ['theme' => 'dark'], [], (string) $user['csrf']);
        self::assertResponseStatusCodeSame(403);
        $this->api('POST', '/api/v1/auth/password', [], [], (string) $user['csrf']);
        self::assertResponseStatusCodeSame(403);
    }
}
