<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainAi\Http;

use CaptainPbx\CaptainCore\Database\Audit\AuditEvent;
use CaptainPbx\CaptainCore\Database\Audit\AuditHook;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\TableKind;
use CaptainPbx\CaptainCore\Http\NotFoundException;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;
use CaptainPbx\Modules\CaptainAi\Agent\AgentDefaults;
use CaptainPbx\Modules\CaptainAi\Agent\AgentMemory;
use CaptainPbx\Modules\CaptainAi\Agent\AgentProtection;
use CaptainPbx\Modules\CaptainAi\Agent\AgentService;
use CaptainPbx\Modules\CaptainAi\Agent\AgentSessions;
use CaptainPbx\Modules\CaptainAi\Service\CaptainAiTenantService;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

final class AgentController
{
    private const ID = ['id' => '[0-9A-HJKMNP-TV-Z]{26}'];

    public function __construct(
        private readonly AgentService $agents,
        private readonly AgentSessions $sessions,
        private readonly AgentMemory $memory,
        private readonly TenantLookup $tenants,
        private readonly CaptainAiTenantService $tenant,
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
        private readonly AuditHook $audit,
    ) {
    }

    #[Route('/api/v1/captainai/tenant/agents', methods: ['GET'], priority: 20)]
    public function list(): JsonResponse
    {
        return new JsonResponse(['agents' => $this->agents->list($this->ctx('captainai.read'))]);
    }

    #[Route('/api/v1/captainai/tenant/agents/options', methods: ['GET'], priority: 25)]
    public function options(): JsonResponse
    {
        $ctx = $this->ctx('captainai.read');

        return new JsonResponse([
            'presets' => AgentProtection::presets(),
            'ready' => $this->agents->ready(),
            'voices' => $this->agents->voices(),
            'texts' => AgentDefaults::texts($this->tenants->name((string) $ctx->tenantId()) ?? ''),
            'prompt' => AgentDefaults::PROMPT,
        ]);
    }

    #[Route('/api/v1/captainai/tenant/agents', methods: ['POST'], priority: 20)]
    public function create(Request $r): JsonResponse
    {
        return new JsonResponse(['agent' => $this->agents->create($this->ctx('captainai.write'), $r->toArray())], 201);
    }

    #[Route('/api/v1/captainai/tenant/agents/{id}', methods: ['PUT'], priority: 20, requirements: self::ID)]
    public function update(string $id, Request $r): JsonResponse
    {
        return new JsonResponse(['agent' => $this->agents->update($this->ctx('captainai.write'), $id, $r->toArray())]);
    }

    #[Route('/api/v1/captainai/tenant/agents/{id}', methods: ['DELETE'], priority: 20, requirements: self::ID)]
    public function delete(string $id): JsonResponse
    {
        $this->agents->delete($this->ctx('captainai.write'), $id);

        return new JsonResponse(['ok' => true]);
    }

    #[Route('/api/v1/captainai/tenant/agents/calls', methods: ['GET'], priority: 25)]
    public function calls(Request $r): JsonResponse
    {
        return new JsonResponse($this->sessions->report($this->ctx('captainai.read'), [
            'agent' => $r->query->getString('agent'),
            'outcome' => $r->query->getString('outcome'),
            'days' => (int) $r->query->get('days', 30),
            'q' => $r->query->getString('q'),
            'grade' => $r->query->getString('grade'),
            'after' => $r->query->getString('after'),
            'from' => $r->query->getString('from'),
            'to' => $r->query->getString('to'),
        ], (int) $r->query->get('page', 1), max(1, min(100, $r->query->getInt('per_page', 25)))));
    }

    #[Route('/api/v1/captainai/tenant/agents/calls/{id}', methods: ['GET'], priority: 25, requirements: ['id' => '[0-9A-HJKMNP-TV-Z]{26}|[0-9a-f-]{36}'])]
    public function call(string $id): JsonResponse
    {
        return new JsonResponse(['call' => $this->sessions->call($this->ctx('captainai.read'), $id)]);
    }

    #[Route('/api/v1/captainai/tenant/agents/calls/{id}/audio', methods: ['GET'], priority: 25, requirements: self::ID)]
    public function audio(string $id): BinaryFileResponse
    {
        $ctx = $this->ctx('captainai.read');
        $path = $this->sessions->recording($ctx, $id) ?? throw new NotFoundException('This call was not recorded.');
        $this->audit->record(new AuditEvent('agent_call.play', 'captainai_agent_sessions', TableKind::TENANT, $id, (string) $ctx->tenantId(), null, ['id' => $id]));

        return new BinaryFileResponse($path, 200, ['Content-Type' => 'audio/wav', 'Cache-Control' => 'private, no-store'], false);
    }

    #[Route('/api/v1/captainai/tenant/callers', methods: ['GET'], priority: 20)]
    public function callers(Request $r): JsonResponse
    {
        return new JsonResponse($this->memory->list($this->ctx('captainai.read'), $r->query->getString('q'), (int) $r->query->get('page', 1)));
    }

    #[Route('/api/v1/captainai/tenant/callers/settings', methods: ['PUT'], priority: 25)]
    public function callerSettings(Request $r): JsonResponse
    {
        return new JsonResponse(['keep_days' => $this->memory->setKeepDays($this->ctx('captainai.write'), (int) ($r->toArray()['keep_days'] ?? 0))]);
    }

    #[Route('/api/v1/captainai/tenant/callers/{id}', methods: ['GET'], priority: 20, requirements: self::ID)]
    public function caller(string $id): JsonResponse
    {
        return new JsonResponse(['caller' => $this->memory->get($this->ctx('captainai.read'), $id)]);
    }

    #[Route('/api/v1/captainai/tenant/callers/{id}', methods: ['PUT'], priority: 20, requirements: self::ID)]
    public function saveCaller(string $id, Request $r): JsonResponse
    {
        return new JsonResponse(['caller' => $this->memory->update($this->ctx('captainai.write'), $id, $r->toArray())]);
    }

    /** Forgets the caller: number, name, notes, summaries, transcripts and recordings. */
    #[Route('/api/v1/captainai/tenant/callers/{id}', methods: ['DELETE'], priority: 20, requirements: self::ID)]
    public function forgetCaller(string $id): JsonResponse
    {
        $this->memory->forget($this->ctx('captainai.write'), $id);

        return new JsonResponse(['ok' => true]);
    }

    /** Rings an extension of this organization and connects it to the agent. */
    #[Route('/api/v1/captainai/tenant/agents/{id}/test', methods: ['POST'], priority: 20, requirements: self::ID)]
    public function test(string $id, Request $r): JsonResponse
    {
        $since = time() - 1;

        return new JsonResponse(['ok' => true, 'since' => $since, 'number' => $this->agents->testCall($this->ctx('captainai.write'), $id, (string) ($r->toArray()['extension_id'] ?? ''))]);
    }

    /** How that call is going. */
    #[Route('/api/v1/captainai/tenant/agents/{id}/test', methods: ['GET'], priority: 20, requirements: self::ID)]
    public function testState(string $id, Request $r): JsonResponse
    {
        return new JsonResponse($this->sessions->testState($this->ctx('captainai.write'), $id, $r->query->getString('number'), max(time() - 3600, $r->query->getInt('since'))));
    }

    private function ctx(string $permission): TenantContext
    {
        $this->authorizer->authorize($this->session->requireIdentity(), $permission);

        return TenantContext::forTenant($this->tenant->entitledTenantId());
    }
}
