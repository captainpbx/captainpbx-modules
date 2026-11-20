<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Logs\Http;

use CaptainPbx\Modules\Logs\Service\LogsService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class LogsController
{
    public function __construct(
        private readonly LogsService $service,
    ) {
    }

    #[Route('/api/v1/logs/sources', methods: ['GET'], priority: 20)]
    public function sources(): JsonResponse
    {
        return new JsonResponse(['sources' => $this->service->sources()]);
    }

    #[Route('/api/v1/logs/tail', methods: ['GET'], priority: 20)]
    public function tail(Request $request): JsonResponse
    {
        $source = (string) $request->query->get('source', 'all');
        $lines = (int) $request->query->get('lines', 200);
        $q = (string) $request->query->get('q', '');

        return new JsonResponse($this->service->tail($source, $lines, $q));
    }

    #[Route('/api/v1/logs/download', methods: ['GET'], priority: 20)]
    public function download(Request $request): Response
    {
        $source = (string) $request->query->get('source', 'all');
        $lines = (int) $request->query->get('lines', 5000);
        $file = $this->service->download($source, $lines);

        return new Response($file['content'], 200, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . $file['filename'] . '"',
        ]);
    }

    #[Route('/api/v1/logs/activity', methods: ['GET'], priority: 20)]
    public function activity(Request $request): JsonResponse
    {
        $limit = (int) $request->query->get('limit', 100);
        $category = (string) $request->query->get('category', '');
        $q = (string) $request->query->get('q', '');

        return new JsonResponse($this->service->activity($limit, $category, $q));
    }

    #[Route('/api/v1/logs/trace', methods: ['GET'], priority: 20)]
    public function trace(Request $request): JsonResponse
    {
        return new JsonResponse($this->service->trace(
            (string) $request->query->get('uniqueid', ''),
            (string) $request->query->get('linkedid', ''),
            (string) $request->query->get('q', ''),
        ));
    }
}
