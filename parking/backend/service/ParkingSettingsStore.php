<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Parking\Service;

use CaptainPbx\CaptainCore\Media\TenantMediaPaths;

/**
 * Parking live-occupancy knobs on disk (`parking.json`).
 */
final class ParkingSettingsStore
{
    public function __construct(private readonly TenantMediaPaths $paths)
    {
    }

    /**
     * @return array{occupied_cache_ms: int, occupied_poll_ms: int}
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

        return [
            'occupied_cache_ms' => $this->intIn($decoded['occupied_cache_ms'] ?? $defaults['occupied_cache_ms'], 0, 30_000, $defaults['occupied_cache_ms']),
            'occupied_poll_ms' => $this->intIn($decoded['occupied_poll_ms'] ?? $defaults['occupied_poll_ms'], 1000, 60_000, $defaults['occupied_poll_ms']),
        ];
    }

    /**
     * @return array{occupied_cache_ms: int, occupied_poll_ms: int}
     */
    public function defaults(): array
    {
        return [
            'occupied_cache_ms' => 1000,
            'occupied_poll_ms' => 5000,
        ];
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
        return $this->paths->systemDesiredFile('parking.json');
    }
}
