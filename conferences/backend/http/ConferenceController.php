<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Conferences\Http;

use CaptainPbx\Modules\Conferences\Service\ConferenceService;
use CaptainPbx\CaptainCore\Security\CsrfTokenManager;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

final class ConferenceController
{
    public function __construct(
        private readonly ConferenceService $service,
        private readonly CsrfTokenManager $csrf,
    ) {
    }

    #[Route('/api/v1/conferences', methods: ['GET'], priority: 20)]
    public function list(): JsonResponse
    {
        return new JsonResponse([
            'rooms' => $this->service->listRooms(),
            'directories' => $this->service->listDirectories(),
            'moh_classes' => $this->service->mohOptions(),
            'prompts' => $this->service->promptOptions(),
        ]);
    }

    #[Route('/api/v1/conferences/live', methods: ['GET'], priority: 30)]
    public function live(): JsonResponse
    {
        return new JsonResponse($this->service->live(false));
    }

    #[Route('/api/v1/portal/conferences/live', methods: ['GET'], priority: 20)]
    public function portalLive(): JsonResponse
    {
        return new JsonResponse($this->service->live(true));
    }

    #[Route('/api/v1/conferences/report', methods: ['GET'], priority: 30)]
    public function report(Request $request): JsonResponse
    {
        return new JsonResponse($this->service->report($request->query->all()));
    }

    #[Route('/api/v1/conferences/sessions/{id}/mix', methods: ['GET'], priority: 30)]
    public function mix(string $id): BinaryFileResponse
    {
        $file = $this->service->streamMix($id);
        $res = new BinaryFileResponse($file['path']);
        $res->headers->set('Content-Type', $file['mime']);
        $res->setContentDisposition('inline', $file['filename']);

        return $res;
    }

    #[Route('/api/v1/conferences', methods: ['POST'], priority: 20)]
    public function create(Request $request): JsonResponse
    {
        return new JsonResponse([
            'room' => $this->service->createRoom($request->toArray()),
            'csrf' => $this->csrf->token(),
        ], 201);
    }

    #[Route('/api/v1/conferences/{id}', methods: ['GET'], priority: 20)]
    public function get(string $id): JsonResponse
    {
        return new JsonResponse(['room' => $this->service->getRoom($id)]);
    }

    #[Route('/api/v1/conferences/{id}', methods: ['PATCH', 'PUT'], priority: 20)]
    public function update(string $id, Request $request): JsonResponse
    {
        return new JsonResponse([
            'room' => $this->service->updateRoom($id, $request->toArray()),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/conferences/{id}', methods: ['DELETE'], priority: 20)]
    public function delete(string $id): JsonResponse
    {
        $this->service->deleteRoom($id);

        return new JsonResponse(['ok' => true, 'csrf' => $this->csrf->token()]);
    }

    #[Route('/api/v1/conferences/{id}/acl', methods: ['PUT'], priority: 30)]
    public function acl(string $id, Request $request): JsonResponse
    {
        $rows = $request->toArray()['acl'] ?? [];
        if (!is_array($rows)) {
            $rows = [];
        }

        return new JsonResponse([
            'acl' => $this->service->saveAcl($id, $rows),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/conferences/{id}/actions', methods: ['POST'], priority: 30)]
    public function action(string $id, Request $request): JsonResponse
    {
        return new JsonResponse($this->service->action($id, $request->toArray()) + [
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/portal/conferences/{id}/actions', methods: ['POST'], priority: 20)]
    public function portalAction(string $id, Request $request): JsonResponse
    {
        return new JsonResponse($this->service->action($id, $request->toArray()) + [
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/conferences/directories', methods: ['POST'], priority: 30)]
    public function createDirectory(Request $request): JsonResponse
    {
        return new JsonResponse([
            'directory' => $this->service->saveDirectory(null, $request->toArray()),
            'csrf' => $this->csrf->token(),
        ], 201);
    }

    #[Route('/api/v1/conferences/directories/{id}', methods: ['PATCH', 'PUT'], priority: 30)]
    public function updateDirectory(string $id, Request $request): JsonResponse
    {
        return new JsonResponse([
            'directory' => $this->service->saveDirectory($id, $request->toArray()),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/conferences/directories/{id}', methods: ['DELETE'], priority: 30)]
    public function deleteDirectory(string $id): JsonResponse
    {
        $this->service->deleteDirectory($id);

        return new JsonResponse(['ok' => true, 'csrf' => $this->csrf->token()]);
    }
}
