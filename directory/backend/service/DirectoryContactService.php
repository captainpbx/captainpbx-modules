<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Directory\Service;

use CaptainPbx\Modules\Directory\Module;
use CaptainPbx\CaptainCore\Database\Connection;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Ulid;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Database\Validation\Validator;
use CaptainPbx\CaptainCore\Http\NotFoundException;
use CaptainPbx\CaptainCore\Logging\AppLogger;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use CaptainPbx\CaptainCore\Security\UserExtensionScope;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;
use CaptainPbx\CaptainCore\Tenancy\TeamDirectory;

final class DirectoryContactService
{
    public const TEAM_SCOPE_GLOBAL = '__global__';

    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly Connection $connection,
        private readonly CurrentTenant $current,
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
        private readonly Validator $validator,
        private readonly AppLogger $log,
        private readonly TeamDirectory $teams,
        private readonly UserExtensionScope $scope,
    ) {
    }

    /**
     * Unified Contacts feed: internal extensions + visible contacts.
     * team_id: ULID = staff on that team + company (that team or global);
     * __global__ = company contacts with no team only; omit = all visible.
     * Does not embed the team catalog - use teamsCatalog() once for pickers.
     *
     * @return array{items: list<array<string, mixed>>, next_cursor: ?string}
     */
    public function search(?string $q, ?string $cursor, ?int $limit, ?string $kindFilter, ?string $teamId = null): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'directory.read');
        $limit = $this->clampLimit($limit);
        $q = $this->normalizeQuery($q);
        $kindFilter = $this->normalizeKindFilter($kindFilter);
        $teamScope = $this->normalizeTeamScope($teamId);
        if ($kindFilter === 'private') {
            $teamScope = null;
        }
        $after = $this->decodeCursor($cursor);
        $userId = $this->currentUserIdOrNull() ?? '';
        $candidates = [];
        $globalOnly = $teamScope === self::TEAM_SCOPE_GLOBAL;
        $wantInternal = !$globalOnly && ($kindFilter === null || $kindFilter === 'internal');
        $wantOwned = $kindFilter === null || $kindFilter === 'external' || $kindFilter === 'private';
        if ($globalOnly) {
            $wantOwned = $kindFilter === null || $kindFilter === 'external';
        }
        $excludePrivateDefault = $kindFilter === null
            && $this->authorizer->can($this->session->requireIdentity(), 'directory.write');
        $staffTeamId = is_string($teamScope) && $teamScope !== self::TEAM_SCOPE_GLOBAL ? $teamScope : null;
        if ($wantInternal) {
            foreach ($this->searchInternal($q, $after, $limit + 1, $staffTeamId) as $row) {
                $candidates[] = $row;
            }
        }
        if ($wantOwned) {
            foreach ($this->searchOwnedContacts(
                $q,
                $after,
                $limit + 1,
                $userId,
                $kindFilter,
                $teamScope,
                $excludePrivateDefault,
            ) as $row) {
                $candidates[] = $row;
            }
        }

        usort($candidates, static function (array $a, array $b): int {
            $c = strcasecmp((string) $a['sort_key'], (string) $b['sort_key']);
            if ($c !== 0) {
                return $c;
            }

            return strcmp((string) $a['ref'], (string) $b['ref']);
        });

        if ($after !== null) {
            $candidates = array_values(array_filter(
                $candidates,
                static fn (array $row): bool => [$row['sort_key'], $row['ref']] > [$after['sort_key'], $after['ref']],
            ));
        }

        $slice = array_slice($candidates, 0, $limit);
        $next = null;
        if (count($candidates) > $limit) {
            $last = $slice[count($slice) - 1];
            $next = $this->encodeCursor((string) $last['sort_key'], (string) $last['ref']);
        }

        return [
            'items' => array_map(static function (array $row): array {
                unset($row['sort_key']);

                return $row;
            }, $slice),
            'next_cursor' => $next,
        ];
    }

    /**
     * Team picker for lookup / capped Favorites. Loaded once, not on every contact page.
     *
     * @return list<array{id: string, name: string, seed_key: string|null}>
     */
    public function teamsCatalog(): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'directory.read');

        return $this->teams->listTeams();
    }

    /**
     * @return array<string, mixed>
     */
    public function get(string $ref): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'directory.read');
        $parsed = ContactRef::parse($ref);
        if ($parsed['kind'] === ContactRef::KIND_EXTENSION) {
            $row = $this->factory->tenant('extensions_extensions', $this->current->requireTenant())->find($parsed['id']);
            if ($row === null || (string) ($row['status'] ?? '') === 'deleted') {
                throw new NotFoundException('Contact not found');
            }

            return $this->withOwnerUserId($this->publicInternal($row));
        }

        $row = $this->requireContactRow($parsed['id']);
        $this->assertCanSeeContact($row);

        return $this->publicContact($row);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function create(array $payload): array
    {
        $identity = $this->session->requireIdentity();
        $kind = strtolower(trim((string) ($payload['kind'] ?? 'external')));
        if (in_array($kind, ['internal', 'extension', 'staff'], true)) {
            throw new ValidationException(['kind' => ['immutable_internal']]);
        }
        if ($kind === 'private') {
            $this->authorizer->authorize($identity, 'directory.read');
        } else {
            $kind = 'external';
            $this->authorizer->authorize($identity, 'directory.write');
        }

        $name = trim((string) ($payload['name'] ?? ''));
        $primary = $this->normalizeNumber((string) ($payload['primary_number'] ?? ''));
        $this->assertContactFields($name, $primary);
        $userId = null;
        if ($kind === 'private') {
            $userId = $this->requireCurrentUserId();
        }
        $this->assertUniqueNumber($kind, $userId, $primary, null);
        $contactTeamId = $kind === 'external'
            ? $this->normalizeContactTeamId($payload['team_id'] ?? null)
            : null;
        $ctx = $this->current->requireTenant();
        $id = $this->factory->tenant('directory_contacts', $ctx)->insert([
            'kind' => $kind,
            'owner_user_id' => $userId,
            'name' => $name,
            'name_sort' => mb_strtolower($name),
            'primary_number' => $primary,
            'secondary_number' => $this->nullableString($payload['secondary_number'] ?? null),
            'email' => $this->nullableString($payload['email'] ?? null),
            'organization' => $this->nullableString($payload['organization'] ?? null),
            'notes' => $this->nullableString($payload['notes'] ?? null),
            'team_id' => $contactTeamId,
            'status' => 'active',
        ]);
        $this->log->info('Directory', 'contact.create', 'Created ' . $kind . ' contact');

        return $this->get(ContactRef::encode(ContactRef::KIND_CONTACT, $id));
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function update(string $ref, array $payload): array
    {
        $parsed = ContactRef::parse($ref);
        if ($parsed['kind'] !== ContactRef::KIND_CONTACT) {
            throw new ValidationException(['ref' => ['immutable_internal']]);
        }
        $row = $this->requireContactRow($parsed['id']);
        $this->assertCanWriteContact($row);

        $name = array_key_exists('name', $payload) ? trim((string) $payload['name']) : (string) $row['name'];
        $primary = array_key_exists('primary_number', $payload)
            ? $this->normalizeNumber((string) $payload['primary_number'])
            : (string) $row['primary_number'];
        $this->assertContactFields($name, $primary);
        $ownerId = (string) ($row['owner_user_id'] ?? '') !== '' ? (string) $row['owner_user_id'] : null;
        $this->assertUniqueNumber((string) $row['kind'], $ownerId, $primary, $parsed['id']);

        $patch = [
            'name' => $name,
            'name_sort' => mb_strtolower($name),
            'primary_number' => $primary,
            'secondary_number' => array_key_exists('secondary_number', $payload)
                ? $this->nullableString($payload['secondary_number'])
                : $row['secondary_number'],
            'email' => array_key_exists('email', $payload)
                ? $this->nullableString($payload['email'])
                : $row['email'],
            'organization' => array_key_exists('organization', $payload)
                ? $this->nullableString($payload['organization'])
                : $row['organization'],
            'notes' => array_key_exists('notes', $payload)
                ? $this->nullableString($payload['notes'])
                : $row['notes'],
        ];
        if ((string) $row['kind'] === 'external' && array_key_exists('team_id', $payload)) {
            $patch['team_id'] = $this->normalizeContactTeamId($payload['team_id']);
        }
        $this->factory->tenant('directory_contacts', $this->current->requireTenant())->update($parsed['id'], $patch);

        return $this->get($ref);
    }

    public function delete(string $ref): void
    {
        $parsed = ContactRef::parse($ref);
        if ($parsed['kind'] !== ContactRef::KIND_CONTACT) {
            throw new ValidationException(['ref' => ['immutable_internal']]);
        }
        $row = $this->requireContactRow($parsed['id']);
        $this->assertCanWriteContact($row);
        $ctx = $this->current->requireTenant();
        $this->purgeMemberRefs(ContactRef::KIND_CONTACT, $parsed['id']);
        $this->purgeFavoriteRefs(ContactRef::KIND_CONTACT, $parsed['id']);
        $this->factory->tenant('directory_contacts', $ctx)->delete($parsed['id']);
    }

    /**
     * Batch-resolve refs for Favorites / list members (one IN query per kind).
     *
     * @param list<array{kind: string, id: string}> $refs
     * @return array<string, array<string, mixed>>
     */
    public function resolveMany(array $refs): array
    {
        $extIds = [];
        $contactIds = [];
        foreach ($refs as $ref) {
            if ($ref['kind'] === ContactRef::KIND_EXTENSION) {
                $extIds[$ref['id']] = true;
            } else {
                $contactIds[$ref['id']] = true;
            }
        }
        $out = [];
        $ctx = $this->current->requireTenant();
        $tenantId = $ctx->tenantId();
        if ($extIds !== []) {
            $ids = array_keys($extIds);
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $sql = 'SELECT * FROM ' . $this->qi('extensions_extensions')
                . ' WHERE ' . $this->qi('tenant_id') . ' = ? AND ' . $this->qi('id') . ' IN (' . $placeholders . ')';
            $batch = [];
            foreach ($this->connection->select($sql, [$tenantId, ...$ids]) as $row) {
                $batch[] = $this->publicInternal($row);
            }
            foreach ($this->attachOwnerUserIds($batch) as $pub) {
                $out[(string) $pub['ref']] = $pub;
            }
        }
        if ($contactIds !== []) {
            $ids = array_keys($contactIds);
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $sql = 'SELECT * FROM ' . $this->qi('directory_contacts')
                . ' WHERE ' . $this->qi('tenant_id') . ' = ? AND ' . $this->qi('id') . ' IN (' . $placeholders . ')';
            foreach ($this->connection->select($sql, [$tenantId, ...$ids]) as $row) {
                if (!$this->canSeeContact($row)) {
                    continue;
                }
                $pub = $this->publicContact($row);
                $out[(string) $pub['ref']] = $pub;
            }
        }

        return $out;
    }

    /**
     * @param array{sort_key: string, ref: string}|null $after
     * @return list<array<string, mixed>>
     */
    private function searchInternal(string $q, ?array $after, int $limit, ?string $teamId): array
    {
        $tenantId = $this->current->requireTenant()->tenantId();
        $params = [$tenantId, 'active'];
        $sql = 'SELECT * FROM ' . $this->qi('extensions_extensions')
            . ' WHERE ' . $this->qi('tenant_id') . ' = ? AND ' . $this->qi('status') . ' = ?';
        if ($teamId !== null) {
            $sql .= ' AND ' . $this->qi('team_id') . ' = ?';
            $params[] = $teamId;
        }
        if ($q !== '') {
            $sql .= ' AND (' . $this->qi('display_name') . ' LIKE ? OR ' . $this->qi('number') . ' LIKE ?'
                . ' OR ' . $this->qi('mobile') . ' LIKE ? OR ' . $this->qi('email') . ' LIKE ?)';
            $like = $q . '%';
            array_push($params, $like, $like, $like, $like);
        }
        if ($after !== null) {
            $sql .= ' AND LOWER(' . $this->qi('display_name') . ') >= ?';
            $params[] = $after['sort_key'];
        }
        $sql .= ' ORDER BY LOWER(' . $this->qi('display_name') . ') ASC, ' . $this->qi('id') . ' ASC LIMIT ' . $limit;
        $out = [];
        foreach ($this->connection->select($sql, $params) as $row) {
            $pub = $this->publicInternal($row);
            $pub['sort_key'] = mb_strtolower((string) ($row['display_name'] ?? $row['number'] ?? ''));
            $out[] = $pub;
        }

        return $this->attachOwnerUserIds($out);
    }

    /**
     * @param array{sort_key: string, ref: string}|null $after
     * @return list<array<string, mixed>>
     */
    private function searchOwnedContacts(
        string $q,
        ?array $after,
        int $limit,
        string $userId,
        ?string $kindFilter,
        ?string $teamScope,
        bool $excludePrivateDefault,
    ): array {
        $tenantId = $this->current->requireTenant()->tenantId();
        $params = [$tenantId, 'active'];
        $sql = 'SELECT * FROM ' . $this->qi('directory_contacts')
            . ' WHERE ' . $this->qi('tenant_id') . ' = ? AND ' . $this->qi('status') . ' = ?';

        $vis = [];
        $wantPrivate = !$excludePrivateDefault
            && ($kindFilter === null || $kindFilter === 'private')
            && $userId !== ''
            && $teamScope === null;
        if ($wantPrivate) {
            $vis[] = '(' . $this->qi('kind') . ' = ? AND ' . $this->qi('owner_user_id') . ' = ?)';
            $params[] = 'private';
            $params[] = $userId;
        }
        if ($kindFilter === null || $kindFilter === 'external') {
            $vis[] = $this->qi('kind') . ' = ?';
            $params[] = 'external';
        }
        if ($vis === []) {
            return [];
        }
        $sql .= ' AND (' . implode(' OR ', $vis) . ')';
        if ($teamScope === self::TEAM_SCOPE_GLOBAL) {
            $sql .= ' AND ' . $this->qi('kind') . ' = ? AND ' . $this->qi('team_id') . ' IS NULL';
            $params[] = 'external';
        } elseif ($teamScope !== null) {
            $sql .= ' AND ' . $this->qi('kind') . ' = ? AND ('
                . $this->qi('team_id') . ' IS NULL OR ' . $this->qi('team_id') . ' = ?)';
            $params[] = 'external';
            $params[] = $teamScope;
        } elseif (
            ($kindFilter === null || $kindFilter === 'external')
            && !$this->authorizer->can($this->session->requireIdentity(), 'directory.write')
        ) {
            $userTeam = $this->currentUserTeamId();
            if ($userTeam !== null) {
                $sql .= ' AND (' . $this->qi('kind') . ' <> ? OR ' . $this->qi('team_id') . ' IS NULL OR '
                    . $this->qi('team_id') . ' = ?)';
                $params[] = 'external';
                $params[] = $userTeam;
            } else {
                $sql .= ' AND (' . $this->qi('kind') . ' <> ? OR ' . $this->qi('team_id') . ' IS NULL)';
                $params[] = 'external';
            }
        }
        if ($q !== '') {
            $sql .= ' AND (' . $this->qi('name_sort') . ' LIKE ? OR ' . $this->qi('primary_number') . ' LIKE ?'
                . ' OR ' . $this->qi('organization') . ' LIKE ? OR ' . $this->qi('email') . ' LIKE ?)';
            $like = mb_strtolower($q) . '%';
            array_push($params, $like, $q . '%', $like, $like);
        }
        if ($after !== null) {
            $sql .= ' AND ' . $this->qi('name_sort') . ' >= ?';
            $params[] = $after['sort_key'];
        }
        $sql .= ' ORDER BY ' . $this->qi('name_sort') . ' ASC, ' . $this->qi('id') . ' ASC LIMIT ' . $limit;
        $out = [];
        foreach ($this->connection->select($sql, $params) as $row) {
            if (!$this->canSeeContact($row)) {
                continue;
            }
            $pub = $this->publicContact($row);
            $pub['sort_key'] = (string) $row['name_sort'];
            $out[] = $pub;
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    private function requireContactRow(string $id): array
    {
        $row = $this->factory->tenant('directory_contacts', $this->current->requireTenant())->find($id);
        if ($row === null) {
            throw new NotFoundException('Contact not found');
        }

        return $row;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function assertCanSeeContact(array $row): void
    {
        if (!$this->canSeeContact($row)) {
            throw new NotFoundException('Contact not found');
        }
    }

    /**
     * @param array<string, mixed> $row
     */
    private function canSeeContact(array $row): bool
    {
        $kind = (string) ($row['kind'] ?? '');
        if ($kind === 'private') {
            return (string) ($row['owner_user_id'] ?? '') === ($this->currentUserIdOrNull() ?? '')
                || $this->authorizer->can($this->session->requireIdentity(), 'directory.admin');
        }
        if ($kind === 'external') {
            $contactTeam = strtoupper(trim((string) ($row['team_id'] ?? '')));
            if ($contactTeam === '') {
                return true;
            }
            if ($this->authorizer->can($this->session->requireIdentity(), 'directory.write')) {
                return true;
            }

            return $this->currentUserTeamId() === $contactTeam;
        }

        return false;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function assertCanWriteContact(array $row): void
    {
        $identity = $this->session->requireIdentity();
        if ((string) $row['kind'] === 'private') {
            $this->authorizer->authorize($identity, 'directory.read');
            if ((string) ($row['owner_user_id'] ?? '') !== $this->requireCurrentUserId()
                && !$this->authorizer->can($identity, 'directory.admin')) {
                throw new NotFoundException('Contact not found');
            }

            return;
        }
        $this->authorizer->authorize($identity, 'directory.write');
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function publicInternal(array $row): array
    {
        $id = (string) $row['id'];

        return [
            'ref' => ContactRef::encode(ContactRef::KIND_EXTENSION, $id),
            'kind' => 'internal',
            'id' => $id,
            'name' => (string) ($row['display_name'] ?: $row['number']),
            'number' => (string) $row['number'],
            'primary_number' => (string) $row['number'],
            'secondary_number' => $row['mobile'] ?? null,
            'email' => $row['email'] ?? null,
            'organization' => $row['department'] ?? null,
            'extension_id' => $id,
            'owner_user_id' => null,
            'team_id' => $row['team_id'] ?? null,
            'editable' => false,
        ];
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function attachOwnerUserIds(array $rows): array
    {
        $extIds = [];
        foreach ($rows as $row) {
            if ((string) ($row['kind'] ?? '') !== 'internal') {
                continue;
            }
            $extId = (string) ($row['extension_id'] ?? $row['id'] ?? '');
            if ($extId !== '') {
                $extIds[$extId] = true;
            }
        }
        if ($extIds === []) {
            return $rows;
        }
        $map = $this->ownerUserIdsByExtensionIds(array_keys($extIds));
        foreach ($rows as $i => $row) {
            if ((string) ($row['kind'] ?? '') !== 'internal') {
                continue;
            }
            $extId = (string) ($row['extension_id'] ?? $row['id'] ?? '');
            $rows[$i]['owner_user_id'] = $map[$extId] ?? null;
        }

        return $rows;
    }

    /**
     * @param list<string> $extensionIds
     * @return array<string, string>
     */
    private function ownerUserIdsByExtensionIds(array $extensionIds): array
    {
        $extensionIds = array_values(array_unique(array_filter($extensionIds, static fn (string $id): bool => $id !== '')));
        if ($extensionIds === []) {
            return [];
        }
        $tenantId = $this->current->requireTenant()->tenantId();
        $placeholders = implode(',', array_fill(0, count($extensionIds), '?'));
        $sql = 'SELECT ' . $this->qi('extension_id') . ', ' . $this->qi('user_id')
            . ' FROM ' . $this->qi('users_user_extensions')
            . ' WHERE ' . $this->qi('tenant_id') . ' = ? AND ' . $this->qi('relation') . ' = ?'
            . ' AND ' . $this->qi('extension_id') . ' IN (' . $placeholders . ')';
        $map = [];
        foreach ($this->connection->select($sql, [$tenantId, 'owner', ...$extensionIds]) as $row) {
            $map[(string) $row['extension_id']] = (string) $row['user_id'];
        }

        return $map;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function withOwnerUserId(array $row): array
    {
        $enriched = $this->attachOwnerUserIds([$row]);

        return $enriched[0] ?? $row;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function publicContact(array $row): array
    {
        $id = (string) $row['id'];

        return [
            'ref' => ContactRef::encode(ContactRef::KIND_CONTACT, $id),
            'kind' => (string) $row['kind'],
            'id' => $id,
            'name' => (string) $row['name'],
            'number' => (string) $row['primary_number'],
            'primary_number' => (string) $row['primary_number'],
            'secondary_number' => $row['secondary_number'] ?? null,
            'email' => $row['email'] ?? null,
            'organization' => $row['organization'] ?? null,
            'notes' => $row['notes'] ?? null,
            'owner_user_id' => $row['owner_user_id'] ?? null,
            'team_id' => $row['team_id'] ?? null,
            'editable' => $this->canWriteContact($row),
        ];
    }

    private function currentUserIdOrNull(): ?string
    {
        $identity = $this->session->identity();
        if ($identity === null || $identity->id === '') {
            return null;
        }

        return $identity->id;
    }

    private function requireCurrentUserId(): string
    {
        return $this->session->requireIdentity()->id;
    }

    private function clampLimit(?int $limit): int
    {
        if ($limit === null || $limit < 1) {
            return Module::PAGE_DEFAULT;
        }

        return min(Module::PAGE_MAX, $limit);
    }

    private function normalizeQuery(?string $q): string
    {
        $q = trim((string) $q);
        if (mb_strlen($q) > 64) {
            $q = mb_substr($q, 0, 64);
        }

        return $q;
    }

    private function canWriteContact(array $row): bool
    {
        $identity = $this->session->identity();
        if ($identity === null) {
            return false;
        }
        if ((string) ($row['kind'] ?? '') === 'private') {
            if (!$this->authorizer->can($identity, 'directory.read')) {
                return false;
            }

            return (string) ($row['owner_user_id'] ?? '') === ($this->currentUserIdOrNull() ?? '')
                || $this->authorizer->can($identity, 'directory.admin');
        }
        if ((string) ($row['kind'] ?? '') === 'external') {
            return $this->authorizer->can($identity, 'directory.write');
        }

        return false;
    }

    private function assertContactFields(string $name, string $primary): void
    {
        $this->validator->assert(
            ['name' => $name, 'primary_number' => $primary],
            ['name' => ['required', 'string'], 'primary_number' => ['required', 'string']],
        );
        if ($name === '' || $primary === '') {
            throw new ValidationException(['name' => ['required'], 'primary_number' => ['required']]);
        }
        if (mb_strlen($name) > 128) {
            throw new ValidationException(['name' => ['too_long']]);
        }
        if (mb_strlen($primary) > 64) {
            throw new ValidationException(['primary_number' => ['too_long']]);
        }
    }

    private function assertUniqueNumber(string $kind, ?string $ownerUserId, string $number, ?string $exceptId): void
    {
        $tenantId = $this->current->requireTenant()->tenantId();
        $params = [$tenantId, 'active', $kind, $number];
        $sql = 'SELECT ' . $this->qi('id') . ' FROM ' . $this->qi('directory_contacts')
            . ' WHERE ' . $this->qi('tenant_id') . ' = ? AND ' . $this->qi('status') . ' = ?'
            . ' AND ' . $this->qi('kind') . ' = ? AND ' . $this->qi('primary_number') . ' = ?';
        if ($kind === 'private') {
            $sql .= ' AND ' . $this->qi('owner_user_id') . ' = ?';
            $params[] = (string) $ownerUserId;
        } else {
            $sql .= ' AND ' . $this->qi('owner_user_id') . ' IS NULL';
        }
        if ($exceptId !== null && $exceptId !== '') {
            $sql .= ' AND ' . $this->qi('id') . ' <> ?';
            $params[] = $exceptId;
        }
        $sql .= ' LIMIT 1';
        $hit = $this->connection->select($sql, $params);
        if ($hit !== []) {
            throw new ValidationException(['primary_number' => ['unique']]);
        }
    }

    private function normalizeKindFilter(?string $kind): ?string
    {
        $kind = strtolower(trim((string) $kind));
        if ($kind === '' || $kind === 'all') {
            return null;
        }
        if (in_array($kind, ['internal', 'external', 'private'], true)) {
            return $kind;
        }

        throw new ValidationException(['kind' => ['unknown']]);
    }

    /**
     * @return null|string null = no team filter; TEAM_SCOPE_GLOBAL; or team ULID
     */
    private function normalizeTeamScope(?string $teamId): ?string
    {
        $teamId = strtoupper(trim((string) $teamId));
        if ($teamId === '') {
            return null;
        }
        // The id is uppercased above, so compare the global marker the same way.
        if ($teamId === strtoupper(self::TEAM_SCOPE_GLOBAL) || $teamId === 'GLOBAL') {
            return self::TEAM_SCOPE_GLOBAL;
        }
        if (!Ulid::isValid($teamId) || $this->teams->findTeam($teamId) === null) {
            throw new ValidationException(['team_id' => ['unknown']]);
        }

        return $teamId;
    }

    private function normalizeContactTeamId(mixed $raw): ?string
    {
        $teamId = strtoupper(trim((string) $raw));
        if ($teamId === '' || $teamId === strtoupper(self::TEAM_SCOPE_GLOBAL) || $teamId === 'GLOBAL') {
            return null;
        }
        if (!Ulid::isValid($teamId) || $this->teams->findTeam($teamId) === null) {
            throw new ValidationException(['team_id' => ['unknown']]);
        }

        return $teamId;
    }

    private function currentUserTeamId(): ?string
    {
        $userId = $this->currentUserIdOrNull();
        if ($userId === null || $userId === '') {
            return null;
        }
        $ids = $this->scope->linkedExtensionIds($userId);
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
     * Staff desks on a team, newest-name order, capped for Favorites/BLF packs.
     *
     * @return list<string> extension ULIDs
     */
    public function extensionIdsOnTeam(string $teamId, int $limit): array
    {
        $teamId = $this->normalizeTeamScope($teamId);
        if ($teamId === null || $teamId === self::TEAM_SCOPE_GLOBAL) {
            throw new ValidationException(['team_id' => ['required']]);
        }
        $limit = max(1, min(Module::FAVORITES_TEAM_COPY, $limit));
        $tenantId = $this->current->requireTenant()->tenantId();
        $sql = 'SELECT ' . $this->qi('id') . ' FROM ' . $this->qi('extensions_extensions')
            . ' WHERE ' . $this->qi('tenant_id') . ' = ? AND ' . $this->qi('status') . ' = ?'
            . ' AND ' . $this->qi('team_id') . ' = ?'
            . ' ORDER BY LOWER(' . $this->qi('display_name') . ') ASC, ' . $this->qi('id') . ' ASC'
            . ' LIMIT ' . $limit;
        $ids = [];
        foreach ($this->connection->select($sql, [$tenantId, 'active', $teamId]) as $row) {
            $ids[] = (string) $row['id'];
        }

        return $ids;
    }

    private function normalizeNumber(string $raw): string
    {
        return trim($raw);
    }

    private function nullableString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $s = trim((string) $value);

        return $s === '' ? null : $s;
    }

    /**
     * @return array{sort_key: string, ref: string}|null
     */
    private function decodeCursor(?string $cursor): ?array
    {
        if ($cursor === null || $cursor === '') {
            return null;
        }
        $decoded = base64_decode($cursor, true);
        if ($decoded === false || !str_contains($decoded, "\n")) {
            throw new ValidationException(['cursor' => ['invalid']]);
        }
        [$sortKey, $ref] = explode("\n", $decoded, 2);
        ContactRef::parse($ref);

        return ['sort_key' => $sortKey, 'ref' => $ref];
    }

    private function encodeCursor(string $sortKey, string $ref): string
    {
        return base64_encode($sortKey . "\n" . $ref);
    }

    private function purgeMemberRefs(string $kind, string $id): void
    {
        $ctx = $this->current->requireTenant();
        $members = $this->factory->tenant('directory_list_members', $ctx);
        foreach ($members->where(['ref_kind' => $kind, 'ref_id' => $id]) as $row) {
            $members->delete((string) $row['id']);
        }
    }

    private function purgeFavoriteRefs(string $kind, string $id): void
    {
        $ctx = $this->current->requireTenant();
        $fav = $this->factory->tenant('directory_favorites', $ctx);
        foreach ($fav->where(['ref_kind' => $kind, 'ref_id' => $id]) as $row) {
            $fav->delete((string) $row['id']);
        }
    }

    private function qi(string $name): string
    {
        return $this->connection->quoteIdentifier($name);
    }
}
