<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Jobs;

final class ImportUndoHandler extends ImportNoopHandler
{
    public function jobTypeId(): string
    {
        return 'captainimport.undo';
    }
}
