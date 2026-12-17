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
use CaptainPbx\Modules\CaptainAi\Transcript\TranscriptDocument;
use CaptainPbx\Modules\CaptainAi\Transcription\AiSttDriver;
use CaptainPbx\Modules\CaptainAi\Vendors\AiVendors;
use CaptainPbx\Modules\CaptainAi\Vendors\DeepgramVendor;
use CaptainPbx\Tests\Support\ApiTestCase;

final class FakeStt implements AiSttDriver
{
    /** @var array<string, mixed> */
    public array $answer = [];

    public int $calls = 0;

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

/** Deepgram as seen by Captain, with answers set by the test. */
final class FakeVendor extends DeepgramVendor
{
    /** @var array<string, mixed> */
    public array $answer = [];

    /** @var array{status: string, totals: array<string, int>} */
    public array $report = ['status' => 'no_access', 'totals' => []];

    public int $reports = 0;

    public function __construct(public readonly FakeStt $stt = new FakeStt())
    {
        parent::__construct();
    }

    public function transcriber(string $apiKey): AiSttDriver
    {
        return $this->stt;
    }

    public function speak(string $apiKey, string $voice, string $text): array
    {
        return $this->answer;
    }

    public function usageDay(string $apiKey, string $day, array $state = []): array
    {
        ++$this->reports;

        return $this->report;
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
        $this->api('PUT', '/api/v1/captainai/platform/limits', ['transcription_minutes' => -1], [], $this->csrf);
        self::assertResponseStatusCodeSame(409);
        $r = $this->api('PUT', '/api/v1/captainai/platform/limits', ['transcription_minutes' => 2], [], $this->csrf);
        self::assertResponseIsSuccessful();
        self::assertSame(2, $r['limits']['transcription']);

        $this->usage()->record($a, ['request_key' => 'stt:a', 'feature' => 'transcription', 'unit' => 'seconds', 'quantity' => 70, 'cap_seconds' => 70, 'result' => 'success']);
        self::assertTrue($this->usage()->reserve($b, 'transcription', 50, static function (): void {}), 'Under the platform cap.');
        self::assertFalse($this->usage()->reserve($b, 'transcription', 51, static function (): void {}), 'A soft organization cap does not lift the platform cap.');
        $granted = 0;
        self::assertTrue($this->usage()->reserveUpTo($a, 'transcription', 600, 10, static function (int $s) use (&$granted): bool {
            $granted = $s;

            return true;
        }));
        self::assertSame(50, $granted, 'Work that can be cut short gets only what the platform has left.');
        self::assertSame(70, $this->api('GET', '/api/v1/captainai/platform/usage')['total']['transcription']);

        $this->api('PUT', '/api/v1/captainai/platform/limits', ['transcription_minutes' => 0], [], $this->csrf);
        self::assertTrue($this->usage()->reserve($b, 'transcription', 5000, static function (): void {}), '0 means no platform limit.');
    }

    public function testCapAddsUsedAndReservedAndStopsAtTheLimit(): void
    {
        $t = $this->tenant('a');
        $this->entitle($t, 2, true);
        $this->usage()->record($t, $this->seconds('x', 60));
        $this->job($t, 'queued', 30);
        $ran = 0;
        self::assertTrue($this->usage()->reserve($t, 'transcription', 30, function () use (&$ran): void { ++$ran; }));
        self::assertFalse($this->usage()->reserve($t, 'transcription', 31, function () use (&$ran): void { ++$ran; }));
        self::assertSame(1, $ran);
        $this->entitle($t, 2, false);
        self::assertTrue($this->usage()->reserve($t, 'transcription', 5000, static function (): void {}), 'A soft cap only warns.');
        self::assertFalse($this->usage()->reserve($this->tenant('b'), 'transcription', 1, static function (): void {}), 'No entitlement, no spending.');
    }

    public function testTranscriptionAndVoiceAgentsHaveTheirOwnMinutes(): void
    {
        $t = $this->tenant('a');
        $url = '/api/v1/captainai/platform/entitlements/' . $t;
        $this->api('PUT', $url, ['entitled' => true, 'transcription_minutes' => 1, 'voice_agent_minutes' => 5], [], $this->csrf);
        self::assertResponseIsSuccessful();
        $this->usage()->record($t, $this->seconds('x', 60));
        $this->job($t, 'queued', 30);
        $yes = static fn (): bool => true;
        self::assertFalse($this->usage()->reserve($t, 'transcription', 1, $yes), 'Transcription is used up.');
        self::assertTrue($this->usage()->reserveUpTo($t, 'voice_agent', 300, 300, $yes), 'Voice agents still have all their minutes.');
        $this->usage()->record($t, ['feature' => 'voice_agent'] + $this->seconds('y', 290));
        self::assertFalse($this->usage()->reserveUpTo($t, 'voice_agent', 300, 30, $yes));

        // Changing one limit leaves everything else as it is.
        $this->api('PUT', $url, ['transcription_minutes' => 10], [], $this->csrf);
        $row = array_values(array_filter($this->api('GET', '/api/v1/captainai/platform/usage')['rows'], static fn (array $r): bool => $r['tenant_id'] === $t))[0];
        self::assertSame([true, true, ['transcription' => 10, 'voice_agent' => 5]], [$row['entitled'], $row['hard_cap'], $row['limits']]);
        self::assertSame(['transcription' => 60, 'speech' => 0, 'voice_agent' => 290], [...['transcription' => 0, 'speech' => 0, 'voice_agent' => 0], ...$row['used']]);
        self::assertTrue($this->usage()->reserve($t, 'transcription', 60, $yes));
        self::assertFalse($this->usage()->reserveUpTo($t, 'voice_agent', 300, 30, $yes));
        $this->api('PUT', $url, ['voice_agent_minutes' => -1], [], $this->csrf);
        self::assertResponseStatusCodeSame(409);

        // The platform limits are separate too.
        $this->api('PUT', '/api/v1/captainai/platform/limits', ['voice_agent_minutes' => 1], [], $this->csrf);
        $this->api('PUT', $url, ['voice_agent_minutes' => 0], [], $this->csrf);
        self::assertFalse($this->usage()->reserveUpTo($t, 'voice_agent', 300, 30, $yes));
        self::assertTrue($this->usage()->reserve($t, 'transcription', 60, $yes));
    }

    public function testTheSharedLimitIsCopiedToBothOnce(): void
    {
        $db = static::getContainer()->get(Connection::class);
        $t = $this->tenant('a');
        $this->entitle($t, 7, true);
        $db->execute('ALTER TABLE captainai_tenant_entitlements DROP COLUMN transcription_minutes');
        $db->execute('ALTER TABLE captainai_tenant_entitlements DROP COLUMN voice_agent_minutes');
        $db->execute('ALTER TABLE captainai_tenant_entitlements ADD COLUMN monthly_minute_cap INTEGER NOT NULL DEFAULT 42');
        $migration = require dirname(__DIR__) . '/database/021_separate_minutes.php';
        $schema = static::getContainer()->get(\CaptainPbx\CaptainCore\Database\Schema\Schema::class);
        $migration->up($schema);
        $migration->up($schema);
        $row = $db->selectOne('SELECT transcription_minutes, voice_agent_minutes FROM captainai_tenant_entitlements WHERE subject_tenant_id = ?', [$t]);
        self::assertSame([42, 42], [(int) $row['transcription_minutes'], (int) $row['voice_agent_minutes']]);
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
        $client = new FakeVendor();
        $client->answer = ['ok' => true, 'audio' => 'RIFF' . str_repeat('x', 80), 'http' => 200, 'error' => '', 'request_id' => 'tts-9', 'maybe_billed' => true];
        $c = static::getContainer();
        $speech = new CaptainAiSpeech($this->vendors(null, $client), $c->get(CaptainAiPolicy::class), $c->get(AppLogger::class), $this->usage());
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

        // The platform sees amounts per organization, never single calls.
        $all = $this->api('GET', '/api/v1/captainai/platform/usage');
        self::assertSame(30, $all['total']['transcription']);
        self::assertSame([$a => 10, $b => 20], array_column(array_map(static fn (array $r): array => ['id' => $r['tenant_id'], 'n' => $r['used']['transcription']], array_filter($all['rows'], static fn (array $r): bool => in_array($r['tenant_id'], [$a, $b], true))), 'n', 'id'));
        self::assertStringNotContainsString('source_id', (string) json_encode($all));
        self::assertSame(0, $this->api('GET', '/api/v1/captainai/platform/usage?month=' . $all['months'][1])['total']['transcription']);
        $this->client->request('GET', '/api/v1/captainai/platform/usage.csv');
        self::assertStringContainsString('transcription_limit', (string) $this->client->getResponse()->getContent());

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

    public function testTheTranscriptionReportCountsOnlyTranscriptionOfThisOrganization(): void
    {
        $f = static::getContainer()->get(RecordsFactory::class);
        $tenants = ['a' => $this->tenant('a'), 'b' => $this->tenant('b')];
        $file = sys_get_temp_dir() . '/cai-report-' . bin2hex(random_bytes(4)) . '.json';
        file_put_contents($file, (string) json_encode(['dialog' => [['party' => 0, 'start' => 0, 'duration' => 2, 'body' => 'My invoice is wrong']]]));
        foreach ($tenants as $name => $t) {
            $ctx = TenantContext::forTenant($t);
            $this->usage()->record($t, ['source_module' => 'recordings', 'source_type' => 'call_recording'] + $this->seconds('r' . $name, 120));
            $this->usage()->record($t, ['source_module' => 'voicemail', 'source_type' => 'voicemail'] + $this->seconds('v' . $name, 30));
            $this->usage()->record($t, ['feature' => 'voice_agent'] + $this->seconds('a' . $name, 999));
            $this->usage()->record($t, ['feature' => 'speech', 'unit' => 'characters'] + $this->seconds('s' . $name, 500));
            $f->tenant('captainai_conversations', $ctx)->insert(['uuid' => 'u' . $name, 'kind' => 'call', 'source_type' => 'call_recording', 'source_id' => '7.' . $name, 'status' => 'complete', 'usage_seconds' => 120, 'provider' => 'deepgram', 'sentiment_overall' => 'negative', 'transcript_path' => $file]);
            $f->tenant('captainai_conversations', $ctx)->insert(['uuid' => 'w' . $name, 'kind' => 'voicemail', 'source_type' => 'voicemail', 'source_id' => Ulid::generate(), 'status' => 'complete', 'usage_seconds' => 30, 'provider' => 'deepgram']);
            $f->tenant('captainai_jobs', $ctx)->insert(['source_type' => 'voicemail', 'source_id' => Ulid::generate(), 'audio_locator' => 'x', 'status' => 'failed', 'attempts' => 1, 'usage_seconds' => 0, 'error' => 'No sound']);
        }
        $insights = static::getContainer()->get(\CaptainPbx\Modules\CaptainAi\Service\CaptainAiInsightsService::class);
        $r = $insights->report($tenants['a'], 7);
        self::assertSame(['call' => 1, 'voicemail' => 1], $r['count']);
        self::assertSame(['call' => 120, 'voicemail' => 30], $r['seconds']);
        self::assertSame(['call' => 120, 'voicemail' => 30], $r['by_day'][gmdate('Y-m-d')]);
        self::assertCount(7, $r['by_day']);
        self::assertSame(['positive' => 0, 'neutral' => 0, 'negative' => 1, 'unknown' => 1], $r['moods']);
        self::assertSame(['failed' => 1, 'capped' => 0], $r['failed']);
        self::assertCount(1, $r['attention']);

        $find = static fn (array $filters): array => $insights->transcripts($tenants['a'], $filters, 1);
        self::assertSame(2, $find([])['total']);
        self::assertSame('voicemail', $find(['kind' => 'voicemail'])['rows'][0]['kind']);
        self::assertSame(1, $find(['mood' => 'unknown'])['total']);
        self::assertSame('My invoice is wrong', $find(['q' => 'INVOICE'])['rows'][0]['text']);
        self::assertSame(0, $find(['q' => 'nothing like this'])['total']);
        self::assertSame('No sound', $find(['failed' => true, 'kind' => 'voicemail'])['rows'][0]['error']);
        self::assertSame(0, $find(['failed' => true, 'kind' => 'call'])['total']);
        unlink($file);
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
        $this->api('PUT', '/api/v1/captainai/platform/entitlements/' . $tenant, ['entitled' => true, 'transcription_minutes' => $cap, 'voice_agent_minutes' => $cap, 'hard_cap' => $hard], [], $this->csrf);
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

    private function vendors(?FakeStt $stt = null, ?FakeVendor $vendor = null): CaptainAiVendorService
    {
        $c = static::getContainer();

        return new CaptainAiVendorService($c->get(RecordsFactory::class), $c->get(SecretBox::class), new AiVendors([$vendor ?? new FakeVendor($stt ?? new FakeStt())]));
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
                $c->get(\CaptainPbx\CaptainCore\Notification\NotificationCenter::class),
            ),
            $c->get(\CaptainPbx\Modules\CaptainAi\Agent\AgentJourney::class),
            $c->get(\CaptainPbx\Modules\CaptainAi\Agent\AgentLines::class),
        );
    }
}
