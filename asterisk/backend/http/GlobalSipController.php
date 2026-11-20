<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Asterisk\Http;

use CaptainPbx\CaptainCore\Security\CsrfTokenManager;
use CaptainPbx\Modules\Asterisk\Service\GlobalSipService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

final class GlobalSipController
{
    public function __construct(
        private readonly GlobalSipService $globalSip,
        private readonly CsrfTokenManager $csrf,
    ) {
    }

    #[Route('/api/v1/asterisk/global-sip', name: 'captain_asterisk_global_sip_get', methods: ['GET'])]
    public function get(): JsonResponse
    {
        return new JsonResponse(['settings' => $this->globalSip->get()]);
    }

    #[Route('/api/v1/asterisk/global-sip', name: 'captain_asterisk_global_sip_save', methods: ['PUT'])]
    public function save(Request $request): JsonResponse
    {
        return new JsonResponse([
            'settings' => $this->globalSip->save($request->toArray()),
            'csrf' => $this->csrf->token(),
        ]);
    }
}
