<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Service;

use CaptainPbx\CaptainCore\Database\Audit\AuditEvent;
use CaptainPbx\CaptainCore\Database\Audit\AuditHook;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\TableKind;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Http\ConflictException;
use CaptainPbx\CaptainCore\Http\NotFoundException;
use CaptainPbx\CaptainCore\Importing\ImportTargetRegistry;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;
use CaptainPbx\Modules\CaptainImport\Ingest\ImportPaths;

final class ImportJobService
{
    /** @var list<string> */
    private const ACTIVE = ['open', 'running'];

    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly CurrentTenant $current,
        private readonly AuthSession $session,
        private readonly AuditHook $audit,
        private readonly ImportTargetRegistry $targets,
        private readonly ImportItemSecrets $secrets,
        private readonly ImportDecisionService $decisions,
        private readonly ImportApplyService $apply,
        private readonly ImportUndoService $undo,
        private readonly ImportPaths $paths,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function list(): array
    {
        $ctx = $this->current->requireTenant();
        $out = [];
        foreach ($this->factory->tenant('captainimport_jobs', $ctx)->all() as $row) {
            $out[] = $this->publicJob($ctx, $row, false);
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public function get(string $id): array
    {
        $ctx = $this->current->requireTenant();
        $row = $this->factory->tenant('captainimport_jobs', $ctx)->find($id);
        if ($row === null) {
            throw new NotFoundException('Import job not found');
        }

        return $this->publicJob($ctx, $row, true);
    }

    /** @return array<string, mixed> */
    public function create(): array
    {
        $ctx = $this->current->requireTenant();
        $jobs = $this->factory->tenant('captainimport_jobs', $ctx);
        foreach ($jobs->all() as $row) {
            if (in_array((string) $row['status'], self::ACTIVE, true)) {
                throw new ConflictException('An import is already in progress for this organization');
            }
        }
        $identity = $this->session->requireIdentity();
        $id = $jobs->insert([
            'status' => 'open',
            'source_kind' => null,
            'source_label' => null,
            'detected_json' => null,
            'settings_json' => null,
            'current_step' => 'start',
            'created_by' => $identity->id,
            'finished_at' => null,
            'ssh_enc' => null,
        ]);
        $steps = $this->factory->tenant('captainimport_steps', $ctx);
        foreach (WizardSteps::KEYS as $key) {
            $steps->insert([
                'job_id' => $id,
                'step_key' => $key,
                'status' => $key === 'start' ? 'review' : 'locked',
                'progress_done' => 0,
                'progress_total' => 0,
                'bytes_done' => 0,
                'bytes_total' => 0,
                'message_key' => null,
                'message_params' => null,
                'cursor_json' => null,
                'approved_by' => null,
                'approved_at' => null,
                'started_at' => null,
                'finished_at' => null,
                'counts_json' => null,
                'error' => null,
            ]);
        }
        $this->audit->record(new AuditEvent(
            'captainimport.job.create',
            'captainimport_jobs',
            TableKind::TENANT,
            $id,
            $ctx->tenantId(),
            null,
            ['status' => 'open'],
        ));
        $row = $jobs->find($id);
        if ($row === null) {
            throw new NotFoundException('Import job not found');
        }

        return $this->publicJob($ctx, $row, true);
    }

    /** @return array<string, mixed> */
    public function cancel(string $id): array
    {
        $ctx = $this->current->requireTenant();
        $jobs = $this->factory->tenant('captainimport_jobs', $ctx);
        $row = $jobs->find($id);
        if ($row === null) {
            throw new NotFoundException('Import job not found');
        }
        if (!in_array((string) $row['status'], self::ACTIVE, true)) {
            throw new ConflictException('This import cannot be cancelled');
        }
        $settings = $this->decode($row['settings_json'] ?? null) ?? [];
        $settings['retention_until'] = gmdate('Y-m-d H:i:s', time() + 30 * 86400);
        $jobs->update($id, [
            'status' => 'cancelled',
            'ssh_enc' => null,
            'settings_json' => json_encode($settings, JSON_THROW_ON_ERROR),
        ]);
        $this->dropSecretFiles($id);
        $this->audit->record(new AuditEvent(
            'captainimport.job.cancel',
            'captainimport_jobs',
            TableKind::TENANT,
            $id,
            $ctx->tenantId(),
            ['status' => $row['status']],
            ['status' => 'cancelled'],
        ));
        $fresh = $jobs->find($id);
        if ($fresh === null) {
            throw new NotFoundException('Import job not found');
        }

        return $this->publicJob($ctx, $fresh, true);
    }

    public function delete(string $id): void
    {
        $ctx = $this->current->requireTenant();
        $jobs = $this->factory->tenant('captainimport_jobs', $ctx);
        $row = $jobs->find($id);
        if ($row === null) {
            throw new NotFoundException('Import job not found');
        }
        if ((string) $row['status'] === 'running') {
            throw new ConflictException('This import cannot be deleted while it is running');
        }
        $uploads = $this->factory->tenant('captainimport_uploads', $ctx);
        $chunks = $this->factory->tenant('captainimport_upload_chunks', $ctx);
        foreach ($uploads->where(['job_id' => $id]) as $upload) {
            foreach ($chunks->where(['upload_id' => $upload['id']]) as $chunk) {
                $chunks->delete((string) $chunk['id']);
            }
            $uploads->delete((string) $upload['id']);
        }
        foreach ([
            'captainimport_logs',
            'captainimport_ledger',
            'captainimport_decisions',
            'captainimport_items',
            'captainimport_steps',
        ] as $table) {
            $records = $this->factory->tenant($table, $ctx);
            foreach ($records->where(['job_id' => $id]) as $child) {
                $records->delete((string) $child['id']);
            }
        }
        $jobs->delete($id);
        $this->paths->removeJobDir($id);
        $this->audit->record(new AuditEvent(
            'captainimport.job.delete',
            'captainimport_jobs',
            TableKind::TENANT,
            $id,
            $ctx->tenantId(),
            ['status' => $row['status']],
            null,
        ));
    }

    /**
     * @return array{items: list<array<string, mixed>>, total: int, page: int, per_page: int}
     */
    public function listItems(string $jobId, string $stepKey, int $page, int $perPage, string $status, string $q): array
    {
        $ctx = $this->current->requireTenant();
        if ($this->factory->tenant('captainimport_jobs', $ctx)->find($jobId) === null) {
            throw new NotFoundException('Import job not found');
        }
        $perPage = max(1, min(100, $perPage));
        $page = max(1, $page);
        $predicates = [
            ['job_id', '=', $jobId],
            ['step_key', '=', $stepKey],
        ];
        if ($status !== '') {
            $predicates[] = ['status', '=', $status];
        }
        $table = $this->factory->tenant('captainimport_items', $ctx);
        $total = $table->filterPageCount($predicates, ['natural_key', 'kind', 'source_key'], $q);
        $rows = $table->filterPage(
            $predicates,
            'order_key',
            'ASC',
            $perPage,
            ($page - 1) * $perPage,
            ['natural_key', 'kind', 'source_key'],
            $q,
        );
        $decisions = $this->decisions->all($jobId);
        $items = [];
        foreach ($rows as $row) {
            $payload = $this->secrets->decrypt(isset($row['payload_enc']) ? (string) $row['payload_enc'] : null);
            $decision = $decisions[(string) $row['source_key']] ?? [];
            $items[] = [
                'id' => $row['id'],
                'kind' => $row['kind'],
                'source_key' => $row['source_key'],
                'natural_key' => $row['natural_key'],
                'status' => $row['status'],
                'payload' => $this->secrets->mask($payload),
                'issues' => $this->decode($row['issues_json'] ?? null) ?? [],
                'decision' => $decision,
                'include' => $this->decisions->included($row, $decision),
                'mode' => $this->decisions->mode($decision)->value,
            ];
        }

        return ['items' => $items, 'total' => $total, 'page' => $page, 'per_page' => $perPage];
    }

    /**
     * @return array<string, mixed>
     */
    public function approve(string $jobId, string $stepKey): array
    {
        $ctx = $this->current->requireTenant();
        $identity = $this->session->requireIdentity();
        $job = $this->factory->tenant('captainimport_jobs', $ctx)->find($jobId);
        if ($job === null) {
            throw new NotFoundException('Import job not found');
        }
        $validated = $this->apply->validateStep($jobId, $stepKey);
        if ((int) ($validated['blockers'] ?? 0) > 0) {
            throw new ConflictException('This step has blockers and cannot be approved');
        }
        $steps = $this->factory->tenant('captainimport_steps', $ctx);
        foreach ($steps->where(['job_id' => $jobId, 'step_key' => $stepKey]) as $step) {
            $steps->update((string) $step['id'], [
                'approved_by' => $identity->id,
                'approved_at' => date('Y-m-d H:i:s'),
            ]);
        }
        $this->apply->enqueue($jobId, $stepKey);

        return $this->get($jobId);
    }

    /** @return array<string, mixed> */
    public function retry(string $jobId, string $stepKey): array
    {
        $this->apply->enqueue($jobId, $stepKey);

        return $this->get($jobId);
    }

    /** @return array<string, mixed> */
    public function undo(string $jobId, string $stepKey): array
    {
        $this->undo->assertCanUndo($jobId, $stepKey);
        $this->apply->enqueue($jobId, $stepKey, 'captainimport.undo');

        return $this->get($jobId);
    }

    /** @return array<string, mixed> */
    public function undoAll(string $jobId): array
    {
        $this->apply->enqueueUndoAll($jobId);

        return $this->get($jobId);
    }

    /**
     * @param array<string, mixed>|null $settings
     * @return array<string, mixed>|null
     */
    private function publicSettings(?array $settings): ?array
    {
        if ($settings === null) {
            return null;
        }
        $ssh = $settings['ssh'] ?? null;
        if (is_array($ssh)) {
            unset($ssh['secret'], $ssh['password'], $ssh['key'], $ssh['offered_host_key']);
            $settings['ssh'] = $ssh;
        }

        return $settings;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function publicJob(TenantContext $ctx, array $row, bool $withSteps): array
    {
        $out = [
            'id' => $row['id'],
            'status' => $row['status'],
            'source_kind' => $row['source_kind'],
            'source_label' => $row['source_label'],
            'current_step' => $row['current_step'],
            'created_at' => $row['created_at'] ?? null,
            'finished_at' => $row['finished_at'],
            'detected' => $this->decode($row['detected_json'] ?? null),
            'settings' => $this->publicSettings($this->decode($row['settings_json'] ?? null)),
            'target_kinds' => $this->targets->kinds(),
        ];
        if ($withSteps) {
            $steps = [];
            foreach ($this->factory->tenant('captainimport_steps', $ctx)->where(['job_id' => $row['id']]) as $step) {
                $steps[] = [
                    'key' => $step['step_key'],
                    'status' => $step['status'],
                    'progress_done' => (int) $step['progress_done'],
                    'progress_total' => (int) $step['progress_total'],
                    'bytes_done' => (int) $step['bytes_done'],
                    'bytes_total' => (int) $step['bytes_total'],
                    'message_key' => $step['message_key'],
                    'error' => $step['error'],
                    'counts' => $this->decode($step['counts_json'] ?? null),
                    'needs' => WizardSteps::needs()[(string) $step['step_key']] ?? [],
                    'history' => WizardSteps::isHistory((string) $step['step_key']),
                ];
            }
            usort($steps, static function (array $a, array $b): int {
                $order = array_flip(WizardSteps::KEYS);

                return ($order[$a['key']] ?? 99) <=> ($order[$b['key']] ?? 99);
            });
            $out['steps'] = $steps;
        }

        return $out;
    }

    private function dropSecretFiles(string $jobId): void
    {
        $dir = $this->paths->root() . '/' . $jobId;
        if (is_link($dir) || !is_dir($dir)) {
            return;
        }
        foreach (['staging.sqlite', 'upload.bin'] as $name) {
            $path = $dir . '/' . $name;
            if (is_link($path) || is_file($path)) {
                @unlink($path);
            }
        }
    }

    /** @return array<string, mixed>|null */
    private function decode(mixed $raw): ?array
    {
        if (!is_string($raw) || $raw === '') {
            return is_array($raw) ? $raw : null;
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : null;
    }
}
