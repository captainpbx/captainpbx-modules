<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Jobs;

final class ImportCleanupHandler extends ImportNoopHandler
{
    public function jobTypeId(): string
    {
        return 'captainimport.cleanup';
    }
}
