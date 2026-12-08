<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Http;

use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use CaptainPbx\CaptainCore\Security\CsrfTokenManager;
use CaptainPbx\Modules\CaptainImport\Ingest\ChunkedUploadStore;
use CaptainPbx\Modules\CaptainImport\Service\ImportApplyService;
use CaptainPbx\Modules\CaptainImport\Service\ImportDecisionService;
use CaptainPbx\Modules\CaptainImport\Service\ImportJobService;
use CaptainPbx\Modules\CaptainImport\Service\ImportMapService;
use CaptainPbx\Modules\CaptainImport\Service\ImportScanService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

final class ImportJobController
{
    public function __construct(
        private readonly ImportJobService $jobs,
        private readonly ImportScanService $scan,
        private readonly ImportMapService $map,
        private readonly ImportApplyService $apply,
        private readonly ImportDecisionService $decisions,
        private readonly ChunkedUploadStore $uploads,
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
        private readonly CsrfTokenManager $csrf,
    ) {
    }

    #[Route('/api/v1/captainimport/jobs', methods: ['GET'], priority: 20)]
    public function list(): JsonResponse
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'captainimport.read');

        return new JsonResponse(['jobs' => $this->jobs->list()]);
    }

    #[Route('/api/v1/captainimport/jobs', methods: ['POST'], priority: 20)]
    public function create(): JsonResponse
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'captainimport.write');

        return new JsonResponse(['job' => $this->jobs->create(), 'csrf' => $this->csrf->token()], 201);
    }

    #[Route('/api/v1/captainimport/jobs/{id}', methods: ['GET'], priority: 20, requirements: ['id' => '[0-9A-HJKMNP-TV-Z]{26}'])]
    public function get(string $id): JsonResponse
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'captainimport.read');

        return new JsonResponse(['job' => $this->jobs->get($id)]);
    }

    #[Route('/api/v1/captainimport/jobs/{id}/cancel', methods: ['POST'], priority: 20, requirements: ['id' => '[0-9A-HJKMNP-TV-Z]{26}'])]
    public function cancel(string $id): JsonResponse
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'captainimport.write');

        return new JsonResponse(['job' => $this->jobs->cancel($id), 'csrf' => $this->csrf->token()]);
    }

    #[Route('/api/v1/captainimport/jobs/{id}/uploads', methods: ['POST'], priority: 20, requirements: ['id' => '[0-9A-HJKMNP-TV-Z]{26}'])]
    public function startUpload(string $id, Request $request): JsonResponse
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'captainimport.write');
        $payload = $request->toArray();

        return new JsonResponse([
            'upload' => $this->uploads->start(
                $id,
                (string) ($payload['filename'] ?? 'backup.bin'),
                (int) ($payload['size'] ?? 0),
                isset($payload['chunk_size']) ? (int) $payload['chunk_size'] : null,
                isset($payload['fingerprint']) ? (string) $payload['fingerprint'] : null,
            ),
            'csrf' => $this->csrf->token(),
        ], 201);
    }

    #[Route('/api/v1/captainimport/uploads/{id}', methods: ['GET'], priority: 20, requirements: ['id' => '[0-9A-HJKMNP-TV-Z]{26}'])]
    public function getUpload(string $id): JsonResponse
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'captainimport.read');

        return new JsonResponse(['upload' => $this->uploads->get($id)]);
    }

    #[Route('/api/v1/captainimport/uploads/{id}/chunks/{index}', methods: ['PUT'], priority: 20, requirements: ['id' => '[0-9A-HJKMNP-TV-Z]{26}', 'index' => '\d+'])]
    public function putChunk(string $id, string $index, Request $request): JsonResponse
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'captainimport.write');
        $sha = (string) $request->headers->get('X-Chunk-Sha256', '');
        $body = $request->getContent(true);
        if (!is_resource($body)) {
            $body = fopen('php://memory', 'r+b');
            if ($body === false) {
                throw new \RuntimeException('upload_unwritable');
            }
            fwrite($body, $request->getContent());
            rewind($body);
        }

        return new JsonResponse([
            'upload' => $this->uploads->putChunk($id, (int) $index, $body, $sha),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/captainimport/uploads/{id}/complete', methods: ['POST'], priority: 20, requirements: ['id' => '[0-9A-HJKMNP-TV-Z]{26}'])]
    public function completeUpload(string $id): JsonResponse
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'captainimport.write');

        return new JsonResponse([
            'upload' => $this->uploads->complete($id),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/captainimport/inbox', methods: ['GET'], priority: 20)]
    public function inbox(): JsonResponse
    {
        $identity = $this->session->requireIdentity();
        $this->authorizer->authorize($identity, 'captainimport.read');
        if (!$identity->isPlatformAdmin) {
            throw new \CaptainPbx\CaptainCore\Security\AccessDeniedException('captainimport.write');
        }

        return new JsonResponse(['files' => $this->uploads->inbox()]);
    }

    #[Route('/api/v1/captainimport/jobs/{id}/scan', methods: ['POST'], priority: 20, requirements: ['id' => '[0-9A-HJKMNP-TV-Z]{26}'])]
    public function scan(string $id, Request $request): JsonResponse
    {
        $identity = $this->session->requireIdentity();
        $this->authorizer->authorize($identity, 'captainimport.write');
        $payload = $request->toArray();
        $queued = $this->scan->enqueue(
            $id,
            (string) ($payload['source'] ?? ''),
            isset($payload['file']) ? (string) $payload['file'] : null,
            $identity,
        );

        return new JsonResponse([
            'job' => $this->jobs->get($id),
            'run_id' => $queued['run_id'],
            'csrf' => $this->csrf->token(),
        ], 202);
    }

    #[Route('/api/v1/captainimport/jobs/{id}/steps/{step}/map', methods: ['POST'], priority: 20, requirements: ['id' => '[0-9A-HJKMNP-TV-Z]{26}', 'step' => 'teams|people|desks|contacts|favorites'])]
    public function mapStep(string $id, string $step): JsonResponse
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'captainimport.write');
        $mapped = $this->map->mapStep($id, $step);

        return new JsonResponse([
            'job' => $this->jobs->get($id),
            'mapped' => $mapped,
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/captainimport/jobs/{id}/items', methods: ['GET'], priority: 20, requirements: ['id' => '[0-9A-HJKMNP-TV-Z]{26}'])]
    public function items(string $id, Request $request): JsonResponse
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'captainimport.read');

        $page = $this->jobs->listItems(
            $id,
            (string) $request->query->get('step', ''),
            (int) $request->query->get('page', 1),
            (int) $request->query->get('per_page', 50),
            (string) $request->query->get('status', ''),
            (string) $request->query->get('q', ''),
        );

        return new JsonResponse($page);
    }

    #[Route('/api/v1/captainimport/jobs/{id}/steps/{step}/approve', methods: ['POST'], priority: 20, requirements: ['id' => '[0-9A-HJKMNP-TV-Z]{26}', 'step' => '[a-z_]+'])]
    public function approve(string $id, string $step): JsonResponse
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'captainimport.write');

        return new JsonResponse([
            'job' => $this->jobs->approve($id, $step),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/captainimport/jobs/{id}/steps/{step}/validate', methods: ['POST'], priority: 20, requirements: ['id' => '[0-9A-HJKMNP-TV-Z]{26}', 'step' => '[a-z_]+'])]
    public function validate(string $id, string $step): JsonResponse
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'captainimport.write');

        return new JsonResponse($this->apply->validateStep($id, $step) + ['csrf' => $this->csrf->token()]);
    }

    #[Route('/api/v1/captainimport/jobs/{id}/steps/{step}/retry', methods: ['POST'], priority: 20, requirements: ['id' => '[0-9A-HJKMNP-TV-Z]{26}', 'step' => '[a-z_]+'])]
    public function retry(string $id, string $step): JsonResponse
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'captainimport.write');

        return new JsonResponse([
            'job' => $this->jobs->retry($id, $step),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/captainimport/jobs/{id}/steps/{step}/undo', methods: ['POST'], priority: 20, requirements: ['id' => '[0-9A-HJKMNP-TV-Z]{26}', 'step' => '[a-z_]+'])]
    public function undo(string $id, string $step): JsonResponse
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'captainimport.write');

        return new JsonResponse([
            'job' => $this->jobs->undo($id, $step),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/captainimport/jobs/{id}/decisions', methods: ['POST'], priority: 20, requirements: ['id' => '[0-9A-HJKMNP-TV-Z]{26}'])]
    public function saveDecision(string $id, Request $request): JsonResponse
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'captainimport.write');
        $payload = $request->toArray();

        return new JsonResponse([
            'decision' => $this->decisions->save($id, (string) ($payload['source_key'] ?? ''), $payload),
            'csrf' => $this->csrf->token(),
        ]);
    }
}
