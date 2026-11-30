<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Portal\Service;

use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\AuthenticationException;
use CaptainPbx\CaptainCore\Security\IdentityRefresher;
use CaptainPbx\CaptainCore\Security\PasswordAuthenticator;
use CaptainPbx\CaptainCore\Security\UserExtensionScope;
use CaptainPbx\CaptainCore\Security\UserSessionGate;
use CaptainPbx\CaptainCore\Tenancy\TenantAccessList;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;
use CaptainPbx\CaptainCore\Tenancy\TenantSelection;
use Symfony\Component\HttpFoundation\Request;

final class PortalLoginService
{
    public function __construct(
        private readonly PasswordAuthenticator $passwords,
        private readonly UserExtensionScope $extensions,
        private readonly TenantLookup $tenants,
        private readonly TenantAccessList $access,
        private readonly TenantSelection $selection,
        private readonly IdentityRefresher $identities,
        private readonly AuthSession $session,
        private readonly UserSessionGate $auth,
    ) {
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{id: string, username: string, email: ?string, is_platform_admin: bool, permissions: list<string>}
     */
    public function login(Request $request, array $payload): array
    {
        $password = (string) ($payload['password'] ?? '');
        $loginRaw = trim((string) ($payload['login'] ?? ''));
        $extension = trim((string) ($payload['extension'] ?? ''));
        $tenantHint = strtolower(trim((string) ($payload['tenant'] ?? '')));
        $hostPin = $this->hostTenantId($request);

        if ($password === '') {
            throw new ValidationException(['password' => ['required']]);
        }

        $resolvedTenant = $hostPin;
        if ($tenantHint !== '') {
            $fromHint = $this->tenants->idBySlugOrDomain($tenantHint);
            if ($fromHint === null) {
                throw new AuthenticationException('Invalid credentials');
            }
            if ($hostPin !== null && $hostPin !== $fromHint) {
                throw new AuthenticationException('Invalid credentials');
            }
            $resolvedTenant = $fromHint;
        }

        [$accountLogin, $fromTenant] = $this->resolveLogin($loginRaw, $extension, $resolvedTenant);
        if ($fromTenant !== null) {
            $resolvedTenant = $fromTenant;
        }

        $user = $this->passwords->login($request, $accountLogin, $password);
        if (!empty($user['is_platform_admin'])) {
            $this->passwords->logout();
            throw new AuthenticationException('Invalid credentials');
        }
        $userId = (string) $user['id'];
        $memberships = $this->access->tenantIdsFor($userId);
        if ($memberships === []) {
            $this->passwords->logout();
            throw new AuthenticationException('Invalid credentials');
        }
        if ($resolvedTenant !== null && !in_array($resolvedTenant, $memberships, true)) {
            $this->passwords->logout();
            throw new AuthenticationException('Invalid credentials');
        }
        $select = $resolvedTenant ?? $memberships[0];
        $this->selection->select($select);
        $this->identities->refreshIdentity($select);
        $this->auth->reapplyMfaGate($request);

        return $this->session->requireIdentity()->toArray();
    }

    /**
     * @return array{0: string, 1: ?string}
     */
    private function resolveLogin(string $loginRaw, string $extension, ?string $resolvedTenant): array
    {
        if ($extension !== '') {
            if ($resolvedTenant === null) {
                throw new ValidationException(['tenant' => ['required']]);
            }
            $owner = $this->extensions->resolveOwnerLogin($resolvedTenant, $extension);
            if ($owner === null) {
                throw new AuthenticationException('Invalid credentials');
            }

            return [$this->qualify($owner['login'], $resolvedTenant), $resolvedTenant];
        }
        if (str_contains($loginRaw, '@')) {
            [$left, $right] = explode('@', $loginRaw, 2);
            $left = trim($left);
            $right = strtolower(trim($right));
            $rhsTenant = $this->tenants->idBySlugOrDomain($right);
            if ($rhsTenant !== null) {
                if ($resolvedTenant !== null && $resolvedTenant !== $rhsTenant) {
                    throw new AuthenticationException('Invalid credentials');
                }
                $owner = $this->extensions->resolveOwnerLogin($rhsTenant, $left);
                if ($owner === null) {
                    if (preg_match('/^[0-9]{2,8}$/', $left) === 1) {
                        throw new AuthenticationException('Invalid credentials');
                    }

                    return [$this->qualify($left, $rhsTenant), $rhsTenant];
                }

                return [$this->qualify($owner['login'], $rhsTenant), $rhsTenant];
            }

            return [$loginRaw, $resolvedTenant];
        }
        if ($loginRaw !== '' && preg_match('/^[0-9]{2,8}$/', $loginRaw) === 1) {
            if ($resolvedTenant === null) {
                throw new ValidationException(['tenant' => ['required']]);
            }
            $owner = $this->extensions->resolveOwnerLogin($resolvedTenant, $loginRaw);
            if ($owner === null) {
                throw new AuthenticationException('Invalid credentials');
            }

            return [$this->qualify($owner['login'], $resolvedTenant), $resolvedTenant];
        }
        if ($loginRaw !== '') {
            return [$loginRaw, $resolvedTenant];
        }

        throw new ValidationException(['login' => ['required']]);
    }

    private function qualify(string $login, string $tenantId): string
    {
        if ($login === '' || str_contains($login, '@')) {
            return $login;
        }
        $slug = $this->tenants->slug($tenantId);
        if ($slug === null || $slug === '') {
            return $login;
        }

        return $login . '@' . strtolower($slug);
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
