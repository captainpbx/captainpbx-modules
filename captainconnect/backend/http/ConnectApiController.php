<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainConnect\Http;

use CaptainPbx\CaptainCore\Cache\SharedStore;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Presence\PresenceBus;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;
use CaptainPbx\Modules\CaptainConnect\Service\AppService;
use CaptainPbx\Modules\CaptainConnect\Service\CallControl;
use CaptainPbx\Modules\CaptainConnect\Service\EventCatalog;
use CaptainPbx\Modules\CaptainConnect\Service\EventStore;
use CaptainPbx\Modules\CaptainConnect\Service\StreamService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The developer API apps call with their key (Authorization: Bearer <access token>).
 * Documented in docs/openapi.yaml; every route here must be listed there.
 */
final class ConnectApiController
{
    private const CALL = '[0-9]+\.[0-9]+';

    public function __construct(
        private readonly EventCatalog $catalog,
        private readonly EventStore $events,
        private readonly CallControl $calls,
        private readonly StreamService $streams,
        private readonly RecordsFactory $factory,
        private readonly PresenceBus $bus,
        private readonly SharedStore $store,
        private readonly CurrentTenant $current,
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
    ) {
    }

    #[Route('/api/v1/connect/me', methods: ['GET'], priority: 40)]
    public function me(): JsonResponse
    {
        $id = $this->session->requireIdentity();
        $ctx = $this->current->requireTenant();
        $app = $this->app($ctx);
        $can = [];
        foreach (['events', 'calls', 'lookup', 'listen', 'talk'] as $p) {
            $can[$p] = $this->authorizer->can($id, 'captainconnect.' . $p);
        }

        return new JsonResponse([
            'app' => $app !== null ? ['id' => (string) $app['id'], 'name' => (string) $app['name'], 'enabled' => (bool) $app['enabled']] : null,
            'can' => $can,
        ]);
    }

    // ---- events ----

    #[Route('/api/v1/connect/event-types', methods: ['GET'], priority: 40)]
    public function eventTypes(): JsonResponse
    {
        $this->ctx('captainconnect.events');

        return new JsonResponse(['event_types' => $this->catalog->all()]);
    }

    #[Route('/api/v1/connect/events', methods: ['GET'], priority: 40)]
    public function listEvents(Request $r): JsonResponse
    {
        $ctx = $this->ctx('captainconnect.events');
        $app = $this->app($ctx);
        $types = array_values(array_filter(array_map('trim', explode(',', (string) $r->query->get('types', ''))), fn (string $t): bool => $this->catalog->has($t)));
        if ($types === [] && $app !== null) {
            $types = json_decode((string) $app['event_types'], true) ?: [];
        }
        $items = $this->events->after($ctx, (string) $r->query->get('after', ''), $types, (int) $r->query->get('limit', 100), $app !== null && (bool) $app['mask_numbers']);

        return new JsonResponse(['events' => $items, 'next_after' => $items !== [] ? $items[count($items) - 1]['id'] : (string) $r->query->get('after', '')]);
    }

    /** One-time address for the live event WebSocket (valid 60 seconds). */
    #[Route('/api/v1/connect/events/stream', methods: ['POST'], priority: 40)]
    public function stream(Request $r): JsonResponse
    {
        $ctx = $this->ctx('captainconnect.events');
        $app = $this->app($ctx);
        if ($app === null) {
            throw new ValidationException(['app' => ['Use the key of a Captain Connect app for the live event stream.']]);
        }
        $ticket = bin2hex(random_bytes(24));
        $this->bus->putTicket($ticket, ['tenant_id' => (string) $ctx->tenantId(), 'app_id' => (string) $app['id']], 60);
        $host = $r->getHttpHost();

        return new JsonResponse([
            'url' => 'wss://' . $host . '/api/v1/portal/events/ws?ticket=' . $ticket,
            'expires_in' => 60,
        ], 201);
    }

    // ---- calls ----

    #[Route('/api/v1/connect/calls', methods: ['GET'], priority: 40)]
    public function liveCalls(): JsonResponse
    {
        return new JsonResponse(['calls' => $this->calls->live($this->ctx('captainconnect.calls'))]);
    }

    #[Route('/api/v1/connect/calls', methods: ['POST'], priority: 40)]
    public function dial(Request $r): JsonResponse
    {
        $ctx = $this->ctx('captainconnect.calls');
        $b = $this->body($r);

        return $this->once($r, $ctx, fn (): array => $this->calls->dial($ctx, (string) ($b['from'] ?? ''), (string) ($b['to'] ?? '')), 202);
    }

    #[Route('/api/v1/connect/calls/{callId}/hangup', methods: ['POST'], requirements: ['callId' => self::CALL], priority: 40)]
    public function hangup(Request $r, string $callId): JsonResponse
    {
        $ctx = $this->ctx('captainconnect.calls');
        $b = $this->body($r);

        return $this->once($r, $ctx, fn (): array => ['legs_hung_up' => $this->calls->hangup($ctx, $callId, self::leg($b))]);
    }

    #[Route('/api/v1/connect/calls/{callId}/transfer', methods: ['POST'], requirements: ['callId' => self::CALL], priority: 40)]
    public function transfer(Request $r, string $callId): JsonResponse
    {
        $ctx = $this->ctx('captainconnect.calls');
        $b = $this->body($r);

        return $this->once($r, $ctx, function () use ($ctx, $callId, $b): array {
            $this->calls->transfer($ctx, $callId, (string) ($b['to'] ?? ''), self::leg($b));

            return ['status' => 'transferring'];
        }, 202);
    }

    #[Route('/api/v1/connect/calls/{callId}/recording', methods: ['POST'], requirements: ['callId' => self::CALL], priority: 40)]
    public function recording(Request $r, string $callId): JsonResponse
    {
        $ctx = $this->ctx('captainconnect.calls');
        $b = $this->body($r);
        $action = (string) ($b['action'] ?? '');
        if (!in_array($action, ['start', 'stop'], true)) {
            throw new ValidationException(['action' => ['Use "start" or "stop".']]);
        }

        return $this->once($r, $ctx, function () use ($ctx, $callId, $action): array {
            $this->calls->record($ctx, $callId, $action === 'start');

            return ['recording' => $action === 'start'];
        });
    }

    #[Route('/api/v1/connect/calls/{callId}/dtmf', methods: ['POST'], requirements: ['callId' => self::CALL], priority: 40)]
    public function dtmf(Request $r, string $callId): JsonResponse
    {
        $ctx = $this->ctx('captainconnect.calls');
        $b = $this->body($r);

        return $this->once($r, $ctx, function () use ($ctx, $callId, $b): array {
            $this->calls->dtmf($ctx, $callId, (string) ($b['digits'] ?? ''), self::leg($b));

            return ['sent' => true];
        });
    }

    #[Route('/api/v1/connect/calls/{callId}/supervise', methods: ['POST'], requirements: ['callId' => self::CALL], priority: 40)]
    public function supervise(Request $r, string $callId): JsonResponse
    {
        $ctx = $this->ctx('captainconnect.calls');
        $b = $this->body($r);

        return $this->once($r, $ctx, function () use ($ctx, $callId, $b): array {
            $this->calls->spy($ctx, $callId, (string) ($b['supervisor'] ?? ''), (string) ($b['mode'] ?? 'listen'), self::leg($b));

            return ['status' => 'ringing_supervisor'];
        }, 202);
    }

    #[Route('/api/v1/connect/calls/{callId}/stream', methods: ['POST'], requirements: ['callId' => self::CALL], priority: 40)]
    public function startStream(Request $r, string $callId): JsonResponse
    {
        $ctx = $this->ctx('captainconnect.listen');
        $b = $this->body($r);
        $want = (string) ($b['live_audio'] ?? '');
        $flow = null;
        foreach ($this->factory->tenant('captainconnect_flows', $ctx)->where(['kind' => 'listen', 'enabled' => 1]) as $f) {
            if ($want === (string) $f['id'] || $want === (string) $f['name']) {
                $flow = $f;
                break;
            }
        }
        if ($flow === null) {
            throw new ValidationException(['live_audio' => ['Give the name of a "Stream call audio" entry from Captain Connect → Call flows.']]);
        }

        return $this->once($r, $ctx, function () use ($ctx, $callId, $flow): array {
            $channel = $this->calls->channelOf($ctx, $callId);
            $session = $this->streams->listen($ctx, (string) $flow['id'], $channel['channel'], ['call_id' => $callId, 'from' => $channel['caller'], 'to' => $channel['exten']]);

            return ['stream_id' => 'ms_' . str_replace('-', '', $session), 'status' => 'starting'];
        }, 202);
    }

    #[Route('/api/v1/connect/calls/{callId}/stream/stop', methods: ['POST'], requirements: ['callId' => self::CALL], priority: 40)]
    public function stopStream(string $callId): JsonResponse
    {
        return new JsonResponse(['streams_stopping' => $this->streams->stop($this->ctx('captainconnect.listen'), $callId)]);
    }

    // ---- lookup ----

    #[Route('/api/v1/connect/directory', methods: ['GET'], priority: 40)]
    public function directory(Request $r): JsonResponse
    {
        $ctx = $this->ctx('captainconnect.lookup');
        $q = trim((string) $r->query->get('number', ''));
        $out = [];
        foreach ($this->factory->tenant('extensions_extensions', $ctx)->filter([], 'number') as $e) {
            if ($q !== '' && (string) $e['number'] !== $q) {
                continue;
            }
            $out[] = ['extension' => (string) $e['number'], 'name' => (string) ($e['display_name'] ?? '')];
        }

        return new JsonResponse(['extensions' => $out]);
    }

    private function ctx(string $permission): TenantContext
    {
        $this->authorizer->authorize($this->session->requireIdentity(), $permission);

        return $this->current->requireTenant();
    }

    /** The app whose key made this request (null for a signed-in admin trying the API). */
    private function app(TenantContext $ctx): ?array
    {
        $sub = $this->session->requireIdentity()->id;
        if (!str_starts_with($sub, 'api_token:')) {
            return null;
        }

        return $this->factory->tenant('captainconnect_apps', $ctx)->where(['token_id' => substr($sub, 10)])[0] ?? null;
    }

    /** @return array<string, mixed> */
    private function body(Request $r): array
    {
        if ($r->getContent() === '') {
            return [];
        }
        try {
            return $r->toArray();
        } catch (\Throwable) {
            throw new ValidationException(['body' => ['Send a JSON object.']]);
        }
    }

    private static function leg(array $b): ?string
    {
        $v = (string) ($b['leg_id'] ?? '');

        return preg_match('/^[0-9]+\.[0-9]+$/', $v) === 1 ? $v : null;
    }

    /**
     * Runs a command once per Idempotency-Key (kept 24 hours): a repeated request gets the first answer.
     *
     * @param callable(): array<string, mixed> $run
     */
    private function once(Request $r, TenantContext $ctx, callable $run, int $status = 200): JsonResponse
    {
        $key = trim((string) $r->headers->get('Idempotency-Key', ''));
        if ($key === '' || strlen($key) > 128) {
            return new JsonResponse($run(), $status);
        }
        $slot = 'connect-idem:' . $ctx->tenantId() . ':' . hash('sha256', $this->session->requireIdentity()->id . '|' . $r->getPathInfo() . '|' . $key);
        try {
            $seen = $this->store->get($slot);
        } catch (\Throwable) {
            $seen = null;
        }
        if ($seen !== null) {
            return new JsonResponse($seen['body'] ?? [], (int) ($seen['status'] ?? 200), ['Idempotent-Replayed' => 'true']);
        }
        $body = $run();
        try {
            $this->store->put($slot, ['body' => $body, 'status' => $status], 86400);
        } catch (\Throwable) {
        }

        return new JsonResponse($body, $status);
    }
}
