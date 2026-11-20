<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Directory\Http;

use CaptainPbx\Modules\Directory\Service\PresenceService;
use CaptainPbx\CaptainCore\Security\CsrfTokenManager;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

final class PresenceController
{
    public function __construct(
        private readonly PresenceService $presence,
        private readonly CsrfTokenManager $csrf,
    ) {
    }

    #[Route('/api/v1/directory/presence/me', name: 'captain_directory_presence_me', methods: ['GET'])]
    public function me(): JsonResponse
    {
        return new JsonResponse(['presence' => $this->presence->me()]);
    }

    #[Route('/api/v1/directory/presence/me', name: 'captain_directory_presence_set', methods: ['PUT'])]
    public function setMine(Request $request): JsonResponse
    {
        return new JsonResponse([
            'presence' => $this->presence->setMine($request->toArray()),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/directory/presence', name: 'captain_directory_presence_batch', methods: ['GET'])]
    public function batch(Request $request): JsonResponse
    {
        $raw = (string) $request->query->get('extension_ids', '');
        $ids = array_values(array_filter(array_map('trim', explode(',', $raw))));

        return new JsonResponse(['items' => $this->presence->batch($ids)]);
    }

    #[Route('/api/v1/portal/events/ticket', name: 'captain_portal_events_ticket', methods: ['POST'])]
    public function ticket(): JsonResponse
    {
        return new JsonResponse([
            ...$this->presence->issueTicket(),
            'csrf' => $this->csrf->token(),
        ]);
    }
}
