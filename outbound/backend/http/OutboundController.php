<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Outbound\Http;

use CaptainPbx\Modules\Outbound\Service\OutboundService;
use CaptainPbx\CaptainCore\Security\CsrfTokenManager;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

final class OutboundController
{
    public function __construct(private readonly OutboundService $routes, private readonly CsrfTokenManager $csrf)
    {
    }

    #[Route('/api/v1/outbound-routes', methods: ['GET'])]
    public function list(): JsonResponse
    {
        return new JsonResponse([
            'routes' => $this->routes->list(),
            'trunks' => $this->routes->trunkOptions(),
            'alert_variables' => $this->routes->alertVariables(),
        ]);
    }

    #[Route('/api/v1/outbound-routes/alert-preview', methods: ['POST'], priority: 10)]
    public function alertPreview(Request $request): JsonResponse
    {
        return new JsonResponse([
            'preview' => $this->routes->previewAlertEmail($request->toArray()),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/outbound-routes', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        return new JsonResponse(['route' => $this->routes->create($request->toArray()), 'csrf' => $this->csrf->token()], 201);
    }

    #[Route('/api/v1/outbound-routes/order', methods: ['PUT'], priority: 10)]
    public function order(Request $request): JsonResponse
    {
        $ids = $request->toArray()['ids'] ?? [];
        $this->routes->reorder(is_array($ids) ? array_values(array_map('strval', $ids)) : []);

        return new JsonResponse(['ok' => true, 'csrf' => $this->csrf->token()]);
    }

    #[Route('/api/v1/outbound-routes/{id}', methods: ['GET'])]
    public function get(string $id): JsonResponse
    {
        return new JsonResponse(['route' => $this->routes->get($id)]);
    }

    #[Route('/api/v1/outbound-routes/{id}', methods: ['PATCH'])]
    public function update(string $id, Request $request): JsonResponse
    {
        return new JsonResponse(['route' => $this->routes->update($id, $request->toArray()), 'csrf' => $this->csrf->token()]);
    }

    #[Route('/api/v1/outbound-routes/{id}', methods: ['DELETE'])]
    public function delete(string $id): JsonResponse
    {
        $this->routes->delete($id);

        return new JsonResponse(['ok' => true, 'csrf' => $this->csrf->token()]);
    }
}
