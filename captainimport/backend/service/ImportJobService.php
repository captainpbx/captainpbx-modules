<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Service;

use CaptainPbx\CaptainCore\Database\Audit\AuditEvent;
use CaptainPbx\CaptainCore\Database\Audit\AuditHook;
use CaptainPbx\CaptainCore\Database\Connection;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\TableKind;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Http\ConflictException;
use CaptainPbx\CaptainCore\Http\NotFoundException;
use CaptainPbx\CaptainCore\Security\AccessDeniedException;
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
        private readonly Connection $connection,
        private readonly CallHistoryCopy $calls,
    ) {
    }

    /**
     * What the Call history step offers: how far back to copy calls (counted from the backup date), and what
     * comes along regardless (every recording, and the call of every recording).
     *
     * @return array<string, mixed>
     */
    public function historyPlan(string $jobId): array
    {
        $ctx = $this->current->requireTenant();
        $job = $this->factory->tenant('captainimport_jobs', $ctx)->find($jobId);
        if ($job === null) {
            throw new NotFoundException('Import job not found');
        }
        $choices = [];
        foreach (CallHistoryCopy::RANGES as $key => $months) {
            $as = $job;
            $settings = $this->decode($job['settings_json'] ?? null) ?? [];
            $settings['history_range'] = $key;
            $as['settings_json'] = json_encode($settings, JSON_THROW_ON_ERROR);
            $choices[] = ['key' => $key, 'months' => $months, 'from' => $this->calls->cutoff($as, $ctx)];
        }
        $counts = [];
        foreach ($this->factory->tenant('captainimport_steps', $ctx)->where(['job_id' => $jobId, 'step_key' => 'history']) as $step) {
            $counts = $this->decode($step['counts_json'] ?? null) ?? [];
        }
        $calls = is_array($counts['calls'] ?? null) ? $counts['calls'] : null;
        if ($calls !== null && !empty($calls['done'])) {
            $calls['here'] = $this->calls->copied($ctx, $jobId);
        }

        return [
            'range' => CallHistoryCopy::range($job),
            'backup_date' => CallHistoryCopy::backupDate($job),
            'choices' => $choices,
            'recordings' => [
                'count' => (int) ($counts['recordings'] ?? 0),
                'bytes' => (int) ($counts['recording_bytes'] ?? 0),
            ],
            'calls' => $calls,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function saveHistoryRange(string $jobId, string $range): array
    {
        $ctx = $this->current->requireTenant();
        $jobs = $this->factory->tenant('captainimport_jobs', $ctx);
        $job = $jobs->find($jobId);
        if ($job === null) {
            throw new NotFoundException('Import job not found');
        }
        if (!array_key_exists($range, CallHistoryCopy::RANGES)) {
            throw new ValidationException(['range' => ['invalid']]);
        }
        foreach ($this->factory->tenant('captainimport_steps', $ctx)->where(['job_id' => $jobId, 'step_key' => 'history']) as $step) {
            if (in_array((string) $step['status'], ['queued', 'running', 'done', 'done_with_errors'], true)) {
                throw new ConflictException('Call history is already being copied');
            }
        }
        $settings = $this->decode($job['settings_json'] ?? null) ?? [];
        $settings['history_range'] = $range;
        $jobs->update($jobId, ['settings_json' => json_encode($settings, JSON_THROW_ON_ERROR)]);

        return $this->historyPlan($jobId);
    }

    /** @return list<array<string, mixed>> */
    public function list(): array
    {
        $ctx = $this->current->context();
        if (!$ctx->isTenant() || $this->session->requireIdentity()->isPlatformAdmin) {
            return $this->listOpenImports();
        }
        $out = [];
        foreach ($this->factory->tenant('captainimport_jobs', $ctx)->all() as $row) {
            $out[] = $this->publicJob($ctx, $row, false);
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    private function listOpenImports(): array
    {
        $identity = $this->session->requireIdentity();
        if (!$identity->isPlatformAdmin) {
            throw new AccessDeniedException('captainimport.read');
        }
        $rows = $this->connection->select(
            "SELECT id, tenant_id FROM captainimport_jobs WHERE status IN ('open', 'running') ORDER BY created_at DESC",
        );
        $out = [];
        foreach ($rows as $row) {
            $tenantId = trim((string) ($row['tenant_id'] ?? ''));
            if ($tenantId === '') {
                continue;
            }
            $ctx = TenantContext::forTenant($tenantId);
            $full = $this->factory->tenant('captainimport_jobs', $ctx)->find((string) $row['id']);
            if ($full !== null) {
                $out[] = $this->publicJob($ctx, $full, false);
            }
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

    /** Review list filters: what needs fixing, what has a note, what is left out, what is ready. */
    public const ITEM_FILTERS = ['all', 'attention', 'warnings', 'skipped', 'ready'];

    /**
     * One page of a step's rows. Filtering, search and counts run in the database on stored non-secret columns, so
     * only the rows on the page are decrypted, even with thousands of rows.
     *
     * @return array{items: list<array<string, mixed>>, total: int, page: int, per_page: int, facets: array<string, int>, kinds: array<string, int>}
     */
    public function listItems(string $jobId, string $stepKey, int $page, int $perPage, string $status, string $q, string $filter = 'all', string $kind = ''): array
    {
        $ctx = $this->current->requireTenant();
        if ($this->factory->tenant('captainimport_jobs', $ctx)->find($jobId) === null) {
            throw new NotFoundException('Import job not found');
        }
        $perPage = max(1, min(200, $perPage));
        $page = max(1, $page);
        $filter = in_array($filter, self::ITEM_FILTERS, true) ? $filter : 'all';
        $base = [
            ['job_id', '=', $jobId],
            ['step_key', '=', $stepKey],
        ];
        if ($status !== '') {
            $base[] = ['status', '=', $status];
        }
        $decisions = $this->decisions->all($jobId);
        $leftOut = [];
        foreach ($decisions as $sourceKey => $decision) {
            if ($this->skipped($decision)) {
                $leftOut[] = (string) $sourceKey;
            }
        }
        $table = $this->factory->tenant('captainimport_items', $ctx);
        $like = ['natural_key', 'kind', 'source_key', 'search_text'];
        $needle = mb_strtolower(trim($q));
        $scoped = $kind !== '' ? [...$base, ['kind', '=', $kind]] : $base;
        $facets = [];
        foreach (self::ITEM_FILTERS as $name) {
            $facets[$name] = $table->filterPageCount([...$scoped, ...$this->itemFilter($name, $leftOut)], $like, $needle);
        }
        $total = $facets[$filter];
        $kinds = $table->countBy('kind', $base, $like, $needle);
        ksort($kinds);
        $rows = $table->filterPage(
            [...$scoped, ...$this->itemFilter($filter, $leftOut)],
            'order_key',
            'ASC',
            $perPage,
            ($page - 1) * $perPage,
            $like,
            $needle,
        );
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

        return ['items' => $items, 'total' => $total, 'page' => $page, 'per_page' => $perPage, 'facets' => $facets, 'kinds' => $kinds];
    }

    /**
     * @param list<string> $leftOut source keys the reviewer chose not to import
     * @return list<array{0: string, 1: string, 2: mixed}>
     */
    private function itemFilter(string $filter, array $leftOut): array
    {
        $notLeftOut = $leftOut === [] ? [] : [['source_key', 'NOT IN', $leftOut]];
        $warning = '%"severity":"warning"%';

        return match ($filter) {
            'attention' => [['status', 'IN', ['blocked', 'failed']], ...$notLeftOut],
            'warnings' => [['status', 'NOT IN', ['skip', 'skipped', 'blocked', 'failed']], ['issues_json', 'LIKE', $warning], ...$notLeftOut],
            'skipped' => $leftOut === []
                ? [['status', 'IN', ['skip', 'skipped']]]
                : [['', 'OR', [['status', 'IN', ['skip', 'skipped']], ['source_key', 'IN', $leftOut]]]],
            'ready' => [
                ['status', 'NOT IN', ['skip', 'skipped', 'blocked', 'failed']],
                // Issues are always stored as a JSON list ("[]" when there are none).
                ['issues_json', 'NOT LIKE', $warning],
                ...$notLeftOut,
            ],
            default => [],
        };
    }

    /** Columns the People list can sort by. */
    private const PEOPLE_SORT = ['name', 'username', 'extension', 'email', 'title', 'department', 'teams', 'status'];

    /**
     * People in one import for the People table. Filtering and sorting use the stored non-secret summary, so only the
     * rows on the requested page are decrypted, even with thousands of people.
     *
     * @param array{q?: string, team?: string, filter?: string, sort?: string, dir?: string, page?: int, per_page?: int} $query
     * @return array<string, mixed>
     */
    public function people(string $jobId, array $query): array
    {
        $ctx = $this->current->requireTenant();
        if ($this->factory->tenant('captainimport_jobs', $ctx)->find($jobId) === null) {
            throw new NotFoundException('Import job not found');
        }
        $perPage = max(10, min(200, (int) ($query['per_page'] ?? 50)));
        $page = max(1, (int) ($query['page'] ?? 1));
        $filter = (string) ($query['filter'] ?? 'all');
        $team = mb_strtolower(trim((string) ($query['team'] ?? '')));
        $sort = in_array($query['sort'] ?? '', self::PEOPLE_SORT, true) ? (string) $query['sort'] : 'name';
        $desc = strtolower((string) ($query['dir'] ?? 'asc')) === 'desc';
        $words = array_values(array_filter(
            preg_split('/\s+/u', mb_strtolower(trim((string) ($query['q'] ?? '')))) ?: [],
            static fn (string $w): bool => $w !== '',
        ));

        $decisions = $this->decisions->all($jobId);
        $rows = $this->factory->tenant('captainimport_items', $ctx)->filter([
            ['job_id', '=', $jobId],
            ['step_key', '=', 'people'],
            ['kind', '=', 'person'],
        ], 'order_key');

        $counts = ['all' => 0, 'ready' => 0, 'problems' => 0, 'blockers' => 0, 'skipped' => 0, 'no_email' => 0, 'no_team' => 0];
        $teams = [];
        $matched = [];
        foreach ($rows as $row) {
            $facts = $this->personFacts($row, $decisions[(string) $row['source_key']] ?? []);
            $counts['all']++;
            if ($facts['status'] === 'skipped') {
                $counts['skipped']++;
            } else {
                $counts[$facts['status'] === 'ready' ? 'ready' : 'problems']++;
            }
            if ($facts['status'] === 'blocked') {
                $counts['blockers']++;
            }
            if ($facts['email'] === '') {
                $counts['no_email']++;
            }
            if ($facts['teams'] === []) {
                $counts['no_team']++;
            }
            foreach ($facts['teams'] as $name) {
                $teams[$name] = ($teams[$name] ?? 0) + 1;
            }

            $keep = match ($filter) {
                'ready' => $facts['status'] === 'ready',
                'problems' => in_array($facts['status'], ['check', 'blocked'], true),
                'blockers' => $facts['status'] === 'blocked',
                'skipped' => $facts['status'] === 'skipped',
                'no_email' => $facts['email'] === '',
                'no_team' => $facts['teams'] === [],
                default => true,
            };
            if ($keep && $team !== '') {
                $keep = in_array($team, array_map('mb_strtolower', $facts['teams']), true);
            }
            if ($keep && $words !== []) {
                $haystack = (string) ($row['search_text'] ?? '');
                foreach ($words as $word) {
                    if (!str_contains($haystack, $word)) {
                        $keep = false;
                        break;
                    }
                }
            }
            if ($keep) {
                $matched[] = ['row' => $row, 'facts' => $facts];
            }
        }
        ksort($teams, SORT_NATURAL | SORT_FLAG_CASE);

        $rank = ['blocked' => 0, 'check' => 1, 'ready' => 2, 'skipped' => 3];
        usort($matched, static function (array $a, array $b) use ($sort, $desc, $rank): int {
            $fa = $a['facts'];
            $fb = $b['facts'];
            $cmp = match ($sort) {
                'status' => $rank[$fa['status']] <=> $rank[$fb['status']],
                'extension' => strnatcmp($fa['extension'], $fb['extension']),
                'teams' => strnatcasecmp(implode(', ', $fa['teams']), implode(', ', $fb['teams'])),
                default => strnatcasecmp((string) $fa[$sort], (string) $fb[$sort]),
            };
            // Empty values always go last, whichever way the column is sorted.
            if ($sort !== 'status') {
                $ea = ($sort === 'teams' ? $fa['teams'] === [] : $fa[$sort] === '');
                $eb = ($sort === 'teams' ? $fb['teams'] === [] : $fb[$sort] === '');
                if ($ea !== $eb) {
                    return $ea ? 1 : -1;
                }
            }
            if ($desc) {
                $cmp = -$cmp;
            }

            return $cmp !== 0 ? $cmp : strnatcasecmp($fa['name'], $fb['name']);
        });

        $total = count($matched);
        $pages = max(1, (int) ceil($total / $perPage));
        $page = min($page, $pages);
        $people = [];
        foreach (array_slice($matched, ($page - 1) * $perPage, $perPage) as $hit) {
            $row = $hit['row'];
            $payload = $this->secrets->decrypt(isset($row['payload_enc']) ? (string) $row['payload_enc'] : null);
            $decision = $decisions[(string) $row['source_key']] ?? [];
            $people[] = [
                'id' => $row['id'],
                'source_key' => $row['source_key'],
                'status' => $row['status'],
                'check' => $hit['facts']['status'],
                'payload' => $this->secrets->mask($payload),
                'teams' => $hit['facts']['teams'],
                'issues' => $this->decode($row['issues_json'] ?? null) ?? [],
                'decision' => $decision,
            ];
        }
        $teamList = [];
        foreach ($teams as $name => $n) {
            $teamList[] = ['name' => (string) $name, 'people' => $n];
        }

        return [
            'people' => $people,
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'sort' => $sort,
            'dir' => $desc ? 'desc' : 'asc',
            'counts' => $counts,
            'teams' => $teamList,
        ];
    }

    /** Columns the Desks list can sort by. */
    private const DESK_SORT = ['number', 'name', 'person', 'phones', 'mailbox', 'status'];

    /**
     * Desks (extensions) in one import, each with its phones, mailbox and owner, for the Desks table. Filtering and
     * sorting use the stored summary; only rows on the page are decrypted.
     *
     * @param array{q?: string, filter?: string, sort?: string, dir?: string, page?: int, per_page?: int} $query
     * @return array<string, mixed>
     */
    public function desks(string $jobId, array $query): array
    {
        $ctx = $this->current->requireTenant();
        if ($this->factory->tenant('captainimport_jobs', $ctx)->find($jobId) === null) {
            throw new NotFoundException('Import job not found');
        }
        $perPage = max(10, min(200, (int) ($query['per_page'] ?? 50)));
        $page = max(1, (int) ($query['page'] ?? 1));
        $filter = (string) ($query['filter'] ?? 'all');
        $sort = in_array($query['sort'] ?? '', self::DESK_SORT, true) ? (string) $query['sort'] : 'number';
        $desc = strtolower((string) ($query['dir'] ?? 'asc')) === 'desc';
        $words = array_values(array_filter(
            preg_split('/\s+/u', mb_strtolower(trim((string) ($query['q'] ?? '')))) ?: [],
            static fn (string $w): bool => $w !== '',
        ));

        $decisions = $this->decisions->all($jobId);
        [$desks, $related] = $this->deskGroups($ctx, $jobId);

        $counts = ['all' => 0, 'ready' => 0, 'problems' => 0, 'blockers' => 0, 'skipped' => 0, 'new_person' => 0, 'browser' => 0, 'no_phone' => 0, 'no_mailbox' => 0, 'forwarding' => 0];
        $totals = ['desks' => 0, 'phones' => 0, 'desk_phones' => 0, 'browser_phones' => 0, 'mailboxes' => 0, 'new_people' => 0];
        $matched = [];
        foreach ($desks as $row) {
            $s = $this->decode($row['summary_json'] ?? null) ?? [];
            $rows = [$row, ...($related[(string) $row['natural_key']] ?? [])];
            $issues = [];
            $ownerDropped = false;
            foreach ($rows as $r) {
                // A part left out of the import (for example the owner link of a person who is not imported)
                // no longer counts against the desk.
                if ($r !== $row && $this->skipped($decisions[(string) $r['source_key']] ?? [])) {
                    $ownerDropped = $ownerDropped || (string) $r['kind'] === 'person_extension_link';
                    continue;
                }
                foreach ($this->decode($r['issues_json'] ?? null) ?? [] as $issue) {
                    if (is_array($issue)) {
                        $issues[] = $issue;
                    }
                }
            }
            $decision = $decisions[(string) $row['source_key']] ?? [];
            $renumbered = ($decision['number'] ?? '') !== '';
            $blocked = false;
            $warn = false;
            foreach ($issues as $issue) {
                if ($renumbered && in_array((string) ($issue['code'] ?? ''), ['invalid_number', 'number_conflict'], true)) {
                    continue;
                }
                $blocked = $blocked || ($issue['severity'] ?? '') === 'blocker';
                $warn = $warn || ($issue['severity'] ?? '') === 'warning';
            }
            $status = $this->skipped($decision) ? 'skipped' : ($blocked ? 'blocked' : ($warn ? 'check' : 'ready'));
            if ($ownerDropped) {
                $s['person'] = '';
                $s['person_new'] = false;
            }
            $phones = is_array($s['phones'] ?? null) ? $s['phones'] : [];
            $phoneCount = (int) ($s['phone_count'] ?? count($phones));
            $browser = count(array_filter($phones, static fn (mixed $d): bool => is_array($d) && ($d['type'] ?? '') === 'webrtc'));
            $forwarding = ($s['fwd_always'] ?? '') !== '' || ($s['fwd_busy'] ?? '') !== '' || ($s['fwd_noanswer'] ?? '') !== '';
            $facts = [
                'number' => $renumbered ? (string) $decision['number'] : (string) ($s['number'] ?? ''),
                'name' => (string) ($s['name'] ?? ''),
                'person' => (string) ($s['person'] ?? ''),
                'phones' => $phoneCount,
                'mailbox' => !empty($s['mailbox']) ? 1 : 0,
                'status' => $status,
            ];

            $counts['all']++;
            if ($status === 'skipped') {
                $counts['skipped']++;
            } else {
                $counts[$status === 'ready' ? 'ready' : 'problems']++;
            }
            $counts['blockers'] += $status === 'blocked' ? 1 : 0;
            $counts['new_person'] += !empty($s['person_new']) ? 1 : 0;
            $counts['browser'] += $browser > 0 ? 1 : 0;
            $counts['no_phone'] += $phoneCount === 0 ? 1 : 0;
            $counts['no_mailbox'] += empty($s['mailbox']) ? 1 : 0;
            $counts['forwarding'] += $forwarding ? 1 : 0;
            if ($status !== 'skipped') {
                $totals['desks']++;
                $totals['phones'] += $phoneCount;
                $totals['browser_phones'] += $browser;
                $totals['desk_phones'] += $phoneCount - $browser;
                $totals['mailboxes'] += !empty($s['mailbox']) ? 1 : 0;
                $totals['new_people'] += !empty($s['person_new']) ? 1 : 0;
            }

            $keep = match ($filter) {
                'ready' => $status === 'ready',
                'problems' => in_array($status, ['check', 'blocked'], true),
                'blockers' => $status === 'blocked',
                'skipped' => $status === 'skipped',
                'new_person' => !empty($s['person_new']),
                'browser' => $browser > 0,
                'no_phone' => $phoneCount === 0,
                'no_mailbox' => empty($s['mailbox']),
                'forwarding' => $forwarding,
                default => true,
            };
            if ($keep && $words !== []) {
                $haystack = (string) ($row['search_text'] ?? '');
                foreach ($words as $word) {
                    if (!str_contains($haystack, $word)) {
                        $keep = false;
                        break;
                    }
                }
            }
            if ($keep) {
                $matched[] = ['row' => $row, 'summary' => $s, 'issues' => $issues, 'facts' => $facts, 'decision' => $decision];
            }
        }

        $rank = ['blocked' => 0, 'check' => 1, 'ready' => 2, 'skipped' => 3];
        usort($matched, static function (array $a, array $b) use ($sort, $desc, $rank): int {
            $fa = $a['facts'];
            $fb = $b['facts'];
            $cmp = match ($sort) {
                'status' => $rank[$fa['status']] <=> $rank[$fb['status']],
                'phones', 'mailbox' => $fa[$sort] <=> $fb[$sort],
                default => strnatcasecmp((string) $fa[$sort], (string) $fb[$sort]),
            };
            if (in_array($sort, ['name', 'person'], true) && ($fa[$sort] === '') !== ($fb[$sort] === '')) {
                return $fa[$sort] === '' ? 1 : -1;
            }
            if ($desc) {
                $cmp = -$cmp;
            }

            return $cmp !== 0 ? $cmp : strnatcmp($fa['number'], $fb['number']);
        });

        $total = count($matched);
        $page = min($page, max(1, (int) ceil($total / $perPage)));
        $out = [];
        foreach (array_slice($matched, ($page - 1) * $perPage, $perPage) as $hit) {
            $row = $hit['row'];
            $payload = $this->secrets->decrypt(isset($row['payload_enc']) ? (string) $row['payload_enc'] : null);
            $out[] = [
                'id' => $row['id'],
                'source_key' => $row['source_key'],
                'check' => $hit['facts']['status'],
                'number' => $hit['facts']['number'],
                'summary' => $hit['summary'],
                'not_in_backup' => is_array($payload['not_in_backup'] ?? null) ? array_values($payload['not_in_backup']) : [],
                'issues' => $hit['issues'],
                'decision' => $hit['decision'],
            ];
        }

        return [
            'desks' => $out,
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'sort' => $sort,
            'dir' => $desc ? 'desc' : 'asc',
            'counts' => $counts,
            'totals' => $totals,
        ];
    }

    /**
     * Leave rows out of the import, or bring them back, without fixing them. A desk takes its phones, voicemail
     * box, owner link and any person made for it along; a person takes their role and their desk links. In other
     * steps each row stands alone.
     *
     * @param list<string> $sourceKeys
     * @return array{changed: int}
     */
    public function skip(string $jobId, string $stepKey, array $sourceKeys, bool $allBlocked, bool $skip): array
    {
        $ctx = $this->current->requireTenant();
        if ($this->factory->tenant('captainimport_jobs', $ctx)->find($jobId) === null) {
            throw new NotFoundException('Import job not found');
        }
        if ($stepKey === 'teams' || !in_array($stepKey, WizardSteps::KEYS, true)) {
            throw new ValidationException(['step' => ['invalid']]);
        }
        $wanted = array_fill_keys(array_map('strval', $sourceKeys), true);
        if ($wanted === [] && !$allBlocked) {
            throw new ValidationException(['source_keys' => ['required']]);
        }
        if (count($wanted) > 1000) {
            throw new ValidationException(['source_keys' => ['too_many']]);
        }
        $items = $this->factory->tenant('captainimport_items', $ctx);
        $decisions = $this->decisions->all($jobId);
        $keys = [];
        if ($stepKey === 'desks') {
            if ($allBlocked) {
                foreach ($this->allBlockedDesks($jobId) as $key) {
                    $wanted[$key] = true;
                }
            }
            [$desks, $related] = $this->deskGroups($ctx, $jobId);
            foreach ($desks as $row) {
                if (!isset($wanted[(string) $row['source_key']])) {
                    continue;
                }
                foreach ([$row, ...($related[(string) $row['natural_key']] ?? [])] as $r) {
                    $keys[] = $r;
                }
            }
        } elseif ($stepKey !== 'people') {
            foreach ($items->filter([['job_id', '=', $jobId], ['step_key', '=', $stepKey]], 'order_key') as $row) {
                if ((string) ($row['status'] ?? '') === 'skip') {
                    continue;
                }
                $blocked = false;
                foreach ($this->decode($row['issues_json'] ?? null) ?? [] as $issue) {
                    $blocked = $blocked || (is_array($issue) && ($issue['severity'] ?? '') === 'blocker');
                }
                $own = $decisions[(string) $row['source_key']] ?? [];
                if (isset($wanted[(string) $row['source_key']]) || ($allBlocked && $blocked && !$this->skipped($own))) {
                    $keys[] = $row;
                }
            }
        } else {
            $people = $items->filter([['job_id', '=', $jobId], ['step_key', '=', 'people']], 'order_key');
            $links = $items->filter([['job_id', '=', $jobId], ['step_key', '=', 'desks'], ['kind', '=', 'person_extension_link']], 'order_key');
            foreach ($people as $row) {
                if ((string) $row['kind'] !== 'person') {
                    continue;
                }
                $hit = isset($wanted[(string) $row['source_key']])
                    || ($allBlocked && $this->personFacts($row, $decisions[(string) $row['source_key']] ?? [])['status'] === 'blocked');
                if (!$hit) {
                    continue;
                }
                $nk = (string) $row['natural_key'];
                $keys[] = $row;
                foreach ($people as $r) {
                    if (str_starts_with((string) $r['natural_key'], 'role:' . $nk . ':')) {
                        $keys[] = $r;
                    }
                }
                foreach ($links as $r) {
                    if (str_starts_with((string) $r['natural_key'], 'link:' . $nk . ':')) {
                        $keys[] = $r;
                    }
                }
            }
        }
        $changed = 0;
        foreach ($keys as $r) {
            // Rows the mapper already leaves out stay out when a desk or person is brought back.
            if (!$skip && (string) ($r['status'] ?? '') === 'skip') {
                continue;
            }
            $this->decisions->save($jobId, (string) $r['source_key'], ['include' => !$skip]);
            $changed++;
        }

        return ['changed' => $changed];
    }

    /** @return list<string> */
    private function allBlockedDesks(string $jobId): array
    {
        $out = [];
        for ($page = 1; $page <= 100; $page++) {
            $res = $this->desks($jobId, ['filter' => 'blockers', 'per_page' => 200, 'page' => $page]);
            foreach ($res['desks'] as $desk) {
                $out[] = (string) $desk['source_key'];
            }
            if ($page * 200 >= (int) $res['total']) {
                break;
            }
        }

        return $out;
    }

    /**
     * Desk rows and, per desk number, the rows that belong to it.
     *
     * @return array{0: list<array<string, mixed>>, 1: array<string, list<array<string, mixed>>>}
     */
    private function deskGroups(TenantContext $ctx, string $jobId): array
    {
        $desks = [];
        $related = [];
        foreach ($this->factory->tenant('captainimport_items', $ctx)->filter([
            ['job_id', '=', $jobId],
            ['step_key', '=', 'desks'],
        ], 'order_key') as $row) {
            $nk = (string) $row['natural_key'];
            if ((string) $row['kind'] === 'extension') {
                $desks[] = $row;
                continue;
            }
            // Phones, mailbox, owner link and a person made for the desk all carry the desk number in their key.
            if (preg_match('/number:([0-9]+)/', $nk, $m) === 1) {
                $related['number:' . $m[1]][] = $row;
            } elseif ((string) $row['kind'] === 'person' && preg_match('/^login:([0-9]+)$/', $nk, $m) === 1) {
                $related['number:' . $m[1]][] = $row;
            }
        }

        return [$desks, $related];
    }

    /** @param array<string, mixed> $decision */
    private function skipped(array $decision): bool
    {
        return array_key_exists('include', $decision) && !$decision['include'];
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $decision
     * @return array{name: string, username: string, extension: string, email: string, title: string, department: string, teams: list<string>, status: string}
     */
    private function personFacts(array $row, array $decision): array
    {
        $s = $this->decode($row['summary_json'] ?? null) ?? [];
        $issues = $this->decode($row['issues_json'] ?? null) ?? [];
        $blocked = false;
        $warn = false;
        $fixed = [];
        if (($decision['username'] ?? '') !== '') {
            $fixed[] = 'login_taken';
            $fixed[] = 'invalid_login';
        }
        if (($decision['email'] ?? '') !== '' || !empty($decision['drop_email']) || ($decision['link_login'] ?? '') !== '') {
            $fixed[] = 'email_taken';
            $fixed[] = 'email_duplicate_in_import';
        }
        foreach ($issues as $issue) {
            if (!is_array($issue)) {
                continue;
            }
            $code = (string) ($issue['code'] ?? '');
            if (in_array($code, $fixed, true)) {
                continue;
            }
            $blocked = $blocked || ($issue['severity'] ?? '') === 'blocker';
            $warn = $warn || ($issue['severity'] ?? '') === 'warning';
        }
        $email = !empty($decision['drop_email']) ? '' : (string) (($decision['email'] ?? '') !== '' ? $decision['email'] : ($s['email'] ?? ''));
        $username = (string) (($decision['username'] ?? '') !== '' ? $decision['username'] : ($s['username'] ?? ''));

        return [
            'name' => (string) (($s['display_name'] ?? '') !== '' ? $s['display_name'] : $username),
            'username' => $username,
            'extension' => (string) ($s['extension'] ?? ''),
            'email' => $email,
            'title' => (string) ($s['title'] ?? ''),
            'department' => (string) ($s['department'] ?? ''),
            'teams' => is_array($s['teams'] ?? null) ? array_values(array_map('strval', $s['teams'])) : [],
            'status' => $this->skipped($decision) ? 'skipped' : ($blocked ? 'blocked' : ($warn ? 'check' : 'ready')),
        ];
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

    /**
     * Remember this step. Rows stay in the import tables until the last step writes them.
     *
     * @return array<string, mixed>
     */
    public function accept(string $jobId, string $stepKey): array
    {
        $ctx = $this->current->requireTenant();
        $identity = $this->session->requireIdentity();
        $job = $this->factory->tenant('captainimport_jobs', $ctx)->find($jobId);
        if ($job === null) {
            throw new NotFoundException('Import job not found');
        }
        $validated = $this->apply->validateStep($jobId, $stepKey);
        if ((int) ($validated['blockers'] ?? 0) > 0) {
            throw new ConflictException('This step has blockers and cannot be saved');
        }
        $steps = $this->factory->tenant('captainimport_steps', $ctx);
        foreach ($steps->where(['job_id' => $jobId, 'step_key' => $stepKey]) as $step) {
            $steps->update((string) $step['id'], [
                'status' => 'saved',
                'approved_by' => $identity->id,
                'approved_at' => date('Y-m-d H:i:s'),
            ]);
        }
        $next = WizardSteps::after($stepKey);
        if ($next !== null) {
            $this->factory->tenant('captainimport_jobs', $ctx)->update($jobId, [
                'current_step' => $next,
            ]);
        }

        return $this->get($jobId);
    }

    /**
     * Drop this import and return to the first screen. The backup file stays in the inbox.
     *
     * @return array<string, mixed>
     */
    public function reset(string $jobId): array
    {
        $ctx = $this->current->requireTenant();
        $job = $this->factory->tenant('captainimport_jobs', $ctx)->find($jobId);
        if ($job === null) {
            throw new NotFoundException('Import job not found');
        }
        $this->parkUpload($ctx, $job, $jobId);
        $applied = false;
        foreach ($this->factory->tenant('captainimport_steps', $ctx)->where(['job_id' => $jobId]) as $step) {
            if (in_array((string) $step['status'], ['done', 'done_with_errors'], true)) {
                $applied = true;
            }
        }
        if ($applied) {
            $this->apply->enqueueUndoAll($jobId);
        }

        return $this->cancel($jobId);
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

    /**
     * @param array<string, mixed> $job
     */
    private function parkUpload(TenantContext $ctx, array $job, string $jobId): void
    {
        $name = basename((string) ($job['source_label'] ?? ''));
        foreach ($this->factory->tenant('captainimport_uploads', $ctx)->where(['job_id' => $jobId]) as $row) {
            if ((string) $row['status'] === 'complete' && (string) $row['filename'] !== '') {
                $name = basename((string) $row['filename']);
            }
        }
        if ($name === '' || $name === '.' || $name === '..' || $name === 'backup.bin' || $name === 'upload.bin') {
            return;
        }
        $dest = $this->paths->inboxDir() . '/' . $name;
        if (is_file($dest)) {
            return;
        }
        $src = '';
        foreach ([$this->paths->uploadFile($jobId), $this->paths->jobDir($jobId) . '/' . $name] as $candidate) {
            if (is_file($candidate)) {
                $src = $candidate;
                break;
            }
        }
        if ($src === '') {
            return;
        }
        if (!@link($src, $dest)) {
            @copy($src, $dest);
        }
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
