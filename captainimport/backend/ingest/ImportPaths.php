<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Ingest;

use CaptainPbx\CaptainCore\Database\Ulid;
use CaptainPbx\CaptainCore\Media\TenantMediaPaths;

final class ImportPaths
{
    public function __construct(
        private readonly TenantMediaPaths $media,
    ) {
    }

    public function root(): string
    {
        return $this->ensure($this->media->dataRoot() . '/import');
    }

    public function inboxDir(): string
    {
        return $this->ensure($this->root() . '/inbox');
    }

    public function jobDir(string $jobId): string
    {
        Ulid::assertValid($jobId);

        return $this->ensure($this->root() . '/' . $jobId);
    }

    public function uploadFile(string $jobId): string
    {
        return $this->jobDir($jobId) . '/upload.bin';
    }

    public function stagingFile(string $jobId): string
    {
        return $this->jobDir($jobId) . '/staging.sqlite';
    }

    private function ensure(string $path): string
    {
        if (!is_dir($path) && !@mkdir($path, 0700, true) && !is_dir($path)) {
            throw new \RuntimeException('import_dir_unavailable');
        }
        if (!is_writable($path)) {
            throw new \RuntimeException('import_dir_unavailable');
        }

        return $path;
    }
}
