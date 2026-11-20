<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Bulk\Http;

use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use CaptainPbx\CaptainCore\Security\CsrfTokenManager;
use CaptainPbx\Modules\Bulk\Service\BulkService;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;

final class BulkController
{
    public function __construct(
        private readonly BulkService $bulk,
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
        private readonly CsrfTokenManager $csrf,
    ) {
    }

    #[Route('/api/v1/bulk/packs', methods: ['GET'], priority: 20)]
    public function packs(): JsonResponse
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'bulk.read');

        return new JsonResponse(['packs' => $this->bulk->packs()]);
    }

    #[Route('/api/v1/bulk/sheets', methods: ['GET'], priority: 20)]
    public function sheets(): JsonResponse
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'bulk.read');

        return new JsonResponse(['sheets' => $this->bulk->sheetList()]);
    }

    #[Route('/api/v1/bulk/tenants', methods: ['GET'], priority: 20)]
    public function tenants(): JsonResponse
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'bulk.read');

        return new JsonResponse(['tenants' => $this->bulk->listTenants()]);
    }

    #[Route('/api/v1/bulk/jobs', methods: ['GET'], priority: 20)]
    public function jobs(): JsonResponse
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'bulk.read');

        return new JsonResponse(['jobs' => $this->bulk->listJobs()]);
    }

    #[Route('/api/v1/bulk/jobs/{id}/logs', methods: ['GET'], priority: 20, requirements: ['id' => '[0-9A-HJKMNP-TV-Z]{26}'])]
    public function jobLogs(string $id): JsonResponse
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'bulk.read');

        return new JsonResponse($this->bulk->getJobLogs($id));
    }

    #[Route('/api/v1/bulk/export', methods: ['POST'], priority: 20)]
    public function export(Request $request): JsonResponse
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'bulk.write');
        $payload = $request->toArray();
        $packs = $payload['packs'] ?? null;
        if (!is_array($packs)) {
            $packs = null;
        }
        $result = $this->bulk->export(
            $packs,
            (string) ($payload['tenant_id'] ?? ''),
        );

        return new JsonResponse([
            'job' => $result['job'],
            'download_url' => '/api/v1/bulk/jobs/' . $result['job']['id'] . '/download',
            'filename' => $result['filename'],
            'format' => 'csv',
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/bulk/jobs/{id}/download', methods: ['GET'], priority: 20, requirements: ['id' => '[0-9A-HJKMNP-TV-Z]{26}'])]
    public function download(string $id): BinaryFileResponse
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'bulk.read');
        $job = $this->bulk->getJob($id);
        $path = (string) ($job['artifact_path'] ?? '');
        if ($path === '' || !is_file($path)) {
            throw new \RuntimeException('Artifact not found');
        }
        $filename = basename($path);
        if (!str_ends_with(strtolower($filename), '.csv')) {
            $filename = 'captain-bulk-' . $id . '.csv';
        }
        $response = new BinaryFileResponse($path);
        $response->headers->set('Content-Type', 'text/csv; charset=UTF-8');
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $filename);

        return $response;
    }

    #[Route('/api/v1/bulk/preview', methods: ['POST'], priority: 20)]
    public function preview(Request $request): JsonResponse
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'bulk.write');
        $file = $request->files->get('file');
        if ($file === null) {
            throw new \RuntimeException('Multipart file required');
        }
        $preview = $this->bulk->preview(
            $file->getPathname(),
            (string) $request->request->get('tenant_id', ''),
            $this->packsFromRequest($request),
        );

        return new JsonResponse(['preview' => $preview, 'csrf' => $this->csrf->token()]);
    }

    #[Route('/api/v1/bulk/import', methods: ['POST'], priority: 20)]
    public function import(Request $request): JsonResponse
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'bulk.write');
        // Legacy multipart CSV path still supported for CLI-like clients: preview+apply in one step.
        $file = $request->files->get('file');
        if ($file !== null) {
            $job = $this->bulk->importFile(
                $file->getPathname(),
                (string) $request->request->get('tenant_id', ''),
                (string) $request->request->get('mode', 'merge'),
                $this->packsFromRequest($request),
            );

            return new JsonResponse(['job' => $job, 'csrf' => $this->csrf->token()]);
        }

        $payload = $request->toArray();
        $packId = (string) ($payload['pack'] ?? $payload['pack_id'] ?? '');
        $rows = $payload['rows'] ?? null;
        if (!is_array($rows)) {
            throw new \RuntimeException('rows array required');
        }
        /** @var list<array{record_type?: string, table?: string, values?: array<string, mixed>}> $clean */
        $clean = [];
        foreach ($rows as $row) {
            if (is_array($row)) {
                $clean[] = $row;
            }
        }
        $job = $this->bulk->applyRows(
            (string) ($payload['tenant_id'] ?? ''),
            $packId,
            (string) ($payload['mode'] ?? 'merge'),
            $clean,
        );

        return new JsonResponse(['job' => $job, 'csrf' => $this->csrf->token()]);
    }

    #[Route('/api/v1/bulk/verify', methods: ['POST'], priority: 20)]
    public function verify(Request $request): JsonResponse
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'bulk.read');
        $file = $request->files->get('file');
        if ($file === null) {
            throw new \RuntimeException('Multipart file required');
        }

        return new JsonResponse([
            'verify' => $this->bulk->verify(
                $file->getPathname(),
                (string) $request->request->get('tenant_id', ''),
                $this->packsFromRequest($request),
            ),
            'csrf' => $this->csrf->token(),
        ]);
    }

    /** @return list<string>|null */
    private function packsFromRequest(Request $request): ?array
    {
        $raw = $request->request->get('packs');
        if (is_string($raw) && $raw !== '') {
            try {
                $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            } catch (\Throwable) {
                $decoded = array_values(array_filter(array_map('trim', explode(',', $raw))));
            }
            if (is_array($decoded)) {
                $out = [];
                foreach ($decoded as $id) {
                    if (is_string($id) && $id !== '') {
                        $out[] = $id;
                    }
                }

                return $out === [] ? null : $out;
            }
        }
        $all = $request->request->all('packs');
        if (is_array($all) && $all !== []) {
            $out = [];
            foreach ($all as $id) {
                if (is_string($id) && $id !== '') {
                    $out[] = $id;
                }
            }

            return $out === [] ? null : $out;
        }
        $single = $request->request->get('pack');
        if (is_string($single) && $single !== '') {
            return [$single];
        }

        return null;
    }
}
