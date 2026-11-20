<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Queues\Live;

use CaptainPbx\CaptainCore\Queue\QueueLiveState;

/** In-process live snapshot for tests. */
final class MemoryQueueLiveState implements QueueLiveState
{
    /** @var array<string, array<string, mixed>> */
    private array $rows = [];

    public function put(string $tenantId, string $queueId, array $snapshot): void
    {
        $this->rows[$tenantId . ':' . $queueId] = $snapshot;
    }

    public function get(string $tenantId, string $queueId): ?array
    {
        return $this->rows[$tenantId . ':' . $queueId] ?? null;
    }
}
