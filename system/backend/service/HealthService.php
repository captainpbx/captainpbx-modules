<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\System\Service;

use CaptainPbx\CaptainCore\Asterisk\AmiClient;
use CaptainPbx\CaptainCore\Asterisk\AriClient;
use CaptainPbx\CaptainCore\Asterisk\AsteriskOperations;
use CaptainPbx\CaptainCore\Database\Connection;
use CaptainPbx\CaptainCore\Events\EventManager;
use CaptainPbx\CaptainCore\Notification\PlatformHealthAlert;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use Traversable;

final class HealthService
{
    /** @var list<PlatformHealthAlert> */
    private readonly array $platformHealthAlerts;

    /**
     * @param iterable<PlatformHealthAlert> $platformHealthAlerts
     */
    public function __construct(
        private readonly Connection $db,
        private readonly AmiClient $ami,
        private readonly AriClient $ari,
        private readonly EventManager $events,
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
        private readonly AsteriskOperations $asterisk,
        iterable $platformHealthAlerts,
    ) {
        $list = [];
        foreach ($platformHealthAlerts instanceof Traversable ? iterator_to_array($platformHealthAlerts) : $platformHealthAlerts as $alert) {
            if ($alert instanceof PlatformHealthAlert) {
                $list[] = $alert;
            }
        }
        $this->platformHealthAlerts = $list;
    }

    /**
     * @return array<string, mixed>
     */
    public function snapshot(): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'system.health.read');

        return $this->collect();
    }

    /**
     * Unauthenticated probe for dashboard aggregation (caller must authorize).
     *
     * @return array<string, mixed>
     */
    public function collect(): array
    {
        $dbOk = $this->db->ping();
        $amiOk = $this->ami->ping();
        $ariOk = $this->ari->ping();
        try {
            $this->asterisk->syncConnectivityAlert();
        } catch (\Throwable) {
            // Health probe must not fail if alert sync cannot write.
        }
        foreach ($this->platformHealthAlerts as $alert) {
            try {
                $alert->sync();
            } catch (\Throwable) {
                // Host-helper / Shield / other probes must not fail the health snapshot.
            }
        }
        $lag = $this->events->lag();
        $disk = $this->diskUsage();
        $diskFree = $disk['free'];
        $diskTotal = $disk['total'];
        $diskUsedPct = $disk['used_pct'];
        $diskMount = $disk['mount'];

        $mem = $this->memInfo();
        $load1 = $this->loadAverage();
        $rates = $this->sampleRates();
        $uptime = $this->uptimeSeconds();
        $cores = $this->cpuCount();
        $loadUsedPct = $load1 !== null ? min(100.0, round(($load1 / $cores) * 100, 1)) : null;
        $cpuStatus = $this->pctStatus(isset($rates['cpu_used_pct']) && is_numeric($rates['cpu_used_pct']) ? (float) $rates['cpu_used_pct'] : null);
        $memStatus = $this->pctStatus($mem['used_pct']);
        $loadStatus = $this->pctStatus($loadUsedPct);
        $ioStatus = $this->pctStatus(isset($rates['disk_io_used_pct']) && is_numeric($rates['disk_io_used_pct']) ? (float) $rates['disk_io_used_pct'] : null);
        $overall = $this->worstStatus([$cpuStatus, $memStatus, $loadStatus, $ioStatus]);
        $services = [
            ['id' => 'mariadb', 'label' => 'Database', 'status' => $dbOk ? 'up' : 'down', 'detail' => $dbOk ? 'Reachable' : 'Unreachable'],
            ['id' => 'ami', 'label' => 'AMI', 'status' => $amiOk ? 'up' : 'down', 'detail' => $amiOk ? 'Connected' : 'No response'],
            ['id' => 'ari', 'label' => 'ARI', 'status' => $ariOk ? 'up' : 'down', 'detail' => $ariOk ? 'Connected' : 'No response'],
            [
                'id' => 'cel',
                'label' => 'CEL ingest',
                'status' => $lag > 500 ? 'degraded' : 'up',
                'detail' => 'Lag ' . $lag,
            ],
        ];

        $processes = [
            $this->processRow('asterisk', 'Asterisk'),
            $this->processRow('mariadbd', 'MariaDB', ['mysqld', 'mariadb']),
            $this->processRow('php-fpm', 'PHP-FPM', ['php-fpm8.4', 'php-fpm8.3', 'php-fpm8.2', 'php-fpm8.1']),
            $this->processRow('nginx', 'Nginx', []),
            $this->processRow('redis-server', 'Redis', ['redis']),
            $this->processRow('node', 'Job workers (node)', []),
        ];

        $payload = [
            'overall' => $overall,
            'mariadb' => $dbOk,
            'ami' => $amiOk,
            'ari' => $ariOk,
            'cel_lag' => $lag,
            'disk_free_bytes' => $diskFree,
            'disk_total_bytes' => $diskTotal,
            'disk_used_pct' => $diskUsedPct,
            'disk_mount' => $diskMount,
            'mem_total_kb' => $mem['total_kb'],
            'mem_available_kb' => $mem['available_kb'],
            'mem_used_pct' => $mem['used_pct'],
            'php' => PHP_VERSION,
            'runtime_user_contract' => 'captain',
            'uptime_sec' => $uptime,
            'services' => $services,
            'processes' => $processes,
            'filesystems' => $this->filesystems(),
            'resources' => [
                'disk_used_pct' => $diskUsedPct,
                'mem_used_pct' => $mem['used_pct'],
                'disk_free_bytes' => $diskFree,
                'mem_available_kb' => $mem['available_kb'],
                'load1' => $load1,
                'load_used_pct' => $loadUsedPct,
                'cpu_count' => $cores,
                'cpu_used_pct' => $rates['cpu_used_pct'],
                'cpu_status' => $cpuStatus,
                'mem_status' => $memStatus,
                'load_status' => $loadStatus,
                'disk_io_status' => $ioStatus,
                'net_bps' => $rates['net_bps'],
                'net_used_pct' => $rates['net_used_pct'],
                'disk_io_bps' => $rates['disk_io_bps'],
                'disk_io_used_pct' => $rates['disk_io_used_pct'],
            ],
        ];
        $this->appendHistory([
            'ts' => time(),
            'cpu' => $rates['cpu_used_pct'],
            'memory' => $mem['used_pct'],
            'load' => $load1,
            'disk' => $diskUsedPct,
            'network' => $rates['net_used_pct'],
            'disk_io' => $rates['disk_io_used_pct'],
        ]);

        return $payload;
    }

    /**
     * @param list<string> $aliases
     * @return array{id: string, label: string, status: string, detail: string}
     */
    private function processRow(string $id, string $label, array $aliases = []): array
    {
        $names = array_values(array_unique(array_merge([$id], $aliases)));
        $state = $this->processState($names);
        if ($state === null) {
            return ['id' => $id, 'label' => $label, 'status' => 'unknown', 'detail' => 'Host probes unavailable'];
        }

        return [
            'id' => $id,
            'label' => $label,
            'status' => $state ? 'up' : 'down',
            'detail' => $state ? 'Process present' : 'Not running',
        ];
    }

    /**
     * @param list<string> $names
     */
    private function processState(array $names): ?bool
    {
        if (@is_dir('/proc') !== true) {
            return null;
        }
        $want = array_fill_keys($names, true);
        foreach (@glob('/proc/[0-9]*/comm') ?: [] as $file) {
            $comm = trim((string) @file_get_contents($file));
            if ($comm !== '' && isset($want[$comm])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{total_kb: ?int, available_kb: ?int, used_pct: ?float}
     */
    private function memInfo(): array
    {
        $total = null;
        $available = null;
        if (@is_readable('/proc/meminfo')) {
            $raw = (string) @file_get_contents('/proc/meminfo');
            if (preg_match('/MemTotal:\\s+(\\d+)/', $raw, $m)) {
                $total = (int) $m[1];
            }
            if (preg_match('/MemAvailable:\\s+(\\d+)/', $raw, $m)) {
                $available = (int) $m[1];
            }
        }
        $usedPct = null;
        if ($total !== null && $total > 0 && $available !== null) {
            $usedPct = round((1 - ($available / $total)) * 100, 1);
        }

        return ['total_kb' => $total, 'available_kb' => $available, 'used_pct' => $usedPct];
    }

    private function loadAverage(): ?float
    {
        $raw = @file_get_contents('/proc/loadavg');
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $parts = explode(' ', trim($raw));
        if ($parts === [] || !is_numeric($parts[0])) {
            return null;
        }

        return (float) $parts[0];
    }

    private function cpuCount(): int
    {
        $raw = @file_get_contents('/proc/cpuinfo');
        if (!is_string($raw) || $raw === '') {
            return 1;
        }
        $n = substr_count($raw, "\nprocessor");
        if (!str_starts_with($raw, 'processor')) {
            return max(1, $n);
        }

        return max(1, $n + 1);
    }

    /**
     * Resource pressure only (CPU, memory, load, disk I/O). AMI/ARI/MariaDB do not set SystemWatch overall.
     */
    private function pctStatus(?float $pct): string
    {
        if ($pct === null || !is_finite($pct)) {
            return 'unknown';
        }
        if ($pct >= 90) {
            return 'critical';
        }
        if ($pct >= 70) {
            return 'degraded';
        }

        return 'ok';
    }

    /**
     * @param list<string> $statuses
     */
    private function worstStatus(array $statuses): string
    {
        if (in_array('critical', $statuses, true)) {
            return 'critical';
        }
        if (in_array('degraded', $statuses, true)) {
            return 'degraded';
        }
        foreach ($statuses as $status) {
            if ($status === 'ok') {
                return 'ok';
            }
        }

        return 'unknown';
    }

    private function uptimeSeconds(): ?float
    {
        $raw = @file_get_contents('/proc/uptime');
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $parts = explode(' ', trim($raw));
        if ($parts === [] || !is_numeric($parts[0])) {
            return null;
        }

        return (float) $parts[0];
    }

    /**
     * CPU / network / disk I/O need two /proc samples. Store the previous sample
     * so SystemWatch GET and POST refresh can compute rates without sleeping in the request.
     *
     * @return array{cpu_used_pct: ?float, net_bps: ?float, net_used_pct: ?float, disk_io_bps: ?float, disk_io_used_pct: ?float}
     */
    private function sampleRates(): array
    {
        $now = time();
        $cpu = $this->cpuCounters();
        $ifaces = $this->ifaceCounters();
        $diskSectors = $this->diskSectors();
        $prev = $this->readRateSample();

        $cpuPct = null;
        $netBps = null;
        $netPct = null;
        $diskBps = null;
        $diskPct = null;
        $interval = is_array($prev) ? $now - (int) ($prev['ts'] ?? 0) : 0;

        if (is_array($prev) && $interval >= 1) {
            $cpuPct = $this->cpuPercent($prev['cpu'] ?? null, $cpu);
            $netBps = $this->ifaceBps(is_array($prev['ifaces'] ?? null) ? $prev['ifaces'] : [], $ifaces, $interval);
            if ($netBps !== null) {
                $netPct = round(min(100, max(0, ($netBps / 10_485_760) * 100)), 1);
            }
            $prevDisk = isset($prev['disk_sectors']) && is_numeric($prev['disk_sectors']) ? (int) $prev['disk_sectors'] : null;
            if ($prevDisk !== null && $diskSectors !== null) {
                $diskBps = max(0, (($diskSectors - $prevDisk) * 512) / $interval);
                $diskPct = round(min(100, max(0, ($diskBps / 5_242_880) * 100)), 1);
            }
        } elseif (is_array($prev) && is_array($prev['last'] ?? null)) {
            $last = $prev['last'];
            $cpuPct = isset($last['cpu']) && is_numeric($last['cpu']) ? (float) $last['cpu'] : null;
            $netBps = isset($last['net_bps']) && is_numeric($last['net_bps']) ? (float) $last['net_bps'] : null;
            $netPct = isset($last['network']) && is_numeric($last['network']) ? (float) $last['network'] : null;
            $diskBps = isset($last['disk_io_bps']) && is_numeric($last['disk_io_bps']) ? (float) $last['disk_io_bps'] : null;
            $diskPct = isset($last['disk_io']) && is_numeric($last['disk_io']) ? (float) $last['disk_io'] : null;
        }

        $this->writeRateSample([
            'ts' => $now,
            'cpu' => $cpu,
            'ifaces' => $ifaces,
            'disk_sectors' => $diskSectors,
            'last' => [
                'cpu' => $cpuPct,
                'network' => $netPct,
                'net_bps' => $netBps,
                'disk_io' => $diskPct,
                'disk_io_bps' => $diskBps,
            ],
        ]);

        return [
            'cpu_used_pct' => $cpuPct,
            'net_bps' => $netBps,
            'net_used_pct' => $netPct,
            'disk_io_bps' => $diskBps,
            'disk_io_used_pct' => $diskPct,
        ];
    }

    /**
     * @return array{idle: int, total: int}|null
     */
    private function cpuCounters(): ?array
    {
        $raw = @file_get_contents('/proc/stat');
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $line = strtok($raw, "\n");
        if (!is_string($line) || !str_starts_with($line, 'cpu ')) {
            return null;
        }
        $parts = preg_split('/\s+/', trim($line)) ?: [];
        $nums = [];
        foreach (array_slice($parts, 1) as $n) {
            if (is_numeric($n)) {
                $nums[] = (int) $n;
            }
        }
        if (count($nums) < 4) {
            return null;
        }
        $idle = ($nums[3] ?? 0) + ($nums[4] ?? 0);

        return ['idle' => $idle, 'total' => array_sum($nums)];
    }

    /**
     * @param mixed $prev
     * @param array{idle: int, total: int}|null $curr
     */
    private function cpuPercent(mixed $prev, ?array $curr): ?float
    {
        if (!is_array($prev) || $curr === null || !isset($prev['idle'], $prev['total'], $curr['idle'], $curr['total'])) {
            return null;
        }
        $totalDelta = (int) $curr['total'] - (int) $prev['total'];
        $idleDelta = (int) $curr['idle'] - (int) $prev['idle'];
        if ($totalDelta <= 0) {
            return null;
        }

        return round(min(100, max(0, (1 - ($idleDelta / $totalDelta)) * 100)), 1);
    }

    /**
     * @return array<string, array{rx: int, tx: int}>
     */
    private function ifaceCounters(): array
    {
        $raw = @file_get_contents('/proc/net/dev');
        if (!is_string($raw) || $raw === '') {
            return [];
        }
        $out = [];
        foreach (explode("\n", $raw) as $line) {
            if (!str_contains($line, ':')) {
                continue;
            }
            [$name, $rest] = explode(':', $line, 2);
            $iface = trim($name);
            if ($iface === '' || $this->skipIface($iface)) {
                continue;
            }
            $cols = preg_split('/\s+/', trim($rest)) ?: [];
            if (count($cols) < 9) {
                continue;
            }
            $out[$iface] = ['rx' => (int) $cols[0], 'tx' => (int) $cols[8]];
        }

        return $out;
    }

    private function skipIface(string $iface): bool
    {
        foreach (['lo', 'docker', 'br-', 'veth', 'virbr', 'tun', 'tap', 'wg'] as $prefix) {
            if ($iface === $prefix || str_starts_with($iface, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $prev
     * @param array<string, array{rx: int, tx: int}> $curr
     */
    private function ifaceBps(array $prev, array $curr, int $interval): ?float
    {
        if ($interval < 1 || $curr === []) {
            return null;
        }
        $bytes = 0;
        foreach ($curr as $name => $row) {
            $was = $prev[$name] ?? null;
            if (!is_array($was) || !isset($was['rx'], $was['tx'])) {
                continue;
            }
            $bytes += max(0, $row['rx'] - (int) $was['rx']);
            $bytes += max(0, $row['tx'] - (int) $was['tx']);
        }

        return $bytes / $interval;
    }

    private function diskSectors(): ?int
    {
        $raw = @file_get_contents('/proc/diskstats');
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $total = 0;
        $matched = false;
        foreach (explode("\n", $raw) as $line) {
            $cols = preg_split('/\s+/', trim($line)) ?: [];
            if (count($cols) < 14) {
                continue;
            }
            $name = $cols[2];
            if (!preg_match('/^(?:[hsv]d[a-z]|xvd[a-z]|nvme\\d+n\\d+|mmcblk\\d+|vd[a-z])$/', $name)) {
                continue;
            }
            $matched = true;
            $total += (int) $cols[5] + (int) $cols[9];
        }

        return $matched ? $total : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readRateSample(): ?array
    {
        $path = $this->rateSamplePath();
        if (!is_readable($path)) {
            return null;
        }
        $raw = @file_get_contents($path);
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        try {
            $data = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        return is_array($data) ? $data : null;
    }

    /**
     * @param array<string, mixed> $sample
     */
    private function writeRateSample(array $sample): void
    {
        $path = $this->rateSamplePath();
        $dir = dirname($path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        try {
            $json = json_encode($sample, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return;
        }
        @file_put_contents($path, $json, LOCK_EX);
    }

    /**
     * Disk-backed mounts from /proc/mounts (not tmpfs/proc/sys).
     *
     * @return list<array{id: string, mount: string, fstype: string, used_pct: ?float, used_bytes: ?float, free_bytes: ?float, total_bytes: ?float, status: string}>
     */
    private function filesystems(): array
    {
        $skipTypes = [
            'autofs' => true,
            'binfmt_misc' => true,
            'bpf' => true,
            'cgroup' => true,
            'cgroup2' => true,
            'configfs' => true,
            'debugfs' => true,
            'devpts' => true,
            'devtmpfs' => true,
            'efivarfs' => true,
            'fusectl' => true,
            'hugetlbfs' => true,
            'mqueue' => true,
            'nsfs' => true,
            'overlay' => true,
            'proc' => true,
            'pstore' => true,
            'ramfs' => true,
            'rpc_pipefs' => true,
            'securityfs' => true,
            'squashfs' => true,
            'sysfs' => true,
            'tmpfs' => true,
            'tracefs' => true,
            'iso9660' => true,
        ];
        $raw = @file_get_contents('/proc/mounts');
        $rows = [];
        $seen = [];
        $devices = [];
        if (is_string($raw) && $raw !== '') {
            foreach (explode("\n", $raw) as $line) {
                if ($line === '') {
                    continue;
                }
                $parts = preg_split('/\s+/', $line);
                if (!is_array($parts) || count($parts) < 3) {
                    continue;
                }
                $device = $parts[0];
                $mount = str_replace('\\040', ' ', $parts[1]);
                $fstype = $parts[2];
                $opts = $parts[3] ?? '';
                if ($mount === '' || isset($seen[$mount]) || isset($skipTypes[$fstype])) {
                    continue;
                }
                // Bind mounts show up again under the same device; list each disk once.
                if (str_starts_with($device, '/dev/') && isset($devices[$device])) {
                    continue;
                }
                if (str_contains($opts, 'bind')) {
                    continue;
                }
                if (str_starts_with($mount, '/proc') || str_starts_with($mount, '/sys') || str_starts_with($mount, '/dev/')) {
                    continue;
                }
                $free = @disk_free_space($mount);
                $total = @disk_total_space($mount);
                if (!is_numeric($free) || !is_numeric($total) || (float) $total <= 0) {
                    continue;
                }
                $seen[$mount] = true;
                $devices[$device] = true;
                $rows[] = $this->filesystemFromSpace($mount, $fstype, (float) $free, (float) $total);
            }
        }
        if ($rows === []) {
            $one = $this->diskUsage();
            $rows[] = $this->filesystemFromSpace(
                $one['mount'],
                '',
                $one['free'],
                $one['total'],
            );
        }
        usort($rows, static function (array $a, array $b): int {
            if ($a['mount'] === '/') {
                return -1;
            }
            if ($b['mount'] === '/') {
                return 1;
            }

            return strcmp($a['mount'], $b['mount']);
        });

        return $rows;
    }

    /**
     * @return array{id: string, mount: string, fstype: string, used_pct: ?float, used_bytes: ?float, free_bytes: ?float, total_bytes: ?float, status: string}
     */
    private function filesystemFromSpace(string $mount, string $fstype, ?float $free, ?float $total): array
    {
        $usedPct = null;
        $used = null;
        if ($free !== null && $total !== null && $total > 0) {
            $used = max(0.0, $total - $free);
            $usedPct = round(($used / $total) * 100, 1);
        }

        return [
            'id' => $mount,
            'mount' => $mount,
            'fstype' => $fstype,
            'used_pct' => $usedPct,
            'used_bytes' => $used,
            'free_bytes' => $free,
            'total_bytes' => $total,
            'status' => $this->pctStatus($usedPct),
        ];
    }

    /**
     * @return array{mount: string, free: float|null, total: float|null, used_pct: float|null}
     */
    private function diskUsage(): array
    {
        $dataDir = getenv('CAPTAIN_DATADIR');
        $candidates = [];
        if (is_string($dataDir) && $dataDir !== '') {
            $candidates[] = $dataDir;
        }
        $candidates = array_merge($candidates, ['/var/lib/captainpbx', '/usr/src', '/tmp', '/']);
        foreach ($candidates as $path) {
            if (!is_dir($path)) {
                continue;
            }
            $free = @disk_free_space($path);
            $total = @disk_total_space($path);
            if (!is_numeric($free) || !is_numeric($total) || (float) $total <= 0) {
                continue;
            }
            $freeF = (float) $free;
            $totalF = (float) $total;

            return [
                'mount' => $this->mountPoint($path),
                'free' => $freeF,
                'total' => $totalF,
                'used_pct' => round((1 - ($freeF / $totalF)) * 100, 1),
            ];
        }

        return ['mount' => '/', 'free' => null, 'total' => null, 'used_pct' => null];
    }

    private function mountPoint(string $path): string
    {
        $real = realpath($path);
        $resolved = is_string($real) ? $real : $path;
        $raw = @file_get_contents('/proc/mounts');
        if (!is_string($raw) || $raw === '') {
            return '/';
        }
        $mounts = [];
        foreach (explode("\n", $raw) as $line) {
            $parts = explode(' ', $line);
            if (isset($parts[1])) {
                $mounts[] = str_replace('\\040', ' ', $parts[1]);
            }
        }
        usort($mounts, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        foreach ($mounts as $mount) {
            if ($mount === '/') {
                continue;
            }
            $prefix = rtrim($mount, '/');
            if ($resolved === $mount || str_starts_with($resolved, $prefix . '/')) {
                return $mount;
            }
        }

        return '/';
    }

    private function rateSamplePath(): string
    {
        $dir = getenv('CAPTAIN_DATADIR');
        if (!is_string($dir) || $dir === '') {
            return sys_get_temp_dir() . '/captain-health-sample.json';
        }
        if (!is_dir($dir) && @mkdir($dir, 0750, true) === false) {
            return sys_get_temp_dir() . '/captain-health-sample.json';
        }
        if (!is_writable($dir)) {
            return sys_get_temp_dir() . '/captain-health-sample.json';
        }

        return rtrim($dir, '/') . '/health-sample.json';
    }

    /**
     * Downsampled series for SystemWatch range tabs.
     *
     * @return array{today: list<array<string, mixed>>, 7d: list<array<string, mixed>>, 30d: list<array<string, mixed>>}
     */
    public function historyRanges(): array
    {
        $now = time();
        $samples = $this->readHistory();

        return [
            'today' => $this->downsample($samples, $now - 86400, 96),
            '7d' => $this->downsample($samples, $now - (7 * 86400), 84),
            '30d' => $this->downsample($samples, $now - (30 * 86400), 90),
        ];
    }

    /**
     * @param array{ts: int, cpu: mixed, memory: mixed, load: mixed, disk: mixed, network: mixed, disk_io: mixed} $point
     */
    private function appendHistory(array $point): void
    {
        $path = $this->historyPath();
        $dir = dirname($path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        $samples = $this->readHistory();
        $last = $samples !== [] ? $samples[count($samples) - 1] : null;
        if (is_array($last) && isset($last['ts']) && ($point['ts'] - (int) $last['ts']) < 50) {
            return;
        }
        $samples[] = $point;
        $cutoff = time() - (31 * 86400);
        $samples = array_values(array_filter(
            $samples,
            static fn (array $row): bool => (int) ($row['ts'] ?? 0) >= $cutoff,
        ));
        if (count($samples) > 45000) {
            $samples = array_slice($samples, -45000);
        }
        try {
            $json = json_encode($samples, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return;
        }
        @file_put_contents($path, $json, LOCK_EX);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function readHistory(): array
    {
        $path = $this->historyPath();
        if (!is_readable($path)) {
            return [];
        }
        $raw = @file_get_contents($path);
        if (!is_string($raw) || $raw === '') {
            return [];
        }
        try {
            $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }
        if (!is_array($data)) {
            return [];
        }
        $out = [];
        foreach ($data as $row) {
            if (is_array($row) && isset($row['ts'])) {
                $out[] = $row;
            }
        }

        return $out;
    }

    /**
     * @param list<array<string, mixed>> $samples
     * @return list<array<string, mixed>>
     */
    private function downsample(array $samples, int $since, int $buckets): array
    {
        $window = [];
        foreach ($samples as $row) {
            $ts = (int) ($row['ts'] ?? 0);
            if ($ts >= $since) {
                $window[] = $row;
            }
        }
        if ($window === [] || $buckets < 1) {
            return [];
        }
        if (count($window) <= $buckets) {
            return $window;
        }
        $start = (int) $window[0]['ts'];
        $end = (int) $window[count($window) - 1]['ts'];
        $span = max(1, $end - $start);
        $groups = [];
        foreach ($window as $row) {
            $ts = (int) $row['ts'];
            $i = (int) floor((($ts - $start) / $span) * ($buckets - 1));
            $groups[$i][] = $row;
        }
        $out = [];
        ksort($groups);
        foreach ($groups as $rows) {
            $out[] = $this->averageHistory($rows);
        }

        return $out;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array<string, mixed>
     */
    private function averageHistory(array $rows): array
    {
        $keys = ['cpu', 'memory', 'load', 'disk', 'network', 'disk_io'];
        $acc = array_fill_keys($keys, 0.0);
        $n = array_fill_keys($keys, 0);
        $ts = 0;
        foreach ($rows as $row) {
            $ts += (int) ($row['ts'] ?? 0);
            foreach ($keys as $key) {
                if (isset($row[$key]) && is_numeric($row[$key])) {
                    $acc[$key] += (float) $row[$key];
                    $n[$key]++;
                }
            }
        }
        $count = count($rows);
        $point = ['ts' => $count > 0 ? (int) round($ts / $count) : 0];
        foreach ($keys as $key) {
            $point[$key] = $n[$key] > 0 ? round($acc[$key] / $n[$key], 1) : null;
        }

        return $point;
    }

    private function historyPath(): string
    {
        $sample = $this->rateSamplePath();

        return dirname($sample) . '/health-history.json';
    }
}
