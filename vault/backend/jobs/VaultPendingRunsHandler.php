<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Vault\Jobs;

use CaptainPbx\CaptainCore\Jobs\JobHandler;
use CaptainPbx\Modules\Vault\Service\VaultRunService;

/**
 * Drain queued vault backup/restore runs. HTTP only enqueues; this worker executes.
 */
final class VaultPendingRunsHandler implements JobHandler
{
    public function __construct(
        private readonly VaultRunService $runs,
    ) {
    }

    public function jobTypeId(): string
    {
        return 'vault-pending-runs';
    }

    public function handle(string $runId, string $scopeKey): string
    {
        $n = $this->runs->processQueued(20);

        return 'vault pending processed=' . $n;
    }
}
