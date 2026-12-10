<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Groups\Service;

use CaptainPbx\CaptainCore\Database\Connection;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;
use CaptainPbx\Modules\Groups\Module;

/**
 * Team rows without UserLookup, so Extensions can assign a team without a DI cycle.
 */
final class GroupsTeamStore
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly CurrentTenant $current,
        private readonly Connection $connection,
        private readonly TenantLookup $tenants,
    ) {
    }

    public function ensureSeeded(): void
    {
        $ctx = $this->current->requireTenant();
        if (!$this->tenants->exists((string) $ctx->tenantId())) {
            return;
        }
        $records = $this->factory->tenant('groups_groups', $ctx);
        foreach (Module::SEED as $seed) {
            $existing = $records->where(['seed_key' => $seed['key']]);
            if ($existing !== []) {
                $row = $existing[0];
                $patch = [];
                if ((string) ($row['name'] ?? '') !== $seed['name']) {
                    $patch['name'] = $seed['name'];
                }
                if ((string) ($row['description'] ?? '') !== $seed['description']) {
                    $patch['description'] = $seed['description'];
                }
                if ($patch !== []) {
                    $records->update((string) $row['id'], $patch);
                }
                continue;
            }
            $byName = $records->where(['name' => $seed['name']]);
            if ($byName === [] && $seed['key'] === Module::GENERAL_KEY) {
                // Prior label before rename to Organization-wide
                $byName = $records->where(['name' => 'General']);
            }
            if ($byName !== []) {
                $records->update((string) $byName[0]['id'], [
                    'seed_key' => $seed['key'],
                    'name' => $seed['name'],
                    'description' => $seed['description'],
                ]);
                continue;
            }
            $records->insert([
                'name' => $seed['name'],
                'description' => $seed['description'],
                'status' => 'active',
                'seed_key' => $seed['key'],
            ]);
        }
    }

    /**
     * @return list<array{id: string, name: string, seed_key: string|null}>
     */
    public function catalog(): array
    {
        $this->ensureSeeded();
        $ctx = $this->current->requireTenant();
        $out = [];
        foreach ($this->factory->tenant('groups_groups', $ctx)->all() as $row) {
            $key = $row['seed_key'] ?? null;
            $out[] = [
                'id' => (string) $row['id'],
                'name' => (string) $row['name'],
                'seed_key' => is_string($key) && $key !== '' ? $key : null,
            ];
        }

        return $out;
    }

    /**
     * @return array{id: string, name: string, seed_key: string|null}|null
     */
    public function find(string $id): ?array
    {
        $id = strtoupper(trim($id));
        if ($id === '') {
            return null;
        }
        $row = $this->factory->tenant('groups_groups', $this->current->requireTenant())->find($id);
        if ($row === null) {
            return null;
        }
        $key = $row['seed_key'] ?? null;

        return [
            'id' => (string) $row['id'],
            'name' => (string) $row['name'],
            'seed_key' => is_string($key) && $key !== '' ? $key : null,
        ];
    }

    /**
     * @return array{id: string, name: string}
     */
    public function resolveAndAssign(?string $teamId, ?string $teamName, ?string $ownerUserId): array
    {
        $this->ensureSeeded();
        $ctx = $this->current->requireTenant();
        $records = $this->factory->tenant('groups_groups', $ctx);
        $row = null;
        $id = trim((string) $teamId);
        if ($id !== '') {
            $row = $records->find($id);
        }
        $name = trim((string) $teamName);
        if ($row === null && $name !== '') {
            $match = $records->where(['name' => $name]);
            $row = $match[0] ?? null;
        }
        if ($row === null) {
            $general = $records->where(['seed_key' => Module::GENERAL_KEY]);
            $row = $general[0] ?? null;
        }
        if ($row === null) {
            return ['id' => '', 'name' => 'Organization-wide'];
        }
        $resolvedId = (string) $row['id'];
        $userId = trim((string) $ownerUserId);
        if ($userId !== '') {
            $members = $this->factory->tenant('groups_memberships', $ctx);
            if ($members->where(['group_id' => $resolvedId, 'user_id' => $userId]) === []) {
                $members->insert(['group_id' => $resolvedId, 'user_id' => $userId]);
            }
        }

        return ['id' => $resolvedId, 'name' => (string) $row['name']];
    }

    /**
     * @param list<string> $userIds
     * @return array<string, list<array{id: string, name: string}>>
     */
    public function teamsForUsers(array $userIds, ?string $tenantId = null): array
    {
        $ids = [];
        foreach ($userIds as $raw) {
            $id = strtoupper(trim((string) $raw));
            if ($id !== '') {
                $ids[$id] = $id;
            }
        }
        $ids = array_values($ids);
        $out = [];
        foreach ($ids as $id) {
            $out[$id] = [];
        }
        if ($ids === []) {
            return $out;
        }
        $ctx = $tenantId !== null ? TenantContext::forTenant($tenantId) : $this->current->requireTenant();
        $m = $this->connection->quoteIdentifier('groups_memberships');
        $g = $this->connection->quoteIdentifier('groups_groups');
        $uid = $this->connection->quoteIdentifier('user_id');
        $gid = $this->connection->quoteIdentifier('group_id');
        $tid = $this->connection->quoteIdentifier('tenant_id');
        $idCol = $this->connection->quoteIdentifier('id');
        $nameCol = $this->connection->quoteIdentifier('name');
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $rows = $this->connection->select(
            'SELECT m.' . $uid . ' AS user_id, g.' . $idCol . ' AS id, g.' . $nameCol . ' AS name'
            . ' FROM ' . $m . ' m INNER JOIN ' . $g . ' g ON g.' . $idCol . ' = m.' . $gid
            . ' AND g.' . $tid . ' = m.' . $tid
            . ' WHERE m.' . $tid . ' = ? AND m.' . $uid . ' IN (' . $placeholders . ')'
            . ' ORDER BY g.' . $nameCol . ' ASC',
            [$ctx->tenantId(), ...$ids],
        );
        foreach ($rows as $row) {
            $userId = strtoupper((string) $row['user_id']);
            if (!isset($out[$userId])) {
                $out[$userId] = [];
            }
            $out[$userId][] = [
                'id' => (string) $row['id'],
                'name' => (string) $row['name'],
            ];
        }

        return $out;
    }
}
