<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Service;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Http\ConflictException;
use CaptainPbx\CaptainCore\Http\NotFoundException;
use CaptainPbx\CaptainCore\Jobs\JobQueue;
use CaptainPbx\CaptainCore\Jobs\JobRepository;
use CaptainPbx\CaptainCore\Jobs\JobTypeCatalog;
use CaptainPbx\CaptainCore\Notification\NotificationCenter;
use CaptainPbx\CaptainCore\Notification\NotificationSeverity;
use CaptainPbx\CaptainCore\Security\AccessDeniedException;
use CaptainPbx\CaptainCore\Security\Identity;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;
use CaptainPbx\Modules\CaptainImport\Ingest\ChunkedUploadStore;
use CaptainPbx\Modules\CaptainImport\Ingest\ImportPaths;
use CaptainPbx\Modules\CaptainImport\Source\FormatDetector;
use Throwable;

final class ImportScanService
{
    use ClaimsStep;

    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly CurrentTenant $current,
        private readonly FormatDetector $detector,
        private readonly ChunkedUploadStore $uploads,
        private readonly ImportPaths $paths,
        private readonly JobTypeCatalog $types,
        private readonly JobRepository $jobRepo,
        private readonly JobQueue $queue,
        private readonly NotificationCenter $notifications,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function enqueue(string $jobId, string $source, ?string $file, Identity $identity): array
    {
        $ctx = $this->current->requireTenant();
        $jobs = $this->factory->tenant('captainimport_jobs', $ctx);
        $row = $jobs->find($jobId);
        if ($row === null) {
            throw new NotFoundException('Import job not found');
        }
        if ((string) $row['status'] === 'cancelled') {
            throw new ConflictException('This import cannot be scanned');
        }
        $label = '';
        if ($source === 'inbox') {
            if (!$identity->isPlatformAdmin) {
                throw new AccessDeniedException('captainimport.write');
            }
            $path = $this->uploads->inboxPath((string) $file);
            $label = basename($path);
            $dest = $this->paths->jobDir($jobId) . '/' . $label;
            if (!@rename($path, $dest) && (!@copy($path, $dest) || !@unlink($path))) {
                throw new ValidationException(['file' => ['move_failed']]);
            }
        } elseif ($source === 'upload') {
            $path = $this->uploads->completePath($ctx, $jobId);
            $label = basename($path);
            foreach ($this->factory->tenant('captainimport_uploads', $ctx)->where(['job_id' => $jobId]) as $up) {
                if ((string) $up['status'] === 'complete') {
                    $label = (string) $up['filename'];
                }
            }
            if (!is_file($path)) {
                throw new ValidationException(['file' => ['missing']]);
            }
        } else {
            throw new ValidationException(['source' => ['invalid']]);
        }
        $type = $this->types->get('captainimport.scan');
        if ($type === null) {
            throw new \RuntimeException('scan_job_missing');
        }
        $scope = $ctx->tenantId() . ':' . $jobId;
        $schedule = $this->jobRepo->ensureSchedule($type, $scope);
        if ($this->activeScan((string) $schedule['id'])) {
            throw new ConflictException('A scan is already running for this import');
        }
        $jobs->update($jobId, [
            'source_kind' => $source,
            'source_label' => $label,
            'current_step' => 'source',
        ]);
        foreach ($this->factory->tenant('captainimport_steps', $ctx)->where(['job_id' => $jobId, 'step_key' => 'found']) as $step) {
            $this->factory->tenant('captainimport_steps', $ctx)->update((string) $step['id'], ['status' => 'queued']);
        }
        $run = $this->jobRepo->createRun($schedule);
        $this->queue->push([
            'run_id' => (string) $run['id'],
            'schedule_id' => (string) $schedule['id'],
            'type_id' => $type->id,
            'scope_key' => $scope,
            'timeout_seconds' => $type->timeoutSeconds,
        ]);

        return [
            'run_id' => (string) $run['id'],
            'source' => $source,
        ];
    }

    public function run(string $scopeKey): string
    {
        $parts = explode(':', $scopeKey, 2);
        if (count($parts) !== 2) {
            throw new \RuntimeException('bad_scope');
        }
        $ctx = TenantContext::forTenant($parts[0]);
        $jobId = $parts[1];
        if (!$this->claimStep($ctx, $jobId, 'found')) {
            return 'noop';
        }
        try {
            $jobs = $this->factory->tenant('captainimport_jobs', $ctx);
            $row = $jobs->find($jobId);
            if ($row === null) {
                throw new NotFoundException('Import job not found');
            }
            $source = (string) ($row['source_kind'] ?? '');
            if ($source === 'inbox') {
                $path = $this->paths->jobDir($jobId) . '/' . basename((string) ($row['source_label'] ?? ''));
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
            $steps = $this->factory->tenant('captainimport_steps', $ctx);
            $bytes = (int) filesize($real);
            foreach ($steps->where(['job_id' => $jobId]) as $step) {
                if ((string) $step['step_key'] === 'found') {
                    $steps->update((string) $step['id'], [
                        'status' => 'running',
                        'bytes_done' => 0,
                        'bytes_total' => $bytes,
                        'progress_done' => 0,
                        'progress_total' => 1,
                        'started_at' => date('Y-m-d H:i:s'),
                        'error' => null,
                    ]);
                }
            }
            $detected = $this->detector->detect($real);
            $media = is_array($detected['media'] ?? null) ? $detected['media'] : [];
            unset($detected['media']);
            $sound = 0;
            $mohCustomer = 0;
            $mohStock = 0;
            foreach ($media as $entry) {
                if (!is_array($entry)) {
                    continue;
                }
                if (($entry['kind'] ?? '') === 'sound' && empty($entry['skip'])) {
                    $sound++;
                } elseif (($entry['kind'] ?? '') === 'moh' && empty($entry['skip'])) {
                    if (!empty($entry['stock'])) {
                        $mohStock++;
                    } else {
                        $mohCustomer++;
                    }
                }
            }
            $detected['media_counts'] = [
                'sound' => $sound,
                'moh_customer' => $mohCustomer,
                'moh_stock' => $mohStock,
            ];
            $index = $this->paths->jobDir($jobId) . '/media-index.json';
            file_put_contents($index, json_encode(array_values($media), JSON_THROW_ON_ERROR));
            $jobs->update($jobId, [
                'detected_json' => json_encode($detected, JSON_THROW_ON_ERROR),
                'current_step' => 'found',
            ]);
            foreach ($steps->where(['job_id' => $jobId]) as $step) {
                $key = (string) $step['step_key'];
                if ($key === 'source') {
                    $steps->update((string) $step['id'], ['status' => 'done']);
                } elseif ($key === 'found') {
                    $steps->update((string) $step['id'], [
                        'status' => 'review',
                        'bytes_done' => $bytes,
                        'progress_done' => 1,
                        'finished_at' => date('Y-m-d H:i:s'),
                    ]);
                }
            }

            $this->enqueueStage($ctx, $jobId);

            return (string) ($detected['format'] ?? 'unknown');
        } catch (Throwable $e) {
            $this->failFound($ctx, $jobId, $e);
            throw $e;
        }
    }

    private function failFound(TenantContext $ctx, string $jobId, Throwable $e): void
    {
        try {
            $incomplete = $e->getMessage() === 'truncated_archive';
            $error = $incomplete
                ? 'The backup file is incomplete. Copy it again and check its size.'
                : $e->getMessage();
            $this->factory->tenant('captainimport_jobs', $ctx)->update($jobId, [
                'status' => 'failed',
                'current_step' => 'found',
            ]);
            $steps = $this->factory->tenant('captainimport_steps', $ctx);
            foreach ($steps->where(['job_id' => $jobId]) as $step) {
                if ((string) $step['step_key'] === 'found') {
                    $steps->update((string) $step['id'], [
                        'status' => 'failed',
                        'error' => $error,
                        'finished_at' => date('Y-m-d H:i:s'),
                    ]);
                }
            }
            $this->notifications->publish(
                'Import scan failed',
                $incomplete
                    ? $error
                    : 'The backup could not be classified. Open Captain Import to see the error and try again.',
                NotificationSeverity::Warning,
                'captainimport',
                null,
                $ctx->tenantId(),
                'captainimport',
                'captainimport:scan:' . $jobId,
                false,
                null,
                ['href' => '/captain-import?job=' . $jobId],
            );
        } catch (Throwable) {
        }
    }

    private function activeScan(string $scheduleId): bool
    {
        if ($this->jobRepo->runningCount($scheduleId) > 0) {
            return true;
        }
        foreach ($this->jobRepo->runs()->where(['schedule_id' => $scheduleId, 'status' => 'queued']) as $row) {
            return true;
        }

        return false;
    }

    private function stageSettled(TenantContext $ctx, string $jobId): bool
    {
        foreach ($this->factory->tenant('captainimport_steps', $ctx)->where(['job_id' => $jobId, 'step_key' => 'stage']) as $step) {
            if (in_array((string) $step['status'], ['queued', 'running', 'done'], true)) {
                return true;
            }
        }

        return false;
    }

    private function enqueueStage(TenantContext $ctx, string $jobId): void
    {
        $type = $this->types->get('captainimport.stage');
        if ($type === null) {
            return;
        }
        $scope = $ctx->tenantId() . ':' . $jobId;
        $schedule = $this->jobRepo->ensureSchedule($type, $scope);
        if ($this->activeScan((string) $schedule['id']) || $this->stageSettled($ctx, $jobId)) {
            return;
        }
        $steps = $this->factory->tenant('captainimport_steps', $ctx);
        foreach ($steps->where(['job_id' => $jobId, 'step_key' => 'stage']) as $step) {
            $steps->update((string) $step['id'], ['status' => 'queued']);
        }
        $run = $this->jobRepo->createRun($schedule);
        $this->queue->push([
            'run_id' => (string) $run['id'],
            'schedule_id' => (string) $schedule['id'],
            'type_id' => $type->id,
            'scope_key' => $scope,
            'timeout_seconds' => $type->timeoutSeconds,
        ]);
    }
}
