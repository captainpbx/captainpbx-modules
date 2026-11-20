<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\System\Http;

use CaptainPbx\Modules\System\Service\HealthService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

final class SystemController
{
    public function __construct(
        private readonly HealthService $health,
    ) {
    }

    #[Route('/api/v1/system/health', name: 'captain_system_health', methods: ['GET'])]
    public function health(): JsonResponse
    {
        return new JsonResponse(['health' => $this->health->snapshot()]);
    }
}
