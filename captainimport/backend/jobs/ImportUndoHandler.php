<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Jobs;

use CaptainPbx\CaptainCore\Jobs\JobHandler;
use CaptainPbx\Modules\CaptainImport\Service\ImportUndoService;

final class ImportUndoHandler implements JobHandler
{
    public function __construct(
        private readonly ImportUndoService $undo,
    ) {
    }

    public function jobTypeId(): string
    {
        return 'captainimport.undo';
    }

    public function handle(string $runId, string $scopeKey): string
    {
        return $this->undo->undo($scopeKey);
    }
}
