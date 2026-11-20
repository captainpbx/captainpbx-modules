<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Queues\Http;

use CaptainPbx\Modules\Queues\Service\QueueService;
use CaptainPbx\CaptainCore\Security\CsrfTokenManager;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

final class QueuesController
{
    public function __construct(
        private readonly QueueService $service,
        private readonly CsrfTokenManager $csrf,
    ) {
    }

    #[Route('/api/v1/queues', methods: ['GET'], priority: 20)]
    public function list(): JsonResponse
    {
        return new JsonResponse([
            'queues' => $this->service->list(),
            'strategies' => QueueService::strategyCatalog(),
            'empty_modes' => QueueService::emptyModeCatalog(),
            'recording_modes' => QueueService::recordingCatalog(),
            'autopause_modes' => QueueService::autopauseCatalog(),
            'hold_announce' => QueueService::holdAnnounceCatalog(),
            'position_announce' => QueueService::positionAnnounceCatalog(),
            'extensions' => $this->service->extensionOptions(),
            'moh_classes' => $this->service->mohOptions(),
            'prompts' => $this->service->promptOptions(),
            'pause_reasons' => $this->service->pauseReasons(),
            'supervisor_seats' => $this->service->supervisorSeats(),
        ]);
    }

    #[Route('/api/v1/queues', methods: ['POST'], priority: 20)]
    public function create(Request $request): JsonResponse
    {
        return new JsonResponse([
            'queue' => $this->service->create($request->toArray()),
            'csrf' => $this->csrf->token(),
        ], 201);
    }

    #[Route('/api/v1/queues/{id}', methods: ['GET'], priority: 20)]
    public function get(string $id): JsonResponse
    {
        return new JsonResponse(['queue' => $this->service->get($id)]);
    }

    #[Route('/api/v1/queues/{id}', methods: ['PATCH', 'PUT'], priority: 20)]
    public function update(string $id, Request $request): JsonResponse
    {
        return new JsonResponse([
            'queue' => $this->service->update($id, $request->toArray()),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/queues/{id}', methods: ['DELETE'], priority: 20)]
    public function delete(string $id): JsonResponse
    {
        $this->service->delete($id);

        return new JsonResponse(['ok' => true, 'csrf' => $this->csrf->token()]);
    }
}
