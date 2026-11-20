<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\FeatureCodes\Http;

use CaptainPbx\Modules\FeatureCodes\Service\FeatureCodesService;
use CaptainPbx\CaptainCore\Security\CsrfTokenManager;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

final class FeatureCodesController
{
    public function __construct(
        private readonly FeatureCodesService $service,
        private readonly CsrfTokenManager $csrf,
    ) {
    }

    #[Route('/api/v1/featurecodes', methods: ['GET'], priority: 10)]
    public function list(): JsonResponse
    {
        return new JsonResponse([
            'codes' => $this->service->list(),
            'incall' => $this->service->inCallCatalog(),
        ]);
    }

    #[Route('/api/v1/featurecodes/{id}', methods: ['PATCH'], priority: 10)]
    public function update(string $id, Request $request): JsonResponse
    {
        return new JsonResponse([
            'code' => $this->service->update($id, $request->toArray()),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/featurecodes/{id}/reset', methods: ['POST'], priority: 15)]
    public function reset(string $id): JsonResponse
    {
        return new JsonResponse([
            'code' => $this->service->reset($id),
            'csrf' => $this->csrf->token(),
        ]);
    }
}
