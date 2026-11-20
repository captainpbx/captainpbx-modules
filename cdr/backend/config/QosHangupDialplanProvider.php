<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CDR\Config;

use CaptainPbx\CaptainCore\Dialplan\DialplanProvider;
use CaptainPbx\CaptainCore\Dialplan\QosHangupDialplan;

final class QosHangupDialplanProvider implements DialplanProvider
{
    public function fragments(): array
    {
        return [QosHangupDialplan::fragment()];
    }
}
