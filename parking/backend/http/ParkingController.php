<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Parking\Http;

use CaptainPbx\Modules\Parking\Service\ParkingService;
use CaptainPbx\CaptainCore\Security\CsrfTokenManager;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

final class ParkingController
{
    public function __construct(
        private readonly ParkingService $service,
        private readonly CsrfTokenManager $csrf,
    ) {
    }

    #[Route('/api/v1/parking', methods: ['GET'], priority: 20)]
    public function list(): JsonResponse
    {
        return new JsonResponse([
            'lots' => $this->service->list(),
            'moh_classes' => $this->service->mohOptions(),
        ]);
    }

    #[Route('/api/v1/parking/occupied', methods: ['GET'], priority: 30)]
    public function occupied(): JsonResponse
    {
        $live = $this->service->occupied();

        return new JsonResponse($live);
    }

    #[Route('/api/v1/portal/parked-calls', methods: ['GET'], priority: 20)]
    public function portalOccupied(): JsonResponse
    {
        $live = $this->service->occupied();

        return new JsonResponse($live);
    }

    #[Route('/api/v1/parking', methods: ['POST'], priority: 20)]
    public function create(Request $request): JsonResponse
    {
        return new JsonResponse([
            'lot' => $this->service->create($request->toArray()),
            'csrf' => $this->csrf->token(),
        ], 201);
    }

    #[Route('/api/v1/parking/{id}', methods: ['GET'], priority: 20)]
    public function get(string $id): JsonResponse
    {
        return new JsonResponse([
            'lot' => $this->service->get($id),
        ]);
    }

    #[Route('/api/v1/parking/{id}', methods: ['PATCH', 'PUT'], priority: 20)]
    public function update(string $id, Request $request): JsonResponse
    {
        return new JsonResponse([
            'lot' => $this->service->update($id, $request->toArray()),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/parking/{id}', methods: ['DELETE'], priority: 20)]
    public function delete(string $id): JsonResponse
    {
        $this->service->delete($id);

        return new JsonResponse(['ok' => true, 'csrf' => $this->csrf->token()]);
    }
}
