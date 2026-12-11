<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Service;

use CaptainPbx\CaptainCore\Database\Audit\AuditEvent;
use CaptainPbx\CaptainCore\Database\Audit\AuditHook;
use CaptainPbx\CaptainCore\Database\Exception\DatabaseException;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\TableKind;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Http\ConflictException;
use CaptainPbx\CaptainCore\Http\NotFoundException;
use CaptainPbx\CaptainCore\Importing\ImportIssue;
use CaptainPbx\CaptainCore\Importing\ImportOutcome;
use CaptainPbx\CaptainCore\Importing\ImportTargetRegistry;
use CaptainPbx\CaptainCore\Notification\NotificationCenter;
use CaptainPbx\CaptainCore\Notification\NotificationSeverity;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;

final class ImportUndoService
{
    use ClaimsStep;

    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly CurrentTenant $current,
        private readonly ImportTargetRegistry $targets,
        private readonly ImportItemSecrets $secrets,
        private readonly ImportWorkerAuth $auth,
        private readonly AuditHook $audit,
        private readonly NotificationCenter $notifications,
        private readonly CallHistoryCopy $calls,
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
        $jobId = $parts[1];
        $stepKey = $parts[2];
        $ctx = TenantContext::forTenant($parts[0]);
        if (!$this->claimStep($ctx, $jobId, $stepKey)) {
            return 'noop';
        }
        if ($stepKey === 'history') {
            // Copied calls are not in the ledger one by one; they carry the import job and go in one delete.
            $this->calls->undo($ctx, $jobId);
            foreach ($this->factory->tenant('captainimport_steps', $ctx)->where(['job_id' => $jobId, 'step_key' => 'history']) as $step) {
                $counts = json_decode((string) ($step['counts_json'] ?? ''), true);
                $counts = is_array($counts) ? $counts : [];
                unset($counts['calls']);
                $this->factory->tenant('captainimport_steps', $ctx)->update((string) $step['id'], [
                    'counts_json' => json_encode($counts, JSON_THROW_ON_ERROR),
                ]);
            }
        }
        $rows = $this->factory->tenant('captainimport_ledger', $ctx)->where(['job_id' => $jobId, 'step_key' => $stepKey]);
        if ($rows === []) {
            $this->resetStep($ctx, $jobId, $stepKey);

            return 'undone';
        }
        $ctx = $this->auth->bindApproved($ctx, $jobId, $stepKey);
        $this->guard($ctx, $jobId, $stepKey);
        foreach ($this->factory->tenant('captainimport_steps', $ctx)->where(['job_id' => $jobId, 'step_key' => $stepKey]) as $step) {
            $this->factory->tenant('captainimport_steps', $ctx)->update((string) $step['id'], [
                'status' => 'undoing',
            ]);
        }
        $rows = array_reverse($rows);
        $touched = [];
        $reopen = [];
        $kept = [];
        foreach ($rows as $row) {
            $kind = (string) $row['kind'];
            $source = (string) ($row['source_key'] ?? '');
            $target = $this->targets->get($kind);
            if ($target === null) {
                $kept[$source] = true;
                $this->noteMissingTarget($ctx, $jobId, $stepKey, $source, $kind);
                continue;
            }
            $touched[$kind] = $target;
            $id = (string) ($row['captain_id'] ?? '');
            if ($id === '') {
                $this->dropLedger($ctx, (string) $row['id']);
                $reopen[$source] = true;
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
            $this->dropLedger($ctx, (string) $row['id']);
            $reopen[$source] = true;
        }
        foreach ($touched as $target) {
            $target->finish($ctx);
        }
        foreach ($this->factory->tenant('captainimport_items', $ctx)->where(['job_id' => $jobId, 'step_key' => $stepKey]) as $item) {
            $source = (string) ($item['source_key'] ?? '');
            if (isset($kept[$source]) || ($kept !== [] && !isset($reopen[$source]))) {
                continue;
            }
            if ((string) $item['status'] === 'done' || (string) $item['status'] === 'failed' || (string) $item['status'] === 'skipped') {
                $this->factory->tenant('captainimport_items', $ctx)->update((string) $item['id'], [
                    'status' => (string) $item['status'] === 'skipped' ? 'skip' : 'new',
                ]);
            }
        }
        if ($kept !== []) {
            $this->markStep($ctx, $jobId, $stepKey, 'done_with_errors', 'undo_target_missing');
            if ($reopen !== []) {
                $this->markApplyPending($ctx, $jobId);
            }

            return 'done_with_errors';
        }
        $this->resetStep($ctx, $jobId, $stepKey);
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
            'Rows from this step were removed or restored. Run Sync & Apply before phones use this change.',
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

        $this->markApplyPending($ctx, $jobId);

        return 'undone';
    }

    public function undoAll(string $scopeKey): string
    {
        $parts = explode(':', $scopeKey, 2);
        if (count($parts) < 2 || $parts[0] === '' || $parts[1] === '') {
            return 'noop';
        }
        $ctx = TenantContext::forTenant($parts[0]);
        $jobId = $parts[1];
        $pending = [];
        foreach ($this->factory->tenant('captainimport_steps', $ctx)->where(['job_id' => $jobId]) as $step) {
            if (in_array((string) $step['status'], ['done', 'done_with_errors', 'undoing', 'queued'], true)) {
                $pending[(string) $step['step_key']] = true;
            }
        }
        $n = 0;
        foreach (array_reverse(WizardSteps::KEYS) as $stepKey) {
            if (empty($pending[$stepKey])) {
                continue;
            }
            $this->undo($parts[0] . ':' . $jobId . ':' . $stepKey);
            $n++;
        }

        return 'undone=' . $n;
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

    private function markStep(TenantContext $ctx, string $jobId, string $stepKey, string $status, ?string $error): void
    {
        foreach ($this->factory->tenant('captainimport_steps', $ctx)->where(['job_id' => $jobId, 'step_key' => $stepKey]) as $step) {
            $this->factory->tenant('captainimport_steps', $ctx)->update((string) $step['id'], [
                'status' => $status,
                'error' => $error,
                'approved_by' => null,
                'approved_at' => null,
            ]);
        }
    }

    private function noteMissingTarget(TenantContext $ctx, string $jobId, string $stepKey, string $sourceKey, string $kind): void
    {
        $issue = (new ImportIssue(ImportIssue::BLOCKER, 'undo_target_missing', 'kind', ['kind' => $kind]))->toArray();
        foreach ($this->factory->tenant('captainimport_items', $ctx)->where(['job_id' => $jobId, 'step_key' => $stepKey, 'source_key' => $sourceKey]) as $item) {
            $issues = $this->issueList($item['issues_json'] ?? null);
            $have = false;
            foreach ($issues as $existing) {
                if (is_array($existing) && ($existing['code'] ?? '') === 'undo_target_missing') {
                    $have = true;
                }
            }
            if (!$have) {
                $issues[] = $issue;
            }
            $this->factory->tenant('captainimport_items', $ctx)->update((string) $item['id'], [
                'issues_json' => json_encode($issues, JSON_THROW_ON_ERROR),
            ]);
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function issueList(mixed $raw): array
    {
        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($raw)) {
            return [];
        }
        $issues = [];
        foreach ($raw as $issue) {
            if (is_array($issue)) {
                $issues[] = $issue;
            }
        }

        return $issues;
    }

    private function resetStep(TenantContext $ctx, string $jobId, string $stepKey): void
    {
        foreach ($this->factory->tenant('captainimport_steps', $ctx)->where(['job_id' => $jobId, 'step_key' => $stepKey]) as $step) {
            $this->factory->tenant('captainimport_steps', $ctx)->update((string) $step['id'], [
                'status' => 'review',
                'progress_done' => 0,
                'finished_at' => null,
                'error' => null,
                'approved_by' => null,
                'approved_at' => null,
            ]);
        }
    }

    private function dropLedger(TenantContext $ctx, string $id): void
    {
        try {
            $this->factory->tenant('captainimport_ledger', $ctx)->delete($id);
        } catch (DatabaseException $e) {
            if (!str_contains($e->getMessage(), 'Row not found')) {
                throw $e;
            }
        }
    }

    private function markApplyPending(TenantContext $ctx, string $jobId): void
    {
        $job = $this->factory->tenant('captainimport_jobs', $ctx)->find($jobId);
        if ($job === null) {
            return;
        }
        $raw = $job['settings_json'] ?? null;
        $settings = [];
        if (is_array($raw)) {
            $settings = $raw;
        } elseif (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            $settings = is_array($decoded) ? $decoded : [];
        }
        $settings['apply_pending'] = true;
        $this->factory->tenant('captainimport_jobs', $ctx)->update($jobId, [
            'settings_json' => json_encode($settings, JSON_THROW_ON_ERROR),
        ]);
    }
}
