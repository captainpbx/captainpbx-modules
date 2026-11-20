<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\SystemWatch\Jobs;

use CaptainPbx\Modules\SystemWatch\Service\SystemWatchService;
use CaptainPbx\CaptainCore\Jobs\JobHandler;

final class SystemWatchCollectJobHandler implements JobHandler
{
    public function __construct(
        private readonly SystemWatchService $systemWatch,
    ) {
    }

    public function jobTypeId(): string
    {
        return 'systemwatch-collect';
    }

    public function handle(string $runId, string $scopeKey): string
    {
        $payload = $this->systemWatch->pull();
        $n = is_array($payload['widgets'] ?? null) ? count($payload['widgets']) : 0;

        return sprintf('systemwatch widgets=%d at %s', $n, (string) ($payload['generated_at'] ?? ''));
    }
}
