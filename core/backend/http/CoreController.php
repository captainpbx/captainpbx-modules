<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Core\Http;

use CaptainPbx\CaptainCore\Security\CsrfTokenManager;
use CaptainPbx\Modules\Core\Service\CoreService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

final class CoreController
{
    public function __construct(
        private readonly CoreService $core,
        private readonly CsrfTokenManager $csrf,
    ) {
    }

    #[Route('/api/v1/core/dashboard', name: 'captain_core_dashboard', methods: ['GET'])]
    public function dashboard(): JsonResponse
    {
        return new JsonResponse(['dashboard' => $this->core->dashboard()]);
    }

    #[Route('/api/v1/core/setup/demo', name: 'captain_core_setup_demo', methods: ['POST'])]
    public function setupDemo(): JsonResponse
    {
        return new JsonResponse($this->core->setupDemo() + ['csrf' => $this->csrf->token()]);
    }
}
