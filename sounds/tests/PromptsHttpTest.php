<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Sounds\Tests;

use CaptainPbx\Tests\Support\ApiTestCase;
use CaptainPbx\CaptainCore\Media\TenantMediaPaths;

final class PromptsHttpTest extends ApiTestCase
{
    public function testPromptCrudAndStream(): void
    {
        $dir = sys_get_temp_dir() . '/captain-prompts-test-' . getmypid();
        @mkdir($dir, 0750, true);
        putenv('CAPTAIN_DATADIR=' . $dir);
        $_ENV['CAPTAIN_DATADIR'] = $dir;

        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) ($login['csrf'] ?? $this->csrfToken());
        $tenant = $this->api('POST', '/api/v1/tenants', ['name' => 'Prompt Lab', 'slug' => 'prompt-lab'], [], $csrf);
        $csrf = (string) $tenant['csrf'];
        $tenantId = (string) $tenant['tenant']['id'];
        $selected = $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tenantId], [], $csrf);
        $csrf = (string) $selected['csrf'];

        $created = $this->api('POST', '/api/v1/prompts', [
            'name' => 'Welcome',
            'description' => 'Greeting',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        self::assertSame('Welcome', $created['prompt']['name'] ?? null);
        $csrf = (string) $created['csrf'];
        $id = (string) $created['prompt']['id'];

        $list = $this->api('GET', '/api/v1/prompts');
        self::assertResponseIsSuccessful();
        self::assertContains($id, array_column($list['prompts'], 'id'));

        // Place WAV under tenant path and mark metadata via multipart upload.
        $paths = new TenantMediaPaths();
        $promptDir = $paths->ensureDir($paths->promptsDir($tenantId, $id));
        $wav = $promptDir . '/upload.wav';
        file_put_contents($wav, "RIFF" . pack('V', 36) . "WAVEfmt " . pack('V', 16) . pack('v', 1) . pack('v', 1) . pack('V', 8000) . pack('V', 16000) . pack('v', 2) . pack('v', 16) . "data" . pack('V', 0));

        $this->client->request(
            'POST',
            '/api/v1/prompts/' . $id,
            ['name' => 'Welcome', 'description' => 'Greeting', 'csrf_token' => $csrf],
            ['file' => new \Symfony\Component\HttpFoundation\File\UploadedFile($wav, 'upload.wav', 'audio/wav', null, true)],
            ['HTTP_X_CSRF_TOKEN' => $csrf],
        );
        self::assertResponseIsSuccessful();
        $body = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertTrue((bool) ($body['prompt']['has_audio'] ?? false));
        $csrf = (string) ($body['csrf'] ?? $csrf);

        $this->client->request('GET', '/api/v1/prompts/' . $id . '/stream');
        self::assertResponseIsSuccessful();

        $this->api('DELETE', '/api/v1/prompts/' . $id, [], [], $csrf);
        self::assertResponseIsSuccessful();
    }
}
