<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainConnect\Config;

use CaptainPbx\CaptainCore\Database\Audit\AuditSkipTables;

/** Event history, deliveries and stream logs keep their own 7-day history instead of the audit log. */
final class ConnectHooks implements AuditSkipTables
{
    public function auditSkipTables(): array
    {
        return [
            'captainconnect_events',
            'captainconnect_deliveries',
            'captainconnect_media',
            'captainconnect_state',
        ];
    }
}
