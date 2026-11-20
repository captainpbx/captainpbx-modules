<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainSystem\Tests;

use CaptainPbx\Tests\Support\ApiTestCase;

final class CaptainSystemHttpTest extends ApiTestCase
{
    public function testPlatformAdminReadsAndSavesApplianceLocale(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];

        $got = $this->api('GET', '/api/v1/captainsystem');
        self::assertResponseIsSuccessful();
        self::assertSame('UTC', $got['captainsystem']['timezone'] ?? null);
        self::assertSame('en', $got['captainsystem']['language'] ?? null);
        self::assertArrayHasKey('agent', $got['captainsystem']);
        self::assertArrayHasKey('mail', $got['captainsystem']);
        self::assertArrayHasKey('enabled', $got['captainsystem']['mail']);

        $saved = $this->api('PUT', '/api/v1/captainsystem', [
            'timezone' => 'Asia/Kolkata',
            'language' => 'en',
        ], [], $csrf);
        self::assertResponseIsSuccessful();
        self::assertSame('Asia/Kolkata', $saved['captainsystem']['timezone'] ?? null);
        self::assertSame('en', $saved['captainsystem']['language'] ?? null);
        self::assertIsArray($saved['captainsystem']['locales'] ?? null);
        self::assertArrayHasKey('timezone_apply', $saved['captainsystem']);
        self::assertFalse($saved['captainsystem']['timezone_apply']['queued'] ?? true);

        $again = $this->api('GET', '/api/v1/captainsystem');
        self::assertSame('Asia/Kolkata', $again['captainsystem']['timezone'] ?? null);
        self::assertSame('en', $again['captainsystem']['language'] ?? null);

        $settings = $this->api('GET', '/api/v1/settings');
        self::assertSame('Asia/Kolkata', $settings['settings']['timezone'] ?? null);
        self::assertSame('en', $settings['settings']['language'] ?? null);

        $tenant = $this->api('POST', '/api/v1/tenants', [
            'name' => 'Locale Co',
            'slug' => 'locale-co',
            'timezone' => 'America/New_York',
            'language' => 'en-US',
        ], [], (string) $saved['csrf']);
        self::assertResponseStatusCodeSame(201);
        self::assertSame('Asia/Kolkata', $tenant['tenant']['timezone'] ?? null);
        self::assertSame('en', $tenant['tenant']['language'] ?? null);

        $unknown = $this->api('PUT', '/api/v1/captainsystem', [
            'language' => 'zz',
        ], [], (string) $tenant['csrf']);
        self::assertSame(422, $this->client->getResponse()->getStatusCode());
        self::assertSame('validation', $unknown['error'] ?? null);

        $bad = $this->api('PUT', '/api/v1/captainsystem', [
            'timezone' => 'Not/AZone',
        ], [], (string) $tenant['csrf']);
        self::assertSame(422, $this->client->getResponse()->getStatusCode());
        self::assertSame('validation', $bad['error'] ?? null);
    }

    public function testPlatformAdminSavesSmtpSettingsAndRejectsBadTestRecipient(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];

        $saved = $this->api('PUT', '/api/v1/captainsystem/mail', [
            'enabled' => true,
            'host' => '127.0.0.1',
            'port' => 25,
            'encryption' => 'none',
            'from_address' => 'noreply@captainpbx.local',
            'from_name' => 'CaptainPBX Test',
            'username' => '',
            'password' => 'secret-mail-pass',
        ], [], $csrf);
        self::assertResponseIsSuccessful();
        self::assertTrue($saved['mail']['enabled'] ?? false);
        self::assertSame('127.0.0.1', $saved['mail']['host'] ?? null);
        self::assertSame(25, $saved['mail']['port'] ?? null);
        self::assertSame('noreply@captainpbx.local', $saved['mail']['from_address'] ?? null);
        self::assertTrue($saved['mail']['password_set'] ?? false);
        self::assertArrayNotHasKey('password', $saved['mail']);
        self::assertArrayNotHasKey('password_enc', $saved['mail']);
        self::assertSame('database', $saved['mail']['source'] ?? null);

        $again = $this->api('GET', '/api/v1/captainsystem/mail');
        self::assertResponseIsSuccessful();
        self::assertTrue($again['mail']['password_set'] ?? false);

        $bad = $this->api('POST', '/api/v1/captainsystem/mail/test', [
            'to' => 'not-an-email',
        ], [], (string) $saved['csrf']);
        self::assertSame(422, $this->client->getResponse()->getStatusCode());
        self::assertSame('validation', $bad['error'] ?? null);

        $internet = $this->api('POST', '/api/v1/captainsystem/mail/test', [
            'to' => 'user@gmail.com',
        ], [], (string) $saved['csrf']);
        self::assertSame(409, $this->client->getResponse()->getStatusCode());
        self::assertSame('conflict', $internet['error'] ?? null);
        self::assertStringContainsString('SMTP relay', (string) ($internet['message'] ?? ''));
    }

    public function testPlatformAdminReadsAndValidatesNetwork(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];

        $got = $this->api('GET', '/api/v1/captainsystem/network');
        self::assertResponseIsSuccessful();
        self::assertArrayHasKey('network', $got);
        self::assertArrayHasKey('interfaces', $got['network']);
        self::assertIsArray($got['network']['interfaces']);
        self::assertArrayHasKey('hostname', $got['network']);
        self::assertArrayHasKey('desired', $got['network']);
        self::assertArrayHasKey('agent', $got['network']);

        $dhcp = $this->api('PUT', '/api/v1/captainsystem/network', [
            'iface' => 'eth0',
            'method' => 'dhcp',
            'hostname' => 'captain-lab',
        ], [], $csrf);
        self::assertResponseIsSuccessful();
        self::assertFalse($dhcp['network']['apply']['applied'] ?? true);
        self::assertSame('eth0', $dhcp['network']['desired']['interfaces'][0]['name'] ?? null);
        self::assertSame('dhcp', $dhcp['network']['desired']['interfaces'][0]['method'] ?? null);
        self::assertSame('captain-lab', $dhcp['network']['desired']['hostname'] ?? null);

        $static = $this->api('PUT', '/api/v1/captainsystem/network', [
            'iface' => 'eth0',
            'method' => 'static',
            'address' => '192.168.1.10',
            'prefix' => 24,
            'gateway' => '192.168.1.1',
            'dns' => ['1.1.1.1', '8.8.8.8'],
            'search' => 'local',
        ], [], (string) $dhcp['csrf']);
        self::assertResponseIsSuccessful();
        self::assertSame('static', $static['network']['desired']['interfaces'][0]['method'] ?? null);
        self::assertSame('192.168.1.10', $static['network']['desired']['interfaces'][0]['address'] ?? null);

        $badGw = $this->api('PUT', '/api/v1/captainsystem/network', [
            'iface' => 'eth0',
            'method' => 'static',
            'address' => '192.168.1.10',
            'prefix' => 24,
            'gateway' => '',
            'dns' => ['1.1.1.1'],
        ], [], (string) $static['csrf']);
        self::assertSame(422, $this->client->getResponse()->getStatusCode());
        self::assertSame('validation', $badGw['error'] ?? null);

        $offSubnet = $this->api('PUT', '/api/v1/captainsystem/network', [
            'iface' => 'eth0',
            'method' => 'static',
            'address' => '192.168.1.10',
            'prefix' => 24,
            'gateway' => '10.0.0.1',
            'dns' => ['1.1.1.1'],
        ], [], $this->csrfToken());
        self::assertSame(422, $this->client->getResponse()->getStatusCode());

        $badIp = $this->api('PUT', '/api/v1/captainsystem/network', [
            'iface' => 'eth0',
            'method' => 'static',
            'address' => 'not-an-ip',
            'prefix' => 24,
            'gateway' => '192.168.1.1',
            'dns' => ['1.1.1.1'],
        ], [], $this->csrfToken());
        self::assertSame(422, $this->client->getResponse()->getStatusCode());
        self::assertSame('validation', $badIp['error'] ?? null);

        $badHost = $this->api('PUT', '/api/v1/captainsystem/network', [
            'iface' => 'eth0',
            'method' => 'dhcp',
            'hostname' => 'localhost',
        ], [], $this->csrfToken());
        self::assertSame(422, $this->client->getResponse()->getStatusCode());
        self::assertSame('validation', $badHost['error'] ?? null);

        $badIface = $this->api('PUT', '/api/v1/captainsystem/network', [
            'iface' => '../lo',
            'method' => 'dhcp',
        ], [], $this->csrfToken());
        self::assertSame(422, $this->client->getResponse()->getStatusCode());
    }

    public function testPlatformAdminReadsUpdatesLockAndRefusesUnconfirmedStack(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];

        $got = $this->api('GET', '/api/v1/captainsystem/updates');
        self::assertResponseIsSuccessful();
        self::assertTrue($got['updates']['locked'] ?? false);
        self::assertContains('php-fpm', $got['updates']['held'] ?? []);
        self::assertStringContainsString('React', (string) ($got['updates']['frontend_note'] ?? ''));

        $check = $this->api('POST', '/api/v1/captainsystem/updates', [
            'action' => 'check',
        ], [], $csrf);
        self::assertResponseIsSuccessful();
        self::assertFalse($check['updates']['apply']['applied'] ?? true);

        $stack = $this->api('POST', '/api/v1/captainsystem/updates', [
            'action' => 'apply',
            'scope' => 'stack',
            'confirm' => 'UPGRADE STACK',
        ], [], (string) $check['csrf']);
        self::assertSame(409, $this->client->getResponse()->getStatusCode());
        self::assertSame('conflict', $stack['error'] ?? null);
        self::assertStringContainsString('held', (string) ($stack['message'] ?? ''));

        $safe = $this->api('POST', '/api/v1/captainsystem/updates', [
            'action' => 'apply',
            'scope' => 'safe',
        ], [], $this->csrfToken());
        self::assertResponseIsSuccessful();
        self::assertFalse($safe['updates']['apply']['applied'] ?? true);
    }
}
