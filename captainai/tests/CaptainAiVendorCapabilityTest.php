<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainAi\Tests;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Media\TenantMediaPaths;
use CaptainPbx\CaptainCore\Module\ModuleManager;
use CaptainPbx\CaptainCore\Security\SecretBox;
use CaptainPbx\CaptainCore\Logging\AppLogger;
use CaptainPbx\Modules\CaptainAi\Service\CaptainAiPolicy;
use CaptainPbx\Modules\CaptainAi\Service\CaptainAiProcessor;
use CaptainPbx\Modules\CaptainAi\Service\CaptainAiSpeech;
use CaptainPbx\Modules\CaptainAi\Service\CaptainAiUsageService;
use CaptainPbx\Modules\CaptainAi\Service\CaptainAiVendorService;
use CaptainPbx\Modules\CaptainAi\Vendors\AiVendors;
use CaptainPbx\Modules\CaptainAi\Vendors\DeepgramVendor;
use CaptainPbx\Modules\CaptainAi\Vendors\ElevenLabsVendor;
use CaptainPbx\Modules\CaptainAi\Vendors\VendorHttp;
use CaptainPbx\Tests\Support\ApiTestCase;

final class CaptainAiVendorCapabilityTest extends ApiTestCase
{
    private string $csrf = '';

    protected function setUp(): void
    {
        parent::setUp();
        $modules = static::getContainer()->get(ModuleManager::class);
        if (!$modules->isEnabled('captainai')) {
            try {
                $modules->install('captainai');
            } catch (\Throwable) {
                $modules->enable('captainai');
            }
        }
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $this->csrf = (string) ($login['csrf'] ?? $this->csrfToken());
    }

    public function testVoiceAgentsAreSwitchedOnOnlyWhenTheVendorIsReady(): void
    {
        $vendor = new class extends ElevenLabsVendor {
            public bool $works = false;

            public int $setups = 0;

            /** @var list<array<string, mixed>> */
            public array $removed = [];

            public function setup(string $apiKey, array $settings, array $state): array
            {
                ++$this->setups;
                if (!$this->works) {
                    throw new \RuntimeException('Give the key write access.');
                }

                return ['agent_id' => ($state['agent_id'] ?? 'a') . 'x'];
            }

            public function removeSetup(string $apiKey, array $state): void
            {
                $this->removed[] = $state;
            }
        };
        $vendors = $this->vendors([$vendor]);
        try {
            $vendors->create(['driver' => 'elevenlabs', 'api_key' => 'k', 'voice_agents' => true]);
            self::fail('The operator must see why it did not work.');
        } catch (\RuntimeException $e) {
            self::assertSame('Give the key write access.', $e->getMessage());
        }
        self::assertSame([], $vendors->listPublic());

        $row = $vendors->create(['driver' => 'elevenlabs', 'api_key' => 'k', 'is_default' => true]);
        self::assertSame(['scribe_v2', 'ElevenLabs'], [$row['model'], $row['label']]);
        self::assertSame([], $vendors->agentVendors());
        $vendor->works = true;
        $row = $vendors->update((string) $row['id'], ['voice_agents' => true]);
        self::assertStringNotContainsString('agent_state', (string) json_encode($row));
        self::assertSame('ax', $vendors->agentVendors()[0]['state']['agent_id'] ?? null);
        $setups = $vendor->setups;
        $vendors->update((string) $row['id'], ['label' => 'Main', 'voice_agents' => true]);
        self::assertSame($setups, $vendor->setups, 'A new name needs nothing from the vendor.');
        self::assertTrue((bool) $vendors->listPublic()[0]['is_default']);

        self::assertSame([], $vendors->refreshSetups(time() + 60));
        self::assertSame($setups, $vendor->setups, 'Looked at once an hour.');
        self::assertSame([], $vendors->refreshSetups(time() + 4000));
        self::assertSame($setups + 1, $vendor->setups);
        $vendor->works = false;
        self::assertSame(['Give the key write access.'], $vendors->refreshSetups(time() + 9000));
        self::assertNotSame([], $vendors->agentVendors(), 'One failed look does not stop calls.');

        $vendors->delete((string) $row['id']);
        self::assertSame('axx', $vendor->removed[0]['agent_id'] ?? null);
    }

    public function testSpeechFollowsTheDefaultVendor(): void
    {
        $vendors = $this->vendors();
        self::assertNull($vendors->speechCredentials());
        $el = $this->api('POST', '/api/v1/captainai/platform/vendors', ['driver' => 'elevenlabs', 'api_key' => 'el', 'is_default' => true], [], $this->csrf);
        $this->api('POST', '/api/v1/captainai/platform/vendors', ['driver' => 'deepgram', 'api_key' => 'dg', 'voice_agents' => true], [], $this->csrf);
        self::assertResponseIsSuccessful();

        self::assertSame(['elevenlabs', 'el'], [$vendors->speechCredentials()['driver'] ?? null, $vendors->speechCredentials()['api_key'] ?? null]);
        self::assertSame('deepgram', $vendors->agentCredentials()['driver'] ?? null, 'Voice agents stay on the vendor that runs them.');

        /** @var list<array{string, string, string}> $calls */
        $calls = [];
        $speak = static function (string $driver, string $apiKey, string $voice) use (&$calls): array {
            $calls[] = [$driver, $apiKey, $voice];

            return ['ok' => true, 'audio' => VendorHttp::wav8k(str_repeat("\0", 200)), 'http' => 200, 'error' => '', 'request_id' => 'r', 'maybe_billed' => true];
        };
        $eleven = new class ($speak) extends ElevenLabsVendor {
            public function __construct(private readonly \Closure $fake)
            {
                parent::__construct();
            }

            public function speak(string $apiKey, string $voice, string $text): array
            {
                return ($this->fake)('elevenlabs', $apiKey, $voice);
            }

            public function speechVoices(string $apiKey): ?array
            {
                return [['id' => 'voiceEnAAAA1', 'label' => 'Ann', 'language' => 'en'], ['id' => 'voiceEsAAAA1', 'label' => 'Eva', 'language' => 'es']];
            }
        };
        $vendors = $this->vendors([new DeepgramVendor(), $eleven]);
        $c = static::getContainer();
        $t = (string) $this->api('POST', '/api/v1/tenants', ['name' => 'Speech', 'slug' => 'speech-' . bin2hex(random_bytes(3))], [], $this->csrf)['tenant']['id'];
        $this->api('PUT', '/api/v1/captainai/platform/entitlements/' . $t, ['entitled' => true, 'transcription_minutes' => 10, 'voice_agent_minutes' => 10, 'hard_cap' => true], [], $this->csrf);
        $speech = new CaptainAiSpeech($vendors, $c->get(CaptainAiPolicy::class), $c->get(AppLogger::class), $c->get(CaptainAiUsageService::class));

        self::assertSame(['voiceEnAAAA1', 'voiceEsAAAA1'], array_column($speech->voices(), 'id'));
        $out = sys_get_temp_dir() . '/cai-' . bin2hex(random_bytes(4)) . '.wav';
        self::assertTrue($speech->synthesize($t, 'Hola', 'aura-2-celeste-es', $out));
        self::assertTrue($speech->synthesize($t, 'Hello', 'voiceEnAAAA1', $out));
        @unlink($out);
        self::assertSame([['elevenlabs', 'el', 'voiceEsAAAA1'], ['elevenlabs', 'el', 'voiceEnAAAA1']], $calls);

        $this->api('PATCH', '/api/v1/captainai/platform/vendors/' . $el['vendor']['id'], ['enabled' => false], [], $this->csrf);
        self::assertSame('deepgram', $vendors->speechCredentials()['driver'] ?? null);
        self::assertSame('aura-2-thalia-en', CaptainAiSpeech::pickVoice((new CaptainAiSpeech($vendors, $c->get(CaptainAiPolicy::class), $c->get(AppLogger::class), $c->get(CaptainAiUsageService::class)))->voices(), 'voiceEnAAAA1'));
    }

    public function testVoiceListAndWavHelpers(): void
    {
        $voices = ElevenLabsVendor::voicesFrom(['voices' => [
            ['voice_id' => 'abcDEF123456', 'name' => 'Ann', 'labels' => ['accent' => 'american', 'descriptive' => 'calm', 'gender' => 'female', 'language' => 'en']],
            ['voice_id' => 'bad id', 'name' => 'Broken'],
            ['voice_id' => 'xyzXYZ987654', 'name' => 'Pablo', 'labels' => ['language' => 'es-MX'], 'preview_url' => 'https://x.test/p.mp3'],
        ]]);
        self::assertSame([
            ['id' => 'abcDEF123456', 'label' => 'Ann (American, calm)', 'language' => 'en', 'gender' => 'female'],
            ['id' => 'xyzXYZ987654', 'label' => 'Pablo', 'language' => 'es', 'sample' => 'https://x.test/p.mp3'],
        ], $voices);
        self::assertNull(CaptainAiSpeech::pickVoice([], 'x'));
        self::assertSame('abcDEF123456', CaptainAiSpeech::pickVoice($voices, 'gone'));

        $wav = VendorHttp::wav8k(str_repeat("\1\0", 8000));
        self::assertSame(44 + 16000, strlen($wav));
        $path = sys_get_temp_dir() . '/cai-' . bin2hex(random_bytes(4)) . '.wav';
        file_put_contents($path, $wav);
        self::assertSame(1, \CaptainPbx\Modules\CaptainAi\Transcription\ElevenLabsDriver::wavSeconds($path));
        @unlink($path);
    }

    public function testDeletingAConversationRemovesEveryVendorSidecar(): void
    {
        self::assertSame('elevenlabs', CaptainAiProcessor::sidecarDriver('ElevenLabs'));
        self::assertSame('vendor', CaptainAiProcessor::sidecarDriver('../'));

        $t = (string) $this->api('POST', '/api/v1/tenants', ['name' => 'Sidecar', 'slug' => 'sidecar-' . bin2hex(random_bytes(3))], [], $this->csrf)['tenant']['id'];
        $dir = static::getContainer()->get(TenantMediaPaths::class)->tenantRoot($t) . '/captainai/transcript';
        @mkdir($dir, 0750, true);
        $uuid = bin2hex(random_bytes(8));
        foreach (['json', 'elevenlabs.json', 'deepgram.json'] as $ext) {
            file_put_contents($dir . '/' . $uuid . '.' . $ext, '{}');
        }
        file_put_contents($dir . '/other.elevenlabs.json', '{}');

        $remove = new \ReflectionMethod(\CaptainPbx\Modules\CaptainAi\Service\CaptainAiTenantService::class, 'removeTranscript');
        $remove->invoke(static::getContainer()->get(\CaptainPbx\Modules\CaptainAi\Service\CaptainAiTenantService::class), $t, $dir . '/' . $uuid . '.json');

        self::assertFileDoesNotExist($dir . '/' . $uuid . '.json');
        self::assertFileDoesNotExist($dir . '/' . $uuid . '.elevenlabs.json');
        self::assertFileDoesNotExist($dir . '/' . $uuid . '.deepgram.json');
        self::assertFileExists($dir . '/other.elevenlabs.json');
        @unlink($dir . '/other.elevenlabs.json');
    }

    /** @param list<\CaptainPbx\Modules\CaptainAi\Vendors\AiVendor>|null $list */
    private function vendors(?array $list = null): CaptainAiVendorService
    {
        $c = static::getContainer();

        return new CaptainAiVendorService($c->get(RecordsFactory::class), $c->get(SecretBox::class), new AiVendors($list));
    }
}
