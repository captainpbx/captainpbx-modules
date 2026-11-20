<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Sounds\Http;

use CaptainPbx\Modules\Sounds\Service\AnnouncementsService;
use CaptainPbx\CaptainCore\Security\CsrfTokenManager;
use CaptainPbx\CaptainCore\Telephony\PromptLookup;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

final class AnnouncementsController
{
    public function __construct(
        private readonly AnnouncementsService $service,
        private readonly PromptLookup $prompts,
        private readonly CurrentTenant $current,
        private readonly CsrfTokenManager $csrf,
    ) {
    }

    #[Route('/api/v1/announcements', methods: ['GET'], priority: 10)]
    public function list(): JsonResponse
    {
        $ctx = $this->current->requireTenant();

        return new JsonResponse([
            'announcements' => $this->service->list(),
            'prompts' => $this->prompts->listReady($ctx),
        ]);
    }

    #[Route('/api/v1/announcements', methods: ['POST'], priority: 10)]
    public function create(Request $request): JsonResponse
    {
        return new JsonResponse([
            'announcement' => $this->service->create($request->toArray()),
            'csrf' => $this->csrf->token(),
        ], 201);
    }

    #[Route('/api/v1/announcements/{id}', methods: ['PATCH'])]
    public function update(string $id, Request $request): JsonResponse
    {
        return new JsonResponse([
            'announcement' => $this->service->update($id, $request->toArray()),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/announcements/{id}', methods: ['DELETE'])]
    public function delete(string $id): JsonResponse
    {
        $this->service->delete($id);

        return new JsonResponse(['ok' => true, 'csrf' => $this->csrf->token()]);
    }
}
