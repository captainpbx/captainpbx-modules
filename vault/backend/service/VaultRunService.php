<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Vault\Service;

use CaptainPbx\CaptainCore\DataPack\DataPackCatalog;
use CaptainPbx\CaptainCore\DataPack\DataPackOrchestrator;
use CaptainPbx\CaptainCore\DataPack\ExportOptions;
use CaptainPbx\CaptainCore\DataPack\ImportOptions;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Media\TenantMediaPaths;
use RuntimeException;
use Throwable;
use ZipArchive;

final class VaultRunService
{
    private const MAX_LOG_LINES = 5000;

    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly DataPackOrchestrator $orchestrator,
        private readonly DataPackCatalog $catalog,
        private readonly VaultDestinationService $destinations,
        private readonly VaultAlertService $alerts,
        private readonly TenantMediaPaths $paths,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function listRuns(int $limit = 50): array
    {
        $rows = $this->factory->system('vault_runs')->all();
        usort($rows, static fn (array $a, array $b): int => strcmp((string) ($b['created_at'] ?? ''), (string) ($a['created_at'] ?? '')));
        $out = [];
        foreach (array_slice($rows, 0, $limit) as $row) {
            $out[] = $this->publicRun($row);
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public function getRun(string $id): array
    {
        $row = $this->factory->system('vault_runs')->find($id);
        if ($row === null) {
            throw new ValidationException(['id' => ['not_found']]);
        }

        return $this->publicRun($row);
    }

    /**
     * @return array{run: array<string, mixed>, logs: list<array{t: string, msg: string, phase?: string}>}
     */
    public function getLogs(string $id): array
    {
        $row = $this->factory->system('vault_runs')->find($id);
        if ($row === null) {
            throw new ValidationException(['id' => ['not_found']]);
        }
        $progress = $this->decodeProgress($row);

        return [
            'run' => $this->publicRun($row),
            'logs' => $this->logsFromProgress($progress),
        ];
    }

    /**
     * Remove run history rows (does not delete remote vault archives).
     *
     * @param list<string> $ids
     * @return array{ok: true, deleted: int}
     */
    public function deleteRuns(array $ids): array
    {
        $n = 0;
        foreach ($ids as $id) {
            if (!is_string($id) || $id === '') {
                continue;
            }
            $row = $this->factory->system('vault_runs')->find($id);
            if ($row === null) {
                continue;
            }
            $this->factory->system('vault_runs')->delete($id);
            $n++;
        }

        return ['ok' => true, 'deleted' => $n];
    }

    /**
     * Queue a backup for the worker (HTTP-safe; returns immediately).
     *
     * @param list<string>|null $packIds
     * @return array<string, mixed>
     */
    public function queueBackup(
        string $destinationId,
        ?array $packIds = null,
        string $trigger = 'manual',
        int $historyDays = 30,
    ): array {
        $this->destinations->get($destinationId);
        $days = max(1, min(3650, $historyDays));
        $runId = $this->factory->system('vault_runs')->insert([
            'kind' => 'backup',
            'status' => 'queued',
            'phase' => 'queued',
            'destination_id' => $destinationId,
            'packs_json' => $packIds === null ? null : json_encode($packIds, JSON_THROW_ON_ERROR),
            'progress_json' => json_encode([
                'message' => 'Queued — waiting for worker',
                'request' => [
                    'destination_id' => $destinationId,
                    'packs' => $packIds,
                    'history_days' => $days,
                ],
                'logs' => [],
            ], JSON_THROW_ON_ERROR),
            'started_at' => null,
            'trigger' => $trigger,
        ]);
        $this->appendLog($runId, 'Queued for backup', 'queued');

        return $this->getRun($runId);
    }

    /**
     * Queue a restore for the worker (HTTP-safe; returns immediately).
     *
     * @param list<string>|null $packIds
     * @return array<string, mixed>
     */
    public function queueRestore(
        string $destinationId,
        string $remotePrefix,
        ?array $packIds = null,
        string $mode = 'replace',
    ): array {
        $this->destinations->get($destinationId);
        $prefix = rtrim($remotePrefix, '/');
        if ($prefix === '') {
            throw new ValidationException(['remote_prefix' => ['required']]);
        }
        $runId = $this->factory->system('vault_runs')->insert([
            'kind' => 'restore',
            'status' => 'queued',
            'phase' => 'queued',
            'destination_id' => $destinationId,
            'remote_prefix' => $prefix,
            'packs_json' => $packIds === null ? null : json_encode($packIds, JSON_THROW_ON_ERROR),
            'progress_json' => json_encode([
                'message' => 'Queued — waiting for worker',
                'request' => [
                    'destination_id' => $destinationId,
                    'remote_prefix' => $prefix,
                    'packs' => $packIds,
                    'mode' => $mode,
                ],
                'logs' => [],
            ], JSON_THROW_ON_ERROR),
            'started_at' => null,
            'trigger' => 'manual',
        ]);
        $this->appendLog($runId, 'Queued for restore', 'queued');

        return $this->getRun($runId);
    }

    /**
     * @deprecated Prefer queueBackup + processRun; kept for CLI sync convenience.
     *
     * @param list<string>|null $packIds
     * @return array<string, mixed>
     */
    public function backupNow(
        string $destinationId,
        ?array $packIds = null,
        string $trigger = 'manual',
        int $historyDays = 30,
    ): array {
        $run = $this->queueBackup($destinationId, $packIds, $trigger, $historyDays);

        return $this->processRun((string) $run['id']);
    }

    /**
     * @deprecated Prefer queueRestore + processRun; kept for CLI sync convenience.
     *
     * @param list<string>|null $packIds
     * @return array<string, mixed>
     */
    public function restore(string $destinationId, string $remotePrefix, ?array $packIds = null, string $mode = 'replace'): array
    {
        $run = $this->queueRestore($destinationId, $remotePrefix, $packIds, $mode);

        return $this->processRun((string) $run['id']);
    }

    /**
     * Drain queued vault runs (oldest first). Returns how many were processed.
     */
    public function processQueued(int $limit = 10): int
    {
        $n = 0;
        foreach ($this->claimQueuedIds($limit) as $runId) {
            $this->processRun($runId);
            $n++;
        }

        return $n;
    }

    /**
     * Execute one vault run (backup or restore). Safe to call from the worker.
     *
     * @return array<string, mixed>
     */
    public function processRun(string $runId): array
    {
        $row = $this->factory->system('vault_runs')->find($runId);
        if ($row === null) {
            throw new ValidationException(['id' => ['not_found']]);
        }
        $status = (string) ($row['status'] ?? '');
        if (in_array($status, ['succeeded', 'failed'], true)) {
            return $this->publicRun($row);
        }
        $kind = (string) ($row['kind'] ?? '');
        $this->factory->system('vault_runs')->update($runId, [
            'status' => 'running',
            'started_at' => (string) ($row['started_at'] ?? '') !== '' ? $row['started_at'] : gmdate('c'),
        ]);
        $this->appendLog($runId, 'Worker started', 'running');

        try {
            if ($kind === 'backup') {
                $this->executeBackup($runId, $row);
            } elseif ($kind === 'restore') {
                $this->executeRestore($runId, $row);
            } else {
                throw new RuntimeException('Unknown vault run kind: ' . $kind);
            }

            return $this->getRun($runId);
        } catch (Throwable $e) {
            $this->factory->system('vault_runs')->update($runId, [
                'status' => 'failed',
                'phase' => 'failed',
                'error' => $e->getMessage(),
                'finished_at' => gmdate('c'),
            ]);
            $this->appendLog($runId, 'Failed: ' . $e->getMessage(), 'failed');
            $this->alerts->runFailed($kind !== '' ? $kind : 'backup', $runId, $e->getMessage());

            return $this->getRun($runId);
        }
    }

    /** @return list<array<string, mixed>> */
    public function listRemote(string $destinationId): array
    {
        $storage = $this->destinations->storageFor($destinationId);
        $keys = $storage->list('captainpbx-vault/');
        $runs = [];
        foreach ($keys as $key) {
            if (!str_ends_with($key, '/COMPLETE')) {
                continue;
            }
            $prefix = substr($key, 0, -strlen('/COMPLETE'));
            $manifest = null;
            try {
                $decoded = json_decode($storage->get($prefix . '/manifest.json'), true);
                $manifest = is_array($decoded) ? $decoded : null;
            } catch (Throwable) {
            }
            $completedAt = null;
            $bytes = null;
            try {
                $completeRaw = trim($storage->get($prefix . '/COMPLETE'));
                if ($completeRaw !== '' && str_starts_with($completeRaw, '{')) {
                    $meta = json_decode($completeRaw, true);
                    if (is_array($meta)) {
                        if (isset($meta['completed_at'])) {
                            $completedAt = (string) $meta['completed_at'];
                        }
                        if (isset($meta['bytes'])) {
                            $bytes = (int) $meta['bytes'];
                        }
                    }
                } elseif ($completeRaw !== '') {
                    $completedAt = $completeRaw;
                }
            } catch (Throwable) {
            }
            if ($completedAt === null && is_array($manifest) && isset($manifest['created_at'])) {
                $completedAt = (string) $manifest['created_at'];
            }
            if ($bytes === null || $bytes <= 0) {
                try {
                    $bytes = $storage->size($prefix . '/archive.zip');
                } catch (Throwable) {
                    $bytes = null;
                }
            }
            $packRows = is_array($manifest['packs'] ?? null) ? $manifest['packs'] : [];
            $packIds = [];
            foreach ($packRows as $row) {
                if (is_array($row) && isset($row['id'])) {
                    $packIds[] = (string) $row['id'];
                }
            }
            $parts = explode('/', $prefix);
            $runId = $parts !== [] ? (string) end($parts) : '';
            $runs[] = [
                'remote_prefix' => $prefix,
                'run_id' => $runId,
                'completed_at' => $completedAt,
                'created_at' => is_array($manifest) ? ($manifest['created_at'] ?? $completedAt) : $completedAt,
                'kind' => is_array($manifest) ? ($manifest['kind'] ?? 'backup') : 'backup',
                'pack_count' => count($packIds),
                'packs' => $packIds,
                'bytes' => $bytes,
                'manifest' => $manifest,
            ];
        }
        usort(
            $runs,
            static function (array $a, array $b): int {
                return strcmp((string) ($b['completed_at'] ?? ''), (string) ($a['completed_at'] ?? ''));
            },
        );

        return $runs;
    }

    /**
     * Stream a COMPLETE remote archive to a temp file for download.
     *
     * @return array{path: string, filename: string, bytes: int}
     */
    public function downloadRemote(string $destinationId, string $remotePrefix): array
    {
        $storage = $this->destinations->storageFor($destinationId);
        $prefix = $this->assertCompletePrefix($storage, $remotePrefix);
        $parts = explode('/', $prefix);
        $runId = $parts !== [] ? (string) end($parts) : 'backup';
        $body = $storage->get($prefix . '/archive.zip');
        $tmp = $this->paths->dataRoot() . '/vault/download/' . $runId . '-' . bin2hex(random_bytes(4)) . '.zip';
        $dir = dirname($tmp);
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new RuntimeException('Cannot create download dir');
        }
        if (file_put_contents($tmp, $body) === false) {
            throw new RuntimeException('Cannot write download artifact');
        }

        return [
            'path' => $tmp,
            'filename' => 'captain-vault-' . $runId . '.zip',
            'bytes' => strlen($body),
        ];
    }

    /**
     * Delete a COMPLETE remote run (archive + manifest + COMPLETE marker).
     *
     * @return array{ok: true, deleted: list<string>}
     */
    public function deleteRemote(string $destinationId, string $remotePrefix): array
    {
        $storage = $this->destinations->storageFor($destinationId);
        $prefix = $this->assertCompletePrefix($storage, $remotePrefix);
        $deleted = [];
        foreach ($storage->list($prefix . '/') as $key) {
            try {
                $storage->delete($key);
                $deleted[] = $key;
            } catch (Throwable) {
            }
        }
        foreach (['archive.zip', 'manifest.json', 'COMPLETE'] as $name) {
            $key = $prefix . '/' . $name;
            if ($storage->exists($key)) {
                $storage->delete($key);
                if (!in_array($key, $deleted, true)) {
                    $deleted[] = $key;
                }
            }
        }

        return ['ok' => true, 'deleted' => $deleted];
    }

    /** @return list<array<string, mixed>> */
    public function packs(): array
    {
        return $this->catalog->publicList();
    }

    /**
     * @param array<string, mixed> $row
     */
    private function executeBackup(string $runId, array $row): void
    {
        $progress = $this->decodeProgress($row);
        $request = is_array($progress['request'] ?? null) ? $progress['request'] : [];
        $destinationId = (string) ($request['destination_id'] ?? $row['destination_id'] ?? '');
        $packIds = $request['packs'] ?? null;
        if (!is_array($packIds)) {
            $decoded = json_decode((string) ($row['packs_json'] ?? 'null'), true);
            $packIds = is_array($decoded) ? $decoded : null;
        }
        $historyDays = isset($request['history_days']) ? (int) $request['history_days'] : 30;

        $dest = $this->destinations->get($destinationId);
        $this->setPhase($runId, 'exporting', ['message' => 'Exporting DataPacks']);
        $this->appendLog(
            $runId,
            sprintf(
                'Backup start · vault=%s (%s) · packs=%s',
                (string) ($dest['name'] ?? $destinationId),
                (string) ($dest['driver'] ?? '?'),
                $packIds === null ? 'all' : implode(', ', array_map('strval', $packIds)),
            ),
            'exporting',
        );
        $work = $this->workDir($runId);
        $installId = $this->installId();
        $remotePrefix = 'captainpbx-vault/' . $installId . '/' . $runId;
        $this->factory->system('vault_runs')->update($runId, ['remote_prefix' => $remotePrefix]);
        $this->appendLog($runId, 'Work dir ' . $work, 'exporting');
        $this->appendLog($runId, 'Remote prefix ' . $remotePrefix, 'exporting');

        $needsHistory = $packIds === null
            || in_array('cdr', $packIds, true)
            || in_array('cel', $packIds, true);
        $days = max(1, min(3650, $historyDays));
        $since = $needsHistory
            ? gmdate('Y-m-d H:i:s', time() - ($days * 86400))
            : null;
        if ($since !== null) {
            $this->appendLog($runId, 'History window ' . $days . ' days (since ' . $since . ' UTC)', 'exporting');
        }

        $exportStarted = hrtime(true);
        $this->orchestrator->exportToDirectory(
            $work,
            new ExportOptions(scope: 'appliance', includeSecrets: true, since: $since),
            $packIds,
            'backup',
            function (string $phase, array $meta) use ($runId): void {
                $this->setPhase($runId, $phase, $meta);
                $this->appendLog($runId, $this->formatProgressMessage($phase, $meta), $phase);
            },
        );
        $this->appendLog(
            $runId,
            sprintf('All packs exported in %dms', (int) ((hrtime(true) - $exportStarted) / 1_000_000)),
            'exporting',
        );

        $this->setPhase($runId, 'uploading', ['message' => 'Uploading to destination']);
        $this->appendLog($runId, 'Zipping work directory', 'uploading');
        $zipPath = $work . '.zip';
        $zipStarted = hrtime(true);
        $this->zipDir($work, $zipPath);
        $bytes = is_file($zipPath) ? (int) filesize($zipPath) : 0;
        $this->appendLog(
            $runId,
            sprintf('Zip ready · %s in %dms', $this->formatBytes($bytes), (int) ((hrtime(true) - $zipStarted) / 1_000_000)),
            'uploading',
        );
        $storage = $this->destinations->storageFor($destinationId);
        $uploadStarted = hrtime(true);
        $storage->put($remotePrefix . '/archive.zip', (string) file_get_contents($zipPath), 'application/zip');
        $this->appendLog(
            $runId,
            sprintf('Uploaded archive.zip · %s in %dms', $this->formatBytes($bytes), (int) ((hrtime(true) - $uploadStarted) / 1_000_000)),
            'uploading',
        );
        $storage->put($remotePrefix . '/manifest.json', (string) file_get_contents($work . '/manifest.json'), 'application/json');
        $this->appendLog($runId, 'Uploaded manifest.json', 'uploading');
        $storage->put(
            $remotePrefix . '/COMPLETE',
            json_encode(['completed_at' => gmdate('c'), 'bytes' => $bytes], JSON_THROW_ON_ERROR) . "\n",
            'application/json',
        );
        $this->appendLog($runId, 'Wrote COMPLETE marker', 'uploading');

        $this->setPhase($runId, 'finalizing', ['message' => 'Complete']);
        $this->factory->system('vault_runs')->update($runId, [
            'status' => 'succeeded',
            'phase' => 'succeeded',
            'bytes' => $bytes,
            'finished_at' => gmdate('c'),
            'error' => null,
        ]);
        $this->appendLog($runId, sprintf('Backup succeeded · %s → %s', $this->formatBytes($bytes), $remotePrefix), 'succeeded');
        $this->alerts->clearRun($runId);
        @unlink($zipPath);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function executeRestore(string $runId, array $row): void
    {
        $progress = $this->decodeProgress($row);
        $request = is_array($progress['request'] ?? null) ? $progress['request'] : [];
        $destinationId = (string) ($request['destination_id'] ?? $row['destination_id'] ?? '');
        $remotePrefix = (string) ($request['remote_prefix'] ?? $row['remote_prefix'] ?? '');
        $mode = (string) ($request['mode'] ?? 'replace');
        $packIds = $request['packs'] ?? null;
        if (!is_array($packIds)) {
            $decoded = json_decode((string) ($row['packs_json'] ?? 'null'), true);
            $packIds = is_array($decoded) ? $decoded : null;
        }

        $dest = $this->destinations->get($destinationId);
        $this->setPhase($runId, 'downloading', ['message' => 'Downloading archive']);
        $this->appendLog(
            $runId,
            sprintf(
                'Restore start · vault=%s (%s) · mode=%s · packs=%s · from=%s',
                (string) ($dest['name'] ?? $destinationId),
                (string) ($dest['driver'] ?? '?'),
                $mode,
                $packIds === null ? 'all in archive' : implode(', ', array_map('strval', $packIds)),
                $remotePrefix,
            ),
            'downloading',
        );
        $storage = $this->destinations->storageFor($destinationId);
        $prefix = rtrim($remotePrefix, '/');
        if (!$storage->exists($prefix . '/COMPLETE')) {
            throw new RuntimeException('Remote run is not COMPLETE');
        }
        $work = $this->workDir($runId);
        $this->appendLog($runId, 'Work dir ' . $work, 'downloading');
        $zipPath = $work . '.zip';
        $dlStarted = hrtime(true);
        $body = $storage->get($prefix . '/archive.zip');
        file_put_contents($zipPath, $body);
        $dlBytes = strlen($body);
        $this->appendLog(
            $runId,
            sprintf(
                'Downloaded archive.zip · %s in %dms',
                $this->formatBytes($dlBytes),
                (int) ((hrtime(true) - $dlStarted) / 1_000_000),
            ),
            'downloading',
        );
        $unzipStarted = hrtime(true);
        $this->unzip($zipPath, $work);
        $this->appendLog(
            $runId,
            sprintf('Unzipped archive in %dms', (int) ((hrtime(true) - $unzipStarted) / 1_000_000)),
            'downloading',
        );

        $this->setPhase($runId, 'importing', ['message' => 'Importing DataPacks']);
        $importStarted = hrtime(true);
        $this->orchestrator->importFromDirectory(
            $work,
            new ImportOptions(mode: $mode, scope: 'appliance', includeSecrets: true),
            $packIds,
            function (string $phase, array $meta) use ($runId): void {
                $this->setPhase($runId, $phase, $meta);
                $this->appendLog($runId, $this->formatProgressMessage($phase, $meta), $phase);
            },
        );
        $this->appendLog(
            $runId,
            sprintf('All packs imported in %dms', (int) ((hrtime(true) - $importStarted) / 1_000_000)),
            'importing',
        );

        $this->setPhase($runId, 'applying', ['message' => 'Restore finished — run Sync & Apply']);
        $this->factory->system('vault_runs')->update($runId, [
            'status' => 'succeeded',
            'phase' => 'succeeded',
            'bytes' => $dlBytes,
            'finished_at' => gmdate('c'),
            'error' => null,
        ]);
        $this->appendLog($runId, 'Restore succeeded — run Sync & Apply', 'succeeded');
        $this->alerts->clearRun($runId);
        @unlink($zipPath);
    }

    /** @return list<string> */
    private function claimQueuedIds(int $limit): array
    {
        $rows = $this->factory->system('vault_runs')->where(['status' => 'queued']);
        usort($rows, static fn (array $a, array $b): int => strcmp((string) ($a['created_at'] ?? ''), (string) ($b['created_at'] ?? '')));
        $ids = [];
        foreach (array_slice($rows, 0, max(1, $limit)) as $row) {
            $ids[] = (string) $row['id'];
        }

        return $ids;
    }

    private function assertCompletePrefix(\CaptainPbx\CaptainCore\Storage\ObjectStorage $storage, string $remotePrefix): string
    {
        $prefix = rtrim($remotePrefix, '/');
        if ($prefix === '' || str_contains($prefix, '..') || !str_starts_with($prefix, 'captainpbx-vault/')) {
            throw new RuntimeException('Invalid remote prefix');
        }
        if (!$storage->exists($prefix . '/COMPLETE')) {
            throw new RuntimeException('Remote run is not COMPLETE');
        }

        return $prefix;
    }

    /**
     * @param array<string, mixed> $meta
     */
    private function formatProgressMessage(string $phase, array $meta): string
    {
        if (isset($meta['message']) && (string) $meta['message'] !== '') {
            return (string) $meta['message'];
        }
        $packId = (string) ($meta['pack_id'] ?? '');
        $label = (string) ($meta['label'] ?? '');
        if ($packId !== '') {
            $idx = isset($meta['index'], $meta['total'])
                ? sprintf('%d/%d · ', (int) $meta['index'], (int) $meta['total'])
                : '';
            $name = $label !== '' ? sprintf('%s (%s)', $packId, $label) : $packId;

            return sprintf('%s%s · %s', ucfirst($phase), $idx !== '' ? ' ' . trim($idx) : '', $name);
        }
        if (isset($meta['packs'])) {
            return sprintf('%s · %d pack(s)', $phase, (int) $meta['packs']);
        }

        return $phase;
    }

    private function formatBytes(int $bytes): string
    {
        if ($bytes < 1024) {
            return $bytes . ' B';
        }
        if ($bytes < 1024 * 1024) {
            return sprintf('%.1f KB', $bytes / 1024);
        }
        if ($bytes < 1024 * 1024 * 1024) {
            return sprintf('%.1f MB', $bytes / (1024 * 1024));
        }

        return sprintf('%.2f GB', $bytes / (1024 * 1024 * 1024));
    }

    /** @param array<string, mixed> $meta */
    private function setPhase(string $runId, string $phase, array $meta): void
    {
        $row = $this->factory->system('vault_runs')->find($runId);
        $progress = $row !== null ? $this->decodeProgress($row) : [];
        foreach ($meta as $k => $v) {
            if ($k === 'logs' || $k === 'request') {
                continue;
            }
            $progress[$k] = $v;
        }
        if (isset($meta['message'])) {
            $progress['message'] = (string) $meta['message'];
        }
        $this->factory->system('vault_runs')->update($runId, [
            'phase' => $phase,
            'progress_json' => json_encode($progress, JSON_THROW_ON_ERROR),
        ]);
    }

    private function appendLog(string $runId, string $message, ?string $phase = null): void
    {
        $row = $this->factory->system('vault_runs')->find($runId);
        if ($row === null) {
            return;
        }
        $progress = $this->decodeProgress($row);
        $logs = $this->logsFromProgress($progress);
        $entry = ['t' => gmdate('c'), 'msg' => $message];
        if ($phase !== null && $phase !== '') {
            $entry['phase'] = $phase;
        }
        $logs[] = $entry;
        if (count($logs) > self::MAX_LOG_LINES) {
            $logs = array_slice($logs, -self::MAX_LOG_LINES);
        }
        $progress['logs'] = $logs;
        if ($message !== '') {
            $progress['message'] = $message;
        }
        $this->factory->system('vault_runs')->update($runId, [
            'progress_json' => json_encode($progress, JSON_THROW_ON_ERROR),
        ]);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function decodeProgress(array $row): array
    {
        $decoded = json_decode((string) ($row['progress_json'] ?? '{}'), true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param array<string, mixed> $progress
     * @return list<array{t: string, msg: string, phase?: string}>
     */
    private function logsFromProgress(array $progress): array
    {
        $raw = $progress['logs'] ?? [];
        if (!is_array($raw)) {
            return [];
        }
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

    private function workDir(string $runId): string
    {
        $dir = $this->paths->dataRoot() . '/vault/work/' . $runId;
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new RuntimeException('Cannot create work dir');
        }

        return $dir;
    }

    private function installId(): string
    {
        $path = $this->paths->dataRoot() . '/vault/install_id';
        if (is_file($path)) {
            return trim((string) file_get_contents($path));
        }
        $id = bin2hex(random_bytes(8));
        $dir = dirname($path);
        if (!is_dir($dir)) {
            mkdir($dir, 0750, true);
        }
        file_put_contents($path, $id);

        return $id;
    }

    private function zipDir(string $dir, string $zipPath): void
    {
        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Cannot create zip');
        }
        $dir = rtrim($dir, '/');
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if (!$file->isFile()) {
                continue;
            }
            $full = $file->getPathname();
            $rel = substr($full, strlen($dir) + 1);
            $zip->addFile($full, $rel);
        }
        $zip->close();
    }

    private function unzip(string $zipPath, string $dest): void
    {
        $zip = new ZipArchive();
        if ($zip->open($zipPath) !== true) {
            throw new RuntimeException('Cannot open zip');
        }
        if (!is_dir($dest)) {
            mkdir($dest, 0750, true);
        }
        $zip->extractTo($dest);
        $zip->close();
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function publicRun(array $row): array
    {
        $progress = $this->decodeProgress($row);
        $packs = json_decode((string) ($row['packs_json'] ?? 'null'), true);
        $logs = $this->logsFromProgress($progress);
        unset($progress['logs'], $progress['request']);

        return [
            'id' => $row['id'],
            'kind' => $row['kind'],
            'status' => $row['status'],
            'phase' => $row['phase'] ?? null,
            'destination_id' => $row['destination_id'] ?? null,
            'schedule_id' => $row['schedule_id'] ?? null,
            'remote_prefix' => $row['remote_prefix'] ?? null,
            'packs' => is_array($packs) ? $packs : null,
            'progress' => $progress,
            'log_count' => count($logs),
            'error' => $row['error'] ?? null,
            'bytes' => isset($row['bytes']) ? (int) $row['bytes'] : null,
            'started_at' => $row['started_at'] ?? null,
            'finished_at' => $row['finished_at'] ?? null,
            'trigger' => $row['trigger'] ?? null,
            'created_at' => $row['created_at'] ?? null,
        ];
    }
}
