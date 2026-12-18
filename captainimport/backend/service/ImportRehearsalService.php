<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Service;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Http\ConflictException;
use CaptainPbx\CaptainCore\Http\NotFoundException;
use CaptainPbx\CaptainCore\Importing\Rehearsal;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;

/**
 * "What would happen?" Runs the real import of the chosen steps, in order, and rolls everything back.
 * Each row comes out as create, update, same, fail or left out, with its reasons.
 */
final class ImportRehearsalService
{
    /** Steps the rehearsal covers so far. */
    public const STEPS = ['teams', 'people', 'desks'];

    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly CurrentTenant $current,
        private readonly ImportApplyService $apply,
        private readonly ImportDecisionService $decisions,
        private readonly Rehearsal $rehearsal,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function rehearse(string $jobId): array
    {
        $ctx = $this->current->requireTenant();
        $job = $this->factory->tenant('captainimport_jobs', $ctx)->find($jobId);
        if ($job === null) {
            throw new NotFoundException('Import job not found');
        }
        $ctx = TenantContext::forTenant((string) ($job['tenant_id'] ?? $ctx->tenantId()));
        foreach ($this->factory->tenant('captainimport_steps', $ctx)->where(['job_id' => $jobId]) as $step) {
            if (in_array((string) $step['status'], ['running', 'queued', 'undoing'], true)) {
                throw new ConflictException('Wait until the running step finishes');
            }
        }
        $started = microtime(true);
        $run = $this->rehearsal->run(function () use ($ctx, $jobId): array {
            $steps = [];
            foreach (self::STEPS as $stepKey) {
                if ($this->factory->tenant('captainimport_items', $ctx)->where(['job_id' => $jobId, 'step_key' => $stepKey]) === []) {
                    continue;
                }
                $ran = $this->apply->rehearseStep($jobId, $stepKey);
                $steps[] = ['key' => $stepKey] + $this->outcomes($ctx, $jobId, $stepKey) + ['blockers' => $ran['blockers']];
            }

            return $steps;
        });
        $totals = ['create' => 0, 'update' => 0, 'same' => 0, 'fail' => 0, 'left_out' => 0, 'with_changes' => 0];
        foreach ($run['result'] as $step) {
            foreach ($totals as $key => $n) {
                $totals[$key] = $n + (int) ($step['counts'][$key] ?? 0);
            }
        }

        return [
            'steps' => $run['result'],
            'totals' => $totals,
            'held' => $run['held'],
            'seconds' => round(microtime(true) - $started, 2),
        ];
    }

    /**
     * Read inside the rehearsal, before the rollback: what each row did.
     *
     * @return array{counts: array<string, int>, rows: list<array<string, mixed>>}
     */
    private function outcomes(TenantContext $ctx, string $jobId, string $stepKey): array
    {
        $actions = [];
        foreach ($this->factory->tenant('captainimport_ledger', $ctx)->where(['job_id' => $jobId, 'step_key' => $stepKey]) as $row) {
            $actions[$row['kind'] . '|' . $row['source_key']] = (string) $row['action'];
        }
        $decisions = $this->decisions->all($jobId);
        $counts = ['create' => 0, 'update' => 0, 'same' => 0, 'fail' => 0, 'left_out' => 0, 'with_changes' => 0];
        $rows = [];
        foreach ($this->factory->tenant('captainimport_items', $ctx)->where(['job_id' => $jobId, 'step_key' => $stepKey]) as $item) {
            $issues = json_decode((string) ($item['issues_json'] ?? ''), true);
            $issues = is_array($issues) ? array_values(array_filter($issues, 'is_array')) : [];
            $status = (string) ($item['status'] ?? '');
            $included = $this->decisions->included($item, $decisions[(string) $item['source_key']] ?? []);
            $outcome = match (true) {
                in_array($status, ['failed', 'blocked'], true) => 'fail',
                !$included => 'left_out',
                default => match ($actions[$item['kind'] . '|' . $item['source_key']] ?? '') {
                    'created' => 'create',
                    'updated' => 'update',
                    'skipped' => 'left_out',
                    default => 'same',
                },
            };
            $counts[$outcome]++;
            $warnings = array_values(array_filter($issues, static fn (array $i): bool => ($i['severity'] ?? '') === 'warning'));
            if ($warnings !== [] && in_array($outcome, ['create', 'update'], true)) {
                $counts['with_changes']++;
            }
            $shown = $outcome === 'fail'
                ? array_values(array_filter($issues, static fn (array $i): bool => in_array($i['severity'] ?? '', ['blocker', 'error'], true)))
                : $warnings;
            $rows[] = [
                'item_id' => (string) $item['id'],
                'kind' => (string) $item['kind'],
                'source_key' => (string) $item['source_key'],
                'outcome' => $outcome,
                'issues' => array_map(static fn (array $i): array => array_intersect_key($i, array_flip(['severity', 'code', 'field', 'message_params'])), $shown),
            ];
        }

        return ['counts' => $counts, 'rows' => $rows];
    }
}
