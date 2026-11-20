<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Audit\Http;

use CaptainPbx\Modules\Audit\Service\AuditService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

final class AuditController
{
    public function __construct(
        private readonly AuditService $audit,
    ) {
    }

    #[Route('/api/v1/audit', name: 'captain_audit_list', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        $page = (int) $request->query->get('page', 1);
        $perPage = (int) $request->query->get('per_page', 25);
        $query = (string) $request->query->get('q', '');
        $who = (string) $request->query->get('who', '');
        $from = (string) $request->query->get('from', '');
        $to = (string) $request->query->get('to', '');
        $result = $this->audit->listPage($page, $perPage, $query, $who, $from, $to);

        return new JsonResponse([
            'events' => $result['events'],
            'page' => $result['page'],
            'per_page' => $result['per_page'],
            'total' => $result['total'],
            'page_count' => $result['page_count'],
            'has_more' => $result['has_more'] ?? false,
            'timezone' => $this->audit->timezone(),
        ]);
    }

    #[Route('/api/v1/audit/actors', name: 'captain_audit_actors', methods: ['GET'])]
    public function actors(): JsonResponse
    {
        return new JsonResponse([
            'actors' => $this->audit->actors(),
            'timezone' => $this->audit->timezone(),
        ]);
    }
}
