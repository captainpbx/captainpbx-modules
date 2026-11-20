<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\EndpointWatch\Service;

/**
 * Evaluate endpoint/trunk alerts with grace, cooldown, flood coalesce, and maintenance mute.
 * Operates only on the provided (already tenant-scoped) snapshot.
 */
final class AlertEngine
{
    public const BREATHING_SECONDS = 60;

    /** @var callable(): array<string, mixed> */
    private $readState;

    /** @var callable(array<string, mixed>): void */
    private $writeState;

    /** @var callable(list<array<string, mixed>>): void */
    private $writeActiveList;

    /** @var callable(array<string, mixed>): void|null */
    private $onActivated = null;

    /**
     * @param callable(): array<string, mixed> $readState
     * @param callable(array<string, mixed>): void $writeState
     * @param callable(list<array<string, mixed>>): void $writeActiveList
     * @param callable(array<string, mixed>): void|null $onActivated
     */
    public static function create(
        callable $readState,
        callable $writeState,
        callable $writeActiveList,
        ?callable $onActivated = null,
    ): self {
        $self = new self();
        $self->readState = $readState;
        $self->writeState = $writeState;
        $self->writeActiveList = $writeActiveList;
        $self->onActivated = $onActivated;

        return $self;
    }

    /** @internal DI no-arg; use AlertEngine::create() from AlertService. */
    public function __construct()
    {
        $this->readState = static fn (): array => [];
        $this->writeState = static function (array $state): void {};
        $this->writeActiveList = static function (array $alerts): void {};
    }

    /**
     * @return array<string, mixed>
     */
    public static function defaultSettings(): array
    {
        return [
            'alert_grace_period' => 60,
            'alert_cooldown_period' => 900,
            'alert_flood_threshold' => 8,
            'flap_window_minutes' => 30,
            'flap_threshold' => 8,
            'rtt_warn_ms' => 500,
            'rtt_critical_ms' => 700,
            'reg_drop_enabled' => true,
            'reg_drop_percent' => 20,
            'trunk_status_enabled' => true,
            'trunk_ids' => [],
            'trunk_alert_down' => true,
            'trunk_alert_up' => false,
            'trunk_alert_degrade' => true,
            'call_spike_enabled' => true,
            'call_spike_percent' => 50,
            'call_spike_min_baseline' => 20,
            'trunk_util_enabled' => true,
            'trunk_util_warn' => 80,
            'trunk_util_crit' => 100,
            'geoip_enabled' => false,
            'geo_alert_country' => false,
            'geo_alert_allowed' => false,
            'geo_allowed_countries' => [],
            'flap_alert_enabled' => true,
            'maintenance_mode' => false,
            'maintenance_schedule_enabled' => false,
            'maintenance_start' => '22:00',
            'maintenance_end' => '06:00',
            'maintenance_days' => ['0', '1', '2', '3', '4', '5', '6'],
        ];
    }

    /**
     * @param array<string, mixed>|null $saved
     * @return array<string, mixed>
     */
    public static function normalizeSettings(?array $saved): array
    {
        $out = self::defaultSettings();
        if (!is_array($saved)) {
            return $out;
        }
        foreach ($out as $k => $def) {
            if (!array_key_exists($k, $saved)) {
                continue;
            }
            $v = $saved[$k];
            if (is_bool($def)) {
                $out[$k] = filter_var($v, FILTER_VALIDATE_BOOLEAN);
            } elseif (is_int($def)) {
                $out[$k] = max(0, (int) $v);
            } elseif (is_array($def)) {
                $out[$k] = is_array($v) ? array_values(array_map('strval', $v)) : [];
            } else {
                $out[$k] = $v;
            }
        }
        if ($out['alert_grace_period'] > 3600) {
            $out['alert_grace_period'] = 3600;
        }
        if ($out['alert_cooldown_period'] > 86400) {
            $out['alert_cooldown_period'] = 86400;
        }
        if ($out['alert_flood_threshold'] < 2) {
            $out['alert_flood_threshold'] = 2;
        }
        if ($out['alert_flood_threshold'] > 100) {
            $out['alert_flood_threshold'] = 100;
        }
        if ($out['flap_window_minutes'] < 1) {
            $out['flap_window_minutes'] = 1;
        }
        if ($out['flap_window_minutes'] > 10080) {
            $out['flap_window_minutes'] = 10080;
        }
        if ($out['flap_threshold'] < 1) {
            $out['flap_threshold'] = 1;
        }
        if ($out['flap_threshold'] > 100) {
            $out['flap_threshold'] = 100;
        }
        if ($out['rtt_critical_ms'] < $out['rtt_warn_ms']) {
            $out['rtt_critical_ms'] = $out['rtt_warn_ms'];
        }
        if ($out['call_spike_percent'] < 1) {
            $out['call_spike_percent'] = 1;
        }
        if ($out['call_spike_percent'] > 500) {
            $out['call_spike_percent'] = 500;
        }
        if ($out['call_spike_min_baseline'] < 1) {
            $out['call_spike_min_baseline'] = 1;
        }
        if ($out['call_spike_min_baseline'] > 100000) {
            $out['call_spike_min_baseline'] = 100000;
        }

        $allowedSrc = $saved['geo_allowed_countries'] ?? $out['geo_allowed_countries'];
        if (is_string($allowedSrc)) {
            $parts = preg_split('/[\s,;]+/', strtoupper($allowedSrc)) ?: [];
            $out['geo_allowed_countries'] = [];
            foreach ($parts as $p) {
                $p = trim($p);
                if (preg_match('/^[A-Z]{2}$/', $p) === 1) {
                    $out['geo_allowed_countries'][] = $p;
                }
            }
            $out['geo_allowed_countries'] = array_values(array_unique($out['geo_allowed_countries']));
        } else {
            $allowed = [];
            foreach ((array) $allowedSrc as $p) {
                $p = strtoupper(trim((string) $p));
                if (preg_match('/^[A-Z]{2}$/', $p) === 1) {
                    $allowed[] = $p;
                }
            }
            $out['geo_allowed_countries'] = array_values(array_unique($allowed));
        }

        $out['maintenance_start'] = self::normalizeHm((string) $out['maintenance_start'], '22:00');
        $out['maintenance_end'] = self::normalizeHm((string) $out['maintenance_end'], '06:00');
        $days = [];
        foreach ((array) $out['maintenance_days'] as $d) {
            $d = (string) (int) $d;
            if ($d >= '0' && $d <= '6') {
                $days[] = $d;
            }
        }
        $out['maintenance_days'] = array_values(array_unique($days));

        // Country blocking belongs to the firewall. EndpointWatch only shows location.
        $out['geoip_enabled'] = false;
        $out['geo_alert_country'] = false;
        $out['geo_alert_allowed'] = false;
        $out['geo_allowed_countries'] = [];

        return $out;
    }

    public static function normalizeHm(mixed $value, string $fallback = '00:00'): string
    {
        $value = trim((string) $value);
        if (preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', $value, $m) === 1) {
            return sprintf('%02d:%02d', (int) $m[1], (int) $m[2]);
        }

        return $fallback;
    }

    public static function hmToMinutes(string $hm): int
    {
        $hm = self::normalizeHm($hm, '00:00');
        $parts = explode(':', $hm);

        return ((int) $parts[0] * 60) + (int) $parts[1];
    }

    /**
     * @param array<string, mixed> $settings
     */
    public static function isInMaintenance(array $settings, ?int $now = null): bool
    {
        $settings = self::normalizeSettings($settings);
        if (!empty($settings['maintenance_mode'])) {
            return true;
        }
        if (empty($settings['maintenance_schedule_enabled'])) {
            return false;
        }
        $now = $now ?? time();
        $dow = (string) (int) date('w', $now);
        $days = $settings['maintenance_days'];
        if ($days !== [] && !in_array($dow, $days, true)) {
            return false;
        }
        $start = self::hmToMinutes((string) $settings['maintenance_start']);
        $end = self::hmToMinutes((string) $settings['maintenance_end']);
        $mins = ((int) date('G', $now) * 60) + (int) date('i', $now);
        if ($start === $end) {
            return true;
        }
        if ($start < $end) {
            return $mins >= $start && $mins < $end;
        }

        return $mins >= $start || $mins < $end;
    }

    /**
     * @param array<string, mixed> $settings
     * @return array{active: bool, reason: ?string, message: string}
     */
    public static function getMaintenanceStatus(array $settings, ?int $now = null): array
    {
        $settings = self::normalizeSettings($settings);
        $now = $now ?? time();
        if (!empty($settings['maintenance_mode'])) {
            return [
                'active' => true,
                'reason' => 'manual',
                'message' => 'Maintenance mode — alerts muted',
            ];
        }
        if (self::isInMaintenance($settings, $now)) {
            return [
                'active' => true,
                'reason' => 'schedule',
                'message' => sprintf(
                    'Scheduled maintenance (%s–%s) — alerts muted',
                    $settings['maintenance_start'],
                    $settings['maintenance_end'],
                ),
            ];
        }

        return [
            'active' => false,
            'reason' => null,
            'message' => '',
        ];
    }

    /**
     * @param array<string, mixed> $snapshot
     * @param array<string, mixed> $settings
     * @return list<array<string, mixed>>
     */
    public function evaluate(array $snapshot, array $settings): array
    {
        $settings = self::normalizeSettings($settings);
        $now = time();
        $state = ($this->readState)();
        $pending = isset($state['pending']) && is_array($state['pending']) ? $state['pending'] : [];
        $active = isset($state['active']) && is_array($state['active']) ? $state['active'] : [];
        $baseline = isset($state['baseline']) && is_array($state['baseline']) ? $state['baseline'] : [];
        $geoSeen = isset($state['geo']) && is_array($state['geo']) ? $state['geo'] : [];
        $resolved = isset($state['resolved']) && is_array($state['resolved']) ? $state['resolved'] : [];

        $candidates = [];

        if (!empty($settings['reg_drop_enabled'])) {
            $total = (int) ($snapshot['total'] ?? 0);
            $online = (int) ($snapshot['online'] ?? 0);
            if (!isset($baseline['reg_online']) || !isset($baseline['reg_total'])) {
                $baseline['reg_online'] = $online;
                $baseline['reg_total'] = $total;
            } else {
                $baseOnline = (int) $baseline['reg_online'];
                // Fresh site / never seen a registration: baseline stays 0. Do not
                // invent a floor of 1 (that falsely alerts "from 1 to 0" at 100%).
                if ($baseOnline <= 0) {
                    if ($online > 0) {
                        $baseline['reg_online'] = $online;
                    }
                    $baseline['reg_total'] = $total;
                } else {
                    $dropPct = (($baseOnline - $online) / $baseOnline) * 100.0;
                    $threshold = (float) $settings['reg_drop_percent'];
                    if ($dropPct >= $threshold && $online < $baseOnline) {
                        $sev = $dropPct >= ($threshold * 2) ? 'critical' : 'warn';
                        $candidates['reg_drop'] = [
                            'id' => 'reg_drop',
                            'severity' => $sev,
                            'title' => 'Endpoint registration drop',
                            'message' => sprintf('Registered endpoints fell by %.0f%% (from %d to %d).', $dropPct, $baseOnline, $online),
                            'category' => 'endpoints',
                        ];
                    } else {
                        $baseline['reg_online'] = (int) round(($baseOnline * 0.9) + ($online * 0.1));
                        $baseline['reg_total'] = $total;
                    }
                }
            }
        }

        if (!empty($settings['trunk_status_enabled'])) {
            $trunkItems = isset($snapshot['trunks']['items']) && is_array($snapshot['trunks']['items'])
                ? $snapshot['trunks']['items'] : [];
            $watch = $settings['trunk_ids'];
            $prevTrunks = isset($baseline['trunk_status']) && is_array($baseline['trunk_status'])
                ? $baseline['trunk_status'] : [];
            $currMap = [];
            foreach ($trunkItems as $t) {
                if (!is_array($t)) {
                    continue;
                }
                $id = isset($t['id']) ? (string) $t['id'] : '';
                if ($id === '') {
                    continue;
                }
                if ($watch !== [] && !in_array($id, $watch, true)) {
                    continue;
                }
                $status = $t['status'] ?? 'offline';
                $degraded = !empty($t['degraded']);
                $degradeLevel = $t['degrade_level'] ?? '';
                $currMap[$id] = ['status' => $status, 'degraded' => $degraded, 'degrade_level' => $degradeLevel];
                $prev = $prevTrunks[$id] ?? null;
                if ($prev === null) {
                    continue;
                }
                $prevStatus = $prev['status'] ?? 'offline';
                $label = $this->subjectLabel($t, 'trunk');
                if (!empty($settings['trunk_alert_down']) && $prevStatus === 'online' && $status === 'offline') {
                    $candidates['trunk_down_' . $id] = [
                        'id' => 'trunk_down_' . $id,
                        'severity' => 'critical',
                        'title' => 'Trunk down',
                        'message' => sprintf('Trunk %s went offline.', $label),
                        'category' => 'trunks',
                        'label' => $label,
                    ];
                }
                if (!empty($settings['trunk_alert_up']) && $prevStatus === 'offline' && $status === 'online') {
                    $candidates['trunk_up_' . $id] = [
                        'id' => 'trunk_up_' . $id,
                        'severity' => 'notice',
                        'title' => 'Trunk up',
                        'message' => sprintf('Trunk %s came online.', $label),
                        'category' => 'trunks',
                        'label' => $label,
                    ];
                }
                if (!empty($settings['trunk_alert_degrade']) && $degraded) {
                    $sev = ($degradeLevel === 'critical') ? 'critical' : 'warn';
                    $rtt = isset($t['rtt_ms']) && $t['rtt_ms'] !== null ? sprintf(' (RTT %s ms)', $t['rtt_ms']) : '';
                    $candidates['trunk_degrade_' . $id] = [
                        'id' => 'trunk_degrade_' . $id,
                        'severity' => $sev,
                        'title' => 'Trunk degraded',
                        'message' => sprintf('Trunk %s performance is degraded%s.', $label, $rtt),
                        'category' => 'trunks',
                        'label' => $label,
                    ];
                }
            }
            $baseline['trunk_status'] = $currMap;
        }

        if (!empty($settings['call_spike_enabled'])) {
            $trunkItems = isset($snapshot['trunks']['items']) && is_array($snapshot['trunks']['items'])
                ? $snapshot['trunks']['items'] : [];
            $watch = is_array($settings['trunk_ids'] ?? null) ? $settings['trunk_ids'] : [];
            $prevCalls = isset($baseline['trunk_calls']) && is_array($baseline['trunk_calls'])
                ? $baseline['trunk_calls'] : [];
            $nextCalls = [];
            $threshold = (float) $settings['call_spike_percent'];
            $minBaseline = max(1, (int) $settings['call_spike_min_baseline']);
            foreach ($trunkItems as $t) {
                if (!is_array($t)) {
                    continue;
                }
                $id = isset($t['id']) ? (string) $t['id'] : '';
                if ($id === '') {
                    continue;
                }
                if ($watch !== [] && !in_array($id, $watch, true)) {
                    continue;
                }
                $callCount = isset($t['calls']) ? (int) $t['calls'] : 0;
                if (!array_key_exists($id, $prevCalls)) {
                    $nextCalls[$id] = $callCount;
                    continue;
                }
                $learnedBase = max(0, (int) $prevCalls[$id]);
                $effectiveBase = max($minBaseline, max(1, $learnedBase));
                $spikePct = (($callCount - $effectiveBase) / $effectiveBase) * 100.0;
                if ($spikePct >= $threshold && $callCount > $effectiveBase) {
                    $sev = $spikePct >= ($threshold * 2) ? 'critical' : 'warn';
                    $label = $this->subjectLabel($t, 'trunk');
                    $candidates['call_spike_' . $id] = [
                        'id' => 'call_spike_' . $id,
                        'severity' => $sev,
                        'title' => 'Trunk call volume spike',
                        'message' => sprintf(
                            'Trunk %s concurrent calls rose by %.0f%% (from baseline %d to %d).',
                            $label,
                            $spikePct,
                            $effectiveBase,
                            $callCount,
                        ),
                        'category' => 'trunks',
                        'label' => $label,
                    ];
                    $nextCalls[$id] = $learnedBase;
                } else {
                    $nextCalls[$id] = (int) round(($learnedBase * 0.85) + ($callCount * 0.15));
                }
            }
            $baseline['trunk_calls'] = $nextCalls;
        }

        if (!empty($settings['trunk_util_enabled'])) {
            $trunkItems = isset($snapshot['trunks']['items']) && is_array($snapshot['trunks']['items'])
                ? $snapshot['trunks']['items'] : [];
            $watch = is_array($settings['trunk_ids'] ?? null) ? $settings['trunk_ids'] : [];
            $warn = max(1, (int) $settings['trunk_util_warn']);
            $crit = max($warn, (int) $settings['trunk_util_crit']);
            foreach ($trunkItems as $t) {
                if (!is_array($t)) {
                    continue;
                }
                $id = isset($t['id']) ? (string) $t['id'] : '';
                if ($id === '') {
                    continue;
                }
                if ($watch !== [] && !in_array($id, $watch, true)) {
                    continue;
                }
                $cap = (int) ($t['max_channels'] ?? 0);
                if ($cap <= 0) {
                    continue;
                }
                $util = isset($t['utilization']) ? (int) $t['utilization'] : (int) round(100 * ((int) ($t['calls'] ?? 0)) / $cap);
                if ($util < $warn) {
                    continue;
                }
                $label = $this->subjectLabel($t, 'trunk');
                $candidates['trunk_util_' . $id] = [
                    'id' => 'trunk_util_' . $id,
                    'severity' => $util >= $crit ? 'critical' : 'warn',
                    'title' => 'Trunk almost full',
                    'message' => sprintf('Trunk %s is %d%% full (%d of %d on a call).', $label, $util, (int) ($t['calls'] ?? 0), $cap),
                    'category' => 'trunks',
                    'label' => $label,
                ];
            }
        }

        if (!empty($settings['flap_alert_enabled'])) {
            foreach (['endpoints', 'trunks'] as $kind) {
                $list = ($kind === 'endpoints')
                    ? ($snapshot['endpoints'] ?? [])
                    : ($snapshot['trunks']['items'] ?? []);
                if (!is_array($list)) {
                    continue;
                }
                foreach ($list as $row) {
                    if (!is_array($row) || empty($row['flapping'])) {
                        continue;
                    }
                    $id = isset($row['id']) ? (string) $row['id'] : '';
                    if ($id === '') {
                        continue;
                    }
                    $fc = isset($row['flap_count']) ? (int) $row['flap_count'] : 0;
                    $key = 'flap_' . $kind . '_' . $id;
                    $winMin = (int) $settings['flap_window_minutes'];
                    $label = $this->subjectLabel($row, $kind === 'endpoints' ? 'endpoint' : 'trunk');
                    $candidates[$key] = [
                        'id' => $key,
                        'severity' => $fc >= max(4, (int) $settings['flap_threshold'] * 3) ? 'warn' : 'notice',
                        'title' => $kind === 'endpoints' ? 'Flapping endpoint' : 'Flapping trunk',
                        'message' => sprintf(
                            '%s %s changed status %d time(s) in the last %d minute(s).',
                            $kind === 'endpoints' ? 'Endpoint' : 'Trunk',
                            $label,
                            $fc,
                            $winMin,
                        ),
                        'category' => $kind,
                        'label' => $label,
                    ];
                }
            }
        }

        $candidates = $this->coalesceFlood($candidates, (int) $settings['alert_flood_threshold']);

        foreach ($resolved as $rid => $rts) {
            if (!isset($candidates[$rid])) {
                unset($resolved[$rid]);
            }
        }

        $grace = max(0, (int) ($settings['alert_grace_period'] ?? self::BREATHING_SECONDS));
        $cooldown = max(0, (int) ($settings['alert_cooldown_period'] ?? 900));

        if (self::isInMaintenance($settings, $now)) {
            $cleared = isset($state['cleared']) && is_array($state['cleared']) ? $state['cleared'] : [];
            ($this->writeState)([
                'pending' => [],
                'active' => [],
                'cleared' => $cleared,
                'resolved' => [],
                'baseline' => $baseline,
                'geo' => $geoSeen,
                'maintenance_active' => true,
                'updated' => $now,
            ]);
            ($this->writeActiveList)([]);

            return [];
        }

        $cleared = isset($state['cleared']) && is_array($state['cleared']) ? $state['cleared'] : [];
        $newPending = [];
        $newActive = [];
        $prevActiveKeys = array_keys($active);
        foreach ($candidates as $id => $alert) {
            if (isset($resolved[$id])) {
                continue;
            }
            if (isset($active[$id])) {
                $alert['since'] = isset($active[$id]['since']) ? (int) $active[$id]['since'] : $now;
                $alert['active_since'] = isset($active[$id]['active_since']) ? (int) $active[$id]['active_since'] : $now;
                $newActive[$id] = $alert;
                unset($cleared[$id]);
                continue;
            }
            if ($cooldown > 0 && isset($cleared[$id])) {
                $clearedAt = (int) $cleared[$id];
                if ($clearedAt > 0 && ($now - $clearedAt) < $cooldown) {
                    continue;
                }
                unset($cleared[$id]);
            }
            if (isset($pending[$id])) {
                $since = isset($pending[$id]['since']) ? (int) $pending[$id]['since'] : $now;
                $needGrace = str_starts_with((string) $id, 'flap_') ? 0 : $grace;
                if (($now - $since) >= $needGrace) {
                    $alert['since'] = $since;
                    $alert['active_since'] = $now;
                    $newActive[$id] = $alert;
                    unset($cleared[$id]);
                } else {
                    $alert['since'] = $since;
                    $newPending[$id] = $alert;
                }
            } elseif (str_starts_with((string) $id, 'flap_')) {
                $alert['since'] = $now;
                $alert['active_since'] = $now;
                $newActive[$id] = $alert;
                unset($cleared[$id]);
            } else {
                $alert['since'] = $now;
                $newPending[$id] = $alert;
            }
        }

        foreach ($active as $id => $prevAlert) {
            if (!isset($newActive[$id]) && !isset($resolved[$id])) {
                $cleared[$id] = $now;
            }
        }
        $pruneBefore = $now - max(3600, $cooldown * 2);
        foreach ($cleared as $id => $ts) {
            if ((int) $ts < $pruneBefore) {
                unset($cleared[$id]);
            }
        }

        ($this->writeState)([
            'pending' => $newPending,
            'active' => $newActive,
            'cleared' => $cleared,
            'resolved' => $resolved,
            'baseline' => $baseline,
            'geo' => $geoSeen,
            'maintenance_active' => false,
            'updated' => $now,
        ]);
        $activeList = array_values($newActive);
        ($this->writeActiveList)($activeList);

        if ($this->onActivated !== null) {
            foreach ($newActive as $id => $alert) {
                if (!in_array($id, $prevActiveKeys, true)) {
                    ($this->onActivated)($alert);
                }
            }
        }

        return $activeList;
    }

    /**
     * @param string|list<string> $alertIds
     * @return array{success: bool, resolved: list<string>, remaining: int, error?: string}
     */
    public function resolveAlerts(string|array $alertIds): array
    {
        $state = ($this->readState)();
        $active = isset($state['active']) && is_array($state['active']) ? $state['active'] : [];
        $pending = isset($state['pending']) && is_array($state['pending']) ? $state['pending'] : [];
        $resolved = isset($state['resolved']) && is_array($state['resolved']) ? $state['resolved'] : [];
        $cleared = isset($state['cleared']) && is_array($state['cleared']) ? $state['cleared'] : [];
        $now = time();

        if ($alertIds === '*' || $alertIds === 'all') {
            $ids = array_values(array_unique(array_merge(array_keys($active), array_keys($pending))));
        } elseif (is_array($alertIds)) {
            $ids = $alertIds;
        } else {
            $ids = [(string) $alertIds];
        }

        $did = [];
        foreach ($ids as $id) {
            $id = trim((string) $id);
            if ($id === '') {
                continue;
            }
            if (!isset($active[$id]) && !isset($pending[$id])) {
                continue;
            }
            unset($active[$id], $pending[$id]);
            $resolved[$id] = $now;
            $cleared[$id] = $now;
            $did[] = $id;
        }

        $state['active'] = $active;
        $state['pending'] = $pending;
        $state['resolved'] = $resolved;
        $state['cleared'] = $cleared;
        $state['updated'] = $now;
        ($this->writeState)($state);
        ($this->writeActiveList)(array_values($active));

        return [
            'success' => true,
            'resolved' => $did,
            'remaining' => count($active),
        ];
    }

    /**
     * @param array<string, array<string, mixed>> $candidates
     * @return array<string, array<string, mixed>>
     */
    private function coalesceFlood(array $candidates, int $threshold): array
    {
        $threshold = max(2, $threshold);
        $prefixes = [
            'flap_endpoints_' => [
                'title' => 'Multiple flapping endpoints',
                'severity' => 'warn',
                'category' => 'endpoints',
                'msg' => '%d endpoints are flapping (examples: %s).',
            ],
            'flap_trunks_' => [
                'title' => 'Multiple flapping trunks',
                'severity' => 'warn',
                'category' => 'trunks',
                'msg' => '%d trunks are flapping (examples: %s).',
            ],
            'trunk_down_' => [
                'title' => 'Multiple trunks down',
                'severity' => 'critical',
                'category' => 'trunks',
                'msg' => '%d trunks went offline (examples: %s).',
            ],
            'trunk_degrade_' => [
                'title' => 'Multiple trunks degraded',
                'severity' => 'warn',
                'category' => 'trunks',
                'msg' => '%d trunks are degraded (examples: %s).',
            ],
            'call_spike_' => [
                'title' => 'Multiple trunk call volume spikes',
                'severity' => 'warn',
                'category' => 'trunks',
                'msg' => '%d trunks have a call-volume spike (examples: %s).',
            ],
            'trunk_util_' => [
                'title' => 'Multiple trunks almost full',
                'severity' => 'warn',
                'category' => 'trunks',
                'msg' => '%d trunks are almost full (examples: %s).',
            ],
        ];

        foreach ($prefixes as $prefix => $meta) {
            $group = [];
            foreach ($candidates as $id => $alert) {
                if (str_starts_with($id, $prefix)) {
                    $group[$id] = $alert;
                }
            }
            if (count($group) < $threshold) {
                continue;
            }
            $samples = [];
            foreach ($group as $gid => $alert) {
                $sample = isset($alert['label']) && is_string($alert['label']) && $alert['label'] !== ''
                    ? (string) $alert['label']
                    : substr((string) $gid, strlen($prefix));
                $samples[] = $sample;
                if (count($samples) >= 5) {
                    break;
                }
            }
            foreach (array_keys($group) as $gid) {
                unset($candidates[$gid]);
            }
            $aggId = 'flood_' . rtrim($prefix, '_');
            $candidates[$aggId] = [
                'id' => $aggId,
                'severity' => $meta['severity'],
                'title' => $meta['title'],
                'message' => sprintf($meta['msg'], count($group), implode(', ', $samples)),
                'category' => $meta['category'],
            ];
        }

        return $candidates;
    }

    /**
     * Human label for alerts: "1001 · Alice" / trunk name, never a bare ULID when known.
     *
     * @param array<string, mixed> $row
     */
    private function subjectLabel(array $row, string $kind): string
    {
        if ($kind === 'trunk' || $kind === 'trunks') {
            $name = trim((string) ($row['name'] ?? ''));
            if ($name !== '') {
                return $name;
            }
            $endpoint = trim((string) ($row['endpoint'] ?? ''));
            if ($endpoint !== '') {
                return $endpoint;
            }

            return (string) ($row['id'] ?? 'trunk');
        }

        $number = trim((string) ($row['number'] ?? ''));
        $display = trim((string) ($row['display_name'] ?? ''));
        if ($number !== '') {
            return $display !== '' ? $number . ' · ' . $display : $number;
        }
        if ($display !== '') {
            return $display;
        }
        $label = trim((string) ($row['label'] ?? ''));
        if ($label !== '') {
            return $label;
        }
        $endpoint = trim((string) ($row['endpoint'] ?? ''));
        if ($endpoint !== '') {
            return $endpoint;
        }

        return (string) ($row['id'] ?? 'endpoint');
    }
}
