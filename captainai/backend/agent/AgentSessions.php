<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainAi\Agent;

use CaptainPbx\CaptainCore\Database\Connection;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Http\NotFoundException;
use CaptainPbx\CaptainCore\Logging\AppLogger;
use CaptainPbx\CaptainCore\Notification\NotificationCenter;
use CaptainPbx\CaptainCore\Notification\NotificationSeverity;
use CaptainPbx\Modules\CaptainAi\Service\CaptainAiUsageService;
use CaptainPbx\Modules\CaptainAi\Service\CaptainAiVendorService;

/**
 * One row per AI call. The phone system prepares it, the agent bridge claims it once and reports how
 * it ended, then the phone system asks where the call goes. Anything unexpected means "else".
 */
final class AgentSessions
{
    /** Oldest agent bridge this code can work with. */
    public const MIN_BRIDGE = 2;

    public const MAX_PER_TENANT = 10;

    /** Seconds the bridge has to pick up a prepared session. */
    public const CLAIM_SECONDS = 20;

    private const MIN_GRANT = 60;

    /** Bridge needs a little longer than the call limit to stop cleanly. */
    private const GRACE = 60;

    private const TABLE = 'captainai_agent_sessions';

    /** Faults of this server or the vendor; these raise an alert. */
    private const FAULTS = ['bridge_down', 'bridge_lost', 'bridge_old', 'vendor_error', 'vendor_slow', 'no_vendor'];

    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly Connection $db,
        private readonly AgentService $agents,
        private readonly AgentMemory $memory,
        private readonly AgentQuality $quality,
        private readonly CaptainAiUsageService $usage,
        private readonly CaptainAiVendorService $vendors,
        private readonly NotificationCenter $notifications,
        private readonly AppLogger $log,
    ) {
    }

    /**
     * @param array{call_id: string, from: string, to?: string, test?: bool} $call test calls skip the number checks
     * @return array{session: string, reason: string, blocked?: bool} session is empty when the agent may not talk
     */
    public function prepare(TenantContext $ctx, string $agentId, array $call): array
    {
        $no = fn (string $reason): array => $this->refuse($ctx, $reason);
        $agent = $this->agents->row($ctx, $agentId);
        if ($agent === null || !(bool) $agent['enabled']) {
            return $no('agent_off');
        }
        $protection = AgentProtection::of($agent);
        $allowed = !empty($call['test']) || AgentProtection::listed($call['from'], $protection['allow_numbers']);
        if (!$allowed && AgentProtection::listed($call['from'], $protection['block_numbers'])) {
            return ['session' => '', 'reason' => 'blocked_number', 'blocked' => true];
        }
        if (!$allowed && $protection['repeat_calls'] > 0 && $call['from'] !== '' && $this->recentCalls($ctx, $call) >= $protection['repeat_calls']) {
            return ['session' => '', 'reason' => 'repeat_calls', 'blocked' => true];
        }
        $vendor = $this->vendors->agentCredentials();
        if ($vendor === null) {
            return $no('no_vendor');
        }
        $session = self::uuid();
        $records = $this->factory->tenant(self::TABLE, $ctx);
        $reason = 'limit';
        $ok = $this->usage->reserveUpTo((string) $ctx->tenantId(), (int) $agent['max_seconds'], self::MIN_GRANT, function (int $seconds) use ($records, $session, $agent, $vendor, $call, &$reason): bool {
            $live = $records->count([['status', 'IN', ['prepared', 'active']], ['prepared_at', '>=', gmdate('Y-m-d H:i:s', time() - 3600 - 2 * self::GRACE)]]);
            if ($live >= self::MAX_PER_TENANT) {
                $reason = 'busy';

                return false;
            }
            $records->insert([
                'session_id' => $session,
                'agent_id' => (string) $agent['id'],
                'agent_name' => (string) $agent['name'],
                'linkedid' => $call['call_id'] !== '' ? $call['call_id'] : null,
                'caller' => $call['from'],
                'caller_key' => AgentMemory::key($call['from']) ?: null,
                'called' => ($call['to'] ?? '') ?: null,
                'status' => 'prepared',
                'outcome' => '',
                'reason' => '',
                'granted_seconds' => $seconds,
                'seconds' => 0,
                'vendor' => $vendor['driver'],
                'vendor_model' => mb_substr((string) ($vendor['models']['think'] ?? ''), 0, 64),
                'vendor_request_id' => null,
                'caller_name' => '',
                'topic' => '',
                'summary' => null,
                'mail_status' => '',
                'mail_tries' => 0,
                'prepared_at' => gmdate('Y-m-d H:i:s'),
                'claimed_at' => null,
                'ended_at' => null,
            ]);

            return true;
        });

        return $ok ? ['session' => $session, 'reason' => ''] : $no($reason);
    }

    /**
     * Hands the session to the bridge, once.
     *
     * @return array<string, mixed>|null everything the bridge needs, including the vendor key (kept in memory there)
     */
    public function claim(string $session, int $bridgeVersion): ?array
    {
        $row = $this->bySession($session);
        if ($row === null) {
            return null;
        }
        $ctx = TenantContext::forTenant((string) $row['tenant_id']);
        if ($bridgeVersion < self::MIN_BRIDGE) {
            $this->finish($row, 'else', 'bridge_old', 0, null);

            return null;
        }
        $claimed = $this->db->execute(
            'UPDATE ' . self::TABLE . " SET status = 'active', claimed_at = ? WHERE session_id = ? AND status = 'prepared' AND prepared_at >= ?",
            [gmdate('Y-m-d H:i:s'), $session, gmdate('Y-m-d H:i:s', time() - self::CLAIM_SECONDS)],
        )->rowCount();
        if ($claimed !== 1) {
            return null;
        }
        $agent = $this->agents->row($ctx, (string) $row['agent_id']);
        $vendor = $this->vendors->agentCredentials();
        if ($agent === null || $vendor === null || $vendor['driver'] !== (string) $row['vendor']) {
            $this->finish($this->bySession($session) ?? $row, 'else', 'agent_off', 0, null);

            return null;
        }

        $protection = AgentProtection::of($agent);
        $known = ['prompt' => '', 'greeting' => '', 'name' => '', 'calls' => 0];
        try {
            $known = $this->memory->forCall($ctx, $agent, $row);
            $this->factory->tenant(self::TABLE, $ctx)->update((string) $row['id'], ['history_calls' => $known['calls'], 'caller_name' => $known['name']]);
        } catch (\Throwable $e) {
            // A call without history is better than no call.
            $this->log->error('captainai', 'agent', 'Caller history not read: ' . $e->getMessage(), ['tenant_id' => (string) $row['tenant_id']]);
        }

        return [
            'driver' => $vendor['driver'],
            'api_key' => $vendor['api_key'],
            'language' => (string) $agent['language'],
            'voice' => (string) $agent['voice'],
            'greeting' => $known['greeting'] !== '' ? $known['greeting'] : (string) $agent['greeting'],
            'models' => $vendor['models'],
            'transcript' => AgentMemory::of($agent)['transcript'],
            'prompt' => $agent['prompt'] . AgentService::faqPrompt($agent) . $known['prompt'] . "\n" . AgentTemplates::RULES . AgentMemory::askPrompt($agent, $row) . "\n- Speak the language with this code unless the caller asks for another: " . $agent['language'] . AgentProtection::prompt($protection),
            'protection' => AgentProtection::bridge($protection),
            'max_seconds' => (int) $row['granted_seconds'],
            'silence_seconds' => (int) $agent['silence_seconds'],
            'transfers' => array_map(
                static fn (array $t): array => ['key' => $t['key'], 'name' => $t['name'], 'when' => $t['when']],
                AgentService::transfers($agent),
            ),
        ];
    }

    /**
     * The bridge's report. Seconds is the time the vendor was connected.
     *
     * @param array<string, mixed> $about caller_name, topic, summary, urgency, transcript
     * @param mixed $quality what the bridge measured
     */
    public function end(string $session, string $outcome, string $reason, int $seconds, ?string $vendorRequestId, array $about = [], mixed $quality = null): void
    {
        $row = $this->bySession($session);
        if ($row === null || $row['status'] !== 'active') {
            return;
        }
        $seconds = max(0, min($seconds, (int) $row['granted_seconds'] + self::GRACE));
        $ctx = TenantContext::forTenant((string) $row['tenant_id']);
        $agent = $this->agents->row($ctx, (string) $row['agent_id']);
        if ($reason === 'too_long' && $agent !== null && (int) $row['granted_seconds'] < (int) $agent['max_seconds']) {
            $reason = 'minutes_used';
        }
        $text = static fn (string $k, int $n): string => mb_substr(AgentProtection::hideCards(trim(preg_replace('/[^\P{C}\n]+/u', ' ', mb_scrub(is_string($about[$k] ?? null) ? $about[$k] : '')) ?? '')), 0, $n);
        $summary = $text('summary', 2000);
        $this->factory->tenant(self::TABLE, $ctx)->update((string) $row['id'], [
            'caller_name' => $text('caller_name', 64) ?: (string) $row['caller_name'],
            'topic' => $text('topic', 64),
            'urgency' => in_array($about['urgency'] ?? '', ['low', 'normal', 'high'], true) ? $about['urgency'] : null,
            'transcript' => ($agent === null || AgentMemory::of($agent)['transcript']) && $text('transcript', 1) !== '' ? $text('transcript', 16000) : null,
            'summary' => $summary !== '' ? $summary : null,
            'mail_status' => $summary !== '' && (string) ($agent['notify_email'] ?? '') !== '' ? 'waiting' : '',
        ] + AgentQuality::columns($quality, self::word($reason)));
        $this->finish($row, self::outcome($outcome), self::word($reason), $seconds, $vendorRequestId);
        try {
            $this->memory->learn($ctx, $row, $text('caller_name', 64));
        } catch (\Throwable $e) {
            $this->log->error('captainai', 'agent', 'Caller not saved: ' . $e->getMessage(), ['tenant_id' => (string) $row['tenant_id']]);
        }
        if ($reason === 'threat') {
            $this->threat($row);
        }
    }

    /**
     * Where the call goes now. A session the bridge did not close means the bridge failed.
     *
     * @return array{outcome: string, reason: string, label: string} label is safe for the dialplan and phone screens
     */
    public function result(TenantContext $ctx, string $session): array
    {
        $row = $this->bySession($session);
        if ($row === null || (string) $row['tenant_id'] !== (string) $ctx->tenantId()) {
            return ['outcome' => 'else', 'reason' => 'error', 'label' => ''];
        }
        if ($row['status'] === 'prepared') {
            $this->finish($row, 'else', 'bridge_down', 0, null);
        } elseif ($row['status'] === 'active') {
            $this->finish($row, 'else', 'bridge_lost', $this->elapsed($row), null, true);
        }
        $row = $this->bySession($session) ?? $row;

        return ['outcome' => (string) $row['outcome'] ?: 'else', 'reason' => (string) $row['reason'] ?: 'error', 'label' => self::label($row)];
    }

    /** Closes rows whose call ended without a report, so held minutes are given back or counted. */
    public function closeStale(): int
    {
        $rows = $this->db->select(
            'SELECT * FROM ' . self::TABLE . " WHERE status IN ('prepared', 'active') AND prepared_at < ? ORDER BY prepared_at LIMIT 200",
            [gmdate('Y-m-d H:i:s', time() - 120)],
        );
        $n = 0;
        foreach ($rows as $row) {
            if ($row['status'] === 'prepared') {
                $this->finish($row, 'else', 'not_claimed', 0, null);
                ++$n;
            } elseif (strtotime((string) $row['claimed_at'] . ' UTC') + (int) $row['granted_seconds'] + self::GRACE < time()) {
                $this->finish($row, 'else', 'bridge_lost', (int) $row['granted_seconds'], null, true);
                ++$n;
            }
        }

        return $n;
    }

    /** @param array<string, mixed> $row */
    private function finish(array $row, string $outcome, string $reason, int $seconds, ?string $vendorRequestId, bool $estimated = false): void
    {
        $this->db->transactional(function () use ($row, $outcome, $reason, $seconds, $vendorRequestId, $estimated): void {
            $changed = $this->db->execute(
                'UPDATE ' . self::TABLE . " SET status = 'ended', outcome = ?, reason = ?, seconds = ?, vendor_request_id = ?, ended_at = ? WHERE session_id = ? AND status = ?",
                [$outcome, $reason, $seconds, $vendorRequestId !== null && $vendorRequestId !== '' ? substr($vendorRequestId, 0, 96) : null, gmdate('Y-m-d H:i:s'), (string) $row['session_id'], (string) $row['status']],
            )->rowCount();
            if ($changed !== 1 || $seconds <= 0) {
                return;
            }
            $this->usage->record((string) $row['tenant_id'], [
                'request_key' => 'agent:' . $row['session_id'],
                'feature' => 'voice_agent',
                'unit' => 'seconds',
                'quantity' => $seconds,
                'cap_seconds' => $seconds,
                'estimated' => $estimated,
                'result' => $estimated ? 'unknown' : (str_starts_with($reason, 'vendor_') ? 'failed' : 'success'),
                'vendor' => (string) $row['vendor'],
                'vendor_request_id' => $vendorRequestId,
                'vendor_row' => $this->vendors->agentPrices((string) $row['vendor']),
                'source_module' => 'captainai',
                'source_type' => 'agent_call',
                'source_id' => (string) $row['session_id'],
                'linkedid' => $row['linkedid'],
                'agent_id' => (string) $row['agent_id'],
            ]);
        });
        if (in_array($reason, self::FAULTS, true)) {
            $this->quality->failed((string) $row['session_id']);
            $this->fault((string) $row['tenant_id'], $reason);
        }
    }

    /** @return array{session: string, reason: string} */
    private function refuse(TenantContext $ctx, string $reason): array
    {
        if (in_array($reason, self::FAULTS, true)) {
            $this->fault((string) $ctx->tenantId(), $reason);
        }

        return ['session' => '', 'reason' => $reason];
    }

    /** @param array{call_id: string, from: string} $call one call that tries the agent twice counts once */
    private function recentCalls(TenantContext $ctx, array $call): int
    {
        $seen = [];
        foreach ($this->factory->tenant(self::TABLE, $ctx)->filter([['caller', '=', $call['from']], ['prepared_at', '>=', gmdate('Y-m-d H:i:s', time() - 60 * AgentProtection::REPEAT_MINUTES)]], 'prepared_at', 'DESC', 200) as $r) {
            $id = (string) $r['linkedid'];
            if ($id === '' || $id !== $call['call_id']) {
                $seen[$id !== '' ? $id : (string) $r['session_id']] = true;
            }
        }

        return count($seen);
    }

    /** @param array<string, mixed> $row */
    private function threat(array $row): void
    {
        try {
            $this->notifications->publish(
                'A caller made a threat',
                'Voice agent "' . $row['agent_name'] . '" ended a call from ' . ((string) $row['caller'] !== '' ? $row['caller'] : 'a hidden number') . '. Read the call details.',
                NotificationSeverity::Critical,
                'captainai',
                null,
                (string) $row['tenant_id'],
                'captainai',
                'captainai:threat:' . $row['session_id'],
                meta: ['href' => '/captain-ai-agents'],
            );
        } catch (\Throwable) {
        }
    }

    /** Alerts and logs never change where a call goes. */
    private function fault(string $tenantId, string $reason): void
    {
        try {
            $this->log->error('captainai', 'agent', 'Voice agent call went to its other path: ' . $reason, ['tenant_id' => $tenantId]);
            $this->notifications->publish(
                'A voice agent could not talk to a caller',
                'The call was sent to its other path (' . str_replace('_', ' ', $reason) . ').',
                NotificationSeverity::Warning,
                'captainai',
                null,
                $tenantId,
                'captainai',
                'captainai:agent:' . $tenantId . ':' . $reason . ':' . gmdate('YmdH'),
                meta: ['href' => '/captain-ai-agents'],
            );
        } catch (\Throwable) {
        }
    }

    /** @param array<string, mixed> $row */
    private function elapsed(array $row): int
    {
        $start = strtotime((string) $row['claimed_at'] . ' UTC');

        return $start === false ? 0 : max(0, min(time() - $start, (int) $row['granted_seconds']));
    }

    /** @return array<string, mixed>|null */
    private function bySession(string $session): ?array
    {
        if (preg_match('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/', $session) !== 1) {
            return null;
        }

        return $this->db->selectOne('SELECT * FROM ' . self::TABLE . ' WHERE session_id = ?', [$session]);
    }

    /**
     * Short text for the phone screen: who is calling and why.
     *
     * @param array<string, mixed> $row
     */
    private static function label(array $row): string
    {
        $parts = [];
        foreach (['caller_name', 'topic'] as $k) {
            $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', (string) $row[$k]);
            $v = trim(preg_replace('/[^A-Za-z0-9 .-]/', '', $ascii === false ? '' : $ascii) ?? '');
            if ($v !== '') {
                $parts[] = $v;
            }
        }

        return substr(implode(' - ', $parts), 0, 48);
    }

    /**
     * @param list<string> $linkedids
     * @return list<array<string, mixed>>
     */
    public function forCalls(TenantContext $ctx, array $linkedids): array
    {
        return $linkedids === [] ? [] : $this->factory->tenant(self::TABLE, $ctx)->filter([['linkedid', 'IN', $linkedids], ['status', '=', 'ended']], 'ended_at', 'ASC', 20);
    }

    /**
     * Calls of the last days. Totals and charts count every call in the period; the outcome filter only narrows the rows.
     *
     * @param array{agent?: string, outcome?: string, days?: int, q?: string, grade?: string} $filters the search only narrows the rows too
     * @return array<string, mixed>
     */
    public function report(TenantContext $ctx, array $filters, int $page, int $perPage = 25): array
    {
        $days = in_array($filters['days'] ?? 30, [7, 30, 90], true) ? (int) ($filters['days'] ?? 30) : 30;
        $first = gmdate('Y-m-d', time() - ($days - 1) * 86400);
        $where = " WHERE tenant_id = ? AND prepared_at >= ? AND status = 'ended'";
        $params = [(string) $ctx->tenantId(), $first . ' 00:00:00'];
        if (($filters['agent'] ?? '') !== '') {
            $where .= ' AND agent_id = ?';
            $params[] = (string) $filters['agent'];
        }
        $totals = ['transfer' => 0, 'finished' => 0, 'blocked' => 0, 'else' => 0];
        $byDay = [];
        for ($i = 0; $i < $days; ++$i) {
            $byDay[gmdate('Y-m-d', strtotime($first . ' UTC') + $i * 86400)] = 0;
        }
        $seconds = 0;
        $returning = 0;
        $agents = [];
        $reasons = [];
        foreach ($this->db->select(
            'SELECT SUBSTR(prepared_at, 1, 10) AS d, agent_id, MAX(agent_name) AS agent_name, outcome, reason, COUNT(*) AS n, SUM(seconds) AS s, SUM(CASE WHEN history_calls > 0 THEN 1 ELSE 0 END) AS k FROM ' . self::TABLE . $where
            . ' GROUP BY SUBSTR(prepared_at, 1, 10), agent_id, outcome, reason',
            $params,
        ) as $r) {
            $n = (int) $r['n'];
            $id = (string) $r['agent_id'];
            $totals[self::kind($r, $totals)] += $n;
            $seconds += (int) $r['s'];
            $returning += (int) $r['k'];
            if (isset($byDay[$r['d']])) {
                $byDay[$r['d']] += $n;
            }
            $reasons[(string) $r['reason']] = ($reasons[(string) $r['reason']] ?? 0) + $n;
            $agents[$id] = [
                'id' => $id,
                'name' => (string) $r['agent_name'],
                'calls' => ($agents[$id]['calls'] ?? 0) + $n,
                'seconds' => ($agents[$id]['seconds'] ?? 0) + (int) $r['s'],
            ];
        }
        arsort($reasons);
        usort($agents, static fn (array $a, array $b): int => $b['calls'] <=> $a['calls']);
        $topics = array_map(
            static fn (array $r): array => ['topic' => (string) $r['topic'], 'calls' => (int) $r['n']],
            $this->db->select('SELECT LOWER(topic) AS topic, COUNT(*) AS n FROM ' . self::TABLE . $where . " AND topic <> '' GROUP BY LOWER(topic) ORDER BY n DESC, topic LIMIT 6", $params),
        );

        $quality = $this->quality->report($where, $params, array_sum($totals));

        $outcome = (string) ($filters['outcome'] ?? '');
        $shown = array_sum($totals);
        if (isset($totals[$outcome])) {
            $shown = $totals[$outcome];
            $where .= $outcome === 'transfer' ? " AND outcome NOT IN ('finished', 'blocked', 'else')" : ' AND outcome = ?';
            if ($outcome !== 'transfer') {
                $params[] = $outcome;
            }
        }
        $grade = (string) ($filters['grade'] ?? '');
        if (in_array($grade, AgentQuality::GRADES, true)) {
            $where .= ' AND q_grade = ?';
            $params[] = $grade;
        } else {
            $grade = '';
        }
        $q = mb_substr(trim((string) ($filters['q'] ?? '')), 0, 64);
        if ($q !== '') {
            $where .= ' AND (' . implode(' OR ', array_map(static fn (string $c): string => $c . " LIKE ? ESCAPE '!'", ['caller', 'called', 'caller_name', 'topic', 'summary'])) . ')';
            array_push($params, ...array_fill(0, 5, AgentMemory::like($q)));
        }
        if ($q !== '' || $grade !== '') {
            $shown = (int) ($this->db->selectOne('SELECT COUNT(*) AS n FROM ' . self::TABLE . $where, $params)['n'] ?? 0);
        }
        $page = max(1, $page);
        $rows = $this->db->select('SELECT * FROM ' . self::TABLE . $where . ' ORDER BY prepared_at DESC, id DESC LIMIT ' . $perPage . ' OFFSET ' . (($page - 1) * $perPage), $params);

        return [
            'days' => $days,
            'totals' => $totals,
            'seconds' => $seconds,
            'returning' => $returning,
            'quality' => $quality,
            'by_day' => $byDay,
            'by_agent' => array_slice($agents, 0, 10),
            'by_reason' => array_map(static fn (string $k, int $n): array => ['reason' => $k, 'calls' => $n], array_map('strval', array_keys($reasons)), $reasons),
            'topics' => $topics,
            'total' => $shown,
            'page' => $page,
            'per_page' => $perPage,
            'rows' => array_map(static fn (array $r): array => self::present($r, $totals), $rows),
        ];
    }

    /**
     * @param array<string, mixed> $r
     * @param array<string, int> $known
     * @return array<string, mixed>
     */
    private static function present(array $r, array $known): array
    {
        return [
            'id' => (string) $r['id'],
            'at' => (string) $r['prepared_at'],
            'agent' => (string) $r['agent_name'],
            'caller' => (string) $r['caller'],
            'called' => (string) ($r['called'] ?? ''),
            'caller_name' => (string) $r['caller_name'],
            'topic' => (string) $r['topic'],
            'summary' => (string) ($r['summary'] ?? ''),
            'urgency' => (string) ($r['urgency'] ?? ''),
            'outcome' => self::kind($r, $known),
            'reason' => (string) $r['reason'],
            'seconds' => (int) $r['seconds'],
            'history' => (int) ($r['history_calls'] ?? 0),
            'quality' => AgentQuality::short($r),
        ];
    }

    /** @return array<string, mixed> one call with what was said */
    public function call(TenantContext $ctx, string $id): array
    {
        $r = $this->factory->tenant(self::TABLE, $ctx)->find($id);
        if ($r === null || $r['status'] !== 'ended') {
            throw new NotFoundException('Unknown call.');
        }

        return self::present($r, ['finished' => 0, 'blocked' => 0, 'else' => 0]) + ['transcript' => (string) ($r['transcript'] ?? ''), 'call_id' => (string) ($r['linkedid'] ?? ''), 'measured' => AgentQuality::details($r)];
    }

    /**
     * Transfers are saved under the key of their target.
     *
     * @param array<string, mixed> $row
     * @param array<string, int> $known
     */
    private static function kind(array $row, array $known): string
    {
        return isset($known[$row['outcome']]) ? (string) $row['outcome'] : 'transfer';
    }

    /** Texts and callers are kept as long as each organization chose. */
    public function forgetOld(): void
    {
        $this->memory->forgetOld();
    }

    /** The phone system's own line measurement arrives after the call. */
    public function addLineQuality(): void
    {
        $this->quality->addLines();
    }

    private static function outcome(string $o): string
    {
        return in_array($o, ['finished', 'blocked'], true) || preg_match('/^t[0-9a-f]{8}$/', $o) === 1 ? $o : 'else';
    }

    private static function word(string $s): string
    {
        return substr(preg_replace('/[^a-z0-9_]/', '', $s) ?? '', 0, 32) ?: 'unknown';
    }

    private static function uuid(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0F) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }
}
