<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Auth\Tests;

use CaptainPbx\CaptainCore\Database\Migration\MigrationRunner;
use CaptainPbx\Modules\Auth\Service\AuthService;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class AuthHttpTest extends WebTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = static::createClient();
        $this->client->disableReboot();
        static::getContainer()->get(MigrationRunner::class)->migrate();
        static::getContainer()->get(AuthService::class)->createPlatformAdmin(
            'admin',
            'admin@example.com',
            'correct-horse-battery',
        );
    }

    public function testCsrfIsRequiredOnLogin(): void
    {
        $this->client->jsonRequest(
            'POST',
            '/api/v1/auth/login',
            ['login' => 'admin', 'password' => 'correct-horse-battery'],
        );
        self::assertResponseStatusCodeSame(403);
        $data = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame('csrf', $data['error']);
    }

    public function testLoginSuccessThenMeAndLogout(): void
    {
        $this->login('admin', 'correct-horse-battery');
        self::assertResponseIsSuccessful();
        $body = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame('admin', $body['user']['username']);
        self::assertTrue($body['user']['is_platform_admin']);
        self::assertArrayNotHasKey('password', $body['user']);
        self::assertArrayNotHasKey('password_hash', $body['user']);
        $csrf = $body['csrf'];

        $this->client->request('GET', '/api/v1/auth/me');
        self::assertResponseIsSuccessful();
        $me = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame('admin', $me['user']['username']);
        self::assertSame('system', $me['preferences']['theme']);
        self::assertSame('system', $body['preferences']['theme']);
        self::assertSame('', $me['preferences']['language']);
        self::assertSame('', $body['preferences']['language']);

        $this->client->jsonRequest(
            'POST',
            '/api/v1/auth/logout',
            ['csrf_token' => $csrf],
            ['HTTP_X_CSRF_TOKEN' => $csrf],
        );
        self::assertResponseIsSuccessful();

        $this->client->request('GET', '/api/v1/auth/me');
        self::assertResponseStatusCodeSame(401);
    }

    public function testUnknownUserDoesNotRevealExistence(): void
    {
        $this->login('nobody', 'correct-horse-battery');
        self::assertResponseStatusCodeSame(401);
        $data = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame('Invalid credentials', $data['message']);
        self::assertStringNotContainsString('correct-horse-battery', (string) $this->client->getResponse()->getContent());
    }

    public function testLockoutAfterFailedAttempts(): void
    {
        $this->login('admin', 'wrong-password-1');
        $this->login('admin', 'wrong-password-2');
        $this->login('admin', 'wrong-password-3');
        $this->login('admin', 'correct-horse-battery');
        self::assertResponseStatusCodeSame(429);
    }

    public function testPasswordChange(): void
    {
        $this->login('admin', 'correct-horse-battery');
        self::assertResponseIsSuccessful();
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $this->client->jsonRequest(
            'POST',
            '/api/v1/auth/password',
            [
                'current_password' => 'correct-horse-battery',
                'password' => 'new-horse-battery',
                'csrf_token' => $csrf,
            ],
            ['HTTP_X_CSRF_TOKEN' => $csrf],
        );
        self::assertResponseIsSuccessful();
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $this->client->jsonRequest(
            'POST',
            '/api/v1/auth/logout',
            ['csrf_token' => $csrf],
            ['HTTP_X_CSRF_TOKEN' => $csrf],
        );
        $this->login('admin', 'new-horse-battery');
        self::assertResponseIsSuccessful();
    }

    public function testIdentityProvidersListLocalAndFutureSlots(): void
    {
        $this->client->request('GET', '/api/v1/auth/providers');
        self::assertResponseIsSuccessful();
        $data = json_decode((string) $this->client->getResponse()->getContent(), true);
        $byId = [];
        foreach ($data['providers'] as $provider) {
            $byId[$provider['id']] = $provider;
        }
        self::assertTrue($byId['local']['implemented']);
        self::assertFalse($byId['local']['tenant_scoped']);
        self::assertSame('password', $byId['local']['kind']);
        self::assertArrayNotHasKey('ldap', $byId);
        self::assertArrayNotHasKey('oidc', $byId);
        self::assertFalse($byId['mfa']['implemented']);
        self::assertFalse($byId['webauthn']['implemented']);
    }

    public function testWebPasswordIsNotASipSecretColumn(): void
    {
        $schema = static::getContainer()->get(\CaptainPbx\CaptainCore\Database\Schema\Schema::class);
        self::assertTrue($schema->hasColumn('auth_accounts', 'password_hash'));
        self::assertTrue($schema->hasColumn('auth_accounts', 'provider'));
        self::assertFalse($schema->hasColumn('auth_accounts', 'secret_enc'));
        self::assertTrue($schema->hasColumn('devices_devices', 'secret_enc'));
        self::assertFalse($schema->hasColumn('devices_devices', 'password_hash'));
    }

    public function testMeRequiresAuthentication(): void
    {
        $this->client->request('GET', '/api/v1/auth/me');
        self::assertResponseStatusCodeSame(401);
    }

    public function testThemePreferencePersistsOnTheAccount(): void
    {
        $this->login('admin', 'correct-horse-battery');
        self::assertResponseIsSuccessful();
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $this->client->jsonRequest(
            'PUT',
            '/api/v1/auth/preferences',
            ['theme' => 'light', 'csrf_token' => $csrf],
            ['HTTP_X_CSRF_TOKEN' => $csrf],
        );
        self::assertResponseIsSuccessful();
        $saved = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame('light', $saved['preferences']['theme']);

        $this->client->request('GET', '/api/v1/auth/preferences');
        self::assertResponseIsSuccessful();
        $got = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame('light', $got['preferences']['theme']);
        self::assertSame('standard', $got['preferences']['text_size']);
        self::assertSame('', $got['preferences']['language']);
        self::assertFalse($got['preferences']['sidebar_collapsed']);
        self::assertSame([], $got['preferences']['pulse_layout']);
        self::assertSame(0, $got['preferences']['pulse_layout_version']);
        self::assertSame([], $got['preferences']['portal_home_layout']);
        self::assertSame([], $got['preferences']['portal_phone_layout']);

        $this->client->jsonRequest(
            'PUT',
            '/api/v1/auth/preferences',
            [
                'sidebar_collapsed' => true,
                'pulse_notes' => 'handoff',
                'pulse_layout' => [['id' => 'alerts', 'order' => 6, 'x' => 3, 'y' => 2, 'w' => 6, 'h' => 4, 'hidden' => false]],
                'csrf_token' => $csrf,
            ],
            ['HTTP_X_CSRF_TOKEN' => $csrf],
        );
        self::assertResponseIsSuccessful();
        $layout = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertTrue($layout['preferences']['sidebar_collapsed']);
        self::assertSame('handoff', $layout['preferences']['pulse_notes']);
        self::assertSame('alerts', $layout['preferences']['pulse_layout'][0]['id']);
        self::assertSame(3, $layout['preferences']['pulse_layout'][0]['x']);
        self::assertSame(2, $layout['preferences']['pulse_layout'][0]['y']);
        self::assertSame([], $layout['preferences']['portal_home_layout']);
        self::assertSame([], $layout['preferences']['portal_phone_layout']);

        $this->client->jsonRequest(
            'PUT',
            '/api/v1/auth/preferences',
            [
                'portal_home_layout' => [
                    ['id' => 'status', 'x' => 0, 'y' => 1, 'w' => 6, 'h' => 8],
                    ['id' => 'alerts', 'x' => 0, 'y' => 0, 'w' => 6, 'h' => 4],
                ],
                'csrf_token' => $csrf,
            ],
            ['HTTP_X_CSRF_TOKEN' => $csrf],
        );
        self::assertResponseIsSuccessful();
        $portal = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame('status', $portal['preferences']['portal_home_layout'][0]['id']);
        self::assertSame(8, $portal['preferences']['portal_home_layout'][0]['h']);
        self::assertCount(1, $portal['preferences']['portal_home_layout']);
        self::assertSame('alerts', $portal['preferences']['pulse_layout'][0]['id']);
        self::assertSame([], $portal['preferences']['portal_phone_layout']);

        $this->client->jsonRequest(
            'PUT',
            '/api/v1/auth/preferences',
            [
                'portal_phone_layout' => [
                    ['id' => 'pad', 'x' => 0, 'y' => 1, 'w' => 5, 'h' => 9],
                    ['id' => 'status', 'x' => 0, 'y' => 0, 'w' => 6, 'h' => 4],
                ],
                'csrf_token' => $csrf,
            ],
            ['HTTP_X_CSRF_TOKEN' => $csrf],
        );
        self::assertResponseIsSuccessful();
        $phone = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame('pad', $phone['preferences']['portal_phone_layout'][0]['id']);
        self::assertSame(9, $phone['preferences']['portal_phone_layout'][0]['h']);
        self::assertCount(1, $phone['preferences']['portal_phone_layout']);
        self::assertSame('status', $phone['preferences']['portal_home_layout'][0]['id']);

        $this->client->jsonRequest(
            'PUT',
            '/api/v1/auth/preferences',
            [
                'portal_home_layout' => [
                    ['id' => 'status', 'x' => 0, 'y' => 0, 'w' => 4, 'h' => 8],
                    ['id' => 'voicemail', 'x' => 4, 'y' => 0, 'w' => 4, 'h' => 5],
                    ['id' => 'calls', 'x' => 8, 'y' => 0, 'w' => 4, 'h' => 5],
                    ['id' => 'parked', 'x' => 4, 'y' => 5, 'w' => 8, 'h' => 4],
                ],
                'portal_phone_layout' => [
                    ['id' => 'pad', 'x' => 0, 'y' => 0, 'w' => 4, 'h' => 9],
                    ['id' => 'favorites', 'x' => 4, 'y' => 0, 'w' => 3, 'h' => 4],
                    ['id' => 'parked', 'x' => 7, 'y' => 0, 'w' => 5, 'h' => 4],
                    ['id' => 'voicemail', 'x' => 4, 'y' => 4, 'w' => 8, 'h' => 5],
                    ['id' => 'recents', 'x' => 0, 'y' => 9, 'w' => 12, 'h' => 4],
                ],
                'csrf_token' => $csrf,
            ],
            ['HTTP_X_CSRF_TOKEN' => $csrf],
        );
        self::assertResponseIsSuccessful();
        $boards = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame(
            ['status', 'voicemail', 'calls', 'parked'],
            array_column($boards['preferences']['portal_home_layout'], 'id'),
        );
        self::assertSame(4, $boards['preferences']['portal_home_layout'][3]['h']);
        self::assertSame(
            ['pad', 'favorites', 'parked', 'voicemail', 'recents'],
            array_column($boards['preferences']['portal_phone_layout'], 'id'),
        );
        self::assertSame(5, $boards['preferences']['portal_phone_layout'][2]['w']);
        self::assertSame(5, $boards['preferences']['portal_phone_layout'][3]['h']);

        $this->client->request('GET', '/api/v1/auth/preferences');
        self::assertResponseIsSuccessful();
        $again = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame(
            ['pad', 'favorites', 'parked', 'voicemail', 'recents'],
            array_column($again['preferences']['portal_phone_layout'], 'id'),
        );
        self::assertSame(
            ['status', 'voicemail', 'calls', 'parked'],
            array_column($again['preferences']['portal_home_layout'], 'id'),
        );

        $this->client->jsonRequest(
            'PUT',
            '/api/v1/auth/preferences',
            ['theme' => 'sepia', 'csrf_token' => $csrf],
            ['HTTP_X_CSRF_TOKEN' => $csrf],
        );
        self::assertResponseStatusCodeSame(422);
    }

    public function testPlatformAdminsRequireAuthentication(): void
    {
        $this->client->request('GET', '/api/v1/auth/platform-admins');
        self::assertResponseStatusCodeSame(401);

        $token = $this->csrfToken();
        $this->client->jsonRequest(
            'POST',
            '/api/v1/auth/platform-admins',
            [
                'username' => 'ops',
                'password' => 'ops-horse-battery',
                'csrf_token' => $token,
            ],
            ['HTTP_X_CSRF_TOKEN' => $token],
        );
        self::assertResponseStatusCodeSame(401);
    }

    public function testPlatformAdminListsAndCreatesAnother(): void
    {
        $this->login('admin', 'correct-horse-battery');
        self::assertResponseIsSuccessful();
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];

        $this->client->request('GET', '/api/v1/auth/platform-admins');
        self::assertResponseIsSuccessful();
        $list = json_decode((string) $this->client->getResponse()->getContent(), true);
        $usernames = array_column($list['admins'] ?? [], 'username');
        self::assertContains('admin', $usernames);
        self::assertCount(1, $list['admins']);

        $this->client->jsonRequest(
            'POST',
            '/api/v1/auth/platform-admins',
            [
                'username' => 'ops',
                'email' => 'ops@example.com',
                'password' => 'ops-horse-battery',
                'csrf_token' => $csrf,
            ],
            ['HTTP_X_CSRF_TOKEN' => $csrf],
        );
        self::assertResponseStatusCodeSame(201);
        $created = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame('ops', $created['admin']['username'] ?? null);
        self::assertSame('ops@example.com', $created['admin']['email'] ?? null);
        $csrf = $created['csrf'];

        $this->client->request('GET', '/api/v1/auth/platform-admins');
        $again = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertCount(2, $again['admins'] ?? []);

        $this->client->jsonRequest(
            'POST',
            '/api/v1/auth/logout',
            ['csrf_token' => $csrf],
            ['HTTP_X_CSRF_TOKEN' => $csrf],
        );
        $this->login('ops', 'ops-horse-battery');
        self::assertResponseIsSuccessful();
        $ops = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertTrue($ops['user']['is_platform_admin'] ?? false);
        self::assertSame('ops', $ops['user']['username'] ?? null);
    }

    public function testPlatformAdminPasswordAndDelete(): void
    {
        $this->login('admin', 'correct-horse-battery');
        self::assertResponseIsSuccessful();
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];

        $this->client->request('GET', '/api/v1/auth/platform-admins');
        $list = json_decode((string) $this->client->getResponse()->getContent(), true);
        $adminId = (string) ($list['admins'][0]['id'] ?? '');
        self::assertNotSame('', $adminId);

        $this->client->jsonRequest(
            'DELETE',
            '/api/v1/auth/platform-admins/' . $adminId,
            ['csrf_token' => $csrf],
            ['HTTP_X_CSRF_TOKEN' => $csrf],
        );
        self::assertResponseStatusCodeSame(409);

        $this->client->jsonRequest(
            'POST',
            '/api/v1/auth/platform-admins',
            [
                'username' => 'ops',
                'password' => 'ops-horse-battery',
                'csrf_token' => $csrf,
            ],
            ['HTTP_X_CSRF_TOKEN' => $csrf],
        );
        self::assertResponseStatusCodeSame(201);
        $created = json_decode((string) $this->client->getResponse()->getContent(), true);
        $opsId = (string) ($created['admin']['id'] ?? '');
        $csrf = $created['csrf'];

        $this->client->jsonRequest(
            'PATCH',
            '/api/v1/auth/platform-admins/' . $opsId,
            [
                'password' => 'ops-new-battery',
                'csrf_token' => $csrf,
            ],
            ['HTTP_X_CSRF_TOKEN' => $csrf],
        );
        self::assertResponseIsSuccessful();
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];

        $this->client->jsonRequest(
            'DELETE',
            '/api/v1/auth/platform-admins/' . $opsId,
            ['csrf_token' => $csrf],
            ['HTTP_X_CSRF_TOKEN' => $csrf],
        );
        self::assertResponseIsSuccessful();
        $deleted = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertFalse($deleted['logged_out'] ?? true);
        $csrf = $deleted['csrf'];

        $this->client->jsonRequest(
            'POST',
            '/api/v1/auth/logout',
            ['csrf_token' => $csrf],
            ['HTTP_X_CSRF_TOKEN' => $csrf],
        );
        $this->login('ops', 'ops-new-battery');
        self::assertResponseStatusCodeSame(401);
        $this->login('admin', 'correct-horse-battery');
        self::assertResponseIsSuccessful();
    }

    private function csrfToken(): string
    {
        $this->client->request('GET', '/api/v1/auth/csrf');
        self::assertResponseIsSuccessful();
        $data = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsString($data['token'] ?? null);

        return $data['token'];
    }

    private function login(string $login, string $password): void
    {
        $token = $this->csrfToken();
        $this->client->jsonRequest(
            'POST',
            '/api/v1/auth/login',
            [
                'login' => $login,
                'password' => $password,
                'csrf_token' => $token,
            ],
            ['HTTP_X_CSRF_TOKEN' => $token],
        );
    }
}
