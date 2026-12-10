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
        if (str_ends_with($scopeKey, ':*')) {
            return $this->undo->undoAll(substr($scopeKey, 0, -2));
        }

        return $this->undo->undo($scopeKey);
    }
}
