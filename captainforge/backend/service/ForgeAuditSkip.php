<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainForge\Service;

use CaptainPbx\CaptainCore\Database\Audit\AuditSkipTables;

/** Config text can hold passwords. It keeps its own history, with who saved it. */
final class ForgeAuditSkip implements AuditSkipTables
{
    public function auditSkipTables(): array
    {
        return ['captainforge_files', 'captainforge_versions', 'captainforge_templates', 'captainforge_items', 'captainforge_shares', 'captainforge_item_versions'];
    }
}
