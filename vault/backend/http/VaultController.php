<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Vault\Http;

use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use CaptainPbx\CaptainCore\Security\CsrfTokenManager;
use CaptainPbx\Modules\Vault\Service\VaultAlertService;
use CaptainPbx\Modules\Vault\Service\VaultDestinationService;
use CaptainPbx\Modules\Vault\Service\VaultRunService;
use CaptainPbx\Modules\Vault\Service\VaultScheduleService;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;

final class VaultController
{
    public function __construct(
        private readonly VaultDestinationService $destinations,
        private readonly VaultRunService $runs,
        private readonly VaultScheduleService $schedules,
        private readonly VaultAlertService $alerts,
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
        private readonly CsrfTokenManager $csrf,
    ) {
    }

    #[Route('/api/v1/vault/packs', methods: ['GET'], priority: 20)]
    public function packs(): JsonResponse
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'vault.read');

        return new JsonResponse(['packs' => $this->runs->packs()]);
    }

    #[Route('/api/v1/vault/destinations', methods: ['GET'], priority: 20)]
    public function listDestinations(): JsonResponse
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'vault.read');

        return new JsonResponse(['destinations' => $this->destinations->list()]);
    }

    #[Route('/api/v1/vault/destinations', methods: ['POST'], priority: 20)]
    public function createDestination(Request $request): JsonResponse
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'vault.write');

        return new JsonResponse([
            'destination' => $this->destinations->create($request->toArray()),
            'csrf' => $this->csrf->token(),
        ], 201);
    }

    #[Route('/api/v1/vault/destinations/{id}', methods: ['PATCH', 'PUT'], priority: 20, requirements: ['id' => '[0-9A-HJKMNP-TV-Z]{26}'])]
    public function updateDestination(string $id, Request $request): JsonResponse
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'vault.write');

        return new JsonResponse([
            'destination' => $this->destinations->update($id, $request->toArray()),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/vault/destinations/{id}', methods: ['DELETE'], priority: 20, requirements: ['id' => '[0-9A-HJKMNP-TV-Z]{26}'])]
    public function deleteDestination(string $id): JsonResponse
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'vault.write');
        $this->destinations->delete($id);

        return new JsonResponse(['ok' => true, 'csrf' => $this->csrf->token()]);
    }

    #[Route('/api/v1/vault/destinations/{id}/test', methods: ['POST'], priority: 20, requirements: ['id' => '[0-9A-HJKMNP-TV-Z]{26}'])]
    public function testDestination(string $id): JsonResponse
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'vault.write');
        $result = $this->destinations->test($id);
        if (empty($result['ok'])) {
            $dest = $this->destinations->get($id);
            $this->alerts->destinationTestFailed($id, (string) $dest['name'], (string) ($result['error'] ?? 'failed'));
        }

        return new JsonResponse(['test' => $result, 'csrf' => $this->csrf->token()]);
    }

    #[Route('/api/v1/vault/runs', methods: ['GET'], priority: 20)]
    public function listRuns(): JsonResponse
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'vault.read');

        return new JsonResponse(['runs' => $this->runs->listRuns()]);
    }

    #[Route('/api/v1/vault/runs/{id}', methods: ['GET'], priority: 20, requirements: ['id' => '[0-9A-HJKMNP-TV-Z]{26}'])]
    public function getRun(string $id): JsonResponse
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'vault.read');

        return new JsonResponse(['run' => $this->runs->getRun($id)]);
    }

    #[Route('/api/v1/vault/runs/{id}/logs', methods: ['GET'], priority: 20, requirements: ['id' => '[0-9A-HJKMNP-TV-Z]{26}'])]
    public function runLogs(string $id): JsonResponse
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'vault.read');

        return new JsonResponse($this->runs->getLogs($id));
    }

    #[Route('/api/v1/vault/runs', methods: ['DELETE'], priority: 20)]
    public function deleteRuns(Request $request): JsonResponse
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'vault.write');
        $payload = $request->toArray();
        $ids = $payload['ids'] ?? null;
        if (!is_array($ids)) {
            $ids = [];
        }
        /** @var list<string> $clean */
        $clean = [];
        foreach ($ids as $id) {
            if (is_string($id) && $id !== '') {
                $clean[] = $id;
            }
        }

        return new JsonResponse([
            ...$this->runs->deleteRuns($clean),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/vault/runs/{id}', methods: ['DELETE'], priority: 20, requirements: ['id' => '[0-9A-HJKMNP-TV-Z]{26}'])]
    public function deleteRun(string $id): JsonResponse
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'vault.write');

        return new JsonResponse([
            ...$this->runs->deleteRuns([$id]),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/vault/backup', methods: ['POST'], priority: 20)]
    public function backup(Request $request): JsonResponse
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'vault.write');
        $payload = $request->toArray();
        $destinationId = (string) ($payload['destination_id'] ?? '');
        $packs = $payload['packs'] ?? null;
        if (!is_array($packs)) {
            $packs = null;
        }
        $historyDays = isset($payload['history_days']) ? (int) $payload['history_days'] : 30;

        return new JsonResponse([
            'run' => $this->runs->queueBackup($destinationId, $packs, 'manual', $historyDays),
            'csrf' => $this->csrf->token(),
        ], 202);
    }

    #[Route('/api/v1/vault/restore', methods: ['POST'], priority: 20)]
    public function restore(Request $request): JsonResponse
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'vault.write');
        $payload = $request->toArray();
        $packs = $payload['packs'] ?? null;
        if (!is_array($packs)) {
            $packs = null;
        }

        return new JsonResponse([
            'run' => $this->runs->queueRestore(
                (string) ($payload['destination_id'] ?? ''),
                (string) ($payload['remote_prefix'] ?? ''),
                $packs,
                (string) ($payload['mode'] ?? 'replace'),
            ),
            'csrf' => $this->csrf->token(),
        ], 202);
    }

    #[Route('/api/v1/vault/remote', methods: ['GET'], priority: 20)]
    public function listRemote(Request $request): JsonResponse
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'vault.read');
        $destinationId = (string) $request->query->get('destination_id', '');

        return new JsonResponse(['runs' => $this->runs->listRemote($destinationId)]);
    }

    #[Route('/api/v1/vault/remote/download', methods: ['GET'], priority: 20)]
    public function downloadRemote(Request $request): BinaryFileResponse
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'vault.read');
        $artifact = $this->runs->downloadRemote(
            (string) $request->query->get('destination_id', ''),
            (string) $request->query->get('remote_prefix', ''),
        );
        $response = new BinaryFileResponse($artifact['path']);
        $response->headers->set('Content-Type', 'application/zip');
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $artifact['filename']);
        $response->deleteFileAfterSend(true);

        return $response;
    }

    #[Route('/api/v1/vault/remote', methods: ['DELETE'], priority: 20)]
    public function deleteRemote(Request $request): JsonResponse
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'vault.write');
        $payload = $request->toArray();
        $result = $this->runs->deleteRemote(
            (string) ($payload['destination_id'] ?? ''),
            (string) ($payload['remote_prefix'] ?? ''),
        );

        return new JsonResponse([...$result, 'csrf' => $this->csrf->token()]);
    }

    #[Route('/api/v1/vault/schedules', methods: ['GET'], priority: 20)]
    public function listSchedules(): JsonResponse
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'vault.read');

        return new JsonResponse(['schedules' => $this->schedules->list()]);
    }

    #[Route('/api/v1/vault/schedules', methods: ['POST'], priority: 20)]
    public function createSchedule(Request $request): JsonResponse
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'vault.write');

        return new JsonResponse([
            'schedule' => $this->schedules->create($request->toArray()),
            'csrf' => $this->csrf->token(),
        ], 201);
    }

    #[Route('/api/v1/vault/schedules/{id}', methods: ['PATCH', 'PUT'], priority: 20, requirements: ['id' => '[0-9A-HJKMNP-TV-Z]{26}'])]
    public function updateSchedule(string $id, Request $request): JsonResponse
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'vault.write');

        return new JsonResponse([
            'schedule' => $this->schedules->update($id, $request->toArray()),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/vault/schedules/{id}', methods: ['DELETE'], priority: 20, requirements: ['id' => '[0-9A-HJKMNP-TV-Z]{26}'])]
    public function deleteSchedule(string $id): JsonResponse
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'vault.write');
        $this->schedules->delete($id);

        return new JsonResponse(['ok' => true, 'csrf' => $this->csrf->token()]);
    }
}
