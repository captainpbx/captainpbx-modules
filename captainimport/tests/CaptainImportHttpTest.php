<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Tests;

use CaptainPbx\CaptainCore\Jobs\JobExecutor;
use CaptainPbx\CaptainCore\Jobs\JobQueue;
use CaptainPbx\CaptainCore\Jobs\MemoryJobQueue;
use CaptainPbx\Tests\Support\ApiTestCase;

final class CaptainImportHttpTest extends ApiTestCase
{
    private ?string $dataDir = null;

    private mixed $prevDataDir = false;

    private ?string $lastTenantId = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prevDataDir = getenv('CAPTAIN_DATADIR');
        $this->dataDir = sys_get_temp_dir() . '/ci-import-' . bin2hex(random_bytes(4));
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
        if ($this->dataDir !== null && is_dir($this->dataDir)) {
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->dataDir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($it as $file) {
                $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
            }
            @rmdir($this->dataDir);
        }
        parent::tearDown();
    }

    public function testJobsRequireAuthAndTenant(): void
    {
        $this->api('GET', '/api/v1/captainimport/jobs');
        self::assertResponseStatusCodeSame(401);

        $this->createPlatformAdmin();
        $this->login('admin', 'correct-horse-battery');
        $this->api('GET', '/api/v1/captainimport/jobs');
        self::assertResponseStatusCodeSame(409);
    }

    public function testCreateListsAndCancelsJob(): void
    {
        $csrf = $this->asAdminInOrg('import-lab', 'Import Lab');
        $created = $this->api('POST', '/api/v1/captainimport/jobs', [], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        self::assertSame('open', $created['job']['status'] ?? null);
        self::assertSame('start', $created['job']['current_step'] ?? null);
        self::assertCount(17, $created['job']['steps'] ?? []);
        $csrf = (string) $created['csrf'];
        $id = (string) $created['job']['id'];

        $again = $this->api('POST', '/api/v1/captainimport/jobs', [], [], $csrf);
        self::assertResponseStatusCodeSame(409);

        $list = $this->api('GET', '/api/v1/captainimport/jobs');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $list['jobs'] ?? []);

        $got = $this->api('GET', '/api/v1/captainimport/jobs/' . $id);
        self::assertResponseIsSuccessful();
        $start = null;
        foreach ($got['job']['steps'] as $step) {
            if ($step['key'] === 'start') {
                $start = $step;
            }
        }
        self::assertSame('review', $start['status'] ?? null);

        $cancelled = $this->api('POST', '/api/v1/captainimport/jobs/' . $id . '/cancel', [], [], $csrf);
        self::assertResponseIsSuccessful();
        self::assertSame('cancelled', $cancelled['job']['status'] ?? null);
        $this->api('POST', '/api/v1/captainimport/jobs/' . $id . '/scan', ['source' => 'upload'], [], $csrf);
        self::assertSame(409, $this->client->getResponse()->getStatusCode());
    }

    public function testScanDetectsFormatAArchiveViaUpload(): void
    {
        $csrf = $this->asAdminInOrg('import-scan', 'Import Scan');
        $created = $this->api('POST', '/api/v1/captainimport/jobs', [], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $created['csrf'];
        $id = (string) $created['job']['id'];
        $tar = $this->miniFormatA();
        $csrf = $this->uploadAll($id, 'fixture.tar', $tar, $csrf);
        $queue = static::getContainer()->get(JobQueue::class);
        self::assertInstanceOf(MemoryJobQueue::class, $queue);
        $queue->clear();
        $scanned = $this->api('POST', '/api/v1/captainimport/jobs/' . $id . '/scan', [
            'source' => 'upload',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(202);
        self::assertArrayNotHasKey('path', $scanned['upload'] ?? []);
        $this->api('POST', '/api/v1/captainimport/jobs/' . $id . '/scan', ['source' => 'upload'], [], $csrf);
        self::assertSame(409, $this->client->getResponse()->getStatusCode());
        $this->drainImportJobs($queue);
        $got = $this->api('GET', '/api/v1/captainimport/jobs/' . $id);
        self::assertSame('A', $got['job']['detected']['format'] ?? null);
        self::assertContains('Core', $got['job']['detected']['modules'] ?? []);
        self::assertSame('found', $got['job']['current_step'] ?? null);

        $mapped = $this->api('POST', '/api/v1/captainimport/jobs/' . $id . '/steps/teams/map', [], [], $csrf);
        self::assertResponseIsSuccessful();
        self::assertSame('teams', $mapped['mapped']['step'] ?? null);
        $items = $this->api('GET', '/api/v1/captainimport/jobs/' . $id . '/items?step=teams');
        self::assertResponseIsSuccessful();
        self::assertIsArray($items['items'] ?? null);
    }

    public function testOrgACannotScanOrgBUpload(): void
    {
        $csrf = $this->asAdminInOrg('import-iso-a', 'Import Iso A');
        $aTenant = (string) $this->lastTenantId;
        $a = $this->api('POST', '/api/v1/captainimport/jobs', [], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $a['csrf'];
        $aId = (string) $a['job']['id'];

        $this->api('POST', '/api/v1/tenants', ['name' => 'Import Iso B', 'slug' => 'import-iso-b'], [], $csrf);
        $bTenant = json_decode((string) $this->client->getResponse()->getContent(), true);
        $csrf = (string) $bTenant['csrf'];
        $selected = $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $bTenant['tenant']['id']], [], $csrf);
        $csrf = (string) $selected['csrf'];
        $b = $this->api('POST', '/api/v1/captainimport/jobs', [], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $b['csrf'];
        $bId = (string) $b['job']['id'];
        $csrf = $this->uploadAll($bId, 'b.tar', $this->miniFormatA(), $csrf);

        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $aTenant], [], $csrf);
        $csrf = (string) json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $this->api('POST', '/api/v1/captainimport/jobs/' . $bId . '/scan', ['source' => 'upload'], [], $csrf);
        self::assertTrue(in_array($this->client->getResponse()->getStatusCode(), [403, 404], true));

        $this->api('POST', '/api/v1/captainimport/jobs/' . $aId . '/scan', ['source' => 'upload'], [], $csrf);
        self::assertSame(422, $this->client->getResponse()->getStatusCode());
    }

    public function testTenantIsolation(): void
    {
        $csrf = $this->asAdminInOrg('import-a', 'Import A');
        $a = $this->api('POST', '/api/v1/captainimport/jobs', [], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $id = (string) $a['job']['id'];
        $csrf = (string) $a['csrf'];

        $this->api('POST', '/api/v1/tenants', ['name' => 'Import B', 'slug' => 'import-b'], [], $csrf);
        $b = json_decode((string) $this->client->getResponse()->getContent(), true);
        $csrf = (string) $b['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $b['tenant']['id']], [], $csrf);
        $this->api('GET', '/api/v1/captainimport/jobs/' . $id);
        self::assertTrue(in_array($this->client->getResponse()->getStatusCode(), [403, 404], true));
        $list = $this->api('GET', '/api/v1/captainimport/jobs');
        self::assertSame([], $list['jobs'] ?? null);
    }

    private function asAdminInOrg(string $slug, string $name): string
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) ($login['csrf'] ?? $this->csrfToken());
        $tenant = $this->api('POST', '/api/v1/tenants', ['name' => $name, 'slug' => $slug], [], $csrf);
        $csrf = (string) $tenant['csrf'];
        $this->lastTenantId = (string) $tenant['tenant']['id'];
        $selected = $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $this->lastTenantId], [], $csrf);

        return (string) $selected['csrf'];
    }

    private function uploadAll(string $jobId, string $filename, string $bytes, string $csrf): string
    {
        $started = $this->api('POST', '/api/v1/captainimport/jobs/' . $jobId . '/uploads', [
            'filename' => $filename,
            'size' => strlen($bytes),
            'chunk_size' => max(64, strlen($bytes)),
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        self::assertArrayNotHasKey('path', $started['upload'] ?? []);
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
        self::assertResponseIsSuccessful();
        $csrf = (string) (json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'] ?? $csrf);
        $done = $this->api('POST', '/api/v1/captainimport/uploads/' . $uploadId . '/complete', [], [], $csrf);
        self::assertResponseIsSuccessful();
        self::assertSame('complete', $done['upload']['status'] ?? null);
        self::assertArrayNotHasKey('path', $done['upload'] ?? []);
        $this->client->request(
            'PUT',
            '/api/v1/captainimport/uploads/' . $uploadId . '/chunks/0',
            [],
            [],
            [
                'HTTP_X_CSRF_TOKEN' => (string) $done['csrf'],
                'HTTP_X_CHUNK_SHA256' => hash('sha256', $bytes),
                'CONTENT_TYPE' => 'application/octet-stream',
            ],
            $bytes,
        );
        self::assertSame(409, $this->client->getResponse()->getStatusCode());

        return (string) $done['csrf'];
    }

    private function drainImportJobs(MemoryJobQueue $queue): void
    {
        $executor = static::getContainer()->get(JobExecutor::class);
        $types = ['captainimport.scan', 'captainimport.stage'];
        for ($i = 0; $i < 4; $i++) {
            foreach ($queue->all() as $job) {
                if (in_array((string) ($job['type_id'] ?? ''), $types, true)) {
                    try {
                        $executor->execute((string) $job['run_id']);
                    } catch (\Throwable) {
                    }
                }
            }
        }
    }

    private function miniFormatA(): string
    {
        $files = [
            'metadata.json' => '{"date":1,"version":"17.0.28"}',
            'modulejson/Core.json' => '{"module":"core","configs":{}}',
        ];
        $out = '';
        foreach ($files as $name => $body) {
            $h = str_repeat("\0", 512);
            for ($i = 0, $n = strlen($name); $i < $n && $i < 100; $i++) {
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
