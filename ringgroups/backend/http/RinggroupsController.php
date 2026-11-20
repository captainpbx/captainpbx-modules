<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Ringgroups\Http;

use CaptainPbx\Modules\Ringgroups\Service\RinggroupsService;
use CaptainPbx\CaptainCore\Security\CsrfTokenManager;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

final class RinggroupsController
{
    public function __construct(
        private readonly RinggroupsService $service,
        private readonly CsrfTokenManager $csrf,
    ) {
    }

    #[Route('/api/v1/ringgroups', methods: ['GET'], priority: 20)]
    public function list(): JsonResponse
    {
        return new JsonResponse([
            'ringgroups' => $this->service->list(),
            'extensions' => $this->service->extensionOptions(),
            'strategies' => RinggroupsService::strategyCatalog(),
            'recording_modes' => RinggroupsService::recordingCatalog(),
            'moh_classes' => $this->service->mohOptions(),
            'prompts' => $this->service->promptOptions(),
        ]);
    }

    #[Route('/api/v1/ringgroups', methods: ['POST'], priority: 20)]
    public function create(Request $request): JsonResponse
    {
        return new JsonResponse([
            'ringgroup' => $this->service->create($request->toArray()),
            'csrf' => $this->csrf->token(),
        ], 201);
    }

    #[Route('/api/v1/ringgroups/{id}', methods: ['GET'], priority: 20)]
    public function get(string $id): JsonResponse
    {
        return new JsonResponse([
            'ringgroup' => $this->service->get($id),
        ]);
    }

    #[Route('/api/v1/ringgroups/{id}', methods: ['PATCH', 'PUT'], priority: 20)]
    public function update(string $id, Request $request): JsonResponse
    {
        return new JsonResponse([
            'ringgroup' => $this->service->update($id, $request->toArray()),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/ringgroups/{id}', methods: ['DELETE'], priority: 20)]
    public function delete(string $id): JsonResponse
    {
        $this->service->delete($id);

        return new JsonResponse(['ok' => true, 'csrf' => $this->csrf->token()]);
    }
}
