<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Webrtc\Service;

use CaptainPbx\CaptainCore\Media\TenantMediaPaths;

/**
 * Platform WebRTC settings on disk (`webrtc.json`). Defaults live here so operators
 * can change load/reconnect behaviour without a code drop.
 */
final class WebrtcSettingsStore
{
    public function __construct(private readonly TenantMediaPaths $paths)
    {
    }

    /**
     * @return array{
     *   enabled: bool,
     *   stun_urls: list<string>,
     *   turn_urls: list<string>,
     *   turn_username: string,
     *   turn_credential: string,
     *   keepalive_seconds: int,
     *   register_expires: int,
     *   startup_jitter_ms: int,
     *   reconnect_delay_ms: int,
     *   reconnect_max_ms: int,
     *   reconnect_attempts: int,
     *   parked_poll_ms: int,
     *   ice_gathering_timeout_ms: int,
     *   events_reconnect_delay_ms: int,
     *   events_reconnect_max_ms: int,
     *   desk_poll_ms: int,
     *   wallboard_poll_ms: int,
     *   qualify_frequency: int
     * }
     */
    public function get(): array
    {
        $defaults = $this->defaults();
        $path = $this->path();
        if (!@is_readable($path)) {
            return $defaults;
        }
        $raw = @file_get_contents($path);
        if ($raw === false || $raw === '') {
            return $defaults;
        }
        try {
            $decoded = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return $defaults;
        }
        if (!is_array($decoded)) {
            return $defaults;
        }

        $out = [
            'enabled' => ($decoded['enabled'] ?? true) !== false,
            'stun_urls' => $this->urlList($decoded['stun_urls'] ?? []),
            'turn_urls' => $this->urlList($decoded['turn_urls'] ?? []),
            'turn_username' => substr(trim((string) ($decoded['turn_username'] ?? '')), 0, 128),
            'turn_credential' => substr(trim((string) ($decoded['turn_credential'] ?? '')), 0, 256),
        ];
        foreach ($this->intKeys() as $key => [$min, $max]) {
            $out[$key] = $this->intIn($decoded[$key] ?? $defaults[$key], $min, $max, $defaults[$key]);
        }
        if ($out['reconnect_max_ms'] < $out['reconnect_delay_ms']) {
            $out['reconnect_max_ms'] = $out['reconnect_delay_ms'];
        }
        if ($out['events_reconnect_max_ms'] < $out['events_reconnect_delay_ms']) {
            $out['events_reconnect_max_ms'] = $out['events_reconnect_delay_ms'];
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function save(array $payload): array
    {
        $current = $this->get();
        if (array_key_exists('enabled', $payload)) {
            $current['enabled'] = $payload['enabled'] === true || $payload['enabled'] === 1 || $payload['enabled'] === '1';
        }
        if (array_key_exists('stun_urls', $payload)) {
            $current['stun_urls'] = $this->urlList($payload['stun_urls']);
        }
        if (array_key_exists('turn_urls', $payload)) {
            $current['turn_urls'] = $this->urlList($payload['turn_urls']);
        }
        if (array_key_exists('turn_username', $payload)) {
            $current['turn_username'] = substr(trim((string) $payload['turn_username']), 0, 128);
        }
        if (array_key_exists('turn_credential', $payload)) {
            $current['turn_credential'] = substr(trim((string) $payload['turn_credential']), 0, 256);
        }
        $defaults = $this->defaults();
        foreach ($this->intKeys() as $key => [$min, $max]) {
            if (array_key_exists($key, $payload)) {
                $current[$key] = $this->intIn($payload[$key], $min, $max, $defaults[$key]);
            }
        }
        if ($current['reconnect_max_ms'] < $current['reconnect_delay_ms']) {
            $current['reconnect_max_ms'] = $current['reconnect_delay_ms'];
        }
        if ($current['events_reconnect_max_ms'] < $current['events_reconnect_delay_ms']) {
            $current['events_reconnect_max_ms'] = $current['events_reconnect_delay_ms'];
        }
        $dir = dirname($this->path());
        if (!is_dir($dir)) {
            mkdir($dir, 0750, true);
        }
        file_put_contents(
            $this->path(),
            json_encode($current, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . "\n",
            LOCK_EX,
        );

        return $current;
    }

    /**
     * @return array{
     *   enabled: bool,
     *   stun_urls: list<string>,
     *   turn_urls: list<string>,
     *   turn_username: string,
     *   turn_credential: string,
     *   keepalive_seconds: int,
     *   register_expires: int,
     *   startup_jitter_ms: int,
     *   reconnect_delay_ms: int,
     *   reconnect_max_ms: int,
     *   reconnect_attempts: int,
     *   parked_poll_ms: int,
     *   ice_gathering_timeout_ms: int,
     *   events_reconnect_delay_ms: int,
     *   events_reconnect_max_ms: int,
     *   desk_poll_ms: int,
     *   wallboard_poll_ms: int,
     *   qualify_frequency: int
     * }
     */
    public function defaults(): array
    {
        return [
            'enabled' => true,
            'stun_urls' => [],
            'turn_urls' => [],
            'turn_username' => '',
            'turn_credential' => '',
            'keepalive_seconds' => 25,
            'register_expires' => 300,
            'startup_jitter_ms' => 8000,
            'reconnect_delay_ms' => 2000,
            'reconnect_max_ms' => 30000,
            'reconnect_attempts' => 32,
            'parked_poll_ms' => 5000,
            'ice_gathering_timeout_ms' => 400,
            'events_reconnect_delay_ms' => 2000,
            'events_reconnect_max_ms' => 30000,
            'desk_poll_ms' => 20000,
            'wallboard_poll_ms' => 15000,
            'qualify_frequency' => 0,
        ];
    }

    /**
     * @return array<string, array{0: int, 1: int}>
     */
    private function intKeys(): array
    {
        return [
            'keepalive_seconds' => [5, 120],
            'register_expires' => [60, 3600],
            'startup_jitter_ms' => [0, 60_000],
            'reconnect_delay_ms' => [250, 60_000],
            'reconnect_max_ms' => [1000, 120_000],
            'reconnect_attempts' => [1, 100],
            'parked_poll_ms' => [1000, 60_000],
            'ice_gathering_timeout_ms' => [100, 5000],
            'events_reconnect_delay_ms' => [250, 60_000],
            'events_reconnect_max_ms' => [1000, 120_000],
            'desk_poll_ms' => [2000, 120_000],
            'wallboard_poll_ms' => [2000, 120_000],
            'qualify_frequency' => [0, 3600],
        ];
    }

    /**
     * @return list<string>
     */
    private function urlList(mixed $raw): array
    {
        if (is_string($raw)) {
            $raw = preg_split('/[\s,]+/', $raw) ?: [];
        }
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $url) {
            $u = trim((string) $url);
            if ($u === '' || strlen($u) > 256) {
                continue;
            }
            if (!preg_match('/^(stun|stuns|turn|turns):/i', $u)) {
                continue;
            }
            $out[] = $u;
            if (count($out) >= 8) {
                break;
            }
        }

        return $out;
    }

    private function intIn(mixed $value, int $min, int $max, int $fallback): int
    {
        $n = (int) $value;
        if ($n < $min || $n > $max) {
            return $fallback;
        }

        return $n;
    }

    private function path(): string
    {
        return $this->paths->systemDesiredFile('webrtc.json');
    }
}
