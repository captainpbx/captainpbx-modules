<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Jobs;

final class ImportMediaHandler extends ImportNoopHandler
{
    public function jobTypeId(): string
    {
        return 'captainimport.media';
    }
}
