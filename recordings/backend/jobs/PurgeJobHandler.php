<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Recordings\Jobs;

use CaptainPbx\Modules\Recordings\Service\RecordingsService;
use CaptainPbx\CaptainCore\Jobs\JobHandler;

final class PurgeJobHandler implements JobHandler
{
    public function __construct(
        private readonly RecordingsService $recordings,
    ) {
    }

    public function jobTypeId(): string
    {
        return 'recordings-purge';
    }

    public function handle(string $runId, string $scopeKey): string
    {
        $r = $this->recordings->archiveAll();

        return sprintf('archived=%d tars=%d', $r['archived'], $r['tars']);
    }
}
