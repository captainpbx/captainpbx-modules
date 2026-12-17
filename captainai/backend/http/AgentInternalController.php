<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainAi\Http;

use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\Ulid;
use CaptainPbx\CaptainCore\Logging\AppLogger;
use CaptainPbx\CaptainCore\Module\ModuleManager;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;
use CaptainPbx\Modules\CaptainAi\Agent\AgentJourney;
use CaptainPbx\Modules\CaptainAi\Agent\AgentSessions;
use CaptainPbx\Modules\CaptainAi\Agent\LocalSignature;
use CaptainPbx\Modules\CaptainAi\Service\CaptainAiPolicy;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Called only by this server: the phone system (start, result) and the agent bridge (claim, end).
 * Every problem answers "else", so the caller always moves on.
 */
final class AgentInternalController
{
    public const TENANT_HEADER = 'X-Captain-Ai';

    public const BRIDGE_HEADER = 'X-Captain-Bridge';

    public function __construct(
        private readonly AgentSessions $sessions,
        private readonly AgentJourney $journey,
        private readonly LocalSignature $signature,
        private readonly CaptainAiPolicy $policy,
        private readonly TenantLookup $tenants,
        private readonly ModuleManager $modules,
        private readonly AppLogger $log,
    ) {
    }

    /** "ok:<session>", "else:<reason>" or "blocked:<reason>". */
    #[Route('/api/v1/captainai/internal/start', methods: ['GET'], priority: 40)]
    public function start(Request $r): Response
    {
        return $this->phone($r, function (TenantContext $ctx) use ($r): string {
            $agent = (string) $r->query->get('agent', '');
            if (!Ulid::isValid($agent)) {
                return 'else:agent_off';
            }
            if (!($this->policy->entitlement((string) $ctx->tenantId())['entitled'] ?? false)) {
                return 'else:not_allowed';
            }
            $s = $this->sessions->prepare($ctx, $agent, [
                'call_id' => substr(preg_replace('/[^A-Za-z0-9._-]/', '', (string) $r->query->get('call_id', '')) ?? '', 0, 64),
                'from' => substr(preg_replace('/[^0-9+*#]/', '', (string) $r->query->get('from', '')) ?? '', 0, 32),
                'to' => substr(preg_replace('/[^0-9+*#]/', '', (string) $r->query->get('to', '')) ?? '', 0, 32),
                'test' => $r->query->get('test', '') === '1',
            ]);

            return match (true) {
                $s['session'] !== '' => 'ok:' . $s['session'] . (!empty($s['record']) ? ':1' : ''),
                !empty($s['blocked']) => 'blocked:' . $s['reason'],
                default => 'else:' . $s['reason'],
            };
        });
    }

    /** "<outcome>:<reason>:<caller label>". */
    #[Route('/api/v1/captainai/internal/result', methods: ['GET'], priority: 40)]
    public function result(Request $r): Response
    {
        return $this->phone($r, function (TenantContext $ctx) use ($r): string {
            $x = $this->sessions->result($ctx, (string) $r->query->get('session', ''));

            return $x['outcome'] . ':' . $x['reason'] . ':' . $x['label'];
        });
    }

    /** The caller was sent on and nobody took the call. */
    #[Route('/api/v1/captainai/internal/missed', methods: ['GET'], priority: 40)]
    public function missed(Request $r): Response
    {
        return $this->phone($r, function (TenantContext $ctx) use ($r): string {
            $this->journey->missed($ctx, substr(preg_replace('/[^A-Za-z0-9._-]/', '', (string) $r->query->get('call_id', '')) ?? '', 0, 64), (string) $r->query->get('why', ''));

            return 'ok';
        });
    }

    #[Route('/api/v1/captainai/internal/claim', methods: ['GET'], priority: 40)]
    public function claim(Request $r): JsonResponse
    {
        if (!$this->bridge($r)) {
            return new JsonResponse(['error' => 'forbidden'], 403);
        }
        $data = $this->sessions->claim((string) $r->query->get('session', ''), (int) $r->query->get('v', 0));

        return new JsonResponse($data ?? ['error' => 'gone'], $data !== null ? 200 : 409, ['Cache-Control' => 'no-store']);
    }

    #[Route('/api/v1/captainai/internal/end', methods: ['GET'], priority: 40)]
    public function end(Request $r): JsonResponse
    {
        if (!$this->bridge($r)) {
            return new JsonResponse(['error' => 'forbidden'], 403);
        }
        // In the body, not the address: what callers said must not reach the web server's log.
        $b = json_decode($r->getContent(), true);
        if (!is_array($b)) {
            return new JsonResponse(['error' => 'invalid'], 400);
        }
        $s = static fn (string $k): string => is_scalar($b[$k] ?? null) ? (string) $b[$k] : '';
        $this->sessions->end($s('session'), $s('outcome'), $s('reason'), (int) $s('seconds'), $s('request_id'), is_array($b['about'] ?? null) ? $b['about'] : [], $b['quality'] ?? null, $b['used'] ?? null, $b['events'] ?? null);

        return new JsonResponse(['ok' => true]);
    }

    /** @param callable(TenantContext): string $fn */
    private function phone(Request $r, callable $fn): Response
    {
        $answer = 'else:error';
        try {
            $tid = (string) $r->query->get('tenant', '');
            if (
                $this->local($r) && Ulid::isValid($tid) && $this->tenants->exists($tid)
                && hash_equals($this->signature->tenantKey($tid), (string) $r->headers->get(self::TENANT_HEADER, ''))
            ) {
                $answer = $fn(TenantContext::forTenant($tid));
            }
        } catch (\Throwable $e) {
            $this->log->error('captainai', 'agent', $e->getMessage());
        }

        return new Response($answer, 200, ['Content-Type' => 'text/plain', 'Cache-Control' => 'no-store']);
    }

    private function bridge(Request $r): bool
    {
        return $this->local($r) && $this->signature->validBridge($r->getPathInfo() . '?' . (string) $r->server->get('QUERY_STRING', '') . "\n" . $r->getContent(), (string) $r->headers->get(self::BRIDGE_HEADER, ''));
    }

    private function local(Request $r): bool
    {
        return in_array((string) $r->server->get('REMOTE_ADDR', ''), ['127.0.0.1', '::1'], true) && $this->modules->isEnabled('captainai');
    }
}
