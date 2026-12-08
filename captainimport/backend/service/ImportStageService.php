<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Service;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Http\NotFoundException;
use CaptainPbx\Modules\CaptainImport\Ingest\ArchiveClassifier;
use CaptainPbx\Modules\CaptainImport\Ingest\ChunkedUploadStore;
use CaptainPbx\Modules\CaptainImport\Ingest\ImportPaths;
use CaptainPbx\Modules\CaptainImport\Ingest\StreamingTarReader;
use CaptainPbx\Modules\CaptainImport\Source\ModuleJsonStager;
use CaptainPbx\Modules\CaptainImport\Source\SqlDumpReader;
use CaptainPbx\Modules\CaptainImport\Source\StagingDatabase;
use Throwable;

final class ImportStageService
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly ImportPaths $paths,
        private readonly ChunkedUploadStore $uploads,
        private readonly StreamingTarReader $tar,
        private readonly ArchiveClassifier $classifier,
        private readonly StagingDatabase $staging,
        private readonly ModuleJsonStager $json,
        private readonly SqlDumpReader $sql,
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
        $tmpSql = $this->paths->jobDir($jobId) . '/devices.sql';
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
                if (str_contains($name, '/modulejson/') || str_starts_with($name, 'modulejson/')) {
                    $doc = json_decode(($entry['read'])(), true);
                    if (is_array($doc)) {
                        $this->json->ingest($pdo, $doc, $name);
                        $n++;
                    }
                } elseif (str_ends_with($name, 'Devices.sql') || str_ends_with($name, '/Devices.sql')) {
                    $fh = fopen($tmpSql, 'wb');
                    if ($fh === false) {
                        throw new \RuntimeException('stage_unwritable');
                    }
                    ($entry['readTo'])($fh);
                    fclose($fh);
                }
            }
            if (is_file($tmpSql)) {
                foreach ($this->sql->scan($tmpSql, ['devices', 'sip']) as $hit) {
                    $this->staging->insert($pdo, $hit['table'], $hit['row']);
                    $n++;
                }
            }
            $pdo->exec('PRAGMA wal_checkpoint(TRUNCATE)');
            $this->markStep($ctx, $jobId, 'stage', 'done', $n, null, [
                'objects' => $n,
                'tables' => $this->staging->counts($pdo),
                'skipped_keys' => $this->json->skipped(),
            ]);

            return 'staged=' . $n;
        } catch (Throwable $e) {
            $this->markStep($ctx, $jobId, 'stage', 'failed', $n, $e->getMessage());
            throw $e;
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
