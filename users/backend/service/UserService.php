<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Users\Service;

use CaptainPbx\CaptainCore\Database\Connection;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\TransactionManager;
use CaptainPbx\CaptainCore\Database\Ulid;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Database\Validation\Validator;
use CaptainPbx\CaptainCore\Http\ConflictException;
use CaptainPbx\CaptainCore\Http\NotFoundException;
use CaptainPbx\CaptainCore\Security\AccessDeniedException;
use CaptainPbx\CaptainCore\Security\AccountDirectory;
use CaptainPbx\CaptainCore\Security\AccountProvisioner;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use CaptainPbx\CaptainCore\Security\LinkedUserDirectory;
use CaptainPbx\CaptainCore\Security\MfaDirectory;
use CaptainPbx\CaptainCore\Security\UserLookup;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;
use CaptainPbx\CaptainCore\Tenancy\TeamDirectory;
use CaptainPbx\CaptainCore\Tenancy\TenantAccessList;
use CaptainPbx\CaptainCore\Tenancy\TenantAuthorization;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;
use CaptainPbx\Modules\Users\Identity\UserIdentityBinder;
use CaptainPbx\Modules\Users\Rbac\RoleCatalog;
use CaptainPbx\Modules\Users\Rbac\TenantRoleService;
use CaptainPbx\Modules\Users\Repository\ProfileRepository;
use CaptainPbx\CaptainCore\Database\Audit\AuditEvent;
use CaptainPbx\CaptainCore\Database\Audit\AuditHook;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\TableKind;
use CaptainPbx\CaptainCore\Telephony\ExtensionLookup;

final class UserService implements UserLookup
{
    /**
     * Optional person details on the profile, with their maximum length.
     */
    public const DETAILS = [
        'first_name' => 64,
        'last_name' => 64,
        'title' => 128,
        'department' => 128,
        'company' => 128,
        'mobile_phone' => 32,
        'work_phone' => 32,
        'home_phone' => 32,
        'fax_number' => 32,
        'locale' => 16,
        'timezone' => 64,
        'notes' => 2000,
    ];

    private const PHONE_FIELDS = ['mobile_phone', 'work_phone', 'home_phone', 'fax_number'];

    public function __construct(
        private readonly ProfileRepository $profiles,
        private readonly UserIdentityBinder $identities,
        private readonly ExtensionLookup $extensions,
        private readonly LinkedUserDirectory $linkedUsers,
        private readonly AccountDirectory $accounts,
        private readonly AccountProvisioner $provisioner,
        private readonly RoleCatalog $roles,
        private readonly TenantRoleService $tenantRoles,
        private readonly RecordsFactory $factory,
        private readonly CurrentTenant $current,
        private readonly TenantLookup $tenants,
        private readonly TenantAuthorization $tenantAuthz,
        private readonly TenantAccessList $accessList,
        private readonly TeamDirectory $teams,
        private readonly MfaDirectory $mfa,
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
        private readonly Validator $validator,
        private readonly TransactionManager $tx,
        private readonly AuditHook $audit,
        private readonly Connection $connection,
    ) {
    }

    /**
     * @param array<string, mixed> $query
     * @return list<array<string, mixed>>
     */
    public function list(array $query = []): array
    {
        return $this->listPage($query)['users'];
    }

    /**
     * Paginated people list. Search matches name, username, email, or extension number.
     *
     * @param array<string, mixed> $query
     * @return array{
     *     users: list<array<string, mixed>>,
     *     page: int,
     *     per_page: int,
     *     total: int,
     *     page_count: int,
     *     mfa: array{mode: string, surfaces: string, users: int, enrolled: int, missing: int}
     * }
     */
    public function listPage(array $query = []): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'users.read');
        $perPage = max(1, min(50, (int) ($query['per_page'] ?? 25)));
        $page = max(1, (int) ($query['page'] ?? 1));
        $q = str_replace(['%', '_'], '', trim((string) ($query['q'] ?? '')));
        $compact = in_array(strtolower((string) ($query['compact'] ?? '')), ['1', 'true', 'yes'], true);
        $roleKey = strtolower(trim((string) ($query['role'] ?? '')));
        $emptyMfa = ['mode' => 'off', 'surfaces' => 'portal', 'users' => 0, 'enrolled' => 0, 'missing' => 0];
        if ($this->wantsAllOrganizations($query)) {
            [$hits, $total, $page] = $this->memberMembershipsPage($page, $perPage, $q, $roleKey);
            $out = [];
            foreach ($hits as $hit) {
                $ctx = TenantContext::forTenant($hit['tenant_id']);
                $row = $this->publicUser($hit['user_id'], $ctx, $compact);
                if ($row === null) {
                    continue;
                }
                $row['tenant_id'] = $hit['tenant_id'];
                $row['tenant_name'] = $hit['tenant_name'] !== ''
                    ? $hit['tenant_name']
                    : ($this->tenants->name($hit['tenant_id']) ?? $hit['tenant_id']);
                $out[] = $row;
            }

            return [
                'users' => $out,
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'page_count' => max(1, (int) ceil($total / $perPage)),
                'mfa' => $emptyMfa,
            ];
        }
        $ctx = $this->resolveReadTenant($query);
        $teamId = strtoupper(trim((string) ($query['team_id'] ?? $query['team'] ?? '')));
        if ($teamId !== '' && $this->teams->findTeam($teamId) === null) {
            return [
                'users' => [],
                'page' => 1,
                'per_page' => $perPage,
                'total' => 0,
                'page_count' => 1,
                'mfa' => $this->mfa->tenantSummary($ctx->tenantId()),
            ];
        }
        [$ids, $total, $page] = $this->memberIdsPage($ctx, $page, $perPage, $q, $teamId, $roleKey);
        $teamsByUser = $compact ? [] : $this->teams->teamsForUsers($ids, $ctx->tenantId());
        $mfaSummary = $compact
            ? $emptyMfa
            : $this->mfa->tenantSummary($ctx->tenantId());
        $out = [];
        foreach ($ids as $id) {
            $row = $this->publicUser($id, $ctx, $compact);
            if ($row !== null) {
                if (!$compact) {
                    $row['teams'] = $teamsByUser[$id] ?? [];
                }
                $row['tenant_id'] = $ctx->tenantId();
                $out[] = $row;
            }
        }
        if (!$compact) {
            $identityIds = [];
            foreach ($out as $row) {
                $iid = (string) ($row['identity_id'] ?? '');
                if ($iid !== '') {
                    $identityIds[] = $iid;
                }
            }
            $enrolled = $this->mfa->enrolledForIdentities($identityIds);
            foreach ($out as $i => $row) {
                $iid = (string) ($row['identity_id'] ?? '');
                $out[$i]['mfa_enabled'] = $iid !== '' && ($enrolled[$iid] ?? false);
            }
        }

        return [
            'users' => $out,
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'page_count' => max(1, (int) ceil($total / $perPage)),
            'mfa' => $mfaSummary,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function get(string $id): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'users.read');
        $this->current->requireTenant();
        $this->assertMember($id);
        $user = $this->publicUser($id);
        if ($user === null) {
            throw new NotFoundException('User not found');
        }

        return $user;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function create(array $payload): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'users.write');
        $ctx = $this->writeTenant($payload);
        $this->assertUserCapacity($ctx);
        $this->validator->assert(
            $payload,
            [
                'username' => ['required', 'string'],
                'password' => ['required', 'string'],
            ],
        );
        $username = strtolower(trim((string) $payload['username']));
        $email = isset($payload['email']) ? strtolower(trim((string) $payload['email'])) : null;
        $details = $this->details($payload);
        $display = trim((string) ($payload['display_name'] ?? ''));
        if ($display === '') {
            $display = $this->nameFromParts($details) ?? $username;
        }
        $roleKey = (string) ($payload['role'] ?? RoleCatalog::TENANT_USER);
        $accountId = $this->provisioner->createAccount($username, $email === '' ? null : $email, (string) $payload['password'], $ctx->tenantId());
        $userId = Ulid::generate();
        try {
            $this->tx->run(function () use ($userId, $accountId, $display, $details, $ctx, $roleKey): void {
                $this->profiles->insert([
                    'id' => $userId,
                    'auth_account_id' => $accountId,
                    'display_name' => $display,
                    'status' => 'active',
                ] + $details);
                $this->factory->global('users_user_identities')->insert([
                    'user_id' => $userId,
                    'identity_id' => $accountId,
                    'is_primary' => 1,
                ]);
                $this->factory->tenant('users_user_tenants', $ctx)->insert([
                    'user_id' => $userId,
                ]);
                $this->assignRoleIn($userId, $roleKey, $ctx);
            });
        } catch (\Throwable $e) {
            $this->provisioner->deleteAccount($accountId);
            throw $e;
        }

        $user = $this->publicUser($userId, $ctx);
        if ($user === null) {
            throw new NotFoundException('User not found');
        }
        $this->audit->record(new AuditEvent(
            'users.staff.create',
            'users_profiles',
            TableKind::TENANT,
            $userId,
            $ctx->tenantId(),
            null,
            [
                'username' => $username,
                'display_name' => $display,
                'role' => $roleKey,
            ],
        ));

        return $user;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function update(string $id, array $payload): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'users.write');
        $this->current->requireTenant();
        $this->assertMember($id);
        $profile = $this->profiles->find($id);
        if ($profile === null) {
            throw new NotFoundException('User not found');
        }
        $profilePatch = [];
        if (array_key_exists('display_name', $payload)) {
            $display = trim((string) $payload['display_name']);
            if ($display === '') {
                throw new ValidationException(['display_name' => ['required']]);
            }
            $profilePatch['display_name'] = $display;
        }
        if (array_key_exists('status', $payload)) {
            $status = trim((string) $payload['status']);
            if (!in_array($status, ['active', 'disabled'], true)) {
                throw new ValidationException(['status' => ['invalid']]);
            }
            $profilePatch['status'] = $status;
        }
        $profilePatch += $this->details($payload);
        if ($profilePatch !== []) {
            $this->profiles->update($id, $profilePatch);
        }

        $identityId = $this->identities->identityIdForUser($id);
        if ($identityId !== null) {
            $loginPatch = [];
            if (array_key_exists('username', $payload)) {
                $loginPatch['username'] = strtolower(trim((string) $payload['username']));
            }
            if (array_key_exists('email', $payload)) {
                $email = is_string($payload['email']) ? trim($payload['email']) : '';
                $loginPatch['email'] = $email === '' ? null : $email;
            }
            if ($loginPatch !== []) {
                $this->provisioner->updateLogin($identityId, $loginPatch);
            }
            $password = trim((string) ($payload['password'] ?? ''));
            if ($password !== '') {
                $this->provisioner->setPassword($identityId, $password);
                $this->linkedUsers->rememberUserPassword($id, $password);
            }
            if (isset($profilePatch['status'])) {
                $this->provisioner->setAccountStatus($identityId, (string) $profilePatch['status']);
            }
        }

        $roleRef = trim((string) ($payload['role'] ?? ''));
        if ($roleRef !== '') {
            $this->authorizer->authorize($this->session->requireIdentity(), 'users.role.assign');
            $this->assignRoleIn($id, $roleRef, $this->current->requireTenant());
        }

        return $this->get($id);
    }

    /**
     * @return array{web_password: ?string}
     */
    public function revealPassword(string $id): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'users.write');
        $this->current->requireTenant();
        $this->assertMember($id);

        return ['web_password' => $this->linkedUsers->revealUserPassword($id)];
    }

    /**
     * @return array<string, mixed>
     */
    public function setStatus(string $id, string $status): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'users.write');
        $this->current->requireTenant();
        $this->assertMember($id);
        $identityId = $this->identities->identityIdForUser($id);
        if ($identityId !== null) {
            $this->provisioner->setAccountStatus($identityId, $status);
        }
        $this->profiles->update($id, ['status' => $status]);

        return $this->get($id);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function assignRole(string $id, array $payload): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'users.role.assign');
        $ctx = $this->resolveWriteTenant($payload);
        $this->assertMemberIn($id, $ctx);
        $roleRef = trim((string) ($payload['role'] ?? ''));
        $before = $this->roleKeysFor($id, $ctx);
        $this->assignRoleIn($id, $roleRef, $ctx);
        $after = $this->roleKeysFor($id, $ctx);
        $this->audit->record(new AuditEvent(
            'users.role.assign',
            'users_user_roles',
            TableKind::TENANT,
            $id,
            $ctx->tenantId(),
            ['roles' => $before],
            ['roles' => $after],
        ));

        return $this->publicUser($id, $ctx) ?? throw new NotFoundException('User not found');
    }

    /**
     * Built-in catalog (+ custom roles when a tenant is in context or tenant_id is passed).
     *
     * @param array<string, mixed> $query
     * @return list<array<string, mixed>>
     */
    public function roles(array $query = []): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'users.read');
        $all = $this->roles->all();
        $ctx = null;
        if ($this->current->context()->isTenant()) {
            $ctx = $this->current->requireTenant();
        } else {
            $requested = trim((string) ($query['tenant_id'] ?? ''));
            if ($requested !== '') {
                $ctx = $this->resolveReadTenant($query);
            }
        }
        if ($ctx !== null) {
            $catalog = array_values(array_filter(
                $all,
                static fn (array $row): bool => (string) ($row['scope'] ?? 'tenant') !== 'platform'
                    && (string) ($row['key'] ?? '') !== RoleCatalog::PLATFORM_ADMIN,
            ));
            foreach ($catalog as &$row) {
                $row['source'] = 'catalog';
            }
            unset($row);
            foreach ($this->tenantRoles->list($ctx) as $custom) {
                $catalog[] = $custom;
            }

            return $catalog;
        }
        foreach ($all as &$row) {
            $row['source'] = 'catalog';
        }
        unset($row);

        return $all;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function assignExtension(string $id, array $payload): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'users.write');
        $this->current->requireTenant();
        $this->assertMember($id);
        $extensionId = trim((string) ($payload['extension_id'] ?? ''));
        $relation = (string) ($payload['relation'] ?? 'owner');
        if (!in_array($relation, ['owner', 'shared', 'delegate'], true)) {
            throw new ValidationException(['relation' => ['invalid']]);
        }
        if ($this->extensions->findInCurrentTenant($extensionId) === null) {
            throw new ValidationException(['extension_id' => ['unknown']]);
        }
        $ctx = $this->current->requireTenant();
        $records = $this->factory->tenant('users_user_extensions', $ctx);
        $have = $records->where(['user_id' => $id, 'extension_id' => $extensionId]);
        if ($have === []) {
            $records->insert([
                'user_id' => $id,
                'extension_id' => $extensionId,
                'relation' => $relation,
            ]);
        } else {
            $records->update((string) $have[0]['id'], ['relation' => $relation]);
        }

        return $this->get($id);
    }

    public function unassignExtension(string $id, string $extensionId): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'users.write');
        $this->assertMember($id);
        $ctx = $this->current->requireTenant();
        $records = $this->factory->tenant('users_user_extensions', $ctx);
        foreach ($records->where(['user_id' => $id, 'extension_id' => $extensionId]) as $row) {
            $records->delete((string) $row['id']);
        }

        return $this->get($id);
    }

    public function delete(string $id): void
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'users.write');
        $this->current->requireTenant();
        $this->assertMember($id);
        $this->assertDeletable($id);
        $this->tx->run(function () use ($id): int {
            $this->deleteInternal($id);

            return 0;
        });
    }

    /**
     * @param list<mixed> $ids
     * @return array{deleted: int}
     */
    public function bulkDelete(array $ids): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'users.write');
        $this->current->requireTenant();
        $clean = [];
        foreach ($ids as $id) {
            if (!is_string($id) || !Ulid::isValid($id)) {
                continue;
            }
            $clean[$id] = true;
        }
        $clean = array_keys($clean);
        if (count($clean) > 100) {
            throw new ValidationException(['ids' => ['max']]);
        }
        $deleted = $this->tx->run(function () use ($clean): int {
            $n = 0;
            foreach ($clean as $id) {
                try {
                    $this->assertMember($id);
                    $this->assertDeletable($id);
                } catch (NotFoundException|ConflictException) {
                    continue;
                }
                $this->deleteInternal($id);
                $n++;
            }

            return $n;
        });

        return ['deleted' => $deleted];
    }

    private function deleteInternal(string $id): void
    {
        $ctx = $this->current->requireTenant();
        $ownerExtensionId = null;
        foreach ($this->factory->tenant('users_user_extensions', $ctx)->where(['user_id' => $id]) as $link) {
            if ((string) $link['relation'] === 'owner') {
                $ownerExtensionId = (string) $link['extension_id'];
                break;
            }
        }
        if ($ownerExtensionId !== null) {
            $this->extensions->deleteInCurrentTenant($ownerExtensionId);
        }
        $this->linkedUsers->purgeFromTenant($id);
    }

    /**
     * Add an existing user to another tenant. tenant_id is authorized server-side.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function addToTenant(string $id, array $payload): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'users.write');
        $identity = $this->session->requireIdentity();
        $tenantId = trim((string) ($payload['tenant_id'] ?? ''));
        if ($tenantId === '' || !$this->tenants->exists($tenantId)) {
            throw new ValidationException(['tenant_id' => ['unknown']]);
        }
        $this->tenantAuthz->assertCanUseTenant($identity, $tenantId);
        $profile = $this->profiles->find($id);
        if ($profile === null) {
            throw new NotFoundException('User not found');
        }
        $ctx = TenantContext::forTenant($tenantId);
        $members = $this->factory->tenant('users_user_tenants', $ctx);
        foreach ($this->accessList->tenantIdsFor($id) as $existingId) {
            if ($existingId !== $tenantId) {
                throw new ConflictException('This person already belongs to another tenant.');
            }
        }
        if ($members->where(['user_id' => $id]) === []) {
            $this->assertUserCapacity($ctx);
            $members->insert(['user_id' => $id]);
        }
        $this->assignRoleIn($id, (string) ($payload['role'] ?? RoleCatalog::TENANT_USER), $ctx);

        if ($this->current->context()->isTenant()) {
            $row = $this->publicUser($id);
            if ($row !== null) {
                return $row;
            }
        }

        return [
            'id' => $id,
            'display_name' => $profile['display_name'],
            'tenant_ids' => $this->accessList->tenantIdsFor($id),
        ];
    }

    /**
     * Platform-admin username lookup so a user created in tenant A can be added to tenant B.
     *
     * @return array<string, mixed>
     */
    public function lookupByUsername(string $username): array
    {
        $identity = $this->session->requireIdentity();
        $this->authorizer->authorize($identity, 'users.read');
        if (!$identity->isPlatformAdmin) {
            throw new AccessDeniedException('users.read');
        }
        $account = $this->accounts->findByLogin($username);
        if ($account === null) {
            throw new NotFoundException('User not found');
        }
        $userId = $this->identities->userIdForIdentity((string) $account['id']);
        if ($userId === null) {
            throw new NotFoundException('User not found');
        }
        $profile = $this->profiles->find($userId);
        if ($profile === null) {
            throw new NotFoundException('User not found');
        }

        return [
            'id' => $userId,
            'username' => $account['username'],
            'display_name' => $profile['display_name'],
        ];
    }

    public function findInCurrentTenant(string $userId): ?array
    {
        if ($userId === '' || !Ulid::isValid($userId)) {
            return null;
        }
        $ctx = $this->current->context();
        if (!$ctx->isTenant()) {
            return null;
        }
        if ($this->factory->tenant('users_user_tenants', $ctx)->where(['user_id' => $userId]) === []) {
            return null;
        }
        $profile = $this->profiles->find($userId);
        if ($profile === null) {
            return null;
        }

        return [
            'id' => $userId,
            'display_name' => (string) $profile['display_name'],
        ];
    }

    private function assignRoleInternal(string $accountId, string $roleKey): void
    {
        $this->assignRoleIn($accountId, $roleKey, $this->current->requireTenant());
    }

    private function assignRoleIn(string $accountId, string $roleRef, TenantContext $ctx): void
    {
        $roleRef = trim($roleRef);
        if ($roleRef === '') {
            throw new ValidationException(['role' => ['required']]);
        }

        $catalog = $this->factory->tenant('users_user_roles', $ctx);
        foreach ($catalog->where(['user_id' => $accountId]) as $existing) {
            $catalog->delete((string) $existing['id']);
        }
        $customAssign = $this->factory->tenant('users_user_tenant_roles', $ctx);
        foreach ($customAssign->where(['user_id' => $accountId]) as $existing) {
            $customAssign->delete((string) $existing['id']);
        }

        if (in_array($roleRef, RoleCatalog::assignable(), true)) {
            $role = $this->roles->findByKey($roleRef);
            if ($role === null) {
                throw new ValidationException(['role' => ['invalid']]);
            }
            $catalog->insert([
                'user_id' => $accountId,
                'role_id' => $role['id'],
            ]);

            return;
        }

        $custom = Ulid::isValid($roleRef)
            ? $this->factory->tenant('users_tenant_roles', $ctx)->find($roleRef)
            : $this->tenantRoles->findByKey($roleRef, $ctx);
        if ($custom === null) {
            throw new ValidationException(['role' => ['invalid']]);
        }
        $customAssign->insert([
            'user_id' => $accountId,
            'role_id' => (string) $custom['id'],
        ]);
    }

    private function assertMember(string $accountId): void
    {
        $this->assertMemberIn($accountId, $this->current->requireTenant());
    }

    private function assertMemberIn(string $accountId, TenantContext $ctx): void
    {
        if (!Ulid::isValid($accountId)) {
            throw new NotFoundException('User not found');
        }
        $rows = $this->factory->tenant('users_user_tenants', $ctx)->where(['user_id' => $accountId]);
        if ($rows === []) {
            throw new NotFoundException('User not found');
        }
    }

    /**
     * @return list<string>
     */
    private function roleKeysFor(string $accountId, TenantContext $ctx): array
    {
        $roleKeys = [];
        $catalogById = [];
        foreach ($this->roles->all() as $r) {
            $catalogById[(string) $r['id']] = (string) $r['key'];
        }
        foreach ($this->factory->tenant('users_user_roles', $ctx)->where(['user_id' => $accountId]) as $row) {
            $key = $catalogById[(string) $row['role_id']] ?? null;
            if ($key !== null) {
                $roleKeys[] = $key;
            }
        }
        foreach ($this->factory->tenant('users_user_tenant_roles', $ctx)->where(['user_id' => $accountId]) as $row) {
            $custom = $this->factory->tenant('users_tenant_roles', $ctx)->find((string) $row['role_id']);
            if ($custom !== null) {
                $roleKeys[] = (string) $custom['key'];
            }
        }

        return $roleKeys;
    }

    /**
     * @param array<string, mixed> $query
     */
    private function resolveReadTenant(array $query): TenantContext
    {
        $requested = trim((string) ($query['tenant_id'] ?? ''));
        if ($requested === '') {
            return $this->current->requireTenant();
        }
        $identity = $this->session->requireIdentity();
        if (!$this->tenants->exists($requested)) {
            throw new ValidationException(['tenant_id' => ['unknown']]);
        }
        $this->tenantAuthz->assertCanUseTenant($identity, $requested);
        if (!$identity->isPlatformAdmin) {
            $current = $this->current->requireTenant();
            if ($current->tenantId() !== $requested) {
                throw new AccessDeniedException('users.read');
            }

            return $current;
        }

        return TenantContext::forTenant($requested);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function resolveWriteTenant(array $payload): TenantContext
    {
        return $this->writeTenant($payload);
    }

    /**
     * Validates and normalizes the optional details present in $payload. Absent keys are left out;
     * an empty value clears the field.
     *
     * @param array<string, mixed> $payload
     * @return array<string, string|null>
     */
    private function details(array $payload): array
    {
        $out = [];
        $errors = [];
        foreach (self::DETAILS as $field => $max) {
            if (!array_key_exists($field, $payload)) {
                continue;
            }
            $raw = $payload[$field];
            if ($raw !== null && !is_scalar($raw)) {
                $errors[$field] = ['string'];
                continue;
            }
            $value = trim((string) $raw);
            if ($field !== 'notes') {
                $value = (string) preg_replace('/\s+/u', ' ', $value);
            }
            if ($value === '') {
                $out[$field] = null;
                continue;
            }
            if (mb_strlen($value) > $max) {
                $errors[$field] = ['max'];
                continue;
            }
            if (in_array($field, self::PHONE_FIELDS, true) && preg_match('/^[0-9+*#().\/ x-]{2,32}$/i', $value) !== 1) {
                $errors[$field] = ['phone'];
                continue;
            }
            if ($field === 'locale') {
                if (preg_match('/^[a-z]{2,3}(?:[-_][A-Za-z]{2,4})?$/', $value) !== 1) {
                    $errors[$field] = ['invalid'];
                    continue;
                }
                $value = str_replace('_', '-', $value);
            }
            if ($field === 'timezone' && !in_array($value, \DateTimeZone::listIdentifiers(), true)) {
                $errors[$field] = ['timezone'];
                continue;
            }
            $out[$field] = $value;
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        return $out;
    }

    /**
     * @param array<string, string|null> $details
     */
    private function nameFromParts(array $details): ?string
    {
        $name = trim(($details['first_name'] ?? '') . ' ' . ($details['last_name'] ?? ''));

        return $name !== '' ? mb_substr($name, 0, 128) : null;
    }

    /**
     * @param array<string, mixed> $profile
     * @return array<string, string|null>
     */
    private function publicDetails(array $profile): array
    {
        $out = [];
        foreach (array_keys(self::DETAILS) as $field) {
            $value = $profile[$field] ?? null;
            $out[$field] = $value === null || $value === '' ? null : (string) $value;
        }

        return $out;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function publicUser(string $accountId, ?TenantContext $ctx = null, bool $compact = false): ?array
    {
        $profile = $this->profiles->find($accountId);
        $identityId = $this->identities->identityIdForUser($accountId);
        $account = $identityId !== null ? $this->accounts->find($identityId) : null;
        if ($account === null || $profile === null) {
            return null;
        }
        $ctx ??= $this->current->requireTenant();
        $roleKeys = $this->roleKeysFor($accountId, $ctx);
        $headerTenant = $this->current->context()->isTenant();

        $row = [
            'id' => $accountId,
            'identity_id' => $identityId,
            'username' => $account['username'],
            'email' => $account['email'],
            'display_name' => $profile['display_name'],
            'status' => $profile['status'],
            ...$this->publicDetails($profile),
            'is_platform_admin' => $headerTenant
                ? false
                : ($this->identities->isPlatformAdmin($accountId)
                    || ((int) $account['is_platform_admin']) === 1),
            'roles' => $roleKeys,
        ];
        if ($compact) {
            return $row;
        }

        $extensions = [];
        foreach ($this->factory->tenant('users_user_extensions', $ctx)->where(['user_id' => $accountId]) as $link) {
            $extensionId = (string) $link['extension_id'];
            $found = $this->extensions->findInCurrentTenant($extensionId);
            $extensions[] = [
                'extension_id' => $link['extension_id'],
                'relation' => $link['relation'],
                'number' => $found['number'] ?? $this->extensionNumberIn($extensionId, $ctx),
            ];
        }

        $row['extensions'] = $extensions;
        // Cross-tenant membership is SYSTEM-only - never leak other tenants from a tenant view.
        $row['tenant_ids'] = $headerTenant
            ? []
            : ($this->session->identity()?->isPlatformAdmin
                ? $this->accessList->tenantIdsFor($accountId)
                : []);
        $row['memberships'] = $headerTenant ? [] : $this->membershipsFor($accountId);

        return $row;
    }

    /**
     * Number of an extension in the listed organization, which may not be the selected one.
     */
    private function extensionNumberIn(string $extensionId, TenantContext $ctx): ?string
    {
        if (!$ctx->isTenant()) {
            return null;
        }
        $row = $this->connection->selectOne(
            'SELECT ' . $this->qi('number') . ' FROM ' . $this->qi('extensions_extensions')
            . ' WHERE ' . $this->qi('id') . ' = ? AND ' . $this->qi('tenant_id') . ' = ?',
            [$extensionId, $ctx->tenantId()],
        );

        return $row === null ? null : (string) $row['number'];
    }

    /**
     * Platform-admin-only cross-organization membership page. Bare GET /api/v1/users stays 409.
     *
     * @param array<string, mixed> $query
     */
    private function wantsAllOrganizations(array $query): bool
    {
        $flag = strtolower(trim((string) ($query['all'] ?? $query['all_organizations'] ?? '')));
        if (!in_array($flag, ['1', 'true', 'yes'], true)) {
            return false;
        }
        if (trim((string) ($query['tenant_id'] ?? '')) !== '') {
            return false;
        }
        if ($this->session->requireIdentity()->isPlatformAdmin !== true) {
            throw new AccessDeniedException('users.read');
        }

        return true;
    }

    /**
     * One row per user membership (user_id + tenant_id). Search and role filters run in SQL.
     *
     * @return array{0: list<array{user_id: string, tenant_id: string, tenant_name: string}>, 1: int, 2: int}
     */
    private function memberMembershipsPage(int $page, int $perPage, string $q, string $roleKey): array
    {
        $ut = $this->qi('users_user_tenants');
        $p = $this->qi('users_profiles');
        $ui = $this->qi('users_user_identities');
        $a = $this->qi('auth_accounts');
        $ue = $this->qi('users_user_extensions');
        $e = $this->qi('extensions_extensions');
        $tn = $this->qi('tenants_tenants');
        $id = $this->qi('id');
        $uid = $this->qi('user_id');
        $tid = $this->qi('tenant_id');
        $from = $ut . ' ut'
            . ' INNER JOIN ' . $p . ' p ON p.' . $id . ' = ut.' . $uid
            . ' LEFT JOIN ' . $tn . ' tn ON tn.' . $id . ' = ut.' . $tid
            . ' LEFT JOIN ' . $ui . ' ui ON ui.' . $uid . ' = ut.' . $uid
            . ' LEFT JOIN ' . $a . ' a ON a.' . $id . ' = COALESCE(ui.' . $this->qi('identity_id') . ', p.' . $this->qi('auth_account_id') . ')'
            . ' LEFT JOIN ' . $ue . ' ue ON ue.' . $uid . ' = ut.' . $uid . ' AND ue.' . $tid . ' = ut.' . $tid
            . ' LEFT JOIN ' . $e . ' e ON e.' . $id . ' = ue.' . $this->qi('extension_id') . ' AND e.' . $tid . ' = ut.' . $tid;
        $where = '1 = 1';
        $params = [];
        [$where, $params] = $this->appendMemberSearch($where, $params, $q, true);
        [$where, $params] = $this->appendRoleFilter($where, $params, $roleKey);
        $grouped = 'SELECT ut.' . $uid . ' AS user_id, ut.' . $tid . ' AS tenant_id'
            . ', MIN(p.' . $this->qi('display_name') . ') AS sort_name'
            . ', MIN(COALESCE(tn.' . $this->qi('name') . ', \'\')) AS tenant_name'
            . ' FROM ' . $from . ' WHERE ' . $where
            . ' GROUP BY ut.' . $uid . ', ut.' . $tid;
        $total = (int) ($this->connection->selectOne(
            'SELECT COUNT(*) AS c FROM (' . $grouped . ') matched',
            $params,
        )['c'] ?? 0);
        $pageCount = max(1, (int) ceil($total / $perPage));
        if ($page > $pageCount) {
            $page = $pageCount;
        }
        $offset = ($page - 1) * $perPage;
        $rows = $this->connection->select(
            'SELECT user_id, tenant_id, tenant_name FROM (' . $grouped . ') ranked'
            . ' ORDER BY tenant_name ASC, sort_name ASC LIMIT ' . $perPage . ' OFFSET ' . $offset,
            $params,
        );
        $hits = [];
        foreach ($rows as $row) {
            $hits[] = [
                'user_id' => (string) $row['user_id'],
                'tenant_id' => (string) $row['tenant_id'],
                'tenant_name' => (string) ($row['tenant_name'] ?? ''),
            ];
        }

        return [$hits, $total, $page];
    }

    /**
     * @return array{0: list<string>, 1: int, 2: int}
     */
    private function memberIdsPage(TenantContext $ctx, int $page, int $perPage, string $q, string $teamId = '', string $roleKey = ''): array
    {
        $ut = $this->qi('users_user_tenants');
        $p = $this->qi('users_profiles');
        $ui = $this->qi('users_user_identities');
        $a = $this->qi('auth_accounts');
        $ue = $this->qi('users_user_extensions');
        $e = $this->qi('extensions_extensions');
        $gm = $this->qi('groups_memberships');
        $id = $this->qi('id');
        $uid = $this->qi('user_id');
        $tid = $this->qi('tenant_id');
        $from = $ut . ' ut'
            . ' INNER JOIN ' . $p . ' p ON p.' . $id . ' = ut.' . $uid
            . ' LEFT JOIN ' . $ui . ' ui ON ui.' . $uid . ' = ut.' . $uid
            . ' LEFT JOIN ' . $a . ' a ON a.' . $id . ' = COALESCE(ui.' . $this->qi('identity_id') . ', p.' . $this->qi('auth_account_id') . ')'
            . ' LEFT JOIN ' . $ue . ' ue ON ue.' . $uid . ' = ut.' . $uid . ' AND ue.' . $tid . ' = ut.' . $tid
            . ' LEFT JOIN ' . $e . ' e ON e.' . $id . ' = ue.' . $this->qi('extension_id') . ' AND e.' . $tid . ' = ut.' . $tid;
        $where = 'ut.' . $tid . ' = ?';
        $params = [$ctx->tenantId()];
        if ($teamId !== '') {
            $from .= ' INNER JOIN ' . $gm . ' gm ON gm.' . $uid . ' = ut.' . $uid
                . ' AND gm.' . $tid . ' = ut.' . $tid;
            $where .= ' AND gm.' . $this->qi('group_id') . ' = ?';
            $params[] = $teamId;
        }
        [$where, $params] = $this->appendMemberSearch($where, $params, $q, false);
        [$where, $params] = $this->appendRoleFilter($where, $params, $roleKey);
        $grouped = 'SELECT ut.' . $uid . ' AS user_id, MIN(p.' . $this->qi('display_name') . ') AS sort_name'
            . ' FROM ' . $from . ' WHERE ' . $where
            . ' GROUP BY ut.' . $uid;
        $total = (int) ($this->connection->selectOne(
            'SELECT COUNT(*) AS c FROM (' . $grouped . ') matched',
            $params,
        )['c'] ?? 0);
        $pageCount = max(1, (int) ceil($total / $perPage));
        if ($page > $pageCount) {
            $page = $pageCount;
        }
        $offset = ($page - 1) * $perPage;
        $rows = $this->connection->select(
            'SELECT user_id FROM (' . $grouped . ') ranked ORDER BY sort_name ASC LIMIT ' . $perPage . ' OFFSET ' . $offset,
            $params,
        );
        $ids = [];
        foreach ($rows as $row) {
            $ids[] = (string) $row['user_id'];
        }

        return [$ids, $total, $page];
    }

    /**
     * @param list<mixed> $params
     * @return array{0: string, 1: list<mixed>}
     */
    private function appendMemberSearch(string $where, array $params, string $q, bool $includeOrgName): array
    {
        if ($q === '') {
            return [$where, $params];
        }
        $term = '%' . $q . '%';
        $where .= ' AND ('
            . 'p.' . $this->qi('display_name') . ' LIKE ?'
            . ' OR COALESCE(p.' . $this->qi('first_name') . ', \'\') LIKE ?'
            . ' OR COALESCE(p.' . $this->qi('last_name') . ', \'\') LIKE ?'
            . ' OR COALESCE(p.' . $this->qi('title') . ', \'\') LIKE ?'
            . ' OR COALESCE(p.' . $this->qi('department') . ', \'\') LIKE ?'
            . ' OR COALESCE(p.' . $this->qi('mobile_phone') . ', \'\') LIKE ?'
            . ' OR a.' . $this->qi('username') . ' LIKE ?'
            . ' OR COALESCE(a.' . $this->qi('email') . ', \'\') LIKE ?'
            . ' OR COALESCE(e.' . $this->qi('number') . ', \'\') LIKE ?';
        for ($i = 0; $i < 9; $i++) {
            $params[] = $term;
        }
        if ($includeOrgName) {
            $where .= ' OR COALESCE(tn.' . $this->qi('name') . ', \'\') LIKE ?'
                . ' OR COALESCE(tn.' . $this->qi('slug') . ', \'\') LIKE ?';
            $params[] = $term;
            $params[] = $term;
        }
        $where .= ')';

        return [$where, $params];
    }

    /**
     * @param list<mixed> $params
     * @return array{0: string, 1: list<mixed>}
     */
    private function appendRoleFilter(string $where, array $params, string $roleKey): array
    {
        if ($roleKey === '') {
            return [$where, $params];
        }
        $id = $this->qi('id');
        $uid = $this->qi('user_id');
        $tid = $this->qi('tenant_id');
        $rid = $this->qi('role_id');
        $key = $this->qi('key');
        $ur = $this->qi('users_user_roles');
        $r = $this->qi('users_roles');
        $utr = $this->qi('users_user_tenant_roles');
        $tr = $this->qi('users_tenant_roles');
        $where .= ' AND (EXISTS (SELECT 1 FROM ' . $ur . ' ur INNER JOIN ' . $r . ' r ON r.' . $id . ' = ur.' . $rid
            . ' WHERE ur.' . $uid . ' = ut.' . $uid . ' AND ur.' . $tid . ' = ut.' . $tid
            . ' AND r.' . $key . ' = ?)'
            . ' OR EXISTS (SELECT 1 FROM ' . $utr . ' utr INNER JOIN ' . $tr . ' tr ON tr.' . $id . ' = utr.' . $rid
            . ' AND tr.' . $tid . ' = utr.' . $tid
            . ' WHERE utr.' . $uid . ' = ut.' . $uid . ' AND utr.' . $tid . ' = ut.' . $tid
            . ' AND tr.' . $key . ' = ?))';
        $params[] = $roleKey;
        $params[] = $roleKey;

        return [$where, $params];
    }

    private function qi(string $name): string
    {
        return $this->connection->quoteIdentifier($name);
    }

    /**
     * @return list<array{tenant_id: string, tenant_slug: string|null, roles: list<string>}>
     */
    private function membershipsFor(string $accountId): array
    {
        if ($this->session->identity()?->isPlatformAdmin !== true) {
            return [];
        }
        $out = [];
        foreach ($this->accessList->tenantIdsFor($accountId) as $tenantId) {
            $ctx = TenantContext::forTenant($tenantId);
            $roleKeys = [];
            foreach ($this->factory->tenant('users_user_roles', $ctx)->where(['user_id' => $accountId]) as $row) {
                foreach ($this->roles->all() as $r) {
                    if ($r['id'] === $row['role_id']) {
                        $roleKeys[] = $r['key'];
                    }
                }
            }
            $out[] = [
                'tenant_id' => $tenantId,
                'tenant_slug' => $this->tenants->slug($tenantId),
                'roles' => $roleKeys,
            ];
        }

        return $out;
    }

    /**
     * Platform admin may pass tenant_id to create a user without switching the header context.
     * tenant_id is authorized server-side; never taken as the current tenant from the browser.
     */
    private function writeTenant(array $payload): TenantContext
    {
        $identity = $this->session->requireIdentity();
        $requested = trim((string) ($payload['tenant_id'] ?? ''));
        if ($requested === '') {
            return $this->current->requireTenant();
        }
        if (!$this->tenants->exists($requested)) {
            throw new ValidationException(['tenant_id' => ['unknown']]);
        }
        $this->tenantAuthz->assertCanUseTenant($identity, $requested);
        if (!$identity->isPlatformAdmin) {
            $current = $this->current->requireTenant();
            if ($current->tenantId() !== $requested) {
                throw new AccessDeniedException('users.write');
            }

            return $current;
        }

        return TenantContext::forTenant($requested);
    }

    private function assertUserCapacity(TenantContext $ctx): void
    {
        $license = $this->tenants->license($ctx->tenantId());
        $used = $this->factory->tenant('users_user_tenants', $ctx)->count();
        if ($used >= $license['max_users']) {
            throw new ConflictException('Tenant user seat limit reached');
        }
    }

    private function assertDeletable(string $userId): void
    {
        $identity = $this->session->requireIdentity();
        if ($identity->id === $userId) {
            throw new ConflictException('You cannot delete your own account');
        }
        $identityId = $this->identities->identityIdForUser($userId);
        if ($identityId !== null && $identityId === $identity->id) {
            throw new ConflictException('You cannot delete your own account');
        }
        if ($this->identities->isPlatformAdmin($userId)) {
            throw new ConflictException('Platform admin accounts cannot be deleted here');
        }
    }
}
