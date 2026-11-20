<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Directory\Service;

use CaptainPbx\CaptainCore\Database\Connection;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;

/**
 * Resolves which shared list contact ids a user may see.
 * Group membership loaded once per request via caller-supplied group ids.
 */
final class DirectoryAcl
{
    /** @var list<string>|null */
    private ?array $groupIdsCache = null;

    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly Connection $connection,
        private readonly CurrentTenant $current,
    ) {
    }

    /**
     * External contact ids present on at least one shared/template list visible to the user.
     *
     * @return list<string>
     */
    public function visibleContactIds(string $userId): array
    {
        $listIds = $this->visibleListIds($userId);
        if ($listIds === []) {
            return [];
        }
        $tenantId = $this->current->requireTenant()->tenantId();
        $placeholders = implode(',', array_fill(0, count($listIds), '?'));
        $sql = 'SELECT DISTINCT ' . $this->qi('ref_id') . ' AS id FROM ' . $this->qi('directory_list_members')
            . ' WHERE ' . $this->qi('tenant_id') . ' = ? AND ' . $this->qi('ref_kind') . ' = ?'
            . ' AND ' . $this->qi('list_id') . ' IN (' . $placeholders . ')';
        $ids = [];
        foreach ($this->connection->select($sql, [$tenantId, 'contact', ...$listIds]) as $row) {
            $ids[] = (string) $row['id'];
        }

        return $ids;
    }

    /**
     * @return list<string>
     */
    public function visibleListIds(string $userId): array
    {
        $ctx = $this->current->requireTenant();
        $tenantId = $ctx->tenantId();
        $groupIds = $this->groupIdsForUser($userId);
        $out = [];

        $sql = 'SELECT * FROM ' . $this->qi('directory_lists')
            . ' WHERE ' . $this->qi('tenant_id') . ' = ? AND ' . $this->qi('status') . ' = ?'
            . ' AND ' . $this->qi('list_type') . ' IN (?, ?)';
        foreach ($this->connection->select($sql, [$tenantId, 'active', 'shared', 'favorites_template']) as $list) {
            $listId = (string) $list['id'];
            $visibility = (string) ($list['visibility'] ?? 'all');
            if ($visibility === 'all') {
                $out[] = $listId;
                continue;
            }
            if ($this->listAllowsUser($listId, $userId, $groupIds)) {
                $out[] = $listId;
            }
        }

        // Own private lists
        foreach ($this->factory->tenant('directory_lists', $ctx)->where([
            'list_type' => 'private',
            'owner_user_id' => $userId,
            'status' => 'active',
        ]) as $list) {
            $out[] = (string) $list['id'];
        }

        return array_values(array_unique($out));
    }

    /**
     * @param list<string> $groupIds
     */
    public function listAllowsUser(string $listId, string $userId, ?array $groupIds = null): bool
    {
        $groupIds ??= $this->groupIdsForUser($userId);
        $ctx = $this->current->requireTenant();
        foreach ($this->factory->tenant('directory_list_acl', $ctx)->where(['list_id' => $listId]) as $acl) {
            $kind = (string) $acl['subject_kind'];
            $sid = (string) $acl['subject_id'];
            if ($kind === 'user' && $sid === $userId) {
                return true;
            }
            if ($kind === 'group' && in_array($sid, $groupIds, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    public function groupIdsForUser(string $userId): array
    {
        if ($this->groupIdsCache !== null) {
            return $this->groupIdsCache;
        }
        $ids = [];
        $ctx = $this->current->requireTenant();
        foreach ($this->factory->tenant('groups_memberships', $ctx)->where(['user_id' => $userId]) as $row) {
            $ids[] = (string) $row['group_id'];
        }
        $this->groupIdsCache = $ids;

        return $ids;
    }

    private function qi(string $name): string
    {
        return $this->connection->quoteIdentifier($name);
    }
}
