<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Jobs;

final class ImportSshPullHandler extends ImportNoopHandler
{
    public function jobTypeId(): string
    {
        return 'captainimport.ssh_pull';
    }
}
