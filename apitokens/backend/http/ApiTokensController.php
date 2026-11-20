<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\ApiTokens\Http;

use CaptainPbx\Modules\ApiTokens\Service\ApiTokenService;
use CaptainPbx\CaptainCore\Security\CsrfTokenManager;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

final class ApiTokensController
{
    public function __construct(
        private readonly ApiTokenService $service,
        private readonly CsrfTokenManager $csrf,
    ) {
    }

    #[Route('/api/v1/api-tokens/access-catalog', methods: ['GET'], priority: 20)]
    public function catalog(): JsonResponse
    {
        return new JsonResponse(['resources' => $this->service->accessCatalog()]);
    }

    #[Route('/api/v1/api-tokens', methods: ['GET'], priority: 10)]
    public function list(): JsonResponse
    {
        return new JsonResponse(['tokens' => $this->service->list()]);
    }

    #[Route('/api/v1/api-tokens', methods: ['POST'], priority: 10)]
    public function create(Request $request): JsonResponse
    {
        $created = $this->service->create($request->toArray());

        return new JsonResponse([
            ...$created,
            'csrf' => $this->csrf->token(),
        ], 201);
    }

    #[Route('/api/v1/api-tokens/{id}', methods: ['PATCH'])]
    public function update(string $id, Request $request): JsonResponse
    {
        return new JsonResponse([
            'token' => $this->service->update($id, $request->toArray()),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/api-tokens/{id}', methods: ['DELETE'])]
    public function revoke(string $id): JsonResponse
    {
        $this->service->revoke($id);

        return new JsonResponse(['ok' => true, 'csrf' => $this->csrf->token()]);
    }
}
