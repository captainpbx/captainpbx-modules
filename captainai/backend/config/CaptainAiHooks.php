<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainAi\Config;

use CaptainPbx\CaptainCore\Database\Audit\AuditSkipTables;

/** Usage records and agent calls are their own history. */
final class CaptainAiHooks implements AuditSkipTables
{
    public function auditSkipTables(): array
    {
        return ['captainai_usage_records', 'captainai_agent_sessions'];
    }
}
