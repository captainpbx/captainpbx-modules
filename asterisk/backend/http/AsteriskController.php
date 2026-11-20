<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Asterisk\Http;

use CaptainPbx\CaptainCore\Security\CsrfTokenManager;
use CaptainPbx\Modules\Asterisk\Service\AsteriskService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

final class AsteriskController
{
    public function __construct(
        private readonly AsteriskService $asterisk,
        private readonly CsrfTokenManager $csrf,
    ) {
    }

    #[Route('/api/v1/asterisk/settings', name: 'captain_asterisk_settings_get', methods: ['GET'])]
    public function getSettings(): JsonResponse
    {
        return new JsonResponse(['settings' => $this->asterisk->getSettings()]);
    }

    #[Route('/api/v1/asterisk/settings', name: 'captain_asterisk_settings_save', methods: ['PUT'])]
    public function saveSettings(Request $request): JsonResponse
    {
        return new JsonResponse([
            'settings' => $this->asterisk->saveSettings($request->toArray()),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/asterisk/test', name: 'captain_asterisk_test', methods: ['POST'])]
    public function test(): JsonResponse
    {
        return new JsonResponse($this->asterisk->testConnection() + ['csrf' => $this->csrf->token()]);
    }

    #[Route('/api/v1/asterisk/health', name: 'captain_asterisk_health', methods: ['GET'])]
    public function health(): JsonResponse
    {
        return new JsonResponse(['health' => $this->asterisk->health()]);
    }

    #[Route('/api/v1/asterisk/apply-status', name: 'captain_asterisk_apply_status', methods: ['GET'])]
    public function applyStatus(): JsonResponse
    {
        return new JsonResponse(['status' => $this->asterisk->applyStatus()]);
    }

    #[Route('/api/v1/asterisk/apply', name: 'captain_asterisk_apply', methods: ['POST'])]
    public function apply(): JsonResponse
    {
        return new JsonResponse($this->asterisk->apply() + ['csrf' => $this->csrf->token()]);
    }
}
