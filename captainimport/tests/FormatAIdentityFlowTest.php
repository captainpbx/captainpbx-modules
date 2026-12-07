<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Tests;

use CaptainPbx\CaptainCore\Jobs\JobExecutor;
use CaptainPbx\CaptainCore\Jobs\JobQueue;
use CaptainPbx\CaptainCore\Jobs\MemoryJobQueue;
use CaptainPbx\Tests\Support\ApiTestCase;

final class FormatAIdentityFlowTest extends ApiTestCase
{
    private ?string $dataDir = null;

    private mixed $prevDataDir = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prevDataDir = getenv('CAPTAIN_DATADIR');
        $this->dataDir = sys_get_temp_dir() . '/ci-a-' . bin2hex(random_bytes(4));
        mkdir($this->dataDir, 0700, true);
        putenv('CAPTAIN_DATADIR=' . $this->dataDir);
        $_ENV['CAPTAIN_DATADIR'] = $this->dataDir;
    }

    protected function tearDown(): void
    {
        if (is_string($this->prevDataDir) && $this->prevDataDir !== '') {
            putenv('CAPTAIN_DATADIR=' . $this->prevDataDir);
            $_ENV['CAPTAIN_DATADIR'] = $this->prevDataDir;
        } else {
            putenv('CAPTAIN_DATADIR');
            unset($_ENV['CAPTAIN_DATADIR']);
        }
        parent::tearDown();
    }

    public function testScanStageMapCountsAndMasksSecrets(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) ($login['csrf'] ?? $this->csrfToken());
        $tenant = $this->api('POST', '/api/v1/tenants', ['name' => 'Import A Flow', 'slug' => 'imp-a-flow'], [], $csrf);
        $csrf = (string) $tenant['csrf'];
        $selected = $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tenant['tenant']['id']], [], $csrf);
        $csrf = (string) $selected['csrf'];
        $created = $this->api('POST', '/api/v1/captainimport/jobs', [], [], $csrf);
        $csrf = (string) $created['csrf'];
        $id = (string) $created['job']['id'];
        $csrf = $this->uploadTar($id, $this->archive(), $csrf);
        $queue = static::getContainer()->get(JobQueue::class);
        self::assertInstanceOf(MemoryJobQueue::class, $queue);
        $queue->clear();
        $this->api('POST', '/api/v1/captainimport/jobs/' . $id . '/scan', ['source' => 'upload'], [], $csrf);
        self::assertResponseStatusCodeSame(202);
        $this->api('POST', '/api/v1/captainimport/jobs/' . $id . '/scan', ['source' => 'upload'], [], $csrf);
        self::assertSame(409, $this->client->getResponse()->getStatusCode());
        $this->drain($queue);

        $teams = $this->api('POST', '/api/v1/captainimport/jobs/' . $id . '/steps/teams/map', [], [], $csrf);
        self::assertResponseIsSuccessful();
        $people = $this->api('POST', '/api/v1/captainimport/jobs/' . $id . '/steps/people/map', [], [], $csrf);
        self::assertResponseIsSuccessful();
        $desks = $this->api('POST', '/api/v1/captainimport/jobs/' . $id . '/steps/desks/map', [], [], $csrf);
        self::assertResponseIsSuccessful();

        self::assertSame(3, $teams['mapped']['count'] ?? null);
        self::assertGreaterThanOrEqual(5, $people['mapped']['count'] ?? 0);
        self::assertGreaterThanOrEqual(4, $desks['mapped']['count'] ?? 0);

        $deskItems = $this->api('GET', '/api/v1/captainimport/jobs/' . $id . '/items?step=desks&per_page=100');
        self::assertArrayHasKey('total', $deskItems);
        $blob = json_encode($deskItems);
        self::assertIsString($blob);
        self::assertStringNotContainsString('sekrit', $blob);
        self::assertStringNotContainsString('1111', $blob);
        $kinds = [];
        foreach ($deskItems['items'] as $item) {
            $kinds[] = $item['kind'];
            if ($item['kind'] === 'device') {
                self::assertSame(['secret' => 'kept'], $item['payload']['secret'] ?? null);
            }
            if ($item['kind'] === 'vm_mailbox') {
                self::assertSame(['secret' => 'kept'], $item['payload']['pin'] ?? null);
            }
            if ($item['kind'] === 'extension') {
                self::assertArrayNotHasKey('vm_pin', $item['payload']);
            }
        }
        self::assertContains('extension', $kinds);
        self::assertContains('device', $kinds);
        self::assertContains('vm_mailbox', $kinds);
        self::assertContains('person', $kinds);

        $peopleItems = $this->api('GET', '/api/v1/captainimport/jobs/' . $id . '/items?step=people&per_page=100');
        $pk = array_column($peopleItems['items'], 'kind');
        self::assertContains('person_extension_link', $pk);
        self::assertContains('team_member', $pk);
        self::assertStringNotContainsString('$2y$', json_encode($peopleItems) ?: '');
    }

    private function drain(MemoryJobQueue $queue): void
    {
        $executor = static::getContainer()->get(JobExecutor::class);
        for ($i = 0; $i < 6; $i++) {
            foreach ($queue->all() as $job) {
                if (in_array((string) ($job['type_id'] ?? ''), ['captainimport.scan', 'captainimport.stage'], true)) {
                    try {
                        $executor->execute((string) $job['run_id']);
                    } catch (\Throwable) {
                    }
                }
            }
        }
    }

    private function uploadTar(string $jobId, string $bytes, string $csrf): string
    {
        $started = $this->api('POST', '/api/v1/captainimport/jobs/' . $jobId . '/uploads', [
            'filename' => 'a.tar',
            'size' => strlen($bytes),
            'chunk_size' => max(64, strlen($bytes)),
        ], [], $csrf);
        $csrf = (string) $started['csrf'];
        $uploadId = (string) $started['upload']['id'];
        $this->client->request(
            'PUT',
            '/api/v1/captainimport/uploads/' . $uploadId . '/chunks/0',
            [],
            [],
            [
                'HTTP_X_CSRF_TOKEN' => $csrf,
                'HTTP_X_CHUNK_SHA256' => hash('sha256', $bytes),
                'CONTENT_TYPE' => 'application/octet-stream',
            ],
            $bytes,
        );
        $csrf = (string) (json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'] ?? $csrf);
        $done = $this->api('POST', '/api/v1/captainimport/uploads/' . $uploadId . '/complete', [], [], $csrf);

        return (string) $done['csrf'];
    }

    private function archive(): string
    {
        $sql = "INSERT INTO `devices` (`id`,`tech`,`user`,`description`) VALUES ('1001','pjsip','1001','Poly');\n"
            . "INSERT INTO `sip` (`id`,`keyword`,`data`) VALUES "
            . "('1001','secret','sekrit'),('1001','transport','0.0.0.0-udp'),"
            . "('1001','dtmfmode','rfc2833'),('1001','allow','ulaw,alaw'),('1001','disallow','gsm');\n";
        $files = [
            'metadata.json' => '{"date":1,"version":"17.0.28"}',
            'modulejson/Core.json' => json_encode([
                'module' => 'core',
                'configs' => [
                    'Users' => [
                        'users' => [
                            ['extension' => '1001', 'name' => 'Front', 'outboundcid' => '"Front" <1001>', 'email' => 'front@example.com'],
                            ['extension' => '12', 'name' => 'Short'],
                        ],
                        'astdbConfigs' => ['1001' => ['dnd' => 'yes', 'callwaiting' => 'ENABLED']],
                    ],
                ],
            ], JSON_THROW_ON_ERROR),
            'modulejson/Userman.json' => json_encode([
                'module' => 'userman',
                'configs' => [
                    'usermantables' => [
                        'userman_users' => [
                            ['id' => '10', 'username' => 'jane.doe', 'displayname' => 'Jane', 'email' => 'jane@example.com', 'password' => '$2y$10$abcdefghijklmnopqrstuv', 'default_extension' => '1001'],
                            ['id' => '12', 'username' => 'office.admin', 'displayname' => 'Office', 'email' => 'a@example.com', 'password' => '$2a$10$abcdefghijklmnopqrstuv'],
                        ],
                        'userman_users_settings' => [
                            ['uid' => '12', 'key' => 'pbx_admin', 'val' => '1'],
                        ],
                        'userman_groups' => [
                            ['id' => '1', 'groupname' => 'Sales'],
                            ['id' => '2', 'groupname' => 'All Users'],
                            ['id' => '3', 'groupname' => 'Office'],
                        ],
                        'userman_groups_settings' => [
                            ['gid' => '3', 'key' => 'pbx_admin', 'val' => '1'],
                        ],
                        'userman_users_groups' => [
                            ['uid' => '10', 'gid' => '1'],
                        ],
                    ],
                ],
            ], JSON_THROW_ON_ERROR),
            'modulejson/Voicemail.json' => json_encode([
                'module' => 'voicemail',
                'configs' => [
                    'mailboxData' => [
                        'default' => [
                            '1001' => ['pwd' => '1111', 'name' => 'Front', 'email' => 'a@example.com'],
                        ],
                    ],
                    'voicemailConf' => [
                        'default' => [
                            '1001' => ['pwd' => '1111', 'name' => 'Front', 'email' => 'a@example.com'],
                        ],
                    ],
                ],
            ], JSON_THROW_ON_ERROR),
            'files/tmp/Devices_dump/Devices.sql' => $sql,
        ];

        return $this->ustar($files);
    }

    /**
     * @param array<string, string> $files
     */
    private function ustar(array $files): string
    {
        $out = '';
        foreach ($files as $name => $body) {
            $h = str_repeat("\0", 512);
            $len = strlen($name);
            for ($i = 0; $i < $len && $i < 100; $i++) {
                $h[$i] = $name[$i];
            }
            $h[100] = '0';
            $size = str_pad(decoct(strlen($body)), 11, '0', STR_PAD_LEFT) . "\0";
            for ($i = 0; $i < 12; $i++) {
                $h[124 + $i] = $size[$i];
            }
            $h[156] = '0';
            for ($i = 0; $i < 5; $i++) {
                $h[257 + $i] = 'ustar'[$i];
            }
            $sum = 0;
            for ($i = 0; $i < 512; $i++) {
                $sum += ($i >= 148 && $i < 156) ? 32 : ord($h[$i]);
            }
            $chk = str_pad(decoct($sum), 6, '0', STR_PAD_LEFT) . "\0 ";
            for ($i = 0; $i < 8; $i++) {
                $h[148 + $i] = $chk[$i];
            }
            $out .= $h . $body . str_repeat("\0", (512 - (strlen($body) % 512)) % 512);
        }

        return $out . str_repeat("\0", 1024);
    }
}
