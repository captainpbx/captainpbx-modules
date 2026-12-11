<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Ingest;

use CaptainPbx\CaptainCore\Database\Ulid;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Http\ConflictException;
use CaptainPbx\CaptainCore\Http\NotFoundException;

/**
 * Chunked upload straight into the platform inbox, before an organization exists.
 */
final class InboxStaging
{
    public function __construct(
        private readonly ImportPaths $paths,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function start(string $filename, int $size, ?int $chunkSize): array
    {
        if ($size < 1 || $size > 500_000_000_000) {
            throw new ValidationException(['size' => ['invalid']]);
        }
        $name = $this->fileName($filename);
        $dest = $this->paths->inboxDir() . '/' . $name;
        if (is_file($dest)) {
            throw new ConflictException('That backup is already in the list');
        }
        $chunk = $chunkSize !== null && $chunkSize >= 64 && $chunkSize <= ChunkedUploadStore::DEFAULT_CHUNK
            ? $chunkSize
            : ChunkedUploadStore::DEFAULT_CHUNK;
        $total = (int) ceil($size / $chunk);
        $id = Ulid::generate();
        $bin = $this->partBin($id);
        $fh = fopen($bin, 'c+b');
        if ($fh === false) {
            throw new \RuntimeException('upload_unwritable');
        }
        ftruncate($fh, $size);
        fclose($fh);
        $this->writeMeta($id, [
            'filename' => $name,
            'size' => $size,
            'chunk_size' => $chunk,
            'chunks_total' => $total,
            'got' => [],
        ]);

        return ['id' => $id, 'chunks_total' => $total, 'filename' => $name];
    }

    /**
     * @param resource $body
     * @return array<string, mixed>
     */
    public function putChunk(string $id, int $index, $body, string $sha256): array
    {
        $meta = $this->meta($id);
        $total = (int) $meta['chunks_total'];
        if ($index < 0 || $index >= $total) {
            throw new ValidationException(['chunk' => ['invalid']]);
        }
        $chunkSize = (int) $meta['chunk_size'];
        $fileSize = (int) $meta['size'];
        $expected = $index === $total - 1 ? $fileSize - ($index * $chunkSize) : $chunkSize;
        $tmp = fopen('php://temp', 'w+b');
        if ($tmp === false) {
            throw new \RuntimeException('upload_unwritable');
        }
        stream_copy_to_stream($body, $tmp);
        $written = (int) ftell($tmp);
        if ($written !== $expected) {
            fclose($tmp);
            throw new ValidationException(['chunk' => ['length']]);
        }
        rewind($tmp);
        $digest = hash_init('sha256');
        hash_update_stream($digest, $tmp);
        $got = hash_final($digest);
        $want = strtolower(trim($sha256));
        if ($want === '' || !hash_equals($got, $want)) {
            fclose($tmp);
            throw new ValidationException(['chunk' => ['sha256']]);
        }
        rewind($tmp);
        $fh = fopen($this->partBin($id), 'c+b');
        if ($fh === false) {
            fclose($tmp);
            throw new \RuntimeException('upload_unwritable');
        }
        fseek($fh, $index * $chunkSize);
        stream_copy_to_stream($tmp, $fh);
        fclose($fh);
        fclose($tmp);
        $have = is_array($meta['got'] ?? null) ? $meta['got'] : [];
        $have[] = $index;
        $meta['got'] = array_values(array_unique(array_map('intval', $have)));
        $this->writeMeta($id, $meta);

        return ['id' => $id, 'chunks_total' => $total];
    }

    /**
     * @return array{file: string}
     */
    public function complete(string $id): array
    {
        $meta = $this->meta($id);
        $have = is_array($meta['got'] ?? null) ? count(array_unique($meta['got'])) : 0;
        if ($have !== (int) $meta['chunks_total']) {
            throw new ValidationException(['chunks' => ['incomplete']]);
        }
        $bin = $this->partBin($id);
        $size = is_file($bin) ? (int) filesize($bin) : 0;
        if ($size !== (int) $meta['size']) {
            throw new ValidationException(['size' => ['mismatch']]);
        }
        $name = $this->fileName((string) $meta['filename']);
        $dest = $this->paths->inboxDir() . '/' . $name;
        if (is_file($dest)) {
            throw new ConflictException('That backup is already in the list');
        }
        if (!@rename($bin, $dest)) {
            throw new \RuntimeException('upload_unwritable');
        }
        @unlink($this->partMeta($id));

        return ['file' => $name];
    }

    private function fileName(string $filename): string
    {
        $name = basename(str_replace("\0", '', $filename));
        if ($name === '' || $name === '.' || $name === '..' || $name === 'backup.bin' || $name === 'upload.bin' || str_starts_with($name, '.')) {
            throw new ValidationException(['filename' => ['invalid']]);
        }

        return $name;
    }

    private function partsDir(): string
    {
        $dir = $this->paths->inboxDir() . '/.parts';
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new \RuntimeException('upload_unwritable');
        }

        return $dir;
    }

    private function partBin(string $id): string
    {
        Ulid::assertValid($id);

        return $this->partsDir() . '/' . $id . '.bin';
    }

    private function partMeta(string $id): string
    {
        Ulid::assertValid($id);

        return $this->partsDir() . '/' . $id . '.json';
    }

    /**
     * @return array<string, mixed>
     */
    private function meta(string $id): array
    {
        $path = $this->partMeta($id);
        if (!is_file($path)) {
            throw new NotFoundException('Upload not found');
        }
        $data = json_decode((string) file_get_contents($path), true);

        return is_array($data) ? $data : [];
    }

    /**
     * @param array<string, mixed> $meta
     */
    private function writeMeta(string $id, array $meta): void
    {
        $path = $this->partMeta($id);
        file_put_contents($path, json_encode($meta, JSON_THROW_ON_ERROR));
    }
}
