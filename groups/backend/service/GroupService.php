<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Groups\Service;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Database\Validation\Validator;
use CaptainPbx\CaptainCore\Http\NotFoundException;
use CaptainPbx\CaptainCore\Logging\AppLogger;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use CaptainPbx\CaptainCore\Security\UserLookup;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;
use CaptainPbx\Modules\Groups\Module;

final class GroupService
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly CurrentTenant $current,
        private readonly UserLookup $users,
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
        private readonly Validator $validator,
        private readonly AppLogger $log,
        private readonly GroupsTeamStore $teams,
    ) {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function list(): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'groups.read');
        $this->teams->ensureSeeded();
        $ctx = $this->current->requireTenant();
        $members = $this->factory->tenant('groups_memberships', $ctx);
        $out = [];
        foreach ($this->factory->tenant('groups_groups', $ctx)->all() as $row) {
            $out[] = [
                'id' => $row['id'],
                'name' => $row['name'],
                'description' => $row['description'],
                'status' => $row['status'],
                'seed_key' => $row['seed_key'] ?? null,
                'member_count' => $members->count([['group_id', '=', $row['id']]]),
                'calling_outside_policy_id' => $this->outsidePolicyId($row),
                'calling_internal_policy_id' => trim((string) ($row['calling_internal_policy_id'] ?? '')),
                'calling_policy_id' => $this->outsidePolicyId($row),
            ];
        }

        return $out;
    }

    /**
     * Seeded catalog for Team dropdowns. Does not require groups.read.
     *
     * @return list<array{id: string, name: string, seed_key: string|null}>
     */
    public function teamCatalog(): array
    {
        return $this->teams->catalog();
    }

    /**
     * @return array<string, mixed>
     */
    public function get(string $id): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'groups.read');

        return $this->publicRow($this->requireGroup($id));
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function create(array $payload): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'groups.write');
        $ctx = $this->current->requireTenant();
        $name = trim((string) ($payload['name'] ?? ''));
        $description = trim((string) ($payload['description'] ?? ''));
        $this->validator->assert(['name' => $name], ['name' => ['required', 'string']]);
        if ($this->factory->tenant('groups_groups', $ctx)->where(['name' => $name]) !== []) {
            throw new ValidationException(['name' => ['unique']]);
        }
        $id = $this->factory->tenant('groups_groups', $ctx)->insert([
            'name' => $name,
            'description' => $description,
            'status' => 'active',
        ]);
        $this->log->info('Groups', 'group.create', 'Created group ' . $name);

        return $this->get($id);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function update(string $id, array $payload): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'groups.write');
        $row = $this->requireGroup($id);
        $name = trim((string) ($payload['name'] ?? $row['name']));
        $description = trim((string) ($payload['description'] ?? $row['description']));
        if ((string) ($row['seed_key'] ?? '') === Module::GENERAL_KEY) {
            $name = (string) $row['name'];
        }
        $fields = [
            'name' => $name,
            'description' => $description,
        ];
        if (array_key_exists('calling_outside_policy_id', $payload) || array_key_exists('calling_policy_id', $payload)) {
            $out = trim((string) ($payload['calling_outside_policy_id'] ?? $payload['calling_policy_id'] ?? ''));
            $fields['calling_outside_policy_id'] = $out !== '' ? $out : null;
            $fields['calling_policy_id'] = $out !== '' ? $out : null;
        }
        if (array_key_exists('calling_internal_policy_id', $payload)) {
            $inn = trim((string) ($payload['calling_internal_policy_id'] ?? ''));
            $fields['calling_internal_policy_id'] = $inn !== '' ? $inn : null;
        }
        $this->factory->tenant('groups_groups', $this->current->requireTenant())->update($id, $fields);

        return $this->get($id);
    }

    public function delete(string $id): void
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'groups.write');
        $row = $this->requireGroup($id);
        if ((string) ($row['seed_key'] ?? '') === Module::GENERAL_KEY) {
            throw new ValidationException(['id' => ['reserved']]);
        }
        $ctx = $this->current->requireTenant();
        $members = $this->factory->tenant('groups_memberships', $ctx);
        foreach ($members->where(['group_id' => $id]) as $row) {
            $members->delete((string) $row['id']);
        }
        $this->factory->tenant('groups_groups', $ctx)->delete($id);
    }

    /**
     * @return array{
     *     members: list<array{id: string, display_name: string}>,
     *     page: int,
     *     per_page: int,
     *     total: int,
     *     page_count: int
     * }
     */
    public function listMembers(string $id, int $page, int $perPage): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'groups.read');
        $this->requireGroup($id);
        $ctx = $this->current->requireTenant();
        $records = $this->factory->tenant('groups_memberships', $ctx);
        $perPage = max(1, min(50, $perPage));
        $page = max(1, $page);
        $predicates = [['group_id', '=', $id]];
        $total = $records->filterPageCount($predicates);
        $pageCount = max(1, (int) ceil($total / $perPage));
        if ($page > $pageCount) {
            $page = $pageCount;
        }
        $rows = $records->filterPage($predicates, 'created_at', 'ASC', $perPage, ($page - 1) * $perPage);
        $members = [];
        foreach ($rows as $row) {
            $userId = (string) $row['user_id'];
            $found = $this->users->findInCurrentTenant($userId);
            $members[] = [
                'id' => $userId,
                'display_name' => is_array($found) ? (string) $found['display_name'] : $userId,
            ];
        }

        return [
            'members' => $members,
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'page_count' => $pageCount,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function addMember(string $id, array $payload): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'groups.write');
        $this->requireGroup($id);
        $ids = [];
        if (isset($payload['user_ids']) && is_array($payload['user_ids'])) {
            foreach ($payload['user_ids'] as $raw) {
                $ids[] = trim((string) $raw);
            }
        } else {
            $ids[] = trim((string) ($payload['user_id'] ?? ''));
        }
        $ids = array_values(array_unique(array_filter($ids, static fn (string $value): bool => $value !== '')));
        if ($ids === []) {
            throw new ValidationException(['user_id' => ['required']]);
        }
        $ctx = $this->current->requireTenant();
        $records = $this->factory->tenant('groups_memberships', $ctx);
        foreach ($ids as $userId) {
            if ($this->users->findInCurrentTenant($userId) === null) {
                throw new ValidationException(['user_id' => ['unknown']]);
            }
            if ($records->where(['group_id' => $id, 'user_id' => $userId]) === []) {
                $records->insert(['group_id' => $id, 'user_id' => $userId]);
            }
        }

        return $this->get($id);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function removeMembers(string $id, array $payload): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'groups.write');
        $this->requireGroup($id);
        $ids = [];
        if (isset($payload['user_ids']) && is_array($payload['user_ids'])) {
            foreach ($payload['user_ids'] as $raw) {
                $ids[] = trim((string) $raw);
            }
        } else {
            $ids[] = trim((string) ($payload['user_id'] ?? ''));
        }
        $ids = array_values(array_unique(array_filter($ids, static fn (string $value): bool => $value !== '')));
        if ($ids === []) {
            throw new ValidationException(['user_id' => ['required']]);
        }
        $ctx = $this->current->requireTenant();
        $records = $this->factory->tenant('groups_memberships', $ctx);
        foreach ($ids as $userId) {
            foreach ($records->where(['group_id' => $id, 'user_id' => $userId]) as $row) {
                $records->delete((string) $row['id']);
            }
        }

        return $this->get($id);
    }

    /**
     * @return array<string, mixed>
     */
    public function removeMember(string $id, string $userId): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'groups.write');
        $this->requireGroup($id);
        $ctx = $this->current->requireTenant();
        $records = $this->factory->tenant('groups_memberships', $ctx);
        foreach ($records->where(['group_id' => $id, 'user_id' => $userId]) as $row) {
            $records->delete((string) $row['id']);
        }

        return $this->get($id);
    }

    /**
     * @return array<string, mixed>
     */
    private function requireGroup(string $id): array
    {
        $row = $this->factory->tenant('groups_groups', $this->current->requireTenant())->find($id);
        if ($row === null) {
            throw new NotFoundException('Group not found');
        }

        return $row;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function publicRow(array $row): array
    {
        $ctx = $this->current->requireTenant();
        $members = [];
        foreach ($this->factory->tenant('groups_memberships', $ctx)->where(['group_id' => $row['id']]) as $link) {
            $members[] = (string) $link['user_id'];
        }

        return [
            'id' => $row['id'],
            'name' => $row['name'],
            'description' => $row['description'],
            'status' => $row['status'],
            'seed_key' => $row['seed_key'] ?? null,
            'members' => $members,
            'calling_outside_policy_id' => $this->outsidePolicyId($row),
            'calling_internal_policy_id' => trim((string) ($row['calling_internal_policy_id'] ?? '')),
            'calling_policy_id' => $this->outsidePolicyId($row),
        ];
    }

    /** @param array<string, mixed> $row */
    private function outsidePolicyId(array $row): string
    {
        $outside = trim((string) ($row['calling_outside_policy_id'] ?? ''));
        if ($outside !== '') {
            return $outside;
        }

        return trim((string) ($row['calling_policy_id'] ?? ''));
    }

    public function ensureSeeded(): void
    {
        $this->teams->ensureSeeded();
    }

    /**
     * @return array{id: string, name: string}
     */
    public function resolveAndAssign(?string $teamId, ?string $teamName, ?string $ownerUserId): array
    {
        return $this->teams->resolveAndAssign($teamId, $teamName, $ownerUserId);
    }
}
