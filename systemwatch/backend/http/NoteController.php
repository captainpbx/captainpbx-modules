<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\SystemWatch\Http;

use CaptainPbx\Modules\SystemWatch\Service\NoteService;
use CaptainPbx\CaptainCore\Security\CsrfTokenManager;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

final class NoteController
{
    public function __construct(
        private readonly NoteService $notes,
        private readonly CsrfTokenManager $csrf,
    ) {
    }

    #[Route('/api/v1/systemwatch/notes', name: 'captain_systemwatch_notes_list', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        $q = $request->query->get('q');
        $bag = $this->notes->list(is_string($q) ? $q : null);

        return new JsonResponse($bag);
    }

    #[Route('/api/v1/systemwatch/notes', name: 'captain_systemwatch_notes_create', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        return new JsonResponse([
            'note' => $this->notes->create($request->toArray()),
            'csrf' => $this->csrf->token(),
        ], 201);
    }

    #[Route('/api/v1/systemwatch/notes/{id}', name: 'captain_systemwatch_notes_update', methods: ['PATCH'])]
    public function update(string $id, Request $request): JsonResponse
    {
        return new JsonResponse([
            'note' => $this->notes->update($id, $request->toArray()),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/systemwatch/notes/{id}', name: 'captain_systemwatch_notes_delete', methods: ['DELETE'])]
    public function delete(string $id): JsonResponse
    {
        $this->notes->delete($id);

        return new JsonResponse(['ok' => true, 'csrf' => $this->csrf->token()]);
    }
}
