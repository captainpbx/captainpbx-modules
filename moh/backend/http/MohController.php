<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Moh\Http;

use CaptainPbx\Modules\Moh\Service\MohService;
use CaptainPbx\CaptainCore\Security\CsrfTokenManager;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

final class MohController
{
    public function __construct(
        private readonly MohService $service,
        private readonly CsrfTokenManager $csrf,
    ) {
    }

    #[Route('/api/v1/moh/classes', methods: ['GET'], priority: 10)]
    public function list(): JsonResponse
    {
        return new JsonResponse(['classes' => $this->service->list()]);
    }

    #[Route('/api/v1/moh/classes', methods: ['POST'], priority: 10)]
    public function create(Request $request): JsonResponse
    {
        $payload = $this->payload($request);
        $file = $request->files->get('file');

        return new JsonResponse([
            'class' => $this->service->create($payload, is_object($file) ? $file : null),
            'csrf' => $this->csrf->token(),
        ], 201);
    }

    #[Route('/api/v1/moh/classes/{id}', methods: ['PATCH', 'POST'], priority: 10)]
    public function update(string $id, Request $request): JsonResponse
    {
        $payload = $this->payload($request);
        $file = $request->files->get('file');

        return new JsonResponse([
            'class' => $this->service->update($id, $payload, is_object($file) ? $file : null),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/moh/classes/{id}', methods: ['DELETE'])]
    public function delete(string $id): JsonResponse
    {
        $this->service->delete($id);

        return new JsonResponse(['ok' => true, 'csrf' => $this->csrf->token()]);
    }

    #[Route('/api/v1/moh/classes/{id}/files', methods: ['POST'], priority: 15)]
    public function upload(string $id, Request $request): JsonResponse
    {
        $file = $request->files->get('file');
        if (!is_object($file)) {
            return new JsonResponse(['error' => 'file_required'], 422);
        }

        return new JsonResponse([
            'class' => $this->service->uploadFile($id, $file),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/moh/classes/{id}/files/{fileId}', methods: ['DELETE'], priority: 15)]
    public function deleteFile(string $id, string $fileId): JsonResponse
    {
        $this->service->deleteFile($id, $fileId);

        return new JsonResponse(['ok' => true, 'csrf' => $this->csrf->token()]);
    }

    /** @return array<string, mixed> */
    private function payload(Request $request): array
    {
        $contentType = (string) $request->headers->get('Content-Type', '');
        if ($request->files->count() > 0 || str_contains($contentType, 'multipart/form-data')) {
            return $request->request->all();
        }
        $content = $request->getContent();
        if ($content === '' || $content === false) {
            return $request->request->all();
        }

        return $request->toArray();
    }
}
