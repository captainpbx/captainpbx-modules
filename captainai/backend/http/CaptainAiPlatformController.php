<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainAi\Http;

use CaptainPbx\CaptainCore\Database\Ulid;
use CaptainPbx\CaptainCore\Http\ConflictException;
use CaptainPbx\CaptainCore\Http\NotFoundException;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use CaptainPbx\Modules\CaptainAi\Service\CaptainAiPlatformService;
use CaptainPbx\Modules\CaptainAi\Service\CaptainAiUsageCheck;
use CaptainPbx\Modules\CaptainAi\Service\CaptainAiUsageService;
use CaptainPbx\Modules\CaptainAi\Service\CaptainAiVendorService;
use RuntimeException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class CaptainAiPlatformController
{
    public function __construct(
        private readonly CaptainAiPlatformService $platform,
        private readonly CaptainAiVendorService $vendors,
        private readonly CaptainAiUsageService $usage,
        private readonly CaptainAiUsageCheck $usageCheck,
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

    #[Route('/api/v1/captainai/platform/vendors/{id}/test', methods: ['POST'], priority: 20, requirements: ['id' => '[0-9A-HJKMNP-TV-Z]{26}'])]
    public function testVendor(string $id): JsonResponse
    {
        $this->authWrite();

        try {
            return new JsonResponse(['status' => $this->usageCheck->testKey($id)]);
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

    #[Route('/api/v1/captainai/platform/cap', methods: ['PUT'], priority: 20)]
    public function savePlatformCap(Request $request): JsonResponse
    {
        $this->authWrite();
        $minutes = $request->toArray()['monthly_minute_cap'] ?? null;
        if (!is_numeric($minutes) || (int) $minutes < 0) {
            throw new ConflictException('Use a number of minutes, or 0 for no platform limit');
        }
        $this->usage->setPlatformCapMinutes((int) $minutes);

        return new JsonResponse(['platform_cap' => $this->usage->platformUsage()]);
    }

    #[Route('/api/v1/captainai/platform/usage', methods: ['GET'], priority: 20)]
    public function usage(Request $request): JsonResponse
    {
        $this->auth();

        return new JsonResponse($this->usage->report(
            self::tenant($request),
            $request->query->all(),
            (int) $request->query->get('page', 1),
            (int) $request->query->get('per_page', 50),
        ));
    }

    #[Route('/api/v1/captainai/platform/usage/checks', methods: ['GET'], priority: 25)]
    public function usageChecks(): JsonResponse
    {
        $this->auth();

        return new JsonResponse(['checks' => $this->usageCheck->recent()]);
    }

    #[Route('/api/v1/captainai/platform/usage.csv', methods: ['GET'], priority: 25)]
    public function usageCsv(Request $request): Response
    {
        $this->auth();

        return new Response($this->usage->csv(self::tenant($request), $request->query->all()), 200, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="ai-usage.csv"',
            'Cache-Control' => 'no-store',
        ]);
    }

    /** One organization, or all of them when none is chosen. */
    private static function tenant(Request $request): ?string
    {
        $id = $request->query->getString('tenant_id');
        if ($id === '') {
            return null;
        }
        if (!Ulid::isValid($id)) {
            throw new NotFoundException('Unknown organization');
        }

        return $id;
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
