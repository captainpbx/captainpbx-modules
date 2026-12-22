<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Ivr\Service;

use CaptainPbx\CaptainCore\Database\Connection;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Http\ListPage;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;

/**
 * Aggregate IVR reports from TENANT ivr_path_events (not CEL).
 */
final class IvrReportService
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly CurrentTenant $current,
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
        private readonly Connection $connection,
    ) {
    }

    /**
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    public function summary(array $query): array
    {
        $this->auth();
        [$where, $params] = $this->sqlWhere($query);
        $sql = 'SELECT '
            . 'COUNT(DISTINCT session_id) AS sessions, '
            . 'COUNT(*) AS steps, '
            . 'COUNT(DISTINCT linkedid) AS calls, '
            . 'SUM(CASE WHEN goal_reached = 1 THEN 1 ELSE 0 END) AS goal_steps, '
            . "SUM(CASE WHEN LOWER(outcome) = 'timeout' OR LOWER(input) = 't' THEN 1 ELSE 0 END) AS timeouts, "
            . "SUM(CASE WHEN LOWER(outcome) = 'invalid' OR LOWER(input) = 'i' THEN 1 ELSE 0 END) AS invalids, "
            . "SUM(CASE WHEN node_kind = 'menu' AND input IS NOT NULL AND input != '' AND LOWER(input) NOT IN ('t','i','timeout','invalid') THEN 1 ELSE 0 END) AS digit_presses "
            . 'FROM ' . $this->qi('ivr_path_events')
            . ($where !== '' ? ' WHERE ' . $where : '');
        $row = $this->connection->selectOne($sql, $params) ?? [];
        $sessions = (int) ($row['sessions'] ?? 0);
        $goals = $this->goalSessions($where, $params);
        $timeouts = (int) ($row['timeouts'] ?? 0);
        $invalids = (int) ($row['invalids'] ?? 0);
        $exits = $this->exitSessions($where, $params);
        $abandoned = $this->abandonedSessions($where, $params);

        return [
            'sessions' => $sessions,
            'calls' => (int) ($row['calls'] ?? 0),
            'steps' => (int) ($row['steps'] ?? 0),
            'digit_presses' => (int) ($row['digit_presses'] ?? 0),
            'timeouts' => $timeouts,
            'invalids' => $invalids,
            'goal_sessions' => $goals,
            'goal_rate' => $sessions > 0 ? round($goals / $sessions, 4) : 0.0,
            'exit_sessions' => $exits,
            'abandoned_sessions' => $abandoned,
            'timeout_rate' => $sessions > 0 ? round($timeouts / $sessions, 4) : 0.0,
            'invalid_rate' => $sessions > 0 ? round($invalids / $sessions, 4) : 0.0,
            'avg_steps' => $sessions > 0 ? round(((int) ($row['steps'] ?? 0)) / $sessions, 2) : 0.0,
        ];
    }

    /**
     * Click-to-open report templates (ops standard set).
     *
     * @return list<array{id: string, title: string, blurb: string, range: string}>
     */
    public function templates(): array
    {
        $this->auth();

        return [
            ['id' => 'overview', 'title' => 'IVR performance', 'blurb' => 'Sessions, goal rate, timeouts, and invalids at a glance.', 'range' => '7d'],
            ['id' => 'menu', 'title' => 'Menu analysis', 'blurb' => 'What callers pressed at each prompt, including timeout and invalid.', 'range' => '7d'],
            ['id' => 'funnel', 'title' => 'Drop-off funnel', 'blurb' => 'How many sessions reached each node, in walk order.', 'range' => '7d'],
            ['id' => 'timeouts', 'title' => 'Timeouts & invalids', 'blurb' => 'Prompt health: callers who waited too long or pressed a dead key.', 'range' => '7d'],
            ['id' => 'paths', 'title' => 'Path traversal', 'blurb' => 'Most common routes through the tree, start to exit.', 'range' => '7d'],
            ['id' => 'timing', 'title' => 'Node timing', 'blurb' => 'Time spent on each step (min / avg / max).', 'range' => '7d'],
            ['id' => 'exits', 'title' => 'Exits & goals', 'blurb' => 'Where callers left the IVR: destination, hangup, or still in tree.', 'range' => '7d'],
            ['id' => 'sessions', 'title' => 'Caller sessions', 'blurb' => 'Per-call path from first node to last, joined to CDR by linkedid.', 'range' => '7d'],
        ];
    }

    /**
     * Distinct path signatures (node labels + inputs).
     *
     * @param array<string, mixed> $query
     * @return list<array{signature: string, sessions: int, goals: int}>
     */
    public function paths(array $query): array
    {
        $this->auth();
        [$where, $params] = $this->sqlWhere($query);
        $sql = 'SELECT session_id, seq, entered_at, node_label, input, goal_reached FROM ' . $this->qi('ivr_path_events')
            . ($where !== '' ? ' WHERE ' . $where : '')
            . ' ORDER BY session_id ASC, seq ASC, entered_at ASC LIMIT 20000';
        $bySession = [];
        foreach ($this->connection->select($sql, $params) as $row) {
            $sid = (string) $row['session_id'];
            $label = trim((string) ($row['node_label'] ?? ''));
            $input = trim((string) ($row['input'] ?? ''));
            $part = $label !== '' ? $label : '(node)';
            if ($input !== '') {
                $part .= ' [' . $input . ']';
            }
            $bySession[$sid]['parts'][] = $part;
            $bySession[$sid]['goal'] = !empty($bySession[$sid]['goal']) || (int) ($row['goal_reached'] ?? 0) === 1;
        }
        $counts = [];
        foreach ($bySession as $row) {
            $sig = implode(' → ', $row['parts'] ?? []);
            if ($sig === '') {
                continue;
            }
            if (!isset($counts[$sig])) {
                $counts[$sig] = ['signature' => $sig, 'sessions' => 0, 'goals' => 0];
            }
            $counts[$sig]['sessions']++;
            if (!empty($row['goal'])) {
                $counts[$sig]['goals']++;
            }
        }
        $out = array_values($counts);
        usort($out, static function (array $a, array $b): int {
            return $b['sessions'] <=> $a['sessions'] ?: strcmp($a['signature'], $b['signature']);
        });

        return array_slice($out, 0, 50);
    }

    /**
     * Time on node (duration_ms stamped as the next step arrives).
     *
     * @param array<string, mixed> $query
     * @return list<array{node_id: string, node_label: string, node_kind: string, visits: int, sessions: int, avg_ms: int, min_ms: int, max_ms: int}>
     */
    public function timing(array $query): array
    {
        $this->auth();
        [$where, $params] = $this->sqlWhere($query);
        $extra = $this->qi('duration_ms') . ' IS NOT NULL';
        $whereSql = $where !== '' ? $where . ' AND ' . $extra : $extra;
        $sql = 'SELECT node_id, node_label, node_kind, COUNT(*) AS visits, COUNT(DISTINCT session_id) AS sessions, '
            . 'AVG(duration_ms) AS avg_ms, MIN(duration_ms) AS min_ms, MAX(duration_ms) AS max_ms '
            . 'FROM ' . $this->qi('ivr_path_events')
            . ' WHERE ' . $whereSql
            . ' GROUP BY node_id, node_label, node_kind '
            . ' ORDER BY avg_ms DESC, visits DESC '
            . ' LIMIT 100';
        $out = [];
        foreach ($this->connection->select($sql, $params) as $row) {
            $out[] = [
                'node_id' => (string) $row['node_id'],
                'node_label' => (string) $row['node_label'],
                'node_kind' => (string) $row['node_kind'],
                'visits' => (int) $row['visits'],
                'sessions' => (int) $row['sessions'],
                'avg_ms' => (int) round((float) ($row['avg_ms'] ?? 0)),
                'min_ms' => (int) ($row['min_ms'] ?? 0),
                'max_ms' => (int) ($row['max_ms'] ?? 0),
            ];
        }

        return $out;
    }

    /**
     * Last step per session - where the walk ended.
     *
     * @param array<string, mixed> $query
     * @return list<array{outcome: string, input: string, label: string, sessions: int}>
     */
    public function exits(array $query): array
    {
        $this->auth();
        [$where, $params] = $this->sqlWhere($query);
        $sql = 'SELECT session_id, seq, entered_at, outcome, input, node_label FROM ' . $this->qi('ivr_path_events')
            . ($where !== '' ? ' WHERE ' . $where : '')
            . ' ORDER BY session_id ASC, seq ASC, entered_at ASC LIMIT 20000';
        $last = [];
        foreach ($this->connection->select($sql, $params) as $row) {
            $last[(string) $row['session_id']] = $row;
        }
        $counts = [];
        foreach ($last as $row) {
            $key = (string) ($row['outcome'] ?? '') . "\n" . (string) ($row['input'] ?? '') . "\n" . (string) ($row['node_label'] ?? '');
            if (!isset($counts[$key])) {
                $counts[$key] = [
                    'outcome' => (string) ($row['outcome'] ?? ''),
                    'input' => (string) ($row['input'] ?? ''),
                    'label' => (string) ($row['node_label'] ?? ''),
                    'sessions' => 0,
                ];
            }
            $counts[$key]['sessions']++;
        }
        $out = array_values($counts);
        usort($out, static fn (array $a, array $b): int => $b['sessions'] <=> $a['sessions']);

        return array_slice($out, 0, 50);
    }

    /**
     * What callers pressed in each menu, and what each script or dialplan step answered.
     *
     * @param array<string, mixed> $query
     * @return list<array{node_id: string, node_label: string, node_kind: string, input: string, presses: int}>
     */
    public function digits(array $query): array
    {
        $this->auth();
        [$where, $params] = $this->sqlWhere($query);
        $extra = "node_kind IN ('menu', 'agi', 'dialplan') AND input IS NOT NULL AND input != ''";
        $whereSql = $where !== '' ? $where . ' AND ' . $extra : $extra;
        $sql = 'SELECT node_id, node_label, node_kind, input, COUNT(*) AS presses '
            . 'FROM ' . $this->qi('ivr_path_events')
            . ' WHERE ' . $whereSql
            . ' GROUP BY node_id, node_label, node_kind, input '
            . ' ORDER BY presses DESC, node_label ASC, input ASC '
            . ' LIMIT 200';
        $out = [];
        foreach ($this->connection->select($sql, $params) as $row) {
            $out[] = [
                'node_id' => (string) $row['node_id'],
                'node_label' => (string) $row['node_label'],
                'node_kind' => (string) $row['node_kind'],
                'input' => (string) $row['input'],
                'presses' => (int) $row['presses'],
            ];
        }

        return $out;
    }

    /**
     * Drop-off funnel: visits per node (first-seen order by avg seq).
     *
     * @param array<string, mixed> $query
     * @return list<array{node_id: string, node_label: string, node_kind: string, visits: int, sessions: int}>
     */
    public function funnel(array $query): array
    {
        $this->auth();
        [$where, $params] = $this->sqlWhere($query);
        $sql = 'SELECT node_id, node_label, node_kind, COUNT(*) AS visits, COUNT(DISTINCT session_id) AS sessions, '
            . 'AVG(seq) AS avg_seq '
            . 'FROM ' . $this->qi('ivr_path_events')
            . ($where !== '' ? ' WHERE ' . $where : '')
            . ' GROUP BY node_id, node_label, node_kind '
            . ' ORDER BY avg_seq ASC, visits DESC '
            . ' LIMIT 100';
        $out = [];
        foreach ($this->connection->select($sql, $params) as $row) {
            $out[] = [
                'node_id' => (string) $row['node_id'],
                'node_label' => (string) $row['node_label'],
                'node_kind' => (string) $row['node_kind'],
                'visits' => (int) $row['visits'],
                'sessions' => (int) $row['sessions'],
            ];
        }

        return $out;
    }

    /**
     * Recent IVR sessions (one row per session_id).
     *
     * @param array<string, mixed> $query
     * @return array{items: list<array<string, mixed>>, total: int|null, page: int, per_page: int, page_count: int|null, has_more: bool}
     */
    public function sessions(array $query): array
    {
        $this->auth();
        $perPage = ListPage::perPage($query['per_page'] ?? 25);
        $window = ListPage::window(ListPage::page($query['page'] ?? 1), $perPage);
        $page = $window['page'];
        $offset = $window['offset'];
        [$where, $params] = $this->sqlWhere($query);
        $inner = 'SELECT session_id, linkedid, flow_id, MIN(entered_at) AS started_at, MAX(entered_at) AS last_at, '
            . 'COUNT(*) AS steps, MAX(goal_reached) AS goal_reached, MAX(seq) AS max_seq '
            . 'FROM ' . $this->qi('ivr_path_events')
            . ($where !== '' ? ' WHERE ' . $where : '')
            . ' GROUP BY session_id, linkedid, flow_id';
        $sql = 'SELECT s.session_id, s.linkedid, s.flow_id, s.started_at, s.last_at, s.steps, s.goal_reached, '
            . 'last.node_label AS last_label, last.outcome AS last_outcome, last.input AS last_input '
            . 'FROM (' . $inner . ') s INNER JOIN ' . $this->qi('ivr_path_events') . ' last '
            . 'ON last.session_id = s.session_id AND last.seq = s.max_seq '
            . ' ORDER BY s.started_at DESC '
            . ' LIMIT ' . ($perPage + 1) . ' OFFSET ' . $offset;
        $raw = [];
        foreach ($this->connection->select($sql, $params) as $row) {
            $raw[] = [
                'session_id' => (string) $row['session_id'],
                'linkedid' => (string) $row['linkedid'],
                'flow_id' => (string) $row['flow_id'],
                'started_at' => (string) ($row['started_at'] ?? ''),
                'last_at' => (string) ($row['last_at'] ?? ''),
                'steps' => (int) ($row['steps'] ?? 0),
                'goal_reached' => (int) ($row['goal_reached'] ?? 0) === 1,
                'last_label' => (string) ($row['last_label'] ?? ''),
                'last_outcome' => (string) ($row['last_outcome'] ?? ''),
                'last_input' => (string) ($row['last_input'] ?? ''),
            ];
        }
        $sliced = ListPage::slice($raw, $perPage);
        $totals = ListPage::totals(null, $page, $perPage, count($sliced['items']), $sliced['has_more'], $window['capped']);

        return [
            'items' => $sliced['items'],
            'total' => $totals['total'],
            'page' => $page,
            'per_page' => $perPage,
            'page_count' => $totals['page_count'],
            'has_more' => $sliced['has_more'],
        ];
    }

    /**
     * Full path for one linkedid (cradle) or session.
     *
     * @return list<array<string, mixed>>
     */
    public function path(?string $linkedid, ?string $sessionId): array
    {
        $this->auth();
        $ctx = $this->current->requireTenant();
        $predicates = [];
        if ($linkedid !== null && $linkedid !== '') {
            $predicates[] = ['linkedid', '=', $linkedid];
        }
        if ($sessionId !== null && $sessionId !== '') {
            $predicates[] = ['session_id', '=', $sessionId];
        }
        if ($predicates === []) {
            return [];
        }
        $rows = $this->factory->tenant('ivr_path_events', $ctx)->filter($predicates, 'seq', 'ASC', 500);

        return array_map(fn (array $row): array => $this->publicStep($row), $rows);
    }

    private function auth(): void
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'ivr.reports');
    }

    /**
     * @param array<string, mixed> $query
     * @return array{0: string, 1: list<mixed>}
     */
    private function sqlWhere(array $query): array
    {
        $tid = $this->current->requireTenant()->tenantId();
        $clauses = [$this->qi('tenant_id') . ' = ?'];
        $params = [$tid];
        if (isset($query['flow_id']) && is_string($query['flow_id']) && $query['flow_id'] !== '') {
            $clauses[] = $this->qi('flow_id') . ' = ?';
            $params[] = $query['flow_id'];
        }
        if (isset($query['from']) && is_string($query['from']) && $query['from'] !== '') {
            $clauses[] = $this->qi('entered_at') . ' >= ?';
            $params[] = $query['from'];
        }
        if (isset($query['to']) && is_string($query['to']) && $query['to'] !== '') {
            $clauses[] = $this->qi('entered_at') . ' <= ?';
            $params[] = $query['to'];
        }
        if (isset($query['linkedid']) && is_string($query['linkedid']) && $query['linkedid'] !== '') {
            $clauses[] = $this->qi('linkedid') . ' = ?';
            $params[] = $query['linkedid'];
        }

        return [implode(' AND ', $clauses), $params];
    }

    /**
     * @param list<mixed> $params
     */
    private function goalSessions(string $where, array $params): int
    {
        $sql = 'SELECT COUNT(DISTINCT session_id) AS c FROM ' . $this->qi('ivr_path_events')
            . ' WHERE ' . ($where !== '' ? $where . ' AND ' : '') . 'goal_reached = 1';

        return (int) (($this->connection->selectOne($sql, $params)['c'] ?? 0));
    }

    /**
     * @param list<mixed> $params
     */
    private function exitSessions(string $where, array $params): int
    {
        $sql = 'SELECT COUNT(DISTINCT session_id) AS c FROM ' . $this->qi('ivr_path_events')
            . ' WHERE ' . ($where !== '' ? $where . ' AND ' : '') . "LOWER(outcome) = 'exit'";

        return (int) (($this->connection->selectOne($sql, $params)['c'] ?? 0));
    }

    /**
     * @param list<mixed> $params
     */
    private function abandonedSessions(string $where, array $params): int
    {
        $sql = 'SELECT COUNT(DISTINCT session_id) AS c FROM ' . $this->qi('ivr_path_events')
            . ' WHERE ' . ($where !== '' ? $where . ' AND ' : '')
            . "(LOWER(outcome) = 'timeout' OR LOWER(input) IN ('t','timeout'))";

        return (int) (($this->connection->selectOne($sql, $params)['c'] ?? 0));
    }

    private function qi(string $name): string
    {
        return $this->connection->quoteIdentifier($name);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function publicStep(array $row): array
    {
        unset($row['tenant_id']);
        $row['goal_reached'] = (bool) ($row['goal_reached'] ?? false);

        return $row;
    }
}
