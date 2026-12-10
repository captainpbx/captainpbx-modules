<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Tests;

use CaptainPbx\Modules\CaptainImport\Map\HistoryDisk;
use CaptainPbx\Modules\CaptainImport\Map\HistoryMapper;
use CaptainPbx\Modules\CaptainImport\Map\HistoryRetention;
use CaptainPbx\Modules\CaptainImport\Source\SqlDumpReader;
use PHPUnit\Framework\TestCase;

final class Block9MapperTest extends TestCase
{
    public function testVoicemailFoldersGreetingsAndMissingMailbox(): void
    {
        $root = $this->tree();
        $box = $root . '/files/var/spool/asterisk/voicemail/default/4101';
        $this->message($box . '/INBOX', 'msg0000', '1717236000', 12);
        $this->message($box . '/Old', 'msg0001', '1717236100', 8);
        $this->message($box . '/Urgent', 'msg0002', '1717236200', 4);
        $this->message($box . '/Work', 'msg0003', '1717236300', 3);
        file_put_contents($box . '/INBOX/msg0000.gsm', 'gsm');
        file_put_contents($box . '/unavail.wav', 'WAV');
        file_put_contents($box . '/busy.wav', 'WAV');
        file_put_contents($box . '/greet.wav', 'WAV');
        file_put_contents($box . '/temp.wav', 'WAV');
        $other = $root . '/files/var/spool/asterisk/voicemail/default/9999/INBOX';
        $this->message($other, 'msg0000', '1717236400', 2);

        $items = (new HistoryMapper(new SqlDumpReader()))->map($root, 'voicemail_messages', [
            'timezone' => 'America/New_York',
            'mailboxes' => ['4101'],
        ]);
        $byFolder = [];
        $slots = [];
        $skipped = 0;
        foreach ($items as $item) {
            if ($item['kind'] === 'vm_greeting') {
                $slots[] = $item['payload']['slot'];
            }
            if ($item['kind'] === 'vm_message') {
                $byFolder[$item['payload']['folder']] = ($byFolder[$item['payload']['folder']] ?? 0) + 1;
                if ($item['status'] === 'skip') {
                    $skipped++;
                    self::assertSame('mailbox_not_imported', $item['issues'][0]['code']);
                }
                if ($item['payload']['folder'] === 'saved') {
                    self::assertSame('custom_folder', $item['issues'][0]['code']);
                }
                if ($item['payload']['folder'] === 'new' && $item['payload']['mailbox'] === '4101') {
                    self::assertStringEndsWith('.wav', (string) $item['payload']['audio_path']);
                    self::assertSame('2024-06-01 10:00:00', $item['payload']['received_at']);
                }
                if ($item['payload']['folder'] === 'read') {
                    self::assertNotSame('', $item['payload']['read_at']);
                }
            }
        }
        self::assertEqualsCanonicalizing(['unavailable', 'busy', 'name', 'temporary'], $slots);
        self::assertSame(2, $byFolder['new'] ?? 0);
        self::assertSame(1, $byFolder['read'] ?? 0);
        self::assertSame(1, $byFolder['urgent'] ?? 0);
        self::assertSame(1, $byFolder['saved'] ?? 0);
        self::assertSame(1, $skipped);
    }

    public function testCdrDirectionTrunkAndRecordingLink(): void
    {
        $root = sys_get_temp_dir() . '/ci-b9-map-' . bin2hex(random_bytes(3));
        $dir = $root . '/files/tmp/cdr_dump';
        mkdir($dir, 0700, true);
        $monitor = $root . '/files/var/spool/asterisk/monitor/2024/06/01';
        mkdir($monitor, 0700, true);
        $sql = <<<'SQL'
INSERT INTO cdr (calldate, src, dst, dcontext, channel, dstchannel, duration, billsec, disposition, uniqueid, linkedid, sequence, did, recordingfile, cnum, cnam) VALUES ('2024-01-15 10:00:00','4101','4102','from-internal','PJSIP/4101-1','PJSIP/4102-1',30,20,'ANSWERED','1700000000.1','1700000000.1',0,'','','4101','');
INSERT INTO cdr (calldate, src, dst, dcontext, channel, dstchannel, duration, billsec, disposition, uniqueid, linkedid, sequence, did, recordingfile, cnum, cnam) VALUES ('2024-01-15 10:00:05','4101','4102','from-internal','PJSIP/4101-1','PJSIP/4102-2',5,0,'NO ANSWER','1700000000.1','1700000000.1',1,'','','4101','');
INSERT INTO cdr (calldate, src, dst, dcontext, channel, dstchannel, duration, billsec, disposition, uniqueid, linkedid, sequence, did, recordingfile, cnum, cnam) VALUES ('2024-01-15 11:00:00','2025550100','4101','from-trunk','PJSIP/main-1','PJSIP/4101-2',15,10,'ANSWERED','1700003600.2','1700003600.2',0,'2025550199','in.wav','2025550100','');
SQL;
        file_put_contents($dir . '/cdr.sql', $sql);
        file_put_contents($monitor . '/in.wav', 'one');
        file_put_contents($monitor . '/out-9-4101-20240115-120000-1700007200.9.wav', 'two');

        $items = (new HistoryMapper(new SqlDumpReader()))->map($root, 'history', [
            'timezone' => 'America/New_York',
            'desks' => ['4101', '4102'],
            'trunks' => [['name' => 'main', 'id' => '7']],
            'patterns' => ['9NXXNXXXXXX'],
        ]);
        $cdr = array_values(array_filter($items, static fn (array $item): bool => $item['kind'] === 'cdr_record'));
        $recs = array_values(array_filter($items, static fn (array $item): bool => $item['kind'] === 'recording_item'));
        self::assertCount(2, $cdr);
        self::assertSame('cdr:1700000000.1', $cdr[0]['natural_key']);
        self::assertSame('internal', $cdr[0]['payload']['direction']);
        self::assertSame('2024-01-15 15:00:00', $cdr[0]['payload']['start_at']);
        self::assertSame('2024-01-15 15:00:10', $cdr[0]['payload']['answer_at']);
        self::assertSame('2024-01-15 15:00:30', $cdr[0]['payload']['end_at']);
        self::assertSame('inbound', $cdr[1]['payload']['direction']);
        self::assertSame('trunk:7', $cdr[1]['payload']['trunk_ref']);
        self::assertSame('main', $cdr[1]['payload']['trunk_name']);
        self::assertCount(2, $recs);
        $linked = 0;
        $orphan = 0;
        foreach ($recs as $rec) {
            if ($rec['payload']['cdr_uniqueid'] === '1700003600.2') {
                $linked++;
            }
            foreach ($rec['issues'] as $issue) {
                if ($issue['code'] === 'orphan_recording') {
                    $orphan++;
                }
            }
        }
        self::assertSame(1, $linked);
        self::assertSame(1, $orphan);
    }

    public function testCdrDumpWithoutColumnList(): void
    {
        $root = sys_get_temp_dir() . '/ci-b9-pos-' . bin2hex(random_bytes(3));
        $dir = $root . '/files/tmp/cdr_dump';
        mkdir($dir, 0700, true);
        $tuple = "('2024-01-15 10:00:00','','4101','4102','from-internal','PJSIP/4101-1','PJSIP/4102-1','Dial','',30,20,'ANSWERED',3,'','1700000000.1','','','','4101','','','','','1700000000.1','',0)";
        file_put_contents($dir . '/cdr.sql', 'INSERT INTO `cdr` VALUES ' . $tuple . ";\n");

        $items = (new HistoryMapper(new SqlDumpReader()))->map($root, 'history', [
            'timezone' => 'UTC',
            'desks' => ['4101', '4102'],
        ]);
        $cdr = array_values(array_filter($items, static fn (array $item): bool => $item['kind'] === 'cdr_record'));
        self::assertCount(1, $cdr);
        self::assertSame('cdr:1700000000.1', $cdr[0]['natural_key']);
        self::assertSame('internal', $cdr[0]['payload']['direction']);
        self::assertSame('2024-01-15 10:00:00', $cdr[0]['payload']['start_at']);
        self::assertSame('2024-01-15 10:00:10', $cdr[0]['payload']['answer_at']);
        self::assertSame('2024-01-15 10:00:30', $cdr[0]['payload']['end_at']);
    }

    public function testThreeLegsFoldIntoOneCall(): void
    {
        $root = sys_get_temp_dir() . '/ci-b9-fold-' . bin2hex(random_bytes(3));
        $dir = $root . '/files/tmp/cdr_dump';
        mkdir($dir, 0700, true);
        $sql = <<<'SQL'
INSERT INTO cdr (calldate, src, dst, dcontext, channel, dstchannel, duration, billsec, disposition, uniqueid, linkedid, sequence, did, recordingfile, cnum) VALUES ('2024-03-01 10:00:00','4101','4102','from-internal','PJSIP/4101-1','PJSIP/4102-1',8,0,'NO ANSWER','1710000000.1','1710000000.9',0,'','','4101');
INSERT INTO cdr (calldate, src, dst, dcontext, channel, dstchannel, duration, billsec, disposition, uniqueid, linkedid, sequence, did, recordingfile, cnum) VALUES ('2024-03-01 10:00:06','4101','4103','from-internal','PJSIP/4101-1','PJSIP/4103-1',40,25,'ANSWERED','1710000000.2','1710000000.9',1,'','','4101');
INSERT INTO cdr (calldate, src, dst, dcontext, channel, dstchannel, duration, billsec, disposition, uniqueid, linkedid, sequence, did, recordingfile, cnum) VALUES ('2024-03-01 10:00:04','4101','9000','from-internal','PJSIP/4101-1','PJSIP/main-1',12,0,'NO ANSWER','1710000000.3','1710000000.9',2,'','','4101');
SQL;
        file_put_contents($dir . '/cdr.sql', $sql);

        $items = (new HistoryMapper(new SqlDumpReader()))->map($root, 'history', [
            'timezone' => 'UTC',
            'desks' => ['4101', '4102', '4103'],
            'trunks' => [['name' => 'main', 'id' => '7']],
        ]);
        $cdr = array_values(array_filter($items, static fn (array $item): bool => $item['kind'] === 'cdr_record'));
        self::assertCount(1, $cdr);
        self::assertSame('cdr:1710000000.9', $cdr[0]['natural_key']);
        self::assertSame('4101', $cdr[0]['payload']['source']);
        self::assertSame('4103', $cdr[0]['payload']['destination']);
        self::assertSame('4102', $cdr[0]['payload']['original_destination']);
        self::assertSame('ANSWERED', $cdr[0]['payload']['disposition']);
        self::assertSame('internal', $cdr[0]['payload']['direction']);
        self::assertSame('2024-03-01 10:00:00', $cdr[0]['payload']['start_at']);
        self::assertSame('2024-03-01 10:00:21', $cdr[0]['payload']['answer_at']);
        self::assertSame('2024-03-01 10:00:46', $cdr[0]['payload']['end_at']);
        self::assertSame('main', $cdr[0]['payload']['trunk_name']);
        self::assertSame('trunk:7', $cdr[0]['payload']['trunk_ref']);
        self::assertStringNotContainsString('#', (string) $cdr[0]['payload']['linkedid']);
    }

    public function testMissingRecordingFileIsInfo(): void
    {
        $root = sys_get_temp_dir() . '/ci-b9-miss-' . bin2hex(random_bytes(3));
        $dir = $root . '/files/tmp/cdr_dump';
        mkdir($dir, 0700, true);
        file_put_contents($dir . '/cdr.sql', "INSERT INTO cdr (calldate, src, dst, dcontext, duration, billsec, disposition, uniqueid, linkedid, sequence, recordingfile) VALUES ('2024-03-01 10:00:00','4101','4102','from-internal',5,0,'NO ANSWER','1710000000.4','1710000000.4',0,'gone.wav');\n");

        $items = (new HistoryMapper(new SqlDumpReader()))->map($root, 'history', [
            'timezone' => 'UTC',
            'desks' => ['4101', '4102'],
        ]);
        $cdr = array_values(array_filter($items, static fn (array $item): bool => $item['kind'] === 'cdr_record'));
        self::assertCount(1, $cdr);
        $codes = array_map(static fn (array $issue): string => (string) $issue['code'], $cdr[0]['issues']);
        self::assertContains('recording_missing', $codes);
    }

    public function testRetentionBlocksAnOldRange(): void
    {
        $old = gmdate('Y-m-d H:i:s', time() - (40 * 86400));
        $issues = HistoryRetention::forRecords([
            'cdr_records_days' => 30,
            'recordings_days' => 30,
            'voicemail_max_mb' => 1,
        ], [
            ['kind' => 'cdr_record', 'start_at' => $old],
            ['kind' => 'recording_item', 'received_at' => $old],
            ['kind' => 'vm_message', 'bytes' => 2 * 1048576],
        ], 'history');
        $codes = array_map(static fn ($issue): string => $issue->code, $issues);
        self::assertContains('retention_cdr', $codes);
        self::assertContains('retention_recordings', $codes);
        $mail = HistoryRetention::forRecords(['voicemail_max_mb' => 1], [
            ['kind' => 'vm_message', 'bytes' => 2 * 1048576],
        ], 'voicemail_messages');
        self::assertSame('retention_voicemail', $mail[0]->code);
        self::assertSame(['shorten_range', 'raise_limit'], $mail[0]->suggestion['choices']);
    }

    public function testPullFolderUsesTheSameNaturalKeys(): void
    {
        $job = sys_get_temp_dir() . '/ci-b9-pull-' . bin2hex(random_bytes(3));
        $history = $job . '/history';
        $pull = $job . '/pull';
        $sql = "INSERT INTO cdr (calldate, src, dst, dcontext, duration, billsec, disposition, uniqueid, linkedid, sequence, recordingfile) VALUES ('2024-04-01 09:00:00','4101','4102','from-internal',12,8,'ANSWERED','synth.1','synth.1',0,'clip.wav');\n";
        foreach ([$history, $pull] as $root) {
            mkdir($root . '/var/spool/asterisk/voicemail/default/4101/INBOX', 0700, true);
            mkdir($root . '/var/spool/asterisk/monitor', 0700, true);
            file_put_contents($root . '/cdr.sql', $sql);
            file_put_contents($root . '/var/spool/asterisk/monitor/clip.wav', 'RIFF');
            file_put_contents($root . '/var/spool/asterisk/voicemail/default/4101/INBOX/msg0000.txt', "[message]\ncallerid=\"Ada\" <2025550100>\norigtime=1712000000\nduration=4\n");
            file_put_contents($root . '/var/spool/asterisk/voicemail/default/4101/INBOX/msg0000.wav', 'RIFF');
        }
        file_put_contents($pull . '/var/spool/asterisk/voicemail/default/4101/INBOX/msg0001.txt', "[message]\ncallerid=\"Ada\" <2025550100>\norigtime=1712001000\nduration=5\n");
        file_put_contents($pull . '/var/spool/asterisk/voicemail/default/4101/INBOX/msg0001.wav', 'RIFF');

        $mapper = new HistoryMapper(new SqlDumpReader());
        $historyItems = $mapper->map($history, 'history');
        $cdr = array_values(array_filter($historyItems, static fn (array $item): bool => $item['kind'] === 'cdr_record'));
        $recs = array_values(array_filter($historyItems, static fn (array $item): bool => $item['kind'] === 'recording_item'));
        self::assertCount(1, $cdr);
        self::assertSame('cdr:synth.1', $cdr[0]['natural_key']);
        self::assertCount(1, $recs);
        self::assertSame('rec:synth.1', $recs[0]['natural_key']);

        $mail = $mapper->map($history, 'voicemail_messages', ['mailboxes' => ['4101']]);
        $keys = array_map(static fn (array $item): string => $item['natural_key'], $mail);
        self::assertEqualsCanonicalizing(['vmmsg:4101:INBOX:msg0000', 'vmmsg:4101:INBOX:msg0001'], $keys);
    }

    public function testDiskMargin(): void
    {
        self::assertTrue(HistoryDisk::belowMargin(1000, HistoryDisk::MARGIN));
        self::assertFalse(HistoryDisk::belowMargin(HistoryDisk::MARGIN + 1, HistoryDisk::MARGIN));
        self::assertFalse(HistoryDisk::belowMargin(false));
    }

    private function tree(): string
    {
        $root = sys_get_temp_dir() . '/ci-b9-vm-' . bin2hex(random_bytes(3));
        mkdir($root, 0700, true);

        return $root;
    }

    private function message(string $dir, string $name, string $origtime, int $duration): void
    {
        mkdir($dir, 0700, true);
        file_put_contents($dir . '/' . $name . '.txt', "[message]\ncallerid=\"Ada\" <2025550100>\norigtime={$origtime}\nduration={$duration}\n");
        file_put_contents($dir . '/' . $name . '.wav', 'RIFFwav');
    }
}
