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
        if ((int) ($u['cap_seconds'] ?? 0) > 0) {
            $this->alertIfNearCap($tenantId);
            $this->alertIfPlatformNearCap();
        }

        return true;
    }

    public function usedSeconds(string $tenantId, ?string $period = null): int
    {
        $row = $this->db->selectOne(
            'SELECT COALESCE(SUM(cap_seconds), 0) AS s FROM ' . self::TABLE . ' WHERE tenant_id = ? AND period = ?',
            [$tenantId, $period ?? gmdate('Ym')],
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
    public function reservedSeconds(?string $tenantId): int
    {
        $only = $tenantId !== null ? 'tenant_id = ? AND ' : '';
        $params = $tenantId !== null ? [$tenantId] : [];
        $row = $this->db->selectOne(
            "SELECT COALESCE(SUM(reserved_seconds), 0) AS s FROM captainai_jobs WHERE {$only}status IN ('queued', 'processing')",
            $params,
        );

        $calls = $this->db->selectOne(
            "SELECT COALESCE(SUM(granted_seconds), 0) AS s FROM captainai_agent_sessions WHERE {$only}status IN ('prepared', 'active')",
            $params,
        );

        return (int) ($row['s'] ?? 0) + (int) ($calls['s'] ?? 0);
    }

    /** @return array<string, int> used seconds this month per organization */
    public function usedByTenant(): array
    {
        $out = [];
        foreach ($this->db->select('SELECT tenant_id, SUM(cap_seconds) AS s FROM ' . self::TABLE . ' WHERE period = ? GROUP BY tenant_id', [gmdate('Ym')]) as $r) {
            $out[(string) $r['tenant_id']] = (int) $r['s'];
        }

        return $out;
    }

    /** Monthly minutes for all organizations together, 0 for no limit. Always stops new work when reached. */
    public function platformCapMinutes(): int
    {
        $row = $this->db->selectOne('SELECT monthly_minute_cap FROM ' . self::PLATFORM . ' ORDER BY id LIMIT 1');

        return max(0, (int) ($row['monthly_minute_cap'] ?? 0));
    }

    public function setPlatformCapMinutes(int $minutes): void
    {
        $minutes = max(0, min(100000000, $minutes));
        $rows = $this->factory->system(self::PLATFORM);
        $existing = $rows->all()[0] ?? null;
        if ($existing === null) {
            $rows->insert(['monthly_minute_cap' => $minutes]);
        } else {
            $rows->update((string) $existing['id'], ['monthly_minute_cap' => $minutes]);
        }
    }

    /** @return array{monthly_minute_cap: int, used_seconds: int, reserved_seconds: int} */
    public function platformUsage(): array
    {
        return [
            'monthly_minute_cap' => $this->platformCapMinutes(),
            'used_seconds' => $this->platformUsedSeconds(),
            'reserved_seconds' => $this->reservedSeconds(null),
        ];
    }

    public function platformUsedSeconds(): int
    {
        $row = $this->db->selectOne('SELECT COALESCE(SUM(cap_seconds), 0) AS s FROM ' . self::TABLE . ' WHERE period = ?', [gmdate('Ym')]);

        return (int) ($row['s'] ?? 0);
    }

    /** Seconds the platform cap still allows, or null when there is no platform cap. */
    private function platformLeft(): ?int
    {
        $cap = $this->platformCapMinutes() * 60;

        return $cap > 0 ? $cap - $this->platformUsedSeconds() - $this->reservedSeconds(null) : null;
    }

    /** Holds the platform row so organizations cannot overrun the platform cap together. */
    private function lockPlatform(): void
    {
        if ($this->db->driver() === 'mysql') {
            $this->db->selectOne('SELECT id FROM ' . self::PLATFORM . ' ORDER BY id LIMIT 1 FOR UPDATE');
        }
    }

    /**
     * Checks the caps and runs $reserve while holding the platform and organization rows, so two
     * requests at once cannot both take the last minutes.
     */
    public function reserve(string $tenantId, int $seconds, callable $reserve): bool
    {
        return $this->db->transactional(function () use ($tenantId, $seconds, $reserve): bool {
            $this->lockPlatform();
            $lock = $this->db->driver() === 'mysql' ? ' FOR UPDATE' : '';
            $row = $this->db->selectOne('SELECT entitled, monthly_minute_cap, hard_cap FROM captainai_tenant_entitlements WHERE subject_tenant_id = ?' . $lock, [$tenantId]);
            if ($row === null || empty($row['entitled']) || !$this->fits($tenantId, $row, $seconds)) {
                return false;
            }
            $reserve();

            return true;
        });
    }

    /**
     * Like reserve(), for work that can be cut short: grants what is left, up to $want.
     *
     * @param callable(int): bool $reserve gets the granted seconds; false refuses
     */
    public function reserveUpTo(string $tenantId, int $want, int $least, callable $reserve): bool
    {
        return $this->db->transactional(function () use ($tenantId, $want, $least, $reserve): bool {
            $this->lockPlatform();
            $lock = $this->db->driver() === 'mysql' ? ' FOR UPDATE' : '';
            $row = $this->db->selectOne('SELECT entitled, monthly_minute_cap, hard_cap FROM captainai_tenant_entitlements WHERE subject_tenant_id = ?' . $lock, [$tenantId]);
            if ($row === null || empty($row['entitled'])) {
                return false;
            }
            $cap = (int) ($row['monthly_minute_cap'] ?? 0) * 60;
            if ($cap > 0 && !empty($row['hard_cap'])) {
                $want = min($want, $cap - $this->usedSeconds($tenantId) - $this->reservedSeconds($tenantId));
            }
            $platformLeft = $this->platformLeft();
            if ($platformLeft !== null) {
                $want = min($want, $platformLeft);
            }

            return $want >= $least && $reserve($want);
        });
    }

    /** @param array<string, mixed> $entitlement */
    public function fits(string $tenantId, array $entitlement, int $seconds): bool
    {
        $platformLeft = $this->platformLeft();
        if ($platformLeft !== null && $seconds > $platformLeft) {
            return false;
        }
        $cap = (int) ($entitlement['monthly_minute_cap'] ?? 0) * 60;
        if ($cap <= 0 || empty($entitlement['hard_cap'])) {
            return true;
        }

        return $this->usedSeconds($tenantId) + $this->reservedSeconds($tenantId) + $seconds <= $cap;
    }

    /**
     * @param array<string, mixed> $filters from, to, feature, result, source_module, user_id
     * @return array<string, mixed>
     */
    public function report(?string $tenantId, array $filters, int $page = 1, int $perPage = 50): array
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
            'rows' => array_map(fn (array $r): array => $this->present($r, $tenantId === null), $rows),
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
        ];
    }

    /** @param array<string, mixed> $filters */
    public function csv(?string $tenantId, array $filters): string
    {
        [$where, $params] = $this->where($tenantId, $filters);
        $cols = ['occurred_at', 'feature', 'result', 'quantity', 'unit', 'cap_seconds', 'estimated', 'vendor', 'model', 'key_owner', 'vendor_request_id', 'source_module', 'source_type', 'source_id', 'linkedid', 'user_id', 'agent_id', 'id'];
        if ($tenantId === null) {
            array_unshift($cols, 'tenant_id');
        }
        $out = fopen('php://temp', 'r+');
        if ($out === false) {
            return '';
        }
        fputcsv($out, $cols, ',', '"', '');
        foreach ($this->db->select('SELECT * FROM ' . self::TABLE . $where . ' ORDER BY occurred_at DESC, id DESC LIMIT ' . self::EXPORT_LIMIT, $params) as $r) {
            fputcsv($out, array_map(static fn (string $c): string => self::cell((string) ($r[$c] ?? '')), $cols), ',', '"', '');
        }
        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);

        return $csv;
    }

    /** Spreadsheets run cells that start with these characters as formulas. */
    private static function cell(string $v): string
    {
        return $v !== '' && str_contains("=+-@\t\r", $v[0]) ? "'" . $v : $v;
    }

    /**
     * @param array<string, mixed> $f
     * @return array{0: string, 1: list<string>}
     */
    private function where(?string $tenantId, array $f): array
    {
        $sql = [];
        $params = [];
        if ($tenantId !== null) {
            $sql[] = 'tenant_id = ?';
            $params[] = $tenantId;
        }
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
    private function present(array $r, bool $withTenant): array
    {
        $out = [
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

        return $withTenant ? ['tenant_id' => (string) $r['tenant_id']] + $out : $out;
    }

    private function alertIfPlatformNearCap(): void
    {
        try {
            $cap = $this->platformCapMinutes() * 60;
            if ($cap <= 0) {
                return;
            }
            $used = $this->platformUsedSeconds();
            $level = $used >= $cap ? 100 : ($used >= $cap * 0.8 ? 80 : 0);
            if ($level === 0) {
                return;
            }
            $this->notifications->publish(
                $level === 100 ? 'Captain AI platform minutes are used up' : 'Captain AI platform minutes are almost used up',
                $level === 100
                    ? 'New AI work is stopped for every organization until next month or until the platform cap is raised.'
                    : 'More than 80% of this month\'s platform minutes are used.',
                $level === 100 ? NotificationSeverity::Critical : NotificationSeverity::Warning,
                'captainai',
                null,
                null,
                'captainai',
                'captainai:platform-cap:' . gmdate('Ym') . ':' . $level,
                meta: ['href' => '/captain-ai'],
            );
        } catch (\Throwable) {
        }
    }

    /** Alerts never break the request that was just counted. */
    private function alertIfNearCap(string $tenantId): void
    {
        try {
            $ent = $this->db->selectOne('SELECT monthly_minute_cap, hard_cap FROM captainai_tenant_entitlements WHERE subject_tenant_id = ?', [$tenantId]);
            $cap = (int) ($ent['monthly_minute_cap'] ?? 0) * 60;
            if ($cap <= 0) {
                return;
            }
            $used = $this->usedSeconds($tenantId);
            $level = $used >= $cap ? 100 : ($used >= $cap * 0.8 ? 80 : 0);
            if ($level === 0) {
                return;
            }
            $hard = !empty($ent['hard_cap']);
            $this->notifications->publish(
                $level === 100 ? 'Captain AI minutes are used up' : 'Captain AI minutes are almost used up',
                $level === 100
                    ? ($hard ? 'New transcriptions are stopped until next month or until the cap is raised.' : 'Work continues, but usage is above the monthly cap.')
                    : 'More than 80% of this month\'s minutes are used.',
                $level === 100 ? NotificationSeverity::Critical : NotificationSeverity::Warning,
                'captainai',
                null,
                $tenantId,
                'captainai',
                'captainai:cap:' . $tenantId . ':' . gmdate('Ym') . ':' . $level,
                meta: ['href' => '/captain-ai-tenant'],
            );
        } catch (\Throwable) {
        }
    }
}
