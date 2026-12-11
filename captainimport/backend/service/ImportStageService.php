<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Service;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Http\NotFoundException;
use CaptainPbx\Modules\CaptainImport\Ingest\ArchiveClassifier;
use CaptainPbx\Modules\CaptainImport\Ingest\ChunkedUploadStore;
use CaptainPbx\Modules\CaptainImport\Ingest\MediaCatalog;
use CaptainPbx\Modules\CaptainImport\Ingest\ImportPaths;
use CaptainPbx\Modules\CaptainImport\Ingest\StreamingTarReader;
use CaptainPbx\Modules\CaptainImport\Source\LegacyBackupStager;
use CaptainPbx\Modules\CaptainImport\Source\ModuleJsonStager;
use CaptainPbx\Modules\CaptainImport\Source\SqlDumpReader;
use CaptainPbx\Modules\CaptainImport\Source\StagingDatabase;
use Throwable;

final class ImportStageService
{
    use ClaimsStep;

    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly ImportPaths $paths,
        private readonly ChunkedUploadStore $uploads,
        private readonly StreamingTarReader $tar,
        private readonly ArchiveClassifier $classifier,
        private readonly StagingDatabase $staging,
        private readonly ModuleJsonStager $json,
        private readonly SqlDumpReader $sql,
        private readonly LegacyBackupStager $legacy,
        private readonly MediaCatalog $media = new MediaCatalog(),
    ) {
    }

    public function run(string $scopeKey): string
    {
        $parts = explode(':', $scopeKey, 2);
        if (count($parts) !== 2) {
            throw new \RuntimeException('bad_scope');
        }
        $hint = TenantContext::forTenant($parts[0]);
        $jobId = $parts[1];
        $job = $this->factory->tenant('captainimport_jobs', $hint)->find($jobId);
        if ($job === null) {
            throw new NotFoundException('Import job not found');
        }
        $ctx = TenantContext::forTenant((string) ($job['tenant_id'] ?? $hint->tenantId()));
        if (!$this->claimStep($ctx, $jobId, 'stage')) {
            return 'noop';
        }

        return $this->stage($ctx, $jobId, $job);
    }

    /**
     * @param array<string, mixed> $job
     */
    private function stage(TenantContext $ctx, string $jobId, array $job): string
    {
        $source = (string) ($job['source_kind'] ?? '');
        if ($source === 'inbox') {
            $path = $this->paths->jobDir($jobId) . '/' . basename((string) ($job['source_label'] ?? ''));
        } elseif ($source === 'upload') {
            $path = $this->uploads->completePath($ctx, $jobId);
        } else {
            throw new ValidationException(['source' => ['invalid']]);
        }
        $real = realpath($path);
        $root = realpath($this->paths->root());
        if ($real === false || $root === false || !str_starts_with($real, rtrim($root, '/') . '/')) {
            throw new ValidationException(['file' => ['denied']]);
        }
        $file = $this->paths->stagingFile($jobId);
        if (is_file($file)) {
            @unlink($file);
        }
        $pdo = $this->staging->open($file);
        $n = 0;
        $jobDir = $this->paths->jobDir($jobId);
        $indexPath = $jobDir . '/media-index.json';
        $index = [];
        if (is_file($indexPath)) {
            $decoded = json_decode((string) file_get_contents($indexPath), true);
            if (is_array($decoded)) {
                $index = $decoded;
            }
        }
        $byArchive = [];
        foreach ($index as $i => $entry) {
            if (is_array($entry) && isset($entry['archive'])) {
                $byArchive[(string) $entry['archive']] = $i;
            }
        }
        $tmpSql = $jobDir . '/devices.sql';
        // Older backups: one SQL dump per database, an AstDB text dump and voicemail.conf instead of module files.
        $legacyDumps = [];
        $astdbRaw = null;
        $vmConfRaw = null;
        $jsonDocs = 0;
        $this->json->resetSkipped();
        try {
            foreach ($this->tar->entries($real) as $entry) {
                if (($entry['type'] ?? '') !== 'file') {
                    continue;
                }
                $name = str_replace('\\', '/', (string) $entry['name']);
                $name = preg_replace('#^\./+#', '', $name) ?? $name;
                $kind = $this->classifier->classify($name);
                if ($kind === 'nested_backup' || $kind === 'custom_tree') {
                    continue;
                }
                if ($kind === 'sound' || $kind === 'moh') {
                    $this->extractMedia($jobDir, $name, $entry, $index, $byArchive);
                    continue;
                }
                if ($kind === 'vm' || $kind === 'recording' || ($kind === 'cdr_db' && (str_contains($name, 'cdr_dump') || str_ends_with($name, 'cdr.sql') || str_ends_with($name, 'cdr.sql.gz')))) {
                    $this->extractHistory($jobDir, $name, $entry);
                    continue;
                }
                if ($kind === 'config_db' && !str_contains($name, '_dump/')) {
                    $tmp = $jobDir . '/legacy-' . count($legacyDumps) . (str_ends_with(strtolower($name), '.gz') ? '.sql.gz' : '.sql');
                    $fh = fopen($tmp, 'wb');
                    if ($fh === false) {
                        throw new \RuntimeException('stage_unwritable');
                    }
                    ($entry['readTo'])($fh);
                    fclose($fh);
                    $this->seal($tmp);
                    $legacyDumps[] = $tmp;
                    continue;
                }
                if ($kind === 'voicemail_conf' && (int) ($entry['size'] ?? 0) <= 16_777_216) {
                    $vmConfRaw = ($entry['read'])();
                    continue;
                }
                if (in_array(strtolower(basename($name)), ['astdb', 'astdb.dump', 'astdb.txt'], true) && (int) ($entry['size'] ?? 0) <= 134_217_728) {
                    $astdbRaw = ($entry['read'])();
                    continue;
                }
                if (str_contains($name, '/modulejson/') || str_starts_with($name, 'modulejson/')) {
                    $doc = json_decode(($entry['read'])(), true);
                    if (is_array($doc)) {
                        $this->json->ingest($pdo, $doc, $name);
                        $n++;
                        $jsonDocs++;
                    }
                } elseif (str_ends_with($name, 'Devices.sql') || str_ends_with($name, '/Devices.sql')) {
                    $fh = fopen($tmpSql, 'wb');
                    if ($fh === false) {
                        throw new \RuntimeException('stage_unwritable');
                    }
                    ($entry['readTo'])($fh);
                    fclose($fh);
                    $this->seal($tmpSql);
                }
            }
            foreach ($legacyDumps as $dump) {
                if ($this->legacy->isCallLogDump($dump)) {
                    $dest = $jobDir . '/history/' . (str_ends_with($dump, '.gz') ? 'cdr.sql.gz' : 'cdr.sql');
                    if (!is_dir($jobDir . '/history')) {
                        mkdir($jobDir . '/history', 0700, true);
                    }
                    if (!is_file($dest)) {
                        rename($dump, $dest);
                    }
                } elseif ($jsonDocs === 0) {
                    $n += $this->legacy->stageSqlDump($pdo, $dump);
                }
                if (is_file($dump)) {
                    @unlink($dump);
                }
            }
            if ($jsonDocs === 0 && $astdbRaw !== null) {
                $n += $this->legacy->stageAstDb($pdo, $astdbRaw);
            }
            if ($jsonDocs === 0 && $vmConfRaw !== null) {
                $n += $this->legacy->stageVoicemailConf($pdo, $vmConfRaw);
            }
            if (is_file($tmpSql)) {
                foreach ($this->sql->scan($tmpSql, ['devices', 'sip']) as $hit) {
                    $this->staging->insert($pdo, $hit['table'], $hit['row']);
                    $n++;
                }
            }
            $pdo->exec('PRAGMA wal_checkpoint(TRUNCATE)');
            file_put_contents($indexPath, json_encode(array_values($index), JSON_THROW_ON_ERROR));
            $this->seal($indexPath);
            $this->seal($file);
            if (is_file($tmpSql)) {
                $this->seal($tmpSql);
            }
            $this->markStep($ctx, $jobId, 'stage', 'done', $n, null, [
                'objects' => $n,
                'tables' => $this->staging->counts($pdo),
                'skipped_keys' => $this->json->skipped(),
                'dropped' => $this->json->dropped(),
                'module_rows' => $this->json->moduleRows(),
            ]);

            return 'staged=' . $n;
        } catch (Throwable $e) {
            $this->markStep($ctx, $jobId, 'stage', 'failed', $n, $e->getMessage());
            throw $e;
        }
    }

    /**
     * @param array{name: string, size: int, type: string, read: callable(): string, readTo: callable(resource): void} $entry
     * @param list<array<string, mixed>> $index
     * @param array<string, int> $byArchive
     */
    private function extractMedia(string $jobDir, string $name, array $entry, array &$index, array &$byArchive): void
    {
        $desc = $this->media->describe($name);
        if ($desc === null) {
            return;
        }
        $i = $byArchive[$desc['archive']] ?? null;
        if ($i === null) {
            $index[] = $desc;
            $i = array_key_last($index);
            $byArchive[$desc['archive']] = $i;
        }
        if (!$this->media->customerFile($desc)) {
            return;
        }
        $dest = $jobDir . '/media/' . $desc['rel'];
        $parent = dirname($dest);
        if (!is_dir($parent) && !mkdir($parent, 0700, true) && !is_dir($parent)) {
            return;
        }
        $fh = fopen($dest, 'wb');
        if ($fh === false) {
            return;
        }
        ($entry['readTo'])($fh);
        fclose($fh);
        $this->seal($dest);
        $index[$i]['local'] = $dest;
    }

    /**
     * @param array{name: string, size: int, type: string, read: callable(): string, readTo: callable(resource): void} $entry
     */
    private function extractHistory(string $jobDir, string $name, array $entry): void
    {
        $rel = ltrim(str_replace('\\', '/', $name), '/');
        if ($rel === '' || str_contains($rel, '..')) {
            return;
        }
        $dest = $jobDir . '/history/' . $rel;
        $parent = dirname($dest);
        if (!is_dir($parent) && !mkdir($parent, 0700, true) && !is_dir($parent)) {
            return;
        }
        $fh = fopen($dest, 'wb');
        if ($fh === false) {
            return;
        }
        ($entry['readTo'])($fh);
        fclose($fh);
        $this->seal($dest);
    }

    private function seal(string $path): void
    {
        if (is_file($path) && !is_link($path)) {
            @chmod($path, 0640);
        }
    }

    /**
     * @param array<string, mixed> $counts
     */
    private function markStep(TenantContext $ctx, string $jobId, string $key, string $status, int $count, ?string $error = null, array $counts = []): void
    {
        $payload = $counts !== [] ? $counts : ['objects' => $count];
        $steps = $this->factory->tenant('captainimport_steps', $ctx);
        foreach ($steps->where(['job_id' => $jobId, 'step_key' => $key]) as $step) {
            $steps->update((string) $step['id'], [
                'status' => $status,
                'counts_json' => json_encode($payload, JSON_THROW_ON_ERROR),
                'finished_at' => date('Y-m-d H:i:s'),
                'error' => $error,
            ]);
        }
    }
}
