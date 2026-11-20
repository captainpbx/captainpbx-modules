<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainRemind\Service;

use CaptainPbx\CaptainCore\Database\Clock;
use CaptainPbx\CaptainCore\Database\Connection;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\Ulid;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Http\NotFoundException;
use CaptainPbx\Modules\CaptainRemind\Engine\CallingGuard;
use CaptainPbx\Modules\CaptainRemind\Engine\Port\OutreachDispatcher;
use DateTimeImmutable;
use DateTimeZone;

final class ReminderService
{
    private const TABLE = 'captainremind_reminders';

    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly Connection $connection,
        private readonly TypeService $types,
        private readonly CaptainRemindSettingsService $settings,
        private readonly TouchPlanner $planner,
        private readonly OutreachDispatcher $dispatcher,
        private readonly StaffAlerts $alerts,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @param array<string, mixed> $query
     * @return array{items: list<array<string, mixed>>, total: int, page: int, per_page: int}
     */
    public function list(TenantContext $ctx, array $query): array
    {
        $page = max(1, (int) ($query['page'] ?? 1));
        $perPage = max(1, min(100, (int) ($query['per_page'] ?? 25)));
        $predicates = [];
        foreach (['type_id', 'response', 'outcome', 'attention'] as $k) {
            $v = trim((string) ($query[$k] ?? ''));
            if ($v !== '') {
                $predicates[] = [$k, '=', $v];
            }
        }
        $tz = (string) $this->settings->get($ctx)['timezone'];
        if (($from = trim((string) ($query['from'] ?? ''))) !== '') {
            $predicates[] = ['due_at', '>=', $this->toUtc($from . (strlen($from) === 10 ? ' 00:00' : ''), $tz)];
        }
        if (($to = trim((string) ($query['to'] ?? ''))) !== '') {
            $predicates[] = ['due_at', '<=', $this->toUtc($to . (strlen($to) === 10 ? ' 23:59:59' : ''), $tz)];
        }
        $q = trim((string) ($query['q'] ?? ''));
        $rows = $this->factory->tenant(self::TABLE, $ctx);
        $like = ['contact_name', 'external_id', 'provider', 'location', 'phones'];
        $dir = strtolower((string) ($query['order'] ?? 'asc')) === 'desc' ? 'DESC' : 'ASC';
        $items = $rows->filterPage($predicates, 'due_at', $dir, $perPage, ($page - 1) * $perPage, $like, $q);
        $total = $rows->filterPageCount($predicates, $like, $q);

        return [
            'items' => $this->decorate($ctx, $items),
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
        ];
    }

    /** @return array<string, mixed> */
    public function get(TenantContext $ctx, string $id): array
    {
        $row = $this->row($ctx, $id);
        $item = $this->decorate($ctx, [$row])[0];
        $item['timeline'] = $this->timeline($ctx, $row);

        return $item;
    }

    /** @param array<string, mixed> $payload */
    public function create(TenantContext $ctx, array $payload, string $source = 'manual'): array
    {
        $payload['source'] = (string) ($payload['source'] ?? $source);
        $fields = $this->normalize($ctx, $payload, null);
        $id = $this->factory->tenant(self::TABLE, $ctx)->insert($fields);
        $this->planner->replan($ctx, $id);

        return $this->get($ctx, $id);
    }

    /** @param array<string, mixed> $payload */
    public function update(TenantContext $ctx, string $id, array $payload): array
    {
        $current = $this->row($ctx, $id);
        $fields = $this->normalize($ctx, $payload, $current);
        $this->factory->tenant(self::TABLE, $ctx)->update($id, $fields);
        if (array_key_exists('due_at', $fields) && (string) $fields['due_at'] !== (string) $current['due_at']) {
            // A new time needs a new confirmation.
            $response = (string) ($current['response'] ?? '');
            if ($response !== '' && !in_array($response, TouchPlanner::CLOSED, true)) {
                $this->factory->tenant(self::TABLE, $ctx)->update($id, ['response' => null, 'response_at' => null]);
            }
        }
        $this->planner->replan($ctx, $id);

        return $this->get($ctx, $id);
    }

    /**
     * Create or update by the caller's own id (API and imports). Same input twice gives the same result.
     *
     * @param array<string, mixed> $payload
     * @return array{reminder: array<string, mixed>, created: bool}
     */
    public function upsert(TenantContext $ctx, string $source, string $externalId, array $payload): array
    {
        $source = $this->slugSource($source);
        $externalId = trim($externalId);
        if ($externalId === '' || mb_strlen($externalId) > 128) {
            throw new ValidationException(['external_id' => ['invalid']]);
        }
        $existing = $this->factory->tenant(self::TABLE, $ctx)->where(['source' => $source, 'external_id' => $externalId])[0] ?? null;
        $payload['source'] = $source;
        $payload['external_id'] = $externalId;
        if ($existing === null) {
            return ['reminder' => $this->create($ctx, $payload, $source), 'created' => true];
        }

        return ['reminder' => $this->update($ctx, (string) $existing['id'], $payload), 'created' => false];
    }

    public function delete(TenantContext $ctx, string $id): void
    {
        $this->row($ctx, $id);
        $touches = $this->factory->tenant('captainremind_touches', $ctx);
        foreach ($touches->where(['reminder_id' => $id]) as $t) {
            if ((string) ($t['last_attempt_id'] ?? '') !== '') {
                $this->dispatcher->cancel($ctx, (string) $t['last_attempt_id']);
            }
            $touches->forceDelete((string) $t['id']);
        }
        $this->factory->tenant(self::TABLE, $ctx)->forceDelete($id);
    }

    public function setPaused(TenantContext $ctx, string $id, bool $paused): array
    {
        $this->row($ctx, $id);
        $this->factory->tenant(self::TABLE, $ctx)->update($id, ['paused' => $paused ? 1 : 0]);
        $this->planner->replan($ctx, $id);

        return $this->get($ctx, $id);
    }

    public function recordOutcome(TenantContext $ctx, string $id, string $outcome, string $by): array
    {
        $row = $this->row($ctx, $id);
        $type = $this->types->get($ctx, (string) $row['type_id']);
        $allowed = array_column($type['outcomes'], 'key');
        if ($outcome !== '' && !in_array($outcome, $allowed, true)) {
            throw new ValidationException(['outcome' => ['unknown']]);
        }
        $this->factory->tenant(self::TABLE, $ctx)->update($id, [
            'outcome' => $outcome !== '' ? $outcome : null,
            'outcome_at' => $outcome !== '' ? $this->now() : null,
            'outcome_by' => $outcome !== '' ? mb_substr($by, 0, 190) : null,
        ]);

        return $this->get($ctx, $id);
    }

    public function markHandled(TenantContext $ctx, string $id, string $note, string $by): array
    {
        $row = $this->row($ctx, $id);
        $patch = ['handled_at' => $this->now()];
        if (trim($note) !== '') {
            $patch['notes'] = $this->appendNote((string) ($row['notes'] ?? ''), $note, $by);
        }
        $this->factory->tenant(self::TABLE, $ctx)->update($id, $patch);
        $this->alerts->resolved($id);

        return $this->get($ctx, $id);
    }

    public function addNote(TenantContext $ctx, string $id, string $note, string $by): array
    {
        $row = $this->row($ctx, $id);
        if (trim($note) === '') {
            throw new ValidationException(['note' => ['required']]);
        }
        $this->factory->tenant(self::TABLE, $ctx)->update($id, ['notes' => $this->appendNote((string) ($row['notes'] ?? ''), $note, $by)]);

        return $this->get($ctx, $id);
    }

    /**
     * Outcomes pushed in bulk by another system (attendance, payments).
     *
     * @param list<array<string, mixed>> $items
     * @return array{updated: int, errors: list<array<string, mixed>>}
     */
    public function outcomesBatch(TenantContext $ctx, array $items, string $by): array
    {
        $updated = 0;
        $errors = [];
        foreach (array_slice($items, 0, 1000) as $i => $item) {
            try {
                $id = (string) ($item['id'] ?? '');
                if ($id === '') {
                    $match = $this->factory->tenant(self::TABLE, $ctx)->where([
                        'source' => $this->slugSource((string) ($item['source'] ?? 'api')),
                        'external_id' => (string) ($item['external_id'] ?? ''),
                    ])[0] ?? null;
                    $id = $match !== null ? (string) $match['id'] : '';
                }
                if ($id === '') {
                    throw new NotFoundException('Reminder not found');
                }
                $this->recordOutcome($ctx, $id, (string) ($item['outcome'] ?? ''), $by);
                $updated++;
            } catch (\Throwable $e) {
                $errors[] = ['index' => $i, 'error' => $e instanceof ValidationException ? 'invalid_outcome' : $e->getMessage()];
            }
        }

        return ['updated' => $updated, 'errors' => $errors];
    }

    /**
     * CSV import after the browser has parsed the file and the admin matched the columns.
     *
     * @param list<array<string, mixed>> $rows
     * @param array<string, string> $mapping field => column name
     * @return array<string, mixed>
     */
    public function import(TenantContext $ctx, string $typeId, array $rows, array $mapping, bool $dryRun): array
    {
        $type = $this->types->get($ctx, $typeId);
        $errors = [];
        $created = 0;
        $updated = 0;
        $valid = 0;
        foreach (array_slice($rows, 0, 5000) as $i => $raw) {
            if (!is_array($raw)) {
                continue;
            }
            $payload = ['type_id' => $typeId, 'variables' => []];
            foreach ($mapping as $field => $column) {
                if (!is_string($column) || $column === '' || !array_key_exists($column, $raw)) {
                    continue;
                }
                $value = is_scalar($raw[$column]) ? trim((string) $raw[$column]) : '';
                if (str_starts_with((string) $field, 'var.')) {
                    $payload['variables'][substr((string) $field, 4)] = $value;
                } else {
                    $payload[(string) $field] = $value;
                }
            }
            try {
                $externalId = (string) ($payload['external_id'] ?? '');
                $this->normalize($ctx, $payload, null);
                $valid++;
                if ($dryRun) {
                    continue;
                }
                if ($externalId !== '') {
                    $result = $this->upsert($ctx, 'import', $externalId, $payload);
                    $result['created'] ? $created++ : $updated++;
                } else {
                    $this->create($ctx, $payload, 'import');
                    $created++;
                }
            } catch (ValidationException $e) {
                $errors[] = ['row' => $i + 2, 'errors' => $e->errors()];
            }
        }

        return [
            'type' => ['id' => $type['id'], 'name' => $type['name']],
            'total' => count($rows),
            'valid' => $valid,
            'created' => $created,
            'updated' => $updated,
            'dry_run' => $dryRun,
            'errors' => array_slice($errors, 0, 200),
        ];
    }

    /**
     * Front-desk view: everything that needs a person today.
     *
     * @return array<string, mixed>
     */
    public function overview(TenantContext $ctx): array
    {
        $settings = $this->settings->get($ctx);
        $tz = new DateTimeZone((string) $settings['timezone']);
        $localNow = $this->clock->now()->setTimezone($tz);
        $dayStart = $localNow->setTime(0, 0)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $dayEnd = $localNow->setTime(23, 59, 59)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $tomorrowEnd = $localNow->modify('+1 day')->setTime(23, 59, 59)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $tid = $ctx->tenantId();
        $count = fn (string $sql, array $p): int => (int) ($this->connection->selectOne($sql, $p)['c'] ?? 0);
        $now = $this->now();
        $monthAgo = $this->clock->now()->modify('-30 days')->format('Y-m-d H:i:s');

        $attention = $this->connection->select(
            'SELECT * FROM captainremind_reminders WHERE tenant_id = ? AND attention IS NOT NULL AND attention <> \'\''
            . ' AND handled_at IS NULL ORDER BY COALESCE(response_at, updated_at) DESC LIMIT 200',
            [$tid],
        );
        $outcomeNeeded = $this->connection->select(
            'SELECT * FROM captainremind_reminders WHERE tenant_id = ? AND outcome IS NULL AND due_at < ? AND due_at >= ?'
            . ' ORDER BY due_at DESC LIMIT 200',
            [$tid, $now, $monthAgo],
        );
        $upcoming = $this->factory->tenant(self::TABLE, $ctx)->filter(
            [['due_at', '>=', $dayStart], ['due_at', '<=', $tomorrowEnd]],
            'due_at',
            'ASC',
            200,
        );
        $nextCalls = $this->connection->select(
            'SELECT t.id, t.next_try_at, t.reminder_id, r.contact_name, r.type_id FROM captainremind_touches t'
            . ' JOIN captainremind_reminders r ON r.id = t.reminder_id AND r.tenant_id = t.tenant_id'
            . " WHERE t.tenant_id = ? AND t.state = 'planned' ORDER BY t.next_try_at ASC LIMIT 10",
            [$tid],
        );
        $typeNames = [];
        foreach ($this->types->list($ctx) as $t) {
            $typeNames[$t['id']] = $t['name'];
        }

        return [
            'timezone' => (string) $settings['timezone'],
            'paused' => (bool) $settings['paused'],
            'counters' => [
                'due_today' => $count('SELECT COUNT(*) AS c FROM captainremind_reminders WHERE tenant_id = ? AND due_at BETWEEN ? AND ?', [$tid, $dayStart, $dayEnd]),
                'confirmed_today' => $count(
                    'SELECT COUNT(*) AS c FROM captainremind_reminders WHERE tenant_id = ? AND due_at BETWEEN ? AND ? AND response IS NOT NULL',
                    [$tid, $dayStart, $dayEnd],
                ),
                'attention' => count($attention),
                'outcome_needed' => count($outcomeNeeded),
                'calls_today' => $count(
                    'SELECT COUNT(*) AS c FROM outreach_attempts WHERE tenant_id = ? AND is_test = 0 AND created_at >= ?',
                    [$tid, $dayStart],
                ),
                'queued' => $count("SELECT COUNT(*) AS c FROM captainremind_touches WHERE tenant_id = ? AND state = 'planned'", [$tid]),
            ],
            'attention' => $this->decorate($ctx, $attention),
            'outcome_needed' => $this->decorate($ctx, $outcomeNeeded),
            'upcoming' => $this->decorate($ctx, $upcoming),
            'next_calls' => array_map(static fn (array $r): array => [
                'reminder_id' => (string) $r['reminder_id'],
                'contact_name' => (string) $r['contact_name'],
                'type_name' => $typeNames[(string) $r['type_id']] ?? '',
                'at' => self::iso((string) $r['next_try_at']),
            ], $nextCalls),
        ];
    }

    /**
     * Adds type labels, call counts and a single status the screens can show as a chip.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    public function decorate(TenantContext $ctx, array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        $types = [];
        foreach ($this->types->list($ctx) as $t) {
            $types[$t['id']] = $t;
        }
        $ids = array_map(static fn (array $r): string => (string) $r['id'], $rows);
        $place = implode(',', array_fill(0, count($ids), '?'));
        $touchStats = [];
        foreach ($this->connection->select(
            'SELECT reminder_id, SUM(attempts) AS calls, MIN(CASE WHEN state = \'planned\' THEN next_try_at END) AS next_at,'
            . " SUM(CASE WHEN state = 'calling' THEN 1 ELSE 0 END) AS calling"
            . ' FROM captainremind_touches WHERE tenant_id = ? AND reminder_id IN (' . $place . ') GROUP BY reminder_id',
            [$ctx->tenantId(), ...$ids],
        ) as $s) {
            $touchStats[(string) $s['reminder_id']] = $s;
        }
        $now = $this->now();
        $out = [];
        foreach ($rows as $r) {
            $type = $types[(string) $r['type_id']] ?? null;
            $stats = $touchStats[(string) $r['id']] ?? [];
            $responseLabel = '';
            $positive = false;
            foreach ($type['keys'] ?? [] as $k) {
                if ((string) $k['response'] === (string) ($r['response'] ?? '')) {
                    $responseLabel = (string) $k['label'];
                    $positive = !empty($k['positive']);
                }
            }
            $outcomeLabel = '';
            $success = false;
            foreach ($type['outcomes'] ?? [] as $o) {
                if ((string) $o['key'] === (string) ($r['outcome'] ?? '')) {
                    $outcomeLabel = (string) $o['label'];
                    $success = !empty($o['success']);
                }
            }
            $status = match (true) {
                (string) ($r['outcome'] ?? '') !== '' => 'outcome',
                !empty($r['paused']) => 'paused',
                (string) ($r['response'] ?? '') !== '' => 'responded',
                (int) ($stats['calling'] ?? 0) > 0 => 'calling',
                ($stats['next_at'] ?? null) !== null => 'scheduled',
                (string) $r['due_at'] < $now => 'outcome_needed',
                default => 'no_calls',
            };
            $phones = json_decode((string) ($r['phones'] ?? '[]'), true);
            $vars = json_decode((string) ($r['variables'] ?? '{}'), true);
            $out[] = [
                'id' => (string) $r['id'],
                'source' => (string) $r['source'],
                'external_id' => (string) $r['external_id'],
                'type_id' => (string) $r['type_id'],
                'type_name' => (string) ($type['name'] ?? ''),
                'type_color' => (string) ($type['color'] ?? ''),
                'contact_name' => (string) $r['contact_name'],
                'phones' => is_array($phones) ? array_values($phones) : [],
                'email' => (string) ($r['email'] ?? ''),
                'escalation_phone' => (string) ($r['escalation_phone'] ?? ''),
                'due_at' => self::iso((string) $r['due_at']),
                'timezone' => (string) $r['timezone'],
                'variables' => is_array($vars) ? $vars : new \stdClass(),
                'provider' => (string) ($r['provider'] ?? ''),
                'location' => (string) ($r['location'] ?? ''),
                'language' => (string) ($r['language'] ?? ''),
                'response' => (string) ($r['response'] ?? ''),
                'response_label' => $responseLabel !== '' ? $responseLabel : (string) ($r['response'] ?? ''),
                'response_positive' => $positive,
                'response_at' => self::iso((string) ($r['response_at'] ?? '')),
                'outcome' => (string) ($r['outcome'] ?? ''),
                'outcome_label' => $outcomeLabel,
                'outcome_success' => $success,
                'outcome_at' => self::iso((string) ($r['outcome_at'] ?? '')),
                'outcome_by' => (string) ($r['outcome_by'] ?? ''),
                'outcomes' => $type['outcomes'] ?? [],
                'attention' => empty($r['handled_at']) ? (string) ($r['attention'] ?? '') : '',
                'handled_at' => self::iso((string) ($r['handled_at'] ?? '')),
                'consent' => (string) ($r['consent'] ?? 'unknown'),
                'notes' => (string) ($r['notes'] ?? ''),
                'paused' => !empty($r['paused']),
                'recurrence' => json_decode((string) ($r['recurrence'] ?? 'null'), true),
                'calls' => (int) ($stats['calls'] ?? 0),
                'next_call_at' => self::iso((string) ($stats['next_at'] ?? '')),
                'status' => $status,
                'outcome_needed' => (string) ($r['outcome'] ?? '') === '' && (string) $r['due_at'] < $now,
            ];
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $row
     * @return list<array<string, mixed>>
     */
    private function timeline(TenantContext $ctx, array $row): array
    {
        $events = [['at' => self::iso((string) $row['created_at']), 'kind' => 'created', 'text' => (string) $row['source']]];
        $touches = $this->factory->tenant('captainremind_touches', $ctx)->filter([['reminder_id', '=', (string) $row['id']]], 'due_at', 'ASC');
        $attemptIds = [];
        foreach ($touches as $t) {
            if ((string) $t['state'] === 'planned') {
                $events[] = ['at' => self::iso((string) $t['next_try_at']), 'kind' => 'planned', 'text' => (string) $t['purpose']];
            } elseif ((string) $t['state'] === 'skipped') {
                $events[] = ['at' => self::iso((string) $t['updated_at']), 'kind' => 'skipped', 'text' => (string) ($t['skip_reason'] ?? '')];
            }
        }
        $tags = array_map(static fn (array $t): string => 'remind:' . $t['id'], $touches);
        $tags[] = 'remind-esc:' . $row['id'];
        if ($tags !== []) {
            $place = implode(',', array_fill(0, count($tags), '?'));
            foreach ($this->connection->select(
                'SELECT id FROM outreach_attempts WHERE tenant_id = ? AND request_tag IN (' . $place . ')',
                [$ctx->tenantId(), ...$tags],
            ) as $a) {
                $attemptIds[] = (string) $a['id'];
            }
        }
        foreach ($this->dispatcher->attempts($ctx, $attemptIds) as $a) {
            $events[] = [
                'at' => self::iso((string) ($a['started_at'] ?? $a['created_at'])),
                'kind' => str_starts_with((string) $a['request_tag'], 'remind-esc:') ? 'escalation_call' : 'call',
                'number' => (string) $a['number'],
                'state' => (string) $a['state'],
                'result' => (string) ($a['result'] ?? ''),
                'keys' => (string) ($a['keys_pressed'] ?? ''),
                'amd' => (string) ($a['amd'] ?? ''),
                'seconds' => (int) ($a['seconds'] ?? 0),
                'linkedid' => (string) ($a['linkedid'] ?? ''),
            ];
        }
        if ((string) ($row['response_at'] ?? '') !== '') {
            $events[] = ['at' => self::iso((string) $row['response_at']), 'kind' => 'response', 'text' => (string) $row['response']];
        }
        if ((string) ($row['outcome_at'] ?? '') !== '') {
            $events[] = ['at' => self::iso((string) $row['outcome_at']), 'kind' => 'outcome', 'text' => (string) $row['outcome'], 'by' => (string) ($row['outcome_by'] ?? '')];
        }
        usort($events, static fn (array $a, array $b): int => strcmp((string) $a['at'], (string) $b['at']));

        return $events;
    }

    /**
     * @param array<string, mixed> $p
     * @param array<string, mixed>|null $current
     * @return array<string, mixed>
     */
    private function normalize(TenantContext $ctx, array $p, ?array $current): array
    {
        $e = [];
        $out = [];
        $settings = $this->settings->get($ctx);
        $has = static fn (string $k): bool => array_key_exists($k, $p);

        $typeId = (string) ($p['type_id'] ?? ($current['type_id'] ?? ''));
        $type = null;
        if ($typeId === '') {
            $e['type_id'][] = 'required';
        } else {
            try {
                $type = $this->types->get($ctx, $typeId);
            } catch (NotFoundException) {
                $e['type_id'][] = 'unknown';
            }
        }
        $out['type_id'] = $typeId;

        if ($current === null || $has('contact_name')) {
            $name = mb_substr(trim((string) ($p['contact_name'] ?? '')), 0, 128);
            if ($name === '') {
                $e['contact_name'][] = 'required';
            }
            $out['contact_name'] = $name;
        }
        if ($current === null || $has('phones') || $has('phone')) {
            $raw = $p['phones'] ?? ($p['phone'] ?? []);
            $list = is_array($raw) ? $raw : preg_split('/[,;\/|]+/', (string) $raw);
            $phones = [];
            foreach ($list ?: [] as $ph) {
                $n = CallingGuard::normalizeNumber((string) $ph);
                if ($n !== '' && CallingGuard::validNumber($n, 'pstn') && !in_array($n, $phones, true)) {
                    $phones[] = $n;
                }
            }
            if ($phones === []) {
                $e['phones'][] = 'required';
            }
            $out['phones'] = json_encode(array_slice($phones, 0, 3), JSON_THROW_ON_ERROR);
        }
        if ($has('email')) {
            $email = trim((string) $p['email']);
            if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                $e['email'][] = 'invalid';
            }
            $out['email'] = $email !== '' ? mb_substr($email, 0, 190) : null;
        }
        if ($has('escalation_phone')) {
            $n = CallingGuard::normalizeNumber((string) $p['escalation_phone']);
            if ($n !== '' && !CallingGuard::validNumber($n, 'pstn')) {
                $e['escalation_phone'][] = 'invalid';
            }
            $out['escalation_phone'] = $n !== '' ? $n : null;
        }
        $tz = trim((string) ($p['timezone'] ?? ($current['timezone'] ?? $settings['timezone'])));
        if (!in_array($tz, \DateTimeZone::listIdentifiers(), true)) {
            $e['timezone'][] = 'invalid';
            $tz = (string) $settings['timezone'];
        }
        $out['timezone'] = $tz;
        if ($current === null || $has('due_at') || $has('due_date')) {
            $rawDue = trim((string) ($p['due_at'] ?? ''));
            if ($rawDue === '' && $has('due_date')) {
                $rawDue = trim((string) $p['due_date'] . ' ' . (string) ($p['due_time'] ?? '09:00'));
            }
            $utc = $rawDue !== '' ? $this->toUtc($rawDue, $tz) : '';
            if ($utc === '') {
                $e['due_at'][] = $rawDue === '' ? 'required' : 'invalid';
            } else {
                $out['due_at'] = $utc;
            }
        }
        if ($current === null || $has('variables')) {
            $vars = is_array($p['variables'] ?? null) ? $p['variables'] : [];
            $clean = [];
            foreach ($type['variables'] ?? [] as $v) {
                $key = (string) $v['key'];
                $val = isset($vars[$key]) && is_scalar($vars[$key]) ? mb_substr(trim((string) $vars[$key]), 0, 200) : (isset($p[$key]) && is_scalar($p[$key]) ? mb_substr(trim((string) $p[$key]), 0, 200) : '');
                if ($val === '' && !empty($v['required'])) {
                    $e['variables.' . $key][] = 'required';
                }
                $clean[$key] = $val;
            }
            $out['variables'] = json_encode((object) $clean, JSON_THROW_ON_ERROR);
            $out['provider'] = ($clean['provider'] ?? '') !== '' ? mb_substr($clean['provider'], 0, 128) : null;
            $out['location'] = ($clean['location'] ?? '') !== '' ? mb_substr($clean['location'], 0, 128) : null;
        }
        if ($has('language')) {
            $lang = strtolower(trim((string) $p['language']));
            $out['language'] = preg_match('/^[a-z]{2}(-[a-z]{2})?$/', $lang) === 1 ? $lang : null;
        }
        if ($current === null || $has('consent')) {
            $consent = strtolower(trim((string) ($p['consent'] ?? 'unknown')));
            $out['consent'] = in_array($consent, ['yes', 'no', 'unknown'], true) ? $consent : (in_array($consent, ['1', 'true', 'y'], true) ? 'yes' : 'unknown');
        }
        if ($has('notes')) {
            $out['notes'] = mb_substr(trim((string) $p['notes']), 0, 4000) ?: null;
        }
        if ($has('paused')) {
            $out['paused'] = !empty($p['paused']) ? 1 : 0;
        }
        if ($has('recurrence')) {
            $r = is_array($p['recurrence']) ? $p['recurrence'] : null;
            $freq = (string) ($r['freq'] ?? '');
            if ($r !== null && in_array($freq, ['daily', 'weekdays', 'weekly', 'monthly'], true)) {
                $until = trim((string) ($r['until'] ?? ''));
                $out['recurrence'] = json_encode([
                    'freq' => $freq,
                    'interval' => max(1, min(12, (int) ($r['interval'] ?? 1))),
                    'until' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $until) === 1 ? $until : null,
                    'count' => max(0, min(366, (int) ($r['count'] ?? 0))) ?: null,
                ], JSON_THROW_ON_ERROR);
            } else {
                $out['recurrence'] = null;
            }
        } elseif ($current === null && is_array($type['rules']['recurrence'] ?? null)) {
            $out['recurrence'] = json_encode($type['rules']['recurrence'], JSON_THROW_ON_ERROR);
        }
        if ($current === null) {
            $out['source'] = $this->slugSource((string) ($p['source'] ?? 'manual'));
            $ext = trim((string) ($p['external_id'] ?? ''));
            $out['external_id'] = $ext !== '' ? mb_substr($ext, 0, 128) : Ulid::generate();
            $dup = $this->factory->tenant(self::TABLE, $ctx)->where(['source' => $out['source'], 'external_id' => $out['external_id']]);
            if ($dup !== []) {
                $e['external_id'][] = 'taken';
            }
            $out['next_spawned'] = 0;
            $out['paused'] = $out['paused'] ?? 0;
        }
        if ($e !== []) {
            throw new ValidationException($e);
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private function row(TenantContext $ctx, string $id): array
    {
        $row = $this->factory->tenant(self::TABLE, $ctx)->find($id);
        if ($row === null) {
            throw new NotFoundException('Reminder not found');
        }

        return $row;
    }

    private function slugSource(string $source): string
    {
        $s = strtolower(preg_replace('/[^A-Za-z0-9_-]/', '', $source) ?? '');

        return $s !== '' ? substr($s, 0, 32) : 'api';
    }

    /** Local "2026-12-02 09:30" in $tz (or any string with an offset) → UTC "Y-m-d H:i:s". */
    public function toUtc(string $value, string $tz): string
    {
        $value = str_replace('T', ' ', trim($value));
        try {
            $zone = new DateTimeZone($tz);
            $d = preg_match('/(Z|[+-]\d{2}:?\d{2})$/', $value) === 1 ? new DateTimeImmutable($value) : new DateTimeImmutable($value, $zone);
        } catch (\Throwable) {
            return '';
        }

        return $d->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    public static function iso(string $utc): string
    {
        if ($utc === '') {
            return '';
        }

        return substr(str_replace(' ', 'T', $utc), 0, 19) . 'Z';
    }

    private function appendNote(string $existing, string $note, string $by): string
    {
        $line = gmdate('Y-m-d H:i') . ' UTC · ' . $by . ': ' . trim($note);

        return mb_substr(trim($existing . "\n" . $line), -4000);
    }

    private function now(): string
    {
        return $this->clock->now()->format('Y-m-d H:i:s');
    }
}
