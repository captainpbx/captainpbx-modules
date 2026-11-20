<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\BusinessHours\Http;

use CaptainPbx\Modules\BusinessHours\Service\BusinessHoursService;
use CaptainPbx\CaptainCore\Security\CsrfTokenManager;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

final class BusinessHoursController
{
    public function __construct(
        private readonly BusinessHoursService $service,
        private readonly CsrfTokenManager $csrf,
    ) {
    }

    #[Route('/api/v1/businesshours/clock', methods: ['GET'], priority: 20)]
    public function clock(Request $request): JsonResponse
    {
        $tz = $request->query->get('timezone');
        return new JsonResponse([
            'clock' => $this->service->clock(is_string($tz) ? $tz : null),
        ]);
    }

    #[Route('/api/v1/businesshours/schedules', methods: ['GET'], priority: 10)]
    public function listSchedules(): JsonResponse
    {
        return new JsonResponse([
            'schedules' => $this->service->listSchedules(),
            'clock' => $this->service->clock(),
        ]);
    }

    #[Route('/api/v1/businesshours/schedules', methods: ['POST'], priority: 10)]
    public function createSchedule(Request $request): JsonResponse
    {
        return new JsonResponse([
            'schedule' => $this->service->createSchedule($request->toArray()),
            'csrf' => $this->csrf->token(),
        ], 201);
    }

    #[Route('/api/v1/businesshours/schedules/{id}', methods: ['PATCH'])]
    public function updateSchedule(string $id, Request $request): JsonResponse
    {
        return new JsonResponse([
            'schedule' => $this->service->updateSchedule($id, $request->toArray()),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/businesshours/schedules/{id}', methods: ['DELETE'])]
    public function deleteSchedule(string $id): JsonResponse
    {
        $this->service->deleteSchedule($id);
        return new JsonResponse(['ok' => true, 'csrf' => $this->csrf->token()]);
    }

    #[Route('/api/v1/businesshours/profiles', methods: ['GET'], priority: 10)]
    public function listProfiles(): JsonResponse
    {
        return new JsonResponse([
            'profiles' => $this->service->listProfiles(),
            'schedules' => $this->service->listSchedules(),
            'clock' => $this->service->clock(),
        ]);
    }

    #[Route('/api/v1/businesshours/profiles', methods: ['POST'], priority: 10)]
    public function createProfile(Request $request): JsonResponse
    {
        return new JsonResponse([
            'profile' => $this->service->createProfile($request->toArray()),
            'csrf' => $this->csrf->token(),
        ], 201);
    }

    #[Route('/api/v1/businesshours/profiles/{id}/override', methods: ['POST'], priority: 15)]
    public function override(string $id, Request $request): JsonResponse
    {
        return new JsonResponse([
            'profile' => $this->service->setOverride($id, $request->toArray()),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/businesshours/profiles/{id}', methods: ['PATCH'])]
    public function updateProfile(string $id, Request $request): JsonResponse
    {
        return new JsonResponse([
            'profile' => $this->service->updateProfile($id, $request->toArray()),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/businesshours/profiles/{id}', methods: ['DELETE'])]
    public function deleteProfile(string $id): JsonResponse
    {
        $this->service->deleteProfile($id);
        return new JsonResponse(['ok' => true, 'csrf' => $this->csrf->token()]);
    }
}
