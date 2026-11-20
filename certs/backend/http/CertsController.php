<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Certs\Http;

use CaptainPbx\Modules\Certs\Service\CertsService;
use CaptainPbx\CaptainCore\Security\CsrfTokenManager;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

final class CertsController
{
    public function __construct(
        private readonly CertsService $certs,
        private readonly CsrfTokenManager $csrf,
    ) {
    }

    #[Route('/api/v1/certs', name: 'captain_certs_list', methods: ['GET'])]
    public function list(): JsonResponse
    {
        return new JsonResponse($this->certs->inventory());
    }

    #[Route('/api/v1/certs/self-signed/ensure', name: 'captain_certs_selfsigned_ensure', methods: ['POST'])]
    public function ensureSelfSigned(): JsonResponse
    {
        return new JsonResponse([
            'certificate' => $this->certs->ensureSelfSigned(),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/certs/self-signed/regenerate', name: 'captain_certs_selfsigned_regenerate', methods: ['POST'])]
    public function regenerateSelfSigned(Request $request): JsonResponse
    {
        return new JsonResponse([
            'certificate' => $this->certs->regenerateSelfSigned($request->toArray()),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/certs/import', name: 'captain_certs_import', methods: ['POST'])]
    public function import(Request $request): JsonResponse
    {
        $payload = $this->importPayload($request);

        return new JsonResponse([
            'certificate' => $this->certs->importPems($payload),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/certs/{id}/deploy', name: 'captain_certs_deploy', methods: ['POST'], requirements: ['id' => '[0-9A-HJKMNP-TV-Z]{26}'])]
    public function deploy(string $id): JsonResponse
    {
        return new JsonResponse([
            'certificate' => $this->certs->deploy($id),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/certs/rollback-self-signed', name: 'captain_certs_rollback_selfsigned', methods: ['POST'])]
    public function rollback(): JsonResponse
    {
        return new JsonResponse([
            'certificate' => $this->certs->rollbackToSelfSigned(),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/certs/acme/issue', name: 'captain_certs_acme_issue', methods: ['POST'])]
    public function acmeIssue(Request $request): JsonResponse
    {
        return new JsonResponse([
            'certificate' => $this->certs->issueAcme($request->toArray()),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/certs/acme/renew-due', name: 'captain_certs_acme_renew_due', methods: ['POST'])]
    public function acmeRenewDue(): JsonResponse
    {
        return new JsonResponse([
            'result' => $this->certs->renewDueAuthorized(),
            'csrf' => $this->csrf->token(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function importPayload(Request $request): array
    {
        $payload = $request->request->all();
        if ($payload === [] && str_contains((string) $request->headers->get('Content-Type'), 'json')) {
            $payload = $request->toArray();
        }
        foreach (['certificate', 'private_key', 'chain', 'cert_pem', 'key_pem', 'chain_pem'] as $fileKey) {
            $file = $request->files->get($fileKey);
            if ($file !== null && is_readable($file->getPathname())) {
                $payload[$fileKey] = (string) file_get_contents($file->getPathname());
            }
        }

        return $payload;
    }
}
