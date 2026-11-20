<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Directory\Service;

use CaptainPbx\Modules\Directory\Module;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Http\ConflictException;
use CaptainPbx\CaptainCore\Http\NotFoundException;
use CaptainPbx\CaptainCore\Logging\AppLogger;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use CaptainPbx\CaptainCore\Security\UserExtensionScope;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;

final class DirectoryFavoritesService
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly CurrentTenant $current,
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
        private readonly DirectoryContactService $contacts,
        private readonly DirectoryAcl $acl,
        private readonly DirectoryListService $lists,
        private readonly UserExtensionScope $scope,
        private readonly AppLogger $log,
    ) {
    }

    /**
     * @return array{
     *   items: list<array<string, mixed>>,
     *   count: int,
     *   soft_cap: int,
     *   hard_cap: int,
     *   blf_slice: int,
     *   warn_soft: bool
     * }
     */
    public function list(): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'directory.read');
        $this->applyStartersIfNeeded();

        return $this->listPayload();
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function add(array $payload): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'directory.read');
        $userId = $this->currentUserId();
        $refs = $payload['refs'] ?? [];
        if (!is_array($refs) || $refs === []) {
            throw new ValidationException(['refs' => ['required']]);
        }
        $existing = $this->favoriteRows($userId);
        $have = [];
        $maxOrder = 0;
        foreach ($existing as $row) {
            $key = (string) $row['ref_kind'] . ':' . (string) $row['ref_id'];
            $have[$key] = true;
            $maxOrder = max($maxOrder, (int) $row['sort_order']);
        }
        $toAdd = [];
        foreach ($refs as $raw) {
            $parsed = is_string($raw) ? ContactRef::parse($raw) : ContactRef::fromPayload(is_array($raw) ? $raw : []);
            $key = $parsed['kind'] . ':' . $parsed['id'];
            if (isset($have[$key])) {
                continue;
            }
            $this->contacts->get(ContactRef::encode($parsed['kind'], $parsed['id']));
            $toAdd[] = $parsed;
            $have[$key] = true;
        }
        if (count($existing) + count($toAdd) > Module::FAVORITES_HARD) {
            throw new ConflictException(
                'You can keep up to ' . Module::FAVORITES_HARD . ' Favorites. The first '
                . Module::FAVORITES_BLF_SLICE . ' desks show a lamp. Remove a name to add another.'
            );
        }
        $ctx = $this->current->requireTenant();
        $fav = $this->factory->tenant('directory_favorites', $ctx);
        foreach ($toAdd as $parsed) {
            ++$maxOrder;
            $fav->insert([
                'user_id' => $userId,
                'ref_kind' => $parsed['kind'],
                'ref_id' => $parsed['id'],
                'sort_order' => $maxOrder,
            ]);
        }
        if ($toAdd !== []) {
            $this->log->info('Directory', 'favorites.add', 'Added ' . count($toAdd) . ' favorites');
        }

        return $this->list();
    }

    /**
     * Copy a capped slice of a team's desks into Favorites (BLF budget, not the whole department).
     *
     * @return array<string, mixed>
     */
    public function addFromTeam(string $teamId): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'directory.read');
        $ids = $this->contacts->extensionIdsOnTeam($teamId, Module::FAVORITES_TEAM_COPY);
        $refs = [];
        foreach ($ids as $id) {
            $refs[] = ContactRef::encode(ContactRef::KIND_EXTENSION, $id);
        }
        if ($refs === []) {
            return $this->list() + ['added' => 0, 'team_copy_cap' => Module::FAVORITES_TEAM_COPY];
        }
        $before = count($this->favoriteRows($this->currentUserId()));
        $out = $this->add(['refs' => $refs]);
        $out['added'] = max(0, (int) ($out['count'] ?? 0) - $before);
        $out['team_copy_cap'] = Module::FAVORITES_TEAM_COPY;

        return $out;
    }

    /**
     * Extension ids in the BLF lamp slice. Does not hydrate contacts.
     *
     * @return list<string>
     */
    public function blfWatchExtensionIds(): array
    {
        $rows = $this->factory->tenant('directory_favorites', $this->current->requireTenant())
            ->filterPage(
                [['user_id', '=', $this->currentUserId()]],
                'sort_order',
                'ASC',
                Module::FAVORITES_BLF_SLICE,
                0,
            );
        $ids = [];
        foreach ($rows as $row) {
            if ((string) $row['ref_kind'] !== ContactRef::KIND_EXTENSION) {
                continue;
            }
            $id = strtoupper((string) $row['ref_id']);
            if ($id !== '') {
                $ids[$id] = true;
            }
        }

        return array_keys($ids);
    }

    public function remove(string $ref): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'directory.read');
        $userId = $this->currentUserId();
        $parsed = ContactRef::parse($ref);
        $ctx = $this->current->requireTenant();
        $fav = $this->factory->tenant('directory_favorites', $ctx);
        $found = false;
        foreach ($fav->where([
            'user_id' => $userId,
            'ref_kind' => $parsed['kind'],
            'ref_id' => $parsed['id'],
        ]) as $row) {
            $fav->delete((string) $row['id']);
            $found = true;
        }
        if (!$found) {
            throw new NotFoundException('Favorite not found');
        }

        return $this->list();
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function reorder(array $payload): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'directory.read');
        $userId = $this->currentUserId();
        $order = $payload['refs'] ?? null;
        if (!is_array($order)) {
            throw new ValidationException(['refs' => ['required']]);
        }
        if (count($order) > Module::FAVORITES_HARD) {
            throw new ConflictException(
                'You can keep up to ' . Module::FAVORITES_HARD . ' Favorites. The first '
                . Module::FAVORITES_BLF_SLICE . ' desks show a lamp.'
            );
        }
        $parsedOrder = [];
        foreach ($order as $raw) {
            $parsedOrder[] = is_string($raw) ? ContactRef::parse($raw) : ContactRef::fromPayload(is_array($raw) ? $raw : []);
        }
        $ctx = $this->current->requireTenant();
        $fav = $this->factory->tenant('directory_favorites', $ctx);
        $byKey = [];
        foreach ($fav->where(['user_id' => $userId]) as $row) {
            $byKey[(string) $row['ref_kind'] . ':' . (string) $row['ref_id']] = $row;
        }
        if (count($parsedOrder) !== count($byKey)) {
            throw new ValidationException(['refs' => ['must_include_all']]);
        }
        foreach ($parsedOrder as $i => $parsed) {
            $key = $parsed['kind'] . ':' . $parsed['id'];
            if (!isset($byKey[$key])) {
                throw new ValidationException(['refs' => ['unknown']]);
            }
            $fav->update((string) $byKey[$key]['id'], ['sort_order' => $i + 1]);
        }

        return $this->list();
    }

    /**
     * Copy members from a visible favorites_template list into personal Favorites.
     *
     * @return array<string, mixed>
     */
    public function copyFromTemplate(string $listId): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'directory.read');
        $userId = $this->currentUserId();
        $ctx = $this->current->requireTenant();
        $list = $this->factory->tenant('directory_lists', $ctx)->find($listId);
        if ($list === null || (string) $list['list_type'] !== 'favorites_template') {
            throw new NotFoundException('Template not found');
        }
        if (!in_array($listId, $this->acl->visibleListIds($userId), true)
            && !$this->authorizer->can($this->session->requireIdentity(), 'directory.write')) {
            throw new NotFoundException('Template not found');
        }
        $refs = [];
        $remaining = Module::FAVORITES_HARD - count($this->favoriteRows($userId));
        if ($remaining <= 0) {
            throw new ConflictException(
                'You can keep up to ' . Module::FAVORITES_HARD . ' Favorites. The first '
                . Module::FAVORITES_BLF_SLICE . ' desks show a lamp. Remove a name to add another.'
            );
        }
        $members = $this->factory->tenant('directory_list_members', $ctx);
        foreach ($members->filterPage(
            [['list_id', '=', $listId]],
            'sort_order',
            'ASC',
            $remaining,
            0,
        ) as $row) {
            $refs[] = ContactRef::encode((string) $row['ref_kind'], (string) $row['ref_id']);
        }
        if ($refs === []) {
            return $this->list();
        }

        return $this->add(['refs' => $refs]);
    }

    /**
     * Copy published office + team packs into empty Favorites once. Personal stars stay allowed up to HARD.
     */
    private function applyStartersIfNeeded(): void
    {
        $userId = $this->currentUserId();
        $ctx = $this->current->requireTenant();
        $seed = $this->factory->tenant('directory_favorite_seed', $ctx);
        if ($seed->where(['user_id' => $userId]) !== []) {
            return;
        }
        if ($this->favoriteRows($userId) !== []) {
            $seed->insert(['user_id' => $userId]);

            return;
        }
        $refs = $this->lists->starterRefsForUser($this->currentUserTeamId());
        if ($refs === []) {
            return;
        }
        $this->add(['refs' => $refs]);
        if ($seed->where(['user_id' => $userId]) === []) {
            $seed->insert(['user_id' => $userId]);
        }
    }

    private function currentUserTeamId(): ?string
    {
        $ids = $this->scope->linkedExtensionIds($this->currentUserId());
        if ($ids === []) {
            return null;
        }
        $row = $this->factory->tenant('extensions_extensions', $this->current->requireTenant())->find($ids[0]);
        if ($row === null) {
            return null;
        }
        $teamId = strtoupper(trim((string) ($row['team_id'] ?? '')));

        return $teamId === '' ? null : $teamId;
    }

    /**
     * @return array{
     *   items: list<array<string, mixed>>,
     *   count: int,
     *   soft_cap: int,
     *   hard_cap: int,
     *   blf_slice: int,
     *   warn_soft: bool
     * }
     */
    private function listPayload(): array
    {
        $userId = $this->currentUserId();
        $rows = $this->favoriteRows($userId);
        $refs = [];
        foreach ($rows as $row) {
            $refs[] = ['kind' => (string) $row['ref_kind'], 'id' => (string) $row['ref_id']];
        }
        $resolved = $this->contacts->resolveMany($refs);
        $items = [];
        foreach ($rows as $i => $row) {
            $ref = ContactRef::encode((string) $row['ref_kind'], (string) $row['ref_id']);
            $items[] = [
                'ref' => $ref,
                'sort_order' => (int) $row['sort_order'],
                'blf_eligible' => $i < Module::FAVORITES_BLF_SLICE,
                'contact' => $resolved[$ref] ?? null,
            ];
        }
        $count = count($items);

        return [
            'items' => $items,
            'count' => $count,
            'soft_cap' => Module::FAVORITES_SOFT,
            'hard_cap' => Module::FAVORITES_HARD,
            'blf_slice' => Module::FAVORITES_BLF_SLICE,
            'warn_soft' => $count >= Module::FAVORITES_SOFT,
            'caps' => Module::publicCaps(),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function favoriteRows(string $userId): array
    {
        $rows = $this->factory->tenant('directory_favorites', $this->current->requireTenant())
            ->where(['user_id' => $userId]);
        usort($rows, static fn (array $a, array $b): int => ((int) $a['sort_order']) <=> ((int) $b['sort_order'])
            ?: strcmp((string) $a['id'], (string) $b['id']));

        return $rows;
    }

    private function currentUserId(): string
    {
        return $this->session->requireIdentity()->id;
    }
}
