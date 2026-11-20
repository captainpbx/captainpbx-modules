<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Users\Rbac;

use CaptainPbx\CaptainCore\Database\Connection;
use CaptainPbx\CaptainCore\Tenancy\TenantAccessList;
use CaptainPbx\CaptainCore\Tenancy\TenantMembershipChecker;

/**
 * UserTenant directory. Cross-tenant listing is identity-scoped (user_id = this account).
 */
final class MembershipDirectory implements TenantMembershipChecker, TenantAccessList
{
    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    public function belongs(string $accountId, string $tenantId): bool
    {
        $table = $this->connection->quoteIdentifier('users_user_tenants');
        $row = $this->connection->selectOne(
            'SELECT id FROM ' . $table . ' WHERE user_id = ? AND tenant_id = ?',
            [$accountId, $tenantId],
        );

        return $row !== null;
    }

    public function tenantIdsFor(string $accountId): array
    {
        $table = $this->connection->quoteIdentifier('users_user_tenants');
        $rows = $this->connection->select(
            'SELECT tenant_id FROM ' . $table . ' WHERE user_id = ? ORDER BY tenant_id',
            [$accountId],
        );
        $ids = [];
        foreach ($rows as $row) {
            $ids[] = (string) $row['tenant_id'];
        }

        return $ids;
    }
}
