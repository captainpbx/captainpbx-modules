<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Tests;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Importing\ImportMode;
use CaptainPbx\CaptainCore\Importing\ImportRefs;
use CaptainPbx\CaptainCore\Media\TenantMediaPaths;
use CaptainPbx\CaptainCore\Jobs\JobExecutor;
use CaptainPbx\CaptainCore\Jobs\JobQueue;
use CaptainPbx\CaptainCore\Jobs\MemoryJobQueue;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;
use CaptainPbx\Modules\Extensions\Importing\ExtensionImportTarget;
use CaptainPbx\Modules\Voicemail\Importing\MailboxImportTarget;
use CaptainPbx\Tests\Support\ApiTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

final class Block9ApplyFlowTest extends ApiTestCase
{
    private ?string $dataDir = null;

    private mixed $prevDataDir = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->installModule('captainimport');
        $this->prevDataDir = getenv('CAPTAIN_DATADIR');
        $this->dataDir = sys_get_temp_dir() . '/ci-b9-' . bin2hex(random_bytes(4));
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
                if ($file->isLink() || !$file->isDir()) {
                    @unlink($file->getPathname());
                } else {
                    @rmdir($file->getPathname());
                }
            }
            @rmdir($this->dataDir);
        }
        parent::tearDown();
    }

    public function testHistoryAppliesRetriesUndoesAndStaysInOneOrg(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) ($login['csrf'] ?? $this->csrfToken());
        $tenant = $this->api('POST', '/api/v1/tenants', ['name' => 'Import Block9', 'slug' => 'imp-b9'], [], $csrf);
        $csrf = (string) $tenant['csrf'];
        $tenantId = (string) $tenant['tenant']['id'];
        $ctx = TenantContext::forTenant($tenantId);
        $selected = $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tenantId], [], $csrf);
        $csrf = (string) $selected['csrf'];
        $stack = static::getContainer()->get(RequestStack::class);
        $req = Request::create('/');
        $last = $this->client->getRequest();
        if ($last->hasSession()) {
            $req->setSession($last->getSession());
        }
        $req->attributes->set(CurrentTenant::ATTRIBUTE, $ctx);
        $stack->push($req);
        $ext = static::getContainer()->get(ExtensionImportTarget::class);
        $box = static::getContainer()->get(MailboxImportTarget::class);
        $id = $ext->upsert($ctx, [
            'number' => '4101',
            'display_name' => 'Desk',
            'create_device' => false,
            'create_user' => false,
        ], ImportMode::CreateOnly, new ImportRefs())->id;
        $box->upsert($ctx, ['extension_id' => $id, 'pin' => '1234'], ImportMode::CreateOnly, new ImportRefs());

        $created = $this->api('POST', '/api/v1/captainimport/jobs', [], [], $csrf);
        $csrf = (string) $created['csrf'];
        $jobId = (string) ($created['job']['id'] ?? '');
        $csrf = $this->uploadTar($jobId, $this->archive(), $csrf);
        $queue = static::getContainer()->get(JobQueue::class);
        self::assertInstanceOf(MemoryJobQueue::class, $queue);
        $queue->clear();
        $this->api('POST', '/api/v1/captainimport/jobs/' . $jobId . '/scan', ['source' => 'upload'], [], $csrf);
        self::assertResponseStatusCodeSame(202);
        $this->drain($queue);
        $this->assertStagedFilesArePrivate($jobId);

        $this->api('POST', '/api/v1/captainimport/jobs/' . $jobId . '/steps/voicemail_messages/map', [], [], $csrf);
        self::assertResponseIsSuccessful();
        $this->api('POST', '/api/v1/captainimport/jobs/' . $jobId . '/steps/history/map', [], [], $csrf);
        self::assertResponseIsSuccessful();

        $plan = $this->api('GET', '/api/v1/captainimport/jobs/' . $jobId . '/history');
        self::assertSame('3m', $plan['range']);
        self::assertSame(['3m', '6m', '1y', 'all'], array_column($plan['choices'], 'key'));
        self::assertSame('', $plan['choices'][3]['from']);
        self::assertSame(2, $plan['recordings']['count']);
        $this->api('POST', '/api/v1/captainimport/jobs/' . $jobId . '/history', ['range' => 'forever'], [], $csrf);
        self::assertResponseStatusCodeSame(422);
        $plan = $this->api('POST', '/api/v1/captainimport/jobs/' . $jobId . '/history', ['range' => 'all'], [], $csrf);
        $csrf = (string) $plan['csrf'];
        self::assertSame('all', $plan['range']);

        $csrf = $this->approve($jobId, 'voicemail_messages', $csrf, $queue);
        $csrf = $this->approve($jobId, 'history', $csrf, $queue);
        $plan = $this->api('GET', '/api/v1/captainimport/jobs/' . $jobId . '/history');
        self::assertTrue($plan['calls']['done']);
        self::assertSame(2, $plan['calls']['here']);

        $factory = static::getContainer()->get(RecordsFactory::class);
        $messages = $factory->tenant('vm_messages', $ctx)->all();
        $folders = [];
        foreach ($messages as $row) {
            $folders[(string) $row['folder']] = ($folders[(string) $row['folder']] ?? 0) + 1;
            self::assertSame('imported', $row['email_status']);
            self::assertSame('none', $row['transcript_status']);
        }
        self::assertSame(1, $folders['new'] ?? 0);
        self::assertSame(1, $folders['read'] ?? 0);
        self::assertSame(1, $folders['urgent'] ?? 0);
        self::assertSame(1, $folders['saved'] ?? 0);
        self::assertCount(4, $factory->tenant('vm_greetings', $ctx)->all());
        $cdr = $factory->tenant('cdr_records', $ctx)->all();
        self::assertCount(2, $cdr);
        $dirs = [];
        foreach ($cdr as $row) {
            $dirs[(string) $row['direction']] = ($dirs[(string) $row['direction']] ?? 0) + 1;
            self::assertStringNotContainsString('#', (string) $row['linkedid']);
        }
        self::assertSame(1, $dirs['internal'] ?? 0);
        self::assertSame(1, $dirs['inbound'] ?? 0);
        $days = $factory->tenant('cdr_report_daily', $ctx)->all();
        self::assertCount(1, $days);
        self::assertSame(2, (int) $days[0]['calls']);
        $recs = $factory->tenant('recordings_items', $ctx)->all();
        self::assertCount(2, $recs);
        $linked = 0;
        foreach ($recs as $row) {
            if ((string) ($row['cdr_record_id'] ?? '') !== '') {
                $linked++;
            }
            $path = static::getContainer()->get(TenantMediaPaths::class)->recordingsDir($tenantId) . '/' . $row['relative_path'];
            self::assertFileExists($path);
        }
        self::assertSame(1, $linked);

        $retry = $this->api('POST', '/api/v1/captainimport/jobs/' . $jobId . '/steps/history/retry', [], [], $csrf);
        $csrf = (string) ($retry['csrf'] ?? $csrf);
        $this->drain($queue);
        self::assertCount(2, $factory->tenant('cdr_records', $ctx)->all());
        self::assertCount(2, $factory->tenant('recordings_items', $ctx)->all());

        $other = $this->api('POST', '/api/v1/tenants', ['name' => 'Import Block9 B', 'slug' => 'imp-b9b'], [], $csrf);
        $csrf = (string) $other['csrf'];
        $otherId = (string) $other['tenant']['id'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $otherId], [], $csrf);
        self::assertSame([], $factory->tenant('vm_messages', TenantContext::forTenant($otherId))->all());
        self::assertSame([], $factory->tenant('cdr_records', TenantContext::forTenant($otherId))->all());
        $back = $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tenantId], [], $this->csrfToken());
        $csrf = (string) $back['csrf'];

        $csrf = $this->undo($jobId, 'history', $csrf, $queue);
        $csrf = $this->undo($jobId, 'voicemail_messages', $csrf, $queue);
        self::assertSame([], $factory->tenant('vm_messages', $ctx)->all());
        self::assertSame([], $factory->tenant('vm_greetings', $ctx)->all());
        self::assertSame([], $factory->tenant('cdr_records', $ctx)->all());
        self::assertSame([], $factory->tenant('recordings_items', $ctx)->all());
        self::assertSame([], $factory->tenant('cdr_report_daily', $ctx)->all());
        self::assertSame([], $factory->tenant('cdr_records', $ctx)->all());
        $shown = $this->api('GET', '/api/v1/captainimport/jobs/' . $jobId);
        self::assertTrue(($shown['job']['settings']['apply_pending'] ?? false) === true);
    }

    public function testPlanLimitShortensCallHistory(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) ($login['csrf'] ?? $this->csrfToken());
        $tenant = $this->api('POST', '/api/v1/tenants', [
            'name' => 'Import Retain',
            'slug' => 'imp-ret',
            'cdr_records_days' => 1,
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $tenant['csrf'];
        $tenantId = (string) $tenant['tenant']['id'];
        $selected = $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tenantId], [], $csrf);
        $csrf = (string) $selected['csrf'];
        $created = $this->api('POST', '/api/v1/captainimport/jobs', [], [], $csrf);
        $csrf = (string) $created['csrf'];
        $jobId = (string) $created['job']['id'];
        $sql = "INSERT INTO cdr (calldate, src, dst, dcontext, duration, billsec, disposition, uniqueid, linkedid, sequence) VALUES ('2020-01-01 00:00:00','4101','4102','from-internal',5,0,'NO ANSWER','100.1','100.1',0);\n";
        $csrf = $this->uploadTar($jobId, $this->ustar([
            'modulejson/Core.json' => '{"module":"core","configs":{"Users":{"users":[{"extension":"4101"},{"extension":"4102"}]}}}',
            'files/tmp/cdr_dump/cdr.sql' => $sql,
        ]), $csrf);
        $queue = static::getContainer()->get(JobQueue::class);
        self::assertInstanceOf(MemoryJobQueue::class, $queue);
        $queue->clear();
        $this->api('POST', '/api/v1/captainimport/jobs/' . $jobId . '/scan', ['source' => 'upload'], [], $csrf);
        $this->drain($queue);
        $this->api('POST', '/api/v1/captainimport/jobs/' . $jobId . '/steps/history/map', [], [], $csrf);
        self::assertResponseIsSuccessful();
        // The plan keeps one day of call history, so even "Entire history" starts yesterday and the 2020 call stays out.
        $plan = $this->api('POST', '/api/v1/captainimport/jobs/' . $jobId . '/history', ['range' => 'all'], [], $csrf);
        $csrf = (string) $plan['csrf'];
        self::assertSame(gmdate('Y-m-d', time() - 86400), $plan['choices'][3]['from']);
        $csrf = $this->approve($jobId, 'history', $csrf, $queue);
        $ctx = TenantContext::forTenant($tenantId);
        self::assertSame([], static::getContainer()->get(RecordsFactory::class)->tenant('cdr_records', $ctx)->all());
    }

    private function drain(MemoryJobQueue $queue): void
    {
        $executor = static::getContainer()->get(JobExecutor::class);
        $last = null;
        for ($i = 0; $i < 8; $i++) {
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

    private function assertStagedFilesArePrivate(string $jobId): void
    {
        $root = $this->dataDir . '/import/' . $jobId;
        $found = false;
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
        );
        foreach ($it as $file) {
            if ($file->isLink() || !$file->isFile()) {
                continue;
            }
            $name = $file->getFilename();
            if (str_ends_with($name, '-wal') || str_ends_with($name, '-shm')) {
                continue;
            }
            $rel = substr($file->getPathname(), strlen($root) + 1);
            $staged = str_starts_with($rel, 'history/') || str_starts_with($rel, 'media/')
                || in_array($name, ['media-index.json', 'devices.sql', 'staging.sqlite'], true);
            if (!$staged) {
                continue;
            }
            if ($name === 'cdr.sql') {
                $found = true;
            }
            self::assertSame(0640, fileperms($file->getPathname()) & 0777, $rel);
        }
        self::assertTrue($found);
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
        $wav = 'RIFF' . pack('V', 40) . 'WAVEfmt ' . pack('V', 16) . pack('v', 1) . pack('v', 1) . pack('V', 8000) . pack('V', 16000) . pack('v', 2) . pack('v', 16) . 'data' . pack('V', 4) . "\0\0\0\0";
        $txt = static fn (string $orig): string => "[message]\ncallerid=\"Ada\" <2025550100>\norigtime={$orig}\nduration=4\n";
        $base = 'files/var/spool/asterisk/voicemail/default/4101';
        $sql = <<<'SQL'
INSERT INTO cdr (calldate, src, dst, dcontext, channel, dstchannel, duration, billsec, disposition, uniqueid, linkedid, sequence, did, recordingfile, cnum) VALUES ('2024-06-01 10:00:00','4101','4102','from-internal','PJSIP/4101-1','PJSIP/4102-1',30,20,'ANSWERED','1717236000.1','1717236000.1',0,'','','4101');
INSERT INTO cdr (calldate, src, dst, dcontext, channel, dstchannel, duration, billsec, disposition, uniqueid, linkedid, sequence, did, recordingfile, cnum) VALUES ('2024-06-01 10:00:05','4101','4102','from-internal','PJSIP/4101-1','PJSIP/4102-2',5,0,'NO ANSWER','1717236000.1','1717236000.1',1,'','','4101');
INSERT INTO cdr (calldate, src, dst, dcontext, channel, dstchannel, duration, billsec, disposition, uniqueid, linkedid, sequence, did, recordingfile, cnum) VALUES ('2024-06-01 11:00:00','2025550100','4101','from-trunk','PJSIP/main-1','PJSIP/4101-2',15,10,'ANSWERED','1717239600.2','1717239600.2',0,'2025550199','in.wav','2025550100');
SQL;

        return $this->ustar([
            'modulejson/Core.json' => '{"module":"core","configs":{"Users":{"users":[{"extension":"4101"},{"extension":"4102"}]},"Trunks":{"trunks":[{"trunkid":"1","name":"main"}]}}}',
            $base . '/INBOX/msg0000.txt' => $txt('1717236000'),
            $base . '/INBOX/msg0000.wav' => $wav,
            $base . '/Old/msg0001.txt' => $txt('1717236100'),
            $base . '/Old/msg0001.wav' => $wav,
            $base . '/Urgent/msg0002.txt' => $txt('1717236200'),
            $base . '/Urgent/msg0002.wav' => $wav,
            $base . '/Work/msg0003.txt' => $txt('1717236300'),
            $base . '/Work/msg0003.wav' => $wav,
            $base . '/unavail.wav' => $wav,
            $base . '/busy.wav' => $wav,
            $base . '/greet.wav' => $wav,
            $base . '/temp.wav' => $wav,
            'files/var/spool/asterisk/voicemail/default/9999/INBOX/msg0000.txt' => $txt('1717236400'),
            'files/var/spool/asterisk/voicemail/default/9999/INBOX/msg0000.wav' => $wav,
            'files/tmp/cdr_dump/cdr.sql' => $sql,
            'files/var/spool/asterisk/monitor/2024/06/01/in.wav' => $wav,
            'files/var/spool/asterisk/monitor/2024/06/01/out-9-4101-20240601-120000-1717243200.9.wav' => $wav,
        ]);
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
