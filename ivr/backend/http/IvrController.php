<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Ivr\Http;

use CaptainPbx\Modules\Ivr\Service\IvrPathEventService;
use CaptainPbx\Modules\Ivr\Service\IvrReportService;
use CaptainPbx\Modules\Ivr\Service\IvrService;
use CaptainPbx\CaptainCore\Security\CsrfTokenManager;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

final class IvrController
{
    public function __construct(
        private readonly IvrService $ivr,
        private readonly IvrPathEventService $paths,
        private readonly IvrReportService $reports,
        private readonly CsrfTokenManager $csrf,
    ) {
    }

    #[Route('/api/v1/ivr/flows', methods: ['GET'])]
    public function list(): JsonResponse
    {
        return new JsonResponse(['flows' => $this->ivr->list()]);
    }

    #[Route('/api/v1/ivr/flows', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        return new JsonResponse(['flow' => $this->ivr->create($request->toArray()), 'csrf' => $this->csrf->token()], 201);
    }

    #[Route('/api/v1/ivr/steps', methods: ['GET'])]
    public function steps(): JsonResponse
    {
        return new JsonResponse(['steps' => $this->ivr->steps()]);
    }

    #[Route('/api/v1/ivr/flows/{id}', methods: ['GET'])]
    public function get(string $id): JsonResponse
    {
        return new JsonResponse(['flow' => $this->ivr->get($id)]);
    }

    #[Route('/api/v1/ivr/flows/{id}', methods: ['PATCH', 'PUT'])]
    public function updateMeta(string $id, Request $request): JsonResponse
    {
        return new JsonResponse(['flow' => $this->ivr->updateMeta($id, $request->toArray()), 'csrf' => $this->csrf->token()]);
    }

    #[Route('/api/v1/ivr/flows/{id}/graph', methods: ['PUT'])]
    public function saveGraph(string $id, Request $request): JsonResponse
    {
        return new JsonResponse(['flow' => $this->ivr->saveGraph($id, $request->toArray()), 'csrf' => $this->csrf->token()]);
    }

    #[Route('/api/v1/ivr/flows/{id}/publish', methods: ['POST'])]
    public function publish(string $id): JsonResponse
    {
        return new JsonResponse(['flow' => $this->ivr->publish($id), 'csrf' => $this->csrf->token()]);
    }

    #[Route('/api/v1/ivr/flows/{id}', methods: ['DELETE'])]
    public function delete(string $id): JsonResponse
    {
        $this->ivr->delete($id);

        return new JsonResponse(['ok' => true, 'csrf' => $this->csrf->token()]);
    }

    #[Route('/api/v1/ivr/path-events', methods: ['GET'], priority: 10)]
    public function pathEvents(Request $request): JsonResponse
    {
        $flowId = $request->query->get('flow_id');
        $linkedid = $request->query->get('linkedid');

        return new JsonResponse([
            'events' => $this->paths->list(
                is_string($flowId) ? $flowId : null,
                is_string($linkedid) ? $linkedid : null,
                max(1, min(500, (int) $request->query->get('limit', 100))),
            ),
        ]);
    }

    #[Route('/api/v1/ivr/reports/templates', methods: ['GET'], priority: 20)]
    public function reportTemplates(): JsonResponse
    {
        return new JsonResponse(['templates' => $this->reports->templates()]);
    }

    #[Route('/api/v1/ivr/reports/summary', methods: ['GET'], priority: 20)]
    public function reportSummary(Request $request): JsonResponse
    {
        return new JsonResponse(['summary' => $this->reports->summary($request->query->all())]);
    }

    #[Route('/api/v1/ivr/reports/digits', methods: ['GET'], priority: 20)]
    public function reportDigits(Request $request): JsonResponse
    {
        return new JsonResponse(['digits' => $this->reports->digits($request->query->all())]);
    }

    #[Route('/api/v1/ivr/reports/funnel', methods: ['GET'], priority: 20)]
    public function reportFunnel(Request $request): JsonResponse
    {
        return new JsonResponse(['funnel' => $this->reports->funnel($request->query->all())]);
    }

    #[Route('/api/v1/ivr/reports/paths', methods: ['GET'], priority: 20)]
    public function reportPaths(Request $request): JsonResponse
    {
        return new JsonResponse(['paths' => $this->reports->paths($request->query->all())]);
    }

    #[Route('/api/v1/ivr/reports/timing', methods: ['GET'], priority: 20)]
    public function reportTiming(Request $request): JsonResponse
    {
        return new JsonResponse(['timing' => $this->reports->timing($request->query->all())]);
    }

    #[Route('/api/v1/ivr/reports/exits', methods: ['GET'], priority: 20)]
    public function reportExits(Request $request): JsonResponse
    {
        return new JsonResponse(['exits' => $this->reports->exits($request->query->all())]);
    }

    #[Route('/api/v1/ivr/reports/sessions', methods: ['GET'], priority: 20)]
    public function reportSessions(Request $request): JsonResponse
    {
        return new JsonResponse($this->reports->sessions($request->query->all()));
    }

    #[Route('/api/v1/ivr/reports/path', methods: ['GET'], priority: 20)]
    public function reportPath(Request $request): JsonResponse
    {
        $linked = $request->query->get('linkedid');
        $session = $request->query->get('session_id');

        return new JsonResponse([
            'steps' => $this->reports->path(
                is_string($linked) ? $linked : null,
                is_string($session) ? $session : null,
            ),
        ]);
    }
}
