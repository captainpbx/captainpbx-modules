<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Extensions\Http;

use CaptainPbx\CaptainCore\Security\CsrfTokenManager;
use CaptainPbx\Modules\Extensions\Service\ExtensionService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

final class ExtensionController
{
    public function __construct(
        private readonly ExtensionService $extensions,
        private readonly CsrfTokenManager $csrf,
    ) {
    }

    #[Route('/api/v1/extensions', name: 'captain_extensions_list', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        $page = $this->extensions->listPage(
            $request->query->getInt('page', 1),
            $request->query->getInt('per_page', 25),
            (string) $request->query->get('q', ''),
        );

        return new JsonResponse($page + [
            'needs_apply' => $this->extensions->needsApply(),
            'seats' => $this->extensions->seats(),
        ]);
    }

    #[Route('/api/v1/extensions', name: 'captain_extensions_create', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        return new JsonResponse([
            'extension' => $this->extensions->create($request->toArray()),
            'csrf' => $this->csrf->token(),
        ], 201);
    }

    #[Route('/api/v1/extensions/bulk-delete', name: 'captain_extensions_bulk_delete', methods: ['POST'], priority: 10)]
    public function bulkDelete(Request $request): JsonResponse
    {
        $ids = $request->toArray()['ids'] ?? [];
        $result = $this->extensions->bulkDelete(is_array($ids) ? $ids : []);

        return new JsonResponse($result + ['csrf' => $this->csrf->token()]);
    }

    #[Route('/api/v1/extensions/bulk', name: 'captain_extensions_bulk', methods: ['POST'], priority: 10)]
    public function bulk(Request $request): JsonResponse
    {
        $result = $this->extensions->bulkCreate($request->toArray());

        return new JsonResponse($result + ['csrf' => $this->csrf->token()], 201);
    }

    #[Route('/api/v1/extensions/registrations', name: 'captain_extensions_registrations', methods: ['GET'], priority: 10)]
    public function registrations(): JsonResponse
    {
        return new JsonResponse(['extensions' => $this->extensions->registrations()]);
    }

    #[Route('/api/v1/extensions/{id}/sip-secret', name: 'captain_extensions_get_sip', methods: ['GET'], requirements: ['id' => '[0-9A-HJKMNP-TV-Z]{26}'], priority: 5)]
    public function getSipSecret(string $id): JsonResponse
    {
        return new JsonResponse(['extension' => $this->extensions->revealSipSecret($id)]);
    }

    #[Route('/api/v1/extensions/{id}/sip-secret', name: 'captain_extensions_rotate_sip', methods: ['POST'], requirements: ['id' => '[0-9A-HJKMNP-TV-Z]{26}'], priority: 5)]
    public function rotateSip(string $id): JsonResponse
    {
        return new JsonResponse($this->extensions->rotateSipSecret($id) + ['csrf' => $this->csrf->token()]);
    }

    #[Route('/api/v1/extensions/{id}/sip-secret', name: 'captain_extensions_set_sip', methods: ['PUT'], requirements: ['id' => '[0-9A-HJKMNP-TV-Z]{26}'], priority: 5)]
    public function setSip(string $id, Request $request): JsonResponse
    {
        return new JsonResponse($this->extensions->setSipSecret($id, $request->toArray()) + ['csrf' => $this->csrf->token()]);
    }

    #[Route('/api/v1/extensions/{id}/web-password', name: 'captain_extensions_get_web_password', methods: ['GET'], requirements: ['id' => '[0-9A-HJKMNP-TV-Z]{26}'], priority: 5)]
    public function getWebPassword(string $id): JsonResponse
    {
        return new JsonResponse(['extension' => $this->extensions->revealWebPassword($id)]);
    }

    #[Route('/api/v1/extensions/{id}/portal-open', name: 'captain_extensions_portal_open', methods: ['POST'], requirements: ['id' => '[0-9A-HJKMNP-TV-Z]{26}'], priority: 5)]
    public function portalOpen(string $id): JsonResponse
    {
        return new JsonResponse($this->extensions->openPortal($id) + ['csrf' => $this->csrf->token()]);
    }

    #[Route('/api/v1/extensions/{id}', name: 'captain_extensions_get', methods: ['GET'], requirements: ['id' => '[0-9A-HJKMNP-TV-Z]{26}'])]
    public function get(string $id): JsonResponse
    {
        return new JsonResponse(['extension' => $this->extensions->get($id)]);
    }

    #[Route('/api/v1/extensions/{id}', name: 'captain_extensions_update', methods: ['PATCH'], requirements: ['id' => '[0-9A-HJKMNP-TV-Z]{26}'])]
    public function update(string $id, Request $request): JsonResponse
    {
        return new JsonResponse([
            'extension' => $this->extensions->update($id, $request->toArray()),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/extensions/{id}', name: 'captain_extensions_delete', methods: ['DELETE'], requirements: ['id' => '[0-9A-HJKMNP-TV-Z]{26}'])]
    public function delete(string $id): JsonResponse
    {
        $this->extensions->delete($id);

        return new JsonResponse(['ok' => true, 'csrf' => $this->csrf->token()]);
    }
}
