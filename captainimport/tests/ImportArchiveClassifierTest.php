<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Tests;

use CaptainPbx\Modules\CaptainImport\Ingest\ArchiveClassifier;
use CaptainPbx\Modules\CaptainImport\Ingest\StreamingTarReader;
use CaptainPbx\Modules\CaptainImport\Source\FormatDetector;
use PHPUnit\Framework\TestCase;

final class ImportArchiveClassifierTest extends TestCase
{
    public function testAnchoredPrefixes(): void
    {
        $c = new ArchiveClassifier();
        self::assertSame('vm', $c->classify('files/var/spool/asterisk/voicemail/default/1001/INBOX/msg0000.wav'));
        self::assertSame('recording', $c->classify('files/var/spool/asterisk/monitor/2024/01/01/x.wav'));
        self::assertSame('sound', $c->classify('files/var/lib/asterisk/sounds/en/custom/prompt.wav'));
        self::assertSame('moh', $c->classify('files/var/lib/asterisk/moh/default/song.wav'));
        self::assertSame('config_db', $c->classify('files/tmp/Devices_dump/Devices.sql'));
        self::assertSame('cdr_db', $c->classify('files/tmp/cdr_dump/cdr.sql.gz'));
        self::assertSame('nested_backup', $c->classify('customdir/var/spool/asterisk/backup/old.tar'));
        self::assertSame('custom_tree', $c->classify('customdir/var/lib/asterisk/moh/skip.wav'));
        self::assertSame('voicemail_conf', $c->classify('customdir/etc/asterisk/voicemail.conf'));
        self::assertSame('other', $c->classify('somewhere/voicemail/not-anchored.wav'));
    }

    public function testUnknownWhenNothingMatches(): void
    {
        $dir = sys_get_temp_dir() . '/ci-fmt-' . bin2hex(random_bytes(3));
        mkdir($dir, 0700);
        $tar = $dir . '/empty.tar';
        $h = str_repeat("\0", 512);
        $name = 'readme.txt';
        for ($i = 0, $n = strlen($name); $i < $n; $i++) {
            $h[$i] = $name[$i];
        }
        $h[156] = '0';
        $size = str_pad(decoct(0), 11, '0', STR_PAD_LEFT) . "\0";
        for ($i = 0; $i < 12; $i++) {
            $h[124 + $i] = $size[$i];
        }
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
        file_put_contents($tar, $h . str_repeat("\0", 1024));
        $detected = (new FormatDetector(new StreamingTarReader(), new ArchiveClassifier()))->detect($tar);
        self::assertSame('unknown', $detected['format']);
        unlink($tar);
        rmdir($dir);
    }
}
