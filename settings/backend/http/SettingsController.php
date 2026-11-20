<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Settings\Http;

use CaptainPbx\CaptainCore\Security\CsrfTokenManager;
use CaptainPbx\Modules\Settings\Service\SettingsService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

final class SettingsController
{
    public function __construct(
        private readonly SettingsService $settings,
        private readonly CsrfTokenManager $csrf,
    ) {
    }

    #[Route('/api/v1/settings', name: 'captain_settings_get', methods: ['GET'])]
    public function get(): JsonResponse
    {
        return new JsonResponse(['settings' => $this->settings->get()]);
    }

    #[Route('/api/v1/settings', name: 'captain_settings_save', methods: ['PUT'])]
    public function save(Request $request): JsonResponse
    {
        return new JsonResponse([
            'settings' => $this->settings->save($request->toArray()),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/settings/maintenance/reclaim', name: 'captain_settings_reclaim', methods: ['POST'])]
    public function reclaim(): JsonResponse
    {
        return new JsonResponse([
            'reclaim' => $this->settings->reclaim(),
            'csrf' => $this->csrf->token(),
        ]);
    }
}
