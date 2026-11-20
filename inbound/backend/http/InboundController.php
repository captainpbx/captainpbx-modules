<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Inbound\Http;

use CaptainPbx\Modules\Inbound\Service\InboundService;
use CaptainPbx\CaptainCore\Security\CsrfTokenManager;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

final class InboundController
{
    public function __construct(private readonly InboundService $routes, private readonly CsrfTokenManager $csrf) {}
    #[Route('/api/v1/inbound-routes', methods: ['GET'])]
    public function list(): JsonResponse { return new JsonResponse(['routes' => $this->routes->list()]); }
    #[Route('/api/v1/inbound-routes', methods: ['POST'])]
    public function create(Request $request): JsonResponse { return new JsonResponse(['route' => $this->routes->create($request->toArray()), 'csrf' => $this->csrf->token()], 201); }
    #[Route('/api/v1/inbound-routes/{id}', methods: ['GET'])]
    public function get(string $id): JsonResponse { return new JsonResponse(['route' => $this->routes->get($id)]); }
    #[Route('/api/v1/inbound-routes/{id}', methods: ['PATCH'])]
    public function update(string $id, Request $request): JsonResponse { return new JsonResponse(['route' => $this->routes->update($id, $request->toArray()), 'csrf' => $this->csrf->token()]); }
    #[Route('/api/v1/inbound-routes/{id}', methods: ['DELETE'])]
    public function delete(string $id): JsonResponse { $this->routes->delete($id); return new JsonResponse(['ok' => true, 'csrf' => $this->csrf->token()]); }
}
