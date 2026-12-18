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
use CaptainPbx\CaptainCore\Importing\Rehearsal;
use CaptainPbx\CaptainCore\Jobs\JobQueue;
use CaptainPbx\CaptainCore\Jobs\JobRepository;
use CaptainPbx\CaptainCore\Jobs\JobTypeCatalog;
use CaptainPbx\CaptainCore\Notification\NotificationCenter;
use CaptainPbx\CaptainCore\Notification\NotificationSeverity;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;
use CaptainPbx\Modules\CaptainImport\Ingest\ImportPaths;
use CaptainPbx\Modules\CaptainImport\Map\HistoryDisk;
use CaptainPbx\Modules\CaptainImport\Map\HistoryRetention;
use Throwable;

final class ImportApplyService
{
    use ClaimsStep;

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
        private readonly ImportPaths $paths,
        private readonly CallHistoryCopy $calls,
        private readonly Rehearsal $rehearsal,
    ) {
    }

    /** Which call each recording belongs to, while the history step is being written. @var array<string, string> */
    private array $recordingLinks = [];

    /** @var array{job: string, rows: array<string, array<string, mixed>>}|null */
    private ?array $decisionCopy = null;

    /**
     * Write every saved step, in order. Returns false when there is nothing left to write.
     */
    public function beginCommit(string $jobId): bool
    {
        $ctx = $this->current->requireTenant();
        $job = $this->factory->tenant('captainimport_jobs', $ctx)->find($jobId);
        if ($job === null) {
            throw new NotFoundException('Import job not found');
        }
        $settings = $this->settings($job);
        $settings['commit'] = true;
        $this->factory->tenant('captainimport_jobs', $ctx)->update($jobId, [
            'settings_json' => json_encode($settings, JSON_THROW_ON_ERROR),
        ]);
        $next = $this->nextSaved($ctx, $jobId);
        if ($next === null) {
            return false;
        }
        $this->enqueue($jobId, $next);

        return true;
    }

    /**
     * @return array{blockers: int, items: list<array<string, mixed>>}
     */
    public function validateStep(string $jobId, string $stepKey): array
    {
        return $this->withDecisions($jobId, fn (): array => $this->validateRows($jobId, $stepKey));
    }

    /**
     * @return array{blockers: int, items: list<array<string, mixed>>}
     */
    private function validateRows(string $jobId, string $stepKey): array
    {
        $ctx = $this->current->requireTenant();
        $job = $this->factory->tenant('captainimport_jobs', $ctx)->find($jobId);
        if ($job === null) {
            throw new NotFoundException('Import job not found');
        }
        $ctx = TenantContext::forTenant((string) ($job['tenant_id'] ?? $ctx->tenantId()));
        if ($stepKey === 'contacts') {
            $this->inheritBookOwners($ctx, $jobId);
        }
        $refs = $this->refsFromLedger($ctx, $jobId, '');
        $this->noteSavedRefs($ctx, $jobId, $stepKey, $refs);
        foreach ($this->openItems($ctx, $jobId, $stepKey) as $row) {
            if ($refs->get((string) $row['natural_key']) === null) {
                $refs->put((string) $row['natural_key'], 'pending');
            }
            if ($refs->get((string) $row['source_key']) === null) {
                $refs->put((string) $row['source_key'], 'pending');
            }
        }
        $this->blockUnresolved($ctx, $jobId, $stepKey, $refs);
        $blockers = 0;
        $out = [];
        $seenEmails = [];
        foreach ($this->openItems($ctx, $jobId, $stepKey) as $row) {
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
        foreach ($this->factory->tenant('captainimport_steps', $ctx)->where(['job_id' => $jobId, 'step_key' => $stepKey]) as $step) {
            $this->factory->tenant('captainimport_steps', $ctx)->update((string) $step['id'], [
                'status' => 'queued',
            ]);
        }
        $run = $this->jobRepo->createRun($schedule);
        $this->queue->push([
            'run_id' => (string) $run['id'],
            'schedule_id' => (string) $schedule['id'],
            'type_id' => $type->id,
            'scope_key' => $scope,
            'timeout_seconds' => $type->timeoutSeconds,
        ]);

        return ['run_id' => (string) $run['id']];
    }

    /**
     * @return array{run_id: string|null, steps: int}
     */
    public function enqueueUndoAll(string $jobId): array
    {
        $ctx = $this->current->requireTenant();
        $job = $this->factory->tenant('captainimport_jobs', $ctx)->find($jobId);
        if ($job === null) {
            throw new NotFoundException('Import job not found');
        }
        $targets = [];
        foreach ($this->factory->tenant('captainimport_steps', $ctx)->where(['job_id' => $jobId]) as $step) {
            $status = (string) $step['status'];
            if (in_array($status, ['running', 'queued'], true)) {
                throw new ConflictException('An apply is already running for this import');
            }
            if (in_array($status, ['done', 'done_with_errors', 'undoing'], true)) {
                $targets[] = $step;
            }
        }
        if ($targets === []) {
            return ['run_id' => null, 'steps' => 0];
        }
        foreach ($targets as $step) {
            $this->factory->tenant('captainimport_steps', $ctx)->update((string) $step['id'], [
                'status' => 'queued',
            ]);
        }
        $type = $this->types->get('captainimport.undo');
        if ($type === null) {
            throw new \RuntimeException('undo_job_missing');
        }
        $scope = $ctx->tenantId() . ':' . $jobId . ':*';
        $schedule = $this->jobRepo->ensureSchedule($type, $scope);
        $run = $this->jobRepo->createRun($schedule);
        $this->queue->push([
            'run_id' => (string) $run['id'],
            'schedule_id' => (string) $schedule['id'],
            'type_id' => $type->id,
            'scope_key' => $scope,
            'timeout_seconds' => $type->timeoutSeconds,
        ]);

        return ['run_id' => (string) $run['id'], 'steps' => count($targets)];
    }

    /**
     * One step of a rehearsal: the same check and the same writes as Go live. Only allowed inside a rehearsal,
     * which rolls all of it back.
     *
     * @return array{blockers: int, errors: int, rows: int}
     */
    public function rehearseStep(string $jobId, string $stepKey): array
    {
        if (!$this->rehearsal->active()) {
            throw new \LogicException('rehearsal_only');
        }
        if (WizardSteps::isHistory($stepKey)) {
            throw new \LogicException('rehearsal_skips_history');
        }
        $ctx = $this->current->requireTenant();
        $job = $this->factory->tenant('captainimport_jobs', $ctx)->find($jobId);
        if ($job === null) {
            throw new NotFoundException('Import job not found');
        }
        $ctx = TenantContext::forTenant((string) ($job['tenant_id'] ?? $ctx->tenantId()));
        if ($stepKey === 'contacts') {
            $this->inheritBookOwners($ctx, $jobId);
        }
        $check = $this->validateStep($jobId, $stepKey);
        $items = $this->includedItems($ctx, $jobId, $stepKey);
        $written = $this->writeRows($ctx, $jobId, $stepKey, $items, $this->refsFromLedger($ctx, $jobId, $stepKey));

        return ['blockers' => (int) ($check['blockers'] ?? 0), 'errors' => $written['errors'], 'rows' => count($items)];
    }

    public function apply(string $scopeKey): string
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
        $ctx = $this->auth->bindApproved($ctx, $jobId, $stepKey);
        if ($this->otherStepRunning($ctx, $jobId, $stepKey)) {
            throw new ConflictException('An apply is already running for this import');
        }
        if ($stepKey === 'contacts') {
            $this->inheritBookOwners($ctx, $jobId);
        }
        $check = $this->validateStep($jobId, $stepKey);
        if ((int) ($check['blockers'] ?? 0) > 0) {
            $this->markStep($ctx, $jobId, $stepKey, 'review', 0, (int) $check['blockers'], 'apply_blocked');

            return 'blocked=' . (string) $check['blockers'];
        }
        $items = $this->includedItems($ctx, $jobId, $stepKey);
        if (WizardSteps::isHistory($stepKey) && $this->diskLow()) {
            $this->pauseForDisk($ctx, $jobId, $stepKey, count($items));

            return 'paused=0';
        }
        $this->markStep($ctx, $jobId, $stepKey, 'running', 0, count($items));
        $refs = $this->refsFromLedger($ctx, $jobId, $stepKey);
        $this->recordingLinks = [];
        if ($stepKey === 'history') {
            // Calls first, read once from the dump in the chosen range; then recordings, each linked to its call.
            if (!$this->callsCopied($ctx, $jobId)) {
                $stats = $this->calls->copy($ctx, $jobId, $refs, function (int $kept) use ($ctx, $jobId): void {
                    $this->noteCalls($ctx, $jobId, ['copying' => $kept]);
                });
                $this->noteCalls($ctx, $jobId, ['done' => true, 'read' => $stats['read'], 'kept' => $stats['kept'], 'written' => $stats['written'], 'with_recording' => $stats['with_recording']]);
            }
            $this->recordingLinks = $this->calls->links($jobId);
        }
        try {
            $written = $this->writeRows($ctx, $jobId, $stepKey, $items, $refs);
            if ($written['paused'] !== null) {
                return 'paused=' . $written['paused'];
            }
            $errors = $written['errors'];
            $status = $errors > 0 ? 'done_with_errors' : 'done';
            $this->markStep($ctx, $jobId, $stepKey, $status, count($items), count($items), $errors > 0 ? 'apply_failed' : null);
            if ($status === 'done') {
                $fresh = $this->factory->tenant('captainimport_jobs', $ctx)->find($jobId);
                $committing = $fresh !== null && ($this->settings($fresh)['commit'] ?? false) === true;
                $next = $committing ? $this->nextSaved($ctx, $jobId) : WizardSteps::after($stepKey);
                if ($committing && $next !== null) {
                    $this->enqueue($jobId, $next);
                } elseif ($committing) {
                    $this->seal($ctx, $jobId);
                } elseif ($next !== null) {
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
     * Writes one step's rows through the targets. Go live and the rehearsal both use this, so a rehearsal tries
     * exactly what Go live will do.
     *
     * @param list<array<string, mixed>> $items
     * @return array{errors: int, paused: int|null}
     */
    private function writeRows(TenantContext $ctx, string $jobId, string $stepKey, array $items, ImportRefs $refs): array
    {
        return $this->withDecisions($jobId, fn (): array => $this->writeEachRow($ctx, $jobId, $stepKey, $items, $refs));
    }

    /**
     * @param list<array<string, mixed>> $items
     *
     * @return array{errors: int, paused: int|null}
     */
    private function writeEachRow(TenantContext $ctx, string $jobId, string $stepKey, array $items, ImportRefs $refs): array
    {
        $errors = 0;
        $touched = [];
        $byKind = [];
        $started = microtime(true);
        $seen = 0;
        $bytes = 0;
        foreach ($items as $row) {
            $byKind[(string) $row['kind']][] = $row;
        }
        foreach ($this->targets->ordered() as $target) {
            $kind = $target->kind();
            if (!isset($byKind[$kind])) {
                continue;
            }
            usort($byKind[$kind], static fn (array $a, array $b): int => strcmp((string) $a['order_key'], (string) $b['order_key']));
            $batch = in_array($kind, ['vm_message', 'vm_greeting', 'recording_item'], true) ? 200 : 500;
            foreach ($byKind[$kind] as $row) {
                if (WizardSteps::isHistory($stepKey) && $seen > 0 && $seen % $batch === 0 && $this->diskLow()) {
                    $this->pauseForDisk($ctx, $jobId, $stepKey, count($items));

                    return ['errors' => $errors, 'paused' => $seen];
                }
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
                $seen++;
                $bytes += (int) ($this->record($row)['bytes'] ?? 0);
                $this->bumpProgress($ctx, $jobId, $stepKey, $seen, count($items), $bytes, $started);
            }
        }
        if (in_array($stepKey, ['handling', 'inbound'], true)) {
            $errors += $this->linkPass($ctx, $jobId, $stepKey, $refs);
        }
        foreach ($touched as $target) {
            $target->finish($ctx);
        }

        return ['errors' => $errors, 'paused' => null];
    }

    /**
     * @param array<string, mixed> $row
     */
    private function applyItem(TenantContext $ctx, string $jobId, string $stepKey, array $row, ImportTarget $target, ImportRefs $refs): bool
    {
        $record = $this->record($row);
        if ($this->recordingLinks !== [] && (string) $row['kind'] === 'recording_item') {
            $record = CallHistoryCopy::linkRecording($record, $this->recordingLinks);
        }
        $decisions = $this->decisionsOf($jobId);
        $decision = $decisions[(string) $row['source_key']] ?? [];
        $mode = $this->decisions->mode($decision);
        $hash = (string) ($row['payload_hash'] ?? '');
        $decisionChanges = ($decision['destination_type'] ?? '') !== '' || ($decision['number'] ?? '') !== '';
        if (!$decisionChanges) {
        foreach ($this->factory->tenant('captainimport_ledger', $ctx)->where([
            'job_id' => $jobId,
            'step_key' => $stepKey,
            'source_key' => (string) $row['source_key'],
        ]) as $ledger) {
            if ($hash !== '' && (string) ($ledger['payload_hash'] ?? '') === $hash) {
                $id = (string) ($ledger['captain_id'] ?? '');
                if ($id !== '') {
                    $refs->put((string) $row['natural_key'], $id);
                    $refs->put((string) $row['source_key'], $id);
                }
                $this->factory->tenant('captainimport_items', $ctx)->update((string) $row['id'], ['status' => 'done']);

                return true;
            }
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
            $refs->put((string) $row['source_key'], $outcome->id);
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

    private function linkPass(TenantContext $ctx, string $jobId, string $stepKey, ImportRefs $refs): int
    {
        $errors = 0;
        $rows = $this->includedItems($ctx, $jobId, $stepKey);
        if ($stepKey === 'handling') {
            foreach ($this->factory->tenant('captainimport_items', $ctx)->where(['job_id' => $jobId, 'step_key' => 'sounds']) as $row) {
                if ((string) ($row['kind'] ?? '') === 'announcement' && (string) ($row['status'] ?? '') !== 'skip') {
                    $rows[] = $row;
                }
            }
        }
        foreach ($rows as $row) {
            $target = $this->targets->get((string) $row['kind']);
            if ($target === null || !method_exists($target, 'linkDeferred')) {
                continue;
            }
            $record = $this->record($row);
            $id = (string) ($refs->get((string) $row['natural_key']) ?? '');
            if ($id === '' || $id === 'pending') {
                $id = (string) ($refs->get((string) $row['source_key']) ?? '');
            }
            $issue = $target->linkDeferred($ctx, $id, $record, $refs);
            if ($issue instanceof ImportIssue) {
                $coded = $issue->toArray();
                $dest = in_array((string) ($coded['code'] ?? ''), ['dest_unresolved', 'dest_unmapped', 'missing_extension'], true);
                if (!$dest) {
                    $errors++;
                }
                $this->factory->tenant('captainimport_items', $ctx)->update((string) $row['id'], [
                    'status' => $dest ? 'blocked' : 'failed',
                    'issues_json' => json_encode([$coded], JSON_THROW_ON_ERROR),
                ]);
            }
        }

        return $errors;
    }

    private function inheritBookOwners(TenantContext $ctx, string $jobId): void
    {
        $decisions = $this->decisions->all($jobId);
        $items = $this->factory->tenant('captainimport_items', $ctx)->where(['job_id' => $jobId, 'step_key' => 'contacts']);
        $byNatural = [];
        foreach ($items as $item) {
            $byNatural[(string) $item['natural_key']] = $item;
        }
        foreach ($items as $item) {
            if ((string) ($item['kind'] ?? '') !== 'contact_list') {
                continue;
            }
            $decision = $decisions[(string) ($item['source_key'] ?? '')] ?? [];
            $owner = trim((string) ($decision['owner_ref'] ?? ''));
            if ($owner === '' || (array_key_exists('include', $decision) && !$decision['include'])) {
                continue;
            }
            $payload = $this->secrets->decrypt(isset($item['payload_enc']) ? (string) $item['payload_enc'] : null);
            foreach ((array) ($payload['member_keys'] ?? []) as $key) {
                $member = $byNatural[(string) $key] ?? null;
                if ($member === null || (string) ($member['kind'] ?? '') !== 'contact') {
                    continue;
                }
                $source = trim((string) ($member['source_key'] ?? ''));
                if ($source === '') {
                    continue;
                }
                $existing = $decisions[$source] ?? [];
                if (trim((string) ($existing['owner_ref'] ?? '')) !== '') {
                    continue;
                }
                $patch = array_merge($existing, ['include' => true, 'owner_ref' => $owner]);
                $this->decisions->save($jobId, $source, $patch);
                $decisions[$source] = $patch;
            }
        }
    }

    private function blockUnresolved(TenantContext $ctx, string $jobId, string $stepKey, ImportRefs $refs): void
    {
        if (!in_array($stepKey, ['handling', 'inbound'], true)) {
            return;
        }
        foreach ($this->openItems($ctx, $jobId, $stepKey) as $row) {
            $record = $this->record($row);
            $issues = array_values(array_filter(
                $this->decodeList($row['issues_json'] ?? null),
                static fn (array $issue): bool => !in_array((string) ($issue['code'] ?? ''), ['dest_unresolved', 'missing_extension'], true)
                    || !in_array((string) ($issue['field'] ?? ''), ['destination', 'schedule_ref'], true),
            ));
            if (empty($record['operator_destination'])) {
                $missing = $this->unresolvedRef($record, $refs);
                if ($missing !== null) {
                    $schedule = str_starts_with($missing, 'schedule:');
                    $issues[] = [
                        'severity' => 'blocker',
                        'code' => $schedule ? 'missing_extension' : 'dest_unresolved',
                        'field' => $schedule ? 'schedule_ref' : 'destination',
                        'message_params' => [
                            'kind' => (string) ($row['kind'] ?? ''),
                            'code' => $schedule ? 'missing_extension' : 'dest_unresolved',
                            'ref' => $missing,
                        ],
                        'suggestion' => ['picker' => true, 'choices' => ['skip']],
                    ];
                }
            }
            $blocked = false;
            foreach ($issues as $issue) {
                if (($issue['severity'] ?? '') === ImportIssue::BLOCKER) {
                    $blocked = true;
                    break;
                }
            }
            $status = (string) ($row['status'] ?? '');
            if ($blocked && in_array($status, ['new', 'blocked', ''], true)) {
                $status = 'blocked';
            } elseif (!$blocked && $status === 'blocked') {
                $status = 'new';
            }
            $this->factory->tenant('captainimport_items', $ctx)->update((string) $row['id'], [
                'status' => $status,
                'issues_json' => json_encode($issues, JSON_THROW_ON_ERROR),
            ]);
        }
    }

    /**
     * @param array<string, mixed> $record
     */
    private function unresolvedRef(array $record, ImportRefs $refs): ?string
    {
        $refsToCheck = [];
        foreach (['dest_ref', 'dest_timeout_ref', 'dest_key_ref', 'open_destination_ref', 'closed_destination_ref', 'schedule_ref'] as $key) {
            $ref = trim((string) ($record[$key] ?? ''));
            if ($ref !== '') {
                $refsToCheck[] = $ref;
            }
        }
        $nodes = $record['nodes'] ?? [];
        if (is_array($nodes)) {
            foreach ($nodes as $node) {
                if (!is_array($node)) {
                    continue;
                }
                $config = is_array($node['config'] ?? null) ? $node['config'] : [];
                $ref = trim((string) ($config['dest_ref'] ?? ''));
                if ($ref !== '') {
                    $refsToCheck[] = $ref;
                }
            }
        }
        foreach ($refsToCheck as $ref) {
            $got = $refs->get($ref);
            if ($got === null || $got === '') {
                return $ref;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function plainPersonName(string $display, string $username, string $extension): string
    {
        $display = trim($display);
        $username = trim($username);
        $extension = trim($extension);
        $bare = trim((string) preg_replace('/^(?:ext|extension)[\s._-]*/i', '', $display));
        if ($display === '' || strcasecmp($bare, $username) === 0 || ($extension !== '' && strcasecmp($bare, $extension) === 0)) {
            return $username !== '' ? $username : $extension;
        }

        return $display;
    }

    /**
     * Reads the job's decisions once for a whole pass over its rows. Nothing saves a decision during the pass,
     * and the copy is dropped at the end so the next request sees fresh edits.
     *
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    private function withDecisions(string $jobId, callable $work): mixed
    {
        if ($this->decisionCopy !== null) {
            return $work();
        }
        $this->decisionCopy = ['job' => $jobId, 'rows' => $this->decisions->all($jobId)];
        try {
            return $work();
        } finally {
            $this->decisionCopy = null;
        }
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function decisionsOf(string $jobId): array
    {
        if ($this->decisionCopy !== null && $this->decisionCopy['job'] === $jobId) {
            return $this->decisionCopy['rows'];
        }

        return $this->decisions->all($jobId);
    }

    private function record(array $row): array
    {
        $payload = $this->secrets->decrypt(isset($row['payload_enc']) ? (string) $row['payload_enc'] : null);
        $jobId = (string) ($row['job_id'] ?? '');
        $decision = $this->decisionsOf($jobId)[(string) ($row['source_key'] ?? '')] ?? [];
        $kind = (string) ($row['kind'] ?? '');
        $renamed = trim((string) ($decision['name'] ?? ''));
        if ($renamed !== '') {
            if (in_array($kind, ['person', 'extension'], true)) {
                $payload['display_name'] = $renamed;
            } elseif ($kind === 'device') {
                $payload['label'] = $renamed;
            } else {
                $payload['name'] = $renamed;
            }
        }
        if ($kind === 'team') {
            $payload['description'] = '';
        }
        if ($kind === 'person' && $renamed === '') {
            $payload['display_name'] = $this->plainPersonName(
                (string) ($payload['display_name'] ?? ''),
                (string) ($payload['username'] ?? ''),
                (string) ($payload['default_extension'] ?? ''),
            );
        }
        if (($decision['number'] ?? '') !== '' && ($row['kind'] ?? '') === 'extension') {
            $payload['number'] = (string) $decision['number'];
        }
        if (!empty($decision['person_ref']) && ($row['kind'] ?? '') === 'person_extension_link') {
            $payload['person_ref'] = (string) $decision['person_ref'];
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
        if (($decision['destination_type'] ?? '') !== '') {
            $payload['operator_destination'] = true;
            $payload['destination_type'] = (string) $decision['destination_type'];
            $payload['destination_id'] = (string) ($decision['destination_id'] ?? '');
            $payload['dest_blocked'] = false;
            $payload['dest_deferred'] = false;
        }
        if (($decision['number'] ?? '') !== '') {
            $kind = (string) ($row['kind'] ?? '');
            if (in_array($kind, ['ringgroup', 'page', 'extension'], true)) {
                $payload['extension'] = (string) $decision['number'];
            }
            if (in_array($kind, ['queue', 'conference'], true)) {
                $payload['number'] = (string) $decision['number'];
            }
            if ($kind === 'feature_code') {
                $payload['pattern'] = (string) $decision['number'];
            }
        }
        unset($payload['not_in_backup']);

        return $payload;
    }

    /**
     * @return list<array<string, mixed>>
     */
    /**
     * Rows the check still has to count. A previous check may have marked them blocked;
     * those stay in the count so a second check does not drop to zero.
     *
     * @return list<array<string, mixed>>
     */
    private function openItems(TenantContext $ctx, string $jobId, string $stepKey): array
    {
        $decisions = $this->decisions->all($jobId);
        $out = [];
        foreach ($this->factory->tenant('captainimport_items', $ctx)->where(['job_id' => $jobId, 'step_key' => $stepKey]) as $row) {
            $decision = $decisions[(string) $row['source_key']] ?? [];
            if (array_key_exists('include', $decision) && !$decision['include']) {
                continue;
            }
            if ((string) ($row['status'] ?? '') === 'skip') {
                continue;
            }
            $out[] = $row;
        }

        return $out;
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

    private function noteSavedRefs(TenantContext $ctx, string $jobId, string $stepKey, ImportRefs $refs): void
    {
        $order = array_flip(WizardSteps::KEYS);
        $here = $order[$stepKey] ?? 99;
        $decisions = $this->decisions->all($jobId);
        foreach ($this->factory->tenant('captainimport_items', $ctx)->where(['job_id' => $jobId]) as $item) {
            $step = (string) ($item['step_key'] ?? '');
            if (($order[$step] ?? 99) >= $here) {
                continue;
            }
            if (!$this->decisions->included($item, $decisions[(string) ($item['source_key'] ?? '')] ?? [])) {
                continue;
            }
            foreach (['natural_key', 'source_key'] as $field) {
                $key = (string) ($item[$field] ?? '');
                if ($key !== '' && $refs->get($key) === null) {
                    $refs->put($key, 'pending');
                }
            }
        }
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
                // Source keys are only unique within a step and kind (a user and a group can both be "1").
                $bySource[$row['step_key'] . '|' . $row['kind'] . '|' . $row['source_key']] = $id;
            }
        }
        foreach ($this->factory->tenant('captainimport_items', $ctx)->where(['job_id' => $jobId]) as $item) {
            if ((string) $item['step_key'] === $exceptStep) {
                continue;
            }
            $id = $bySource[$item['step_key'] . '|' . $item['kind'] . '|' . $item['source_key']] ?? '';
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

    private function nextSaved(TenantContext $ctx, string $jobId): ?string
    {
        $order = array_flip(WizardSteps::KEYS);
        $saved = [];
        foreach ($this->factory->tenant('captainimport_steps', $ctx)->where(['job_id' => $jobId]) as $step) {
            if ((string) $step['status'] === 'saved') {
                $saved[] = (string) $step['step_key'];
            }
        }
        usort($saved, static fn (string $a, string $b): int => ($order[$a] ?? 99) <=> ($order[$b] ?? 99));

        return $saved[0] ?? null;
    }

    /**
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    private function settings(array $job): array
    {
        $raw = $job['settings_json'] ?? null;
        if (is_array($raw)) {
            return $raw;
        }
        if (!is_string($raw) || $raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : [];
    }

    private function seal(TenantContext $ctx, string $jobId): void
    {
        $job = $this->factory->tenant('captainimport_jobs', $ctx)->find($jobId);
        if ($job === null) {
            return;
        }
        $settings = $this->settings($job);
        $settings['retention_until'] = gmdate('Y-m-d H:i:s', time() + 30 * 86400);
        $settings['finished'] = true;
        foreach ([$this->paths->stagingFile($jobId), $this->paths->uploadFile($jobId)] as $path) {
            if (is_link($path) || is_file($path)) {
                @unlink($path);
            }
        }
        $this->factory->tenant('captainimport_jobs', $ctx)->update($jobId, [
            'status' => 'finished',
            'finished_at' => gmdate('Y-m-d H:i:s'),
            'current_step' => 'golive',
            'settings_json' => json_encode($settings, JSON_THROW_ON_ERROR),
        ]);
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

    private function bumpProgress(TenantContext $ctx, string $jobId, string $key, int $done = 0, int $total = 0, int $bytes = 0, float $started = 0): void
    {
        $eta = null;
        if ($started > 0 && $done > 0 && $total > $done) {
            $eta = (int) round(($total - $done) * ((microtime(true) - $started) / $done));
        }
        foreach ($this->factory->tenant('captainimport_steps', $ctx)->where(['job_id' => $jobId, 'step_key' => $key]) as $step) {
            $patch = [
                'progress_done' => $done > 0 ? $done : (int) ($step['progress_done'] ?? 0) + 1,
            ];
            if (WizardSteps::isHistory($key)) {
                $patch['bytes_done'] = $bytes;
                $patch['message_params'] = json_encode(['eta_seconds' => $eta], JSON_THROW_ON_ERROR);
            }
            $this->factory->tenant('captainimport_steps', $ctx)->update((string) $step['id'], $patch);
        }
    }

    private function callsCopied(TenantContext $ctx, string $jobId): bool
    {
        foreach ($this->factory->tenant('captainimport_steps', $ctx)->where(['job_id' => $jobId, 'step_key' => 'history']) as $step) {
            $counts = $this->decodeList($step['counts_json'] ?? null);

            return !empty($counts['calls']['done']);
        }

        return false;
    }

    /**
     * @param array<string, mixed> $calls
     */
    private function noteCalls(TenantContext $ctx, string $jobId, array $calls): void
    {
        foreach ($this->factory->tenant('captainimport_steps', $ctx)->where(['job_id' => $jobId, 'step_key' => 'history']) as $step) {
            $counts = $this->decodeList($step['counts_json'] ?? null);
            $counts['calls'] = $calls;
            $this->factory->tenant('captainimport_steps', $ctx)->update((string) $step['id'], [
                'counts_json' => json_encode($counts, JSON_THROW_ON_ERROR),
            ]);
        }
    }

    private function diskLow(): bool
    {
        $root = getenv('CAPTAIN_DATADIR');
        $path = is_string($root) && $root !== '' ? $root : '/var/lib/captainpbx';

        return HistoryDisk::belowMargin(@disk_free_space($path));
    }

    private function pauseForDisk(TenantContext $ctx, string $jobId, string $stepKey, int $total): void
    {
        $this->markStep($ctx, $jobId, $stepKey, 'paused', 0, $total, 'disk_low');
        $this->notifications->publish(
            'Import paused',
            'Call history needs more free disk before it can continue. Free some space, then resume the step.',
            NotificationSeverity::Warning,
            'captainimport',
            null,
            $ctx->tenantId(),
            'captainimport',
            'captainimport:disk:' . $jobId . ':' . $stepKey,
            false,
            null,
            ['href' => '/captain-import?job=' . $jobId],
        );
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
            if (in_array($code, ['email_taken', 'email_duplicate_in_import', 'login_taken', 'seat_limit', 'apply_failed', 'waiting_on_person', 'taken', 'link_login_missing', 'missing_team', 'missing_person', 'mailbox_not_imported', 'no_trunk'], true)) {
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
        if (WizardSteps::isHistory($stepKey)) {
            $records = [];
            foreach ($included as $row) {
                $record = $this->record($row);
                $record['kind'] = (string) $row['kind'];
                $records[] = $record;
            }
            array_push($issues, ...HistoryRetention::forRecords($license, $records, $stepKey));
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
            $decision = $this->decisionsOf((string) ($row['job_id'] ?? ''))[(string) $row['source_key']] ?? [];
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
