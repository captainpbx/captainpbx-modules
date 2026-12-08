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
use CaptainPbx\CaptainCore\Importing\ImportOutcome;
use CaptainPbx\CaptainCore\Importing\ImportTargetRegistry;
use CaptainPbx\CaptainCore\Notification\NotificationCenter;
use CaptainPbx\CaptainCore\Notification\NotificationSeverity;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;

final class ImportUndoService
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly CurrentTenant $current,
        private readonly ImportTargetRegistry $targets,
        private readonly ImportItemSecrets $secrets,
        private readonly ImportWorkerAuth $auth,
        private readonly AuditHook $audit,
        private readonly NotificationCenter $notifications,
    ) {
    }

    public function assertCanUndo(string $jobId, string $stepKey): void
    {
        $ctx = $this->current->requireTenant();
        $this->guard($ctx, $jobId, $stepKey);
    }

    public function undo(string $scopeKey): string
    {
        $parts = explode(':', $scopeKey, 3);
        if (count($parts) < 3) {
            return 'noop';
        }
        $ctx = $this->auth->bindApproved(TenantContext::forTenant($parts[0]), $parts[1], $parts[2]);
        $jobId = $parts[1];
        $stepKey = $parts[2];
        $this->guard($ctx, $jobId, $stepKey);
        foreach ($this->factory->tenant('captainimport_steps', $ctx)->where(['job_id' => $jobId, 'step_key' => $stepKey]) as $step) {
            $this->factory->tenant('captainimport_steps', $ctx)->update((string) $step['id'], [
                'status' => 'undoing',
            ]);
        }
        $rows = $this->factory->tenant('captainimport_ledger', $ctx)->where(['job_id' => $jobId, 'step_key' => $stepKey]);
        $rows = array_reverse($rows);
        $touched = [];
        foreach ($rows as $row) {
            $target = $this->targets->get((string) $row['kind']);
            if ($target === null) {
                continue;
            }
            $touched[(string) $row['kind']] = $target;
            $id = (string) ($row['captain_id'] ?? '');
            if ($id === '') {
                continue;
            }
            $action = (string) ($row['action'] ?? '');
            if ($action === ImportOutcome::CREATED) {
                $target->remove($ctx, $id);
            } elseif ($action === ImportOutcome::UPDATED) {
                $snap = $this->secrets->decrypt(isset($row['snapshot_enc']) ? (string) $row['snapshot_enc'] : null);
                if ($snap !== []) {
                    $target->restore($ctx, $id, $snap);
                }
            }
            $this->factory->tenant('captainimport_ledger', $ctx)->delete((string) $row['id']);
        }
        foreach ($touched as $target) {
            $target->finish($ctx);
        }
        foreach ($this->factory->tenant('captainimport_items', $ctx)->where(['job_id' => $jobId, 'step_key' => $stepKey]) as $item) {
            if ((string) $item['status'] === 'done' || (string) $item['status'] === 'failed' || (string) $item['status'] === 'skipped') {
                $this->factory->tenant('captainimport_items', $ctx)->update((string) $item['id'], [
                    'status' => (string) $item['status'] === 'skipped' ? 'skip' : 'new',
                ]);
            }
        }
        foreach ($this->factory->tenant('captainimport_steps', $ctx)->where(['job_id' => $jobId, 'step_key' => $stepKey]) as $step) {
            $this->factory->tenant('captainimport_steps', $ctx)->update((string) $step['id'], [
                'status' => 'review',
                'progress_done' => 0,
                'finished_at' => null,
                'error' => null,
            ]);
        }
        $this->audit->record(new AuditEvent(
            'import.undo.' . $stepKey,
            'captainimport_steps',
            TableKind::TENANT,
            $jobId,
            $ctx->tenantId(),
            null,
            ['step' => $stepKey],
        ));
        $this->notifications->publish(
            'Import step undone',
            'Rows from this step were removed or restored. Open Captain Import to review.',
            NotificationSeverity::Info,
            'captainimport',
            null,
            $ctx->tenantId(),
            'captainimport',
            'captainimport:undo:' . $jobId . ':' . $stepKey,
            false,
            null,
            ['href' => '/captain-import?job=' . $jobId],
        );

        return 'undone';
    }

    private function guard(TenantContext $ctx, string $jobId, string $stepKey): void
    {
        $job = $this->factory->tenant('captainimport_jobs', $ctx)->find($jobId);
        if ($job === null) {
            throw new NotFoundException('Import job not found');
        }
        $needs = WizardSteps::needs();
        $done = [];
        foreach ($this->factory->tenant('captainimport_steps', $ctx)->where(['job_id' => $jobId]) as $step) {
            if (in_array((string) $step['status'], ['done', 'done_with_errors'], true)) {
                $done[(string) $step['step_key']] = true;
            }
        }
        foreach ($needs as $later => $deps) {
            if ($later === $stepKey || empty($done[$later])) {
                continue;
            }
            if (in_array($stepKey, $deps, true)) {
                throw new ConflictException('Undo a later step first');
            }
        }
    }
}
