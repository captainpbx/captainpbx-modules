<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Jobs;

final class ImportValidateHandler extends ImportNoopHandler
{
    public function jobTypeId(): string
    {
        return 'captainimport.validate';
    }
}
