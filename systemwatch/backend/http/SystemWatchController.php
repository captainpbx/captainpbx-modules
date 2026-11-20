<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\SystemWatch\Http;

use CaptainPbx\Modules\SystemWatch\Service\SystemWatchService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

final class SystemWatchController
{
    public function __construct(
        private readonly SystemWatchService $systemWatch,
    ) {
    }

    #[Route('/api/v1/systemwatch', name: 'captain_systemwatch', methods: ['GET'])]
    public function snapshot(): JsonResponse
    {
        return new JsonResponse(['systemwatch' => $this->systemWatch->snapshot()]);
    }

    #[Route('/api/v1/systemwatch/widgets', name: 'captain_systemwatch_widgets', methods: ['GET'], priority: 10)]
    public function catalog(): JsonResponse
    {
        return new JsonResponse($this->systemWatch->catalog());
    }

    #[Route('/api/v1/systemwatch/widgets/{id}', name: 'captain_systemwatch_widget', methods: ['GET'], requirements: ['id' => '[a-z][a-z0-9_]*'], priority: 10)]
    public function widget(string $id): JsonResponse
    {
        return new JsonResponse(['widget' => $this->systemWatch->widget($id)]);
    }

    #[Route('/api/v1/systemwatch/refresh', name: 'captain_systemwatch_refresh', methods: ['POST'])]
    public function refresh(): JsonResponse
    {
        return new JsonResponse([
            'systemwatch' => $this->systemWatch->snapshot(),
            'refreshed' => true,
        ]);
    }
}
