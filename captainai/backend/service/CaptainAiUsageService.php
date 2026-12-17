<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainAi\Service;

use CaptainPbx\CaptainCore\Database\Connection;
use CaptainPbx\CaptainCore\Database\Exception\DatabaseException;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Notification\NotificationCenter;
use CaptainPbx\CaptainCore\Notification\NotificationSeverity;

/**
 * One permanent record per vendor request. Monthly totals and caps are read from these records,
 * so nothing here updates or removes a row.
 */
final class CaptainAiUsageService
{
    public const FEATURES = ['transcription', 'speech', 'voice_agent'];

    public const RESULTS = ['success', 'failed', 'capped', 'unknown'];

    /** The work that counts minutes, with the column of its own monthly limit. Speech has no limit. */
    public const LIMITS = ['transcription' => 'transcription_minutes', 'voice_agent' => 'voice_agent_minutes'];

    private const TABLE = 'captainai_usage_records';

    private const PLATFORM = 'captainai_platform_settings';

    private const EXPORT_LIMIT = 50000;

    public function __construct(
        private readonly Connection $db,
        private readonly RecordsFactory $factory,
        private readonly NotificationCenter $notifications,
    ) {
    }

    /**
     * Saves one request. The same request key is saved once per organization; later calls do nothing.
     *
     * @param array{
     *   request_key: string, feature: string, unit: string, quantity: int, result: string,
     *   cap_seconds?: int, estimated?: bool, vendor?: string, model?: string, key_owner?: string,
     *   vendor_request_id?: ?string, source_module?: string,
     *   source_type?: string, source_id?: string, linkedid?: ?string, user_id?: ?string, agent_id?: ?string
     * } $u
     */
    public function record(string $tenantId, array $u): bool
    {
        $records = $this->factory->tenant(self::TABLE, TenantContext::forTenant($tenantId));
        $key = substr($u['request_key'], 0, 96);
        if ($records->count([['request_key', '=', $key]]) > 0) {
            return false;
        }
        $cut = static fn (string $k, int $n): string => mb_substr((string) ($u[$k] ?? ''), 0, $n);
        $opt = static fn (string $k, int $n): ?string => ($u[$k] ?? '') !== '' && ($u[$k] ?? null) !== null ? mb_substr((string) $u[$k], 0, $n) : null;
        $quantity = max(0, $u['quantity']);
        try {
            $records->insert([
                'request_key' => $key,
                'period' => gmdate('Ym'),
                'occurred_at' => gmdate('Y-m-d H:i:s'),
                'feature' => $cut('feature', 24),
                'unit' => $cut('unit', 16),
                'quantity' => $quantity,
                'cap_seconds' => max(0, (int) ($u['cap_seconds'] ?? 0)),
                'estimated' => !empty($u['estimated']) ? 1 : 0,
                'result' => in_array($u['result'], self::RESULTS, true) ? $u['result'] : 'unknown',
                'vendor' => $cut('vendor', 32),
                'model' => $cut('model', 64),
                'key_owner' => ($u['key_owner'] ?? '') === 'tenant' ? 'tenant' : 'platform',
                'vendor_request_id' => $opt('vendor_request_id', 96),
                'source_module' => $cut('source_module', 32),
                'source_type' => $cut('source_type', 32),
                'source_id' => $cut('source_id', 64),
                'linkedid' => $opt('linkedid', 64),
                'user_id' => $opt('user_id', 26),
                'agent_id' => $opt('agent_id', 26),
            ]);
        } catch (DatabaseException $e) {
            // Another worker may have saved the same request first.
            if ($records->count([['request_key', '=', $key]]) > 0) {
                return false;
            }
            throw $e;
        }
        if ((int) ($u['cap_seconds'] ?? 0) > 0 && isset(self::LIMITS[$u['feature']])) {
            $this->alertIfNearCap($tenantId, (string) $u['feature']);
            $this->alertIfPlatformNearCap((string) $u['feature']);
        }

        return true;
    }

    /** Minutes counted this month, in seconds: of one kind of work, or of all. */
    public function usedSeconds(string $tenantId, ?string $feature = null): int
    {
        $row = $this->db->selectOne(
            'SELECT COALESCE(SUM(cap_seconds), 0) AS s FROM ' . self::TABLE . ' WHERE tenant_id = ? AND period = ?' . ($feature !== null ? ' AND feature = ?' : ''),
            [$tenantId, gmdate('Ym'), ...($feature !== null ? [$feature] : [])],
        );

        return (int) ($row['s'] ?? 0);
    }

    /** @return array<string, int> cap seconds used this month per feature */
    public function usedByFeature(string $tenantId): array
    {
        $out = array_fill_keys(self::FEATURES, 0);
        foreach ($this->db->select('SELECT feature, SUM(cap_seconds) AS s FROM ' . self::TABLE . ' WHERE tenant_id = ? AND period = ? GROUP BY feature', [$tenantId, gmdate('Ym')]) as $r) {
            $out[(string) $r['feature']] = (int) $r['s'];
        }

        return $out;
    }

    /** Seconds held by work that is waiting or running. They go away with the job. */
    public function reservedSeconds(?string $tenantId, ?string $feature = null): int
    {
        $only = $tenantId !== null ? 'tenant_id = ? AND ' : '';
        $params = $tenantId !== null ? [$tenantId] : [];
        $seconds = 0;
        if ($feature !== 'voice_agent') {
            $seconds += (int) ($this->db->selectOne("SELECT COALESCE(SUM(reserved_seconds), 0) AS s FROM captainai_jobs WHERE {$only}status IN ('queued', 'processing')", $params)['s'] ?? 0);
        }
        if ($feature !== 'transcription') {
            $seconds += (int) ($this->db->selectOne("SELECT COALESCE(SUM(granted_seconds), 0) AS s FROM captainai_agent_sessions WHERE {$only}status IN ('prepared', 'active')", $params)['s'] ?? 0);
        }

        return $seconds;
    }

    /**
     * What every organization used in one month.
     *
     * @return array<string, array<string, int>> organization, then feature: seconds, or characters for speech
     */
    public function usedByTenant(string $period): array
    {
        $out = [];
        foreach ($this->db->select(
            "SELECT tenant_id, feature, SUM(CASE WHEN feature = 'speech' THEN quantity ELSE cap_seconds END) AS s FROM " . self::TABLE . ' WHERE period = ? GROUP BY tenant_id, feature',
            [$period],
        ) as $r) {
            $out[(string) $r['tenant_id']][(string) $r['feature']] = (int) $r['s'];
        }

        return $out;
    }

    /**
     * Monthly minutes for all organizations together, 0 for no limit. They always stop new work when reached.
     *
     * @return array<string, int>
     */
    public function platformMinutes(): array
    {
        $row = $this->db->selectOne('SELECT * FROM ' . self::PLATFORM . ' ORDER BY id LIMIT 1');

        return array_map(static fn (string $column): int => max(0, (int) ($row[$column] ?? 0)), self::LIMITS);
    }

    /** @param array<string, int> $minutes by feature; a feature that is left out keeps its limit */
    public function setPlatformMinutes(array $minutes): void
    {
        $data = [];
        foreach (self::LIMITS as $feature => $column) {
            if (isset($minutes[$feature])) {
                $data[$column] = max(0, min(100000000, $minutes[$feature]));
            }
        }
        $rows = $this->factory->system(self::PLATFORM);
        $existing = $rows->all()[0] ?? null;
        if ($existing === null) {
            $rows->insert($data + array_fill_keys(array_values(self::LIMITS), 0));
        } elseif ($data !== []) {
            $rows->update((string) $existing['id'], $data);
        }
    }

    public function platformUsedSeconds(string $feature): int
    {
        $row = $this->db->selectOne('SELECT COALESCE(SUM(cap_seconds), 0) AS s FROM ' . self::TABLE . ' WHERE period = ? AND feature = ?', [gmdate('Ym'), $feature]);

        return (int) ($row['s'] ?? 0);
    }

    /** Seconds the platform limit still allows, or null when there is none. */
    private function platformLeft(string $feature): ?int
    {
        $cap = $this->platformMinutes()[$feature] * 60;

        return $cap > 0 ? $cap - $this->platformUsedSeconds($feature) - $this->reservedSeconds(null, $feature) : null;
    }

    /** Holds the platform row so organizations cannot overrun the platform limit together. */
    private function lockPlatform(): void
    {
        if ($this->db->driver() === 'mysql') {
            $this->db->selectOne('SELECT id FROM ' . self::PLATFORM . ' ORDER BY id LIMIT 1 FOR UPDATE');
        }
    }

    /**
     * Checks the limits of one kind of work and runs $reserve while holding the platform and organization
     * rows, so two requests at once cannot both take the last minutes.
     */
    public function reserve(string $tenantId, string $feature, int $seconds, callable $reserve): bool
    {
        return $this->reserveUpTo($tenantId, $feature, $seconds, $seconds, static function () use ($reserve): bool {
            $reserve();

            return true;
        });
    }

    /**
     * Like reserve(), for work that can be cut short: grants what is left, up to $want.
     *
     * @param callable(int): bool $reserve gets the granted seconds; false refuses
     */
    public function reserveUpTo(string $tenantId, string $feature, int $want, int $least, callable $reserve): bool
    {
        $column = self::LIMITS[$feature];

        return $this->db->transactional(function () use ($tenantId, $feature, $column, $want, $least, $reserve): bool {
            $this->lockPlatform();
            $lock = $this->db->driver() === 'mysql' ? ' FOR UPDATE' : '';
            $row = $this->db->selectOne('SELECT entitled, hard_cap, ' . $column . ' FROM captainai_tenant_entitlements WHERE subject_tenant_id = ?' . $lock, [$tenantId]);
            if ($row === null || empty($row['entitled'])) {
                return false;
            }
            $cap = (int) $row[$column] * 60;
            if ($cap > 0 && !empty($row['hard_cap'])) {
                $want = min($want, $cap - $this->usedSeconds($tenantId, $feature) - $this->reservedSeconds($tenantId, $feature));
            }
            $left = $this->platformLeft($feature);
            if ($left !== null) {
                $want = min($want, $left);
            }

            return $want >= $least && $reserve($want);
        });
    }

    /**
     * @param array<string, mixed> $filters from, to, feature, result, source_module, user_id
     * @return array<string, mixed>
     */
    public function report(string $tenantId, array $filters, int $page = 1, int $perPage = 50): array
    {
        [$where, $params] = $this->where($tenantId, $filters);
        $perPage = max(1, min(100, $perPage));
        $page = max(1, $page);
        $total = (int) ($this->db->selectOne('SELECT COUNT(*) AS n FROM ' . self::TABLE . $where, $params)['n'] ?? 0);
        $rows = $this->db->select(
            'SELECT * FROM ' . self::TABLE . $where . ' ORDER BY occurred_at DESC, id DESC LIMIT ' . $perPage . ' OFFSET ' . (($page - 1) * $perPage),
            $params,
        );
        $groups = [];
        foreach ($this->db->select(
            'SELECT feature, source_module, vendor, model, unit, COUNT(*) AS requests, SUM(quantity) AS quantity, SUM(cap_seconds) AS cap_seconds,'
            . " SUM(CASE WHEN result <> 'success' THEN 1 ELSE 0 END) AS not_ok FROM " . self::TABLE . $where
            . ' GROUP BY feature, source_module, vendor, model, unit ORDER BY feature, source_module',
            $params,
        ) as $g) {
            foreach (['requests', 'quantity', 'cap_seconds', 'not_ok'] as $k) {
                $g[$k] = (int) $g[$k];
            }
            $groups[] = $g;
        }

        return [
            'groups' => $groups,
            'rows' => array_map(self::present(...), $rows),
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
        ];
    }

    /** @param array<string, mixed> $filters */
    public function csv(string $tenantId, array $filters): string
    {
        [$where, $params] = $this->where($tenantId, $filters);
        $cols = ['occurred_at', 'feature', 'result', 'quantity', 'unit', 'cap_seconds', 'estimated', 'vendor', 'model', 'key_owner', 'vendor_request_id', 'source_module', 'source_type', 'source_id', 'linkedid', 'user_id', 'agent_id', 'id'];
        $lines = [$cols];
        foreach ($this->db->select('SELECT * FROM ' . self::TABLE . $where . ' ORDER BY occurred_at DESC, id DESC LIMIT ' . self::EXPORT_LIMIT, $params) as $r) {
            $lines[] = array_map(static fn (string $c): string => self::cell((string) ($r[$c] ?? '')), $cols);
        }

        return self::lines($lines);
    }

    /** @param list<list<string>> $lines */
    public static function lines(array $lines): string
    {
        $out = fopen('php://temp', 'r+');
        if ($out === false) {
            return '';
        }
        foreach ($lines as $line) {
            fputcsv($out, $line, ',', '"', '');
        }
        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);

        return $csv;
    }

    /** Spreadsheets run cells that start with these characters as formulas. */
    public static function cell(string $v): string
    {
        return $v !== '' && str_contains("=+-@\t\r", $v[0]) ? "'" . $v : $v;
    }

    /**
     * @param array<string, mixed> $f
     * @return array{0: string, 1: list<string>}
     */
    private function where(string $tenantId, array $f): array
    {
        $sql = ['tenant_id = ?'];
        $params = [$tenantId];
        $day = static fn (mixed $v): ?string => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) === 1 ? $v : null;
        $sql[] = 'occurred_at >= ?';
        $params[] = ($day($f['from'] ?? null) ?? gmdate('Y-m-01')) . ' 00:00:00';
        if (($to = $day($f['to'] ?? null)) !== null) {
            $sql[] = 'occurred_at < ?';
            $params[] = gmdate('Y-m-d', strtotime($to . ' UTC') + 86400) . ' 00:00:00';
        }
        // Several features may be given, separated by commas. Unknown ones match nothing.
        $features = is_string($f['feature'] ?? null) ? array_slice(array_filter(array_map('trim', explode(',', $f['feature'])), static fn (string $v): bool => $v !== ''), 0, 8) : [];
        if ($features !== []) {
            $sql[] = 'feature IN (' . implode(', ', array_fill(0, count($features), '?')) . ')';
            array_push($params, ...$features);
        }
        foreach (['result', 'source_module', 'user_id'] as $k) {
            $v = is_string($f[$k] ?? null) ? trim($f[$k]) : '';
            if ($v !== '') {
                $sql[] = $k . ' = ?';
                $params[] = $v;
            }
        }

        return [' WHERE ' . implode(' AND ', $sql), $params];
    }

    /**
     * @param array<string, mixed> $r
     * @return array<string, mixed>
     */
    private static function present(array $r): array
    {
        return [
            'id' => (string) $r['id'],
            'occurred_at' => (string) $r['occurred_at'],
            'feature' => (string) $r['feature'],
            'result' => (string) $r['result'],
            'quantity' => (int) $r['quantity'],
            'unit' => (string) $r['unit'],
            'cap_seconds' => (int) $r['cap_seconds'],
            'estimated' => (bool) $r['estimated'],
            'vendor' => (string) $r['vendor'],
            'model' => (string) $r['model'],
            'key_owner' => (string) $r['key_owner'],
            'vendor_request_id' => $r['vendor_request_id'],
            'source_module' => (string) $r['source_module'],
            'source_type' => (string) $r['source_type'],
            'source_id' => (string) $r['source_id'],
            'linkedid' => $r['linkedid'],
            'user_id' => $r['user_id'],
            'agent_id' => $r['agent_id'],
        ];
    }

    private function alertIfPlatformNearCap(string $feature): void
    {
        try {
            $cap = $this->platformMinutes()[$feature] * 60;
            $level = self::level($this->platformUsedSeconds($feature), $cap);
            if ($level === 0) {
                return;
            }
            $work = self::work($feature);
            $this->notifications->publish(
                $work . ($level === 100 ? ': platform minutes are used up' : ': platform minutes are almost used up'),
                $level === 100
                    ? 'New work of this kind is stopped for every organization until next month or until the platform limit is raised.'
                    : 'More than 80% of this month\'s platform minutes are used.',
                $level === 100 ? NotificationSeverity::Critical : NotificationSeverity::Warning,
                'captainai',
                null,
                null,
                'captainai',
                'captainai:platform-cap:' . $feature . ':' . gmdate('Ym') . ':' . $level,
                meta: ['href' => '/captain-ai'],
            );
        } catch (\Throwable) {
        }
    }

    /** Alerts never break the request that was just counted. */
    private function alertIfNearCap(string $tenantId, string $feature): void
    {
        try {
            $ent = $this->db->selectOne('SELECT * FROM captainai_tenant_entitlements WHERE subject_tenant_id = ?', [$tenantId]);
            $level = self::level($this->usedSeconds($tenantId, $feature), (int) ($ent[self::LIMITS[$feature]] ?? 0) * 60);
            if ($level === 0) {
                return;
            }
            $work = self::work($feature);
            $stopped = $feature === 'voice_agent' ? 'Agents stop taking calls, and callers go to the fallback,' : 'New transcriptions are stopped';
            $this->notifications->publish(
                $work . ($level === 100 ? ' minutes are used up' : ' minutes are almost used up'),
                $level === 100
                    ? (!empty($ent['hard_cap']) ? $stopped . ' until next month or until the limit is raised.' : 'Work continues, but usage is above the monthly limit.')
                    : 'More than 80% of this month\'s minutes are used.',
                $level === 100 ? NotificationSeverity::Critical : NotificationSeverity::Warning,
                'captainai',
                null,
                $tenantId,
                'captainai',
                'captainai:cap:' . $feature . ':' . $tenantId . ':' . gmdate('Ym') . ':' . $level,
                meta: ['href' => $feature === 'voice_agent' ? '/captain-ai-agents?tab=report' : '/captain-ai-tenant'],
            );
        } catch (\Throwable) {
        }
    }

    /**
     * Two days from a filter as a start and an end (exclusive). Anything that is not a date is empty.
     *
     * @return array{0: string, 1: string}
     */
    public static function dates(string $from, string $to): array
    {
        $ok = static fn (string $d): bool => preg_match('/^(\d{4})-(\d\d)-(\d\d)$/', $d, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);

        return [$ok($from) ? $from . ' 00:00:00' : '', $ok($to) ? gmdate('Y-m-d 00:00:00', strtotime($to . ' UTC') + 86400) : ''];
    }

    /** 0 below 80% or without a limit, then 80, then 100. */
    private static function level(int $used, int $cap): int
    {
        return $cap <= 0 || $used < $cap * 0.8 ? 0 : ($used >= $cap ? 100 : 80);
    }

    private static function work(string $feature): string
    {
        return $feature === 'voice_agent' ? 'Voice agent' : 'Transcription';
    }
}
