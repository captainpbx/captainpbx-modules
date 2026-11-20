<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Paging\Http;

use CaptainPbx\Modules\Paging\Service\PagingService;
use CaptainPbx\CaptainCore\Security\CsrfTokenManager;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

final class PagingController
{
    public function __construct(
        private readonly PagingService $service,
        private readonly CsrfTokenManager $csrf,
    ) {
    }

    #[Route('/api/v1/paging', methods: ['GET'], priority: 20)]
    public function list(): JsonResponse
    {
        return new JsonResponse([
            'groups' => $this->service->list(),
            'extensions' => $this->service->extensionOptions(),
            'busy_modes' => PagingService::busyCatalog(),
            'alert_tokens' => PagingService::alertCatalog(),
        ]);
    }

    #[Route('/api/v1/paging', methods: ['POST'], priority: 20)]
    public function create(Request $request): JsonResponse
    {
        return new JsonResponse([
            'group' => $this->service->create($request->toArray()),
            'csrf' => $this->csrf->token(),
        ], 201);
    }

    #[Route('/api/v1/paging/{id}', methods: ['GET'], priority: 20)]
    public function get(string $id): JsonResponse
    {
        return new JsonResponse([
            'group' => $this->service->get($id),
        ]);
    }

    #[Route('/api/v1/paging/{id}', methods: ['PATCH', 'PUT'], priority: 20)]
    public function update(string $id, Request $request): JsonResponse
    {
        return new JsonResponse([
            'group' => $this->service->update($id, $request->toArray()),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/paging/{id}', methods: ['DELETE'], priority: 20)]
    public function delete(string $id): JsonResponse
    {
        $this->service->delete($id);

        return new JsonResponse(['ok' => true, 'csrf' => $this->csrf->token()]);
    }
}
