<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Sounds\Importing;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Importing\ImportExisting;
use CaptainPbx\CaptainCore\Importing\ImportIssue;
use CaptainPbx\CaptainCore\Importing\ImportMediaTarget;
use CaptainPbx\CaptainCore\Importing\ImportMode;
use CaptainPbx\CaptainCore\Importing\ImportOutcome;
use CaptainPbx\CaptainCore\Importing\ImportRefs;
use CaptainPbx\CaptainCore\Importing\ImportTarget;
use CaptainPbx\CaptainCore\Importing\TenantWork;
use CaptainPbx\CaptainCore\Media\MediaConvert;
use CaptainPbx\CaptainCore\Media\TenantMediaPaths;

final class PromptImportTarget implements ImportTarget, ImportMediaTarget
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly TenantWork $tenants,
        private readonly MediaConvert $convert,
        private readonly TenantMediaPaths $mediaPaths,
    ) {
    }

    public function kind(): string
    {
        return 'prompt';
    }

    public function dependsOn(): array
    {
        return [];
    }

    public function naturalKey(array $record): string
    {
        $source = trim((string) ($record['source_id'] ?? ''));
        if ($source !== '') {
            return $source;
        }

        return 'name:' . strtolower(trim((string) ($record['name'] ?? '')));
    }

    public function findExisting(TenantContext $tenant, string $naturalKey): ?ImportExisting
    {
        $name = str_starts_with($naturalKey, 'name:') ? substr($naturalKey, 5) : '';

        return $this->tenants->run($tenant, function () use ($tenant, $naturalKey, $name): ?ImportExisting {
            foreach ($this->factory->tenant('prompts', $tenant)->all() as $row) {
                $rowName = strtolower((string) ($row['name'] ?? ''));
                if (($name !== '' && $rowName === $name) || ($naturalKey !== '' && str_contains((string) ($row['description'] ?? ''), $naturalKey))) {
                    return new ImportExisting((string) $row['id'], $row);
                }
            }

            return null;
        });
    }

    public function validate(TenantContext $tenant, array $record, ImportRefs $refs): array
    {
        if (trim((string) ($record['name'] ?? '')) === '') {
            return [new ImportIssue(ImportIssue::BLOCKER, 'sound_missing', 'name')];
        }

        return [];
    }

    public function upsert(TenantContext $tenant, array $record, ImportMode $mode, ImportRefs $refs): ImportOutcome
    {
        if ($mode === ImportMode::Skip) {
            return new ImportOutcome(ImportOutcome::SKIPPED, '');
        }
        $name = trim((string) ($record['name'] ?? ''));
        if ($name === '') {
            return new ImportOutcome(ImportOutcome::SKIPPED, '');
        }

        return $this->tenants->run($tenant, function () use ($tenant, $record, $name, $mode): ImportOutcome {
            $table = $this->factory->tenant('prompts', $tenant);
            foreach ($table->all() as $row) {
                if ((string) ($row['name'] ?? '') === $name) {
                    return new ImportOutcome(
                        $mode === ImportMode::CreateOnly ? ImportOutcome::UNCHANGED : ImportOutcome::UPDATED,
                        (string) $row['id'],
                    );
                }
            }
            $status = (string) ($record['audio_status'] ?? 'missing');
            if (!in_array($status, ['missing', 'ready'], true)) {
                $status = 'missing';
            }
            $id = $table->insert([
                'name' => $name,
                'description' => trim((string) ($record['description'] ?? '')),
                'status' => $status,
                'duration_ms' => null,
                'formats_json' => '[]',
                'source' => 'import',
                'checksum' => null,
                'filename' => null,
                'bytes' => null,
            ]);
            $media = trim((string) ($record['media_path'] ?? ''));
            if ($media !== '' && is_file($media)) {
                $this->attach($tenant, $id, $media);
            }

            return new ImportOutcome(ImportOutcome::CREATED, $id);
        });
    }

    public function store(TenantContext $tenant, array $meta, string $sourcePath, ImportRefs $refs): ImportOutcome
    {
        $id = trim((string) ($meta['id'] ?? ''));
        if ($id === '') {
            return new ImportOutcome(ImportOutcome::SKIPPED, '');
        }
        $this->attach($tenant, $id, $sourcePath);

        return new ImportOutcome(ImportOutcome::UPDATED, $id);
    }

    public function snapshot(TenantContext $tenant, string $id): array
    {
        return $this->tenants->run($tenant, function () use ($tenant, $id): array {
            $row = $this->factory->tenant('prompts', $tenant)->find($id);

            return $row ?? [];
        });
    }

    public function restore(TenantContext $tenant, string $id, array $snapshot): void
    {
        $this->tenants->run($tenant, function () use ($tenant, $id, $snapshot): void {
            $fields = [];
            foreach (['name', 'description', 'status', 'filename'] as $key) {
                if (array_key_exists($key, $snapshot)) {
                    $fields[$key] = $snapshot[$key];
                }
            }
            if ($fields !== []) {
                $this->factory->tenant('prompts', $tenant)->update($id, $fields);
            }
        });
    }

    public function remove(TenantContext $tenant, string $id): void
    {
        $this->tenants->run($tenant, function () use ($tenant, $id): void {
            $table = $this->factory->tenant('prompts', $tenant);
            if ($table->find($id) !== null) {
                $table->delete($id);
            }
            $this->wipeDir($this->mediaPaths->promptsDir($tenant->tenantId(), $id));
        });
    }

    private function attach(TenantContext $tenant, string $id, string $sourcePath): void
    {
        $sourcePath = $this->allowedSource($sourcePath);
        $this->tenants->run($tenant, function () use ($tenant, $id, $sourcePath): void {
            $ext = strtolower(pathinfo($sourcePath, PATHINFO_EXTENSION) ?: 'wav');
            $dir = $this->mediaPaths->ensureDir($this->mediaPaths->promptsDir($tenant->tenantId(), $id));
            $src = $dir . '/src.' . $ext;
            if (!@copy($sourcePath, $src)) {
                throw new ValidationException(['file' => ['store_failed']]);
            }
            $dest = $dir . '/prompt.wav';
            $meta = $this->convert->toWav($src, $dest);
            if ($src !== $dest && is_file($src)) {
                @unlink($src);
            }
            $this->mediaPaths->allowAsteriskPlayback($dest);
            $this->factory->tenant('prompts', $tenant)->update($id, [
                'status' => 'ready',
                'filename' => 'prompt.wav',
                'bytes' => (int) ($meta['bytes'] ?? (filesize($dest) ?: 0)),
                'checksum' => hash_file('sha256', $dest) ?: null,
                'formats_json' => json_encode(['wav' => 'prompt.wav'], JSON_THROW_ON_ERROR),
                'source' => 'import',
            ]);
        });
    }

    private function allowedSource(string $path): string
    {
        $real = realpath($path);
        if ($real === false || !is_file($real)) {
            throw new ValidationException(['file' => ['upload_failed']]);
        }
        $root = realpath($this->mediaPaths->dataRoot());
        if (is_string($root) && $root !== '' && str_starts_with($real, $root . '/')) {
            return $real;
        }
        throw new ValidationException(['file' => ['path_not_allowlisted']]);
    }

    private function wipeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_file($path) || is_link($path)) {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }

    public function finish(TenantContext $tenant): void
    {
    }
}
