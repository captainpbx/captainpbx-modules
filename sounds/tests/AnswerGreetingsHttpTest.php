<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Sounds\Tests;

use CaptainPbx\CaptainCore\Config\ConfigurationManager;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\Ulid;
use CaptainPbx\CaptainCore\Events\AmiEventNormalizer;
use CaptainPbx\CaptainCore\Events\AmiEventRow;
use CaptainPbx\CaptainCore\Media\FakeSpeechSynthesizer;
use CaptainPbx\CaptainCore\Notification\NotificationCenter;
use CaptainPbx\CaptainCore\Notification\NotificationSeverity;
use CaptainPbx\Modules\Sounds\Events\AnswerGreetingEventConsumer;
use CaptainPbx\CaptainCore\Media\SpeechSynthesizer;
use CaptainPbx\CaptainCore\Media\TenantMediaPaths;
use CaptainPbx\Tests\Support\ApiTestCase;

final class AnswerGreetingsHttpTest extends ApiTestCase
{
    public function testCrudOrderValidationIsolationTtsAndDialplan(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) ($login['csrf'] ?? $this->csrfToken());
        $tenant = $this->api('POST', '/api/v1/tenants', ['name' => 'Greet Lab', 'slug' => 'greet-lab'], [], $csrf);
        $csrf = (string) $tenant['csrf'];
        $tid = (string) $tenant['tenant']['id'];
        $selected = $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tid], [], $csrf);
        $csrf = (string) $selected['csrf'];

        $tts = $this->api('GET', '/api/v1/prompts/tts');
        self::assertTrue((bool) $tts['available']);
        $prompt = $this->api('POST', '/api/v1/prompts/tts', [
            'name' => 'Notice',
            'text' => 'This call may be recorded for quality assurance purposes.',
            'voice' => 'test-voice-en',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $prompt['csrf'];
        $promptId = (string) $prompt['prompt']['id'];
        self::assertSame('ready', $prompt['prompt']['status']);
        self::assertNotNull($prompt['prompt']['duration_ms']);
        $zh = str_repeat('录', 200);
        $zhPrompt = $this->api('POST', '/api/v1/prompts/tts', [
            'name' => 'Chinese notice',
            'text' => $zh,
            'voice' => 'test-voice-en',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $zhPrompt['csrf'];
        $tooLong = $this->api('POST', '/api/v1/prompts/tts', [
            'name' => 'Too long',
            'text' => str_repeat('录', 501),
            'voice' => 'test-voice-en',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(422);
        self::assertStringNotContainsString('"too_long"', json_encode($tooLong));
        self::assertStringContainsString('Keep it under 500 characters', (string) json_encode($tooLong));

        $created = $this->api('POST', '/api/v1/answer-greetings', [
            'name' => 'Sales recording notice',
            'prompt_id' => $promptId,
            'on_outside' => true,
            'on_internal' => false,
            'audience' => 'all',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $created['csrf'];
        $id = (string) $created['greeting']['id'];

        $list = $this->api('GET', '/api/v1/answer-greetings');
        self::assertCount(1, $list['greetings']);
        self::assertSame('Sales recording notice', $list['greetings'][0]['name']);

        $second = $this->api('POST', '/api/v1/prompts/tts', [
            'name' => 'Support intro',
            'text' => 'Hello from support.',
            'voice' => 'test-voice-en',
        ], [], $csrf);
        $csrf = (string) $second['csrf'];
        $p2 = (string) $second['prompt']['id'];
        $g2 = $this->api('POST', '/api/v1/answer-greetings', [
            'name' => 'Support intro',
            'prompt_id' => $p2,
            'on_outside' => true,
            'on_internal' => true,
            'audience' => 'all',
        ], [], $csrf);
        $csrf = (string) $g2['csrf'];
        $id2 = (string) $g2['greeting']['id'];

        $this->api('PUT', '/api/v1/answer-greetings/order', ['ids' => [$id2, $id]], [], $csrf);
        $csrf = (string) json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $g3 = $this->api('POST', '/api/v1/answer-greetings', [
            'name' => 'Night greeting',
            'prompt_id' => $promptId,
            'on_outside' => true,
            'audience' => 'all',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $g3['csrf'];
        $id3 = (string) $g3['greeting']['id'];
        $this->api('PUT', '/api/v1/answer-greetings/order', ['ids' => [$id3, $id2, $id]], [], $csrf);
        $csrf = (string) json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $this->api('PUT', '/api/v1/answer-greetings/order', ['ids' => [$id3]], [], $csrf);
        $csrf = (string) json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $ordered = $this->api('GET', '/api/v1/answer-greetings');
        self::assertSame([$id3, $id2, $id], array_column($ordered['greetings'], 'id'));

        $center = static::getContainer()->get(NotificationCenter::class);
        $center->publish(
            title: 'An answer greeting could not play',
            body: 'test',
            severity: NotificationSeverity::Warning,
            category: 'sounds',
            subjectTenantId: $tid,
            sourceModule: 'sounds',
            dedupeKey: AnswerGreetingEventConsumer::failDedupeKey($tid),
        );
        self::assertNotSame([], array_filter(
            $center->listForWorkspace(null, $tid, 20),
            static fn (array $row): bool => ($row['dedupe_key'] ?? '') === AnswerGreetingEventConsumer::failDedupeKey($tid),
        ));
        $this->api('PATCH', '/api/v1/answer-greetings/' . $id, ['name' => 'Sales recording notice'], [], $csrf);
        $csrf = (string) json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        self::assertSame([], array_filter(
            $center->listForWorkspace(null, $tid, 20),
            static fn (array $row): bool => ($row['dedupe_key'] ?? '') === AnswerGreetingEventConsumer::failDedupeKey($tid)
                && empty($row['dismissed_at']),
        ));
        self::assertResponseIsSuccessful();
        $csrf = (string) json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $ordered = $this->api('GET', '/api/v1/answer-greetings');
        self::assertSame($id3, $ordered['greetings'][0]['id']);

        $this->api('POST', '/api/v1/answer-greetings', [
            'name' => 'No types',
            'prompt_id' => $promptId,
            'on_outside' => false,
            'on_internal' => false,
        ], [], $csrf);
        self::assertResponseStatusCodeSame(422);

        $badPrompt = $this->api('POST', '/api/v1/answer-greetings', [
            'name' => 'Bad prompt',
            'prompt_id' => Ulid::generate(),
            'on_outside' => true,
        ], [], $csrf);
        self::assertResponseStatusCodeSame(422);
        self::assertStringNotContainsString('unknown_or_not_ready', json_encode($badPrompt));
        self::assertStringContainsString('not ready', strtolower((string) json_encode($badPrompt)));

        $this->api('POST', '/api/v1/answer-greetings', [
            'name' => 'Empty teams',
            'prompt_id' => $promptId,
            'on_outside' => true,
            'audience' => 'teams',
            'team_ids' => [],
        ], [], $csrf);
        self::assertResponseStatusCodeSame(422);

        $unknownTeam = $this->api('POST', '/api/v1/answer-greetings', [
            'name' => 'Unknown team',
            'prompt_id' => $promptId,
            'on_outside' => true,
            'audience' => 'teams',
            'team_ids' => [Ulid::generate()],
        ], [], $csrf);
        self::assertResponseStatusCodeSame(422);
        self::assertStringNotContainsString('unknown_team', json_encode($unknownTeam));
        self::assertStringContainsString('Unknown team', (string) json_encode($unknownTeam));

        $factory = static::getContainer()->get(RecordsFactory::class);
        $ctx = TenantContext::forTenant($tid);
        $factory->tenant('prompts', $ctx)->update($p2, ['duration_ms' => 16000]);
        $this->api('PATCH', '/api/v1/answer-greetings/' . $id2, ['prompt_id' => $p2], [], $csrf);
        self::assertResponseStatusCodeSame(422);

        $factory->tenant('prompts', $ctx)->update($p2, ['duration_ms' => 100, 'status' => 'pending']);
        $this->api('PATCH', '/api/v1/answer-greetings/' . $id2, ['prompt_id' => $p2], [], $csrf);
        self::assertResponseStatusCodeSame(422);
        $factory->tenant('prompts', $ctx)->update($p2, ['status' => 'ready']);

        $del = $this->api('DELETE', '/api/v1/prompts/' . $promptId, [], [], $csrf);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('answer greeting', (string) json_encode($del));

        $speech = static::getContainer()->get(SpeechSynthesizer::class);
        self::assertInstanceOf(FakeSpeechSynthesizer::class, $speech);
        $wav = static::getContainer()->get(TenantMediaPaths::class)->promptsDir($tid, $promptId) . '/prompt.wav';
        self::assertFileExists($wav);
        $hash = hash_file('sha256', $wav);
        $speech->pcmFrames = 8000 * 20;
        $long = $this->api('PATCH', '/api/v1/prompts/' . $promptId . '/tts', [
            'text' => 'This call may be recorded for quality assurance purposes.',
            'voice' => 'test-voice-en',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('15 seconds', (string) json_encode($long));
        $speech->pcmFrames = 800;
        $speech->up = false;
        $this->api('PATCH', '/api/v1/prompts/' . $promptId . '/tts', [
            'text' => 'This call may be recorded for quality assurance purposes.',
            'voice' => 'test-voice-en',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(422);
        $speech->up = true;
        self::assertFileExists($wav);
        self::assertSame($hash, hash_file('sha256', $wav));

        $other = $this->api('POST', '/api/v1/tenants', ['name' => 'Other Lab', 'slug' => 'other-lab'], [], $csrf);
        $csrf = (string) $other['csrf'];
        $tidB = (string) $other['tenant']['id'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tidB], [], $csrf);
        $csrf = (string) json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $ghost = $this->api('GET', '/api/v1/answer-greetings/' . $id);
        self::assertResponseStatusCodeSame(404);
        $listedB = $this->api('GET', '/api/v1/answer-greetings');
        self::assertSame([], $listedB['greetings']);
        $this->api('PATCH', '/api/v1/answer-greetings/' . $id, ['name' => 'Hijack'], [], $csrf);
        self::assertResponseStatusCodeSame(404);

        $promptB = $this->api('POST', '/api/v1/prompts/tts', [
            'name' => 'B notice',
            'text' => 'Other tenant.',
            'voice' => 'test-voice-en',
        ], [], $csrf);
        $csrf = (string) $promptB['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tid], [], $csrf);
        $csrf = (string) json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $this->api('POST', '/api/v1/answer-greetings', [
            'name' => 'Cross tenant prompt',
            'prompt_id' => $promptB['prompt']['id'],
            'on_outside' => true,
        ], [], $csrf);
        self::assertResponseStatusCodeSame(422);

        $this->api('POST', '/api/v1/extensions', ['number' => '1001', 'display_name' => 'Sales desk'], [], $csrf);
        $csrf = (string) json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $this->api('POST', '/api/v1/asterisk/apply', [], [], $csrf);
        self::assertResponseIsSuccessful();
        $dir = static::getContainer()->get(ConfigurationManager::class)->outputDirectory();
        $dp = (string) file_get_contents($dir . '/extensions_captain.conf');
        self::assertStringContainsString('[tenant-greet-lab-greet-pick]', $dp);
        self::assertStringContainsString('[tenant-greet-lab-greet]', $dp);
        self::assertStringContainsString('exten => 1001,1,Set(__CAPTAIN_GREET_OUT=', $dp);
        self::assertStringContainsString('UserEvent(CaptainGreeting,Tenant: ' . $tid, $dp);
        self::assertStringContainsString('Playback(${CAPTAIN_GREET_FILE})', $dp);
        self::assertStringNotContainsString('PJSIP_SEND_SESSION_REFRESH', $dp);
        self::assertStringNotContainsString('exten => kick,', $dp);
        self::assertStringNotContainsString('State: start', $dp);
        self::assertStringContainsString('GotoIf($["${PLAYBACKSTATUS}" != "FAILED"]?out)', $dp);
        self::assertStringContainsString('State: FAILED', $dp);

        $normalizer = static::getContainer()->get(AmiEventNormalizer::class);
        $ev = $normalizer->normalize(new AmiEventRow(1, 'UserEvent', '2026-01-01 00:00:00', [
            'UserEvent' => 'CaptainGreeting',
            'Tenant' => $tid,
            'State' => 'FAILED',
            'Kind' => 'out',
            'Linkedid' => 'abc.1',
        ]));
        self::assertNotNull($ev);
        self::assertSame('sounds.greeting', $ev->type);
        self::assertSame('failed', $ev->payload['state']);
        self::assertNull($normalizer->normalize(new AmiEventRow(1, 'UserEvent', '2026-01-01 00:00:00', [
            'UserEvent' => 'CaptainGreeting',
            'Tenant' => $tid,
            'State' => 'start',
            'Kind' => 'in',
            'Linkedid' => 'abc.1',
        ])));
        self::assertNull($normalizer->normalize(new AmiEventRow(1, 'UserEvent', '2026-01-01 00:00:00', [
            'UserEvent' => 'CaptainGreeting',
            'Tenant' => $tid,
            'State' => 'SUCCESS',
            'Kind' => 'in',
            'Linkedid' => 'abc.1',
        ])));

        $reader = $this->api('POST', '/api/v1/users', [
            'username' => 'greet-ro',
            'password' => 'greet-ro-password',
            'display_name' => 'Read only',
            'role' => 'tenant_readonly',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $this->login('greet-ro', 'greet-ro-password');
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tid], [], $this->csrfToken());
        $this->api('GET', '/api/v1/answer-greetings');
        self::assertResponseIsSuccessful();
        $this->api('POST', '/api/v1/answer-greetings', [
            'name' => 'Should fail',
            'prompt_id' => $promptId,
            'on_outside' => true,
        ], [], $this->csrfToken());
        self::assertResponseStatusCodeSame(403);

        /** @var FakeSpeechSynthesizer $speech */
        $speech = static::getContainer()->get(SpeechSynthesizer::class);
        $speech->up = false;
        $this->login('admin', 'correct-horse-battery');
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tid], [], $this->csrfToken());
        $off = $this->api('GET', '/api/v1/prompts/tts');
        self::assertFalse((bool) $off['available']);
        $this->api('POST', '/api/v1/prompts/tts', [
            'name' => 'No voice',
            'text' => 'Hello',
            'voice' => 'test-voice-en',
        ], [], $this->csrfToken());
        self::assertResponseStatusCodeSame(422);
        $speech->up = true;
    }
}
