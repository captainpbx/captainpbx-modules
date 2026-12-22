<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainShield\Service;

use CaptainPbx\CaptainCore\Database\Audit\AuditEvent;
use CaptainPbx\CaptainCore\Database\Audit\AuditHook;
use CaptainPbx\CaptainCore\Database\TableKind;
use CaptainPbx\CaptainCore\Media\TenantMediaPaths;
use CaptainPbx\CaptainCore\Ops\IntrusionBan;
use CaptainPbx\CaptainCore\Ops\SystemAgent;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Detector-facing IDS - no HTTP session / permission check.
 * Skips Admin/SIP allow lists. Thresholds from desired/ids.json.
 */
final class CaptainShieldIntrusionBan implements IntrusionBan
{
    private const CIDR_RE = '/^(?:(?:\d{1,3}\.){3}\d{1,3})(?:\/(?:3[0-2]|[12]?\d))?$/';

    /** @var array<string, array{threshold:int,window_minutes:int,ban_hours:int}> */
    private const DEFAULT_JAILS = [
        'web_login' => ['threshold' => 10, 'window_minutes' => 10, 'ban_hours' => 24],
        'sip_auth' => ['threshold' => 10, 'window_minutes' => 10, 'ban_hours' => 24],
        'sip_scan' => ['threshold' => 50, 'window_minutes' => 1, 'ban_hours' => 1],
        'ssh' => ['threshold' => 10, 'window_minutes' => 10, 'ban_hours' => 24],
    ];

    public function __construct(
        private readonly SystemAgent $agent,
        private readonly AuditHook $audit,
        private readonly TenantMediaPaths $paths,
        #[Autowire('%kernel.environment%')]
        private readonly string $environment,
    ) {
    }

    private function stateDir(): string
    {
        return $this->paths->dataRoot() . '/captainshield';
    }

    private function desiredDir(): string
    {
        return $this->stateDir() . '/desired';
    }

    private function failuresFile(): string
    {
        return $this->stateDir() . '/ids/failures.json';
    }

    private function detectedFile(): string
    {
        return $this->stateDir() . '/ids/detected.json';
    }

    /** @ - missing path or open_basedir must not become ErrorException under APP_DEBUG. */
    private function isReadableFile(string $path): bool
    {
        return @is_file($path);
    }

    public function banSource(string $ip, string $jail, int $hours): void
    {
        $ip = $this->normalizeIp($ip);
        if ($ip === null || $this->onAllowList($ip)) {
            return;
        }
        $hours = max(1, min(168, $hours));
        $this->applyBan($ip, $jail, $hours);
    }

    public function reportFailure(string $ip, string $jail, int $attempts = 1): bool
    {
        $ip = $this->normalizeIp($ip);
        $jail = strtolower(trim($jail));
        if ($ip === null || $jail === '' || !isset(self::DEFAULT_JAILS[$jail])) {
            return false;
        }
        if ($this->onAllowList($ip)) {
            return false;
        }
        $cfg = $this->jailConfig($jail);
        $now = time();
        $windowStart = $now - ($cfg['window_minutes'] * 60);
        $state = $this->readFailures();
        $bucket = $state[$jail][$ip] ?? [];
        if (!is_array($bucket)) {
            $bucket = [];
        }
        $bucket = array_values(array_filter(
            $bucket,
            static fn ($ts): bool => is_int($ts) || (is_numeric($ts) && (int) $ts >= $windowStart),
        ));
        $bucket = array_map(static fn ($ts): int => (int) $ts, $bucket);
        $bucket = array_values(array_filter($bucket, static fn (int $ts): bool => $ts >= $windowStart));
        // The agent sends how many tries a source made since its last poll.
        $attempts = max(1, min($attempts, $cfg['threshold']));
        for ($i = 0; $i < $attempts; ++$i) {
            $bucket[] = $now;
        }
        $state[$jail][$ip] = $bucket;
        $this->writeFailures($state);

        if (count($bucket) < $cfg['threshold']) {
            return false;
        }
        $this->applyBan($ip, $jail, $cfg['ban_hours']);
        // Reset window after ban so we do not re-ban every subsequent failure in the same second.
        $state[$jail][$ip] = [];
        $this->writeFailures($state);

        return true;
    }

    /**
     * Drain agent-detected SSH/SIP failures from ids/detected.json into reportFailure().
     *
     * @return array{polled:bool,failures:int,banned:int,message:string}
     */
    public function pollHostDetectors(): array
    {
        $polled = false;
        $message = 'skipped';
        if ($this->environment !== 'test') {
            $result = $this->agent->call('ids.poll');
            $polled = $result->ok;
            $message = $result->ok ? $result->message : ($result->error ?? 'ids.poll failed');
        }
        $failures = 0;
        $banned = 0;
        $detected = $this->detectedFile();
        if (!$this->isReadableFile($detected)) {
            return ['polled' => $polled, 'failures' => 0, 'banned' => 0, 'message' => $message];
        }
        try {
            $decoded = json_decode((string) file_get_contents($detected), true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return ['polled' => $polled, 'failures' => 0, 'banned' => 0, 'message' => $message . '; detected.json invalid'];
        }
        $rows = is_array($decoded['failures'] ?? null) ? $decoded['failures'] : [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $ip = (string) ($row['ip'] ?? '');
            $jail = (string) ($row['jail'] ?? '');
            if ($ip === '' || $jail === '') {
                continue;
            }
            $attempts = max(1, (int) ($row['count'] ?? 1));
            $failures += $attempts;
            if ($this->reportFailure($ip, $jail, $attempts)) {
                ++$banned;
            }
        }
        // Clear inbox so the next poll only processes new agent output.
        @file_put_contents($detected, json_encode(['failures' => [], 'cleared_at' => gmdate('c')], JSON_PRETTY_PRINT) . "\n");

        return [
            'polled' => $polled,
            'failures' => $failures,
            'banned' => $banned,
            'message' => $message,
        ];
    }

    private function applyBan(string $ip, string $jail, int $hours): void
    {
        $target = $this->banTarget($ip);
        if ($this->environment === 'test') {
            $this->remember($target, $hours, $jail);

            return;
        }
        $result = $this->agent->call('firewall.ban', ['ip' => $target, 'hours' => $hours]);
        if ($result->ok) {
            $this->remember($target, $hours, $jail);
        }
    }

    /** @return 'ip'|'subnet24' */
    private function banScope(): string
    {
        $path = $this->desiredDir() . '/ids.json';
        if (!$this->isReadableFile($path)) {
            return 'ip';
        }
        try {
            $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return 'ip';
        }

        return (($decoded['ban_scope'] ?? 'ip') === 'subnet24') ? 'subnet24' : 'ip';
    }

    private function banTarget(string $host): string
    {
        if ($this->banScope() !== 'subnet24' || !filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return $host;
        }
        $parts = explode('.', $host);
        if (count($parts) !== 4) {
            return $host;
        }

        return $parts[0] . '.' . $parts[1] . '.' . $parts[2] . '.0/24';
    }

    private function normalizeIp(string $ip): ?string
    {
        $ip = trim($ip);
        if (str_starts_with($ip, '::ffff:')) {
            $ip = substr($ip, 7);
        }
        if ($ip === '' || !preg_match(self::CIDR_RE, $ip)) {
            return null;
        }
        $host = explode('/', $ip, 2)[0];
        foreach (explode('.', $host) as $octet) {
            if ((int) $octet > 255) {
                return null;
            }
        }

        return $host;
    }

    /** @return array{threshold:int,window_minutes:int,ban_hours:int} */
    private function jailConfig(string $jail): array
    {
        $defaults = self::DEFAULT_JAILS[$jail];
        $path = $this->desiredDir() . '/ids.json';
        if (!$this->isReadableFile($path)) {
            return $defaults;
        }
        try {
            $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return $defaults;
        }
        $row = is_array($decoded[$jail] ?? null) ? $decoded[$jail] : [];

        return [
            'threshold' => max(1, min(500, (int) ($row['threshold'] ?? $defaults['threshold']))),
            'window_minutes' => max(1, min(1440, (int) ($row['window_minutes'] ?? $defaults['window_minutes']))),
            'ban_hours' => max(1, min(168, (int) ($row['ban_hours'] ?? $defaults['ban_hours']))),
        ];
    }

    private function onAllowList(string $ip): bool
    {
        foreach (['admin.allow', 'sip.allow', 'trusted.ipv4', 'sip_allow.ipv4'] as $file) {
            $path = $this->desiredDir() . '/' . $file;
            if (!$this->isReadableFile($path)) {
                continue;
            }
            foreach (@file($path, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
                $line = trim($line);
                if ($line === '' || str_starts_with($line, '#')) {
                    continue;
                }
                if ($line === $ip) {
                    return true;
                }
                if (str_contains($line, '/') && $this->ipInCidr($ip, $line)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function ipInCidr(string $ip, string $cidr): bool
    {
        if (!str_contains($cidr, '/')) {
            return $ip === $cidr;
        }
        [$subnet, $bits] = explode('/', $cidr, 2);
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            || !filter_var($subnet, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return false;
        }
        $mask = -1 << (32 - (int) $bits);

        return (ip2long($ip) & $mask) === (ip2long($subnet) & $mask);
    }

    /** @return array<string, array<string, list<int>>> */
    private function readFailures(): array
    {
        $path = $this->failuresFile();
        if (!$this->isReadableFile($path)) {
            return [];
        }
        try {
            $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }

        return is_array($decoded) ? $decoded : [];
    }

    /** @param array<string, array<string, list<int>>> $state */
    private function writeFailures(array $state): void
    {
        $path = $this->failuresFile();
        $dir = dirname($path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        @file_put_contents($path, json_encode($state, JSON_PRETTY_PRINT) . "\n");
    }

    private function remember(string $ip, int $hours, string $jail): void
    {
        $path = $this->desiredDir() . '/bans.active.json';
        $entries = [];
        if ($this->isReadableFile($path)) {
            try {
                $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
                $entries = is_array($decoded['entries'] ?? null) ? $decoded['entries'] : [];
            } catch (\JsonException) {
                $entries = [];
            }
        }
        $entries = array_values(array_filter(
            $entries,
            static fn ($row): bool => FirewallService::banStillActive($row) && ($row['ip'] ?? '') !== $ip,
        ));
        $by = match ($jail) {
            'web_login' => 'Web login',
            'sip_auth' => 'SIP auth',
            'sip_scan' => 'SIP scan',
            'ssh' => 'SSH',
            default => $jail !== '' ? $jail : 'IDS',
        };
        $entries[] = [
            'ip' => $ip,
            'hours' => $hours,
            'reason' => $jail,
            'source' => 'ids',
            'by' => $by,
            'until' => gmdate('c', time() + ($hours * 3600)),
        ];
        $desired = $this->desiredDir();
        if (!is_dir($desired)) {
            @mkdir($desired, 0775, true);
        }
        @file_put_contents(
            $path,
            json_encode(['entries' => $entries], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n",
        );

        $this->audit->record(new AuditEvent(
            'insert',
            'captainshield_ban',
            TableKind::SYSTEM,
            $ip,
            null,
            null,
            [
                'entry' => $ip,
                'ip' => $ip,
                'hours' => $hours,
                'source' => 'ids',
                'by' => 'IDS · ' . $by,
                'reason' => $jail,
            ],
        ));
    }
}
