<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Parking\Service;

use CaptainPbx\CaptainCore\Asterisk\AmiClient;
use CaptainPbx\CaptainCore\Media\TenantMediaPaths;

/**
 * Coalesce ParkedCalls AMI across PHP workers so 500 portal tabs do not each hit Asterisk.
 */
final class ParkedAmiCache
{
    public function __construct(
        private readonly AmiClient $ami,
        private readonly ParkingSettingsStore $settings,
        private readonly TenantMediaPaths $paths,
    ) {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function parkedCalls(): array
    {
        $ttl = (int) $this->settings->get()['occupied_cache_ms'];
        $env = (string) ($_ENV['APP_ENV'] ?? getenv('APP_ENV') ?: '');
        if ($ttl <= 0 || $env === 'test') {
            return $this->ami->parkedCalls();
        }

        $dir = $this->paths->dataRoot() . '/cache';
        $this->paths->ensureDir($dir);
        $path = $dir . '/parking-ami-parked.json';
        $fh = @fopen($path, 'c+');
        if ($fh === false) {
            return $this->ami->parkedCalls();
        }
        try {
            flock($fh, LOCK_EX);
            $cached = $this->readFresh($fh, $ttl);
            if ($cached !== null) {
                return $cached;
            }
            $calls = $this->ami->parkedCalls();
            $payload = json_encode([
                'fetched_at' => microtime(true),
                'calls' => $calls,
            ], JSON_THROW_ON_ERROR);
            ftruncate($fh, 0);
            rewind($fh);
            fwrite($fh, $payload);
            fflush($fh);

            return $calls;
        } catch (\Throwable) {
            return $this->ami->parkedCalls();
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
    }

    /**
     * @param resource $fh
     * @return list<array<string, mixed>>|null
     */
    private function readFresh($fh, int $ttlMs): ?array
    {
        rewind($fh);
        $raw = stream_get_contents($fh);
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        try {
            $decoded = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return null;
        }
        if (!is_array($decoded) || !is_array($decoded['calls'] ?? null)) {
            return null;
        }
        $ageMs = (microtime(true) - (float) ($decoded['fetched_at'] ?? 0)) * 1000;
        if ($ageMs < 0 || $ageMs > $ttlMs) {
            return null;
        }
        $out = [];
        foreach ($decoded['calls'] as $row) {
            if (is_array($row)) {
                $out[] = $row;
            }
        }

        return $out;
    }
}
