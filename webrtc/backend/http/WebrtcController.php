<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Webrtc\Http;

use CaptainPbx\Modules\Webrtc\Service\WebrtcService;
use CaptainPbx\CaptainCore\Security\CsrfTokenManager;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

final class WebrtcController
{
    public function __construct(
        private readonly WebrtcService $service,
        private readonly CsrfTokenManager $csrf,
    ) {
    }

    #[Route('/api/v1/webrtc/status', methods: ['GET'], priority: 10)]
    public function status(): JsonResponse
    {
        return new JsonResponse(['status' => $this->service->status()]);
    }

    #[Route('/api/v1/webrtc/session', methods: ['POST'], priority: 10)]
    public function session(Request $request): JsonResponse
    {
        $payload = $request->toArray();
        $extensionId = isset($payload['extension_id']) ? trim((string) $payload['extension_id']) : null;

        return new JsonResponse([
            'session' => $this->service->session($extensionId !== '' ? $extensionId : null),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/webrtc/settings', methods: ['GET'], priority: 10)]
    public function getSettings(): JsonResponse
    {
        return new JsonResponse(['settings' => $this->service->getSettings()]);
    }

    #[Route('/api/v1/webrtc/settings', methods: ['PUT'], priority: 10)]
    public function saveSettings(Request $request): JsonResponse
    {
        return new JsonResponse([
            'settings' => $this->service->saveSettings($request->toArray()),
            'csrf' => $this->csrf->token(),
        ]);
    }
}
