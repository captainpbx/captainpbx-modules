<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Auth\Http;

use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Http\SessionSurface;
use CaptainPbx\CaptainCore\Security\AccessDeniedException;
use CaptainPbx\CaptainCore\Security\Authorizer;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\CsrfTokenManager;
use CaptainPbx\CaptainCore\Security\Identity;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;
use CaptainPbx\Modules\Auth\Service\MfaRosterService;
use CaptainPbx\Modules\Auth\Service\MfaService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

final class MfaController
{
    public function __construct(
        private readonly MfaService $mfa,
        private readonly MfaRosterService $roster,
        private readonly AuthSession $session,
        private readonly Authorizer $authorizer,
        private readonly CurrentTenant $current,
        private readonly TenantLookup $tenants,
        private readonly CsrfTokenManager $csrf,
    ) {
    }

    #[Route('/api/v1/auth/mfa/status', name: 'captain_auth_mfa_status', methods: ['GET'])]
    public function status(): JsonResponse
    {
        $identity = $this->session->requireIdentity();
        $accountId = $this->mfa->accountIdForSessionUser($identity->id);
        $status = $this->mfa->status($accountId);

        return new JsonResponse([
            'enabled' => $status['enabled'],
            'last_mfa_login_at' => $status['last_mfa_login_at'],
            'mfa_state' => $this->session->mfaState(),
        ]);
    }

    #[Route('/api/v1/auth/mfa/tenant', name: 'captain_auth_mfa_tenant_get', methods: ['GET'])]
    public function tenantGet(Request $request): JsonResponse
    {
        $this->requireMfaAdmin('auth.mfa.read');
        $tenantId = $this->resolvePolicyTenantId($request->query->get('tenant_id'));
        $policy = $tenantId !== null
            ? $this->mfa->policyForTenant($tenantId)
            : ['mode' => 'off', 'surfaces' => 'portal'];
        $list = $this->roster->listUsers($tenantId);

        return new JsonResponse([
            'tenant_id' => $tenantId,
            'mode' => $policy['mode'],
            'surfaces' => $policy['surfaces'],
            'kpis' => $list['kpis'],
            'tenants' => $this->tenantOptions(),
        ]);
    }

    #[Route('/api/v1/auth/mfa/tenant', name: 'captain_auth_mfa_tenant_put', methods: ['PUT'])]
    public function tenantPut(Request $request): JsonResponse
    {
        $identity = $this->requireMfaAdmin('auth.mfa.write');
        $payload = $request->toArray();
        $tenantId = $this->resolvePolicyTenantId($payload['tenant_id'] ?? null);
        if ($tenantId === null) {
            throw new ValidationException(['tenant_id' => ['required']]);
        }
        $this->mfa->savePolicy(
            $tenantId,
            (string) ($payload['mode'] ?? 'off'),
            (string) ($payload['surfaces'] ?? 'portal'),
            $identity->id,
        );
        $policy = $this->mfa->policyForTenant($tenantId);
        $list = $this->roster->listUsers($tenantId);

        return new JsonResponse([
            'tenant_id' => $tenantId,
            'mode' => $policy['mode'],
            'surfaces' => $policy['surfaces'],
            'kpis' => $list['kpis'],
            'tenants' => $this->tenantOptions(),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/auth/mfa/users', name: 'captain_auth_mfa_users', methods: ['GET'])]
    public function users(Request $request): JsonResponse
    {
        $this->requireMfaAdmin('auth.mfa.read');
        $raw = $request->query->get('tenant_id');
        $filter = is_string($raw) ? trim($raw) : '';
        $list = $filter !== ''
            ? $this->roster->listUsers($filter)
            : $this->roster->listUsers(null, true);

        return new JsonResponse($list);
    }

    #[Route('/api/v1/auth/mfa/users/{userId}/reset', name: 'captain_auth_mfa_users_reset', methods: ['POST'])]
    public function resetUser(string $userId): JsonResponse
    {
        $this->requireMfaAdmin('auth.mfa.write');
        $this->roster->resetForUser($userId);

        return new JsonResponse(['ok' => true, 'csrf' => $this->csrf->token()]);
    }

    #[Route('/api/v1/auth/mfa/enroll/start', name: 'captain_auth_mfa_enroll_start', methods: ['POST'])]
    public function enrollStart(Request $request): JsonResponse
    {
        $identity = $this->session->requireIdentity();
        $accountId = $this->mfa->accountIdForSessionUser($identity->id);
        $started = $this->mfa->startEnroll($accountId, $identity->username, SessionSurface::fromRequest($request));

        return new JsonResponse([
            'otpauth_uri' => $started['otpauth_uri'],
            'secret' => $started['secret'],
            'qr_svg' => $started['qr_svg'],
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/auth/mfa/enroll/confirm', name: 'captain_auth_mfa_enroll_confirm', methods: ['POST'])]
    public function enrollConfirm(Request $request): JsonResponse
    {
        $identity = $this->session->requireIdentity();
        $accountId = $this->mfa->accountIdForSessionUser($identity->id);
        $payload = $request->toArray();
        $codes = $this->mfa->confirmEnroll($accountId, (string) ($payload['code'] ?? ''), SessionSurface::fromRequest($request));

        return new JsonResponse([
            'ok' => true,
            'backup_codes' => $codes,
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/auth/mfa/verify', name: 'captain_auth_mfa_verify', methods: ['POST'])]
    public function verify(Request $request): JsonResponse
    {
        $identity = $this->session->requireIdentity();
        $accountId = $this->mfa->accountIdForSessionUser($identity->id);
        $payload = $request->toArray();
        $this->mfa->verify($accountId, (string) ($payload['code'] ?? ''));

        return new JsonResponse([
            'ok' => true,
            'mfa' => [
                'state' => $this->session->mfaState(),
                'enabled' => true,
            ],
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/auth/mfa/backup-codes/regenerate', name: 'captain_auth_mfa_backup_regenerate', methods: ['POST'])]
    public function regenerateBackupCodes(Request $request): JsonResponse
    {
        $identity = $this->session->requireIdentity();
        $accountId = $this->mfa->accountIdForSessionUser($identity->id);
        $payload = $request->toArray();
        $codes = $this->mfa->regenerateBackupCodes($accountId, (string) ($payload['code'] ?? ''));

        return new JsonResponse([
            'backup_codes' => $codes,
            'csrf' => $this->csrf->token(),
        ]);
    }

    private function requireMfaAdmin(string $permission): Identity
    {
        $identity = $this->session->requireIdentity();
        $this->authorizer->authorize($identity, $permission);
        if (!$identity->isPlatformAdmin) {
            throw new AccessDeniedException($permission);
        }

        return $identity;
    }

    private function resolvePolicyTenantId(mixed $requested): ?string
    {
        $id = is_string($requested) ? trim($requested) : '';
        if ($id !== '') {
            if (!$this->tenants->exists($id)) {
                throw new ValidationException(['tenant_id' => ['unknown']]);
            }

            return $id;
        }
        if ($this->current->context()->isTenant()) {
            return $this->current->requireTenant()->tenantId();
        }
        $active = $this->tenants->activeTenants();
        if ($active === []) {
            return null;
        }

        return (string) $active[0]['id'];
    }

    /**
     * @return list<array{id: string, slug: string, name: string}>
     */
    private function tenantOptions(): array
    {
        $out = [];
        foreach ($this->tenants->activeTenants() as $tenant) {
            $id = (string) $tenant['id'];
            $out[] = [
                'id' => $id,
                'slug' => (string) ($tenant['slug'] ?? $id),
                'name' => $this->tenants->name($id) ?? (string) ($tenant['slug'] ?? $id),
            ];
        }

        return $out;
    }
}
