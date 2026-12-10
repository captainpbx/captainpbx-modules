<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Tests;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Jobs\JobExecutor;
use CaptainPbx\CaptainCore\Jobs\JobQueue;
use CaptainPbx\CaptainCore\Jobs\MemoryJobQueue;
use CaptainPbx\CaptainCore\Security\SecretBox;
use CaptainPbx\Modules\CaptainImport\Jobs\ImportCleanupHandler;
use CaptainPbx\Modules\CaptainImport\Service\ImportItemSecrets;
use CaptainPbx\Modules\CaptainImport\Service\ImportUndoService;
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

    public function testDeleteJobRemovesWorkingFolder(): void
    {
        $csrf = $this->asAdminInOrg('import-del', 'Import Delete');
        $created = $this->api('POST', '/api/v1/captainimport/jobs', [], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $created['csrf'];
        $id = (string) $created['job']['id'];
        $csrf = $this->uploadAll($id, 'tiny.tar', $this->miniFormatA(), $csrf);
        $dir = $this->dataDir . '/import/' . $id;
        self::assertDirectoryExists($dir);
        file_put_contents($dir . '/staging.sqlite', 'secrets');
        $deleted = $this->api('DELETE', '/api/v1/captainimport/jobs/' . $id, [], [], $csrf);
        self::assertResponseIsSuccessful();
        self::assertDirectoryDoesNotExist($dir);
        $this->api('GET', '/api/v1/captainimport/jobs/' . $id);
        self::assertSame(404, $this->client->getResponse()->getStatusCode());

        $orphan = $this->dataDir . '/import/01ARZ3NDEKTSV4RRFFQ69G5FAV';
        mkdir($orphan, 0700, true);
        file_put_contents($orphan . '/staging.sqlite', 'secrets');
        $kept = $this->api('POST', '/api/v1/captainimport/jobs', [], [], (string) $deleted['csrf']);
        self::assertResponseStatusCodeSame(201);
        $keptId = (string) $kept['job']['id'];
        $keptDir = $this->dataDir . '/import/' . $keptId;
        mkdir($keptDir, 0700, true);
        $removed = static::getContainer()->get(ImportCleanupHandler::class)->handle('test', 'platform');
        self::assertSame('removed=1', $removed);
        self::assertDirectoryDoesNotExist($orphan);
        self::assertDirectoryExists($keptDir);
    }

    public function testTruncatedArchiveFailsTheJobAndAlerts(): void
    {
        $csrf = $this->asAdminInOrg('import-cut', 'Import Cut');
        $created = $this->api('POST', '/api/v1/captainimport/jobs', [], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $created['csrf'];
        $id = (string) $created['job']['id'];
        $csrf = $this->uploadAll($id, 'cut.tar', substr($this->miniFormatA(), 0, 200), $csrf);
        $queue = static::getContainer()->get(JobQueue::class);
        self::assertInstanceOf(MemoryJobQueue::class, $queue);
        $queue->clear();
        $this->api('POST', '/api/v1/captainimport/jobs/' . $id . '/scan', ['source' => 'upload'], [], $csrf);
        self::assertResponseStatusCodeSame(202);
        $this->drainImportJobs($queue);
        $got = $this->api('GET', '/api/v1/captainimport/jobs/' . $id);
        self::assertSame('failed', $got['job']['status'] ?? null);
        $found = null;
        foreach ($got['job']['steps'] as $step) {
            if ($step['key'] === 'found') {
                $found = $step;
            }
        }
        $message = 'The backup file is incomplete. Copy it again and check its size.';
        self::assertSame('failed', $found['status'] ?? null);
        self::assertSame($message, $found['error'] ?? null);
        $notes = $this->api('GET', '/api/v1/captaincore/notifications');
        self::assertResponseIsSuccessful();
        $bodies = array_map(static fn (array $row): string => (string) ($row['body'] ?? ''), $notes['notifications'] ?? []);
        self::assertContains($message, $bodies);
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

    public function testSshSecretStaysEncryptedAndOtherOrgsCannotSeeIt(): void
    {
        $secret = 'synthetic-secret';
        $csrf = $this->asAdminInOrg('import-ssh-a', 'Import SSH A');
        $created = $this->api('POST', '/api/v1/captainimport/jobs', [], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $id = (string) $created['job']['id'];
        $csrf = (string) $created['csrf'];
        $owner = (string) $this->lastTenantId;

        $saved = $this->api('POST', '/api/v1/captainimport/jobs/' . $id . '/ssh', [
            'host' => 'pbx.example.com',
            'port' => 22,
            'user' => 'backup',
            'auth' => 'password',
            'password' => $secret,
        ], [], $csrf);
        self::assertResponseIsSuccessful();
        $body = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString($secret, $body);
        self::assertSame('pbx.example.com', $saved['ssh']['host'] ?? null);

        $job = $this->api('GET', '/api/v1/captainimport/jobs/' . $id);
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString($secret, (string) $this->client->getResponse()->getContent());
        self::assertArrayNotHasKey('password', $job['job']['settings']['ssh'] ?? []);

        $row = static::getContainer()->get(RecordsFactory::class)
            ->tenant('captainimport_jobs', TenantContext::forTenant($owner))
            ->find($id);
        self::assertIsArray($row);
        self::assertStringStartsWith('enc:v1:', (string) ($row['ssh_enc'] ?? ''));
        $plain = json_decode(static::getContainer()->get(SecretBox::class)->decrypt((string) $row['ssh_enc']), true);
        self::assertSame($secret, $plain['secret'] ?? null);

        $early = $this->api('POST', '/api/v1/captainimport/jobs/' . $id . '/sync', [], [], (string) $saved['csrf']);
        self::assertSame(422, $this->client->getResponse()->getStatusCode());
        self::assertStringNotContainsString($secret, (string) $this->client->getResponse()->getContent());
        self::assertSame('confirm', $early['fields']['host_key'][0] ?? null);

        $pulled = $this->api('POST', '/api/v1/captainimport/jobs/' . $id . '/ssh/pull', [], [], (string) ($early['csrf'] ?? $saved['csrf']));
        self::assertSame(422, $this->client->getResponse()->getStatusCode());
        self::assertStringNotContainsString($secret, (string) $this->client->getResponse()->getContent());
        self::assertSame('confirm', $pulled['fields']['host_key'][0] ?? null);

        $this->api('POST', '/api/v1/tenants', ['name' => 'Import SSH B', 'slug' => 'import-ssh-b'], [], (string) ($pulled['csrf'] ?? $saved['csrf']));
        $other = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $other['tenant']['id']], [], (string) $other['csrf']);
        $this->api('GET', '/api/v1/captainimport/jobs/' . $id);
        self::assertSame(404, $this->client->getResponse()->getStatusCode());
        $this->api('POST', '/api/v1/captainimport/jobs/' . $id . '/ssh', [
            'host' => 'pbx.example.com',
            'port' => 22,
            'user' => 'backup',
            'auth' => 'password',
            'password' => $secret,
        ], [], (string) (json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'] ?? $other['csrf']));
        self::assertSame(404, $this->client->getResponse()->getStatusCode());
        self::assertStringNotContainsString($secret, (string) $this->client->getResponse()->getContent());
    }

    public function testCancelKeepsRowsUntilRetention(): void
    {
        $csrf = $this->asAdminInOrg('import-cancel', 'Import Cancel');
        $created = $this->api('POST', '/api/v1/captainimport/jobs', [], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $id = (string) $created['job']['id'];
        $csrf = (string) $created['csrf'];
        $ctx = TenantContext::forTenant((string) $this->lastTenantId);
        $factory = static::getContainer()->get(RecordsFactory::class);
        $factory->tenant('captainimport_items', $ctx)->insert([
            'job_id' => $id,
            'step_key' => 'teams',
            'kind' => 'team',
            'source_key' => 'team:synthetic',
            'natural_key' => 'team:synthetic',
            'payload_enc' => null,
            'existing_id' => null,
            'status' => 'done',
            'issues_json' => null,
            'order_key' => '1',
            'payload_hash' => null,
        ]);
        $factory->tenant('captainimport_ledger', $ctx)->insert([
            'job_id' => $id,
            'step_key' => 'teams',
            'kind' => 'team',
            'source_key' => 'team:synthetic',
            'captain_id' => '01ARZ3NDEKTSV4RRFFQ69G5FAV',
            'action' => 'created',
            'snapshot_enc' => null,
            'payload_hash' => null,
        ]);
        $factory->tenant('captainimport_decisions', $ctx)->insert([
            'job_id' => $id,
            'source_key' => 'team:synthetic',
            'decision_json' => json_encode(['include' => true], JSON_THROW_ON_ERROR),
            'updated_by' => null,
        ]);
        $dir = $this->dataDir . '/import/' . $id;
        mkdir($dir . '/report', 0700, true);
        file_put_contents($dir . '/report/import.pdf', "%PDF-1.4\n");
        file_put_contents($dir . '/staging.sqlite', 'synthetic');
        file_put_contents($dir . '/history.txt', 'synthetic');

        $cancelled = $this->api('POST', '/api/v1/captainimport/jobs/' . $id . '/cancel', [], [], $csrf);
        self::assertResponseIsSuccessful();
        self::assertSame('cancelled', $cancelled['job']['status'] ?? null);
        self::assertNotSame('', (string) ($cancelled['job']['settings']['retention_until'] ?? ''));
        self::assertFileDoesNotExist($dir . '/staging.sqlite');
        self::assertFileExists($dir . '/report/import.pdf');
        self::assertFileExists($dir . '/history.txt');
        self::assertCount(1, $factory->tenant('captainimport_items', $ctx)->where(['job_id' => $id]));
        self::assertCount(1, $factory->tenant('captainimport_ledger', $ctx)->where(['job_id' => $id]));
        self::assertCount(1, $factory->tenant('captainimport_decisions', $ctx)->where(['job_id' => $id]));

        $handler = static::getContainer()->get(ImportCleanupHandler::class);
        $handler->handle('run', '');
        self::assertFileExists($dir . '/history.txt');
        self::assertCount(1, $factory->tenant('captainimport_items', $ctx)->where(['job_id' => $id]));

        $row = $factory->tenant('captainimport_jobs', $ctx)->find($id);
        self::assertIsArray($row);
        $settings = json_decode((string) $row['settings_json'], true);
        self::assertIsArray($settings);
        $settings['retention_until'] = gmdate('Y-m-d H:i:s', time() - 120);
        $factory->tenant('captainimport_jobs', $ctx)->update($id, [
            'settings_json' => json_encode($settings, JSON_THROW_ON_ERROR),
        ]);
        $handler->handle('run', '');
        self::assertSame([], $factory->tenant('captainimport_items', $ctx)->where(['job_id' => $id]));
        self::assertSame([], $factory->tenant('captainimport_ledger', $ctx)->where(['job_id' => $id]));
        self::assertSame([], $factory->tenant('captainimport_decisions', $ctx)->where(['job_id' => $id]));
        self::assertFileExists($dir . '/report/import.pdf');
        self::assertFileDoesNotExist($dir . '/history.txt');
    }

    public function testGoliveReportStaysInsideOneOrg(): void
    {
        $secret = 'synthetic-sip-secret';
        $csrf = $this->asAdminInOrg('import-golive', 'Import Golive');
        $created = $this->api('POST', '/api/v1/captainimport/jobs', [], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $id = (string) $created['job']['id'];
        $csrf = (string) $created['csrf'];
        $owner = (string) $this->lastTenantId;
        $ctx = TenantContext::forTenant($owner);
        $factory = static::getContainer()->get(RecordsFactory::class);
        $secrets = static::getContainer()->get(ImportItemSecrets::class);
        $factory->tenant('captainimport_items', $ctx)->insert([
            'job_id' => $id,
            'step_key' => 'desks',
            'kind' => 'device',
            'source_key' => 'dev:synthetic',
            'natural_key' => 'dev:4101',
            'payload_enc' => $secrets->encrypt([
                'username' => 'synthetic-phone',
                'mac' => '00:11:22:33:44:55',
                'model' => 'Deskset',
                'secret' => $secret,
            ]),
            'existing_id' => null,
            'status' => 'done',
            'issues_json' => null,
            'order_key' => '1',
            'payload_hash' => null,
        ]);
        $factory->tenant('captainimport_items', $ctx)->insert([
            'job_id' => $id,
            'step_key' => 'handling',
            'kind' => 'feature_code',
            'source_key' => 'skip:synthetic',
            'natural_key' => 'skip:synthetic',
            'payload_enc' => $secrets->encrypt(['code' => '*00']),
            'existing_id' => null,
            'status' => 'skip',
            'issues_json' => json_encode([['severity' => 'warning', 'code' => 'feature_unknown']], JSON_THROW_ON_ERROR),
            'order_key' => '2',
            'payload_hash' => null,
        ]);
        $pull = $this->dataDir . '/import/' . $id . '/pull';
        mkdir($pull, 0700, true);
        file_put_contents($pull . '/extensions_custom.conf', "SYNTHETIC-DIALPLAN-BODY\n");
        file_put_contents($this->dataDir . '/import/' . $id . '/staging.sqlite', 'synthetic');
        file_put_contents($this->dataDir . '/import/' . $id . '/upload.bin', 'synthetic');

        $saved = $this->api('POST', '/api/v1/captainimport/jobs/' . $id . '/checklist', [
            'key' => 'phones',
            'checked' => true,
        ], [], $csrf);
        self::assertResponseIsSuccessful();
        self::assertTrue(($saved['job']['settings']['checklist']['phones'] ?? false) === true);
        self::assertStringNotContainsString($secret, (string) $this->client->getResponse()->getContent());
        $csrf = (string) $saved['csrf'];

        $bad = $this->api('POST', '/api/v1/captainimport/jobs/' . $id . '/checklist', [
            'key' => 'not-a-field',
            'checked' => true,
        ], [], $csrf);
        self::assertSame(422, $this->client->getResponse()->getStatusCode());
        $csrf = (string) ($bad['csrf'] ?? $csrf);

        $live = $this->api('GET', '/api/v1/captainimport/jobs/' . $id . '/golive');
        self::assertResponseIsSuccessful();
        self::assertSame(1, $live['created'] ?? null);
        self::assertSame(1, $live['skipped'] ?? null);
        self::assertSame(1, $live['warnings'] ?? null);
        self::assertTrue(($live['checklist']['phones'] ?? false) === true);

        $json = $this->api('GET', '/api/v1/captainimport/jobs/' . $id . '/report');
        self::assertResponseIsSuccessful();
        $raw = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('synthetic-phone', $raw);
        self::assertStringContainsString('extensions_custom.conf', $raw);
        self::assertStringNotContainsString($secret, $raw);
        self::assertStringNotContainsString('SYNTHETIC-DIALPLAN-BODY', $raw);
        self::assertSame('synthetic-phone', $json['devices'][0]['username'] ?? null);

        $this->client->request('GET', '/api/v1/captainimport/jobs/' . $id . '/report?format=csv');
        self::assertResponseIsSuccessful();
        $csv = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('synthetic-phone', $csv);
        self::assertStringNotContainsString($secret, $csv);
        self::assertStringNotContainsString('SYNTHETIC-DIALPLAN-BODY', $csv);

        $this->client->request('GET', '/api/v1/captainimport/jobs/' . $id . '/report?format=pdf');
        self::assertResponseIsSuccessful();
        $pdf = (string) $this->client->getResponse()->getContent();
        self::assertStringStartsWith('%PDF', $pdf);
        self::assertStringContainsString('synthetic-phone', $pdf);
        self::assertStringNotContainsString($secret, $pdf);
        self::assertStringNotContainsString('SYNTHETIC-DIALPLAN-BODY', $pdf);

        $idle = $this->api('POST', '/api/v1/captainimport/jobs/' . $id . '/undo', [], [], $csrf);
        self::assertResponseIsSuccessful();
        self::assertSame('open', $idle['job']['status'] ?? null);
        $csrf = (string) $idle['csrf'];

        $done = $this->api('POST', '/api/v1/captainimport/jobs/' . $id . '/finish', [], [], $csrf);
        self::assertResponseIsSuccessful();
        self::assertSame('finished', $done['job']['status'] ?? null);
        self::assertNotSame('', (string) ($done['job']['settings']['retention_until'] ?? ''));
        self::assertFileDoesNotExist($this->dataDir . '/import/' . $id . '/staging.sqlite');
        self::assertFileDoesNotExist($this->dataDir . '/import/' . $id . '/upload.bin');
        $report = $this->dataDir . '/import/' . $id . '/report/import.pdf';
        self::assertFileExists($report);
        self::assertSame(0640, fileperms($report) & 0777);
        self::assertStringStartsWith('%PDF', (string) file_get_contents($report));
        $csrf = (string) $done['csrf'];

        $handler = static::getContainer()->get(ImportCleanupHandler::class);
        $handler->handle('run', '');
        self::assertFileExists($report);
        self::assertCount(2, $factory->tenant('captainimport_items', $ctx)->where(['job_id' => $id]));

        $row = $factory->tenant('captainimport_jobs', $ctx)->find($id);
        self::assertIsArray($row);
        $settings = json_decode((string) $row['settings_json'], true);
        self::assertIsArray($settings);
        $settings['retention_until'] = gmdate('Y-m-d H:i:s', time() - 120);
        $factory->tenant('captainimport_jobs', $ctx)->update($id, [
            'settings_json' => json_encode($settings, JSON_THROW_ON_ERROR),
        ]);
        $handler->handle('run', '');
        self::assertFileExists($report);
        self::assertSame([], $factory->tenant('captainimport_items', $ctx)->where(['job_id' => $id]));
        self::assertFileDoesNotExist($pull . '/extensions_custom.conf');

        $this->api('POST', '/api/v1/tenants', ['name' => 'Import Golive B', 'slug' => 'import-golive-b'], [], $csrf);
        $other = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $other['tenant']['id']], [], (string) $other['csrf']);
        $switch = json_decode((string) $this->client->getResponse()->getContent(), true);
        $otherCsrf = (string) ($switch['csrf'] ?? $other['csrf']);
        $this->api('GET', '/api/v1/captainimport/jobs/' . $id . '/report');
        self::assertSame(404, $this->client->getResponse()->getStatusCode());
        self::assertStringNotContainsString($secret, (string) $this->client->getResponse()->getContent());
        $this->api('GET', '/api/v1/captainimport/jobs/' . $id . '/golive');
        self::assertSame(404, $this->client->getResponse()->getStatusCode());
        $this->api('POST', '/api/v1/captainimport/jobs/' . $id . '/checklist', ['key' => 'phones', 'checked' => true], [], $otherCsrf);
        self::assertSame(404, $this->client->getResponse()->getStatusCode());
        self::assertStringNotContainsString($secret, (string) $this->client->getResponse()->getContent());
        $this->api('POST', '/api/v1/captainimport/jobs/' . $id . '/finish', [], [], $otherCsrf);
        self::assertSame(404, $this->client->getResponse()->getStatusCode());
        $this->api('POST', '/api/v1/captainimport/jobs/' . $id . '/undo', [], [], $otherCsrf);
        self::assertSame(404, $this->client->getResponse()->getStatusCode());
    }

    public function testUndoKeepsALedgerRowWhenTheTargetIsMissing(): void
    {
        $csrf = $this->asAdminInOrg('import-undo-miss', 'Import Undo Miss');
        $created = $this->api('POST', '/api/v1/captainimport/jobs', [], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $id = (string) $created['job']['id'];
        $me = $this->api('GET', '/api/v1/auth/me');
        $userId = (string) ($me['user']['id'] ?? '');
        self::assertNotSame('', $userId);
        $ctx = TenantContext::forTenant((string) $this->lastTenantId);
        $factory = static::getContainer()->get(RecordsFactory::class);
        $this->markStep($factory, $ctx, $id, 'teams', 'done', $userId);
        $factory->tenant('captainimport_items', $ctx)->insert([
            'job_id' => $id,
            'step_key' => 'teams',
            'kind' => 'missing_kind',
            'source_key' => 'team:synthetic',
            'natural_key' => 'team:synthetic',
            'payload_enc' => null,
            'existing_id' => null,
            'status' => 'done',
            'issues_json' => null,
            'order_key' => '1',
            'payload_hash' => null,
        ]);
        $factory->tenant('captainimport_ledger', $ctx)->insert([
            'job_id' => $id,
            'step_key' => 'teams',
            'kind' => 'missing_kind',
            'source_key' => 'team:synthetic',
            'captain_id' => '01ARZ3NDEKTSV4RRFFQ69G5FAV',
            'action' => 'created',
            'snapshot_enc' => null,
        ]);

        foreach ($factory->tenant('captainimport_steps', $ctx)->where(['job_id' => $id, 'step_key' => 'teams']) as $step) {
            $factory->tenant('captainimport_steps', $ctx)->update((string) $step['id'], ['status' => 'queued']);
        }
        $result = static::getContainer()->get(ImportUndoService::class)->undo($this->lastTenantId . ':' . $id . ':teams');

        self::assertSame('done_with_errors', $result);
        self::assertCount(1, $factory->tenant('captainimport_ledger', $ctx)->where(['job_id' => $id, 'step_key' => 'teams']));
        $steps = $factory->tenant('captainimport_steps', $ctx)->where(['job_id' => $id, 'step_key' => 'teams']);
        self::assertSame('done_with_errors', (string) ($steps[0]['status'] ?? ''));
        self::assertSame('undo_target_missing', (string) ($steps[0]['error'] ?? ''));
        self::assertNull($steps[0]['approved_by'] ?? null);
        self::assertNull($steps[0]['approved_at'] ?? null);
        $items = $factory->tenant('captainimport_items', $ctx)->where(['job_id' => $id, 'source_key' => 'team:synthetic']);
        self::assertSame('done', (string) ($items[0]['status'] ?? ''));
        $issues = json_decode((string) ($items[0]['issues_json'] ?? ''), true);
        self::assertIsArray($issues);
        self::assertSame('undo_target_missing', (string) ($issues[0]['code'] ?? ''));
    }

    public function testUndoRetriesAStepStuckUndoing(): void
    {
        $csrf = $this->asAdminInOrg('import-undo-retry', 'Import Undo Retry');
        $created = $this->api('POST', '/api/v1/captainimport/jobs', [], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $id = (string) $created['job']['id'];
        $me = $this->api('GET', '/api/v1/auth/me');
        $userId = (string) ($me['user']['id'] ?? '');
        $ctx = TenantContext::forTenant((string) $this->lastTenantId);
        $factory = static::getContainer()->get(RecordsFactory::class);
        $this->markStep($factory, $ctx, $id, 'teams', 'queued', $userId);
        $factory->tenant('captainimport_ledger', $ctx)->insert([
            'job_id' => $id,
            'step_key' => 'teams',
            'kind' => 'team',
            'source_key' => 'team:synthetic',
            'captain_id' => '',
            'action' => 'created',
            'snapshot_enc' => null,
        ]);
        $undo = static::getContainer()->get(ImportUndoService::class);

        self::assertSame('undone', $undo->undo($this->lastTenantId . ':' . $id . ':teams'));
        self::assertSame([], $factory->tenant('captainimport_ledger', $ctx)->where(['job_id' => $id, 'step_key' => 'teams']));
        $after = $factory->tenant('captainimport_steps', $ctx)->where(['job_id' => $id, 'step_key' => 'teams']);
        self::assertSame('review', (string) ($after[0]['status'] ?? ''));
        self::assertNull($after[0]['approved_by'] ?? null);

        $this->markStep($factory, $ctx, $id, 'teams', 'undoing', $userId);
        self::assertSame('noop', $undo->undo($this->lastTenantId . ':' . $id . ':teams'));
        $stuck = $factory->tenant('captainimport_steps', $ctx)->where(['job_id' => $id, 'step_key' => 'teams']);
        self::assertSame('undoing', (string) ($stuck[0]['status'] ?? ''));
        foreach ($stuck as $step) {
            $factory->tenant('captainimport_steps', $ctx)->update((string) $step['id'], ['status' => 'queued']);
        }
        self::assertSame('undone', $undo->undo($this->lastTenantId . ':' . $id . ':teams'));
        $empty = $factory->tenant('captainimport_steps', $ctx)->where(['job_id' => $id, 'step_key' => 'teams']);
        self::assertSame('review', (string) ($empty[0]['status'] ?? ''));
        self::assertNull($empty[0]['approved_by'] ?? null);
        self::assertSame([], $factory->tenant('captainimport_ledger', $ctx)->where(['job_id' => $id, 'step_key' => 'teams']));
    }

    public function testDeleteOrganizationRemovesImportJobFolders(): void
    {
        $csrf = $this->asAdminInOrg('import-purge-a', 'Import Purge A');
        $orgA = (string) $this->lastTenantId;
        $created = $this->api('POST', '/api/v1/captainimport/jobs', [], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $jobA = (string) $created['job']['id'];
        $csrf = (string) $created['csrf'];
        $outside = $this->dataDir . '/outside-keep';
        mkdir($outside, 0700, true);
        file_put_contents($outside . '/keep.txt', 'kept');
        $importRoot = $this->dataDir . '/import';
        if (!is_dir($importRoot) && !mkdir($importRoot, 0700, true) && !is_dir($importRoot)) {
            self::fail('import root');
        }
        self::assertTrue(symlink($outside, $importRoot . '/' . $jobA));

        $this->api('DELETE', '/api/v1/tenants/' . $orgA, [], [], $csrf);
        self::assertResponseIsSuccessful();
        self::assertFileDoesNotExist($importRoot . '/' . $jobA);
        self::assertSame('kept', (string) file_get_contents($outside . '/keep.txt'));

        $again = $this->api('POST', '/api/v1/tenants', [
            'name' => 'Import Purge B',
            'slug' => 'import-purge-b',
        ], [], $this->csrfToken());
        self::assertResponseStatusCodeSame(201);
        $orgB = (string) $again['tenant']['id'];
        $csrf = (string) $again['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $orgB], [], $csrf);
        self::assertResponseIsSuccessful();
        $job = $this->api('POST', '/api/v1/captainimport/jobs', [], [], $this->csrfToken());
        self::assertResponseStatusCodeSame(201);
        $jobB = (string) $job['job']['id'];
        $dir = $importRoot . '/' . $jobB;
        mkdir($dir, 0700, true);
        file_put_contents($dir . '/note.txt', 'synthetic');
        self::assertTrue(symlink($outside . '/keep.txt', $dir . '/linked'));

        $this->api('DELETE', '/api/v1/tenants/' . $orgB, [], [], (string) ($job['csrf'] ?? $this->csrfToken()));
        self::assertResponseIsSuccessful();
        self::assertDirectoryDoesNotExist($dir);
        self::assertSame('kept', (string) file_get_contents($outside . '/keep.txt'));
    }

    private function markStep(RecordsFactory $factory, TenantContext $ctx, string $jobId, string $stepKey, string $status, string $userId): void
    {
        foreach ($factory->tenant('captainimport_steps', $ctx)->where(['job_id' => $jobId, 'step_key' => $stepKey]) as $step) {
            $factory->tenant('captainimport_steps', $ctx)->update((string) $step['id'], [
                'status' => $status,
                'approved_by' => $userId,
            ]);
        }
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
