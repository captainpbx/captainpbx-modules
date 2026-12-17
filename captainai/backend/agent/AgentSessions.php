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
use CaptainPbx\Modules\CaptainAi\Service\CaptainAiPolicy;
use CaptainPbx\Modules\CaptainAi\Service\CaptainAiUsageService;
use CaptainPbx\Modules\CaptainAi\Service\CaptainAiVendorService;

/**
 * One row per AI call. The phone system prepares it, the agent bridge claims it once and reports how
 * it ended, then the phone system asks where the call goes. Anything unexpected means "else".
 */
final class AgentSessions
{
    /** Oldest agent bridge this code can work with. */
    public const MIN_BRIDGE = 7;

    /** Calls at once in one organization, unless the platform set another number. */
    public const MAX_PER_TENANT = 10;

    /** Seconds the bridge has to pick up a prepared session. A recording notice may play first. */
    public const CLAIM_SECONDS = 45;

    private const MIN_GRANT = 60;

    /** Bridge needs a little longer than the call limit to stop cleanly. */
    private const GRACE = 60;

    private const TABLE = 'captainai_agent_sessions';

    /** Faults of this server or the vendor; these raise an alert. */
    private const FAULTS = ['bridge_down', 'bridge_lost', 'bridge_old', 'vendor_error', 'vendor_slow', 'too_slow', 'no_vendor', 'full'];

    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly Connection $db,
        private readonly AgentService $agents,
        private readonly AgentMemory $memory,
        private readonly AgentQuality $quality,
        private readonly CaptainAiUsageService $usage,
        private readonly CaptainAiVendorService $vendors,
        private readonly CaptainAiPolicy $policy,
        private readonly AgentJourney $journey,
        private readonly AgentLines $lines,
        private readonly AgentRecordings $recordings,
        private readonly AgentFaults $faults,
        private readonly NotificationCenter $notifications,
        private readonly AppLogger $log,
    ) {
    }

    /**
     * @param array{call_id: string, from: string, to?: string, test?: bool} $call test calls skip the number checks
     * @return array{session: string, reason: string, blocked?: bool, record?: bool} session is empty when the agent may not talk
     */
    public function prepare(TenantContext $ctx, string $agentId, array $call): array
    {
        $agent = $this->agents->row($ctx, $agentId);
        if ($agent === null) {
            return ['session' => '', 'reason' => 'agent_off'];
        }
        $no = fn (string $reason, bool $blocked = false): array => $this->refuse($ctx, $agent, $call, $reason, $blocked);
        if (!(bool) $agent['enabled']) {
            return $no('agent_off');
        }
        $protection = AgentProtection::of($agent);
        $allowed = !empty($call['test']) || AgentProtection::listed($call['from'], $protection['allow_numbers']);
        if (!$allowed && AgentProtection::listed($call['from'], $protection['block_numbers'])) {
            return $no('blocked_number', true);
        }
        if (!$allowed && $protection['repeat_calls'] > 0 && $call['from'] !== '' && $this->recentCalls($ctx, $call) >= $protection['repeat_calls']) {
            return $no('repeat_calls', true);
        }
        $vendor = $this->vendors->agentCredentials();
        if ($vendor === null) {
            return $no('no_vendor');
        }
        $session = self::uuid();
        $most = $this->policy->entitlement((string) $ctx->tenantId())['max_agent_calls'] ?? self::MAX_PER_TENANT;
        $records = $this->factory->tenant(self::TABLE, $ctx);
        $reason = 'limit';
        $ok = $this->usage->reserveUpTo((string) $ctx->tenantId(), 'voice_agent', (int) $agent['max_seconds'], self::MIN_GRANT, function (int $seconds) use ($records, $session, $agent, $vendor, $call, $most, &$reason): bool {
            $live = $records->count([['status', 'IN', ['prepared', 'active']], ['prepared_at', '>=', gmdate('Y-m-d H:i:s', time() - 3600 - 2 * self::GRACE)]]);
            if ($live >= $most) {
                $reason = 'busy';

                return false;
            }
            $records->insert([
                'status' => 'prepared',
                'granted_seconds' => $seconds,
                'vendor' => $vendor['driver'],
                'vendor_model' => mb_substr($vendor['vendor']->agentModel($vendor['settings']), 0, 64),
            ] + self::newRow($session, $agent, $call));

            return true;
        });

        return $ok ? ['session' => $session, 'reason' => '', 'record' => $this->recordings->wanted((string) $ctx->tenantId(), $agent)] : $no($reason);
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
        $vendors = $this->vendors->agentVendors();
        $vendor = $vendors[0] ?? null;
        if ($agent === null || $vendor === null || $vendor['driver'] !== (string) $row['vendor']) {
            $this->finish($this->bySession($session) ?? $row, 'else', 'agent_off', 0, null);

            return null;
        }

        $protection = AgentProtection::of($agent);
        $known = ['prompt' => '', 'greeting' => '', 'name' => '', 'calls' => 0];
        $before = ['prompt' => '', 'failed' => false, 'name' => ''];
        try {
            $before = $this->journey->sameCall($ctx, $agent, $row);
            $known = $this->memory->forCall($ctx, $agent, $row);
            $this->factory->tenant(self::TABLE, $ctx)->update((string) $row['id'], ['history_calls' => $known['calls'], 'caller_name' => $before['name'] !== '' ? $before['name'] : $known['name']]);
        } catch (\Throwable $e) {
            // A call without history is better than no call.
            $this->log->error('captainai', 'agent', 'Caller history not read: ' . $e->getMessage(), ['tenant_id' => (string) $row['tenant_id']]);
        }

        $transfers = array_map(
            static fn (array $t): array => ['key' => $t['key'], 'name' => $t['name'], 'when' => $t['when']],
            AgentService::transfers($agent),
        );
        // What the agent knows and may do. The same for every vendor.
        $spec = [
            'language' => (string) $agent['language'],
            'greeting' => $before['failed'] ? AgentHandoff::text($agent, 'back') : ($known['greeting'] !== '' ? $known['greeting'] : (string) $agent['greeting']),
            'transcript' => AgentMemory::of($agent)['transcript'],
            'prompt' => AgentDefaults::prompt(
                [(string) $agent['prompt'], $before['prompt'], AgentDefaults::aboutPrompt($agent), AgentService::faqPrompt($agent), $known['prompt']],
                $this->nowPrompt($ctx) . "\n" . AgentDefaults::RULES . AgentMemory::askPrompt($agent, $row) . "\n- Speak the language with this code unless the caller asks for another: " . $agent['language'] . AgentProtection::prompt($protection),
            ),
            'protection' => AgentProtection::bridge($protection),
            'max_seconds' => (int) $row['granted_seconds'],
            'silence_seconds' => (int) $agent['silence_seconds'],
            'transfers' => $transfers,
            'functions' => AgentActions::forCall($transfers, AgentProtection::bridge($protection)),
        ];

        $handoff = AgentHandoff::of($agent);
        $spec += [
            'max_wait_seconds' => $handoff['max_wait'],
            'slow_answers' => $handoff['slow_answers'],
            'resume_text' => AgentHandoff::text($agent, 'resume'),
            'clips' => ['wait' => $this->lines->samples($ctx, $agent, 'wait')],
            // The dialplan asks the bridge how the call ended, so the bridge need not wait for the database.
            'asks_bridge' => true,
            'standby' => array_values(array_filter(array_map(function (array $v): ?array {
                try {
                    return self::reach($v, $agent);
                } catch (\Throwable $e) {
                    $this->log->error('captainai', 'agent', 'Standby vendor ' . $v['driver'] . ' skipped: ' . $e->getMessage());

                    return null;
                }
            }, array_slice($vendors, 1, 2)))),
        ];

        // The spec wins on a clash.
        return $spec + self::reach($vendor, $agent);
    }

    /**
     * How to reach a vendor: its bridge adapter (driver), key and its own extras.
     *
     * @param array{driver: string, api_key: string, settings: array<string, string>, state: array<string, mixed>, vendor: \CaptainPbx\Modules\CaptainAi\Vendors\RunsVoiceAgents} $v
     * @param array<string, mixed> $agent row
     * @return array<string, mixed>
     */
    private static function reach(array $v, array $agent): array
    {
        return ['driver' => $v['driver'], 'api_key' => $v['api_key'], 'voice' => $v['vendor']->agentVoice((string) $agent['voice'], (string) $agent['language'])]
            + $v['vendor']->agentConnection($v['api_key'], $v['settings'], $v['state']);
    }

    /** Agents talk about "today" and "tomorrow". */
    private function nowPrompt(TenantContext $ctx): string
    {
        try {
            $zone = new \DateTimeZone((string) ($this->factory->global('tenants_tenants')->find((string) $ctx->tenantId())['timezone'] ?? '') ?: 'UTC');
        } catch (\Throwable) {
            $zone = new \DateTimeZone('UTC');
        }

        return "\nThe call started on " . (new \DateTimeImmutable('now', $zone))->format('l, j F Y, H:i') . ' (' . $zone->getName() . ').';
    }

    /**
     * A session as it starts, or a call the agent did not take.
     *
     * @param array<string, mixed> $agent row
     * @param array{call_id: string, from: string, to?: string, test?: bool} $call
     * @return array<string, mixed>
     */
    private static function newRow(string $session, array $agent, array $call): array
    {
        return [
            'session_id' => $session,
            'agent_id' => (string) $agent['id'],
            'agent_name' => (string) $agent['name'],
            'linkedid' => $call['call_id'] !== '' ? $call['call_id'] : null,
            'caller' => $call['from'],
            'caller_key' => AgentMemory::key($call['from']) ?: null,
            'called' => ($call['to'] ?? '') ?: null,
            'outcome' => '',
            'reason' => '',
            'granted_seconds' => 0,
            'seconds' => 0,
            'vendor' => '',
            'vendor_model' => '',
            'vendor_request_id' => null,
            'caller_name' => '',
            'topic' => '',
            'summary' => null,
            'mail_status' => '',
            'mail_tries' => 0,
            'prepared_at' => gmdate('Y-m-d H:i:s'),
            'claimed_at' => null,
            'ended_at' => null,
        ];
    }

    /**
     * The bridge's report. Seconds is the time the vendor was connected.
     *
     * @param array<string, mixed> $about caller_name, topic, summary, urgency, transcript
     * @param mixed $quality what the bridge measured
     * @param mixed $used every vendor connection: driver, seconds, request_id
     * @param mixed $events what happened and when, without words
     */
    public function end(string $session, string $outcome, string $reason, int $seconds, ?string $vendorRequestId, array $about = [], mixed $quality = null, mixed $used = null, mixed $events = null): void
    {
        $row = $this->bySession($session);
        if ($row === null) {
            return;
        }
        if ($row['status'] === 'prepared' && $reason === 'full') {
            $this->finish($row, 'else', 'full', 0, null);

            return;
        }
        // A report that comes after the call was written off still says what happened; its time stays the estimate.
        $late = $row['status'] === 'ended' && $row['reason'] === 'bridge_lost';
        if ($row['status'] !== 'active' && !$late) {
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
            'timeline' => ($list = AgentJourney::events($events)) !== [] ? json_encode($list, JSON_THROW_ON_ERROR) : null,
        ] + ($late ? ['outcome' => self::outcome($outcome), 'reason' => self::word($reason)] : []) + AgentQuality::columns($quality, self::word($reason)));
        if (!$late) {
            $this->finish($row, self::outcome($outcome), self::word($reason), $seconds, $vendorRequestId, false, self::used($used, $seconds));
        }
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
        // A dialplan from before the bridge answered for itself can get here just ahead of the report.
        for ($i = 0; $i < 4 && $row['status'] === 'active'; ++$i) {
            usleep(250000);
            $row = $this->bySession($session) ?? $row;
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
    private function finish(array $row, string $outcome, string $reason, int $seconds, ?string $vendorRequestId, bool $estimated = false, array $used = []): void
    {
        $used = $used !== [] ? $used : [['driver' => (string) $row['vendor'], 'seconds' => $seconds, 'request_id' => $vendorRequestId]];
        $this->db->transactional(function () use ($row, $outcome, $reason, $seconds, $vendorRequestId, $estimated, $used): void {
            $changed = $this->db->execute(
                'UPDATE ' . self::TABLE . " SET status = 'ended', outcome = ?, reason = ?, seconds = ?, vendor_request_id = ?, ended_at = ?, after_result = COALESCE(after_result, ?) WHERE session_id = ? AND status = ?",
                [$outcome, $reason, $seconds, $vendorRequestId !== null && $vendorRequestId !== '' ? substr($vendorRequestId, 0, 96) : null, gmdate('Y-m-d H:i:s'), AgentJourney::goesOn($outcome, (string) $row['linkedid']) ? 'waiting' : null, (string) $row['session_id'], (string) $row['status']],
            )->rowCount();
            if ($changed !== 1 || $seconds <= 0) {
                return;
            }
            foreach ($used as $i => $u) {
                $this->usage->record((string) $row['tenant_id'], [
                    'request_key' => 'agent:' . $row['session_id'] . ($i > 0 ? ':' . ($i + 1) : ''),
                    'feature' => 'voice_agent',
                    'unit' => 'seconds',
                    'quantity' => $u['seconds'],
                    'cap_seconds' => $u['seconds'],
                    'estimated' => $estimated,
                    'result' => $estimated ? 'unknown' : ($i < count($used) - 1 || str_starts_with($reason, 'vendor_') ? 'failed' : 'success'),
                    'vendor' => $u['driver'],
                    'vendor_request_id' => $u['request_id'],
                    'source_module' => 'captainai',
                    'source_type' => 'agent_call',
                    'source_id' => (string) $row['session_id'],
                    'linkedid' => $row['linkedid'],
                    'agent_id' => (string) $row['agent_id'],
                ]);
            }
            $last = $used[count($used) - 1]['driver'];
            if ($last !== (string) $row['vendor']) {
                // A standby vendor finished the call.
                $this->db->execute('UPDATE ' . self::TABLE . " SET vendor = ?, vendor_model = '' WHERE session_id = ?", [$last, (string) $row['session_id']]);
            }
        });
        if (in_array($reason, self::FAULTS, true)) {
            $this->quality->failed((string) $row['session_id']);
            $this->fault((string) $row['tenant_id'], $reason, AgentFaults::of($this->bySession((string) $row['session_id']) ?? [], $this->vendors)['words'] ?? '');
        }
    }

    /**
     * Vendor connections of one call. They may not add up to more than the checked total.
     *
     * @return list<array{driver: string, seconds: int, request_id: string|null}>
     */
    private static function used(mixed $in, int $seconds): array
    {
        $out = [];
        foreach (is_array($in) ? array_slice($in, 0, 4) : [] as $u) {
            $driver = is_string($u['driver'] ?? null) ? preg_replace('/[^a-z0-9_]/', '', $u['driver']) ?? '' : '';
            if ($driver === '') {
                continue;
            }
            $s = max(0, min($seconds, (int) ($u['seconds'] ?? 0)));
            $seconds -= $s;
            $out[] = ['driver' => substr($driver, 0, 32), 'seconds' => $s, 'request_id' => is_string($u['request_id'] ?? null) && $u['request_id'] !== '' ? substr($u['request_id'], 0, 96) : null];
        }

        return $out;
    }

    /**
     * A call the agent does not take is kept too, so reports show every caller.
     *
     * @param array<string, mixed> $agent row
     * @param array{call_id: string, from: string, to?: string, test?: bool} $call
     * @return array{session: string, reason: string, blocked?: bool}
     */
    private function refuse(TenantContext $ctx, array $agent, array $call, string $reason, bool $blocked): array
    {
        $outcome = $blocked ? 'blocked' : 'else';
        try {
            $this->factory->tenant(self::TABLE, $ctx)->insert([
                'status' => 'ended', 'outcome' => $outcome, 'reason' => $reason, 'ended_at' => gmdate('Y-m-d H:i:s'),
                'after_result' => AgentJourney::goesOn($outcome, $call['call_id']) ? 'waiting' : null,
            ] + self::newRow(self::uuid(), $agent, $call));
        } catch (\Throwable $e) {
            $this->log->error('captainai', 'agent', 'Refused call not saved: ' . $e->getMessage(), ['tenant_id' => (string) $ctx->tenantId()]);
        }
        if (in_array($reason, self::FAULTS, true)) {
            $this->fault((string) $ctx->tenantId(), $reason);
        }

        return ['session' => '', 'reason' => $reason] + ($blocked ? ['blocked' => true] : []);
    }

    /** @param array{call_id: string, from: string} $call one call that tries the agent twice counts once */
    private function recentCalls(TenantContext $ctx, array $call): int
    {
        $seen = [];
        foreach ($this->factory->tenant(self::TABLE, $ctx)->filter([['caller', '=', $call['from']], ['prepared_at', '>=', gmdate('Y-m-d H:i:s', time() - 60 * AgentProtection::REPEAT_MINUTES)]], 'prepared_at', 'DESC', 200) as $r) {
            if ($r['status'] === 'ended' && empty($r['claimed_at'])) {
                continue; // the agent never talked, so this does not count against the caller
            }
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
    private function fault(string $tenantId, string $reason, string $words = ''): void
    {
        try {
            $this->log->error('captainai', 'agent', 'Voice agent call went to its other path: ' . $reason, ['tenant_id' => $tenantId]);
            $this->notifications->publish(
                'A voice agent could not talk to a caller',
                'The call was sent to its other path (' . str_replace('_', ' ', $reason) . ').' . ($words !== '' ? ' The AI service said: ' . $words : ''),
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
     * @param array{agent?: string, outcome?: string, days?: int, q?: string, grade?: string, after?: string, from?: string, to?: string} $filters the search and the dates only narrow the rows too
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
        $secondsByDay = $byDay;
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
                $secondsByDay[$r['d']] += (int) $r['s'];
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

        // The same number of days right before this period.
        $before = $this->db->selectOne(
            'SELECT COUNT(*) AS n, COALESCE(SUM(seconds), 0) AS s FROM ' . self::TABLE . $where . ' AND prepared_at < ?',
            [$params[0], gmdate('Y-m-d', strtotime($first . ' UTC') - $days * 86400) . ' 00:00:00', ...array_slice($params, 2), $params[1]],
        );

        $quality = $this->quality->report($where, $params, array_sum($totals));
        $after = $this->journey->report($where, $params);

        // Dates of one's own choice replace the period in the list.
        [$from, $end] = CaptainAiUsageService::dates((string) ($filters['from'] ?? ''), (string) ($filters['to'] ?? ''));
        if ($from !== '' || $end !== '') {
            $params[1] = $from !== '' ? $from : '1970-01-01 00:00:00';
            if ($end !== '') {
                $where .= ' AND prepared_at < ?';
                $params[] = $end;
            }
        }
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
        $result = (string) ($filters['after'] ?? '');
        if (in_array($result, AgentJourney::RESULTS, true)) {
            $where .= ' AND after_result = ?';
            $params[] = $result;
        } else {
            $result = '';
        }
        $q = mb_substr(trim((string) ($filters['q'] ?? '')), 0, 64);
        if ($q !== '') {
            $where .= ' AND (' . implode(' OR ', array_map(static fn (string $c): string => $c . " LIKE ? ESCAPE '!'", ['caller', 'called', 'caller_name', 'topic', 'summary'])) . ')';
            array_push($params, ...array_fill(0, 5, AgentMemory::like($q)));
        }
        if ($q !== '' || $grade !== '' || $result !== '' || $from !== '' || $end !== '') {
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
            'after' => $after,
            'by_day' => $byDay,
            'seconds_by_day' => $secondsByDay,
            'before' => ['calls' => (int) ($before['n'] ?? 0), 'seconds' => (int) ($before['s'] ?? 0)],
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
            'after' => (string) ($r['after_result'] ?? ''),
            'after_why' => (string) ($r['after_why'] ?? ''),
            'after_wait' => ($r['after_result'] ?? '') === 'answered' ? AgentJourney::wait($r) : null,
        ];
    }

    /**
     * One call with what was said.
     *
     * @param string $id the call, or its session as usage records name it
     * @return array<string, mixed>
     */
    public function call(TenantContext $ctx, string $id): array
    {
        $calls = $this->factory->tenant(self::TABLE, $ctx);
        $r = strlen($id) === 36 ? $calls->filter([['session_id', '=', $id]], 'prepared_at', 'ASC', 1)[0] ?? null : $calls->find($id);
        if ($r === null || $r['status'] !== 'ended') {
            throw new NotFoundException('Unknown call.');
        }

        $sound = $this->recordings->find($ctx, (string) $r['session_id']);

        return self::present($r, ['finished' => 0, 'blocked' => 0, 'else' => 0]) + ['transcript' => (string) ($r['transcript'] ?? ''), 'recording_ms' => $sound['ms'] ?? null, 'call_id' => (string) ($r['linkedid'] ?? ''), 'measured' => AgentQuality::details($r), 'fault' => AgentFaults::of($r, $this->vendors)] + $this->story($ctx, $r);
    }

    /**
     * How a test call is going, so the person who started it sees what happened.
     *
     * @return array{state: string, id: string, outcome: string, reason: string, fault: array{vendor: string, cause: string, words: string}|null} state is waiting, talking or ended
     */
    public function testState(TenantContext $ctx, string $agentId, string $number, int $since): array
    {
        $r = $this->factory->tenant(self::TABLE, $ctx)->filter([['agent_id', '=', $agentId], ['caller', '=', $number], ['prepared_at', '>=', gmdate('Y-m-d H:i:s', $since)]], 'prepared_at', 'DESC', 1)[0] ?? null;
        if ($r === null || $r['status'] !== 'ended') {
            return ['state' => $r === null ? 'waiting' : 'talking', 'id' => '', 'outcome' => '', 'reason' => '', 'fault' => null];
        }

        return ['state' => 'ended', 'id' => (string) $r['id'], 'outcome' => self::kind($r, ['finished' => 0, 'blocked' => 0, 'else' => 0]), 'reason' => (string) $r['reason'], 'fault' => $this->faults->explain($r)];
    }

    /** The recording of one call. Null when there is none. */
    public function recording(TenantContext $ctx, string $id): ?string
    {
        $r = $this->factory->tenant(self::TABLE, $ctx)->find($id);

        return $r === null ? null : $this->recordings->find($ctx, (string) $r['session_id'])['path'] ?? null;
    }

    /**
     * What happened in this part of the call, and the other parts of the same call.
     *
     * @param array<string, mixed> $r
     * @return array{turns: list<array{who: string, text: string, at: int|null}>, timeline: list<array{0: int, 1: string, 2: string|int}>, parts: list<array<string, mixed>>}
     */
    private function story(TenantContext $ctx, array $r): array
    {
        $names = array_column(AgentService::transfers($this->agents->row($ctx, (string) $r['agent_id']) ?? []), 'name', 'key');
        $events = AgentJourney::events(json_decode((string) ($r['timeline'] ?? ''), true));
        foreach ($events as $i => [, $event, $detail]) {
            if ($event === 'action' && is_string($detail) && str_starts_with($detail, 'transfer_call:')) {
                $events[$i][2] = 'transfer_call:' . ($names[substr($detail, 14)] ?? '');
            }
        }
        $parts = (string) ($r['linkedid'] ?? '') === '' ? [$r] : $this->factory->tenant(self::TABLE, $ctx)->filter([['linkedid', '=', (string) $r['linkedid']]], 'prepared_at', 'ASC', 10);

        return [
            'turns' => AgentJourney::turns((string) ($r['transcript'] ?? ''), $events),
            'timeline' => array_values(array_filter($events, static fn (array $e): bool => $e[1] !== 'said')),
            'parts' => array_map(static fn (array $p): array => [
                'id' => (string) $p['id'],
                'at' => (string) $p['prepared_at'],
                'agent' => (string) $p['agent_name'],
                'outcome' => self::kind($p, ['finished' => 0, 'blocked' => 0, 'else' => 0]),
                'to' => (string) ($names[(string) $p['outcome']] ?? ''),
                'reason' => (string) $p['reason'],
                'seconds' => (int) $p['seconds'],
                'after' => (string) ($p['after_result'] ?? ''),
                'after_why' => (string) ($p['after_why'] ?? ''),
                'after_wait' => ($p['after_result'] ?? '') === 'answered' ? AgentJourney::wait($p) : null,
            ], $parts),
        ];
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

    public function explainFaults(): void
    {
        $this->faults->explainNew();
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
