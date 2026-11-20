<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Devices\Http;

use CaptainPbx\CaptainCore\Security\CsrfTokenManager;
use CaptainPbx\Modules\Devices\Service\DeviceService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

final class DeviceController
{
    public function __construct(
        private readonly DeviceService $devices,
        private readonly CsrfTokenManager $csrf,
    ) {
    }

    #[Route('/api/v1/devices', name: 'captain_devices_list', methods: ['GET'])]
    public function list(): JsonResponse
    {
        return new JsonResponse(['devices' => $this->devices->list()]);
    }

    #[Route('/api/v1/devices', name: 'captain_devices_create', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        return new JsonResponse([
            'device' => $this->devices->create($request->toArray()),
            'csrf' => $this->csrf->token(),
        ], 201);
    }

    #[Route('/api/v1/devices/{id}', name: 'captain_devices_get', methods: ['GET'])]
    public function get(string $id): JsonResponse
    {
        return new JsonResponse(['device' => $this->devices->get($id)]);
    }

    #[Route('/api/v1/devices/{id}', name: 'captain_devices_delete', methods: ['DELETE'])]
    public function delete(string $id): JsonResponse
    {
        $this->devices->delete($id);

        return new JsonResponse(['ok' => true, 'csrf' => $this->csrf->token()]);
    }

    #[Route('/api/v1/devices/{id}/secret', name: 'captain_devices_rotate', methods: ['POST'])]
    public function rotate(string $id): JsonResponse
    {
        return new JsonResponse($this->devices->rotateSecret($id) + ['csrf' => $this->csrf->token()]);
    }
}
