<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainAi\Service;

use Redis;
use RedisException;

/** Small Redis helper for enqueue and policy cache. */
final class CaptainAiRedis
{
    private ?Redis $redis = null;
    private bool $tried = false;

    public function client(): ?Redis
    {
        if ($this->tried) {
            return $this->redis;
        }
        $this->tried = true;
        $url = getenv('REDIS_URL');
        if (!is_string($url) || $url === '' || !class_exists(Redis::class)) {
            return null;
        }
        try {
            $r = new Redis();
            $parts = parse_url($url);
            $host = is_array($parts) ? (string) ($parts['host'] ?? '127.0.0.1') : '127.0.0.1';
            $port = is_array($parts) && isset($parts['port']) ? (int) $parts['port'] : 6379;
            if (!$r->connect($host, $port, 1.5)) {
                return null;
            }
            if (is_array($parts) && isset($parts['pass']) && $parts['pass'] !== '') {
                $r->auth($parts['pass']);
            }
            $this->redis = $r;
        } catch (RedisException) {
            $this->redis = null;
        }

        return $this->redis;
    }

    public function pushJob(string $payloadJson): void
    {
        $r = $this->client();
        if ($r === null) {
            return;
        }
        $r->rPush('captainai:jobs', $payloadJson);
    }

    /** @return list<string> */
    public function popJobs(int $limit): array
    {
        $r = $this->client();
        if ($r === null || $limit < 1) {
            return [];
        }
        $out = [];
        for ($i = 0; $i < $limit; $i++) {
            $raw = $r->lPop('captainai:jobs');
            if (!is_string($raw) || $raw === '') {
                break;
            }
            $out[] = $raw;
        }

        return $out;
    }

    public function queueDepth(): int
    {
        $r = $this->client();
        if ($r === null) {
            return 0;
        }

        return (int) $r->lLen('captainai:jobs');
    }

    public function cacheSet(string $key, string $value, int $ttlSeconds): void
    {
        $r = $this->client();
        if ($r === null) {
            return;
        }
        $r->setex($key, max(1, $ttlSeconds), $value);
    }

    public function cacheGet(string $key): ?string
    {
        $r = $this->client();
        if ($r === null) {
            return null;
        }
        $v = $r->get($key);

        return is_string($v) ? $v : null;
    }

    public function cacheDelete(string $key): void
    {
        $r = $this->client();
        $r?->del($key);
    }
}
