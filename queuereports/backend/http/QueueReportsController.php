<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Queuereports\Http;

use CaptainPbx\CaptainCore\Queue\QueueFacts;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;
use CaptainPbx\Modules\Queuereports\Service\QueueReportsService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class QueueReportsController
{
    public function __construct(
        private readonly QueueReportsService $reports,
        private readonly QueueFacts $facts,
        private readonly CurrentTenant $current,
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
    ) {
    }

    #[Route('/api/v1/queue-analytics/templates', methods: ['GET'], priority: 24)]
    #[Route('/api/v1/queue-reports/templates', methods: ['GET'], priority: 23)]
    public function templates(): JsonResponse
    {
        return new JsonResponse($this->reports->templates());
    }

    #[Route('/api/v1/queue-analytics/performance', methods: ['GET'], priority: 22)]
    #[Route('/api/v1/queue-reports/performance', methods: ['GET'], priority: 21)]
    public function performance(Request $request): JsonResponse
    {
        return new JsonResponse($this->reports->report($request->query->all()));
    }

    #[Route('/api/v1/queue-analytics/export', methods: ['GET'], priority: 20)]
    #[Route('/api/v1/queue-reports/export', methods: ['GET'], priority: 19)]
    public function export(Request $request): Response
    {
        $out = $this->reports->export($request->query->all());

        return new Response($out['body'], 200, [
            'Content-Type' => $out['content_type'],
            'Content-Disposition' => 'attachment; filename="' . $out['filename'] . '"',
        ]);
    }

    #[Route('/api/v1/queue-analytics/summary', methods: ['GET'], priority: 18)]
    #[Route('/api/v1/queue-reports/summary', methods: ['GET'], priority: 17)]
    public function summary(): JsonResponse
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'queuereports.read');
        $ctx = $this->current->requireTenant();
        $pause = $this->facts->pauseSummary($ctx);

        return new JsonResponse([
            'summary' => $this->facts->summary($ctx),
            'pause' => $pause,
            'calls' => $this->facts->callFacts($ctx, 200),
        ]);
    }
}
