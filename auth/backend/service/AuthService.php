<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Auth\Service;

use CaptainPbx\CaptainCore\Database\Audit\AuditEvent;
use CaptainPbx\CaptainCore\Database\Audit\AuditHook;
use CaptainPbx\CaptainCore\Database\Clock;
use CaptainPbx\CaptainCore\Database\TableKind;
use CaptainPbx\CaptainCore\Database\TransactionManager;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Database\Validation\Validator;
use CaptainPbx\CaptainCore\Http\ConflictException;
use CaptainPbx\CaptainCore\Http\RequestIdSubscriber;
use CaptainPbx\CaptainCore\Logging\AppLogger;
use CaptainPbx\CaptainCore\Security\AccessDeniedException;
use CaptainPbx\CaptainCore\Security\PlatformReadPermissions;
use CaptainPbx\CaptainCore\Security\AccountProvisioner;
use CaptainPbx\CaptainCore\Security\AuthenticationException;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\CsrfTokenManager;
use CaptainPbx\CaptainCore\Security\Identity;
use CaptainPbx\CaptainCore\Security\IdentityRefresher;
use CaptainPbx\CaptainCore\Security\PasswordHasher;
use CaptainPbx\CaptainCore\Security\PasswordAuthenticator;
use CaptainPbx\CaptainCore\Security\PasswordConfirmation;
use CaptainPbx\CaptainCore\Security\PermissionResolver;
use CaptainPbx\CaptainCore\Security\UserIdentityDirectory;
use CaptainPbx\CaptainCore\Security\UserSessionGate;
use CaptainPbx\CaptainCore\Security\RateLimitedException;
use CaptainPbx\CaptainCore\Ops\IntrusionBan;
use CaptainPbx\CaptainCore\Tenancy\TenantAccessList;
use CaptainPbx\CaptainCore\Tenancy\TenantSelection;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;
use CaptainPbx\Modules\Auth\Account\AccountRepository;
use CaptainPbx\Modules\Auth\Account\LoginEventRepository;
use CaptainPbx\Modules\Auth\Account\LoginResolver;
use CaptainPbx\Modules\Auth\Identity\LocalPasswordProvider;
use Symfony\Component\HttpFoundation\Request;

final class AuthService implements AccountProvisioner, IdentityRefresher, PasswordAuthenticator, PasswordConfirmation, UserSessionGate
{
    public function __construct(
        private readonly AccountRepository $accounts,
        private readonly LoginEventRepository $loginEvents,
        private readonly PasswordHasher $hasher,
        private readonly LocalPasswordProvider $localPasswords,
        private readonly AuthSession $session,
        private readonly CsrfTokenManager $csrf,
        private readonly PermissionResolver $permissionResolver,
        private readonly UserIdentityDirectory $userIdentities,
        private readonly TenantSelection $tenantSelection,
        private readonly TenantAccessList $tenantAccess,
        private readonly AuditHook $audit,
        private readonly Clock $clock,
        private readonly TransactionManager $tx,
        private readonly Validator $validator,
        private readonly AppLogger $logger,
        private readonly IntrusionBan $intrusionBan,
        private readonly MfaService $mfa,
        private readonly LoginResolver $logins,
        private readonly TenantLookup $tenants,
        private readonly int $maxFailedLogins = 5,
        private readonly int $lockSeconds = 900,
        private readonly int $ipMaxFailures = 20,
        private readonly int $ipWindowSeconds = 900,
    ) {
    }

    /**
     * @return array{id: string, username: string, email: ?string, is_platform_admin: bool, permissions: list<string>}
     */
    public function login(Request $request, string $login, string $password): array
    {
        $this->validator->assert(
            ['login' => $login, 'password' => $password],
            ['login' => ['required', 'string'], 'password' => ['required', 'string']],
        );
        $ip = $request->getClientIp() ?? '0.0.0.0';
        $this->assertIpNotThrottled($ip);

        $hostTenantId = $this->hostTenantId($request);
        $resolvedTenantId = null;
        try {
            $hit = $this->logins->resolve($login, $hostTenantId);
        } catch (AuthenticationException $e) {
            $this->localPasswords->verifyStored(null, $password);
            $this->loginEvents->record(null, $login, $ip, $request->headers->get('User-Agent'), null, false);
            $this->intrusionBan->reportFailure($ip, 'web_login');
            $this->logger->warning('auth', 'login.failure', 'Invalid credentials', [
                'login' => strtolower($login),
                'reason' => 'ambiguous_login',
                'ip' => $ip,
            ]);
            $this->auditLogin('login.failure', null, $login);
            throw $e;
        }
        $resolvedTenantId = is_array($hit) ? ($hit['tenant_id'] ?? null) : null;
        $account = $this->localPasswords->verifyStored(is_array($hit) ? ($hit['account'] ?? null) : null, $password);
        $requestId = $request->attributes->get(RequestIdSubscriber::ATTRIBUTE);
        $requestId = is_string($requestId) ? $requestId : null;
        $userAgent = $request->headers->get('User-Agent');

        if ($account === null) {
            $known = is_array($hit) ? ($hit['account'] ?? null) : null;
            if ($known !== null) {
                $this->registerFailure($known, $login, $ip, $userAgent, $requestId);
            } else {
                $this->loginEvents->record(null, $login, $ip, $userAgent, $requestId, false);
                $this->intrusionBan->reportFailure($ip, 'web_login');
            }
            $reason = $known === null ? 'unknown_login' : 'password_mismatch';
            $this->logger->warning('auth', 'login.failure', 'Invalid credentials', [
                'login' => strtolower($login),
                'reason' => $reason,
                'ip' => $ip,
            ]);
            $this->auditLogin('login.failure', $known['id'] ?? null, $login);
            throw new AuthenticationException('Invalid credentials');
        }

        if ((string) $account['status'] !== 'active') {
            $this->loginEvents->record((string) $account['id'], $login, $ip, $userAgent, $requestId, false);
            $this->intrusionBan->reportFailure($ip, 'web_login');
            $this->logger->warning('auth', 'login.failure', 'Account not active', [
                'login' => strtolower($login),
                'reason' => 'disabled',
                'status' => (string) $account['status'],
                'ip' => $ip,
            ]);
            $this->auditLogin('login.failure', $account['id'], $login);
            throw new AuthenticationException('Invalid credentials');
        }

        if ($this->isLocked($account)) {
            $this->loginEvents->record((string) $account['id'], $login, $ip, $userAgent, $requestId, false);
            $this->intrusionBan->reportFailure($ip, 'web_login');
            $this->logger->warning('auth', 'login.failure', 'Account locked', [
                'login' => strtolower($login),
                'reason' => 'locked',
                'ip' => $ip,
            ]);
            throw new RateLimitedException('Account locked');
        }

        $now = $this->clock->now()->format('Y-m-d H:i:s.u');
        $this->tx->run(function () use ($account, $now, $login, $ip, $userAgent, $requestId): void {
            $this->accounts->update((string) $account['id'], [
                'failed_login_count' => 0,
                'locked_until' => null,
                'last_login_at' => $now,
            ]);
            $this->loginEvents->record(
                (string) $account['id'],
                $login,
                $ip,
                $userAgent,
                $requestId,
                true,
            );
        });
        $identity = $this->identityFromAccount($account, null);
        if (!$identity->isPlatformAdmin) {
            $memberships = $this->tenantAccess->tenantIdsFor($identity->id);
            $pick = $resolvedTenantId;
            if ($pick !== null && !in_array($pick, $memberships, true)) {
                $pick = null;
            }
            if ($pick === null && count($memberships) === 1) {
                $pick = $memberships[0];
            }
            if ($pick !== null) {
                $this->tenantSelection->select($pick);
                $identity = $this->identityFromAccount($account, $pick);
            }
        }
        $this->session->establish($identity);
        $this->mfa->applyPostPasswordLogin($request, (string) $account['id']);
        $this->csrf->rotate();
        $this->logger->info('auth', 'login.success', 'Signed in', [
            'login' => strtolower($login),
            'user_id' => $identity->id,
            'ip' => $ip,
        ]);
        $this->auditLogin('login.success', $identity->id, $login);

        return $identity->toArray();
    }

    /**
     * @return array{state: string, enabled: bool}
     */
    public function mfaSessionFlags(): array
    {
        $identity = $this->session->identity();
        $enabled = false;
        if ($identity !== null) {
            $accountId = $this->userIdentities->identityIdForUser($identity->id) ?? $identity->id;
            $enabled = $this->mfa->isEnabled($accountId);
        }

        return [
            'state' => $this->session->mfaState(),
            'enabled' => $enabled,
        ];
    }

    public function reapplyMfaGate(Request $request): void
    {
        $identity = $this->session->identity();
        if ($identity === null) {
            return;
        }
        $accountId = $this->userIdentities->identityIdForUser($identity->id) ?? $identity->id;
        $this->mfa->applyPostPasswordLogin($request, $accountId);
    }

    public function logout(): void
    {
        $identity = $this->session->identity();
        if ($identity !== null) {
            $this->audit->record(new AuditEvent(
                'logout',
                'auth_accounts',
                TableKind::GLOBAL,
                $identity->id,
                null,
                null,
                ['username' => $identity->username],
            ));
        }
        $this->session->clear();
        $this->csrf->rotate();
    }

    /**
     * @return array{id: string, username: string, email: ?string, is_platform_admin: bool, permissions: list<string>}
     */
    public function me(): array
    {
        return $this->session->requireIdentity()->toArray();
    }

    public function changePassword(string $current, string $next): void
    {
        $this->validator->assert(
            ['current_password' => $current, 'password' => $next],
            ['current_password' => ['required', 'string'], 'password' => ['required', 'string']],
        );
        if (strlen($next) < 10) {
            throw new ValidationException(['password' => ['too_short']]);
        }
        $identity = $this->session->requireIdentity();
        $accountId = $this->userIdentities->identityIdForUser($identity->id) ?? $identity->id;
        $account = $this->accounts->find($accountId);
        if ($account === null || (string) ($account['provider'] ?? LocalPasswordProvider::ID) !== LocalPasswordProvider::ID) {
            throw new ValidationException(['password' => ['local_only']]);
        }
        if (!$this->hasher->verify($current, (string) $account['password_hash'])) {
            throw new AuthenticationException('Invalid credentials');
        }
        $this->accounts->update($accountId, [
            'password_hash' => $this->hasher->hash($next),
            'password_changed_at' => $this->clock->now()->format('Y-m-d H:i:s.u'),
        ]);
        $this->session->establish($this->identityFromAccount($this->accounts->find($accountId) ?? $account, $this->tenantSelection->selectedId()));
        $this->csrf->rotate();
        $this->audit->record(new AuditEvent(
            'credential.rotate',
            'auth_accounts',
            TableKind::GLOBAL,
            $identity->id,
            null,
            ['password_hash' => '[redacted]'],
            ['password_hash' => '[redacted]'],
        ));
    }

    public function confirm(string $password, string $ip): bool
    {
        $identity = $this->session->requireIdentity();
        $this->assertIpNotThrottled($ip);
        $account = $this->accounts->find($this->userIdentities->identityIdForUser($identity->id) ?? $identity->id);
        $locked = (string) ($account['locked_until'] ?? '');
        if ($locked !== '' && $locked > $this->clock->now()->format('Y-m-d H:i:s.u')) {
            throw new RateLimitedException('Too many attempts');
        }
        if ($this->localPasswords->verifyStored($account, $password) !== null) {
            return true;
        }
        if ($account !== null) {
            $this->registerFailure($account, $identity->username, $ip, null, null);
        }

        return false;
    }

    public function createPlatformAdmin(string $username, ?string $email, string $password, bool $readonly = false): string
    {
        $this->validator->assert(
            ['username' => $username, 'password' => $password],
            ['username' => ['required', 'string'], 'password' => ['required', 'string']],
        );
        if (strlen($password) < 10) {
            throw new ValidationException(['password' => ['too_short']]);
        }
        $this->logins->assertPlatformUsernameAvailable($username);
        $this->logins->assertEmailAvailable($email);

        $identityId = $this->accounts->createPlatformAdmin($username, $email, $this->hasher->hash($password), $readonly);
        $this->userIdentities->provisionUser($identityId, $username, true);

        return $identityId;
    }

    /**
     * @return list<array{id: string, username: string, email: ?string, status: string, platform_readonly: bool}>
     */
    public function listPlatformAdmins(): array
    {
        $identity = $this->session->requireIdentity();
        if (!$identity->isPlatformAdmin) {
            throw new AccessDeniedException('auth.login');
        }

        return $this->accounts->listPlatformAdmins();
    }

    /**
     * @return array{id: string, username: string, email: ?string, status: string, platform_readonly: bool}
     */
    public function createPlatformAdminAsOperator(string $username, ?string $email, string $password, bool $readonly = false): array
    {
        $identity = $this->session->requireIdentity();
        if (!$identity->isPlatformAdmin) {
            throw new AccessDeniedException('auth.login');
        }
        if ($identity->platformReadonly) {
            throw new AccessDeniedException('platform.readonly');
        }
        $id = $this->createPlatformAdmin($username, $email, $password, $readonly);
        $this->audit->record(new AuditEvent(
            'auth.platform_admin.create',
            'auth_accounts',
            TableKind::GLOBAL,
            $id,
            null,
            null,
            ['username' => strtolower(trim($username))],
        ));
        foreach ($this->accounts->listPlatformAdmins() as $row) {
            if ($row['id'] === $id) {
                return $row;
            }
        }

        return [
            'id' => $id,
            'username' => strtolower(trim($username)),
            'email' => $email !== null && trim($email) !== '' ? strtolower(trim($email)) : null,
            'status' => 'active',
            'platform_readonly' => $readonly,
        ];
    }

    public function setPlatformAdminPassword(string $accountId, string $password): void
    {
        $identity = $this->session->requireIdentity();
        if (!$identity->isPlatformAdmin) {
            throw new AccessDeniedException('auth.login');
        }
        if ($identity->platformReadonly) {
            throw new AccessDeniedException('platform.readonly');
        }
        $this->validator->assert(
            ['password' => $password],
            ['password' => ['required', 'string']],
        );
        if (strlen($password) < 10) {
            throw new ValidationException(['password' => ['too_short']]);
        }
        $account = $this->requirePlatformAdminAccount($accountId);
        if ((string) ($account['provider'] ?? LocalPasswordProvider::ID) !== LocalPasswordProvider::ID) {
            throw new ValidationException(['password' => ['local_only']]);
        }
        $this->accounts->update($accountId, [
            'password_hash' => $this->hasher->hash($password),
            'password_changed_at' => $this->clock->now()->format('Y-m-d H:i:s.u'),
            'failed_login_count' => 0,
            'locked_until' => null,
        ]);
        $this->audit->record(new AuditEvent(
            'auth.platform_admin.password',
            'auth_accounts',
            TableKind::GLOBAL,
            $accountId,
            null,
            ['password_hash' => '[redacted]'],
            ['password_hash' => '[redacted]'],
        ));
    }

    /**
     * @return bool true when the current session was the deleted account
     */
    public function deletePlatformAdmin(string $accountId): bool
    {
        $identity = $this->session->requireIdentity();
        if (!$identity->isPlatformAdmin) {
            throw new AccessDeniedException('auth.login');
        }
        if ($identity->platformReadonly) {
            throw new AccessDeniedException('platform.readonly');
        }
        $account = $this->requirePlatformAdminAccount($accountId);
        $admins = $this->accounts->listPlatformAdmins();
        if (count($admins) < 2) {
            throw new ConflictException('Keep at least one platform administrator');
        }
        $targetReadonly = (int) ($account['platform_readonly'] ?? 0) === 1;
        $full = 0;
        foreach ($admins as $row) {
            if (empty($row['platform_readonly'])) {
                $full++;
            }
        }
        if (!$targetReadonly && $full < 2) {
            throw new ConflictException('Keep at least one platform administrator who can make changes');
        }
        $selfAccountId = $this->userIdentities->identityIdForUser($identity->id) ?? $identity->id;
        $isSelf = $selfAccountId === $accountId
            || $this->userIdentities->userIdForIdentity($accountId) === $identity->id;

        $this->tx->run(function () use ($accountId): void {
            $this->userIdentities->purgeForIdentity($accountId);
            $this->accounts->delete($accountId);
        });
        $this->audit->record(new AuditEvent(
            'auth.platform_admin.delete',
            'auth_accounts',
            TableKind::GLOBAL,
            $accountId,
            null,
            ['username' => (string) ($account['username'] ?? '')],
            null,
        ));
        if ($isSelf) {
            $this->session->clear();
            $this->csrf->rotate();

            return true;
        }

        return false;
    }

    /**
     * @return array<string, mixed>
     */
    private function requirePlatformAdminAccount(string $accountId): array
    {
        $account = $this->accounts->find($accountId);
        if ($account === null || (int) ($account['is_platform_admin'] ?? 0) !== 1) {
            throw new AccessDeniedException('auth.login');
        }

        return $account;
    }

    public function createAccount(
        string $username,
        ?string $email,
        string $password,
        ?string $tenantId = null,
        bool $enforceMinLength = true,
    ): string {
        $this->validator->assert(
            ['username' => $username, 'password' => $password],
            ['username' => ['required', 'string'], 'password' => ['required', 'string']],
        );
        if ($enforceMinLength && strlen($password) < 10) {
            throw new ValidationException(['password' => ['too_short']]);
        }
        if ($password === '') {
            throw new ValidationException(['password' => ['required']]);
        }
        if ($tenantId === null || $tenantId === '') {
            throw new ValidationException(['tenant_id' => ['required']]);
        }
        $username = strtolower(trim($username));
        $email = $email !== null ? strtolower(trim($email)) : null;
        if ($email === '') {
            $email = null;
        }
        $this->logins->assertTenantUsernameAvailable($tenantId, $username);
        $this->logins->assertEmailAvailable($email);
        $id = $this->accounts->createLocal($username, $email, $this->hasher->hash($password));
        try {
            $this->logins->bindTenantLogin($tenantId, $id, $username, $email);
        } catch (\Throwable $e) {
            $this->deleteAccount($id);
            throw $e;
        }

        return $id;
    }

    public function updateLogin(string $accountId, array $fields): void
    {
        $account = $this->accounts->find($accountId);
        if ($account === null) {
            throw new ValidationException(['username' => ['unknown']]);
        }
        $patch = [];
        $username = strtolower(trim((string) ($account['username'] ?? '')));
        $email = isset($account['email']) && is_string($account['email']) ? strtolower(trim($account['email'])) : null;
        if ($email === '') {
            $email = null;
        }
        if (array_key_exists('username', $fields)) {
            $username = strtolower(trim((string) $fields['username']));
            if ($username === '') {
                throw new ValidationException(['username' => ['required']]);
            }
            $patch['username'] = $username;
        }
        if (array_key_exists('email', $fields)) {
            $raw = $fields['email'];
            $email = is_string($raw) ? strtolower(trim($raw)) : '';
            if ($email === '') {
                $email = null;
                $patch['email'] = null;
            } else {
                if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                    throw new ValidationException(['email' => ['invalid']]);
                }
                $patch['email'] = $email;
            }
        }
        $this->logins->assertEmailAvailable($email, $accountId);
        $isPlatform = (int) ($account['is_platform_admin'] ?? 0) === 1;
        if ($isPlatform) {
            $this->logins->assertPlatformUsernameAvailable($username, $accountId);
        }
        $userId = $this->userIdentities->userIdForIdentity($accountId);
        $tenantIds = $userId !== null ? $this->tenantAccess->tenantIdsFor($userId) : [];
        foreach ($tenantIds as $tenantId) {
            $this->logins->assertTenantUsernameAvailable($tenantId, $username, $accountId);
        }
        if ($patch !== []) {
            $this->accounts->update($accountId, $patch);
        }
        foreach ($tenantIds as $tenantId) {
            $this->logins->bindTenantLogin($tenantId, $accountId, $username, $email);
        }
    }

    public function setPassword(string $accountId, string $password): void
    {
        if (strlen($password) < 10) {
            throw new ValidationException(['password' => ['too_short']]);
        }
        $account = $this->accounts->find($accountId);
        if ($account === null || (string) ($account['provider'] ?? LocalPasswordProvider::ID) !== LocalPasswordProvider::ID) {
            throw new ValidationException(['password' => ['local_only']]);
        }
        $this->accounts->update($accountId, [
            'password_hash' => $this->hasher->hash($password),
            'password_changed_at' => $this->clock->now()->format('Y-m-d H:i:s.u'),
        ]);
    }

    public function setAccountStatus(string $accountId, string $status): void
    {
        if (!in_array($status, ['active', 'disabled'], true)) {
            throw new ValidationException(['status' => ['invalid']]);
        }
        $this->accounts->update($accountId, ['status' => $status]);
    }

    public function deleteAccount(string $accountId): void
    {
        if ($accountId === '' || $this->accounts->find($accountId) === null) {
            return;
        }
        $this->logins->deleteForIdentity($accountId);
        $this->accounts->delete($accountId);
    }

    public function releaseTenantLogin(string $accountId, string $tenantId): void
    {
        if ($accountId === '' || $tenantId === '') {
            return;
        }
        $this->logins->unbindTenantLogin($tenantId, $accountId);
    }

    public function refreshIdentity(?string $tenantId): void
    {
        $current = $this->session->requireIdentity();
        $accountId = $this->userIdentities->identityIdForUser($current->id) ?? $current->id;
        $account = $this->accounts->find($accountId);
        if ($account === null) {
            throw new AuthenticationException('Authentication required');
        }
        $this->session->rebind($this->identityFromAccount($account, $tenantId));
    }

    /**
     * Establish a session for a known user without a password (portal handoff).
     * Caller must already have authorized the actor and validated the one-time ticket.
     * Sets MFA_OK - target MFA is not re-challenged for this assistive open.
     *
     * @return array{id: string, username: string, email: ?string, is_platform_admin: bool, permissions: list<string>}
     */
    public function establishAsUser(string $userId, string $tenantId, ?string $actorUserId = null): array
    {
        $accountId = $this->userIdentities->identityIdForUser($userId);
        if ($accountId === null || $accountId === '') {
            throw new AuthenticationException('Invalid credentials');
        }
        $account = $this->accounts->find($accountId);
        if ($account === null || (string) ($account['status'] ?? '') !== 'active') {
            throw new AuthenticationException('Invalid credentials');
        }
        if ($this->isLocked($account)) {
            throw new AuthenticationException('Invalid credentials');
        }
        if ((int) ($account['is_platform_admin'] ?? 0) === 1 || $this->userIdentities->isPlatformAdmin($userId)) {
            throw new AuthenticationException('Invalid credentials');
        }
        $memberships = $this->tenantAccess->tenantIdsFor($userId);
        if (!in_array($tenantId, $memberships, true)) {
            throw new AuthenticationException('Invalid credentials');
        }
        $this->tenantSelection->select($tenantId);
        $identity = $this->identityFromAccount($account, $tenantId);
        $this->session->establish($identity);
        $this->session->setMfaState(AuthSession::MFA_OK);
        $this->csrf->rotate();
        $this->logger->info('auth', 'portal.handoff', 'Portal opened for user via admin handoff', [
            'user_id' => $identity->id,
            'tenant_id' => $tenantId,
            'actor_user_id' => $actorUserId,
        ]);
        $this->audit->record(new AuditEvent(
            'portal.handoff',
            'auth_accounts',
            TableKind::GLOBAL,
            $identity->id,
            $tenantId,
            null,
            [
                'username' => $identity->username,
                'actor_user_id' => $actorUserId,
            ],
        ));

        return $identity->toArray();
    }

    public function identityForUser(string $userId, string $tenantId): Identity
    {
        $identityId = $this->userIdentities->identityIdForUser($userId);
        if ($identityId === null) {
            throw new AuthenticationException('Unknown identity');
        }
        $account = $this->accounts->find($identityId);
        if ($account === null) {
            throw new AuthenticationException('Unknown identity');
        }

        return $this->identityFromAccount($account, $tenantId);
    }

    /**
     * @param array<string, mixed> $account
     */
    private function identityFromAccount(array $account, ?string $tenantId): Identity
    {
        $userId = $this->userIdentities->userIdForIdentity((string) $account['id']);
        if ($userId === null) {
            $userId = $this->userIdentities->provisionUser(
                (string) $account['id'],
                (string) $account['username'],
                (int) $account['is_platform_admin'] === 1,
            );
        }
        $admin = $this->userIdentities->isPlatformAdmin($userId) || (int) $account['is_platform_admin'] === 1;
        $readonly = $admin && (int) ($account['platform_readonly'] ?? 0) === 1;
        $permissions = $this->permissionResolver->resolve($userId, $admin, $tenantId);
        if ($readonly) {
            $permissions = PlatformReadPermissions::only($permissions);
        }

        return new Identity(
            $userId,
            (string) $account['username'],
            isset($account['email']) && $account['email'] !== null && $account['email'] !== ''
                ? (string) $account['email']
                : null,
            $admin,
            $permissions,
            $readonly,
        );
    }

    /**
     * @param array<string, mixed> $account
     */
    private function isLocked(array $account): bool
    {
        $until = $account['locked_until'] ?? null;
        if (!is_string($until) || $until === '') {
            return false;
        }

        return $until > $this->clock->now()->format('Y-m-d H:i:s.u');
    }

    /**
     * @param array<string, mixed> $account
     */
    private function registerFailure(
        array $account,
        string $login,
        string $ip,
        ?string $userAgent,
        ?string $requestId,
    ): void {
        $count = (int) $account['failed_login_count'] + 1;
        $lockedUntil = null;
        if ($count >= $this->maxFailedLogins) {
            $lockedUntil = $this->clock->now()->modify('+' . $this->lockSeconds . ' seconds')->format('Y-m-d H:i:s.u');
        }
        $this->accounts->update((string) $account['id'], [
            'failed_login_count' => $count,
            'locked_until' => $lockedUntil,
        ]);
        $this->loginEvents->record((string) $account['id'], $login, $ip, $userAgent, $requestId, false);
        $this->intrusionBan->reportFailure($ip, 'web_login');
    }

    private function assertIpNotThrottled(string $ip): void
    {
        $since = $this->clock->now()->modify('-' . $this->ipWindowSeconds . ' seconds');
        if ($this->loginEvents->failedCountForIpSince($ip, $since) >= $this->ipMaxFailures) {
            $this->logger->warning('auth', 'login.failure', 'Too many attempts', [
                'reason' => 'ip_throttled',
                'ip' => $ip,
            ]);
            $this->intrusionBan->reportFailure($ip, 'web_login');
            $this->intrusionBan->banSource($ip, 'web_login', 24);
            throw new RateLimitedException('Too many attempts');
        }
    }

    private function auditLogin(string $action, mixed $accountId, string $login): void
    {
        $id = is_string($accountId) ? $accountId : 'unknown';
        $this->audit->record(new AuditEvent(
            $action,
            'auth_accounts',
            TableKind::GLOBAL,
            $id,
            null,
            null,
            ['login' => strtolower($login)],
        ));
    }

    private function hostTenantId(Request $request): ?string
    {
        $host = strtolower(trim($request->getHost()));
        if ($host === '' || $host === 'localhost' || filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return null;
        }

        return $this->tenants->idBySlugOrDomain($host);
    }
}
