<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Tests;

use CaptainPbx\CaptainCore\Jobs\JobExecutor;
use CaptainPbx\CaptainCore\Jobs\JobQueue;
use CaptainPbx\CaptainCore\Jobs\MemoryJobQueue;
use CaptainPbx\Tests\Support\ApiTestCase;

final class Block7ApplyFlowTest extends ApiTestCase
{
    private ?string $dataDir = null;

    private mixed $prevDataDir = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->installModule('captainimport');
        $this->prevDataDir = getenv('CAPTAIN_DATADIR');
        $this->dataDir = sys_get_temp_dir() . '/ci-b7-' . bin2hex(random_bytes(4));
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

    public function testSoundsTrunksAndOutboundApplyRetryUndoAndStayInOneOrg(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) ($login['csrf'] ?? $this->csrfToken());
        $tenant = $this->api('POST', '/api/v1/tenants', ['name' => 'Import Block7', 'slug' => 'imp-b7'], [], $csrf);
        $csrf = (string) $tenant['csrf'];
        $tenantId = (string) $tenant['tenant']['id'];
        $selected = $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tenantId], [], $csrf);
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
        $this->drain($queue);

        $this->api('POST', '/api/v1/captainimport/jobs/' . $id . '/steps/sounds/map', [], [], $csrf);
        $this->api('POST', '/api/v1/captainimport/jobs/' . $id . '/steps/trunks/map', [], [], $csrf);
        $this->api('POST', '/api/v1/captainimport/jobs/' . $id . '/steps/outbound/map', [], [], $csrf);
        $trunkItems = $this->api('GET', '/api/v1/captainimport/jobs/' . $id . '/items?step=trunks&per_page=20')['items'] ?? [];
        $masked = false;
        foreach ($trunkItems as $item) {
            $secret = $item['payload']['secret'] ?? null;
            if (is_array($secret)) {
                self::assertSame('kept', $secret['secret'] ?? null);
                $masked = true;
            }
            self::assertNotSame('kept-secret-a', $secret);
        }
        self::assertTrue($masked);

        $csrf = $this->approve($id, 'sounds', $csrf, $queue);
        $csrf = $this->approve($id, 'trunks', $csrf, $queue);
        $csrf = $this->approve($id, 'outbound', $csrf, $queue);

        $prompts = $this->api('GET', '/api/v1/prompts')['prompts'] ?? [];
        $ready = array_values(array_filter($prompts, static fn (array $row): bool => ($row['status'] ?? '') === 'ready'));
        self::assertCount(1, $ready);
        self::assertTrue(!empty($ready[0]['has_audio']) || ($ready[0]['filename'] ?? '') === 'prompt.wav');
        $promptFile = $this->dataDir . '/tenants/' . $tenantId . '/prompts/' . $ready[0]['id'] . '/prompt.wav';
        self::assertFileExists($promptFile);

        $classes = $this->api('GET', '/api/v1/moh/classes')['classes'] ?? [];
        $byKey = [];
        foreach ($classes as $row) {
            $byKey[(string) ($row['class_key'] ?? '')] = $row;
        }
        self::assertArrayHasKey('default', $byKey);
        self::assertSame([], $byKey['default']['files'] ?? null);
        self::assertArrayHasKey('lobby', $byKey);
        self::assertCount(1, $byKey['lobby']['files'] ?? []);
        self::assertSame('welcome.wav', $byKey['lobby']['files'][0]['filename'] ?? '');
        $classFile = $this->dataDir . '/tenants/' . $tenantId . '/moh/' . $byKey['lobby']['id'] . '/welcome.wav';
        self::assertFileExists($classFile);

        $announcements = $this->api('GET', '/api/v1/announcements')['announcements'] ?? [];
        self::assertCount(1, $announcements);

        $trunks = $this->api('GET', '/api/v1/trunks')['trunks'] ?? [];
        // Carrier registers out; Gateway signs in here with the trunk name as its login (username left blank).
        self::assertCount(2, $trunks);
        usort($trunks, static fn (array $a, array $b): int => strcmp((string) $a['name'], (string) $b['name']));
        self::assertSame('Carrier', $trunks[0]['name']);
        self::assertSame('Gateway', $trunks[1]['name']);
        self::assertSame('receive', $trunks[1]['registration']);
        self::assertSame('Gateway', $trunks[1]['username']);
        self::assertFalse((bool) $trunks[1]['enabled']);
        self::assertSame(5080, (int) $trunks[0]['port']);
        self::assertSame('tcp', $trunks[0]['transport']);
        self::assertSame('rfc4733', $trunks[0]['dtmf_mode']);
        self::assertNull($trunks[0]['secret']);
        $revealed = $this->api('GET', '/api/v1/trunks/' . $trunks[0]['id'] . '?reveal=1')['trunk'] ?? [];
        self::assertSame('kept-secret-a', $revealed['secret'] ?? '');
        self::assertSame('Dial prefix 9', $trunks[0]['notes'] ?? '');

        $routes = $this->api('GET', '/api/v1/outbound-routes')['routes'] ?? [];
        self::assertCount(1, $routes);
        self::assertFalse((bool) $trunks[0]['enabled']);
        self::assertContains((string) $trunks[0]['id'], array_map('strval', $routes[0]['trunk_ids'] ?? []));
        $golive = $this->api('GET', '/api/v1/captainimport/jobs/' . $id . '/golive');
        self::assertEqualsCanonicalizing(['Carrier', 'Gateway'], array_column($golive['trunks_off'], 'name'));
        $on = $this->api('PATCH', '/api/v1/trunks/' . $trunks[0]['id'], ['enabled' => true], [], $csrf);
        self::assertResponseIsSuccessful();
        $csrf = (string) ($on['csrf'] ?? $csrf);
        self::assertSame(['Gateway'], array_column($this->api('GET', '/api/v1/captainimport/jobs/' . $id . '/golive')['trunks_off'], 'name'));
        $policies = $this->api('GET', '/api/v1/calling-policy')['policies'] ?? [];
        self::assertCount(1, $policies);

        $retry = $this->api('POST', '/api/v1/captainimport/jobs/' . $id . '/steps/sounds/retry', [], [], $csrf);
        $csrf = (string) ($retry['csrf'] ?? $csrf);
        $this->drain($queue);
        $retry = $this->api('POST', '/api/v1/captainimport/jobs/' . $id . '/steps/trunks/retry', [], [], $csrf);
        $csrf = (string) ($retry['csrf'] ?? $csrf);
        $this->drain($queue);
        $retry = $this->api('POST', '/api/v1/captainimport/jobs/' . $id . '/steps/outbound/retry', [], [], $csrf);
        $csrf = (string) ($retry['csrf'] ?? $csrf);
        $this->drain($queue);
        self::assertCount(1, $this->api('GET', '/api/v1/prompts')['prompts'] ?? []);
        self::assertCount(2, $this->api('GET', '/api/v1/moh/classes')['classes'] ?? []);
        self::assertCount(2, $this->api('GET', '/api/v1/trunks')['trunks'] ?? []);
        self::assertCount(1, $this->api('GET', '/api/v1/outbound-routes')['routes'] ?? []);
        self::assertCount(1, $this->api('GET', '/api/v1/calling-policy')['policies'] ?? []);

        $other = $this->api('POST', '/api/v1/tenants', ['name' => 'Import Other', 'slug' => 'imp-b7b'], [], $csrf);
        $csrf = (string) $other['csrf'];
        $selected = $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => (string) $other['tenant']['id']], [], $csrf);
        $csrf = (string) $selected['csrf'];
        self::assertSame([], $this->api('GET', '/api/v1/prompts')['prompts'] ?? null);
        self::assertSame([], $this->api('GET', '/api/v1/moh/classes')['classes'] ?? null);
        self::assertSame([], $this->api('GET', '/api/v1/trunks')['trunks'] ?? null);
        self::assertSame([], $this->api('GET', '/api/v1/outbound-routes')['routes'] ?? null);
        self::assertSame([], $this->api('GET', '/api/v1/calling-policy')['policies'] ?? null);

        $selected = $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tenantId], [], $csrf);
        $csrf = (string) $selected['csrf'];
        $csrf = $this->undo($id, 'outbound', $csrf, $queue);
        $csrf = $this->undo($id, 'trunks', $csrf, $queue);
        $csrf = $this->undo($id, 'sounds', $csrf, $queue);
        self::assertSame([], $this->api('GET', '/api/v1/prompts')['prompts'] ?? null);
        self::assertSame([], $this->api('GET', '/api/v1/announcements')['announcements'] ?? null);
        self::assertSame([], $this->api('GET', '/api/v1/moh/classes')['classes'] ?? null);
        self::assertSame([], $this->api('GET', '/api/v1/trunks')['trunks'] ?? null);
        self::assertSame([], $this->api('GET', '/api/v1/outbound-routes')['routes'] ?? null);
        self::assertSame([], $this->api('GET', '/api/v1/calling-policy')['policies'] ?? null);
        self::assertFileDoesNotExist($promptFile);
        self::assertFileDoesNotExist($classFile);
    }

    private function drain(MemoryJobQueue $queue): void
    {
        $executor = static::getContainer()->get(JobExecutor::class);
        $last = null;
        for ($i = 0; $i < 12; $i++) {
            foreach ($queue->all() as $job) {
                if (in_array((string) ($job['type_id'] ?? ''), ['captainimport.scan', 'captainimport.stage', 'captainimport.apply_step', 'captainimport.undo'], true)) {
                    try {
                        $executor->execute((string) $job['run_id']);
                    } catch (\Throwable $e) {
                        $last = $e;
                    }
                }
            }
        }
        if ($last !== null) {
            throw $last;
        }
    }

    private function approve(string $jobId, string $step, string $csrf, MemoryJobQueue $queue): string
    {
        $checked = $this->api('POST', '/api/v1/captainimport/jobs/' . $jobId . '/steps/' . $step . '/validate', [], [], $csrf);
        $csrf = (string) ($checked['csrf'] ?? $csrf);
        $res = $this->api('POST', '/api/v1/captainimport/jobs/' . $jobId . '/steps/' . $step . '/approve', [], [], $csrf);
        if ($this->client->getResponse()->getStatusCode() !== 200) {
            self::fail($step . ' approve: ' . json_encode($checked));
        }
        $this->drain($queue);

        return (string) ($res['csrf'] ?? $csrf);
    }

    private function undo(string $jobId, string $step, string $csrf, MemoryJobQueue $queue): string
    {
        $res = $this->api('POST', '/api/v1/captainimport/jobs/' . $jobId . '/steps/' . $step . '/undo', [], [], $csrf);
        self::assertResponseIsSuccessful();
        $this->drain($queue);

        return (string) ($res['csrf'] ?? $csrf);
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
        $wav = "RIFF$\x00\x00\x00WAVEfmt \x10\x00\x00\x00\x01\x00\x01\x00@\x1f\x00\x00\x80>\x00\x00\x02\x00\x10\x00data\x00\x00\x00\x00";
        $files = [
            'metadata.json' => '{"date":1,"version":"17.0.21"}',
            'modulejson/Recordings.json' => json_encode([
                'module' => 'recordings',
                'configs' => [
                    'data' => [[
                        'id' => '4',
                        'displayname' => 'Hours',
                        'filename' => 'custom/hello',
                        'missing' => '1',
                    ]],
                ],
            ], JSON_THROW_ON_ERROR),
            'modulejson/Announcement.json' => json_encode([
                'module' => 'announcement',
                'configs' => [
                    'data' => [[
                        'announcement_id' => '8',
                        'description' => 'Closed',
                        'recording_id' => '4',
                        'allowskip' => '1',
                    ]],
                ],
            ], JSON_THROW_ON_ERROR),
            'modulejson/Music.json' => json_encode([
                'module' => 'music',
                'configs' => [
                    'data' => [[
                        'id' => '1',
                        'category' => 'Default',
                        'type' => 'files',
                    ]],
                ],
            ], JSON_THROW_ON_ERROR),
            'modulejson/Core.json' => json_encode([
                'module' => 'core',
                'configs' => [
                    'Trunks' => [
                        'trunks' => [
                            [
                                'trunkid' => '1',
                                'tech' => 'pjsip',
                                'name' => 'Carrier',
                                'disabled' => 'off',
                                'outcid' => '15550001111',
                                'keepcid' => 'on',
                                'maxchans' => '4',
                                'dialoutprefix' => '9',
                            ],
                            [
                                'trunkid' => '2',
                                'tech' => 'pjsip',
                                'name' => 'Gateway',
                                'disabled' => 'off',
                            ],
                        ],
                        'techTables' => [
                            'pjsip' => [
                                ['id' => '1', 'keyword' => 'sip_server', 'data' => 'sip.example.test'],
                                ['id' => '1', 'keyword' => 'sip_server_port', 'data' => '5080'],
                                ['id' => '1', 'keyword' => 'transport', 'data' => 'tcp'],
                                ['id' => '1', 'keyword' => 'username', 'data' => 'line'],
                                ['id' => '1', 'keyword' => 'secret', 'data' => 'kept-secret-a'],
                                ['id' => '1', 'keyword' => 'registration', 'data' => 'send'],
                                ['id' => '1', 'keyword' => 'dtmfmode', 'data' => 'auto'],
                                ['id' => '2', 'keyword' => 'registration', 'data' => 'receive'],
                                ['id' => '2', 'keyword' => 'secret', 'data' => 'kept-secret-b'],
                            ],
                        ],
                        'dialpatterns' => [],
                    ],
                    'Routing' => [[
                        'route_id' => '1',
                        'name' => 'Local',
                        'emergency_route' => '1',
                        'password' => '1234',
                        'patterns' => [[
                            'match_pattern_prefix' => '',
                            'match_pattern_pass' => 'NXXNXXXXXX',
                            'prepend_digits' => '',
                        ]],
                        'trunks' => [1],
                    ]],
                ],
            ], JSON_THROW_ON_ERROR),
            'files/var/lib/asterisk/sounds/en_GB/custom/hello.wav' => $wav,
            'files/var/lib/asterisk/moh/macroform-cold_day.wav' => $wav,
            'files/var/lib/asterisk/moh/LICENSE-asterisk-moh-opsound-wav' => "license\n",
            'files/var/lib/asterisk/moh/Lobby/welcome.wav' => $wav,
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
