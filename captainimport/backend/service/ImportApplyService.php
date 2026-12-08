<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Service;

use CaptainPbx\CaptainCore\Database\Audit\AuditEvent;
use CaptainPbx\CaptainCore\Database\Audit\AuditHook;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\TableKind;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Http\ConflictException;
use CaptainPbx\CaptainCore\Http\NotFoundException;
use CaptainPbx\CaptainCore\Importing\ImportIssue;
use CaptainPbx\CaptainCore\Importing\ImportMode;
use CaptainPbx\CaptainCore\Importing\ImportOutcome;
use CaptainPbx\CaptainCore\Importing\ImportRefs;
use CaptainPbx\CaptainCore\Importing\ImportTarget;
use CaptainPbx\CaptainCore\Importing\ImportTargetRegistry;
use CaptainPbx\CaptainCore\Jobs\JobQueue;
use CaptainPbx\CaptainCore\Jobs\JobRepository;
use CaptainPbx\CaptainCore\Jobs\JobTypeCatalog;
use CaptainPbx\CaptainCore\Notification\NotificationCenter;
use CaptainPbx\CaptainCore\Notification\NotificationSeverity;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;
use CaptainPbx\Modules\Users\Rbac\RoleCatalog;
use Throwable;

final class ImportApplyService
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly CurrentTenant $current,
        private readonly ImportTargetRegistry $targets,
        private readonly ImportItemSecrets $secrets,
        private readonly ImportDecisionService $decisions,
        private readonly ImportWorkerAuth $auth,
        private readonly JobTypeCatalog $types,
        private readonly JobRepository $jobRepo,
        private readonly JobQueue $queue,
        private readonly AuditHook $audit,
        private readonly NotificationCenter $notifications,
        private readonly TenantLookup $tenantLookup,
    ) {
    }

    /**
     * @return array{blockers: int, items: list<array<string, mixed>>}
     */
    public function validateStep(string $jobId, string $stepKey): array
    {
        $ctx = $this->current->requireTenant();
        $job = $this->factory->tenant('captainimport_jobs', $ctx)->find($jobId);
        if ($job === null) {
            throw new NotFoundException('Import job not found');
        }
        $ctx = TenantContext::forTenant((string) ($job['tenant_id'] ?? $ctx->tenantId()));
        $refs = $this->refsFromLedger($ctx, $jobId, $stepKey);
        foreach ($this->includedItems($ctx, $jobId, $stepKey) as $row) {
            if ($refs->get((string) $row['natural_key']) === null) {
                $refs->put((string) $row['natural_key'], 'pending');
            }
            if ($refs->get((string) $row['source_key']) === null) {
                $refs->put((string) $row['source_key'], 'pending');
            }
        }
        $blockers = 0;
        $out = [];
        $seenEmails = [];
        foreach ($this->includedItems($ctx, $jobId, $stepKey) as $row) {
            $record = $this->record($row);
            $target = $this->targets->get((string) $row['kind']);
            $issues = [];
            if ($target !== null) {
                $issues = $target->validate($ctx, $record, $refs);
            }
            if ($stepKey === 'people' && (string) $row['kind'] === 'person') {
                $email = strtolower(trim((string) ($record['email'] ?? '')));
                if ($email !== '' && empty($record['drop_email'])) {
                    if (isset($seenEmails[$email])) {
                        $issues[] = new ImportIssue(
                            ImportIssue::BLOCKER,
                            'email_duplicate_in_import',
                            'email',
                            [],
                            ['choices' => ['drop_email', 'change_email']],
                        );
                    } else {
                        $seenEmails[$email] = true;
                    }
                }
            }
            $merged = $this->mergeIssues($this->decodeList($row['issues_json'] ?? null), $issues);
            foreach ($merged as $issue) {
                if (($issue['severity'] ?? '') === ImportIssue::BLOCKER) {
                    $blockers++;
                }
            }
            $status = (string) $row['status'];
            if ($this->arrayHasBlocker($merged) && in_array($status, ['new', 'blocked', ''], true)) {
                $status = 'blocked';
            } elseif (!$this->arrayHasBlocker($merged) && $status === 'blocked') {
                $status = 'new';
            }
            $this->factory->tenant('captainimport_items', $ctx)->update((string) $row['id'], [
                'issues_json' => json_encode($merged, JSON_THROW_ON_ERROR),
                'status' => $status,
            ]);
            $out[] = [
                'id' => $row['id'],
                'source_key' => $row['source_key'],
                'kind' => $row['kind'],
                'issues' => $merged,
            ];
        }
        $stepIssues = $this->seatIssues($ctx, $jobId, $stepKey);
        foreach ($stepIssues as $issue) {
            if ($issue->severity === ImportIssue::BLOCKER) {
                $blockers++;
            }
        }
        $this->storeStepIssues($ctx, $jobId, $stepKey, $stepIssues);

        return [
            'blockers' => $blockers,
            'items' => $out,
            'step_issues' => array_map(static fn (ImportIssue $i): array => $i->toArray(), $stepIssues),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function enqueue(string $jobId, string $stepKey, string $typeId = 'captainimport.apply_step'): array
    {
        $ctx = $this->current->requireTenant();
        $job = $this->factory->tenant('captainimport_jobs', $ctx)->find($jobId);
        if ($job === null) {
            throw new NotFoundException('Import job not found');
        }
        if ($this->jobApplying($ctx, $jobId)) {
            throw new ConflictException('An apply is already running for this import');
        }
        $type = $this->types->get($typeId);
        if ($type === null) {
            throw new \RuntimeException('apply_job_missing');
        }
        $scope = $ctx->tenantId() . ':' . $jobId . ':' . $stepKey;
        $schedule = $this->jobRepo->ensureSchedule($type, $scope);
        $run = $this->jobRepo->createRun($schedule);
        $this->queue->push([
            'run_id' => (string) $run['id'],
            'schedule_id' => (string) $schedule['id'],
            'type_id' => $type->id,
            'scope_key' => $scope,
            'timeout_seconds' => $type->timeoutSeconds,
        ]);
        foreach ($this->factory->tenant('captainimport_steps', $ctx)->where(['job_id' => $jobId, 'step_key' => $stepKey]) as $step) {
            $this->factory->tenant('captainimport_steps', $ctx)->update((string) $step['id'], [
                'status' => 'queued',
            ]);
        }

        return ['run_id' => (string) $run['id']];
    }

    public function apply(string $scopeKey): string
    {
        $parts = explode(':', $scopeKey, 3);
        if (count($parts) < 3) {
            return 'noop';
        }
        $ctx = $this->auth->bindApproved(TenantContext::forTenant($parts[0]), $parts[1], $parts[2]);
        $jobId = $parts[1];
        $stepKey = $parts[2];
        if ($this->otherStepRunning($ctx, $jobId, $stepKey)) {
            throw new ConflictException('An apply is already running for this import');
        }
        $items = $this->includedItems($ctx, $jobId, $stepKey);
        $this->markStep($ctx, $jobId, $stepKey, 'running', 0, count($items));
        $refs = $this->refsFromLedger($ctx, $jobId, $stepKey);
        $errors = 0;
        $touched = [];
        $byKind = [];
        foreach ($items as $row) {
            $byKind[(string) $row['kind']][] = $row;
        }
        try {
            foreach ($this->targets->ordered() as $target) {
                $kind = $target->kind();
                if (!isset($byKind[$kind])) {
                    continue;
                }
                usort($byKind[$kind], static fn (array $a, array $b): int => strcmp((string) $a['order_key'], (string) $b['order_key']));
                foreach ($byKind[$kind] as $row) {
                    $touched[$kind] = $target;
                    try {
                        if (!$this->applyItem($ctx, $jobId, $stepKey, $row, $target, $refs)) {
                            $errors++;
                        }
                    } catch (Throwable $e) {
                        $errors++;
                        $this->factory->tenant('captainimport_items', $ctx)->update((string) $row['id'], [
                            'status' => 'failed',
                            'issues_json' => json_encode($this->issuesFromThrowable($e), JSON_THROW_ON_ERROR),
                        ]);
                    }
                    $this->bumpProgress($ctx, $jobId, $stepKey);
                }
            }
            foreach ($touched as $target) {
                $target->finish($ctx);
            }
            $status = $errors > 0 ? 'done_with_errors' : 'done';
            $this->markStep($ctx, $jobId, $stepKey, $status, count($items), count($items), $errors > 0 ? 'apply_failed' : null);
            if ($status === 'done') {
                $next = WizardSteps::after($stepKey);
                if ($next !== null) {
                    $this->factory->tenant('captainimport_jobs', $ctx)->update($jobId, [
                        'current_step' => $next,
                    ]);
                }
            }
            $this->audit->record(new AuditEvent(
                'import.apply.' . $stepKey,
                'captainimport_steps',
                TableKind::TENANT,
                $jobId,
                $ctx->tenantId(),
                null,
                ['step' => $stepKey, 'status' => $status, 'errors' => $errors],
            ));
            $this->notifications->publish(
                $errors > 0 ? 'Import step finished with errors' : 'Import step finished',
                $errors > 0
                    ? 'A step finished with some rows that need attention. Open Captain Import to retry or undo.'
                    : 'A step finished. Open Captain Import to review the report.',
                $errors > 0 ? NotificationSeverity::Warning : NotificationSeverity::Info,
                'captainimport',
                null,
                $ctx->tenantId(),
                'captainimport',
                'captainimport:apply:' . $jobId . ':' . $stepKey,
                false,
                null,
                ['href' => '/captain-import?job=' . $jobId],
            );

            return $status . '=' . (string) count($items);
        } catch (Throwable $e) {
            $this->markStep($ctx, $jobId, $stepKey, 'failed', 0, count($items), $e->getMessage());
            $this->notifications->publish(
                'Import step failed',
                'A step could not finish. Open Captain Import to see the error.',
                NotificationSeverity::Warning,
                'captainimport',
                null,
                $ctx->tenantId(),
                'captainimport',
                'captainimport:apply:' . $jobId . ':' . $stepKey,
                false,
                null,
                ['href' => '/captain-import?job=' . $jobId],
            );
            throw $e;
        }
    }

    /**
     * @param array<string, mixed> $row
     */
    private function applyItem(TenantContext $ctx, string $jobId, string $stepKey, array $row, ImportTarget $target, ImportRefs $refs): bool
    {
        $record = $this->record($row);
        $decisions = $this->decisions->all($jobId);
        $decision = $decisions[(string) $row['source_key']] ?? [];
        $mode = $this->decisions->mode($decision);
        $hash = (string) ($row['payload_hash'] ?? '');
        foreach ($this->factory->tenant('captainimport_ledger', $ctx)->where([
            'job_id' => $jobId,
            'step_key' => $stepKey,
            'source_key' => (string) $row['source_key'],
        ]) as $ledger) {
            if ($hash !== '' && (string) ($ledger['payload_hash'] ?? '') === $hash) {
                $id = (string) ($ledger['captain_id'] ?? '');
                if ($id !== '') {
                    $refs->put((string) $row['natural_key'], $id);
                }
                $this->factory->tenant('captainimport_items', $ctx)->update((string) $row['id'], ['status' => 'done']);

                return true;
            }
        }
        if ($mode === ImportMode::Skip) {
            $this->factory->tenant('captainimport_items', $ctx)->update((string) $row['id'], ['status' => 'skipped']);

            return true;
        }
        if ($this->markWaitingOnPerson($ctx, $row, $record, $refs)) {
            return false;
        }
        $existing = $target->findExisting($ctx, $target->naturalKey($record));
        $snapshot = [];
        if ($existing !== null) {
            $snapshot = $target->snapshot($ctx, $existing->id);
        }
        $outcome = $target->upsert($ctx, $record, $mode, $refs);
        if ($outcome->id !== '') {
            $refs->put((string) $row['natural_key'], $outcome->id);
        }
        $this->factory->tenant('captainimport_ledger', $ctx)->insert([
            'job_id' => $jobId,
            'step_key' => $stepKey,
            'kind' => (string) $row['kind'],
            'source_key' => (string) $row['source_key'],
            'captain_id' => $outcome->id,
            'action' => $outcome->action,
            'snapshot_enc' => $snapshot !== [] ? $this->secrets->encrypt($snapshot) : null,
            'payload_hash' => $hash !== '' ? $hash : null,
        ]);
        $status = $outcome->action === ImportOutcome::SKIPPED ? 'skipped' : 'done';
        $this->factory->tenant('captainimport_items', $ctx)->update((string) $row['id'], ['status' => $status]);

        return true;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function record(array $row): array
    {
        $payload = $this->secrets->decrypt(isset($row['payload_enc']) ? (string) $row['payload_enc'] : null);
        $jobId = (string) ($row['job_id'] ?? '');
        $decision = $this->decisions->all($jobId)[(string) ($row['source_key'] ?? '')] ?? [];
        if (($decision['number'] ?? '') !== '' && ($row['kind'] ?? '') === 'extension') {
            $payload['number'] = (string) $decision['number'];
        }
        if (!empty($decision['person_ref']) && ($row['kind'] ?? '') === 'person_extension_link') {
            $payload['person_ref'] = (string) $decision['person_ref'];
        }
        if (!empty($decision['tenant_admin']) && in_array((string) ($row['kind'] ?? ''), ['person', 'person_role'], true)) {
            $payload['role'] = RoleCatalog::TENANT_ADMIN;
        }
        if (($row['kind'] ?? '') === 'person') {
            if (array_key_exists('drop_email', $decision)) {
                $payload['drop_email'] = (bool) $decision['drop_email'];
            }
            if (($decision['email'] ?? '') !== '') {
                $payload['email'] = (string) $decision['email'];
            }
            if (($decision['username'] ?? '') !== '') {
                $payload['username'] = (string) $decision['username'];
            }
            if (($decision['link_login'] ?? '') !== '') {
                $payload['link_login'] = (string) $decision['link_login'];
            }
        }
        if (($decision['owner_ref'] ?? '') !== '') {
            $payload['owner_ref'] = (string) $decision['owner_ref'];
        }
        unset($payload['not_in_backup']);

        return $payload;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function includedItems(TenantContext $ctx, string $jobId, string $stepKey): array
    {
        $decisions = $this->decisions->all($jobId);
        $out = [];
        foreach ($this->factory->tenant('captainimport_items', $ctx)->where(['job_id' => $jobId, 'step_key' => $stepKey]) as $row) {
            if ($this->decisions->included($row, $decisions[(string) $row['source_key']] ?? [])) {
                $out[] = $row;
            }
        }

        return $out;
    }

    private function refsFromLedger(TenantContext $ctx, string $jobId, string $exceptStep): ImportRefs
    {
        $refs = new ImportRefs();
        $bySource = [];
        foreach ($this->factory->tenant('captainimport_ledger', $ctx)->where(['job_id' => $jobId]) as $row) {
            if ((string) $row['step_key'] === $exceptStep) {
                continue;
            }
            $id = (string) ($row['captain_id'] ?? '');
            if ($id !== '') {
                $bySource[(string) $row['source_key']] = $id;
            }
        }
        foreach ($this->factory->tenant('captainimport_items', $ctx)->where(['job_id' => $jobId]) as $item) {
            if ((string) $item['step_key'] === $exceptStep) {
                continue;
            }
            $id = $bySource[(string) $item['source_key']] ?? '';
            if ($id !== '') {
                $refs->put((string) $item['natural_key'], $id);
                $refs->put((string) $item['source_key'], $id);
            }
        }

        return $refs;
    }

    private function jobApplying(TenantContext $ctx, string $jobId): bool
    {
        foreach ($this->factory->tenant('captainimport_steps', $ctx)->where(['job_id' => $jobId]) as $step) {
            if ($this->isApplyLock((string) $step['step_key'], (string) $step['status'])) {
                return true;
            }
        }

        return false;
    }

    private function otherStepRunning(TenantContext $ctx, string $jobId, string $stepKey): bool
    {
        foreach ($this->factory->tenant('captainimport_steps', $ctx)->where(['job_id' => $jobId]) as $step) {
            if ((string) $step['step_key'] === $stepKey) {
                continue;
            }
            if ($this->isApplyLock((string) $step['step_key'], (string) $step['status'])) {
                return true;
            }
        }

        return false;
    }

    private function isApplyLock(string $stepKey, string $status): bool
    {
        if (in_array($stepKey, ['start', 'source', 'found', 'stage'], true)) {
            return false;
        }
        if (in_array($status, ['running', 'undoing'], true)) {
            return true;
        }

        return $status === 'queued';
    }

    private function markStep(TenantContext $ctx, string $jobId, string $key, string $status, int $done, int $total, ?string $error = null): void
    {
        foreach ($this->factory->tenant('captainimport_steps', $ctx)->where(['job_id' => $jobId, 'step_key' => $key]) as $step) {
            $this->factory->tenant('captainimport_steps', $ctx)->update((string) $step['id'], [
                'status' => $status,
                'progress_done' => $done,
                'progress_total' => $total,
                'started_at' => $step['started_at'] ?? date('Y-m-d H:i:s'),
                'finished_at' => in_array($status, ['done', 'done_with_errors', 'failed'], true) ? date('Y-m-d H:i:s') : null,
                'error' => $error,
            ]);
        }
    }

    private function bumpProgress(TenantContext $ctx, string $jobId, string $key): void
    {
        foreach ($this->factory->tenant('captainimport_steps', $ctx)->where(['job_id' => $jobId, 'step_key' => $key]) as $step) {
            $this->factory->tenant('captainimport_steps', $ctx)->update((string) $step['id'], [
                'progress_done' => (int) ($step['progress_done'] ?? 0) + 1,
            ]);
        }
    }

    /**
     * @param list<ImportIssue> $issues
     */
    private function hasBlocker(array $issues): bool
    {
        foreach ($issues as $issue) {
            if ($issue->severity === ImportIssue::BLOCKER) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<array<string, mixed>> $issues
     */
    private function arrayHasBlocker(array $issues): bool
    {
        foreach ($issues as $issue) {
            if (($issue['severity'] ?? '') === ImportIssue::BLOCKER) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<array<string, mixed>> $previous
     * @param list<ImportIssue> $next
     * @return list<array<string, mixed>>
     */
    private function mergeIssues(array $previous, array $next): array
    {
        $replace = [];
        foreach ($next as $issue) {
            $replace[$issue->code . "\0" . (string) $issue->field] = true;
        }
        $out = [];
        foreach ($previous as $issue) {
            $code = (string) ($issue['code'] ?? '');
            $field = (string) ($issue['field'] ?? '');
            if (isset($replace[$code . "\0" . $field])) {
                continue;
            }
            if (in_array($code, ['email_taken', 'email_duplicate_in_import', 'login_taken', 'seat_limit', 'apply_failed', 'waiting_on_person', 'taken', 'link_login_missing'], true)) {
                continue;
            }
            $out[] = $issue;
        }
        foreach ($next as $issue) {
            $out[] = $issue->toArray();
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    private function decodeList(mixed $raw): array
    {
        if (is_array($raw)) {
            return $raw;
        }
        if (!is_string($raw) || $raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @return list<ImportIssue>
     */
    private function seatIssues(TenantContext $ctx, string $jobId, string $stepKey): array
    {
        $license = $this->tenantLookup->license($ctx->tenantId());
        $included = $this->includedItems($ctx, $jobId, $stepKey);
        $issues = [];
        $newUsers = $this->newCount($ctx, $included, 'person');
        $usedUsers = count($this->factory->tenant('users_user_tenants', $ctx)->all());
        $neededUsers = $usedUsers + $newUsers;
        if ($neededUsers > (int) $license['max_users']) {
            $issues[] = new ImportIssue(ImportIssue::BLOCKER, 'seat_limit', 'users', [
                'kind' => 'users',
                'needed' => $neededUsers,
                'allowed' => (int) $license['max_users'],
            ]);
        }
        $newExt = $this->newCount($ctx, $included, 'extension');
        $usedExt = count($this->factory->tenant('extensions_extensions', $ctx)->all());
        $neededExt = $usedExt + $newExt;
        if ($neededExt > (int) $license['max_extensions']) {
            $issues[] = new ImportIssue(ImportIssue::BLOCKER, 'seat_limit', 'extensions', [
                'kind' => 'extensions',
                'needed' => $neededExt,
                'allowed' => (int) $license['max_extensions'],
            ]);
        }
        $newDev = $this->newCount($ctx, $included, 'device');
        $usedDev = count($this->factory->tenant('devices_devices', $ctx)->all());
        $neededDev = $usedDev + $newDev;
        if ($neededDev > (int) $license['max_devices']) {
            $issues[] = new ImportIssue(ImportIssue::BLOCKER, 'seat_limit', 'devices', [
                'kind' => 'devices',
                'needed' => $neededDev,
                'allowed' => (int) $license['max_devices'],
            ]);
        }

        return $issues;
    }

    /**
     * @param list<array<string, mixed>> $included
     */
    private function newCount(TenantContext $ctx, array $included, string $kind): int
    {
        $n = 0;
        $target = $this->targets->get($kind);
        foreach ($included as $row) {
            if ((string) $row['kind'] !== $kind) {
                continue;
            }
            $decision = $this->decisions->all((string) ($row['job_id'] ?? ''))[(string) $row['source_key']] ?? [];
            if ($this->decisions->mode($decision) === ImportMode::Skip) {
                continue;
            }
            if ($kind === 'person' && ($decision['link_login'] ?? '') !== '') {
                continue;
            }
            $record = $this->record($row);
            if ($target !== null && $target->findExisting($ctx, $target->naturalKey($record)) !== null) {
                continue;
            }
            $n++;
        }

        return $n;
    }

    /**
     * @param list<ImportIssue> $issues
     */
    private function storeStepIssues(TenantContext $ctx, string $jobId, string $stepKey, array $issues): void
    {
        foreach ($this->factory->tenant('captainimport_steps', $ctx)->where(['job_id' => $jobId, 'step_key' => $stepKey]) as $step) {
            $counts = $this->decodeList($step['counts_json'] ?? null);
            $counts['step_issues'] = array_map(static fn (ImportIssue $i): array => $i->toArray(), $issues);
            $this->factory->tenant('captainimport_steps', $ctx)->update((string) $step['id'], [
                'counts_json' => json_encode($counts, JSON_THROW_ON_ERROR),
            ]);
        }
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $record
     */
    private function markWaitingOnPerson(TenantContext $ctx, array $row, array $record, ImportRefs $refs): bool
    {
        $kind = (string) ($row['kind'] ?? '');
        if (!in_array($kind, ['person_role', 'person_extension_link'], true)) {
            return false;
        }
        $ref = trim((string) ($record['person_ref'] ?? ''));
        if ($ref === '') {
            return false;
        }
        if ($refs->get($ref) !== null) {
            return false;
        }
        $this->factory->tenant('captainimport_items', $ctx)->update((string) $row['id'], [
            'status' => 'failed',
            'issues_json' => json_encode([[
                'severity' => ImportIssue::BLOCKER,
                'code' => 'waiting_on_person',
                'field' => 'person_ref',
                'message_params' => ['person' => $ref],
            ]], JSON_THROW_ON_ERROR),
        ]);

        return true;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function issuesFromThrowable(Throwable $e): array
    {
        if ($e instanceof ValidationException) {
            $out = [];
            foreach ($e->errors() as $field => $codes) {
                foreach ($codes as $code) {
                    $shown = $code === 'unique' ? 'taken' : $code;
                    $out[] = [
                        'severity' => ImportIssue::BLOCKER,
                        'code' => $shown,
                        'field' => $field,
                        'message_params' => [
                            'field' => $field,
                            'code' => $shown,
                            'detail' => $field . ': ' . $shown,
                            'reason' => $field . ': ' . $shown,
                        ],
                    ];
                }
            }
            if ($out !== []) {
                return $out;
            }
        }

        return [[
            'severity' => ImportIssue::BLOCKER,
            'code' => 'apply_failed',
            'message_params' => ['reason' => $e->getMessage()],
        ]];
    }
}
