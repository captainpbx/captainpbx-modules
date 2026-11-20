<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Sounds\Http;

use CaptainPbx\Modules\Sounds\Service\SoundsService;
use CaptainPbx\CaptainCore\Security\CsrfTokenManager;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

final class SoundsController
{
    public function __construct(
        private readonly SoundsService $service,
        private readonly CsrfTokenManager $csrf,
    ) {
    }

    #[Route('/api/v1/sounds', methods: ['GET'], priority: 10)]
    public function overview(): JsonResponse
    {
        return new JsonResponse($this->service->overview());
    }

    #[Route('/api/v1/sounds/default-language', methods: ['PUT', 'POST'], priority: 10)]
    public function setDefault(Request $request): JsonResponse
    {
        return new JsonResponse([
            ...$this->service->setDefaultLanguage($request->toArray()),
            'csrf' => $this->csrf->token(),
        ]);
    }
}
