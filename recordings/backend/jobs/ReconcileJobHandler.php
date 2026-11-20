<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Recordings\Jobs;

use CaptainPbx\Modules\Recordings\Service\RecordingsService;
use CaptainPbx\CaptainCore\Jobs\JobHandler;

final class ReconcileJobHandler implements JobHandler
{
    public function __construct(
        private readonly RecordingsService $recordings,
    ) {
    }

    public function jobTypeId(): string
    {
        return 'recordings-reconcile';
    }

    public function handle(string $runId, string $scopeKey): string
    {
        $r = $this->recordings->reconcileAll();

        return sprintf('indexed=%d discarded=%d', $r['indexed'], $r['discarded']);
    }
}
