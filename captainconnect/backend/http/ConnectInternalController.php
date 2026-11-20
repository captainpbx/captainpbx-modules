<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainConnect\Http;

use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\Ulid;
use CaptainPbx\CaptainCore\Logging\AppLogger;
use CaptainPbx\CaptainCore\Module\ModuleManager;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;
use CaptainPbx\Modules\CaptainConnect\Service\ConnectSettings;
use CaptainPbx\Modules\CaptainConnect\Service\FlowService;
use CaptainPbx\Modules\CaptainConnect\Service\StreamService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Called only by this server's phone system during a call (loopback address plus the organization's
 * local key). Never fails loudly: any problem answers "continue", so the call goes to its next step.
 */
final class ConnectInternalController
{
    public const HEADER = 'X-Captain-Local';

    public function __construct(
        private readonly FlowService $flows,
        private readonly StreamService $streams,
        private readonly ConnectSettings $settings,
        private readonly TenantLookup $tenants,
        private readonly ModuleManager $modules,
        private readonly AppLogger $log,
    ) {
    }

    #[Route('/api/v1/connect/internal/ask', methods: ['GET'], priority: 40)]
    public function ask(Request $r): JsonResponse
    {
        $ctx = $this->local($r);
        $flow = (string) $r->query->get('flow', '');
        if ($ctx === null || !Ulid::isValid($flow)) {
            return new JsonResponse(['action' => 'continue']);
        }
        try {
            return new JsonResponse($this->flows->ask($ctx, $flow, self::call($r) + [
                'digits' => substr(preg_replace('/[^0-9*#]/', '', (string) $r->query->get('digits', '')) ?? '', 0, 32),
                'step' => max(1, (int) $r->query->get('step', 1)),
            ]));
        } catch (\Throwable $e) {
            $this->log->error('captainconnect', 'flow', $e->getMessage());

            return new JsonResponse(['action' => 'continue']);
        }
    }

    /** Starts a live audio stream; answers the session id as plain text, or nothing when it cannot. */
    #[Route('/api/v1/connect/internal/stream', methods: ['GET'], priority: 40)]
    public function stream(Request $r): Response
    {
        $ctx = $this->local($r);
        $flow = (string) $r->query->get('flow', '');
        if ($ctx === null || !Ulid::isValid($flow)) {
            return new Response('', 200, ['Content-Type' => 'text/plain']);
        }
        try {
            $channel = (string) $r->query->get('channel', '');
            $session = $channel !== ''
                ? $this->streams->listen($ctx, $flow, $channel, self::call($r))
                : $this->streams->prepare($ctx, $flow, self::call($r));

            return new Response($session, 200, ['Content-Type' => 'text/plain']);
        } catch (\Throwable $e) {
            $this->log->error('captainconnect', 'stream', $e->getMessage());

            return new Response('', 200, ['Content-Type' => 'text/plain']);
        }
    }

    private function local(Request $r): ?TenantContext
    {
        if (!in_array((string) $r->server->get('REMOTE_ADDR', ''), ['127.0.0.1', '::1'], true)) {
            return null;
        }
        $tid = (string) $r->query->get('tenant', '');
        $key = (string) $r->headers->get(self::HEADER, '');
        if (!Ulid::isValid($tid) || $key === '' || !$this->tenants->exists($tid)) {
            return null;
        }
        try {
            if (!$this->modules->isEnabled('captainconnect')) {
                return null;
            }
            $ctx = TenantContext::forTenant($tid);

            return hash_equals($this->settings->localKey($ctx), $key) ? $ctx : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return array{call_id: string, from: string, to: string} */
    private static function call(Request $r): array
    {
        $clean = static fn (string $k, string $re, int $max): string => substr(preg_replace($re, '', (string) $r->query->get($k, '')) ?? '', 0, $max);

        return [
            'call_id' => $clean('call_id', '/[^0-9.]/', 64),
            'from' => $clean('from', '/[^0-9+*#]/', 32),
            'to' => $clean('to', '/[^0-9+*#]/', 32),
        ];
    }
}
