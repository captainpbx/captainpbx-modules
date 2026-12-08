<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Sounds\Tests;

use CaptainPbx\CaptainCore\Config\ConfigurationManager;
use CaptainPbx\Tests\Support\ApiTestCase;

final class PhoneAnnouncementsHttpTest extends ApiTestCase
{
    public function testAgentPickPortalListAudioAndDialplan(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) ($login['csrf'] ?? $this->csrfToken());
        $tenant = $this->api('POST', '/api/v1/tenants', ['name' => 'Pick Lab', 'slug' => 'pick-lab'], [], $csrf);
        $csrf = (string) $tenant['csrf'];
        $tid = (string) $tenant['tenant']['id'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tid], [], $csrf);
        $csrf = (string) json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];

        $bare = $this->api('POST', '/api/v1/prompts', ['name' => 'No audio yet'], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) ($bare['csrf'] ?? $csrf);
        $this->api('PATCH', '/api/v1/prompts/' . $bare['prompt']['id'], [
            'name' => 'No audio yet',
            'agent_pick' => true,
        ], [], $csrf);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('15 seconds', (string) $this->client->getResponse()->getContent());

        $prompt = $this->api('POST', '/api/v1/prompts/tts', [
            'name' => 'Recording notice',
            'text' => 'This call may be recorded.',
            'voice' => 'test-voice-en',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $prompt['csrf'];
        $promptId = (string) $prompt['prompt']['id'];

        $plain = $this->api('POST', '/api/v1/prompts/tts', [
            'name' => 'Not for agents',
            'text' => 'Internal only.',
            'voice' => 'test-voice-en',
        ], [], $csrf);
        $csrf = (string) $plain['csrf'];
        $plainId = (string) $plain['prompt']['id'];

        $on = $this->api('PATCH', '/api/v1/prompts/' . $promptId, [
            'name' => 'Recording notice',
            'agent_pick' => true,
        ], [], $csrf);
        self::assertResponseIsSuccessful();
        self::assertTrue((bool) ($on['prompt']['agent_pick'] ?? false));
        $csrf = (string) $on['csrf'];

        $this->api('DELETE', '/api/v1/prompts/' . $promptId, [], [], $csrf);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Turn that off first', (string) $this->client->getResponse()->getContent());

        $ext = $this->api('POST', '/api/v1/extensions', [
            'number' => '1001',
            'display_name' => 'Agent',
        ], [], $csrf);
        $pass = (string) $ext['extension']['web_password'];
        $csrf = (string) ($ext['csrf'] ?? $csrf);

        $this->api('POST', '/api/v1/asterisk/apply', [], [], $csrf);
        self::assertResponseIsSuccessful();
        $dir = static::getContainer()->get(ConfigurationManager::class)->outputDirectory();
        $dp = (string) file_get_contents($dir . '/extensions_captain.conf');
        self::assertStringContainsString('[tenant-pick-lab-greet-agent]', $dp);
        self::assertStringContainsString('exten => ' . $promptId . ',1,Set(__CAPTAIN_GREET_OUT=', $dp);
        self::assertStringNotContainsString('exten => ' . $plainId . ',1,Set(__CAPTAIN_GREET_OUT=', $dp);

        $this->api('POST', '/api/v1/auth/logout', [], [], $csrf);
        $this->api('POST', '/api/v1/portal/login', [
            'login' => '1001@pick-lab',
            'password' => $pass,
        ], [], $this->csrfToken('portal'), 'portal');
        self::assertResponseIsSuccessful();

        $list = $this->api('GET', '/api/v1/portal/phone/announcements', [], [], null, 'portal');
        self::assertResponseIsSuccessful();
        $ids = array_column($list['items'] ?? [], 'id');
        self::assertContains($promptId, $ids);
        self::assertNotContains($plainId, $ids);

        $this->client->request('GET', '/api/v1/portal/phone/announcements/' . $promptId . '/audio', [], [], [
            'HTTP_X_CAPTAIN_SURFACE' => 'portal',
        ]);
        self::assertResponseIsSuccessful();

        $this->client->request('GET', '/api/v1/portal/phone/announcements/' . $plainId . '/audio', [], [], [
            'HTTP_X_CAPTAIN_SURFACE' => 'portal',
        ]);
        self::assertResponseStatusCodeSame(404);

        $this->client->request('GET', '/api/v1/prompts/' . $promptId . '/stream', [], [], [
            'HTTP_X_CAPTAIN_SURFACE' => 'portal',
        ]);
        self::assertSame(403, $this->client->getResponse()->getStatusCode());

        $this->api('PATCH', '/api/v1/prompts/' . $plainId, ['name' => 'Hijack', 'agent_pick' => true], [], null, 'portal');
        self::assertContains($this->client->getResponse()->getStatusCode(), [401, 403]);
    }

    public function testUploadCreateAndSameSaveUpdateKeepAgentPick(): void
    {
        $dir = sys_get_temp_dir() . '/captain-agent-pick-' . getmypid();
        @mkdir($dir, 0750, true);
        putenv('CAPTAIN_DATADIR=' . $dir);
        $_ENV['CAPTAIN_DATADIR'] = $dir;

        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) ($login['csrf'] ?? $this->csrfToken());
        $tenant = $this->api('POST', '/api/v1/tenants', ['name' => 'Pick Upload', 'slug' => 'pick-up'], [], $csrf);
        $csrf = (string) $tenant['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => (string) $tenant['tenant']['id']], [], $csrf);
        $csrf = (string) json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];

        $wav = $dir . '/create.wav';
        file_put_contents($wav, self::pcmWav());
        $this->client->request(
            'POST',
            '/api/v1/prompts',
            ['name' => 'Upload pick', 'agent_pick' => '1', 'csrf_token' => $csrf],
            ['file' => new \Symfony\Component\HttpFoundation\File\UploadedFile($wav, 'create.wav', 'audio/wav', null, true)],
            ['HTTP_X_CSRF_TOKEN' => $csrf],
        );
        self::assertResponseStatusCodeSame(201);
        $created = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertTrue((bool) ($created['prompt']['agent_pick'] ?? false));
        $csrf = (string) ($created['csrf'] ?? $csrf);

        $empty = $this->api('POST', '/api/v1/prompts', ['name' => 'Then upload'], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) ($empty['csrf'] ?? $csrf);
        $id = (string) $empty['prompt']['id'];
        $wav2 = $dir . '/update.wav';
        file_put_contents($wav2, self::pcmWav());
        $this->client->request(
            'POST',
            '/api/v1/prompts/' . $id,
            ['name' => 'Then upload', 'agent_pick' => '1', 'csrf_token' => $csrf],
            ['file' => new \Symfony\Component\HttpFoundation\File\UploadedFile($wav2, 'update.wav', 'audio/wav', null, true)],
            ['HTTP_X_CSRF_TOKEN' => $csrf],
        );
        self::assertResponseIsSuccessful();
        $updated = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertTrue((bool) ($updated['prompt']['agent_pick'] ?? false));
    }

    private static function pcmWav(): string
    {
        $pcm = str_repeat("\0\0", 8000);
        $data = strlen($pcm);

        return 'RIFF' . pack('V', 36 + $data) . 'WAVEfmt ' . pack('V', 16) . pack('v', 1) . pack('v', 1)
            . pack('V', 8000) . pack('V', 16000) . pack('v', 2) . pack('v', 16)
            . 'data' . pack('V', $data) . $pcm;
    }
}
