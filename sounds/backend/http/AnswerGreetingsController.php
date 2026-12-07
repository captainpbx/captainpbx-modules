<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Sounds\Http;

use CaptainPbx\Modules\Sounds\Service\AnswerGreetingService;
use CaptainPbx\CaptainCore\Security\CsrfTokenManager;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

final class AnswerGreetingsController
{
    public function __construct(
        private readonly AnswerGreetingService $service,
        private readonly CsrfTokenManager $csrf,
    ) {
    }

    #[Route('/api/v1/answer-greetings', methods: ['GET'], priority: 10)]
    public function list(): JsonResponse
    {
        return new JsonResponse([
            'greetings' => $this->service->list(),
            'teams' => $this->service->teams(),
        ]);
    }

    #[Route('/api/v1/answer-greetings', methods: ['POST'], priority: 10)]
    public function create(Request $request): JsonResponse
    {
        return new JsonResponse([
            'greeting' => $this->service->create($request->toArray()),
            'csrf' => $this->csrf->token(),
        ], 201);
    }

    #[Route('/api/v1/answer-greetings/order', methods: ['PUT'], priority: 20)]
    public function order(Request $request): JsonResponse
    {
        $ids = $request->toArray()['ids'] ?? [];
        $this->service->reorder(is_array($ids) ? $ids : []);

        return new JsonResponse(['ok' => true, 'csrf' => $this->csrf->token()]);
    }

    #[Route('/api/v1/answer-greetings/{id}', methods: ['GET'])]
    public function get(string $id): JsonResponse
    {
        return new JsonResponse(['greeting' => $this->service->get($id)]);
    }

    #[Route('/api/v1/answer-greetings/{id}', methods: ['PATCH'])]
    public function update(string $id, Request $request): JsonResponse
    {
        return new JsonResponse([
            'greeting' => $this->service->update($id, $request->toArray()),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/answer-greetings/{id}', methods: ['DELETE'])]
    public function delete(string $id): JsonResponse
    {
        $this->service->delete($id);

        return new JsonResponse(['ok' => true, 'csrf' => $this->csrf->token()]);
    }
}
