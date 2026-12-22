<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainForge\Http;

use CaptainPbx\CaptainCore\Security\CsrfTokenManager;
use CaptainPbx\Modules\CaptainForge\Service\ItemService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/** AGI scripts and dialplan pieces. Both have the same calls. */
final class ForgeItemController
{
    private const KIND = ['kind' => 'agi|dialplan'];
    private const ONE = self::KIND + ['id' => '[0-9A-HJKMNP-TV-Z]{26}'];

    public function __construct(
        private readonly ItemService $items,
        private readonly CsrfTokenManager $csrf,
    ) {
    }

    #[Route('/api/v1/captainforge/{kind}', name: 'captain_forge_items_list', requirements: self::KIND, methods: ['GET'])]
    public function list(string $kind): JsonResponse
    {
        return new JsonResponse($this->items->list($kind));
    }

    #[Route('/api/v1/captainforge/{kind}/{id}', name: 'captain_forge_items_get', requirements: self::ONE, methods: ['GET'])]
    public function get(string $kind, string $id): JsonResponse
    {
        return new JsonResponse(['item' => $this->items->get($kind, $id)]);
    }

    #[Route('/api/v1/captainforge/{kind}', name: 'captain_forge_items_create', requirements: self::KIND, methods: ['POST'])]
    public function create(string $kind, Request $request): JsonResponse
    {
        return $this->saved($this->items->save($kind, null, $request->toArray(), $request->getClientIp() ?? '0.0.0.0'));
    }

    #[Route('/api/v1/captainforge/{kind}/{id}', name: 'captain_forge_items_save', requirements: self::ONE, methods: ['PUT'])]
    public function save(string $kind, string $id, Request $request): JsonResponse
    {
        return $this->saved($this->items->save($kind, $id, $request->toArray(), $request->getClientIp() ?? '0.0.0.0'));
    }

    #[Route('/api/v1/captainforge/{kind}/{id}', name: 'captain_forge_items_delete', requirements: self::ONE, methods: ['DELETE'])]
    public function delete(string $kind, string $id): JsonResponse
    {
        return new JsonResponse(['live' => $this->items->delete($kind, $id), 'csrf' => $this->csrf->token()]);
    }

    #[Route('/api/v1/captainforge/agi/try', name: 'captain_forge_agi_try', methods: ['POST'], priority: 5)]
    public function try(Request $request): JsonResponse
    {
        return new JsonResponse($this->items->try($request->toArray()) + ['csrf' => $this->csrf->token()]);
    }

    #[Route('/api/v1/captainforge/agi/{id}/runs', name: 'captain_forge_agi_runs', requirements: ['id' => '[0-9A-HJKMNP-TV-Z]{26}'], methods: ['GET'])]
    public function runs(string $id): JsonResponse
    {
        return new JsonResponse(['runs' => $this->items->runs($id)]);
    }

    /** @param array<string, mixed> $result */
    private function saved(array $result): JsonResponse
    {
        return new JsonResponse($result + ['csrf' => $this->csrf->token()]);
    }
}
