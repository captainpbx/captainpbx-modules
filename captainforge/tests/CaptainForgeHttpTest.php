<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainForge\Tests;

use CaptainPbx\CaptainCore\Asterisk\FakeAmiClient;
use CaptainPbx\CaptainCore\Config\ConfigurationManager;
use CaptainPbx\CaptainCore\Ops\SystemAgent;
use CaptainPbx\CaptainCore\Ops\SystemAgentResult;
use CaptainPbx\Modules\CaptainForge\Service\TemplateService;
use CaptainPbx\Modules\Users\Rbac\RoleCatalog;
use CaptainPbx\Tests\Support\ApiTestCase;

final class CaptainForgeHttpTest extends ApiTestCase
{
    private string $csrf = '';
    /** @var array<string, mixed> */
    public static array $answer = [];
    public static int $checks = 0;
    public static string $staged = '';
    public static ?\Closure $onCheck = null;

    protected function setUp(): void
    {
        parent::setUp();
        self::$answer = ['started' => true, 'base_started' => true];
        self::$checks = 0;
        self::$staged = '';
        self::$onCheck = null;
        static::getContainer()->set(SystemAgent::class, new class implements SystemAgent {
            public function available(): bool
            {
                return true;
            }

            public function call(string $verb, array $args = []): SystemAgentResult
            {
                if ($verb !== 'asterisk.custom.check') {
                    return SystemAgentResult::unavailable('not in this test');
                }
                CaptainForgeHttpTest::$checks++;
                (CaptainForgeHttpTest::$onCheck ?? static fn () => null)();
                CaptainForgeHttpTest::$staged = (string) file_get_contents('/tmp/captain-asterisk-test-check/next/pjsip_custom.conf');

                return SystemAgentResult::fromArray(CaptainForgeHttpTest::$answer + ['ok' => true, 'message' => 'checked']);
            }
        });
        $this->installModule('captainforge');
        $this->createPlatformAdmin();
        $this->csrf = (string) ($this->login('admin', 'correct-horse-battery')['csrf'] ?? $this->csrfToken());
    }

    public function testSaveTestsAppliesKeepsHistoryAndUndoes(): void
    {
        $saved = $this->put('logger', "[logfiles]\nsupport => notice,warning", 0);
        self::assertSame('applied', $saved['status']);
        self::assertSame(1, self::$checks);
        self::assertStringContainsString("[logfiles](+)\nsupport => notice,warning", $this->written('logger_custom.conf'));
        self::assertFileDoesNotExist('/tmp/captain-asterisk-test-check/next/pjsip_captain.conf');

        $file = $this->api('GET', '/api/v1/captainforge/config/logger');
        self::assertTrue($file['can_undo']);
        self::assertSame('admin', $file['saved_by']);
        $second = $this->put('logger', "[logfiles]\nsupport => error", $file['version']);
        self::assertSame('applied', $second['status']);
        $version = $this->api('GET', '/api/v1/captainforge/config/logger')['version'];

        $this->put('logger', '[logfiles]', $file['version']);
        self::assertResponseStatusCodeSame(409);

        self::assertSame('applied', $this->api('POST', '/api/v1/captainforge/config/logger/undo', ['version' => $version], [], $this->csrf)['status']);
        self::assertStringContainsString('support => notice,warning', $this->written('logger_custom.conf'));
        $file = $this->api('GET', '/api/v1/captainforge/config/logger');
        self::assertSame('applied', $this->api('POST', '/api/v1/captainforge/config/logger/undo', ['version' => $file['version']], [], $this->csrf)['status']);
        self::assertStringNotContainsString('support', $this->written('logger_custom.conf'));
        $file = $this->api('GET', '/api/v1/captainforge/config/logger');
        self::assertFalse($file['can_undo']);
        self::assertSame([], $this->api('GET', '/api/v1/captainforge/config')['files']);
        self::assertSame('applied', $this->put('logger', "[logfiles]\nnew => error", $file['version'])['status']);
    }

    public function testABrokenChangeNeverReachesAsterisk(): void
    {
        $blocked = $this->put('logger', "#exec /bin/sh\n[logfiles]", 0);
        self::assertSame(['blocked', 'directive', 1], [$blocked['status'], $blocked['problems'][0]['code'], $blocked['problems'][0]['line']]);
        self::assertSame(0, self::$checks);

        self::$answer = ['started' => true, 'errors' => ["Could not find option suitable for category 'x' named 'nosuch' at line 4 of pjsip_custom.conf", "Could not create an object of type 'endpoint' with id 'x' from configuration file 'pjsip.conf'"], 'lost' => ['x']];
        $blocked = $this->put('pjsip', "[x]\ntype=endpoint\nnosuch=1", 0);
        self::assertSame('blocked', $blocked['status']);
        self::assertSame([['unknown_option', 3], ['phone_lost', 0]], array_map(static fn (array $p): array => [$p['code'], $p['line']], $blocked['problems']));
        self::assertStringContainsString("[x]\ntype=endpoint", self::$staged);
        self::assertSame(0, $this->api('GET', '/api/v1/captainforge/config/pjsip')['version']);

        self::$answer = ['started' => false, 'base_started' => true];
        self::assertSame('will_not_start', $this->put('pjsip', "[x]\ntype=aor", 0)['problems'][0]['code']);

        self::$answer = ['started' => true, 'warnings' => ['Unknown keyword in queue']];
        self::assertSame('warning', $this->put('queues', "[general]\nfoo=1", 0)['status']);
        self::assertSame('applied', $this->put('queues', "[general]\nfoo=1", 0, true)['status']);
        self::assertStringContainsString('foo=1', $this->written('queues_custom_general.conf'));
    }

    public function testMissingHelperChangesNothing(): void
    {
        static::getContainer()->get(ConfigurationManager::class)->apply();
        self::$answer = ['ok' => false, 'error' => 'gone'];
        $out = $this->put('logger', "[logfiles]\na => error", 0);
        self::assertSame(['blocked', 'check_unavailable'], [$out['status'], $out['problems'][0]['code']]);
        self::assertStringNotContainsString('a => error', $this->written('logger_custom.conf'));
    }

    public function testAPhoneThatDisappearsBringsTheOldTextBack(): void
    {
        $tenant = $this->api('POST', '/api/v1/tenants', ['name' => 'Acme', 'slug' => 'acme'], [], $this->csrf)['tenant'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tenant['id']], [], $this->csrf);
        $this->api('POST', '/api/v1/extensions', ['number' => '1001', 'display_name' => 'Ann'], [], $this->csrf);
        self::assertResponseIsSuccessful();
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => null], [], $this->csrf);
        $targets = $this->api('GET', '/api/v1/captainforge/templates')['targets'];
        self::assertSame(['phone', 'Acme'], [$targets[0]['kind'], $targets[0]['organization']]);
        $phone = $targets[0]['id'];

        $ami = static::getContainer()->get(FakeAmiClient::class);
        $ami->endpointStates = [$phone => 'Not in use'];
        $text = $this->api('POST', '/api/v1/captainforge/templates/call_drops/fill', ['values' => ['who' => $phone]], [], $this->csrf)['text'];
        self::assertSame('applied', $this->put('pjsip', $text, 0)['status']);
        self::assertStringContainsString("[{$phone}](+type=endpoint)\ntimers=no", $this->written('pjsip_custom.conf'));
        $version = $this->api('GET', '/api/v1/captainforge/config/pjsip')['version'];

        CaptainForgeHttpTest::$onCheck = static function () use ($ami): void {
            $ami->loseEndpointsAfterRead = true;
        };
        $out = $this->put('pjsip', str_replace('timers=no', 'timers=always', $text), $version);
        self::assertSame(['blocked', 'phone_lost_live', $phone], [$out['status'], $out['problems'][0]['code'], $out['problems'][0]['name']]);
        self::assertStringContainsString('timers=no', $this->written('pjsip_custom.conf'));
        self::assertSame($version, $this->api('GET', '/api/v1/captainforge/config/pjsip')['version']);
    }

    public function testOnlyPlatformAdminsGetIn(): void
    {
        $catalog = static::getContainer()->get(RoleCatalog::class);
        $catalog->grantModulePermissions(['captainforge.read', 'captainforge.write', 'ivr.read']);
        self::assertNotContains('captainforge.read', $catalog->tenantAdminPermissions());
        self::assertNotContains('captainforge.write', $catalog->tenantAdminPermissions());

        $tenant = $this->api('POST', '/api/v1/tenants', ['name' => 'Acme', 'slug' => 'acme'], [], $this->csrf)['tenant'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tenant['id']], [], $this->csrf);
        $this->api('POST', '/api/v1/users', ['username' => 'sara', 'email' => 'sara@example.com', 'password' => 'correct-horse-battery', 'role' => 'tenant_admin'], [], $this->csrf);
        self::assertResponseIsSuccessful();
        $this->api('POST', '/api/v1/auth/logout', [], [], $this->csrf);
        $this->login('sara@acme', 'correct-horse-battery');
        self::assertResponseIsSuccessful();
        foreach (['config', 'config/pjsip', 'templates'] as $path) {
            $this->api('GET', '/api/v1/captainforge/' . $path);
            self::assertResponseStatusCodeSame(403);
        }
        $this->csrf = $this->csrfToken();
        $this->put('logger', '[logfiles]', 0);
        self::assertResponseStatusCodeSame(403);
    }

    public function testTemplatesFillInAndOwnOnesAreSaved(): void
    {
        $list = $this->api('GET', '/api/v1/captainforge/templates');
        self::assertCount(count(TemplateService::ready('config')), $list['ready']);

        $filled = $this->api('POST', '/api/v1/captainforge/templates/slow_keys/fill', ['values' => ['wait' => '9000']], [], $this->csrf);
        self::assertSame('rtp', $filled['file']);
        self::assertStringContainsString('dtmftimeout=9000', $filled['text']);
        $this->api('POST', '/api/v1/captainforge/templates/slow_keys/fill', ['values' => ['wait' => "1\n#exec x"]], [], $this->csrf);
        self::assertResponseStatusCodeSame(422);
        $this->api('POST', '/api/v1/captainforge/templates/call_drops/fill', ['values' => ['who' => 'nobody']], [], $this->csrf);
        self::assertResponseStatusCodeSame(422);

        $own = ['name' => 'Night log', 'description' => 'Extra log', 'file' => 'logger', 'text' => "[logfiles]\n{{log_name}} => error", 'fields' => [['name' => 'log_name', 'label' => 'Name of the log', 'type' => 'text']]];
        $made = $this->api('POST', '/api/v1/captainforge/templates', $own, [], $this->csrf)['template'];
        self::assertResponseStatusCodeSame(201);
        $this->api('POST', '/api/v1/captainforge/templates', $own, [], $this->csrf);
        self::assertResponseStatusCodeSame(422);
        $this->api('POST', '/api/v1/captainforge/templates', ['name' => 'Other', 'fields' => []] + $own, [], $this->csrf);
        self::assertResponseStatusCodeSame(422);
        $filled = $this->api('POST', '/api/v1/captainforge/templates/' . $made['id'] . '/fill', ['values' => ['log_name' => 'night']], [], $this->csrf);
        self::assertSame("[logfiles]\nnight => error", $filled['text']);
        $this->api('DELETE', '/api/v1/captainforge/templates/' . $made['id'], [], [], $this->csrf);
        self::assertSame([], $this->api('GET', '/api/v1/captainforge/templates')['own']);
    }

    /** @return array<string, mixed> */
    private function put(string $file, string $contents, int $version, bool $accept = false): array
    {
        return $this->api('PUT', '/api/v1/captainforge/config/' . $file, ['contents' => $contents, 'version' => $version, 'accept_warnings' => $accept], [], $this->csrf);
    }

    private function written(string $name): string
    {
        return (string) file_get_contents('/tmp/captain-asterisk-test/' . $name);
    }
}
