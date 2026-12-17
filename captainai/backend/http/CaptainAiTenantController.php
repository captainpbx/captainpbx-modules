<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainAi\Http;

use CaptainPbx\CaptainCore\Media\TranscriptLookup;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;
use CaptainPbx\Modules\CaptainAi\Service\CaptainAiInsightsService;
use CaptainPbx\Modules\CaptainAi\Service\CaptainAiTenantService;
use CaptainPbx\Modules\CaptainAi\Service\CaptainAiUsageService;
use RuntimeException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class CaptainAiTenantController
{
    public function __construct(
        private readonly CaptainAiTenantService $tenant,
        private readonly CaptainAiInsightsService $insights,
        private readonly TranscriptLookup $transcripts,
        private readonly CaptainAiUsageService $usage,
        private readonly CurrentTenant $current,
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
    ) {
    }

    #[Route('/api/v1/captainai/tenant/status', methods: ['GET'], priority: 20)]
    public function status(): JsonResponse
    {
        $this->auth();

        return new JsonResponse($this->tenant->status());
    }

    #[Route('/api/v1/captainai/tenant/settings', methods: ['PUT'], priority: 20)]
    public function settings(Request $request): JsonResponse
    {
        $this->authWrite();

        return new JsonResponse($this->tenant->saveSettings($request->toArray()));
    }

    #[Route('/api/v1/captainai/tenant/people', methods: ['GET'], priority: 20)]
    public function people(Request $request): JsonResponse
    {
        $this->auth();
        $page = max(1, (int) $request->query->get('page', 1));
        $perPage = max(10, min(200, (int) $request->query->get('per_page', 50)));
        $q = trim((string) $request->query->get('q', ''));
        $view = (string) $request->query->get('view', 'all');

        return new JsonResponse($this->tenant->listPeoplePage($q, $view, $page, $perPage));
    }

    #[Route('/api/v1/captainai/tenant/people/bulk', methods: ['PUT'], priority: 25)]
    public function bulkPeople(Request $request): JsonResponse
    {
        $this->authWrite();
        try {
            return new JsonResponse($this->tenant->bulkPeople($request->toArray()));
        } catch (RuntimeException $e) {
            return new JsonResponse(['error' => 'conflict', 'message' => $e->getMessage()], 409);
        }
    }

    #[Route('/api/v1/captainai/tenant/people/{userId}', methods: ['PUT'], priority: 20, requirements: ['userId' => '[0-9A-HJKMNP-TV-Z]{26}'])]
    public function savePerson(string $userId, Request $request): JsonResponse
    {
        $this->authWrite();

        return new JsonResponse(['person' => $this->tenant->savePerson($userId, $request->toArray())]);
    }

    #[Route('/api/v1/captainai/tenant/conversations', methods: ['GET'], priority: 20)]
    public function conversations(Request $request): JsonResponse
    {
        $this->auth();

        return new JsonResponse([
            'conversations' => $this->tenant->listConversations(
                $request->query->getString('kind') ?: null,
                $request->query->getString('sentiment') ?: null,
            ),
        ]);
    }

    #[Route('/api/v1/captainai/tenant/conversations/{id}', methods: ['GET'], priority: 20, requirements: ['id' => '[0-9A-HJKMNP-TV-Z]{26}'])]
    public function conversation(string $id): JsonResponse
    {
        $this->auth();

        return new JsonResponse($this->tenant->conversationDetail($id));
    }

    #[Route('/api/v1/captainai/tenant/conversations', methods: ['DELETE'], priority: 30)]
    public function deleteConversations(Request $request): JsonResponse
    {
        $this->authWrite();
        $body = $request->toArray();
        $ids = $body['ids'] ?? [];
        if (!is_array($ids)) {
            return new JsonResponse(['error' => 'invalid', 'message' => 'ids must be a list'], 422);
        }

        return new JsonResponse($this->tenant->deleteActivity($ids));
    }

    #[Route('/api/v1/captainai/tenant/conversations/{id}/transcript.pdf', methods: ['GET'], priority: 25, requirements: ['id' => '[0-9A-HJKMNP-TV-Z]{26}'])]
    public function downloadTranscriptPdf(string $id): Response
    {
        $this->auth();
        try {
            $file = $this->tenant->transcriptPdf($id);
        } catch (RuntimeException $e) {
            return new JsonResponse(['error' => 'not_found', 'message' => $e->getMessage()], 404);
        }

        return new Response($file['bytes'], 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="' . $file['filename'] . '"',
            'Cache-Control' => 'no-store',
        ]);
    }

    #[Route('/api/v1/captainai/tenant/conversations/{id}/transcript.json', methods: ['GET'], priority: 25, requirements: ['id' => '[0-9A-HJKMNP-TV-Z]{26}'])]
    public function downloadTranscript(string $id): Response
    {
        $this->auth();
        try {
            $file = $this->tenant->transcriptDownload($id);
        } catch (RuntimeException $e) {
            return new JsonResponse(['error' => 'not_found', 'message' => $e->getMessage()], 404);
        }

        return new Response($file['json'], 200, [
            'Content-Type' => 'application/json',
            'Content-Disposition' => 'attachment; filename="' . $file['filename'] . '"',
            'Cache-Control' => 'no-store',
        ]);
    }

    #[Route('/api/v1/captainai/tenant/transcripts', methods: ['GET'], priority: 20)]
    public function transcripts(Request $request): JsonResponse
    {
        $this->auth();

        return new JsonResponse($this->insights->transcripts($this->tenant->entitledTenantId(), [
            'days' => $request->query->getInt('days', 30),
            'kind' => $request->query->getString('kind'),
            'mood' => $request->query->getString('mood'),
            'failed' => $request->query->getBoolean('failed'),
            'q' => $request->query->getString('q'),
            'from' => $request->query->getString('from'),
            'to' => $request->query->getString('to'),
        ], $request->query->getInt('page', 1), max(1, min(100, $request->query->getInt('per_page', 25)))));
    }

    #[Route('/api/v1/captainai/tenant/transcripts/report', methods: ['GET'], priority: 25)]
    public function transcriptsReport(Request $request): JsonResponse
    {
        $this->auth();

        return new JsonResponse($this->insights->report($this->tenant->entitledTenantId(), $request->query->getInt('days', 30)));
    }

    #[Route('/api/v1/captainai/tenant/usage', methods: ['GET'], priority: 20)]
    public function usage(Request $request): JsonResponse
    {
        $this->auth();
        $tenantId = $this->tenant->entitledTenantId();

        return new JsonResponse($this->usage->report(
            $tenantId,
            $request->query->all(),
            (int) $request->query->get('page', 1),
            (int) $request->query->get('per_page', 50),
        ));
    }

    #[Route('/api/v1/captainai/tenant/usage.csv', methods: ['GET'], priority: 25)]
    public function usageCsv(Request $request): Response
    {
        $this->auth();

        return new Response($this->usage->csv($this->tenant->entitledTenantId(), $request->query->all()), 200, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="ai-usage.csv"',
            'Cache-Control' => 'no-store',
        ]);
    }

    /** Transcript lookup used by playback surfaces. */
    #[Route('/api/v1/captainai/transcript', methods: ['GET'], priority: 20)]
    public function transcript(Request $request): JsonResponse
    {
        $identity = $this->session->requireIdentity();
        // Admin (Captain AI / recordings / voicemail) or portal session - ownership enforced by media APIs.
        try {
            $this->authorizer->authorize($identity, 'captainai.read');
        } catch (\Throwable) {
            try {
                $this->authorizer->authorize($identity, 'recordings.read');
            } catch (\Throwable) {
                try {
                    $this->authorizer->authorize($identity, 'voicemail.read');
                } catch (\Throwable) {
                    $this->authorizer->authorize($identity, 'portal.read');
                }
            }
        }
        $tenantId = $this->current->requireTenant()->tenantId();
        $sourceType = $request->query->getString('source_type');
        $sourceId = $request->query->getString('source_id');
        if ($sourceType === '' || $sourceId === '') {
            return new JsonResponse(['transcript' => null]);
        }

        return new JsonResponse([
            'transcript' => $this->transcripts->get($tenantId, $sourceType, $sourceId),
        ]);
    }

    private function auth(): void
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'captainai.read');
    }

    private function authWrite(): void
    {
        // CSRF is enforced globally by CsrfSubscriber for cookie sessions.
        $this->authorizer->authorize($this->session->requireIdentity(), 'captainai.write');
    }
}
