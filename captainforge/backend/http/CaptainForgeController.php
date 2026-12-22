<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainForge\Http;

use CaptainPbx\CaptainCore\Security\CsrfTokenManager;
use CaptainPbx\Modules\CaptainForge\Service\ConfigFileService;
use CaptainPbx\Modules\CaptainForge\Service\TemplateService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

final class CaptainForgeController
{
    public function __construct(
        private readonly ConfigFileService $files,
        private readonly TemplateService $templates,
        private readonly CsrfTokenManager $csrf,
    ) {
    }

    #[Route('/api/v1/captainforge/config', name: 'captain_forge_config_list', methods: ['GET'])]
    public function list(): JsonResponse
    {
        return new JsonResponse($this->files->list());
    }

    #[Route('/api/v1/captainforge/config/{file}', name: 'captain_forge_config_get', requirements: ['file' => '[a-z_]{2,32}'], methods: ['GET'])]
    public function get(string $file): JsonResponse
    {
        return new JsonResponse($this->files->get($file));
    }

    #[Route('/api/v1/captainforge/config/{file}', name: 'captain_forge_config_save', requirements: ['file' => '[a-z_]{2,32}'], methods: ['PUT'])]
    public function save(string $file, Request $request): JsonResponse
    {
        $body = $request->toArray();
        $result = $this->files->save($file, (string) ($body['contents'] ?? ''), (int) ($body['version'] ?? 0), ($body['accept_warnings'] ?? false) === true);

        return new JsonResponse($result + ['csrf' => $this->csrf->token()]);
    }

    #[Route('/api/v1/captainforge/config/{file}/undo', name: 'captain_forge_config_undo', requirements: ['file' => '[a-z_]{2,32}'], methods: ['POST'])]
    public function undo(string $file, Request $request): JsonResponse
    {
        $result = $this->files->undo($file, (int) ($request->toArray()['version'] ?? 0));

        return new JsonResponse($result + ['csrf' => $this->csrf->token()]);
    }

    #[Route('/api/v1/captainforge/templates', name: 'captain_forge_templates_list', methods: ['GET'])]
    public function templates(Request $request): JsonResponse
    {
        $part = $request->query->getString('part', 'config');

        return new JsonResponse($this->templates->list(in_array($part, TemplateService::PARTS, true) ? $part : 'config'));
    }

    #[Route('/api/v1/captainforge/templates', name: 'captain_forge_templates_create', methods: ['POST'])]
    public function createTemplate(Request $request): JsonResponse
    {
        return new JsonResponse(['template' => $this->templates->create($request->toArray()), 'csrf' => $this->csrf->token()], 201);
    }

    #[Route('/api/v1/captainforge/templates/{id}/fill', name: 'captain_forge_templates_fill', requirements: ['id' => '[A-Za-z0-9_]{2,40}'], methods: ['POST'])]
    public function fill(string $id, Request $request): JsonResponse
    {
        $values = $request->toArray()['values'] ?? [];

        return new JsonResponse($this->templates->fill($id, is_array($values) ? $values : []) + ['csrf' => $this->csrf->token()]);
    }

    #[Route('/api/v1/captainforge/templates/{id}', name: 'captain_forge_templates_delete', requirements: ['id' => '[0-9A-HJKMNP-TV-Z]{26}'], methods: ['DELETE'])]
    public function deleteTemplate(string $id): JsonResponse
    {
        $this->templates->delete($id);

        return new JsonResponse(['ok' => true, 'csrf' => $this->csrf->token()]);
    }
}
