<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Moh\Tests;

use CaptainPbx\Tests\Support\ApiTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class MohHttpTest extends ApiTestCase
{
    public function testMohClassFileAndConfigFragment(): void
    {
        $dir = sys_get_temp_dir() . '/captain-moh-test-' . getmypid();
        @mkdir($dir, 0750, true);
        putenv('CAPTAIN_DATADIR=' . $dir);
        $_ENV['CAPTAIN_DATADIR'] = $dir;

        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) ($login['csrf'] ?? $this->csrfToken());
        $tenant = $this->api('POST', '/api/v1/tenants', ['name' => 'Moh Lab', 'slug' => 'moh-lab'], [], $csrf);
        $csrf = (string) $tenant['csrf'];
        $selected = $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tenant['tenant']['id']], [], $csrf);
        $csrf = (string) $selected['csrf'];

        $wav = $dir . '/hold.wav';
        $data = str_repeat("\0", 160);
        $hdr = pack(
            'a4Va4a4VvvVVvva4V',
            'RIFF',
            36 + strlen($data),
            'WAVE',
            'fmt ',
            16,
            1,
            1,
            8000,
            16000,
            2,
            16,
            'data',
            strlen($data),
        );
        file_put_contents($wav, $hdr . $data);
        $upload = new UploadedFile($wav, 'hold.wav', 'audio/wav', null, true);

        $this->client->request(
            'POST',
            '/api/v1/moh/classes',
            [
                'name' => 'Default hold',
                'class_key' => 'default',
                'is_default' => '1',
                'enabled' => '1',
                'sort' => 'random',
                'csrf_token' => $csrf,
            ],
            ['file' => $upload],
            ['HTTP_X_CSRF_TOKEN' => $csrf],
        );
        self::assertResponseStatusCodeSame(201);
        $created = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($created);
        $csrf = (string) ($created['csrf'] ?? $csrf);
        $class = $created['class'] ?? [];
        self::assertIsArray($class);
        self::assertStringStartsWith('t-moh-lab-', (string) ($class['asterisk_class'] ?? ''));
        self::assertTrue((bool) ($class['is_default'] ?? false));
        self::assertSame('random', (string) ($class['sort'] ?? ''));
        self::assertCount(1, $class['files'] ?? []);
        $stored = (string) ($class['directory'] ?? '') . '/' . (string) ($class['files'][0]['filename'] ?? '');
        self::assertFileExists($stored);
        self::assertSame(0755, fileperms((string) ($class['directory'] ?? '')) & 0777);
        self::assertSame(0644, fileperms($stored) & 0777);

        $this->api('POST', '/api/v1/asterisk/apply', [], [], $csrf);
        self::assertResponseIsSuccessful();
        $conf = (string) file_get_contents('/tmp/captain-asterisk-test/musiconhold_captain.conf');
        self::assertStringContainsString('mode=files', $conf);
        self::assertStringContainsString('t-moh-lab-', $conf);
        self::assertStringContainsString('sort=random', $conf);
    }
}
