<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Queuecommand\Http;

use CaptainPbx\CaptainCore\Security\CsrfTokenManager;
use CaptainPbx\Modules\Queuecommand\Service\QueueCommandService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

final class QueueCommandController
{
    public function __construct(
        private readonly QueueCommandService $service,
        private readonly CsrfTokenManager $csrf,
    ) {
    }

    #[Route('/api/v1/queue-command/board', methods: ['GET'], priority: 20)]
    public function board(): JsonResponse
    {
        return new JsonResponse($this->service->board());
    }

    #[Route('/api/v1/queue-command/wallboard', methods: ['GET'], priority: 20)]
    public function wallboard(): JsonResponse
    {
        return new JsonResponse($this->service->wallboard());
    }

    #[Route('/api/v1/queue-command/me', methods: ['GET'], priority: 20)]
    public function mine(): JsonResponse
    {
        return new JsonResponse($this->service->mine());
    }

    #[Route('/api/v1/queue-command/desk', methods: ['GET'], priority: 20)]
    public function desk(): JsonResponse
    {
        if (method_exists($this->service, 'desk')) {
            return new JsonResponse($this->service->desk());
        }

        return new JsonResponse($this->service->mine());
    }

    #[Route('/api/v1/queue-command/actions', methods: ['POST'], priority: 20)]
    public function act(Request $request): JsonResponse
    {
        $this->service->act($request->toArray());

        return new JsonResponse(['ok' => true, 'csrf' => $this->csrf->token()]);
    }

    #[Route('/api/v1/queue-command/coach', methods: ['POST'], priority: 20)]
    public function coach(Request $request): JsonResponse
    {
        $result = $this->service->coach($request->toArray());

        return new JsonResponse($result + ['csrf' => $this->csrf->token()], ($result['ok'] ?? false) ? 200 : 409);
    }
}
