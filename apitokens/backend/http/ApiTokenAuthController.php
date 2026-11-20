<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\ApiTokens\Http;

use CaptainPbx\Modules\ApiTokens\Service\ApiTokenService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/** Machine auth exchange - no CSRF (see CsrfSubscriber). */
final class ApiTokenAuthController
{
    public function __construct(
        private readonly ApiTokenService $service,
    ) {
    }

    #[Route('/api/v1/auth/token/refresh', methods: ['POST'], priority: 20)]
    public function refresh(Request $request): JsonResponse
    {
        $payload = $request->toArray();
        $refresh = (string) ($payload['refresh_token'] ?? '');

        return new JsonResponse($this->service->refresh($refresh));
    }

    #[Route('/api/v1/auth/token/revoke', methods: ['POST'], priority: 20)]
    public function revoke(Request $request): JsonResponse
    {
        $payload = $request->toArray();
        $this->service->revokeByRefresh((string) ($payload['refresh_token'] ?? ''));

        return new JsonResponse(['ok' => true]);
    }
}
