<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Certs\Tests;

use CaptainPbx\Tests\Support\ApiTestCase;

final class CertsHttpTest extends ApiTestCase
{
    public function testPlatformAdminListsRegeneratesAndRejectsBadImport(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];

        $list = $this->api('GET', '/api/v1/certs');
        self::assertResponseIsSuccessful();
        self::assertArrayHasKey('certificates', $list);
        self::assertArrayHasKey('active', $list);
        self::assertArrayHasKey('agent', $list);
        self::assertTrue($list['agent']['available'] ?? false);
        self::assertArrayHasKey('acme', $list);
        self::assertSame('http-01', $list['acme']['challenge'] ?? null);
        self::assertNotEmpty($list['acme']['providers'] ?? []);

        $acme = $this->api('POST', '/api/v1/certs/acme/issue', [
            'domains' => ['pbx.example.test'],
            'email' => 'ops@example.test',
            'provider' => 'letsencrypt',
            'set_default' => true,
            'auto_renew' => true,
            'name' => 'Test ACME',
        ], [], $csrf);
        self::assertResponseIsSuccessful();
        self::assertSame('acme', $acme['certificate']['source'] ?? null);
        self::assertSame('letsencrypt', $acme['certificate']['acme_provider'] ?? null);
        self::assertSame('pbx.example.test', $acme['certificate']['primary_name'] ?? null);
        self::assertTrue($acme['certificate']['is_default_https'] ?? false);
        self::assertTrue($acme['certificate']['auto_renew'] ?? false);
        $csrf = (string) $acme['csrf'];

        $badAcme = $this->api('POST', '/api/v1/certs/acme/issue', [
            'domains' => ['pbx.example.test'],
            'email' => 'not-an-email',
            'provider' => 'custom',
        ], [], $csrf);
        self::assertSame(422, $this->client->getResponse()->getStatusCode());
        self::assertSame('validation', $badAcme['error'] ?? null);
        $csrf = (string) ($badAcme['csrf'] ?? $csrf);

        $regen = $this->api('POST', '/api/v1/certs/self-signed/regenerate', [
            'common_name' => 'lab.captainpbx.local',
            'sans' => ['lab.captainpbx.local', 'localhost', '127.0.0.1'],
        ], [], $csrf);
        self::assertResponseIsSuccessful();
        self::assertSame('self_signed', $regen['certificate']['source'] ?? null);
        self::assertSame('lab.captainpbx.local', $regen['certificate']['primary_name'] ?? null);
        self::assertTrue($regen['certificate']['is_default_https'] ?? false);
        $csrf = (string) $regen['csrf'];

        $again = $this->api('GET', '/api/v1/certs');
        self::assertResponseIsSuccessful();
        self::assertNotEmpty($again['certificates'] ?? []);
        self::assertSame('self_signed', $again['active']['source'] ?? null);

        $bad = $this->api('POST', '/api/v1/certs/import', [
            'certificate' => "-----BEGIN CERTIFICATE-----\nnot-a-real-cert\n-----END CERTIFICATE-----\n",
            'private_key' => "-----BEGIN PRIVATE KEY-----\nnot-a-real-key\n-----END PRIVATE KEY-----\n",
        ], [], $csrf);
        self::assertSame(422, $this->client->getResponse()->getStatusCode());
        self::assertSame('validation', $bad['error'] ?? null);

        $missing = $this->api('POST', '/api/v1/certs/import', [
            'certificate' => '',
            'private_key' => '',
        ], [], $csrf);
        self::assertSame(422, $this->client->getResponse()->getStatusCode());
    }

    public function testNonPlatformUserCannotReadCerts(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];

        $tenant = $this->api('POST', '/api/v1/tenants', [
            'name' => 'Certs Lab',
            'slug' => 'certs-lab',
        ], [], $csrf);
        $csrf = (string) $tenant['csrf'];
        $this->api('POST', '/api/v1/tenants/select', [
            'tenant_id' => $tenant['tenant']['id'],
        ], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];

        $user = $this->api('POST', '/api/v1/users', [
            'username' => 'certuser',
            'password' => 'cert-password-ok',
            'role' => 'tenant_admin',
        ], [], $csrf);
        $csrf = (string) ($user['csrf'] ?? $csrf);
        $this->api('POST', '/api/v1/auth/logout', [], [], $csrf);

        $this->login('certuser', 'cert-password-ok');
        self::assertResponseIsSuccessful();
        $this->api('GET', '/api/v1/certs');
        self::assertResponseStatusCodeSame(403);
    }
}
