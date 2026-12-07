<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Jobs;

use CaptainPbx\CaptainCore\Jobs\JobHandler;
use CaptainPbx\Modules\CaptainImport\Service\ImportStageService;

final class ImportStageHandler implements JobHandler
{
    public function __construct(
        private readonly ImportStageService $stage,
    ) {
    }

    public function jobTypeId(): string
    {
        return 'captainimport.stage';
    }

    public function handle(string $runId, string $scopeKey): string
    {
        return $this->stage->run($scopeKey);
    }
}
