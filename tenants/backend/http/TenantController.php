<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Tenants\Http;

use CaptainPbx\CaptainCore\Http\NavBuilder;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\CsrfTokenManager;
use CaptainPbx\Modules\Tenants\Service\TenantService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

final class TenantController
{
    public function __construct(
        private readonly TenantService $tenants,
        private readonly CsrfTokenManager $csrf,
        private readonly NavBuilder $nav,
        private readonly AuthSession $session,
    ) {
    }

    #[Route('/api/v1/tenants', name: 'captain_tenants_list', methods: ['GET'])]
    public function list(): JsonResponse
    {
        return new JsonResponse(['tenants' => $this->tenants->list()]);
    }

    #[Route('/api/v1/tenants', name: 'captain_tenants_create', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        $tenant = $this->tenants->create($request->toArray());

        return new JsonResponse(['tenant' => $tenant, 'csrf' => $this->csrf->token()], 201);
    }

    #[Route('/api/v1/tenants/context', name: 'captain_tenants_context', methods: ['GET'])]
    public function context(): JsonResponse
    {
        return new JsonResponse($this->tenants->contextPayload());
    }

    #[Route('/api/v1/tenants/select', name: 'captain_tenants_select', methods: ['POST'])]
    public function select(Request $request): JsonResponse
    {
        $payload = $request->toArray();
        $id = $payload['tenant_id'] ?? null;
        $context = $this->tenants->select(is_string($id) ? $id : null);
        $view = (string) ($context['scope'] ?? 'system');
        $nav = $this->nav->build($this->session->requireIdentity(), $view);

        return new JsonResponse($context + [
            'nav' => $nav,
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/tenants/{id}', name: 'captain_tenants_get', methods: ['GET'])]
    public function get(string $id): JsonResponse
    {
        return new JsonResponse(['tenant' => $this->tenants->get($id)]);
    }

    #[Route('/api/v1/tenants/{id}', name: 'captain_tenants_update', methods: ['PATCH'])]
    public function update(string $id, Request $request): JsonResponse
    {
        $tenant = $this->tenants->update($id, $request->toArray());

        return new JsonResponse(['tenant' => $tenant, 'csrf' => $this->csrf->token()]);
    }

    #[Route('/api/v1/tenants/{id}', name: 'captain_tenants_delete', methods: ['DELETE'])]
    public function delete(string $id): JsonResponse
    {
        $this->tenants->delete($id);

        return new JsonResponse(['ok' => true, 'csrf' => $this->csrf->token()]);
    }

    #[Route('/api/v1/tenants/{id}/disable', name: 'captain_tenants_disable', methods: ['POST'])]
    public function disable(string $id): JsonResponse
    {
        return new JsonResponse([
            'tenant' => $this->tenants->setStatus($id, 'disabled'),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/tenants/{id}/enable', name: 'captain_tenants_enable', methods: ['POST'])]
    public function enable(string $id): JsonResponse
    {
        return new JsonResponse([
            'tenant' => $this->tenants->setStatus($id, 'active'),
            'csrf' => $this->csrf->token(),
        ]);
    }
}
