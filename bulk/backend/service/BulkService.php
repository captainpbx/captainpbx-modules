<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Bulk\Service;

use CaptainPbx\CaptainCore\Bulk\BulkSheet;
use CaptainPbx\CaptainCore\Bulk\BulkSheetCatalog;
use CaptainPbx\CaptainCore\DataPack\CallbackDataPackProgress;
use CaptainPbx\CaptainCore\DataPack\DataPackCatalog;
use CaptainPbx\CaptainCore\DataPack\ExportOptions;
use CaptainPbx\CaptainCore\DataPack\ImportOptions;
use CaptainPbx\CaptainCore\DataPack\PackSink;
use CaptainPbx\CaptainCore\DataPack\PackSource;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Media\TenantMediaPaths;
use CaptainPbx\CaptainCore\Notification\NotificationCenter;
use CaptainPbx\CaptainCore\Notification\NotificationSeverity;
use RuntimeException;
use Throwable;

/**
 * Captain Bulk - tenant-scoped friendly CSV import/export.
 */
final class BulkService
{
    private const MAX_LOG_LINES = 2000;

    /**
     * users/groups/extensions → workforce sheet.
     * cdr/cel → not Bulk (use reports / Vault); too large and not configuration.
     */
    private const HIDDEN_PACKS = ['users', 'groups', 'extensions', 'cdr', 'cel'];

    public function __construct(
        private readonly DataPackCatalog $catalog,
        private readonly BulkSheetCatalog $sheets,
        private readonly BulkCsvCodec $csv,
        private readonly BulkWorkforceService $workforce,
        private readonly BulkNaturalKeyMapper $naturalKeys,
        private readonly RecordsFactory $factory,
        private readonly TenantMediaPaths $paths,
        private readonly NotificationCenter $notifications,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function packs(): array
    {
        $installed = [];
        foreach ($this->catalog->publicList() as $pack) {
            $installed[(string) $pack['id']] = $pack;
        }
        $out = [];
        foreach ($this->sheets->all() as $sheet) {
            if (in_array($sheet->packId, self::HIDDEN_PACKS, true)) {
                continue;
            }
            if ($sheet->packId === 'workforce') {
                $out[] = [
                    'id' => 'workforce',
                    'label' => $sheet->label,
                    'priority' => 5,
                    'capabilities' => ['export', 'import'],
                    'sheet' => $sheet->toArray(),
                ];
                continue;
            }
            if (!isset($installed[$sheet->packId])) {
                continue;
            }
            $out[] = [
                ...$installed[$sheet->packId],
                'sheet' => $sheet->toArray(),
            ];
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    public function sheetList(): array
    {
        return $this->sheets->publicList();
    }

    /** @return list<array{id: string, name: string, slug: string}> */
    public function listTenants(): array
    {
        $rows = $this->factory->global('tenants_tenants')->all();
        usort($rows, static fn (array $a, array $b): int => strcmp((string) ($a['name'] ?? ''), (string) ($b['name'] ?? '')));
        $out = [];
        foreach ($rows as $row) {
            if (($row['status'] ?? '') === 'disabled') {
                continue;
            }
            $out[] = [
                'id' => (string) $row['id'],
                'name' => (string) ($row['name'] ?? $row['id']),
                'slug' => (string) ($row['slug'] ?? ''),
            ];
        }

        return $out;
    }

    /**
     * @param list<string>|null $packIds
     * @return array{job: array<string, mixed>, download_path: string, filename: string}
     */
    public function export(?array $packIds, string $tenantId): array
    {
        $tenantId = $this->requireTenant($tenantId);
        $packId = $this->requireSinglePackId($packIds);
        $sheet = $this->requireSheet($packId);
        if ($packId === 'workforce') {
            return $this->exportWorkforce($tenantId, $sheet);
        }
        $pack = $this->catalog->get($packId);
        if ($pack === null) {
            throw new RuntimeException('Unknown pack: ' . $packId);
        }
        $jobId = $this->createJob('export', 'running');
        $logs = [];
        try {
            $this->appendJobLog($jobId, $logs, sprintf(
                'CSV export start · pack=%s · tenant=%s',
                $packId,
                $tenantId,
            ), 'exporting');
            $work = $this->workDir($jobId);
            $sink = new PackSink($work . '/pack');
            $progress = new CallbackDataPackProgress(
                function (string $message, array $context) use ($jobId, &$logs): void {
                    $this->appendJobLog($jobId, $logs, $message, 'exporting', $context);
                },
            );
            $pack->export(
                $sink,
                new ExportOptions(
                    scope: 'tenant',
                    tenantId: $tenantId,
                    includeSecrets: false,
                    progress: $progress,
                ),
            );
            $tablesPath = $work . '/pack/tables.json';
            if (!is_file($tablesPath)) {
                throw new RuntimeException('Pack did not produce tables.json — CSV export is only for table packs');
            }
            /** @var array<string, mixed> $payload */
            $payload = json_decode((string) file_get_contents($tablesPath), true, 512, JSON_THROW_ON_ERROR);
            $filtered = $this->naturalKeys->toFriendly($packId, $tenantId, $payload, $sheet);
            $csvBody = $this->csv->encode($filtered, $sheet);
            $filename = 'captain-bulk-' . $packId . '-' . $tenantId . '-' . gmdate('Ymd-His') . '.csv';
            $csvPath = $work . '/' . $filename;
            if (file_put_contents($csvPath, $csvBody) === false) {
                throw new RuntimeException('Cannot write CSV');
            }
            $this->appendJobLog($jobId, $logs, sprintf('CSV ready · %d bytes · %s', strlen($csvBody), $filename), 'succeeded');
            $this->factory->system('bulk_jobs')->update($jobId, [
                'status' => 'succeeded',
                'phase' => 'succeeded',
                'progress_json' => json_encode([
                    'message' => 'CSV ready',
                    'pack_id' => $packId,
                    'tenant_id' => $tenantId,
                    'bytes' => strlen($csvBody),
                    'logs' => $logs,
                ], JSON_THROW_ON_ERROR),
                'artifact_path' => $csvPath,
                'finished_at' => gmdate('c'),
            ]);

            return [
                'job' => $this->getJob($jobId),
                'download_path' => $csvPath,
                'filename' => $filename,
            ];
        } catch (Throwable $e) {
            $this->appendJobLog($jobId, $logs, 'FAILED: ' . $e->getMessage(), 'failed');
            $this->failJob($jobId, $e->getMessage(), $logs);
            throw $e;
        }
    }

    /**
     * Parse CSV into an editable preview (no DB writes).
     *
     * @param list<string>|null $packIds
     * @return array<string, mixed>
     */
    public function preview(string $csvPath, string $tenantId, ?array $packIds = null): array
    {
        $tenantId = $this->requireTenant($tenantId);
        $packId = $this->requireSinglePackId($packIds);
        $sheet = $this->requireSheet($packId);
        $raw = file_get_contents($csvPath);
        if ($raw === false) {
            throw new RuntimeException('Cannot read CSV');
        }
        if (str_starts_with($raw, 'PK')) {
            throw new RuntimeException('CSV required — use Captain Vault for DataPack zip backup/restore');
        }
        $decoded = $this->csv->decodeToPreview($raw, $sheet);
        $errorCount = 0;
        foreach ($decoded['rows'] as $row) {
            $errorCount += count($row['errors']);
        }

        return [
            'pack_id' => $packId,
            'tenant_id' => $tenantId,
            'sheet' => $sheet->toArray(),
            'columns' => $decoded['columns'],
            'rows' => $decoded['rows'],
            'row_count' => count($decoded['rows']),
            'error_count' => $errorCount,
            'ok' => $errorCount === 0,
        ];
    }

    /**
     * Apply preview rows after operator confirm.
     *
     * @param list<array{record_type?: string, table?: string, values?: array<string, mixed>}> $rows
     * @return array<string, mixed>
     */
    public function applyRows(string $tenantId, string $packId, string $mode, array $rows): array
    {
        $tenantId = $this->requireTenant($tenantId);
        $sheet = $this->requireSheet($packId);
        if ($packId === 'workforce') {
            return $this->applyWorkforce($tenantId, $sheet, $mode, $rows);
        }
        $pack = $this->catalog->get($packId);
        if ($pack === null) {
            throw new RuntimeException('Unknown pack: ' . $packId);
        }
        $jobId = $this->createJob('import', 'running');
        $logs = [];
        try {
            $this->appendJobLog($jobId, $logs, sprintf(
                'CSV import apply · pack=%s · tenant=%s · mode=%s · rows=%d',
                $packId,
                $tenantId,
                $mode,
                count($rows),
            ), 'importing');
            $validated = [];
            foreach ($rows as $entry) {
                if (!is_array($entry)) {
                    continue;
                }
                $typeId = (string) ($entry['record_type'] ?? '');
                $type = $sheet->recordTypeById($typeId);
                if ($type === null && isset($entry['table'])) {
                    $type = $sheet->recordTypeByTable((string) $entry['table']);
                }
                if ($type === null) {
                    throw new RuntimeException('Unknown record type in apply payload');
                }
                $values = is_array($entry['values'] ?? null) ? $entry['values'] : [];
                foreach ($sheet->fields as $field) {
                    if ($field->recordTypes !== [] && !in_array($type->id, $field->recordTypes, true)) {
                        continue;
                    }
                    if ($field->required && (!array_key_exists($field->key, $values) || $values[$field->key] === null || $values[$field->key] === '')) {
                        throw new RuntimeException($field->label . ' is required for ' . $type->label);
                    }
                }
                $validated[] = [
                    'record_type' => $type->id,
                    'table' => $type->table,
                    'values' => $values,
                ];
            }
            $this->appendJobLog($jobId, $logs, 'Resolving names/numbers to internal links', 'importing');
            $normalized = $this->naturalKeys->toDatabase($packId, $tenantId, $validated, $sheet);
            $tables = [
                'tenant_tables' => $sheet->tables(),
                'global_tables' => [],
                'global' => [],
                'tenants' => [$tenantId => []],
            ];
            foreach ($sheet->tables() as $table) {
                $tables['tenants'][$tenantId][$table] = [];
            }
            foreach ($normalized as $entry) {
                $tables['tenants'][$tenantId][$entry['table']][] = $entry['values'];
            }
            $work = $this->workDir($jobId);
            $packDir = $work . '/pack';
            $sink = new PackSink($packDir);
            $sink->writeJson('tables.json', $tables);
            $sink->writeJson('pack.json', [
                'id' => $packId,
                'label' => $pack->label(),
                'format' => 'csv',
                'tenant_id' => $tenantId,
            ]);
            $progress = new CallbackDataPackProgress(
                function (string $message, array $context) use ($jobId, &$logs): void {
                    $this->appendJobLog($jobId, $logs, $message, 'importing', $context);
                },
            );
            $report = $pack->import(
                new PackSource($packDir),
                new ImportOptions(
                    mode: $mode,
                    scope: 'tenant',
                    tenantId: $tenantId,
                    dryRun: false,
                    includeSecrets: true,
                    progress: $progress,
                ),
            );
            $payload = $report->toArray();
            $this->appendJobLog($jobId, $logs, sprintf(
                'Import finished · inserted=%d updated=%d skipped=%d errors=%d',
                (int) ($payload['inserted'] ?? 0),
                (int) ($payload['updated'] ?? 0),
                (int) ($payload['skipped'] ?? 0),
                count(is_array($payload['errors'] ?? null) ? $payload['errors'] : []),
            ), 'succeeded');
            $this->factory->system('bulk_jobs')->update($jobId, [
                'status' => 'succeeded',
                'phase' => 'succeeded',
                'progress_json' => json_encode([
                    'pack_id' => $packId,
                    'tenant_id' => $tenantId,
                    'report' => $payload,
                    'message' => 'Import finished',
                    'logs' => $logs,
                ], JSON_THROW_ON_ERROR),
                'finished_at' => gmdate('c'),
            ]);

            return $this->getJob($jobId);
        } catch (Throwable $e) {
            $this->appendJobLog($jobId, $logs, 'FAILED: ' . $e->getMessage(), 'failed');
            $this->failJob($jobId, $e->getMessage(), $logs);
            throw $e;
        }
    }

    /**
     * CLI helper: preview then apply from CSV file.
     *
     * @param list<string>|null $packIds
     * @return array<string, mixed>
     */
    public function importFile(string $csvPath, string $tenantId, string $mode = 'merge', ?array $packIds = null): array
    {
        $preview = $this->preview($csvPath, $tenantId, $packIds);
        if (!$preview['ok']) {
            throw new RuntimeException('CSV has validation errors — fix required fields before import');
        }
        $rows = [];
        foreach ($preview['rows'] as $row) {
            $rows[] = [
                'record_type' => $row['record_type'],
                'table' => $row['table'],
                'values' => $row['values'],
            ];
        }

        return $this->applyRows($tenantId, (string) $preview['pack_id'], $mode, $rows);
    }

    /**
     * @param list<string>|null $packIds
     * @return array<string, mixed>
     */
    public function verify(string $csvPath, string $tenantId, ?array $packIds = null): array
    {
        return $this->preview($csvPath, $tenantId, $packIds);
    }

    /** @return list<array<string, mixed>> */
    public function listJobs(int $limit = 40): array
    {
        $rows = $this->factory->system('bulk_jobs')->all();
        usort($rows, static fn (array $a, array $b): int => strcmp((string) ($b['created_at'] ?? ''), (string) ($a['created_at'] ?? '')));

        return array_map(fn (array $r) => $this->publicJob($r), array_slice($rows, 0, $limit));
    }

    /** @return array<string, mixed> */
    public function getJob(string $id): array
    {
        $row = $this->factory->system('bulk_jobs')->find($id);
        if ($row === null) {
            throw new RuntimeException('Unknown bulk job');
        }

        return $this->publicJob($row);
    }

    /**
     * @return array{job: array<string, mixed>, logs: list<array{t: string, msg: string, phase?: string}>}
     */
    public function getJobLogs(string $id): array
    {
        $row = $this->factory->system('bulk_jobs')->find($id);
        if ($row === null) {
            throw new RuntimeException('Unknown bulk job');
        }
        $progress = json_decode((string) ($row['progress_json'] ?? '{}'), true);
        $logs = is_array($progress['logs'] ?? null) ? $progress['logs'] : [];

        return [
            'job' => $this->publicJob($row),
            'logs' => $this->normalizeLogs($logs),
        ];
    }

    /**
     * @return array{job: array<string, mixed>, download_path: string, filename: string}
     */
    private function exportWorkforce(string $tenantId, BulkSheet $sheet): array
    {
        $jobId = $this->createJob('export', 'running');
        $logs = [];
        try {
            $this->appendJobLog($jobId, $logs, sprintf(
                'Workforce CSV export · tenant=%s · natural keys (Login / Team name / Extension number / Role)',
                $tenantId,
            ), 'exporting');
            $rows = $this->workforce->exportRows($tenantId, $sheet);
            $tables = $this->csv->previewRowsToTables($rows, $sheet, $tenantId);
            $csvBody = $this->csv->encode($tables, $sheet);
            $work = $this->workDir($jobId);
            $filename = 'captain-bulk-workforce-' . $tenantId . '-' . gmdate('Ymd-His') . '.csv';
            $csvPath = $work . '/' . $filename;
            if (file_put_contents($csvPath, $csvBody) === false) {
                throw new RuntimeException('Cannot write CSV');
            }
            $this->appendJobLog($jobId, $logs, sprintf(
                'CSV ready · %d row(s) · %d bytes · %s',
                count($rows),
                strlen($csvBody),
                $filename,
            ), 'succeeded');
            $this->factory->system('bulk_jobs')->update($jobId, [
                'status' => 'succeeded',
                'phase' => 'succeeded',
                'progress_json' => json_encode([
                    'message' => 'CSV ready',
                    'pack_id' => 'workforce',
                    'tenant_id' => $tenantId,
                    'bytes' => strlen($csvBody),
                    'row_count' => count($rows),
                    'logs' => $logs,
                ], JSON_THROW_ON_ERROR),
                'artifact_path' => $csvPath,
                'finished_at' => gmdate('c'),
            ]);

            return [
                'job' => $this->getJob($jobId),
                'download_path' => $csvPath,
                'filename' => $filename,
            ];
        } catch (Throwable $e) {
            $this->appendJobLog($jobId, $logs, 'FAILED: ' . $e->getMessage(), 'failed');
            $this->failJob($jobId, $e->getMessage(), $logs);
            throw $e;
        }
    }

    /**
     * @param list<array{record_type?: string, table?: string, values?: array<string, mixed>}> $rows
     * @return array<string, mixed>
     */
    private function applyWorkforce(string $tenantId, BulkSheet $sheet, string $mode, array $rows): array
    {
        $jobId = $this->createJob('import', 'running');
        $logs = [];
        try {
            $this->appendJobLog($jobId, $logs, sprintf(
                'Workforce import · tenant=%s · mode=%s · rows=%d · resolving Login/Team/Extension/Role to IDs',
                $tenantId,
                $mode,
                count($rows),
            ), 'importing');
            $normalized = [];
            foreach ($rows as $entry) {
                if (!is_array($entry)) {
                    continue;
                }
                $typeId = (string) ($entry['record_type'] ?? '');
                $type = $sheet->recordTypeById($typeId);
                if ($type === null && isset($entry['table'])) {
                    $type = $sheet->recordTypeByTable((string) $entry['table']);
                }
                if ($type === null) {
                    throw new RuntimeException('Unknown record type in apply payload');
                }
                $values = is_array($entry['values'] ?? null) ? $entry['values'] : [];
                foreach ($sheet->fields as $field) {
                    if ($field->recordTypes !== [] && !in_array($type->id, $field->recordTypes, true)) {
                        continue;
                    }
                    if ($field->required && (!array_key_exists($field->key, $values) || $values[$field->key] === null || $values[$field->key] === '')) {
                        throw new RuntimeException($field->label . ' is required for ' . $type->label);
                    }
                }
                $normalized[] = [
                    'record_type' => $type->id,
                    'table' => $type->table,
                    'values' => $values,
                ];
            }
            $report = $this->workforce->applyRows(
                $tenantId,
                $mode,
                $normalized,
                function (string $message) use ($jobId, &$logs): void {
                    $this->appendJobLog($jobId, $logs, $message, 'importing');
                },
            );
            $this->appendJobLog($jobId, $logs, sprintf(
                'Import finished · inserted=%d updated=%d skipped=%d errors=%d',
                (int) ($report['inserted'] ?? 0),
                (int) ($report['updated'] ?? 0),
                (int) ($report['skipped'] ?? 0),
                count($report['errors'] ?? []),
            ), 'succeeded');
            $this->factory->system('bulk_jobs')->update($jobId, [
                'status' => 'succeeded',
                'phase' => 'succeeded',
                'progress_json' => json_encode([
                    'pack_id' => 'workforce',
                    'tenant_id' => $tenantId,
                    'report' => $report,
                    'message' => 'Import finished',
                    'logs' => $logs,
                ], JSON_THROW_ON_ERROR),
                'finished_at' => gmdate('c'),
            ]);

            return $this->getJob($jobId);
        } catch (Throwable $e) {
            $this->appendJobLog($jobId, $logs, 'FAILED: ' . $e->getMessage(), 'failed');
            $this->failJob($jobId, $e->getMessage(), $logs);
            throw $e;
        }
    }

    private function requireTenant(string $tenantId): string
    {
        $tenantId = trim($tenantId);
        if ($tenantId === '') {
            throw new RuntimeException('Tenant is required for Captain Bulk');
        }
        $row = $this->factory->global('tenants_tenants')->find($tenantId);
        if ($row === null) {
            throw new RuntimeException('Unknown tenant: ' . $tenantId);
        }

        return $tenantId;
    }

    private function requireSheet(string $packId): BulkSheet
    {
        $sheet = $this->sheets->get($packId);
        if ($sheet === null) {
            throw new RuntimeException('No Bulk sheet defined for pack: ' . $packId);
        }

        return $sheet;
    }

    /** @param list<string>|null $packIds */
    private function requireSinglePackId(?array $packIds): string
    {
        if ($packIds === null || count($packIds) !== 1 || !is_string($packIds[0]) || $packIds[0] === '') {
            throw new RuntimeException('Captain Bulk CSV export/import requires exactly one pack id');
        }

        return $packIds[0];
    }

    private function createJob(string $kind, string $status): string
    {
        return $this->factory->system('bulk_jobs')->insert([
            'kind' => $kind,
            'status' => $status,
            'phase' => 'queued',
            'progress_json' => json_encode(['logs' => []], JSON_THROW_ON_ERROR),
            'started_at' => gmdate('c'),
        ]);
    }

    /**
     * @param list<array{t: string, msg: string, phase?: string}> $logs
     * @param array<string, mixed> $context
     */
    private function appendJobLog(string $id, array &$logs, string $message, string $phase, array $context = []): void
    {
        $entry = ['t' => gmdate('c'), 'msg' => $message, 'phase' => $phase];
        if ($context !== []) {
            $entry['context'] = $context;
        }
        $logs[] = $entry;
        if (count($logs) > self::MAX_LOG_LINES) {
            $logs = array_slice($logs, -self::MAX_LOG_LINES);
        }
        $this->factory->system('bulk_jobs')->update($id, [
            'phase' => $phase,
            'progress_json' => json_encode([
                'message' => $message,
                'logs' => $logs,
            ], JSON_THROW_ON_ERROR),
        ]);
    }

    /** @param list<array{t: string, msg: string, phase?: string}> $logs */
    private function failJob(string $id, string $error, array $logs = []): void
    {
        $this->factory->system('bulk_jobs')->update($id, [
            'status' => 'failed',
            'phase' => 'failed',
            'error' => $error,
            'progress_json' => json_encode([
                'message' => $error,
                'logs' => $logs,
            ], JSON_THROW_ON_ERROR),
            'finished_at' => gmdate('c'),
        ]);
        $this->notifications->publish(
            title: 'Captain Bulk job failed',
            body: $error,
            severity: NotificationSeverity::Warning,
            category: 'bulk',
            recipientUserId: null,
            subjectTenantId: null,
            sourceModule: 'bulk',
            dedupeKey: 'bulk.job.' . $id,
            meta: ['href' => '/captain-bulk', 'action' => 'Open Captain Bulk', 'job_id' => $id],
        );
    }

    private function workDir(string $jobId): string
    {
        $dir = $this->paths->dataRoot() . '/bulk/work/' . $jobId;
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new RuntimeException('Cannot create bulk work dir');
        }

        return $dir;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function publicJob(array $row): array
    {
        $progress = json_decode((string) ($row['progress_json'] ?? '{}'), true);
        if (!is_array($progress)) {
            $progress = [];
        }
        $logs = $this->normalizeLogs(is_array($progress['logs'] ?? null) ? $progress['logs'] : []);
        unset($progress['logs']);

        return [
            'id' => $row['id'],
            'kind' => $row['kind'],
            'status' => $row['status'],
            'phase' => $row['phase'] ?? null,
            'progress' => $progress,
            'log_count' => count($logs),
            'logs' => $logs,
            'error' => $row['error'] ?? null,
            'artifact_path' => $row['artifact_path'] ?? null,
            'started_at' => $row['started_at'] ?? null,
            'finished_at' => $row['finished_at'] ?? null,
            'created_at' => $row['created_at'] ?? null,
        ];
    }

    /**
     * @param list<mixed> $raw
     * @return list<array{t: string, msg: string, phase?: string}>
     */
    private function normalizeLogs(array $raw): array
    {
        $out = [];
        foreach ($raw as $line) {
            if (!is_array($line) || !isset($line['msg'])) {
                continue;
            }
            $entry = [
                't' => (string) ($line['t'] ?? ''),
                'msg' => (string) $line['msg'],
            ];
            if (isset($line['phase']) && (string) $line['phase'] !== '') {
                $entry['phase'] = (string) $line['phase'];
            }
            $out[] = $entry;
        }

        return $out;
    }
}
