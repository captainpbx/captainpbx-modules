<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainForge\Tests;

use CaptainPbx\CaptainCore\Config\ConfigurationManager;
use CaptainPbx\CaptainCore\DataPack\ExportOptions;
use CaptainPbx\CaptainCore\DataPack\PackSink;
use CaptainPbx\CaptainCore\Ops\SystemAgent;
use CaptainPbx\CaptainCore\Ops\SystemAgentResult;
use CaptainPbx\Modules\CaptainForge\DataPack\CaptainForgeDataPackContributor;
use CaptainPbx\Modules\CaptainForge\Dialplan\DialplanText;
use CaptainPbx\Modules\CaptainForge\Service\FailingScriptsAlert;
use CaptainPbx\Modules\CaptainForge\Service\ScriptRunner;
use CaptainPbx\Modules\CaptainForge\Service\TemplateService;
use CaptainPbx\Tests\Support\ApiTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** AGI scripts and dialplan pieces: save, try, templates, and what is written for Asterisk. */
final class CaptainForgeItemsTest extends ApiTestCase
{
    private const APPS = ['Answer', 'Set', 'Return', 'Read', 'ExecIf', 'GotoIf', 'Goto', 'Gosub', 'Wait', 'SendDTMF', 'SayNumber', 'NoOp', 'Playback'];
    private string $csrf = '';
    /** @var array<string, mixed> */
    public static array $check = [];
    /** @var array<string, mixed>|null */
    public static ?array $reply = null;
    /** @var list<array<string, mixed>> */
    public static array $asked = [];

    protected function setUp(): void
    {
        parent::setUp();
        self::$check = ['ok' => true, 'message' => 'checked', 'started' => true, 'base_started' => true, 'applications' => self::APPS];
        self::$reply = ['ok' => true];
        self::$asked = [];
        static::getContainer()->set(SystemAgent::class, new class implements SystemAgent {
            public function available(): bool
            {
                return true;
            }

            public function call(string $verb, array $args = []): SystemAgentResult
            {
                return $verb === 'asterisk.custom.check' ? SystemAgentResult::fromArray(CaptainForgeItemsTest::$check) : SystemAgentResult::unavailable('not in this test');
            }
        });
        static::getContainer()->set(ScriptRunner::class, new class implements ScriptRunner {
            public function ask(array $request, int $seconds = 5): ?array
            {
                CaptainForgeItemsTest::$asked[] = $request;

                return CaptainForgeItemsTest::$reply;
            }
        });
        $this->installModule('captainforge');
        $this->createPlatformAdmin();
        $this->csrf = (string) ($this->login('admin', 'correct-horse-battery')['csrf'] ?? $this->csrfToken());
    }

    public function testAScriptIsSavedWrittenTriedAndKeepsItsKey(): void
    {
        $script = ['name' => 'Check customer', 'way' => 'web', 'settings' => ['url' => 'https://crm.example.com/find?phone={caller}', 'key_name' => 'X-Api-Key', 'answer_field' => 'level'], 'secret' => 'abc 123', 'results' => ['vip', 'VIP', 'normal'], 'time_limit' => 5];
        $saved = $this->api('POST', '/api/v1/captainforge/agi', $script, [], $this->csrf);
        self::assertSame('applied', $saved['status']);
        $live = json_decode($this->written('scripts/scripts.json'), true)['scripts'][0];
        self::assertSame([$saved['id'], 'web', 'abc 123', 5, 'level'], [$live['id'], $live['way'], $live['secret'], $live['limit'], $live['settings']['answer_field']]);
        self::assertStringContainsString('AGI(agi://127.0.0.1:4573/' . strtolower($saved['id']) . ')', $this->written('extensions_captain.conf'));

        $item = $this->api('GET', '/api/v1/captainforge/agi/' . $saved['id'])['item'];
        self::assertSame([['vip', 'normal'], true, true, 1, []], [$item['results'], $item['has_secret'], $item['everyone'], $item['version'], $item['used_by']]);
        self::assertStringNotContainsString('abc 123', json_encode($item) ?: '');

        unset($script['secret']);
        $this->api('PUT', '/api/v1/captainforge/agi/' . $saved['id'], ['name' => 'Check client', 'version' => 1] + $script, [], $this->csrf);
        self::assertResponseIsSuccessful();
        self::assertSame('abc 123', json_decode($this->written('scripts/scripts.json'), true)['scripts'][0]['secret']);
        self::assertSame('Check customer', $this->api('GET', '/api/v1/captainforge/agi/' . $saved['id'])['item']['previous']['name']);
        $this->api('PUT', '/api/v1/captainforge/agi/' . $saved['id'], ['version' => 1] + $script, [], $this->csrf);
        self::assertResponseStatusCodeSame(409);
        $this->api('POST', '/api/v1/captainforge/agi', ['name' => 'check CLIENT'] + $script, [], $this->csrf);
        self::assertResponseStatusCodeSame(422);

        self::$reply = ['ok' => true, 'state' => 'ok', 'result' => 'vip', 'reason' => '', 'refused' => 0, 'ms' => 12, 'log' => [], 'values' => ['balance' => '5']];
        $try = $this->api('POST', '/api/v1/captainforge/agi/try', ['id' => $saved['id'], 'caller' => '2125550147'] + $script, [], $this->csrf);
        self::assertSame(['vip', '5'], [$try['result'], $try['values']['balance']]);
        $asked = self::$asked[array_key_last(self::$asked)];
        self::assertSame(['try', 'abc 123', '2125550147'], [$asked['op'], $asked['item']['secret'], $asked['caller']]);
        self::$reply = null;
        $this->api('POST', '/api/v1/captainforge/agi/try', $script, [], $this->csrf);
        self::assertResponseStatusCodeSame(409);

        self::assertTrue($this->api('DELETE', '/api/v1/captainforge/agi/' . $saved['id'], [], [], $this->csrf)['live']);
        self::assertSame([], json_decode($this->written('scripts/scripts.json'), true)['scripts']);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function wrongScripts(): iterable
    {
        yield 'no kind' => [['way' => 'magic'], 'way'];
        yield 'this server' => [['way' => 'web', 'settings' => ['url' => 'http://127.0.0.1:8088/x']], 'url'];
        yield 'value as server name' => [['way' => 'web', 'settings' => ['url' => 'https://{caller}.example.com/']], 'url'];
        yield 'not a web address' => [['way' => 'web', 'settings' => ['url' => 'file:///etc/passwd']], 'url'];
        yield 'header' => [['way' => 'web', 'settings' => ['url' => 'https://a.example.com/', 'key_name' => "X\r\nHost"]], 'key_name'];
        yield 'other server is this one' => [['way' => 'remote', 'settings' => ['url' => 'agi://localhost/x']], 'url'];
        yield 'empty code' => [['way' => 'code', 'language' => 'python', 'contents' => ' '], 'contents'];
        yield 'language' => [['way' => 'code', 'language' => 'cobol', 'contents' => 'x'], 'language'];
        yield 'a program file' => [['way' => 'code', 'language' => 'python', 'contents' => "x\0y"], 'contents'];
        yield 'codes' => [['way' => 'digits', 'settings' => ['check' => 'list', 'min' => 4, 'max' => 4, 'codes' => ['12']]], 'codes'];
        yield 'answer' => [['way' => 'digits', 'settings' => [], 'results' => ['past due']], 'results'];
        yield 'time' => [['way' => 'digits', 'settings' => [], 'time_limit' => 500], 'time_limit'];
        yield 'nobody' => [['way' => 'digits', 'settings' => [], 'everyone' => false, 'organizations' => ['x']], 'organizations'];
    }

    /** @param array<string, mixed> $script */
    #[DataProvider('wrongScripts')]
    public function testWrongScriptsAreRefusedAtTheRightField(array $script, string $field): void
    {
        $out = $this->api('POST', '/api/v1/captainforge/agi', ['name' => 'X'] + $script, [], $this->csrf);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('"' . $field . '"', json_encode($out) ?: '');
    }

    public function testDialplanNeedsThePasswordAndIsTestedFirst(): void
    {
        $text = "[my-vip]\nexten => s,1,Set(RESULT=vip)\n same => n,Return()";
        $save = fn (array $more): array => $this->api('POST', '/api/v1/captainforge/dialplan', $more + ['name' => 'Vip', 'contents' => $text, 'results' => ['vip'], 'password' => 'correct-horse-battery'], [], $this->csrf);
        $save(['password' => 'wrong']);
        self::assertResponseStatusCodeSame(422);

        $blocked = $save(['contents' => str_replace('Set(', 'Sett(', $text)]);
        self::assertSame(['blocked', 'unknown_app', 2, 'Sett'], [$blocked['status'], $blocked['problems'][0]['code'], $blocked['problems'][0]['line'], $blocked['problems'][0]['name']]);
        self::$check['warnings'] = ["No closing parenthesis found? 'x' at line 5 of extensions_custom.conf"];
        $warned = $save([]);
        self::assertSame(['warning', 2], [$warned['status'], $warned['warnings'][0]['line']]);
        self::$check['warnings'] = [];
        self::assertSame('warning', $save(['contents' => str_replace("\n same => n,Return()", '', $text)])['status']);

        $id = $save([])['id'];
        self::assertStringContainsString($text, $this->written('extensions_custom.conf'));
        self::assertStringContainsString("same => n,Gosub(my-vip,s,1)\n same => n,Set(CAPTAIN_STEP_STATE=ok)", $this->written('extensions_captain.conf'));
        $taken = $save(['name' => 'Second']);
        self::assertSame('context_taken', $taken['problems'][0]['code']);
        self::assertSame('applied', $this->api('PUT', '/api/v1/captainforge/dialplan/' . $id, ['name' => 'Vip', 'contents' => $text . "\n; more", 'version' => 1, 'password' => 'correct-horse-battery'], [], $this->csrf)['status']);

        $filled = $this->api('POST', '/api/v1/captainforge/templates/pin/fill', ['values' => ['pin' => '9876']], [], $this->csrf);
        self::assertSame(['ok', 'wrong'], $filled['results']);
        self::assertStringContainsString("[my-pin]\n", $filled['text']);
        $this->api('POST', '/api/v1/captainforge/templates/name/fill', ['values' => ['word' => 'x)System(id']], [], $this->csrf);
        self::assertResponseStatusCodeSame(422);
    }

    /** @return iterable<string, array{string, string, int}> */
    public static function wrongDialplan(): iterable
    {
        yield 'no context' => ['exten => s,1,Return()', 'no_context', 1];
        yield 'ours' => ["[tenant-acme-extensions]\nexten => s,1,Return()", 'context_taken', 1];
        yield 'default' => ["[default]\nexten => s,1,Return()", 'context_taken', 1];
        yield 'command' => ["[a]\n#exec /bin/sh", 'directive', 2];
        yield 'not dialplan' => ["[a]\nexten => s,1,Return()\nhello", 'not_dialplan', 3];
        yield 'open bracket' => ["[a]\nexten => s,1,Set(A=1", 'brackets', 2];
        yield 'open value' => ["[a]\nexten => s,1,Set(A=\${B)", 'brackets', 2];
        yield 'unknown inside ExecIf' => ["[a]\nexten => s,1,ExecIf(\$[1]?Nope(x):Set(A=1))\n same => n,Return()", 'unknown_app', 2];
        yield 'no start' => ["[a]\nexten => 100,1,Return()", 'no_start', 0];
        yield 'twice' => ["[a]\nexten => s,1,Return()\n[a]", 'context_twice', 3];
        yield 'same first' => ["[a]\nsame => n,Return()", 'no_exten', 2];
    }

    #[DataProvider('wrongDialplan')]
    public function testDialplanProblemsAreNamedByLine(string $text, string $code, int $line): void
    {
        $found = DialplanText::check($text, [], self::APPS)['problems'];
        self::assertSame([$code, $line], [$found[0]['code'] ?? '', $found[0]['line'] ?? -1]);
    }

    public function testEveryReadyMadePieceIsAccepted(): void
    {
        foreach (TemplateService::ready('dialplan') as $template) {
            $values = array_column($template['fields'], 'default', 'name');
            $filled = $this->api('POST', "/api/v1/captainforge/templates/{$template['id']}/fill", ['values' => $values], [], $this->csrf);
            self::assertResponseIsSuccessful();
            self::assertSame(['problems' => [], 'warnings' => []], DialplanText::check($filled['text'], [], self::APPS), $template['id']);
        }
        foreach (TemplateService::ready('agi') as $template) {
            $values = array_column($template['fields'], 'default', 'name');
            $filled = $this->api('POST', "/api/v1/captainforge/templates/{$template['id']}/fill", ['values' => $values], [], $this->csrf);
            self::assertResponseIsSuccessful();
            self::assertStringNotContainsString('{{', $filled['text']);
        }
    }

    public function testOwnTemplatesStayInTheirPart(): void
    {
        $own = ['part' => 'dialplan', 'name' => 'Gate', 'file' => 'dialplan', 'text' => "[{{context}}]\nexten => s,1,SendDTMF({{code}})\n same => n,Return()", 'fields' => [['name' => 'code', 'label' => 'Code', 'type' => 'text']], 'results' => ['done']];
        $made = $this->api('POST', '/api/v1/captainforge/templates', $own, [], $this->csrf)['template'];
        self::assertResponseStatusCodeSame(201);
        self::assertSame([], $this->api('GET', '/api/v1/captainforge/templates?part=agi')['own']);
        self::assertSame(['done'], $this->api('GET', '/api/v1/captainforge/templates?part=dialplan')['own'][0]['results']);
        $filled = $this->api('POST', "/api/v1/captainforge/templates/{$made['id']}/fill", ['values' => ['code' => '55']], [], $this->csrf);
        self::assertSame("[my-gate]\nexten => s,1,SendDTMF(55)\n same => n,Return()", $filled['text']);
        $this->api('POST', '/api/v1/captainforge/templates', ['part' => 'agi', 'name' => 'Bad'] + $own, [], $this->csrf);
        self::assertResponseStatusCodeSame(422);
    }

    public function testAlertsWhenScriptsKeepFailing(): void
    {
        $id = $this->api('POST', '/api/v1/captainforge/agi', ['name' => 'Lookup', 'way' => 'digits', 'settings' => []], [], $this->csrf)['id'];
        $alert = static::getContainer()->get(FailingScriptsAlert::class);
        $titles = fn (): string => json_encode($this->api('GET', '/api/v1/captaincore/notifications')) ?: '';
        self::$reply = ['ok' => true, 'failing' => [strtolower($id) => 5]];
        $alert->sync();
        self::assertStringContainsString('A script fails on every call', $titles());
        self::$reply = null;
        $alert->sync();
        self::assertStringContainsString('AGI scripts cannot run', $titles());
    }

    public function testAnExportWithoutPasswordsHoldsNoScripts(): void
    {
        $this->api('POST', '/api/v1/captainforge/agi', ['name' => 'Lookup', 'way' => 'web', 'settings' => ['url' => 'https://a.example.com/'], 'secret' => 'k'], [], $this->csrf);
        $pack = static::getContainer()->get(CaptainForgeDataPackContributor::class);
        $read = function (ExportOptions $options) use ($pack): array {
            $folder = sys_get_temp_dir() . '/captain-forge-pack-' . bin2hex(random_bytes(6));
            mkdir($folder);
            $sink = new PackSink($folder);
            $pack->export($sink, $options);
            $file = $sink->root() . '/tables.json';
            $tables = json_decode((string) file_get_contents($file), true);
            unlink($file);
            rmdir($folder);

            return $tables['global'] ?? [];
        };
        self::assertSame([], $read(new ExportOptions()));
        self::assertSame([], $read(new ExportOptions(scope: 'tenant', includeSecrets: true)));
    }

    public function testOrganizationAdminsStayOut(): void
    {
        $tenant = $this->api('POST', '/api/v1/tenants', ['name' => 'Acme', 'slug' => 'acme'], [], $this->csrf)['tenant'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tenant['id']], [], $this->csrf);
        $this->api('POST', '/api/v1/users', ['username' => 'sara', 'email' => 'sara@example.com', 'password' => 'correct-horse-battery', 'role' => 'tenant_admin'], [], $this->csrf);
        $this->api('POST', '/api/v1/auth/logout', [], [], $this->csrf);
        $this->login('sara@acme', 'correct-horse-battery');
        self::assertResponseIsSuccessful();
        foreach (['agi', 'dialplan', 'templates?part=agi'] as $path) {
            $this->api('GET', '/api/v1/captainforge/' . $path);
            self::assertResponseStatusCodeSame(403);
        }
        foreach (['agi', 'agi/try', 'dialplan'] as $path) {
            $this->api('POST', '/api/v1/captainforge/' . $path, ['name' => 'X', 'way' => 'digits', 'settings' => []], [], $this->csrfToken());
            self::assertResponseStatusCodeSame(403);
        }
    }

    private function written(string $name): string
    {
        return (string) file_get_contents(static::getContainer()->get(ConfigurationManager::class)->outputDirectory() . '/' . $name);
    }
}
