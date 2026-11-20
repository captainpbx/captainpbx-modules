<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Trunks\Http;

use CaptainPbx\Modules\Trunks\Service\TrunkService;
use CaptainPbx\CaptainCore\Security\CsrfTokenManager;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

final class TrunkController
{
    public function __construct(private readonly TrunkService $trunks, private readonly CsrfTokenManager $csrf)
    {
    }

    #[Route('/api/v1/trunks', methods: ['GET'])]
    public function list(): JsonResponse { return new JsonResponse(['trunks' => $this->trunks->list()]); }

    #[Route('/api/v1/trunks', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        return new JsonResponse(['trunk' => $this->trunks->create($request->toArray()), 'csrf' => $this->csrf->token()], 201);
    }

    #[Route('/api/v1/trunks/{id}', methods: ['GET'])]
    public function get(string $id, Request $request): JsonResponse
    {
        return new JsonResponse(['trunk' => $this->trunks->get($id, $request->query->getBoolean('reveal'))]);
    }

    #[Route('/api/v1/trunks/{id}', methods: ['PATCH'])]
    public function update(string $id, Request $request): JsonResponse
    {
        return new JsonResponse(['trunk' => $this->trunks->update($id, $request->toArray()), 'csrf' => $this->csrf->token()]);
    }

    #[Route('/api/v1/trunks/{id}', methods: ['DELETE'])]
    public function delete(string $id): JsonResponse
    {
        $this->trunks->delete($id);
        return new JsonResponse(['ok' => true, 'csrf' => $this->csrf->token()]);
    }

    #[Route('/api/v1/trunks/{id}/secret', methods: ['PUT'])]
    public function secret(string $id, Request $request): JsonResponse
    {
        return new JsonResponse($this->trunks->setSecret($id, (string) ($request->toArray()['secret'] ?? '')) + ['csrf' => $this->csrf->token()]);
    }

    #[Route('/api/v1/trunks/{id}/secret', methods: ['POST'])]
    public function rotate(string $id): JsonResponse
    {
        return new JsonResponse($this->trunks->rotateSecret($id) + ['csrf' => $this->csrf->token()]);
    }
}
