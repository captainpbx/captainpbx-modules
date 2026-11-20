<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Asterisk\Tests;

use CaptainPbx\CaptainCore\Config\ConfigurationManager;
use CaptainPbx\Tests\Support\ApiTestCase;

final class ManagerUserHttpTest extends ApiTestCase
{
    public function testTenantCanCreateAmiAndAriUsersIsolatedFromPeerTenant(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];

        $this->api('GET', '/api/v1/asterisk/users');
        self::assertResponseIsSuccessful();
        self::assertSame([], json_decode((string) $this->client->getResponse()->getContent(), true)['users'] ?? null);

        $a = $this->api('POST', '/api/v1/tenants', ['name' => 'A', 'slug' => 'alpha'], [], $csrf);
        $csrf = (string) $a['csrf'];
        $b = $this->api('POST', '/api/v1/tenants', ['name' => 'B', 'slug' => 'beta'], [], $csrf);
        $csrf = (string) $b['csrf'];

        $ami = $this->api('POST', '/api/v1/asterisk/users', [
            'kind' => 'ami',
            'label' => 'crm',
            'tenant_id' => $a['tenant']['id'],
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        self::assertSame('alpha-ami-crm', $ami['user']['username']);
        self::assertSame($a['tenant']['id'], $ami['user']['tenant_id']);
        self::assertSame('alpha', $ami['user']['tenant_slug']);
        self::assertNotEmpty($ami['user']['secret']);
        self::assertSame('call,cdr,reporting', $ami['user']['privileges']['read']);
        $csrf = (string) $ami['csrf'];
        $listed = $this->api('GET', '/api/v1/asterisk/users/' . $ami['user']['id']);
        self::assertNull($listed['user']['secret']);

        $ari = $this->api('POST', '/api/v1/asterisk/users', [
            'kind' => 'ari',
            'label' => 'crm',
            'tenant_id' => $a['tenant']['id'],
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        self::assertSame('alpha-ari-crm', $ari['user']['username']);
        $csrf = (string) $ari['csrf'];

        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $b['tenant']['id']], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $peer = $this->api('POST', '/api/v1/asterisk/users', ['kind' => 'ami', 'label' => 'crm'], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        self::assertSame('beta-ami-crm', $peer['user']['username']);
        $csrf = (string) $peer['csrf'];
        $this->api('GET', '/api/v1/asterisk/users/' . $ami['user']['id']);
        self::assertResponseStatusCodeSame(404);

        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => null], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $all = $this->api('GET', '/api/v1/asterisk/users');
        self::assertResponseIsSuccessful();
        $usernames = array_column($all['users'], 'username');
        self::assertContains('alpha-ami-crm', $usernames);
        self::assertContains('beta-ami-crm', $usernames);
        $this->api('GET', '/api/v1/asterisk/users/' . $ami['user']['id']);
        self::assertResponseIsSuccessful();

        $apply = $this->api('POST', '/api/v1/asterisk/apply', [], [], $csrf);
        self::assertResponseIsSuccessful();
        $dir = static::getContainer()->get(ConfigurationManager::class)->outputDirectory();
        $manager = (string) file_get_contents($dir . '/manager_captain.conf');
        $ariConf = (string) file_get_contents($dir . '/ari_captain.conf');
        self::assertStringContainsString('[alpha-ami-crm]', $manager);
        self::assertStringContainsString('[beta-ami-crm]', $manager);
        self::assertStringContainsString('read=call,cdr,reporting', $manager);
        self::assertStringNotContainsString('read=system', $manager);
        self::assertStringNotContainsString('write=config', $manager);
        self::assertStringContainsString('[alpha-ari-crm]', $ariConf);
        self::assertStringNotContainsString($ami['user']['secret'], (string) $this->client->getResponse()->getContent());
    }

    public function testTenantAmiCannotRequestSystemClass(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $t = $this->api('POST', '/api/v1/tenants', ['name' => 'C', 'slug' => 'gamma'], [], $csrf);
        $csrf = (string) $t['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $t['tenant']['id']], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $denied = $this->api('POST', '/api/v1/asterisk/users', [
            'kind' => 'ami',
            'label' => 'wall',
            'privileges' => ['read' => 'system,command', 'write' => 'config'],
        ], [], $csrf);
        self::assertResponseStatusCodeSame(422);
        self::assertArrayNotHasKey('user', $denied);
    }
}
