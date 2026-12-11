<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Tests;

use CaptainPbx\CaptainCore\Jobs\JobExecutor;
use CaptainPbx\CaptainCore\Jobs\JobQueue;
use CaptainPbx\CaptainCore\Jobs\MemoryJobQueue;
use CaptainPbx\Tests\Support\ApiTestCase;

final class FormatBLegacyFlowTest extends ApiTestCase
{
    private ?string $dataDir = null;

    private mixed $prevDataDir = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->installModule('captainimport');
        $this->prevDataDir = getenv('CAPTAIN_DATADIR');
        $this->dataDir = sys_get_temp_dir() . '/ci-b-' . bin2hex(random_bytes(4));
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

    public function testOlderBackupWithSqlDumpsStagesAndMaps(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) ($login['csrf'] ?? $this->csrfToken());
        $tenant = $this->api('POST', '/api/v1/tenants', ['name' => 'Import B Flow', 'slug' => 'imp-b-flow'], [], $csrf);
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
        $this->drain($queue);

        $desks = $this->api('POST', '/api/v1/captainimport/jobs/' . $id . '/steps/desks/map', [], [], $csrf);
        self::assertResponseIsSuccessful();
        self::assertGreaterThanOrEqual(2, $desks['mapped']['count'] ?? 0);
        $items = $this->api('GET', '/api/v1/captainimport/jobs/' . $id . '/items?step=desks&per_page=100');
        $kinds = array_column($items['items'], 'kind');
        self::assertContains('vm_mailbox', $kinds);
        self::assertContains('device', $kinds);
        $front = null;
        foreach ($items['items'] as $item) {
            if ($item['kind'] === 'extension' && (string) ($item['payload']['number'] ?? '') === '1001') {
                $front = $item['payload'];
            }
        }
        self::assertIsArray($front);
        self::assertSame('2000', $front['fwd_always'] ?? null);
        self::assertTrue($front['dnd'] ?? false);

        $trunks = $this->api('POST', '/api/v1/captainimport/jobs/' . $id . '/steps/trunks/map', [], [], $csrf);
        self::assertResponseIsSuccessful();
        self::assertSame(1, $trunks['mapped']['count'] ?? null);
        $trunkItems = $this->api('GET', '/api/v1/captainimport/jobs/' . $id . '/items?step=trunks&per_page=10');
        self::assertSame('new', $trunkItems['items'][0]['status']);
        self::assertStringNotContainsString('line-sekrit', (string) json_encode($trunkItems));

        // The call log dump is set aside for Go live, not staged.
        $found = glob($this->dataDir . '/*/' . $id . '/history/cdr.sql') ?: glob($this->dataDir . '/*/*/' . $id . '/history/cdr.sql') ?: [];
        self::assertCount(1, $found);
    }

    private function drain(MemoryJobQueue $queue): void
    {
        $executor = static::getContainer()->get(JobExecutor::class);
        $last = null;
        for ($i = 0; $i < 6; $i++) {
            foreach ($queue->all() as $job) {
                if (in_array((string) ($job['type_id'] ?? ''), ['captainimport.scan', 'captainimport.stage'], true)) {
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
        $config = "-- MySQL dump\n-- Host: localhost    Database: asterisk\n"
            . "INSERT INTO `users` (`extension`,`name`,`outboundcid`,`ringtimer`,`voicemail`) VALUES "
            . "('1001','Front','\"Front\" <1001>',0,'default'),('2002','Two','',0,'novm');\n"
            . "INSERT INTO `devices` (`id`,`tech`,`user`,`description`) VALUES "
            . "('1001','pjsip','1001','Front'),('2002','pjsip','2002','Two');\n"
            . "INSERT INTO `sip` (`id`,`keyword`,`data`) VALUES "
            . "('1001','secret','sekrit'),('1001','transport','0.0.0.0-udp'),('2002','secret','sekrit2');\n"
            . "INSERT INTO `trunks` (`trunkid`,`tech`,`channelid`,`name`,`outcid`,`keepcid`,`maxchans`,`disabled`,`dialoutprefix`) VALUES "
            . "(1,'pjsip','Carrier','Carrier','','off','','off','');\n"
            . "INSERT INTO `pjsip` (`id`,`keyword`,`data`,`flags`) VALUES "
            . "('1','sip_server','sip.example.net',0),('1','username','line1',0),('1','secret','line-sekrit',0),"
            . "('1','registration','send',0),('1','authentication','outbound',0);\n"
            . "INSERT INTO `incoming` (`extension`,`cidnum`,`destination`,`description`) VALUES "
            . "('15550100','','from-did-direct,1001,1','Main');\n"
            . "INSERT INTO `modules` (`id`,`modulename`,`version`,`enabled`) VALUES (1,'core','13.0.1',1),(2,'voicemail','13.0.1',1);\n";
        $cdr = "-- MySQL dump\n-- Host: localhost    Database: asteriskcdrdb\n"
            . "INSERT INTO `cdr` (`calldate`,`src`,`dst`,`uniqueid`,`linkedid`,`disposition`,`duration`,`billsec`) VALUES "
            . "('2016-02-01 10:00:00','1001','2002','1454320800.1','1454320800.1','ANSWERED',30,25);\n";
        return $this->ustar([
            'backup/mysql-2.sql' => $config,
            'backup/mysql-3.sql' => $cdr,
            'backup/astdb' => "/AMPUSER/1001/cidname                            : Front\n/CF/1001                                          : 2000\n/DND/1001                                         : YES\n",
            'backup/etc/asterisk/voicemail.conf' => "[general]\nformat=wav\n\n[default]\n1001 => 1234,Front,front@example.com,,attach=yes\n",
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
