<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CallingPolicy\Http;

use CaptainPbx\CaptainCore\Security\CsrfTokenManager;
use CaptainPbx\Modules\CallingPolicy\Service\CallingPolicyService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class CallingPolicyController
{
    public function __construct(
        private readonly CallingPolicyService $service,
        private readonly CsrfTokenManager $csrf,
    ) {
    }

    #[Route('/api/v1/calling-policy', methods: ['GET'])]
    public function list(): JsonResponse
    {
        return new JsonResponse([
            'policies' => $this->service->list(),
            'options' => $this->service->options(),
        ]);
    }

    #[Route('/api/v1/calling-policy/options', methods: ['GET'], priority: 20)]
    public function options(): JsonResponse
    {
        return new JsonResponse(['options' => $this->service->options()]);
    }

    #[Route('/api/v1/calling-policy-analytics', methods: ['GET'], priority: 20)]
    #[Route('/api/v1/calling-policy/usage', methods: ['GET'], priority: 19)]
    public function usage(Request $request): JsonResponse
    {
        $q = $request->query;
        return new JsonResponse([
            'report' => $this->service->usageReport(
                $q->get('from'),
                $q->get('to'),
                $q->get('event_type'),
                max(1, min(500, (int) $q->get('limit', 100))),
            ),
        ]);
    }

    #[Route('/api/v1/calling-policy-analytics/export', methods: ['GET'], priority: 25)]
    #[Route('/api/v1/calling-policy/usage/export', methods: ['GET'], priority: 24)]
    public function export(Request $request): Response
    {
        $q = $request->query;
        $csv = $this->service->exportCsv($q->get('from'), $q->get('to'), $q->get('event_type'));
        return new Response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="calling-policy-analytics.csv"',
        ]);
    }

    #[Route('/api/v1/calling-policy/from-starter', methods: ['POST'], priority: 20)]
    public function fromStarter(Request $request): JsonResponse
    {
        return new JsonResponse([
            'policy' => $this->service->createFromStarter($request->toArray()),
            'csrf' => $this->csrf->token(),
        ], 201);
    }

    #[Route('/api/v1/calling-policy/{id}/members', methods: ['POST'], priority: 15)]
    public function syncMembers(string $id, Request $request): JsonResponse
    {
        $body = $request->toArray();
        $this->service->syncMembers(
            $id,
            (string) ($body['kind'] ?? 'outside'),
            is_array($body['extension_ids'] ?? null) ? array_map('strval', $body['extension_ids']) : [],
            is_array($body['team_ids'] ?? null) ? array_map('strval', $body['team_ids']) : [],
        );
        return new JsonResponse(['ok' => true, 'csrf' => $this->csrf->token()]);
    }

    #[Route('/api/v1/calling-policy', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        return new JsonResponse([
            'policy' => $this->service->create($request->toArray()),
            'csrf' => $this->csrf->token(),
        ], 201);
    }

    #[Route('/api/v1/calling-policy/{id}', methods: ['GET'])]
    public function get(string $id): JsonResponse
    {
        return new JsonResponse(['policy' => $this->service->get($id)]);
    }

    #[Route('/api/v1/calling-policy/{id}', methods: ['PATCH'])]
    public function update(string $id, Request $request): JsonResponse
    {
        return new JsonResponse([
            'policy' => $this->service->update($id, $request->toArray()),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/calling-policy/{id}', methods: ['DELETE'])]
    public function delete(string $id): JsonResponse
    {
        $this->service->delete($id);
        return new JsonResponse(['ok' => true, 'csrf' => $this->csrf->token()]);
    }

    #[Route('/api/v1/calling-policy/pin-lists', methods: ['POST'], priority: 15)]
    public function createPin(Request $request): JsonResponse
    {
        return new JsonResponse([
            'pin_list' => $this->service->createPinList($request->toArray()),
            'csrf' => $this->csrf->token(),
        ], 201);
    }

    #[Route('/api/v1/calling-policy/pin-lists/{id}', methods: ['PATCH'], priority: 15)]
    public function updatePin(string $id, Request $request): JsonResponse
    {
        return new JsonResponse([
            'pin_list' => $this->service->updatePinList($id, $request->toArray()),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/calling-policy/pin-lists/{id}', methods: ['DELETE'], priority: 15)]
    public function deletePin(string $id): JsonResponse
    {
        $this->service->deletePinList($id);
        return new JsonResponse(['ok' => true, 'csrf' => $this->csrf->token()]);
    }

    #[Route('/api/v1/calling-policy/account-lists', methods: ['POST'], priority: 15)]
    public function createAcct(Request $request): JsonResponse
    {
        return new JsonResponse([
            'account_list' => $this->service->createAccountList($request->toArray()),
            'csrf' => $this->csrf->token(),
        ], 201);
    }

    #[Route('/api/v1/calling-policy/account-lists/{id}', methods: ['PATCH'], priority: 15)]
    public function updateAcct(string $id, Request $request): JsonResponse
    {
        return new JsonResponse([
            'account_list' => $this->service->updateAccountList($id, $request->toArray()),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/calling-policy/account-lists/{id}', methods: ['DELETE'], priority: 15)]
    public function deleteAcct(string $id): JsonResponse
    {
        $this->service->deleteAccountList($id);
        return new JsonResponse(['ok' => true, 'csrf' => $this->csrf->token()]);
    }

    #[Route('/api/v1/calling-policy/assign/extension/{id}', methods: ['POST'], priority: 15)]
    public function assignExt(string $id, Request $request): JsonResponse
    {
        $this->service->assignExtension($id, $request->toArray());
        return new JsonResponse(['ok' => true, 'csrf' => $this->csrf->token()]);
    }

    #[Route('/api/v1/calling-policy/assign/team/{id}', methods: ['POST'], priority: 15)]
    public function assignTeam(string $id, Request $request): JsonResponse
    {
        $this->service->assignTeam($id, $request->toArray());
        return new JsonResponse(['ok' => true, 'csrf' => $this->csrf->token()]);
    }
}
