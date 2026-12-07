<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Tests;

use CaptainPbx\Modules\CaptainImport\Ingest\StreamingTarReader;
use PHPUnit\Framework\TestCase;

final class StreamingTarReaderTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/ci-tar-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0700);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dir);
        parent::tearDown();
    }

    public function testReadsUstarAndGzip(): void
    {
        $tar = $this->dir . '/plain.tar';
        $this->writeUstar($tar, [
            'modulejson/Core.json' => '{"module":"core"}',
            'metadata.json' => '{"date":1}',
        ]);
        $names = [];
        foreach ((new StreamingTarReader())->entries($tar) as $entry) {
            $names[] = $entry['name'];
            if ($entry['name'] === 'metadata.json') {
                self::assertSame('{"date":1}', ($entry['read'])());
            } else {
                ($entry['read'])();
            }
        }
        self::assertSame(['modulejson/Core.json', 'metadata.json'], $names);

        $gz = $this->dir . '/plain.tar.gz';
        file_put_contents($gz, gzencode((string) file_get_contents($tar)));
        $gzNames = [];
        foreach ((new StreamingTarReader())->entries($gz) as $entry) {
            $gzNames[] = $entry['name'];
            ($entry['read'])();
        }
        self::assertSame($names, $gzNames);
    }

    public function testGnuLongName(): void
    {
        $long = 'files/var/lib/asterisk/sounds/en/custom/' . str_repeat('a', 120) . '.wav';
        $tar = $this->dir . '/gnu.tar';
        $this->writeGnuLong($tar, $long, 'WAV');
        $got = null;
        foreach ((new StreamingTarReader())->entries($tar) as $entry) {
            $got = $entry['name'];
            self::assertSame('WAV', ($entry['read'])());
        }
        self::assertSame($long, $got);
    }

    public function testPaxLongName(): void
    {
        $long = 'files/var/spool/asterisk/voicemail/default/1001/INBOX/' . str_repeat('m', 90) . '.wav';
        $tar = $this->dir . '/pax.tar';
        $this->writePax($tar, $long, 'OK');
        $names = [];
        $bodies = [];
        $meta = [];
        foreach ((new StreamingTarReader())->entries($tar) as $entry) {
            $names[] = $entry['name'];
            $meta[] = ($entry['typeflag'] ?? '') . ':' . ($entry['header_name'] ?? '');
            $bodies[] = ($entry['read'])();
        }
        self::assertSame([$long], $names, json_encode([$names, $meta, $bodies], JSON_THROW_ON_ERROR));
        self::assertSame(['OK'], $bodies);
    }

    public function testRejectsDotDot(): void
    {
        $tar = $this->dir . '/dot.tar';
        $this->writeUstar($tar, ['foo/../../etc/passwd' => 'x']);
        $this->expectException(\RuntimeException::class);
        foreach ((new StreamingTarReader())->entries($tar) as $entry) {
            ($entry['read'])();
        }
    }

    public function testSkipsSymlink(): void
    {
        $tar = $this->dir . '/link.tar';
        $this->writeHeaderFile($tar, 'link-name', 0, '2', 'target');
        $reader = new StreamingTarReader();
        $entries = [];
        foreach ($reader->entries($tar) as $entry) {
            $entries[] = $entry['type'];
        }
        self::assertSame(['skip'], $entries);
        self::assertSame('symlink', $reader->skipped()[0]['reason'] ?? null);
    }

    public function testReadToAndBase256Size(): void
    {
        $tar = $this->dir . '/b256.tar';
        $body = 'hello';
        $out = $this->ustarHeader('n.txt', 0);
        $size = str_repeat("\0", 12);
        $size[0] = chr(0x80);
        $size[11] = chr(strlen($body));
        $out = substr($out, 0, 124) . $size . substr($out, 136);
        $sum = 0;
        for ($i = 0; $i < 512; $i++) {
            $sum += $i >= 148 && $i < 156 ? 32 : ord($out[$i]);
        }
        $chk = str_pad(decoct($sum), 6, '0', STR_PAD_LEFT) . "\0 ";
        $out = substr($out, 0, 148) . $chk . substr($out, 156);
        $out .= $body . str_repeat("\0", (512 - (strlen($body) % 512)) % 512) . str_repeat("\0", 1024);
        file_put_contents($tar, $out);
        $dest = fopen('php://memory', 'r+b');
        self::assertIsResource($dest);
        foreach ((new StreamingTarReader())->entries($tar) as $entry) {
            ($entry['readTo'])($dest);
            rewind($dest);
            self::assertSame($body, stream_get_contents($dest));
        }
    }

    public function testPaxSizeOverridesHeader(): void
    {
        $tar = $this->dir . '/pax-size.tar';
        $record = $this->paxRecord('size', '2');
        $out = $this->ustarHeader('@PaxHeader', strlen($record), 'x');
        $out .= $record;
        $out .= str_repeat("\0", (512 - (strlen($record) % 512)) % 512);
        $out .= $this->ustarHeader('s.txt', 0);
        $out .= 'OK' . str_repeat("\0", 510);
        $out .= str_repeat("\0", 1024);
        file_put_contents($tar, $out);
        foreach ((new StreamingTarReader())->entries($tar) as $entry) {
            self::assertSame(2, $entry['size']);
            self::assertSame('OK', ($entry['read'])());
        }
    }

    public function testRejectsBadChecksum(): void
    {
        $tar = $this->dir . '/bad.tar';
        $h = $this->ustarHeader('a.txt', 0);
        $h[0] = 'Z';
        file_put_contents($tar, $h . str_repeat("\0", 1024));
        $this->expectException(\RuntimeException::class);
        iterator_to_array((new StreamingTarReader())->entries($tar), false);
    }

    public function testTruncatedArchive(): void
    {
        $tar = $this->dir . '/trunc.tar';
        file_put_contents($tar, $this->ustarHeader('a.txt', 12) . 'short');
        $this->expectException(\RuntimeException::class);
        foreach ((new StreamingTarReader())->entries($tar) as $entry) {
            ($entry['read'])();
        }
    }

    /**
     * @param array<string, string> $files
     */
    private function writeUstar(string $path, array $files): void
    {
        $out = '';
        foreach ($files as $name => $body) {
            $out .= $this->ustarHeader($name, strlen($body));
            $out .= $body;
            $out .= str_repeat("\0", (512 - (strlen($body) % 512)) % 512);
        }
        $out .= str_repeat("\0", 1024);
        file_put_contents($path, $out);
    }

    private function writeGnuLong(string $path, string $name, string $body): void
    {
        $payload = $name . "\0";
        $out = $this->ustarHeader('././@LongLink', strlen($payload), 'L');
        $out .= $payload;
        $out .= str_repeat("\0", (512 - (strlen($payload) % 512)) % 512);
        $out .= $this->ustarHeader(substr($name, 0, 100), strlen($body));
        $out .= $body;
        $out .= str_repeat("\0", (512 - (strlen($body) % 512)) % 512);
        $out .= str_repeat("\0", 1024);
        file_put_contents($path, $out);
    }

    private function writePax(string $path, string $name, string $body): void
    {
        $record = $this->paxRecord('path', $name);
        $out = $this->ustarHeader('@PaxHeader', strlen($record), 'x');
        $out .= $record;
        $out .= str_repeat("\0", (512 - (strlen($record) % 512)) % 512);
        $out .= $this->ustarHeader(substr($name, 0, 100), strlen($body));
        $out .= $body;
        $out .= str_repeat("\0", (512 - (strlen($body) % 512)) % 512);
        $out .= str_repeat("\0", 1024);
        file_put_contents($path, $out);
    }

    private function writeHeaderFile(string $path, string $name, int $size, string $type, string $link): void
    {
        $out = $this->ustarHeader($name, $size, $type, $link);
        $out .= str_repeat("\0", 1024);
        file_put_contents($path, $out);
    }

    private function paxRecord(string $key, string $value): string
    {
        $payload = $key . '=' . $value . "\n";
        $len = strlen($payload) + 3;
        do {
            $record = $len . ' ' . $payload;
            if (strlen($record) === $len) {
                return $record;
            }
            $len = strlen($record);
        } while (true);
    }

    private function ustarHeader(string $name, int $size, string $type = '0', string $link = ''): string
    {
        $h = str_repeat("\0", 512);
        $this->poke($h, 0, substr($name, 0, 100));
        $this->poke($h, 100, str_pad('0644', 7, '0', STR_PAD_LEFT) . "\0");
        $this->poke($h, 108, str_pad('0000000', 7, '0', STR_PAD_LEFT) . "\0");
        $this->poke($h, 116, str_pad('0000000', 7, '0', STR_PAD_LEFT) . "\0");
        $this->poke($h, 124, str_pad(decoct($size), 11, '0', STR_PAD_LEFT) . "\0");
        $this->poke($h, 136, str_pad(decoct(time()), 11, '0', STR_PAD_LEFT) . "\0");
        $h[156] = $type;
        $this->poke($h, 157, substr($link, 0, 100));
        $this->poke($h, 257, 'ustar');
        $h[262] = "\0";
        $this->poke($h, 263, '00');
        $sum = 0;
        for ($i = 0; $i < 512; $i++) {
            $sum += $i >= 148 && $i < 156 ? 32 : ord($h[$i]);
        }
        $this->poke($h, 148, str_pad(decoct($sum), 6, '0', STR_PAD_LEFT) . "\0 ");

        return $h;
    }

    private function poke(string &$h, int $off, string $s): void
    {
        for ($i = 0, $n = strlen($s); $i < $n; $i++) {
            $h[$off + $i] = $s[$i];
        }
    }
}
