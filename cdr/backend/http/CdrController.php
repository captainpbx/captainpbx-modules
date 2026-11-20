<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CDR\Http;

use CaptainPbx\Modules\CDR\Service\CdrService;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;

final class CdrController
{
    public function __construct(
        private readonly CdrService $cdr,
    ) {
    }

    #[Route('/api/v1/cdr', name: 'captain_cdr_list', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        $page = $this->cdr->calls($request->query->all());

        return new JsonResponse([
            'records' => $page['items'],
            'total' => $page['total'],
            'page' => $page['page'],
            'per_page' => $page['per_page'],
        ]);
    }

    #[Route('/api/v1/cdr/calls', name: 'captain_cdr_calls', methods: ['GET'], priority: 20)]
    public function calls(Request $request): JsonResponse
    {
        return new JsonResponse($this->cdr->calls($request->query->all()));
    }

    #[Route('/api/v1/cdr/calls/{id}/flow', name: 'captain_cdr_call_flow', methods: ['GET'], priority: 30)]
    public function flow(string $id): JsonResponse
    {
        return new JsonResponse($this->cdr->flow($id));
    }

    #[Route('/api/v1/cdr/calls/{id}/recording', name: 'captain_cdr_call_recording', methods: ['GET'], priority: 30)]
    public function recording(string $id): BinaryFileResponse
    {
        $audio = $this->cdr->recordingFile($id);
        $response = new BinaryFileResponse($audio['path']);
        $response->headers->set('Content-Type', $audio['mime']);
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_INLINE, $audio['filename']);

        return $response;
    }

    #[Route('/api/v1/cdr/calls/{id}', name: 'captain_cdr_call', methods: ['GET'], priority: 20)]
    public function call(string $id): JsonResponse
    {
        return new JsonResponse(['call' => $this->cdr->call($id)]);
    }

    #[Route('/api/v1/cdr/summary', name: 'captain_cdr_summary', methods: ['GET'], priority: 20)]
    public function summary(Request $request): JsonResponse
    {
        return new JsonResponse(['summary' => $this->cdr->summary($request->query->all())]);
    }

    #[Route('/api/v1/cdr/charts', name: 'captain_cdr_charts', methods: ['GET'], priority: 20)]
    public function charts(Request $request): JsonResponse
    {
        return new JsonResponse(['charts' => $this->cdr->charts($request->query->all())]);
    }

    #[Route('/api/v1/cdr/filters/dids', name: 'captain_cdr_filter_dids', methods: ['GET'], priority: 20)]
    public function dids(Request $request): JsonResponse
    {
        return new JsonResponse(['dids' => $this->cdr->filterDids($request->query->all())]);
    }

    #[Route('/api/v1/cdr/export', name: 'captain_cdr_export', methods: ['GET'], priority: 20)]
    public function export(Request $request): Response
    {
        $out = $this->cdr->export($request->query->all());

        return new Response($out['body'], 200, [
            'Content-Type' => $out['content_type'],
            'Content-Disposition' => 'attachment; filename="' . $out['filename'] . '"',
        ]);
    }

    #[Route('/api/v1/cdr/reports', name: 'captain_cdr_reports', methods: ['GET'])]
    public function reports(): JsonResponse
    {
        return new JsonResponse(['reports' => $this->cdr->reports()]);
    }

    #[Route('/api/v1/cdr/events', name: 'captain_cdr_events', methods: ['GET'])]
    public function events(): JsonResponse
    {
        return new JsonResponse(['events' => $this->cdr->events()]);
    }
}
