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

    public function pruneExpired(string $jobId): void
    {
        Ulid::assertValid($jobId);
        $root = $this->root();
        $dir = $root . '/' . $jobId;
        if (is_link($dir) || !is_dir($dir)) {
            return;
        }
        $realRoot = realpath($root);
        $real = realpath($dir);
        if ($realRoot === false || $real === false || $real !== $realRoot . '/' . $jobId) {
            return;
        }
        $keep = $real . '/report';
        $names = scandir($real);
        if ($names === false) {
            return;
        }
        foreach ($names as $name) {
            if ($name === '.' || $name === '..' || $real . '/' . $name === $keep) {
                continue;
            }
            $path = $real . '/' . $name;
            if (is_link($path) || !is_dir($path)) {
                @unlink($path);
                continue;
            }
            $this->wipe($path);
        }
    }

    public function removeJobDir(string $jobId): void
    {
        Ulid::assertValid($jobId);
        $root = $this->root();
        $dir = $root . '/' . $jobId;
        if (is_link($dir)) {
            @unlink($dir);

            return;
        }
        if (!is_dir($dir)) {
            return;
        }
        $realRoot = realpath($root);
        $real = realpath($dir);
        if ($realRoot === false || $real === false || $real !== $realRoot . '/' . $jobId) {
            return;
        }
        $this->wipe($real);
    }

    /**
     * @param array<string, true> $keep open or running job ids
     */
    public function removeJobDirsExcept(array $keep): int
    {
        $root = $this->root();
        $names = scandir($root);
        if ($names === false) {
            return 0;
        }
        $n = 0;
        foreach ($names as $name) {
            if ($name === '.' || $name === '..' || $name === 'inbox' || !Ulid::isValid($name) || isset($keep[$name])) {
                continue;
            }
            $this->removeJobDir($name);
            $n++;
        }

        return $n;
    }

    private function wipe(string $dir): void
    {
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $file) {
            if ($file->isLink() || !$file->isDir()) {
                @unlink($file->getPathname());
            } else {
                @rmdir($file->getPathname());
            }
        }
        unset($it);
        @rmdir($dir);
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
