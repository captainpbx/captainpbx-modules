<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Recordings\Http;

use CaptainPbx\Modules\Recordings\Service\RecordingsService;
use CaptainPbx\CaptainCore\Security\CsrfTokenManager;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;

final class RecordingsController
{
    public function __construct(
        private readonly RecordingsService $service,
        private readonly CsrfTokenManager $csrf,
    ) {
    }

    #[Route('/api/v1/recordings', methods: ['GET'], priority: 10)]
    public function list(Request $request): JsonResponse
    {
        return new JsonResponse($this->service->report($request->query->all()));
    }

    #[Route('/api/v1/recordings/summary', methods: ['GET'], priority: 20)]
    public function summary(Request $request): JsonResponse
    {
        return new JsonResponse($this->service->summary($request->query->all()));
    }

    #[Route('/api/v1/recordings/files', methods: ['GET'], priority: 20)]
    public function files(Request $request): JsonResponse
    {
        return new JsonResponse($this->service->files($request->query->all()));
    }

    #[Route('/api/v1/recordings/settings', methods: ['GET'], priority: 20)]
    public function settings(): JsonResponse
    {
        $data = $this->service->settings();
        $data['csrf'] = $this->csrf->token();

        return new JsonResponse($data);
    }

    #[Route('/api/v1/recordings/settings', methods: ['PUT', 'POST'], priority: 20)]
    public function saveSettings(Request $request): JsonResponse
    {
        return new JsonResponse([
            'settings' => $this->service->saveSettings($request->toArray()),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/recordings/cloud', methods: ['GET'], priority: 20)]
    public function cloudGet(): JsonResponse
    {
        $data = $this->service->settings();

        return new JsonResponse(['cloud' => $data['cloud'], 'csrf' => $this->csrf->token()]);
    }

    #[Route('/api/v1/recordings/cloud', methods: ['PUT', 'POST'], priority: 20)]
    public function cloud(Request $request): JsonResponse
    {
        return new JsonResponse([
            'cloud' => $this->service->saveCloud($request->toArray()),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/recordings/export', methods: ['GET'], priority: 20)]
    public function export(Request $request): Response
    {
        $file = $this->service->export($request->query->all());
        $response = new Response($file['body']);
        $response->headers->set('Content-Type', $file['content_type']);
        $response->headers->set('Content-Disposition', 'attachment; filename="' . $file['filename'] . '"');

        return $response;
    }

    #[Route('/api/v1/recordings/tars', methods: ['GET'], priority: 20)]
    public function tars(): JsonResponse
    {
        return new JsonResponse(['tars' => $this->service->tars(), 'csrf' => $this->csrf->token()]);
    }

    #[Route('/api/v1/recordings/tars/archive', methods: ['POST'], priority: 25)]
    public function archiveNow(): JsonResponse
    {
        return new JsonResponse($this->service->archiveNow() + ['csrf' => $this->csrf->token()]);
    }

    #[Route('/api/v1/recordings/tars/{id}', methods: ['DELETE'], priority: 25, requirements: ['id' => '[0-9A-HJKMNP-TV-Z]{26}'])]
    public function deleteTar(string $id): JsonResponse
    {
        $this->service->deleteTar($id);

        return new JsonResponse(['ok' => true, 'csrf' => $this->csrf->token()]);
    }

    #[Route('/api/v1/recordings/index', methods: ['POST'], priority: 20)]
    public function indexNow(): JsonResponse
    {
        return new JsonResponse($this->service->indexNow() + ['csrf' => $this->csrf->token()]);
    }

    #[Route('/api/v1/recordings/{linkedid}/download', methods: ['GET'], priority: 25, requirements: ['linkedid' => '[A-Za-z0-9._-]+'])]
    public function download(string $linkedid): BinaryFileResponse
    {
        return $this->file($linkedid, true);
    }

    #[Route('/api/v1/recordings/{linkedid}', methods: ['GET'], priority: 15, requirements: ['linkedid' => '[A-Za-z0-9._-]+'])]
    public function stream(string $linkedid): BinaryFileResponse
    {
        return $this->file($linkedid, false);
    }

    #[Route('/api/v1/recordings', methods: ['DELETE'], priority: 10)]
    public function delete(Request $request): JsonResponse
    {
        $body = $request->toArray();
        $ids = $body['linkedids'] ?? [];
        if (!is_array($ids) || $ids === []) {
            $one = (string) ($body['linkedid'] ?? '');
            $ids = $one !== '' ? [$one] : [];
        }
        $n = $this->service->deleteMany(array_map(strval(...), $ids));

        return new JsonResponse(['ok' => true, 'deleted' => $n, 'csrf' => $this->csrf->token()]);
    }

    private function file(string $linkedid, bool $download): BinaryFileResponse
    {
        $audio = $this->service->stream($linkedid, $download);
        $response = new BinaryFileResponse($audio['path']);
        $response->headers->set('Content-Type', $audio['mime']);
        $response->setContentDisposition(
            $download ? ResponseHeaderBag::DISPOSITION_ATTACHMENT : ResponseHeaderBag::DISPOSITION_INLINE,
            $audio['filename'],
        );
        if (!empty($audio['ephemeral'])) {
            $response->deleteFileAfterSend();
        }

        return $response;
    }
}
