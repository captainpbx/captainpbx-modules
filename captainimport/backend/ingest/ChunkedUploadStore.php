<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Ingest;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Http\ConflictException;
use CaptainPbx\CaptainCore\Http\NotFoundException;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;

final class ChunkedUploadStore
{
    public const DEFAULT_CHUNK = 16_777_216;

    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly CurrentTenant $current,
        private readonly ImportPaths $paths,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function start(string $jobId, string $filename, int $size, ?int $chunkSize, ?string $fingerprint): array
    {
        $ctx = $this->current->requireTenant();
        $job = $this->factory->tenant('captainimport_jobs', $ctx)->find($jobId);
        if ($job === null) {
            throw new NotFoundException('Import job not found');
        }
        if ($size < 1 || $size > 500_000_000_000) {
            throw new ValidationException(['size' => ['invalid']]);
        }
        foreach ($this->factory->tenant('captainimport_uploads', $ctx)->where(['job_id' => $jobId]) as $existing) {
            if (in_array((string) $existing['status'], ['uploading', 'complete'], true)) {
                throw new ConflictException('This import already has an upload');
            }
        }
        $chunk = $chunkSize !== null && $chunkSize >= 64 && $chunkSize <= self::DEFAULT_CHUNK
            ? $chunkSize
            : self::DEFAULT_CHUNK;
        $total = (int) ceil($size / $chunk);
        $root = $this->paths->root();
        $free = disk_free_space($root);
        if ($free !== false && $free < $size + 1_048_576) {
            throw new ValidationException(['disk' => ['insufficient']]);
        }
        $id = $this->factory->tenant('captainimport_uploads', $ctx)->insert([
            'job_id' => $jobId,
            'filename' => basename($filename) !== '' ? basename($filename) : 'backup.bin',
            'size' => $size,
            'chunk_size' => $chunk,
            'chunks_total' => $total,
            'chunk_bitmap' => null,
            'fingerprint' => $fingerprint,
            'status' => 'uploading',
        ]);
        $dest = $this->paths->uploadFile($jobId);
        $fh = fopen($dest, 'c+b');
        if ($fh === false) {
            throw new \RuntimeException('upload_unwritable');
        }
        ftruncate($fh, $size);
        fclose($fh);

        return $this->public($id);
    }

    /**
     * @return array<string, mixed>
     */
    public function get(string $uploadId): array
    {
        return $this->public($uploadId);
    }

    /**
     * @param resource $body
     * @return array<string, mixed>
     */
    public function putChunk(string $uploadId, int $index, $body, string $sha256): array
    {
        $ctx = $this->current->requireTenant();
        $row = $this->factory->tenant('captainimport_uploads', $ctx)->find($uploadId);
        if ($row === null) {
            throw new NotFoundException('Upload not found');
        }
        if ((string) $row['status'] === 'complete') {
            throw new ConflictException('This upload is already complete');
        }
        $total = (int) $row['chunks_total'];
        if ($index < 0 || $index >= $total) {
            throw new ValidationException(['chunk' => ['invalid']]);
        }
        $chunkSize = (int) $row['chunk_size'];
        $fileSize = (int) $row['size'];
        $expected = $index === $total - 1
            ? $fileSize - ($index * $chunkSize)
            : $chunkSize;
        if ($expected < 1) {
            throw new ValidationException(['chunk' => ['invalid']]);
        }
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
        $path = $this->paths->uploadFile((string) $row['job_id']);
        $fh = fopen($path, 'c+b');
        if ($fh === false) {
            fclose($tmp);
            throw new \RuntimeException('upload_unwritable');
        }
        fseek($fh, $index * $chunkSize);
        stream_copy_to_stream($tmp, $fh);
        fclose($fh);
        fclose($tmp);
        $chunks = $this->factory->tenant('captainimport_upload_chunks', $ctx);
        $dup = $chunks->where(['upload_id' => $uploadId, 'chunk_index' => $index]);
        if ($dup !== []) {
            $chunks->update((string) $dup[0]['id'], [
                'sha256' => $got,
                'bytes' => $written,
            ]);
        } else {
            $chunks->insert([
                'upload_id' => $uploadId,
                'chunk_index' => $index,
                'sha256' => $got,
                'bytes' => $written,
            ]);
        }

        return $this->public($uploadId);
    }

    /**
     * @return array<string, mixed>
     */
    public function complete(string $uploadId): array
    {
        $ctx = $this->current->requireTenant();
        $row = $this->factory->tenant('captainimport_uploads', $ctx)->find($uploadId);
        if ($row === null) {
            throw new NotFoundException('Upload not found');
        }
        $have = count($this->factory->tenant('captainimport_upload_chunks', $ctx)->where(['upload_id' => $uploadId]));
        if ($have !== (int) $row['chunks_total']) {
            throw new ValidationException(['chunks' => ['incomplete']]);
        }
        $path = $this->paths->uploadFile((string) $row['job_id']);
        $size = is_file($path) ? (int) filesize($path) : 0;
        if ($size !== (int) $row['size']) {
            throw new ValidationException(['size' => ['mismatch']]);
        }
        $this->factory->tenant('captainimport_uploads', $ctx)->update($uploadId, ['status' => 'complete']);

        return $this->public($uploadId);
    }

    /**
     * @return list<array{name: string, bytes: int}>
     */
    public function inbox(): array
    {
        $dir = $this->paths->inboxDir();
        $out = [];
        foreach (scandir($dir) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $path = $dir . '/' . $name;
            if (is_file($path)) {
                $out[] = ['name' => $name, 'bytes' => (int) filesize($path)];
            }
        }

        return $out;
    }

    public function inboxPath(string $file): string
    {
        $base = basename(str_replace("\0", '', $file));
        if ($base === '' || $base === '.' || $base === '..') {
            throw new ValidationException(['file' => ['invalid']]);
        }
        $path = $this->paths->inboxDir() . '/' . $base;
        $real = realpath($path);
        $root = realpath($this->paths->inboxDir());
        $prefix = $root !== false ? rtrim($root, '/') . '/' : '';
        if ($real === false || $root === false || !str_starts_with($real, $prefix)) {
            throw new ValidationException(['file' => ['denied']]);
        }

        return $real;
    }

    public function completePathForJob(string $jobId): string
    {
        $ctx = $this->current->requireTenant();

        return $this->completePath($ctx, $jobId);
    }

    public function completePath(\CaptainPbx\CaptainCore\Database\Tenant\TenantContext $ctx, string $jobId): string
    {
        $found = null;
        foreach ($this->factory->tenant('captainimport_uploads', $ctx)->where(['job_id' => $jobId]) as $row) {
            if ((string) $row['status'] === 'complete') {
                $found = $row;
            }
        }
        if ($found === null) {
            throw new ValidationException(['upload' => ['missing']]);
        }
        $path = $this->paths->uploadFile($jobId);
        if (!is_file($path)) {
            throw new ValidationException(['upload' => ['missing']]);
        }

        return $path;
    }

    /**
     * @return array<string, mixed>
     */
    private function public(string $id): array
    {
        $ctx = $this->current->requireTenant();
        $row = $this->factory->tenant('captainimport_uploads', $ctx)->find($id);
        if ($row === null) {
            throw new NotFoundException('Upload not found');
        }
        $done = count($this->factory->tenant('captainimport_upload_chunks', $ctx)->where(['upload_id' => $id]));

        return [
            'id' => $row['id'],
            'job_id' => $row['job_id'],
            'filename' => $row['filename'],
            'size' => (int) $row['size'],
            'chunk_size' => (int) $row['chunk_size'],
            'chunks_total' => (int) $row['chunks_total'],
            'chunks_done' => $done,
            'status' => $row['status'],
        ];
    }
}
