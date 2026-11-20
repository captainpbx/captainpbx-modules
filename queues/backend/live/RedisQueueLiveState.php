<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Queues\Live;

use CaptainPbx\CaptainCore\Queue\QueueLiveState;
use Redis;
use RedisException;

/**
 * Hash + pub/sub for Command Center. Channel is per tenant so a busy tenant
 * does not fan out onto portal presence.
 *
 * Under ringall (100s of AgentCalled/s) every fold used to PUBLISH a full snapshot.
 * We always SET (GET stays current) but coalesce PUBLISH to ≤ ~4/s per queue so
 * portal-events and browsers are not frozen by identical JSON blasts.
 */
final class RedisQueueLiveState implements QueueLiveState
{
    private const PUBLISH_MIN_INTERVAL_MS = 250;

    private ?Redis $redis = null;

    /** @var array<string, float> key => last publish monotonic ms */
    private array $lastPublishMs = [];

    public function __construct(
        private readonly string $redisUrl,
    ) {
    }

    public function put(string $tenantId, string $queueId, array $snapshot): void
    {
        if ($tenantId === '' || $queueId === '') {
            return;
        }
        $snapshot['tenant_id'] = $tenantId;
        $snapshot['queue_id'] = $queueId;
        $json = json_encode($snapshot, JSON_THROW_ON_ERROR);
        $key = $this->key($tenantId, $queueId);
        try {
            $r = $this->client();
            $r->set($key, $json, ['ex' => 86400]);
            $now = microtime(true) * 1000.0;
            $last = $this->lastPublishMs[$key] ?? 0.0;
            if (($now - $last) >= self::PUBLISH_MIN_INTERVAL_MS) {
                $r->publish($this->channel($tenantId), $json);
                $this->lastPublishMs[$key] = $now;
                if (count($this->lastPublishMs) > 500) {
                    $this->lastPublishMs = array_slice($this->lastPublishMs, -200, null, true);
                }
            }
        } catch (\Throwable) {
            // Facts still land in MariaDB. The board reconciles on the next successful put.
        }
    }

    public function get(string $tenantId, string $queueId): ?array
    {
        if ($tenantId === '' || $queueId === '') {
            return null;
        }
        try {
            $raw = $this->client()->get($this->key($tenantId, $queueId));
        } catch (RedisException) {
            return null;
        }
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : null;
    }

    public function channel(string $tenantId): string
    {
        return 'captain:queue:' . $tenantId;
    }

    private function key(string $tenantId, string $queueId): string
    {
        return 'captain:queue:live:' . $tenantId . ':' . $queueId;
    }

    private function client(): Redis
    {
        if ($this->redis instanceof Redis) {
            return $this->redis;
        }
        $parts = parse_url($this->redisUrl);
        if ($parts === false) {
            throw new RedisException('Invalid REDIS_URL');
        }
        $r = new Redis();
        $host = is_string($parts['host'] ?? null) ? $parts['host'] : '127.0.0.1';
        $port = (int) ($parts['port'] ?? 6379);
        if (!$r->connect($host, $port, 1.5)) {
            throw new RedisException('Cannot connect to Redis for queue live state');
        }
        if (isset($parts['pass']) && $parts['pass'] !== '') {
            $r->auth($parts['pass']);
        }
        if (isset($parts['path']) && $parts['path'] !== '' && $parts['path'] !== '/') {
            $r->select((int) ltrim($parts['path'], '/'));
        }
        $this->redis = $r;

        return $r;
    }
}
