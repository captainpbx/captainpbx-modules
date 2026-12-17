<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainAi\Tests;

use CaptainPbx\Modules\CaptainAi\Vendors\AiVendors;
use CaptainPbx\Modules\CaptainAi\Vendors\RunsVoiceAgents;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** A new vendor is one class: the list, the screen fields and the call setup come from it. */
final class AiVendorsTest extends TestCase
{
    public function testANewVendorPlugsInWithoutOtherChanges(): void
    {
        $acme = new class implements RunsVoiceAgents {
            public function id(): string
            {
                return 'acme';
            }

            public function name(): string
            {
                return 'Acme Voice';
            }

            public function blurb(): string
            {
                return 'Test vendor.';
            }

            public function checkKey(string $apiKey): string
            {
                return 'ok';
            }

            public function agentSettings(): array
            {
                return [
                    ['key' => 'brain', 'label' => 'label.think_model', 'help' => 'help.think_model', 'type' => 'select', 'default' => 'fast', 'choices' => [['value' => 'fast', 'label' => 'Fast'], ['value' => 'smart', 'label' => 'Smart']]],
                    ['key' => 'room', 'label' => 'label.listen_model', 'help' => 'help.think_model', 'type' => 'text', 'default' => 'main', 'pattern' => '/^[a-z]{1,8}$/'],
                ];
            }

            public function agentVoice(string $voice, string $language): string
            {
                return $voice;
            }

            public function agentVoices(string $apiKey): ?array
            {
                return [['id' => 'v1', 'label' => 'One', 'language' => 'en']];
            }

            public function agentConnection(string $apiKey, array $settings, array $state = []): array
            {
                return ['url' => 'wss://acme.test/' . $settings['room'], 'brain' => $settings['brain']];
            }

            public function agentModel(array $settings): string
            {
                return $settings['brain'];
            }
        };
        $vendors = new AiVendors([$acme]);

        self::assertTrue($vendors->can('acme', 'voice_agents'));
        self::assertFalse($vendors->can('acme', 'stt'));
        self::assertNull($vendors->speech('acme'));
        self::assertNull($vendors->get('deepgram'), 'Only the listed vendors exist.');

        $entry = array_values(array_filter($vendors->catalog(), static fn (array $e): bool => $e['driver'] === 'acme'))[0];
        self::assertSame([true, false, true], [$entry['available'], $entry['stt'], $entry['voice_agents']]);
        self::assertSame(['brain', 'room'], array_column($entry['agent_settings'], 'key'));
        self::assertArrayNotHasKey('pattern', $entry['agent_settings'][1], 'Checks stay on the server.');
        self::assertContains('openai', array_column($vendors->catalog(), 'driver'), 'Planned vendors are still shown.');

        self::assertSame(['brain' => 'smart'], AiVendors::cleanSettings($acme, ['brain' => 'smart', 'room' => '', 'other' => 'x']));
        $settings = AiVendors::settings($acme, ['brain' => 'smart']);
        self::assertSame(['brain' => 'smart', 'room' => 'main'], $settings);
        self::assertSame(['url' => 'wss://acme.test/main', 'brain' => 'smart'], $acme->agentConnection('k', $settings));

        self::assertSame([], AiVendors::cleanSettings($acme, ['brain' => 'huge']), 'A choice that does not exist means the default.');
        foreach ([['room' => 'Bad Room']] as $bad) {
            try {
                AiVendors::cleanSettings($acme, $bad);
                self::fail('Accepted ' . json_encode($bad));
            } catch (RuntimeException) {
            }
        }
    }

    public function testBuiltInVendorsSayWhatTheyCanDo(): void
    {
        $vendors = new AiVendors();
        self::assertSame([true, true, true], [$vendors->can('deepgram', 'stt'), $vendors->can('deepgram', 'speech'), $vendors->can('deepgram', 'voice_agents')]);
        self::assertSame([true, true, true], [$vendors->can('elevenlabs', 'stt'), $vendors->can('elevenlabs', 'speech'), $vendors->can('elevenlabs', 'voice_agents')]);
        self::assertFalse($vendors->can('openai', 'stt'));
        self::assertNotNull($vendors->usage('deepgram'));
        self::assertNotNull($vendors->usage('elevenlabs'));
        $dg = $vendors->agents('deepgram');
        self::assertNotNull($dg);
        self::assertSame(['keep_private' => true, 'models' => ['listen' => 'nova-3', 'think_provider' => 'open_ai', 'think' => 'gpt-4o-mini']], $dg->agentConnection('k', AiVendors::settings($dg, [])));
    }

    public function testVoicesComeFromTheVendorsListWithASafeFallback(): void
    {
        $list = ['tts' => [
            ['canonical_name' => 'aura-2-viktoria-de', 'metadata' => ['accent' => 'German', 'tags' => ['feminine', 'warm'], 'sample' => 'https://x.test/v.wav']],
            ['canonical_name' => 'aura-2-apollo-en', 'metadata' => ['tags' => ['masculine'], 'sample' => 'javascript:alert(1)']],
            ['canonical_name' => 'aura-2-thalia-en', 'metadata' => []],
            ['canonical_name' => 'aura-asteria-en'],
            'x',
        ]];
        $v = \CaptainPbx\Modules\CaptainAi\Vendors\DeepgramVendor::voicesFrom($list);
        self::assertSame(['aura-2-thalia-en', 'aura-2-apollo-en', 'aura-2-viktoria-de'], array_column($v, 'id'));
        self::assertSame(['id' => 'aura-2-viktoria-de', 'label' => 'Viktoria (German, female, warm)', 'language' => 'de', 'group' => 'Aura', 'gender' => 'female', 'sample' => 'https://x.test/v.wav'], $v[2]);
        self::assertArrayNotHasKey('sample', $v[1]);
        $flux = \CaptainPbx\Modules\CaptainAi\Vendors\DeepgramVendor::voicesFrom(['tts' => [['canonical_name' => 'flux-artur-pt'], ['canonical_name' => 'aura-2-thalia-en']]], 'flux');
        self::assertSame([['id' => 'flux-artur-pt', 'label' => 'Artur', 'language' => 'pt', 'group' => 'Flux']], $flux);
        $down = new class extends \CaptainPbx\Modules\CaptainAi\Vendors\VendorHttp {
            public function getJson(string $url, array $headers, int $timeout = 15): array
            {
                return [0, [], ''];
            }
        };
        self::assertSame('aura-2-thalia-en', (new \CaptainPbx\Modules\CaptainAi\Vendors\DeepgramVendor($down))->agentVoices('k')[0]['id'] ?? null);
    }

    public function testAnAgentKeepsTalkingWhenThePlatformChangesVendor(): void
    {
        $dg = new \CaptainPbx\Modules\CaptainAi\Vendors\DeepgramVendor();
        $el = new \CaptainPbx\Modules\CaptainAi\Vendors\ElevenLabsVendor();
        self::assertSame('flux-hoa-vi', $dg->agentVoice('flux-hoa-vi', 'vi'));
        self::assertSame('aura-2-aurelia-de', $dg->agentVoice('cjVigY5qzO86Huf0OWal', 'de-AT'));
        self::assertSame('aura-2-thalia-en', $dg->agentVoice('', 'xx'));
        self::assertSame('cjVigY5qzO86Huf0OWal', $el->agentVoice('aura-2-thalia-en', 'en'));
        self::assertSame('abcDEF1234567890abcd', $el->agentVoice('abcDEF1234567890abcd', 'de'));
    }

    public function testElevenLabsIsPreparedOnceAndRepairedWhenGone(): void
    {
        $http = new FakeHttp();
        $el = new \CaptainPbx\Modules\CaptainAi\Vendors\ElevenLabsVendor($http);
        $settings = AiVendors::settings($el, []);
        $state = $el->setup('k', $settings, []);
        self::assertSame('agent-5', $state['agent_id']);
        self::assertSame(['save_notes', 'end_call', 'report_caller', 'transfer_call'], array_keys($state['tools']));
        $agent = end($http->sent)[2];
        self::assertTrue($agent['platform_settings']['auth']['enable_auth'], 'Nobody else may talk to it.');
        self::assertFalse($agent['platform_settings']['privacy']['record_voice']);
        self::assertSame(array_values($state['tools']), $agent['conversation_config']['agent']['prompt']['tool_ids']);

        $state['version'] = $el->setupVersion($settings);
        $http->sent = [];
        self::assertSame($state, $el->setup('k', $settings, $state));
        self::assertSame([], $http->sent, 'Nothing to change.');

        $http->gone = ['agent-5'];
        $again = $el->setup('k', $settings, $state);
        self::assertSame([$state['tools'], 'agent-6'], [$again['tools'], $again['agent_id']], 'Only the missing part is made again.');
        self::assertNotSame($el->setupVersion($settings), $el->setupVersion(['think' => 'other'] + $settings));

        $http->sent = [];
        $el->removeSetup('k', $again);
        self::assertSame(array_fill(0, 5, 'DELETE'), array_column($http->sent, 0));
    }

    public function testAFailedElevenLabsSetupLeavesNothingBehind(): void
    {
        $http = new FakeHttp();
        $http->refuseAgent = 401;
        $el = new \CaptainPbx\Modules\CaptainAi\Vendors\ElevenLabsVendor($http);
        try {
            $el->setup('k', AiVendors::settings($el, []), []);
            self::fail('It must say that it did not work.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('write access', $e->getMessage());
        }
        self::assertCount(4, array_filter($http->sent, static fn (array $s): bool => $s[0] === 'DELETE'));
    }

    public function testElevenLabsCountsOnlyCallsOfOurAgent(): void
    {
        $http = new FakeHttp();
        $http->pages = [
            ['conversations' => [['call_duration_secs' => 30], ['call_duration_secs' => 12]], 'has_more' => true, 'next_cursor' => 'n'],
            ['conversations' => [['call_duration_secs' => 8]], 'has_more' => false],
        ];
        $el = new \CaptainPbx\Modules\CaptainAi\Vendors\ElevenLabsVendor($http);
        self::assertSame(['status' => 'ok', 'totals' => []], $el->usageDay('k', '2026-12-13'));
        self::assertSame(['status' => 'ok', 'totals' => ['voice_agent' => 50]], $el->usageDay('k', '2026-12-13', ['agent_id' => 'a1']));
        self::assertStringContainsString('agent_id=a1', $http->read[0]);
        self::assertStringContainsString('cursor=n', $http->read[1]);
        self::assertSame('no_access', $el->usageDay('k', '2026-12-13', ['agent_id' => 'a1'])['status']);
    }

    public function testActionsMatchWhatTheCallAllows(): void
    {
        $f = array_column(\CaptainPbx\Modules\CaptainAi\Agent\AgentActions::forCall([['key' => 't1', 'name' => 'Sales', 'when' => 'prices']], ['spam' => true, 'threat' => false]), null, 'name');
        self::assertSame(['t1'], $f['transfer_call']['parameters']['properties']['to']['enum']);
        self::assertSame(['off_topic', 'abuse', 'trick', 'spam'], $f['report_caller']['parameters']['properties']['kind']['enum']);
        self::assertTrue($f['end_call']['final']);
        self::assertArrayNotHasKey('final', $f['save_notes']);
        self::assertNotContains('transfer_call', array_column(\CaptainPbx\Modules\CaptainAi\Agent\AgentActions::forCall([], []), 'name'));
    }

    public function testAnOldChoiceDoesNotBlockSaving(): void
    {
        $vendor = new \CaptainPbx\Modules\CaptainAi\Vendors\ElevenLabsVendor(new FakeHttp());
        $now = \CaptainPbx\Modules\CaptainAi\Vendors\AiVendors::settings($vendor, ['listen' => 'nova-3', 'think_provider' => 'open_ai', 'think' => 'gpt-4o-mini', 'speech' => 'flash']);
        self::assertSame(['think' => 'gemini-3.5-flash', 'speech' => 'flash', 'keep_days' => '3'], $now);
        self::assertSame($now, \CaptainPbx\Modules\CaptainAi\Vendors\AiVendors::cleanSettings($vendor, $now), 'What the form shows can be saved.');
        self::assertSame(['speech' => 'flash'], \CaptainPbx\Modules\CaptainAi\Vendors\AiVendors::cleanSettings($vendor, ['think' => 'gpt-4o-mini', 'speech' => 'flash']), 'A page opened earlier can be saved too.');
    }

    public function testVendorsSayWhenCreditsAreUsedUp(): void
    {
        $http = static fn (int $code, array $read, int $postCode = 200, array $post = []): \CaptainPbx\Modules\CaptainAi\Vendors\VendorHttp => new class($code, $read, $postCode, $post) extends \CaptainPbx\Modules\CaptainAi\Vendors\VendorHttp {
            public function __construct(private int $code, private array $read, private int $postCode, private array $answer)
            {
            }

            public function getJson(string $url, array $headers, int $timeout = 15): array
            {
                return [$this->code, $this->read, ''];
            }

            public function send(string $method, string $url, array $headers, ?array $body, int $timeout = 60): array
            {
                return ['ok' => $this->postCode === 200, 'body' => (string) json_encode($this->answer), 'http' => $this->postCode, 'error' => '', 'request_id' => null, 'sent' => true];
            }
        };
        $eleven = static fn (...$a): string => (new \CaptainPbx\Modules\CaptainAi\Vendors\ElevenLabsVendor($http(...$a)))->whyRefused('k');
        self::assertSame('no_credits', $eleven(200, ['character_count' => 10, 'character_limit' => 10]));
        self::assertSame('', $eleven(200, ['character_count' => 9, 'character_limit' => 10]));
        self::assertSame('no_credits', $eleven(401, [], 401, ['detail' => ['code' => 'quota_exceeded', 'status' => 'quota_exceeded']]));
        self::assertSame('bad_key', $eleven(401, [], 401, ['detail' => ['status' => 'invalid_api_key']]));
        self::assertSame('', $eleven(401, [], 401, ['detail' => ['status' => 'missing_permissions']]));
        self::assertSame('', $eleven(401, [], 200));

        $deep = static fn (...$a): string => (new \CaptainPbx\Modules\CaptainAi\Vendors\DeepgramVendor($http(...$a)))->whyRefused('k');
        self::assertSame('bad_key', $deep(401, []));
        self::assertSame('no_credits', $deep(200, ['projects' => [['project_id' => 'p']], 'balances' => [['amount' => 0]]]));
        self::assertSame('', $deep(200, ['projects' => [['project_id' => 'p']], 'balances' => [['amount' => 0], ['amount' => 12.5]]]));
        self::assertSame('', $deep(200, ['projects' => [['project_id' => 'p']]]));
    }
}

final class FakeHttp extends \CaptainPbx\Modules\CaptainAi\Vendors\VendorHttp
{
    /** @var list<array{string, string, ?array<string, mixed>}> */
    public array $sent = [];

    /** @var list<string> */
    public array $read = [];

    /** @var list<string> ids the account no longer has */
    public array $gone = [];

    /** @var list<array<string, mixed>> */
    public array $pages = [];

    public int $refuseAgent = 0;

    private int $n = 0;

    public function send(string $method, string $url, array $headers, ?array $body, int $timeout = 60): array
    {
        $this->sent[] = [$method, $url, $body];
        $http = match (true) {
            $method === 'PATCH' && in_array(basename($url), $this->gone, true) => 404,
            $method === 'POST' && $this->refuseAgent > 0 && str_ends_with($url, '/create') => $this->refuseAgent,
            default => 200,
        };
        $id = $method === 'POST' && $http === 200 ? ++$this->n : 0;

        return ['ok' => $http === 200, 'body' => (string) json_encode(['id' => 'tool-' . $id, 'agent_id' => 'agent-' . $id]), 'http' => $http, 'error' => '', 'request_id' => null, 'sent' => true];
    }

    public function getJson(string $url, array $headers, int $timeout = 15): array
    {
        $this->read[] = $url;
        if (str_contains($url, '/conversations')) {
            $page = array_shift($this->pages);

            return $page !== null ? [200, $page, ''] : [401, [], ''];
        }

        return [in_array(basename($url), $this->gone, true) ? 404 : 200, [], ''];
    }
}
