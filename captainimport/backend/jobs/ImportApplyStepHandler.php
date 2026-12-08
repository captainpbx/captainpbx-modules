<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Jobs;

use CaptainPbx\CaptainCore\Jobs\JobHandler;
use CaptainPbx\Modules\CaptainImport\Service\ImportApplyService;

final class ImportApplyStepHandler implements JobHandler
{
    public function __construct(
        private readonly ImportApplyService $apply,
    ) {
    }

    public function jobTypeId(): string
    {
        return 'captainimport.apply_step';
    }

    public function handle(string $runId, string $scopeKey): string
    {
        return $this->apply->apply($scopeKey);
    }
}
