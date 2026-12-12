<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainAi\Tests;

use CaptainPbx\CaptainCore\Database\Connection;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\Ulid;
use CaptainPbx\CaptainCore\Logging\AppLogger;
use CaptainPbx\CaptainCore\Media\TenantMediaPaths;
use CaptainPbx\CaptainCore\Module\ModuleManager;
use CaptainPbx\CaptainCore\Security\SecretBox;
use CaptainPbx\Modules\CaptainAi\Service\CaptainAiOwnerResolver;
use CaptainPbx\Modules\CaptainAi\Service\CaptainAiPolicy;
use CaptainPbx\Modules\CaptainAi\Service\CaptainAiProcessor;
use CaptainPbx\Modules\CaptainAi\Service\CaptainAiRedis;
use CaptainPbx\Modules\CaptainAi\Service\CaptainAiSpeech;
use CaptainPbx\Modules\CaptainAi\Service\CaptainAiUsageService;
use CaptainPbx\Modules\CaptainAi\Service\CaptainAiVendorService;
use CaptainPbx\Modules\CaptainAi\Service\SpeechVendorClient;
use CaptainPbx\Modules\CaptainAi\Transcript\TranscriptDocument;
use CaptainPbx\Modules\CaptainAi\Transcription\AiSttDriver;
use CaptainPbx\Modules\CaptainAi\Transcription\SttDriverFactory;
use CaptainPbx\Tests\Support\ApiTestCase;

final class FakeStt extends SttDriverFactory implements AiSttDriver
{
    /** @var array<string, mixed> */
    public array $answer = [];

    public int $calls = 0;

    public function make(string $driver, string $apiKey): AiSttDriver
    {
        return $this;
    }

    public function id(): string
    {
        return 'deepgram';
    }

    public function transcribe(string $audioPath, array $options): array
    {
        ++$this->calls;

        return $this->answer;
    }
}

final class FakeSpeechClient extends SpeechVendorClient
{
    /** @var array<string, mixed> */
    public array $answer = [];

    public function speak(string $apiKey, string $voice, string $text, string $driver = 'deepgram'): array
    {
        return $this->answer;
    }
}

final class CaptainAiUsageTest extends ApiTestCase
{
    private string $csrf = '';

    protected function setUp(): void
    {
        parent::setUp();
        $modules = static::getContainer()->get(ModuleManager::class);
        foreach (['cdr', 'recordings', 'captainai'] as $m) {
            if (!$modules->isEnabled($m)) {
                try {
                    $modules->install($m);
                } catch (\Throwable) {
                    $modules->enable($m);
                }
            }
        }
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $this->csrf = (string) ($login['csrf'] ?? $this->csrfToken());
    }

    public function testTheSameRequestIsCountedOnce(): void
    {
        $t = $this->tenant('a');
        $row = ['request_key' => 'stt:1:1', 'feature' => 'transcription', 'unit' => 'seconds', 'quantity' => 90, 'cap_seconds' => 90, 'result' => 'success',
            'vendor' => 'deepgram'];
        self::assertTrue($this->usage()->record($t, $row));
        self::assertFalse($this->usage()->record($t, $row));
        self::assertSame(90, $this->usage()->usedSeconds($t));
        self::assertArrayNotHasKey('cost_micros', $this->rows($t)[0]);
    }

    public function testThePlatformCapStopsEveryOrganization(): void
    {
        $a = $this->tenant('a');
        $b = $this->tenant('b');
        $this->entitle($a, 0, true);
        $this->entitle($b, 0, false);
        $this->api('PUT', '/api/v1/captainai/platform/cap', ['monthly_minute_cap' => -1], [], $this->csrf);
        self::assertResponseStatusCodeSame(409);
        $r = $this->api('PUT', '/api/v1/captainai/platform/cap', ['monthly_minute_cap' => 2], [], $this->csrf);
        self::assertResponseIsSuccessful();
        self::assertSame(2, $r['platform_cap']['monthly_minute_cap']);

        $this->usage()->record($a, ['request_key' => 'stt:a', 'feature' => 'transcription', 'unit' => 'seconds', 'quantity' => 70, 'cap_seconds' => 70, 'result' => 'success']);
        self::assertTrue($this->usage()->reserve($b, 50, static function (): void {}), 'Under the platform cap.');
        self::assertFalse($this->usage()->reserve($b, 51, static function (): void {}), 'A soft organization cap does not lift the platform cap.');
        $granted = 0;
        self::assertTrue($this->usage()->reserveUpTo($a, 600, 10, static function (int $s) use (&$granted): bool {
            $granted = $s;

            return true;
        }));
        self::assertSame(50, $granted, 'Agent calls get only what the platform has left.');
        self::assertSame(70, $this->api('GET', '/api/v1/captainai/platform/overview')['platform_cap']['used_seconds']);

        $this->api('PUT', '/api/v1/captainai/platform/cap', ['monthly_minute_cap' => 0], [], $this->csrf);
        self::assertTrue($this->usage()->reserve($b, 5000, static function (): void {}), '0 means no platform limit.');
    }

    public function testCapAddsUsedAndReservedAndStopsAtTheLimit(): void
    {
        $t = $this->tenant('a');
        $this->entitle($t, 2, true);
        $this->usage()->record($t, $this->seconds('x', 60));
        $this->job($t, 'queued', 30);
        $ran = 0;
        self::assertTrue($this->usage()->reserve($t, 30, function () use (&$ran): void { ++$ran; }));
        self::assertFalse($this->usage()->reserve($t, 31, function () use (&$ran): void { ++$ran; }));
        self::assertSame(1, $ran);
        $this->entitle($t, 2, false);
        self::assertTrue($this->usage()->reserve($t, 5000, static function (): void {}), 'A soft cap only warns.');
        self::assertFalse($this->usage()->reserve($this->tenant('b'), 1, static function (): void {}), 'No entitlement, no spending.');
    }

    public function testReachingTheCapRaisesOneAlert(): void
    {
        $t = $this->tenant('a');
        $this->entitle($t, 1, true);
        $this->usage()->record($t, $this->seconds('x', 50));
        $this->usage()->record($t, $this->seconds('y', 20));
        $this->usage()->record($t, $this->seconds('z', 20));
        $open = static::getContainer()->get(RecordsFactory::class)->system('captaincore_notifications')->where(['subject_tenant_id' => $t, 'source_module' => 'captainai']);
        self::assertCount(2, $open, '80% and 100%, once each.');
    }

    public function testTranscriptionIsRecordedWithVendorAndSource(): void
    {
        $t = $this->tenant('a');
        $this->entitle($t, 0, true);
        $this->vendor();
        $job = $this->job($t, 'queued', 60, $this->wav());
        $stt = new FakeStt();
        $stt->answer = ['success' => true, 'utterances' => [], 'usage_seconds' => 42, 'request_id' => 'req-1'];
        $this->processor($stt)->drain();
        $r = $this->rows($t)[0];
        self::assertSame('stt:' . $job . ':1', $r['request_key']);
        self::assertSame(['transcription', 'success', 'deepgram', 'nova-3', 'req-1', 'recordings', 'call_recording', '77.1'], [$r['feature'], $r['result'], $r['vendor'], $r['model'], $r['vendor_request_id'], $r['source_module'], $r['source_type'], $r['source_id']]);
        self::assertSame(42, (int) $r['cap_seconds']);
        self::assertSame(0, $this->usage()->reservedSeconds($t));
        // Delivered twice (Redis and table): no second vendor request, no second record.
        $this->processor($stt)->drain();
        self::assertSame(1, $stt->calls);
        self::assertCount(1, $this->rows($t));
    }

    public function testFailuresReleaseTheHoldOnceAndOnlyCountWhatMayBeCharged(): void
    {
        $t = $this->tenant('a');
        $this->entitle($t, 0, true);
        $this->vendor();
        $this->job($t, 'queued', 60, $this->wav());
        $stt = new FakeStt();
        $stt->answer = ['success' => false, 'utterances' => [], 'usage_seconds' => 42, 'maybe_billed' => false, 'error' => 'HTTP 401'];
        self::assertSame(1, $this->processor($stt)->drain()['failed']);
        self::assertSame(0, $this->usage()->reservedSeconds($t));
        self::assertSame(0, $this->usage()->usedSeconds($t));
        self::assertSame('failed', $this->rows($t)[0]['result']);

        $this->job($t, 'queued', 60, $this->wav());
        $stt->answer['maybe_billed'] = true;
        $this->processor($stt)->drain();
        self::assertSame(42, $this->usage()->usedSeconds($t));
        self::assertSame(1, (int) array_values(array_filter($this->rows($t), static fn (array $r): bool => $r['result'] === 'unknown'))[0]['estimated']);
    }

    public function testAJobLeftRunningIsClosedAndCounted(): void
    {
        $t = $this->tenant('a');
        $this->vendor();
        $this->job($t, 'processing', 75, '/x', gmdate('c', time() - 9000));
        $this->processor(new FakeStt())->drain();
        self::assertSame(0, $this->usage()->reservedSeconds($t));
        self::assertSame(75, $this->usage()->usedSeconds($t));
        self::assertSame('unknown', $this->rows($t)[0]['result']);
    }

    public function testSpeechIsRecordedForItsSourceAndDoesNotUseMinutes(): void
    {
        $t = $this->tenant('a');
        $this->entitle($t, 1, true);
        $this->vendor();
        $client = new FakeSpeechClient();
        $client->answer = ['ok' => true, 'audio' => 'RIFF' . str_repeat('x', 80), 'http' => 200, 'error' => '', 'request_id' => 'tts-9', 'maybe_billed' => true];
        $c = static::getContainer();
        $speech = new CaptainAiSpeech($this->vendors(), $c->get(CaptainAiPolicy::class), $c->get(AppLogger::class), $this->usage(), $client);
        $out = sys_get_temp_dir() . '/cai-' . Ulid::generate() . '.wav';
        self::assertTrue($speech->forSource('captainremind', 'speech_clip', 'abc')->synthesize($t, 'Hello you', 'aura-2-thalia-en', $out));
        @unlink($out);
        $r = $this->rows($t)[0];
        self::assertSame(['speech', 'characters', 9, 'captainremind', 'abc', 'tts-9'], [$r['feature'], $r['unit'], (int) $r['quantity'], $r['source_module'], $r['source_id'], $r['vendor_request_id']]);
        self::assertSame(0, $this->usage()->usedSeconds($t));
        $client->answer = ['ok' => false, 'audio' => '', 'http' => 401, 'error' => 'no', 'request_id' => null, 'maybe_billed' => false];
        self::assertFalse($speech->synthesize($t, 'Hello', 'aura-2-thalia-en', $out));
        self::assertEqualsCanonicalizing(['success', 'failed'], array_column($this->rows($t), 'result'));
    }

    public function testOrganizationsSeeOnlyTheirOwnUsageAndThePlatformSeesAll(): void
    {
        $a = $this->tenant('a');
        $b = $this->tenant('b');
        $this->entitle($a, 0, true);
        $this->usage()->record($a, ['source_id' => '=1+1', 'source_module' => 'recordings'] + $this->seconds('k', 10));
        $this->usage()->record($b, $this->seconds('k', 20));
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $a], [], $this->csrf);
        $mine = $this->api('GET', '/api/v1/captainai/tenant/usage?tenant_id=' . $b);
        self::assertResponseIsSuccessful();
        self::assertSame(1, $mine['total']);
        self::assertSame(10, $mine['rows'][0]['quantity']);
        self::assertSame(10, $mine['groups'][0]['quantity']);
        self::assertSame(0, $this->api('GET', '/api/v1/captainai/tenant/usage?feature=speech')['total']);
        $this->client->request('GET', '/api/v1/captainai/tenant/usage.csv');
        $csv = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString("'=1+1", $csv);
        self::assertStringNotContainsString($b, $csv);

        self::assertSame(2, $this->api('GET', '/api/v1/captainai/platform/usage')['total']);
        self::assertSame(20, $this->api('GET', '/api/v1/captainai/platform/usage?tenant_id=' . $b)['rows'][0]['quantity']);
        $this->api('GET', '/api/v1/captainai/platform/usage?tenant_id=x');
        self::assertResponseStatusCodeSame(404);

        // An organization without Captain AI gets nothing, and a signed-out caller gets nothing.
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $b], [], $this->csrf);
        $this->api('GET', '/api/v1/captainai/tenant/usage');
        self::assertResponseStatusCodeSame(403);
        $this->client->getCookieJar()->clear();
        $this->api('GET', '/api/v1/captainai/platform/usage');
        self::assertContains($this->client->getResponse()->getStatusCode(), [401, 403]);
    }

    public function testVendorsHaveNoPrices(): void
    {
        $v = $this->api('POST', '/api/v1/captainai/platform/vendors', ['driver' => 'deepgram', 'api_key' => 'k', 'price_minute' => '0.0043', 'currency' => 'usd'], [], $this->csrf);
        self::assertResponseIsSuccessful();
        self::assertArrayNotHasKey('price_minute', $v['vendor']);
        self::assertArrayNotHasKey('currency', $v['vendor']);
        $report = $this->api('GET', '/api/v1/captainai/platform/usage');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('cost', (string) json_encode($report));
    }

    public function testOldUsageIsCarriedOverOnce(): void
    {
        $t = $this->tenant('a');
        $f = static::getContainer()->get(RecordsFactory::class);
        $ctx = TenantContext::forTenant($t);
        $f->tenant('captainai_conversations', $ctx)->insert(['uuid' => 'u', 'kind' => 'call', 'source_type' => 'call_recording', 'source_id' => '5.5', 'status' => 'complete', 'usage_seconds' => 100, 'provider' => 'deepgram']);
        $f->tenant('captainai_usage_ledger', $ctx)->insert(['period' => gmdate('Ym'), 'seconds_used' => 130, 'seconds_reserved' => 0]);
        $migration = require dirname(__DIR__) . '/database/006_usage_backfill.php';
        $schema = static::getContainer()->get(\CaptainPbx\CaptainCore\Database\Schema\Schema::class);
        $migration->up($schema);
        $migration->up($schema);
        self::assertSame(130, $this->usage()->usedSeconds($t), 'Deleted Activity entries still count.');
        self::assertCount(2, $this->rows($t));
    }

    private function usage(): CaptainAiUsageService
    {
        return static::getContainer()->get(CaptainAiUsageService::class);
    }

    /** @return array<string, mixed> */
    private function seconds(string $key, int $n): array
    {
        return ['request_key' => $key, 'feature' => 'transcription', 'unit' => 'seconds', 'quantity' => $n, 'cap_seconds' => $n, 'result' => 'success'];
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $tenant): array
    {
        return static::getContainer()->get(RecordsFactory::class)->tenant('captainai_usage_records', TenantContext::forTenant($tenant))->filter([], 'id');
    }

    private function tenant(string $slug): string
    {
        $r = $this->api('POST', '/api/v1/tenants', ['name' => 'Usage ' . $slug, 'slug' => 'usage-' . $slug], [], $this->csrf);

        return (string) $r['tenant']['id'];
    }

    private function entitle(string $tenant, int $cap, bool $hard): void
    {
        $this->api('PUT', '/api/v1/captainai/platform/entitlements/' . $tenant, ['entitled' => true, 'monthly_minute_cap' => $cap, 'hard_cap' => $hard], [], $this->csrf);
        self::assertResponseIsSuccessful();
    }

    private function vendor(): void
    {
        $this->api('POST', '/api/v1/captainai/platform/vendors', ['driver' => 'deepgram', 'api_key' => 'k', 'is_default' => true], [], $this->csrf);
        self::assertResponseIsSuccessful();
    }

    private function job(string $tenant, string $status, int $reserved, string $path = '/x', ?string $started = null): string
    {
        return static::getContainer()->get(RecordsFactory::class)->tenant('captainai_jobs', TenantContext::forTenant($tenant))->insert([
            'source_type' => 'call_recording', 'source_id' => '77.1', 'audio_locator' => $path, 'status' => $status,
            'attempts' => $started !== null ? 1 : 0, 'usage_seconds' => 0, 'reserved_seconds' => $reserved, 'kind' => 'call', 'started_at' => $started,
        ]);
    }

    private function wav(): string
    {
        $p = sys_get_temp_dir() . '/cai-' . Ulid::generate() . '.wav';
        file_put_contents($p, str_repeat('x', 200));

        return $p;
    }

    private function vendors(?FakeStt $stt = null): CaptainAiVendorService
    {
        $c = static::getContainer();

        return new CaptainAiVendorService($c->get(RecordsFactory::class), $c->get(SecretBox::class), $stt ?? new FakeStt());
    }

    private function processor(FakeStt $stt): CaptainAiProcessor
    {
        $c = static::getContainer();

        return new CaptainAiProcessor(
            $c->get(RecordsFactory::class),
            new CaptainAiRedis(),
            $this->vendors($stt),
            $c->get(CaptainAiPolicy::class),
            $c->get(TenantMediaPaths::class),
            new TranscriptDocument(),
            $c->get(CaptainAiOwnerResolver::class),
            $this->usage(),
            $c->get(Connection::class),
            $c->get(\CaptainPbx\Modules\CaptainAi\Agent\AgentSessions::class),
            $c->get(\CaptainPbx\Modules\CaptainAi\Agent\AgentMail::class),
            new \CaptainPbx\Modules\CaptainAi\Service\CaptainAiUsageCheck(
                $c->get(Connection::class),
                $c->get(RecordsFactory::class),
                $this->vendors($stt),
                new class extends \CaptainPbx\Modules\CaptainAi\Service\UsageReportClient {
                    public function day(string $apiKey, string $day): array
                    {
                        return ['status' => 'no_access', 'totals' => []];
                    }
                },
                $c->get(\CaptainPbx\CaptainCore\Notification\NotificationCenter::class),
            ),
        );
    }
}
