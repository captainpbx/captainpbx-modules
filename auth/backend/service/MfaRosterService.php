<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Auth\Service;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Http\NotFoundException;
use CaptainPbx\CaptainCore\Security\Authorizer;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\UserIdentityDirectory;
use CaptainPbx\CaptainCore\Telephony\ExtensionLookup;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;
use CaptainPbx\Modules\Auth\Account\AccountRepository;

final class MfaRosterService
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly CurrentTenant $current,
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
        private readonly UserIdentityDirectory $userIdentities,
        private readonly AccountRepository $accounts,
        private readonly MfaService $mfa,
        private readonly ExtensionLookup $extensions,
        private readonly TenantLookup $tenants,
    ) {
    }

    /**
     * @return array{users: list<array<string, mixed>>, kpis: array{users: int, mfa_on: int, missing: int}}
     */
    public function listUsers(?string $tenantIdFilter = null, bool $allTenants = false): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'auth.mfa.read');
        $catalogById = [];
        foreach ($this->factory->global('users_roles')->all() as $r) {
            $catalogById[(string) $r['id']] = (string) $r['key'];
        }

        $rows = [];
        $mfaOn = 0;
        $seenMembership = [];
        $seenUser = [];
        foreach ($this->contextsToScan($tenantIdFilter, $allTenants) as $ctx) {
            $tenantId = $ctx->tenantId();
            $tenantSlug = $this->tenants->slug($tenantId) ?? $tenantId;
            $tenantName = $this->tenants->name($tenantId) ?? $tenantSlug;
            foreach ($this->factory->tenant('users_user_tenants', $ctx)->all() as $member) {
                $userId = (string) $member['user_id'];
                $dedupe = $tenantId . ':' . $userId;
                if (isset($seenMembership[$dedupe])) {
                    continue;
                }
                $seenMembership[$dedupe] = true;
                $seenUser[$userId] = true;

                $row = $this->buildRow($userId, $ctx, $catalogById, $tenantId, $tenantSlug, $tenantName);
                if ($row === null) {
                    continue;
                }
                if ($row['mfa_enabled']) {
                    $mfaOn++;
                }
                $rows[] = $row;
            }
        }

        // Platform-wide: include profiles with no tenant membership (e.g. platform admin only).
        if ($allTenants || ($tenantIdFilter === null && !$this->current->context()->isTenant())) {
            foreach ($this->factory->global('users_profiles')->all() as $profile) {
                $userId = (string) $profile['id'];
                if (isset($seenUser[$userId])) {
                    continue;
                }
                $seenUser[$userId] = true;
                $row = $this->buildRow($userId, null, $catalogById, null, null, null);
                if ($row === null) {
                    continue;
                }
                if ($this->userIdentities->isPlatformAdmin($userId)) {
                    $roles = $row['roles'];
                    if (!in_array('platform_admin', $roles, true)) {
                        $roles[] = 'platform_admin';
                    }
                    $row['roles'] = $roles;
                }
                if ($row['mfa_enabled']) {
                    $mfaOn++;
                }
                $rows[] = $row;
            }
        }

        usort(
            $rows,
            static function (array $a, array $b): int {
                $ta = (string) ($a['tenant_slug'] ?? '');
                $tb = (string) ($b['tenant_slug'] ?? '');
                if ($ta !== $tb) {
                    return $ta <=> $tb;
                }

                return strcasecmp((string) ($a['display_name'] ?: $a['username']), (string) ($b['display_name'] ?: $b['username']));
            },
        );

        $users = count($rows);

        return [
            'users' => $rows,
            'kpis' => [
                'users' => $users,
                'mfa_on' => $mfaOn,
                'missing' => max(0, $users - $mfaOn),
            ],
        ];
    }

    public function resetForUser(string $userId): void
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'auth.mfa.write');
        $identity = $this->session->requireIdentity();
        if ($this->current->context()->isTenant()) {
            $ctx = $this->current->requireTenant();
            $members = $this->factory->tenant('users_user_tenants', $ctx)->where(['user_id' => $userId]);
            if ($members === []) {
                throw new NotFoundException('User not found');
            }
        } elseif (!$identity->isPlatformAdmin) {
            throw new NotFoundException('User not found');
        } else {
            $found = false;
            foreach ($this->tenants->activeTenants() as $tenant) {
                $ctx = TenantContext::forTenant((string) $tenant['id']);
                if ($this->factory->tenant('users_user_tenants', $ctx)->where(['user_id' => $userId]) !== []) {
                    $found = true;
                    break;
                }
            }
            if (!$found) {
                throw new NotFoundException('User not found');
            }
        }
        $identityId = $this->userIdentities->identityIdForUser($userId);
        if ($identityId === null || $identityId === '') {
            $profile = $this->factory->global('users_profiles')->find($userId);
            $identityId = $profile !== null && isset($profile['auth_account_id'])
                ? (string) $profile['auth_account_id']
                : null;
        }
        if ($identityId === null || $identityId === '') {
            throw new NotFoundException('User not found');
        }
        $this->mfa->reset($identityId);
    }

    /**
     * @return list<TenantContext>
     */
    private function contextsToScan(?string $tenantIdFilter, bool $allTenants = false): array
    {
        $filter = $tenantIdFilter !== null ? trim($tenantIdFilter) : '';
        if ($filter !== '') {
            if (!$this->tenants->exists($filter)) {
                return [];
            }

            return [TenantContext::forTenant($filter)];
        }
        if (!$allTenants && $this->current->context()->isTenant()) {
            return [$this->current->requireTenant()];
        }
        $out = [];
        foreach ($this->tenants->activeTenants() as $tenant) {
            $out[] = TenantContext::forTenant((string) $tenant['id']);
        }

        return $out;
    }

    /**
     * @param array<string, string> $catalogById
     * @return array<string, mixed>|null
     */
    private function buildRow(
        string $userId,
        ?TenantContext $ctx,
        array $catalogById,
        ?string $tenantId,
        ?string $tenantSlug,
        ?string $tenantName,
    ): ?array {
        $profile = $this->factory->global('users_profiles')->find($userId);
        if ($profile === null) {
            return null;
        }
        $identityId = $this->userIdentities->identityIdForUser($userId);
        if ($identityId === null || $identityId === '') {
            $identityId = isset($profile['auth_account_id']) ? (string) $profile['auth_account_id'] : '';
        }
        if ($identityId === '') {
            return null;
        }
        $account = $this->accounts->find($identityId);
        if ($account === null) {
            return null;
        }
        $status = $this->mfa->status($identityId);

        return [
            'user_id' => $userId,
            'display_name' => (string) ($profile['display_name'] ?? ''),
            'username' => (string) ($account['username'] ?? ''),
            'email' => isset($account['email']) && $account['email'] !== null && $account['email'] !== ''
                ? (string) $account['email']
                : null,
            'extension' => $ctx !== null ? $this->extensionSummary($userId, $ctx) : null,
            'roles' => $ctx !== null ? $this->roleKeysFor($userId, $ctx, $catalogById) : [],
            'mfa_enabled' => $status['enabled'],
            'last_mfa_login_at' => $status['last_mfa_login_at'],
            'tenant_id' => $tenantId,
            'tenant_slug' => $tenantSlug,
            'tenant_name' => $tenantName,
        ];
    }

    /**
     * @param array<string, string> $catalogById
     * @return list<string>
     */
    private function roleKeysFor(string $userId, TenantContext $ctx, array $catalogById): array
    {
        $roleKeys = [];
        foreach ($this->factory->tenant('users_user_roles', $ctx)->where(['user_id' => $userId]) as $roleRow) {
            $key = $catalogById[(string) $roleRow['role_id']] ?? null;
            if ($key !== null) {
                $roleKeys[] = $key;
            }
        }
        try {
            foreach ($this->factory->tenant('users_user_tenant_roles', $ctx)->where(['user_id' => $userId]) as $roleRow) {
                $custom = $this->factory->tenant('users_tenant_roles', $ctx)->find((string) $roleRow['role_id']);
                if ($custom !== null) {
                    $roleKeys[] = (string) $custom['key'];
                }
            }
        } catch (\Throwable) {
            // Custom tenant roles optional.
        }

        return $roleKeys;
    }

    /**
     * @return array{number: ?string, name: ?string}|null
     */
    private function extensionSummary(string $userId, TenantContext $ctx): ?array
    {
        try {
            $links = $this->factory->tenant('users_user_extensions', $ctx)->where(['user_id' => $userId]);
            if ($links === []) {
                return null;
            }
            $link = $links[0];
            $found = $this->factory->tenant('extensions_extensions', $ctx)->find((string) $link['extension_id']);
            if ($found === null) {
                // Fallback when extension module lookup is scoped to another tenant.
                $viaLookup = $this->extensions->findInCurrentTenant((string) $link['extension_id']);
                if (!is_array($viaLookup)) {
                    return ['number' => null, 'name' => null];
                }
                $found = $viaLookup;
            }

            return [
                'number' => isset($found['number']) ? (string) $found['number'] : null,
                'name' => isset($found['name'])
                    ? (string) $found['name']
                    : (isset($found['display_name']) ? (string) $found['display_name'] : null),
            ];
        } catch (\Throwable) {
            return null;
        }
    }
}
