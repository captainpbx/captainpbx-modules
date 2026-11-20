<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Settings\Http;

use CaptainPbx\Modules\Settings\Service\TelemetryService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

final class TelemetryController
{
    public function __construct(
        private readonly TelemetryService $telemetry,
    ) {
    }

    #[Route('/api/v1/telemetry/snapshot', name: 'captain_telemetry_snapshot', methods: ['GET'])]
    public function snapshot(): JsonResponse
    {
        return new JsonResponse($this->telemetry->snapshot());
    }
}
