<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Sounds\Http;

use CaptainPbx\Modules\Sounds\Service\PromptService;
use CaptainPbx\CaptainCore\Security\CsrfTokenManager;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;

final class PromptsController
{
    public function __construct(
        private readonly PromptService $service,
        private readonly CsrfTokenManager $csrf,
    ) {
    }

    #[Route('/api/v1/prompts/tts', methods: ['GET'], priority: 20)]
    public function ttsStatus(): JsonResponse
    {
        return new JsonResponse($this->service->ttsStatus());
    }

    #[Route('/api/v1/prompts/tts', methods: ['POST'], priority: 20)]
    public function ttsCreate(Request $request): JsonResponse
    {
        return new JsonResponse([
            'prompt' => $this->service->createFromTts($request->toArray()),
            'csrf' => $this->csrf->token(),
        ], 201);
    }

    #[Route('/api/v1/prompts/{id}/tts', methods: ['PATCH'], priority: 20)]
    public function ttsUpdate(string $id, Request $request): JsonResponse
    {
        return new JsonResponse([
            'prompt' => $this->service->regenerateTts($id, $request->toArray()),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/prompts', methods: ['GET'], priority: 10)]
    public function list(): JsonResponse
    {
        return new JsonResponse(['prompts' => $this->service->list()]);
    }

    #[Route('/api/v1/prompts', methods: ['POST'], priority: 10)]
    public function create(Request $request): JsonResponse
    {
        $payload = $this->payload($request);
        $file = $request->files->get('file');

        return new JsonResponse([
            'prompt' => $this->service->create($payload, is_object($file) ? $file : null),
            'csrf' => $this->csrf->token(),
        ], 201);
    }

    #[Route('/api/v1/prompts/{id}', methods: ['GET'])]
    public function get(string $id): JsonResponse
    {
        return new JsonResponse(['prompt' => $this->service->get($id)]);
    }

    #[Route('/api/v1/prompts/{id}', methods: ['PATCH', 'POST'])]
    public function update(string $id, Request $request): JsonResponse
    {
        $payload = $this->payload($request);
        $file = $request->files->get('file');

        return new JsonResponse([
            'prompt' => $this->service->update($id, $payload, is_object($file) ? $file : null),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/prompts/{id}', methods: ['DELETE'])]
    public function delete(string $id): JsonResponse
    {
        $this->service->delete($id);

        return new JsonResponse(['ok' => true, 'csrf' => $this->csrf->token()]);
    }

    #[Route('/api/v1/prompts/{id}/stream', methods: ['GET'], priority: 15)]
    public function stream(string $id): BinaryFileResponse
    {
        $audio = $this->service->stream($id);
        $response = new BinaryFileResponse($audio['path']);
        $response->headers->set('Content-Type', $audio['mime']);
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_INLINE, $audio['filename']);

        return $response;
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
