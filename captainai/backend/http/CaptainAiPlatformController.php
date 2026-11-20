<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainAi\Http;

use CaptainPbx\CaptainCore\Http\ConflictException;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use CaptainPbx\Modules\CaptainAi\Service\CaptainAiPlatformService;
use CaptainPbx\Modules\CaptainAi\Service\CaptainAiVendorService;
use RuntimeException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

final class CaptainAiPlatformController
{
    public function __construct(
        private readonly CaptainAiPlatformService $platform,
        private readonly CaptainAiVendorService $vendors,
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
    ) {
    }

    #[Route('/api/v1/captainai/platform/overview', methods: ['GET'], priority: 20)]
    public function overview(): JsonResponse
    {
        $this->auth();

        return new JsonResponse($this->platform->overview());
    }

    #[Route('/api/v1/captainai/platform/vendors', methods: ['GET'], priority: 20)]
    public function vendors(): JsonResponse
    {
        $this->auth();

        return new JsonResponse([
            'catalog' => $this->vendors->catalog(),
            'vendors' => $this->vendors->listPublic(),
        ]);
    }

    #[Route('/api/v1/captainai/platform/vendors', methods: ['POST'], priority: 20)]
    public function createVendor(Request $request): JsonResponse
    {
        $this->authWrite();

        try {
            return new JsonResponse(['vendor' => $this->vendors->create($request->toArray())]);
        } catch (RuntimeException $e) {
            throw new ConflictException($e->getMessage());
        }
    }

    #[Route('/api/v1/captainai/platform/vendors/{id}', methods: ['PATCH'], priority: 20, requirements: ['id' => '[0-9A-HJKMNP-TV-Z]{26}'])]
    public function updateVendor(string $id, Request $request): JsonResponse
    {
        $this->authWrite();

        try {
            return new JsonResponse(['vendor' => $this->vendors->update($id, $request->toArray())]);
        } catch (RuntimeException $e) {
            throw new ConflictException($e->getMessage());
        }
    }

    #[Route('/api/v1/captainai/platform/vendors/{id}', methods: ['DELETE'], priority: 20, requirements: ['id' => '[0-9A-HJKMNP-TV-Z]{26}'])]
    public function deleteVendor(string $id, Request $request): JsonResponse
    {
        $this->authWrite();
        $this->vendors->delete($id);

        return new JsonResponse(['ok' => true]);
    }

    #[Route('/api/v1/captainai/platform/entitlements', methods: ['GET'], priority: 20)]
    public function entitlements(): JsonResponse
    {
        $this->auth();

        return new JsonResponse(['entitlements' => $this->platform->listEntitlements()]);
    }

    #[Route('/api/v1/captainai/platform/entitlements/{tenantId}', methods: ['PUT'], priority: 20, requirements: ['tenantId' => '[0-9A-HJKMNP-TV-Z]{26}'])]
    public function saveEntitlement(string $tenantId, Request $request): JsonResponse
    {
        $this->authWrite();

        return new JsonResponse(['entitlements' => $this->platform->saveEntitlement($tenantId, $request->toArray())]);
    }

    private function auth(): void
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'captainai.platform');
    }

    private function authWrite(): void
    {
        // CSRF is enforced globally by CsrfSubscriber for cookie sessions.
        $this->authorizer->authorize($this->session->requireIdentity(), 'captainai.platform');
    }
}
