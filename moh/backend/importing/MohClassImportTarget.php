<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Moh\Importing;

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
use CaptainPbx\Modules\Moh\Service\MohService;

final class MohClassImportTarget implements ImportTarget, ImportMediaTarget
{
    public function __construct(
        private readonly MohService $moh,
        private readonly RecordsFactory $factory,
        private readonly TenantWork $tenants,
        private readonly MediaConvert $convert,
        private readonly TenantMediaPaths $mediaPaths,
    ) {
    }

    public function kind(): string
    {
        return 'moh_class';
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

        return 'name:' . strtolower(trim((string) ($record['class_key'] ?? $record['name'] ?? '')));
    }

    public function findExisting(TenantContext $tenant, string $naturalKey): ?ImportExisting
    {
        $key = str_starts_with($naturalKey, 'name:') ? substr($naturalKey, 5) : '';

        return $this->tenants->run($tenant, function () use ($naturalKey, $key): ?ImportExisting {
            foreach ($this->moh->list() as $row) {
                $classKey = strtolower((string) ($row['class_key'] ?? ''));
                $name = strtolower((string) ($row['name'] ?? ''));
                if (($key !== '' && ($classKey === $key || $name === $key)) || ($naturalKey !== '' && $classKey === $naturalKey)) {
                    return new ImportExisting((string) $row['id'], $row);
                }
            }

            return null;
        });
    }

    public function validate(TenantContext $tenant, array $record, ImportRefs $refs): array
    {
        $key = trim((string) ($record['class_key'] ?? ''));
        if ($key !== '' && preg_match('/^[a-z0-9-]{1,64}$/', $key) !== 1) {
            return [new ImportIssue(ImportIssue::BLOCKER, 'moh_files_unlisted', 'class_key')];
        }

        return [];
    }

    public function upsert(TenantContext $tenant, array $record, ImportMode $mode, ImportRefs $refs): ImportOutcome
    {
        if ($mode === ImportMode::Skip || trim((string) ($record['class_key'] ?? '')) === '') {
            return new ImportOutcome(ImportOutcome::SKIPPED, '');
        }

        return $this->tenants->run($tenant, function () use ($tenant, $record, $mode, $refs): ImportOutcome {
            $key = trim((string) $record['class_key']);
            foreach ($this->moh->list() as $row) {
                if ((string) ($row['class_key'] ?? '') === $key) {
                    return new ImportOutcome(
                        $mode === ImportMode::CreateOnly ? ImportOutcome::UNCHANGED : ImportOutcome::UPDATED,
                        (string) $row['id'],
                    );
                }
            }
            $created = $this->moh->create([
                'name' => (string) ($record['name'] ?? $key),
                'class_key' => $key,
                'sort' => (string) ($record['sort'] ?? 'alpha'),
                'mode' => 'files',
                'is_default' => false,
                'enabled' => !isset($record['enabled']) || !empty($record['enabled']),
            ]);
            $id = (string) $created['id'];
            try {
                $this->storeAll($tenant, $id, $record, $refs);
            } catch (\Throwable $e) {
                // A half filled class would look finished on the next try, so take it out again.
                $this->moh->delete($id);
                throw $e;
            }
            // Only now, so a failed class never takes the default away from the one in use.
            if (!empty($record['is_default'])) {
                $this->moh->update($id, ['is_default' => true]);
            }

            return new ImportOutcome(ImportOutcome::CREATED, $id);
        });
    }

    /**
     * @param array<string, mixed> $record
     */
    private function storeAll(TenantContext $tenant, string $classId, array $record, ImportRefs $refs): void
    {
        foreach ((array) ($record['files'] ?? []) as $file) {
            if (!is_array($file)) {
                continue;
            }
            $path = trim((string) ($file['path'] ?? ''));
            if ($path !== '' && is_file($path)) {
                $this->store($tenant, ['id' => $classId, 'name' => (string) ($file['name'] ?? 'track.wav')], $path, $refs);
            }
        }
    }

    public function snapshot(TenantContext $tenant, string $id): array
    {
        return $this->tenants->run($tenant, function () use ($id): array {
            foreach ($this->moh->list() as $row) {
                if ((string) ($row['id'] ?? '') === $id) {
                    return $row;
                }
            }

            return [];
        });
    }

    public function restore(TenantContext $tenant, string $id, array $snapshot): void
    {
        $this->tenants->run($tenant, function () use ($id, $snapshot): void {
            $this->moh->update($id, [
                'name' => (string) ($snapshot['name'] ?? ''),
                'sort' => (string) ($snapshot['sort'] ?? 'alpha'),
                'is_default' => !empty($snapshot['is_default']),
                'enabled' => !empty($snapshot['enabled']),
            ]);
        });
    }

    public function remove(TenantContext $tenant, string $id): void
    {
        $this->tenants->run($tenant, function () use ($id): void {
            $this->moh->delete($id);
        });
    }

    public function store(TenantContext $tenant, array $meta, string $sourcePath, ImportRefs $refs): ImportOutcome
    {
        $classId = trim((string) ($meta['id'] ?? ''));
        $sourcePath = $this->allowedSource($sourcePath);
        if ($classId === '') {
            return new ImportOutcome(ImportOutcome::SKIPPED, '');
        }
        $this->tenants->run($tenant, function () use ($tenant, $classId, $sourcePath, $meta): void {
            $ext = strtolower(pathinfo($sourcePath, PATHINFO_EXTENSION) ?: 'wav');
            $base = preg_replace('/[^a-zA-Z0-9._-]/', '_', pathinfo((string) ($meta['name'] ?? 'track'), PATHINFO_FILENAME)) ?: 'track';
            $safe = $base . '.wav';
            $dir = $this->mediaPaths->ensureDir($this->mediaPaths->mohDir($tenant->tenantId(), $classId));
            $src = $dir . '/src.' . $ext;
            if (!@copy($sourcePath, $src)) {
                throw new ValidationException(['file' => ['store_failed']]);
            }
            $dest = $dir . '/' . $safe;
            $converted = $this->convert->toWav($src, $dest);
            if ($src !== $dest && is_file($src)) {
                @unlink($src);
            }
            $this->mediaPaths->allowAsteriskMohDir($dir);
            $count = count($this->factory->tenant('moh_files', $tenant)->where(['class_id' => $classId]));
            $this->factory->tenant('moh_files', $tenant)->insert([
                'class_id' => $classId,
                'filename' => $safe,
                'bytes' => (int) ($converted['bytes'] ?? (filesize($dest) ?: 0)),
                'sort_order' => $count,
            ]);
        });

        return new ImportOutcome(ImportOutcome::UPDATED, $classId);
    }

    public function finish(TenantContext $tenant): void
    {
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
}
