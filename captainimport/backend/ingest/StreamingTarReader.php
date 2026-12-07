<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Ingest;

/**
 * PHP-only ustar/PAX/GNU reader. Never shells out to tar.
 *
 * @phpstan-type TarEntry array{name: string, size: int, type: string, reason?: string, read: callable(): string, readTo: callable(resource): void}
 */
final class StreamingTarReader
{
    public const MAX_ENTRY_BYTES = 512 * 1024 * 1024;
    public const MAX_NAME_BYTES = 4096;

    /** @var list<array{name: string, reason: string}> */
    private array $skipped = [];

    /**
     * @return list<array{name: string, reason: string}>
     */
    public function skipped(): array
    {
        return $this->skipped;
    }

    /**
     * @return \Generator<int, array{name: string, size: int, type: string, reason?: string, read: callable(): string, readTo: callable(resource): void}>
     */
    public function entries(string $path): \Generator
    {
        $this->skipped = [];
        $stream = $this->open($path);
        try {
            $pendingName = null;
            $pax = [];
            while (!feof($stream)) {
                $header = $this->readExact($stream, 512);
                if ($header === null || $header === str_repeat("\0", 512)) {
                    break;
                }
                if (strlen($header) < 512) {
                    throw new \RuntimeException('truncated_archive');
                }
                $this->assertChecksum($header);
                $type = $header[156] === "\0" ? '0' : $header[156];
                $size = $this->tarNumber(substr($header, 124, 12));
                $name = rtrim(substr($header, 0, 100), "\0");
                $prefix = rtrim(substr($header, 345, 155), "\0");
                if ($prefix !== '' && $name !== '') {
                    $name = $prefix . '/' . $name;
                }
                if ($type === 'L' || str_contains($name, '@LongLink')) {
                    $pendingName = rtrim($this->readPadded($stream, $size, false), "\0");
                    continue;
                }
                if ($type === 'x' || $type === 'g' || str_contains($name, 'PaxHeader')) {
                    $block = $this->readPadded($stream, $size, false);
                    if ($type !== 'g') {
                        $pax = $this->paxFields($block);
                    }
                    continue;
                }
                if ($pendingName !== null) {
                    $name = $pendingName;
                    $pendingName = null;
                }
                if (isset($pax['path'])) {
                    $name = $pax['path'];
                }
                if (isset($pax['size']) && is_numeric($pax['size'])) {
                    $size = (int) $pax['size'];
                }
                $pax = [];
                if ($type === '1' || $type === '2') {
                    $this->skipPadded($stream, $size);
                    $reason = $type === '2' ? 'symlink' : 'hardlink';
                    $this->skipped[] = ['name' => $name, 'reason' => $reason];
                    yield [
                        'name' => $name,
                        'size' => 0,
                        'type' => 'skip',
                        'reason' => $reason,
                        'read' => static fn (): string => '',
                        'readTo' => static function ($dest): void {
                        },
                    ];
                    continue;
                }
                $this->assertSafeName($name);
                $dataOffset = ftell($stream);
                if ($dataOffset === false) {
                    throw new \RuntimeException('truncated_archive');
                }
                $captured = false;
                $read = function () use ($stream, $size, &$captured): string {
                    if ($captured) {
                        throw new \RuntimeException('entry_consumed');
                    }
                    $captured = true;

                    return $this->readPadded($stream, $size, true);
                };
                $readTo = function ($dest) use ($stream, $size, &$captured): void {
                    if ($captured) {
                        throw new \RuntimeException('entry_consumed');
                    }
                    $captured = true;
                    $this->copyPadded($stream, $size, $dest);
                };
                $kind = $type === '5' ? 'dir' : 'file';
                yield [
                    'name' => $name,
                    'size' => $size,
                    'type' => $kind,
                    'read' => $read,
                    'readTo' => $readTo,
                ];
                if (!$captured) {
                    $this->skipPadded($stream, $size);
                }
            }
        } finally {
            fclose($stream);
        }
    }

    /**
     * @return resource
     */
    private function open(string $path)
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new \RuntimeException('archive_unreadable');
        }
        $fh = fopen($path, 'rb');
        if ($fh === false) {
            throw new \RuntimeException('archive_unreadable');
        }
        $magic = fread($fh, 2);
        rewind($fh);
        if ($magic === "\x1f\x8b") {
            fclose($fh);
            $zh = fopen('compress.zlib://' . $path, 'rb');
            if ($zh === false) {
                throw new \RuntimeException('archive_unreadable');
            }

            return $zh;
        }

        return $fh;
    }

    private function assertSafeName(string $name): void
    {
        if ($name === '' || strlen($name) > self::MAX_NAME_BYTES) {
            throw new \RuntimeException('unsafe_path');
        }
        $norm = str_replace('\\', '/', $name);
        if (str_starts_with($norm, '/') || str_contains($norm, "\0")) {
            throw new \RuntimeException('unsafe_path');
        }
        foreach (explode('/', $norm) as $part) {
            if ($part === '..') {
                throw new \RuntimeException('unsafe_path');
            }
        }
    }

    /**
     * @return array<string, string>
     */
    private function paxFields(string $block): array
    {
        $out = [];
        $i = 0;
        $len = strlen($block);
        while ($i < $len) {
            $sp = strpos($block, ' ', $i);
            if ($sp === false) {
                break;
            }
            $recLen = (int) substr($block, $i, $sp - $i);
            if ($recLen < 1) {
                break;
            }
            $record = substr($block, $i, $recLen);
            $eq = strpos($record, '=', $sp - $i + 1);
            if ($eq !== false) {
                $key = substr($record, $sp - $i + 1, $eq - ($sp - $i + 1));
                $val = rtrim(substr($record, $eq + 1), "\n\0");
                $out[$key] = $val;
            }
            $i += $recLen;
        }

        return $out;
    }

    private function assertChecksum(string $header): void
    {
        $sum = 0;
        for ($i = 0; $i < 512; $i++) {
            $sum += ($i >= 148 && $i < 156) ? 32 : ord($header[$i]);
        }
        $raw = trim(str_replace("\0", '', substr($header, 148, 8)));
        if ($raw === '' || !preg_match('/^[0-7]+$/', $raw)) {
            throw new \RuntimeException('bad_checksum');
        }
        if ($sum !== (int) octdec($raw)) {
            throw new \RuntimeException('bad_checksum');
        }
    }

    /** @param resource $stream */
    private function readExact($stream, int $n): ?string
    {
        if ($n === 0) {
            return '';
        }
        $buf = '';
        while (strlen($buf) < $n) {
            $chunk = fread($stream, $n - strlen($buf));
            if ($chunk === false || $chunk === '') {
                return $buf === '' ? null : $buf;
            }
            $buf .= $chunk;
        }

        return $buf;
    }

    /** @param resource $stream */
    private function readPadded($stream, int $size, bool $limit): string
    {
        if ($limit && $size > self::MAX_ENTRY_BYTES) {
            throw new \RuntimeException('entry_too_large');
        }
        $data = $this->readExact($stream, $size) ?? '';
        if (strlen($data) < $size) {
            throw new \RuntimeException('truncated_archive');
        }
        $this->readPad($stream, $size);

        return $data;
    }

    /**
     * @param resource $stream
     * @param resource $dest
     */
    private function copyPadded($stream, int $size, $dest): void
    {
        if ($size > self::MAX_ENTRY_BYTES) {
            throw new \RuntimeException('entry_too_large');
        }
        $left = $size;
        while ($left > 0) {
            $n = min(65536, $left);
            $got = fread($stream, $n);
            if ($got === false || $got === '') {
                throw new \RuntimeException('truncated_archive');
            }
            fwrite($dest, $got);
            $left -= strlen($got);
        }
        $this->readPad($stream, $size);
    }

    /** @param resource $stream */
    private function readPad($stream, int $size): void
    {
        $pad = (512 - ($size % 512)) % 512;
        if ($pad > 0) {
            $this->readExact($stream, $pad);
        }
    }

    /** @param resource $stream */
    private function skipPadded($stream, int $size): void
    {
        $total = $size + ((512 - ($size % 512)) % 512);
        if ($total === 0) {
            return;
        }
        $left = $total;
        while ($left > 0) {
            $n = min(65536, $left);
            $got = fread($stream, $n);
            if ($got === false || $got === '') {
                throw new \RuntimeException('truncated_archive');
            }
            $left -= strlen($got);
        }
    }

    private function tarNumber(string $raw): int
    {
        if ($raw === '') {
            return 0;
        }
        $first = ord($raw[0]);
        if (($first & 0x80) !== 0) {
            $n = $first & 0x7f;
            $len = strlen($raw);
            for ($i = 1; $i < $len; $i++) {
                $n = ($n << 8) + ord($raw[$i]);
            }

            return $n;
        }

        $raw = trim(str_replace("\0", '', $raw));
        if ($raw === '') {
            return 0;
        }
        if (!preg_match('/^[0-7]+$/', $raw)) {
            return 0;
        }

        return (int) octdec($raw);
    }
}
