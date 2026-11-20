<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Directory\Service;

use CaptainPbx\Modules\Directory\Module;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Database\Validation\Validator;
use CaptainPbx\CaptainCore\Http\ConflictException;
use CaptainPbx\CaptainCore\Http\NotFoundException;
use CaptainPbx\CaptainCore\Logging\AppLogger;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use CaptainPbx\CaptainCore\Security\UserLookup;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;
use CaptainPbx\CaptainCore\Tenancy\TeamDirectory;

final class DirectoryListService
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly CurrentTenant $current,
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
        private readonly UserLookup $users,
        private readonly DirectoryAcl $acl,
        private readonly DirectoryContactService $contacts,
        private readonly Validator $validator,
        private readonly AppLogger $log,
        private readonly TeamDirectory $teams,
    ) {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listLists(): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'directory.read');
        $userId = $this->currentUserId();
        $canWrite = $this->authorizer->can($this->session->requireIdentity(), 'directory.write');
        $visible = array_flip($this->acl->visibleListIds($userId));
        $out = [];
        $ctx = $this->current->requireTenant();
        foreach ($this->factory->tenant('directory_lists', $ctx)->all() as $row) {
            $id = (string) $row['id'];
            if (!$canWrite && !isset($visible[$id])) {
                continue;
            }
            $out[] = $this->publicList($row, false);
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    public function get(string $id): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'directory.read');
        $row = $this->requireList($id);
        $this->assertCanSeeList($row);

        return $this->publicList($row, true);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function create(array $payload): array
    {
        $type = strtolower(trim((string) ($payload['list_type'] ?? 'shared')));
        $starterKind = strtolower(trim((string) ($payload['starter_kind'] ?? '')));
        if ($type === 'office_starter' || $type === 'pbx_favorites') {
            $type = 'favorites_template';
            $starterKind = 'office';
        } elseif ($type === 'team_starter' || $type === 'team_favorites') {
            $type = 'favorites_template';
            $starterKind = 'team';
        }
        $isStarter = $this->truthy($payload['is_starter'] ?? false) || $starterKind === 'office' || $starterKind === 'team';
        if (!in_array($type, ['shared', 'private', 'favorites_template'], true)) {
            throw new ValidationException(['list_type' => ['invalid']]);
        }
        if ($isStarter) {
            $type = 'favorites_template';
        }
        if ($type === 'private') {
            $this->authorizer->authorize($this->session->requireIdentity(), 'directory.read');
        } else {
            $this->authorizer->authorize($this->session->requireIdentity(), 'directory.write');
        }
        $name = trim((string) ($payload['name'] ?? ''));
        $this->validator->assert(['name' => $name], ['name' => ['required', 'string']]);
        $visibility = strtolower(trim((string) ($payload['visibility'] ?? 'all')));
        if (!in_array($visibility, ['all', 'restricted'], true)) {
            $visibility = 'all';
        }
        $teamId = $this->normalizeListTeamId($payload['team_id'] ?? null, $isStarter, $starterKind);
        if ($isStarter) {
            $this->assertUniqueStarter($teamId, null);
        }
        $userId = $this->currentUserId();
        $ctx = $this->current->requireTenant();
        $id = $this->factory->tenant('directory_lists', $ctx)->insert([
            'name' => $name,
            'description' => trim((string) ($payload['description'] ?? '')),
            'list_type' => $type,
            'owner_user_id' => $type === 'private' ? $userId : null,
            'visibility' => $type === 'private' ? 'restricted' : $visibility,
            'status' => 'active',
            'team_id' => $teamId,
            'is_starter' => $isStarter ? 1 : 0,
        ]);
        $this->log->info('Directory', 'list.create', 'Created list ' . $name);

        return $this->get($id);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function update(string $id, array $payload): array
    {
        $row = $this->requireList($id);
        $this->assertCanWriteList($row);
        $name = array_key_exists('name', $payload) ? trim((string) $payload['name']) : (string) $row['name'];
        $description = array_key_exists('description', $payload)
            ? trim((string) $payload['description'])
            : (string) $row['description'];
        $visibility = array_key_exists('visibility', $payload)
            ? strtolower(trim((string) $payload['visibility']))
            : (string) $row['visibility'];
        if (!in_array($visibility, ['all', 'restricted'], true)) {
            $visibility = (string) $row['visibility'];
        }
        $isStarter = array_key_exists('is_starter', $payload)
            ? $this->truthy($payload['is_starter'])
            : ((int) ($row['is_starter'] ?? 0) === 1);
        $starterKind = strtolower(trim((string) ($payload['starter_kind'] ?? '')));
        if ($starterKind === 'office') {
            $isStarter = true;
        } elseif ($starterKind === 'team') {
            $isStarter = true;
        }
        if ($isStarter && (string) $row['list_type'] !== 'favorites_template') {
            throw new ValidationException(['is_starter' => ['template_only']]);
        }
        $teamId = $isStarter
            ? $this->normalizeListTeamId(
                array_key_exists('team_id', $payload) ? $payload['team_id'] : ($row['team_id'] ?? null),
                true,
                $starterKind !== '' ? $starterKind : (((string) ($row['team_id'] ?? '')) !== '' ? 'team' : 'office'),
            )
            : (array_key_exists('team_id', $payload) ? $this->normalizeListTeamId($payload['team_id'], false, '') : ($row['team_id'] ?? null));
        if ($isStarter) {
            $this->assertUniqueStarter($teamId, $id);
        }
        $this->factory->tenant('directory_lists', $this->current->requireTenant())->update($id, [
            'name' => $name,
            'description' => $description,
            'visibility' => (string) $row['list_type'] === 'private' ? 'restricted' : $visibility,
            'team_id' => $teamId,
            'is_starter' => $isStarter ? 1 : 0,
        ]);

        return $this->get($id);
    }

    public function delete(string $id): void
    {
        $row = $this->requireList($id);
        $this->assertCanWriteList($row);
        $ctx = $this->current->requireTenant();
        foreach ($this->factory->tenant('directory_list_members', $ctx)->where(['list_id' => $id]) as $m) {
            $this->factory->tenant('directory_list_members', $ctx)->delete((string) $m['id']);
        }
        foreach ($this->factory->tenant('directory_list_acl', $ctx)->where(['list_id' => $id]) as $a) {
            $this->factory->tenant('directory_list_acl', $ctx)->delete((string) $a['id']);
        }
        $this->factory->tenant('directory_lists', $ctx)->delete($id);
    }

    /**
     * @return array{items: list<array<string, mixed>>, next_cursor: ?string, member_count: int}
     */
    public function members(string $id, ?string $cursor, ?int $limit): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'directory.read');
        $list = $this->requireList($id);
        $this->assertCanSeeList($list);
        $limit = $limit === null || $limit < 1 ? Module::PAGE_DEFAULT : min(Module::PAGE_MAX, $limit);
        $ctx = $this->current->requireTenant();
        $members = $this->factory->tenant('directory_list_members', $ctx);
        $predicates = [['list_id', '=', $id]];
        $total = $members->filterPageCount($predicates);
        $offset = 0;
        if ($cursor !== null && $cursor !== '') {
            $decoded = base64_decode($cursor, true);
            if (is_string($decoded) && str_starts_with($decoded, 'off:')) {
                $offset = max(0, (int) substr($decoded, 4));
            }
        }
        $slice = $members->filterPage($predicates, 'sort_order', 'ASC', $limit, $offset);
        $refs = [];
        foreach ($slice as $row) {
            $refs[] = ['kind' => (string) $row['ref_kind'], 'id' => (string) $row['ref_id']];
        }
        $resolved = $this->contacts->resolveMany($refs);
        $items = [];
        foreach ($slice as $row) {
            $ref = ContactRef::encode((string) $row['ref_kind'], (string) $row['ref_id']);
            $items[] = [
                'member_id' => (string) $row['id'],
                'ref' => $ref,
                'sort_order' => (int) $row['sort_order'],
                'contact' => $resolved[$ref] ?? null,
            ];
        }
        $next = null;
        if ($offset + count($slice) < $total) {
            $next = base64_encode('off:' . ($offset + $limit));
        }

        return ['items' => $items, 'next_cursor' => $next, 'member_count' => $total];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function addMembers(string $id, array $payload): array
    {
        $list = $this->requireList($id);
        $this->assertCanWriteList($list);
        $refs = $payload['refs'] ?? [];
        if (!is_array($refs) || $refs === []) {
            throw new ValidationException(['refs' => ['required']]);
        }
        $ctx = $this->current->requireTenant();
        $members = $this->factory->tenant('directory_list_members', $ctx);
        $existingCount = $members->count([['list_id', '=', $id]]);
        $maxOrder = 0;
        foreach ($members->filterPage([['list_id', '=', $id]], 'sort_order', 'DESC', 1, 0) as $row) {
            $maxOrder = (int) $row['sort_order'];
        }
        $cap = $this->memberCapFor($list);
        $parsedNew = [];
        foreach ($refs as $raw) {
            if (!is_string($raw) && !is_array($raw)) {
                continue;
            }
            $parsed = is_string($raw)
                ? ContactRef::parse($raw)
                : ContactRef::fromPayload($raw);
            $this->contacts->get(ContactRef::encode($parsed['kind'], $parsed['id']));
            $already = $members->where([
                'list_id' => $id,
                'ref_kind' => $parsed['kind'],
                'ref_id' => $parsed['id'],
            ]);
            if ($already !== []) {
                continue;
            }
            $key = $parsed['kind'] . ':' . $parsed['id'];
            $parsedNew[$key] = $parsed;
        }
        if ($cap !== null && $existingCount + count($parsedNew) > $cap) {
            throw new ConflictException($this->starterCapMessage($list, $cap));
        }
        foreach ($parsedNew as $parsed) {
            ++$maxOrder;
            $members->insert([
                'list_id' => $id,
                'ref_kind' => $parsed['kind'],
                'ref_id' => $parsed['id'],
                'sort_order' => $maxOrder,
            ]);
        }

        return $this->get($id);
    }

    public function removeMember(string $id, string $memberId): array
    {
        $list = $this->requireList($id);
        $this->assertCanWriteList($list);
        $ctx = $this->current->requireTenant();
        $row = $this->factory->tenant('directory_list_members', $ctx)->find($memberId);
        if ($row === null || (string) $row['list_id'] !== $id) {
            throw new NotFoundException('Member not found');
        }
        $this->factory->tenant('directory_list_members', $ctx)->delete($memberId);

        return $this->get($id);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function setAcl(string $id, array $payload): array
    {
        $list = $this->requireList($id);
        $this->authorizer->authorize($this->session->requireIdentity(), 'directory.write');
        if ((string) $list['list_type'] === 'private') {
            throw new ValidationException(['acl' => ['private_list']]);
        }
        $entries = $payload['acl'] ?? null;
        if (!is_array($entries)) {
            throw new ValidationException(['acl' => ['required']]);
        }
        $ctx = $this->current->requireTenant();
        $acl = $this->factory->tenant('directory_list_acl', $ctx);
        foreach ($acl->where(['list_id' => $id]) as $row) {
            $acl->delete((string) $row['id']);
        }
        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $kind = strtolower(trim((string) ($entry['subject_kind'] ?? '')));
            $sid = strtoupper(trim((string) ($entry['subject_id'] ?? '')));
            if ($kind === 'user') {
                if ($this->users->findInCurrentTenant($sid) === null) {
                    throw new ValidationException(['acl' => ['unknown_user']]);
                }
            } elseif ($kind === 'group') {
                if ($this->factory->tenant('groups_groups', $ctx)->find($sid) === null) {
                    throw new ValidationException(['acl' => ['unknown_group']]);
                }
            } else {
                throw new ValidationException(['acl' => ['invalid_subject']]);
            }
            $acl->insert([
                'list_id' => $id,
                'subject_kind' => $kind,
                'subject_id' => $sid,
            ]);
        }
        $this->factory->tenant('directory_lists', $ctx)->update($id, [
            'visibility' => $entries === [] ? 'all' : 'restricted',
        ]);

        return $this->get($id);
    }

    /**
     * @return array<string, mixed>
     */
    private function requireList(string $id): array
    {
        $row = $this->factory->tenant('directory_lists', $this->current->requireTenant())->find($id);
        if ($row === null) {
            throw new NotFoundException('List not found');
        }

        return $row;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function assertCanSeeList(array $row): void
    {
        if ($this->authorizer->can($this->session->requireIdentity(), 'directory.write')) {
            return;
        }
        $userId = $this->currentUserId();
        if ((string) $row['list_type'] === 'private' && (string) ($row['owner_user_id'] ?? '') === $userId) {
            return;
        }
        if (in_array($row['id'], $this->acl->visibleListIds($userId), true)) {
            return;
        }
        throw new NotFoundException('List not found');
    }

    /**
     * @param array<string, mixed> $row
     */
    private function assertCanWriteList(array $row): void
    {
        if ((string) $row['list_type'] === 'private') {
            $this->authorizer->authorize($this->session->requireIdentity(), 'directory.read');
            if ((string) ($row['owner_user_id'] ?? '') !== $this->currentUserId()
                && !$this->authorizer->can($this->session->requireIdentity(), 'directory.admin')) {
                throw new NotFoundException('List not found');
            }

            return;
        }
        $this->authorizer->authorize($this->session->requireIdentity(), 'directory.write');
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function publicList(array $row, bool $withAcl): array
    {
        $ctx = $this->current->requireTenant();
        $memberCount = $this->factory->tenant('directory_list_members', $ctx)->count([['list_id', '=', (string) $row['id']]]);
        $out = [
            'id' => (string) $row['id'],
            'name' => (string) $row['name'],
            'description' => (string) $row['description'],
            'list_type' => (string) $row['list_type'],
            'visibility' => (string) $row['visibility'],
            'owner_user_id' => $row['owner_user_id'] ?? null,
            'team_id' => $row['team_id'] ?? null,
            'is_starter' => (int) ($row['is_starter'] ?? 0) === 1,
            'starter_kind' => $this->starterKind($row),
            'favorites_scope' => $this->favoritesScope($row),
            'member_cap' => $this->memberCapFor($row),
            'status' => (string) $row['status'],
            'member_count' => $memberCount,
        ];
        if ($withAcl) {
            $acl = [];
            foreach ($this->factory->tenant('directory_list_acl', $ctx)->where(['list_id' => (string) $row['id']]) as $a) {
                $acl[] = [
                    'subject_kind' => (string) $a['subject_kind'],
                    'subject_id' => (string) $a['subject_id'],
                ];
            }
            $out['acl'] = $acl;
        }

        return $out;
    }

    /**
     * Team Favorites if the user has a team pack; else PBX Favorites. Exclusive - not merged.
     *
     * @return list<string>
     */
    public function starterRefsForUser(?string $teamId): array
    {
        $list = null;
        if ($teamId !== null && $teamId !== '') {
            $list = $this->findStarter($teamId);
        }
        if ($list === null) {
            $list = $this->findStarter(null);
        }
        if ($list === null) {
            return [];
        }
        $cap = $this->memberCapFor($list) ?? Module::STARTER_APPLY_MAX;
        $refs = [];
        $seen = [];
        foreach ($this->memberRefStrings((string) $list['id'], $cap) as $ref) {
            if (isset($seen[$ref])) {
                continue;
            }
            $seen[$ref] = true;
            $refs[] = $ref;
            if (count($refs) >= Module::STARTER_APPLY_MAX) {
                return $refs;
            }
        }

        return $refs;
    }

    /**
     * @param array<string, mixed> $row
     */
    public function memberCapFor(array $row): ?int
    {
        if ((int) ($row['is_starter'] ?? 0) !== 1) {
            return null;
        }

        return $this->starterKind($row) === 'team' ? Module::STARTER_TEAM_MAX : Module::STARTER_OFFICE_MAX;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function starterKind(array $row): ?string
    {
        if ((int) ($row['is_starter'] ?? 0) !== 1) {
            return null;
        }

        return trim((string) ($row['team_id'] ?? '')) !== '' ? 'team' : 'office';
    }

    /**
     * @param array<string, mixed> $row
     */
    private function favoritesScope(array $row): ?string
    {
        if ((int) ($row['is_starter'] ?? 0) !== 1 && (string) ($row['list_type'] ?? '') !== 'favorites_template') {
            return null;
        }
        if ((int) ($row['is_starter'] ?? 0) !== 1) {
            return null;
        }

        return trim((string) ($row['team_id'] ?? '')) !== '' ? 'team' : 'pbx';
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findStarter(?string $teamId): ?array
    {
        $ctx = $this->current->requireTenant();
        $want = $teamId === null ? '' : strtoupper($teamId);
        foreach ($this->factory->tenant('directory_lists', $ctx)->where([
            'list_type' => 'favorites_template',
            'is_starter' => 1,
            'status' => 'active',
        ]) as $row) {
            $have = strtoupper(trim((string) ($row['team_id'] ?? '')));
            if ($have === $want) {
                return $row;
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function memberRefStrings(string $listId, int $limit): array
    {
        $limit = max(1, $limit);
        $ctx = $this->current->requireTenant();
        $out = [];
        foreach ($this->factory->tenant('directory_list_members', $ctx)->filterPage(
            [['list_id', '=', $listId]],
            'sort_order',
            'ASC',
            $limit,
            0,
        ) as $row) {
            $out[] = ContactRef::encode((string) $row['ref_kind'], (string) $row['ref_id']);
        }

        return $out;
    }

    private function normalizeListTeamId(mixed $raw, bool $isStarter, string $starterKind): ?string
    {
        $teamId = strtoupper(trim((string) $raw));
        if ($isStarter && ($starterKind === 'team' || ($starterKind === '' && $teamId !== ''))) {
            if ($teamId === '' || $this->teams->findTeam($teamId) === null) {
                throw new ValidationException(['team_id' => ['required']]);
            }

            return $teamId;
        }
        if ($isStarter) {
            return null;
        }
        if ($teamId === '') {
            return null;
        }
        if ($this->teams->findTeam($teamId) === null) {
            throw new ValidationException(['team_id' => ['unknown']]);
        }

        return $teamId;
    }

    private function assertUniqueStarter(?string $teamId, ?string $exceptId): void
    {
        $want = $teamId === null ? '' : strtoupper($teamId);
        $ctx = $this->current->requireTenant();
        foreach ($this->factory->tenant('directory_lists', $ctx)->where([
            'list_type' => 'favorites_template',
            'is_starter' => 1,
        ]) as $row) {
            if ($exceptId !== null && (string) $row['id'] === $exceptId) {
                continue;
            }
            $have = strtoupper(trim((string) ($row['team_id'] ?? '')));
            if ($have !== $want) {
                continue;
            }
            throw new ConflictException(
                $want === ''
                    ? 'PBX Favorites already exists for this organization.'
                    : 'This team already has Favorites.',
            );
        }
    }

    /**
     * @param array<string, mixed> $list
     */
    private function starterCapMessage(array $list, int $cap): string
    {
        $kind = $this->starterKind($list);
        $who = $kind === 'team' ? 'team' : 'PBX';

        return 'This ' . $who . ' Favorites list is limited to ' . $cap
            . ' names. People can still add their own Favorites (up to '
            . Module::FAVORITES_HARD . '). Only the first ' . Module::FAVORITES_BLF_SLICE . ' Favorites show a lamp.';
    }

    private function truthy(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (int) $value === 1;
        }
        $s = strtolower(trim((string) $value));

        return in_array($s, ['1', 'true', 'yes', 'on'], true);
    }

    private function currentUserId(): string
    {
        return $this->session->requireIdentity()->id;
    }
}
