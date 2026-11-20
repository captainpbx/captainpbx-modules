<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Auth\Tests;

use CaptainPbx\Modules\Auth\Service\MfaService;
use CaptainPbx\Tests\Support\ApiTestCase;
use OTPHP\TOTP;

final class MfaHttpTest extends ApiTestCase
{
    public function testEnrollConfirmVerifyAndRequiredEnrollState(): void
    {
        $this->createPlatformAdmin();
        $admin = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $admin['csrf'];
        self::assertSame('ok', $admin['mfa']['state'] ?? null);
        self::assertFalse($admin['mfa']['enabled'] ?? true);

        $tenant = $this->api('POST', '/api/v1/tenants', ['name' => 'MfaCo', 'slug' => 'mfaco'], [], $csrf);
        $csrf = (string) $tenant['csrf'];
        $tid = (string) $tenant['tenant']['id'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tid], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];

        $user = $this->api('POST', '/api/v1/users', [
            'username' => 'mfa-user',
            'password' => 'mfa-user-password',
            'display_name' => 'MFA User',
            'role' => 'tenant_user',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $user['csrf'];
        $identityId = (string) $user['user']['identity_id'];

        $this->api('PUT', '/api/v1/auth/mfa/tenant', [
            'mode' => 'required',
            'surfaces' => 'portal',
        ], [], $csrf);
        self::assertResponseIsSuccessful();
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $this->api('POST', '/api/v1/auth/logout', [], [], $csrf);

        $portalLogin = $this->api('POST', '/api/v1/portal/login', [
            'login' => 'mfa-user',
            'password' => 'mfa-user-password',
            'tenant' => 'mfaco',
        ], [], $this->csrfToken('portal'), 'portal');
        self::assertResponseIsSuccessful();
        self::assertSame('enroll', $portalLogin['mfa']['state'] ?? null);
        self::assertFalse($portalLogin['mfa']['enabled'] ?? true);
        $csrf = (string) $portalLogin['csrf'];

        $blocked = $this->api('GET', '/api/v1/portal/home', [], [], null, 'portal');
        self::assertResponseStatusCodeSame(401);
        self::assertSame('mfa_enroll_required', $blocked['message'] ?? null);

        $start = $this->api('POST', '/api/v1/auth/mfa/enroll/start', [], [], $csrf, 'portal');
        self::assertResponseIsSuccessful();
        self::assertNotEmpty($start['secret'] ?? null);
        self::assertStringContainsString('otpauth://totp/', (string) ($start['otpauth_uri'] ?? ''));
        self::assertStringContainsString('<svg', (string) ($start['qr_svg'] ?? ''));
        $csrf = (string) $start['csrf'];
        $secret = (string) $start['secret'];

        $totp = TOTP::create($secret, 30, 'sha1', 6);
        $code = $totp->now();
        $confirm = $this->api('POST', '/api/v1/auth/mfa/enroll/confirm', [
            'code' => $code,
        ], [], $csrf, 'portal');
        self::assertResponseIsSuccessful();
        self::assertCount(10, $confirm['backup_codes'] ?? []);
        $csrf = (string) $confirm['csrf'];

        $this->api('POST', '/api/v1/auth/logout', [], [], $csrf, 'portal');

        $again = $this->api('POST', '/api/v1/portal/login', [
            'login' => 'mfa-user',
            'password' => 'mfa-user-password',
            'tenant' => 'mfaco',
        ], [], $this->csrfToken('portal'), 'portal');
        self::assertResponseIsSuccessful();
        self::assertSame('pending', $again['mfa']['state'] ?? null);
        self::assertTrue($again['mfa']['enabled'] ?? false);
        $csrf = (string) $again['csrf'];

        $blockedPending = $this->api('GET', '/api/v1/portal/home', [], [], null, 'portal');
        self::assertResponseStatusCodeSame(401);
        self::assertSame('mfa_required', $blockedPending['message'] ?? null);

        $verifyCode = TOTP::create($secret, 30, 'sha1', 6)->now();
        $verified = $this->api('POST', '/api/v1/auth/mfa/verify', [
            'code' => $verifyCode,
        ], [], $csrf, 'portal');
        self::assertResponseIsSuccessful();
        self::assertSame('ok', $verified['mfa']['state'] ?? null);

        $home = $this->api('GET', '/api/v1/portal/home', [], [], null, 'portal');
        self::assertResponseIsSuccessful();
        self::assertSame('mfaco', $home['tenant']['slug'] ?? null);

        $status = static::getContainer()->get(MfaService::class)->status($identityId);
        self::assertTrue($status['enabled']);
        self::assertNotNull($status['last_mfa_login_at']);

        $me = $this->api('GET', '/api/v1/auth/me', [], [], null, 'portal');
        self::assertResponseIsSuccessful();
        self::assertSame('ok', $me['mfa']['state'] ?? null);
        self::assertTrue($me['mfa']['enabled'] ?? false);
    }

    public function testTenantAdminCannotReadOrWriteMfaPolicy(): void
    {
        $this->createPlatformAdmin();
        $admin = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $admin['csrf'];
        $tenant = $this->api('POST', '/api/v1/tenants', ['name' => 'MfaGate', 'slug' => 'mfagate'], [], $csrf);
        $csrf = (string) $tenant['csrf'];
        $tid = (string) $tenant['tenant']['id'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tid], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $this->api('POST', '/api/v1/users', [
            'username' => 'office-admin',
            'password' => 'office-admin-password',
            'display_name' => 'Office Admin',
            'role' => 'tenant_admin',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $this->api('POST', '/api/v1/auth/logout', [], [], $csrf);

        $login = $this->login('office-admin', 'office-admin-password');
        self::assertResponseIsSuccessful();
        self::assertNotContains('auth.mfa.read', $login['user']['permissions'] ?? []);
        self::assertNotContains('auth.mfa.write', $login['user']['permissions'] ?? []);
        $csrf = (string) $login['csrf'];

        $nav = $this->api('GET', '/api/v1/captaincore/nav');
        self::assertResponseIsSuccessful();
        self::assertNotContains('captain-auth', array_column($nav['items'] ?? [], 'id'));

        $this->api('GET', '/api/v1/auth/mfa/tenant');
        self::assertResponseStatusCodeSame(403);
        $this->api('PUT', '/api/v1/auth/mfa/tenant', [
            'mode' => 'required',
            'surfaces' => 'portal',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(403);
    }

    public function testAdminRequiredSendsOfficeAdminToPortalEnroll(): void
    {
        $this->createPlatformAdmin();
        $admin = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $admin['csrf'];
        $tenant = $this->api('POST', '/api/v1/tenants', ['name' => 'MfaOffice', 'slug' => 'mfaoffice'], [], $csrf);
        $csrf = (string) $tenant['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tenant['tenant']['id']], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $this->api('POST', '/api/v1/users', [
            'username' => 'office-admin',
            'password' => 'office-admin-password',
            'display_name' => 'Office Admin',
            'role' => 'tenant_admin',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $this->api('PUT', '/api/v1/auth/mfa/tenant', [
            'mode' => 'required',
            'surfaces' => 'portal',
        ], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $this->api('POST', '/api/v1/auth/logout', [], [], $csrf);

        $adminLogin = $this->login('office-admin', 'office-admin-password');
        self::assertResponseIsSuccessful();
        self::assertSame('enroll', $adminLogin['mfa']['state'] ?? null);
        self::assertFalse($adminLogin['user']['is_platform_admin'] ?? true);
        self::assertContains('portal.read', $adminLogin['user']['permissions'] ?? []);
        $csrf = (string) $adminLogin['csrf'];

        $blocked = $this->api('GET', '/api/v1/users');
        self::assertResponseStatusCodeSame(401);
        self::assertSame('mfa_enroll_required', $blocked['message'] ?? null);

        $denied = $this->api('POST', '/api/v1/auth/mfa/enroll/start', [], [], $csrf);
        self::assertResponseStatusCodeSame(403);

        $this->api('POST', '/api/v1/auth/logout', [], [], $csrf);
        $portal = $this->api('POST', '/api/v1/portal/login', [
            'login' => 'office-admin',
            'password' => 'office-admin-password',
            'tenant' => 'mfaoffice',
        ], [], $this->csrfToken('portal'), 'portal');
        self::assertResponseIsSuccessful();
        self::assertSame('enroll', $portal['mfa']['state'] ?? null);
        self::assertContains('portal.read', $portal['user']['permissions'] ?? []);
    }
}
