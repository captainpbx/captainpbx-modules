<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainConnect\Http;

use CaptainPbx\CaptainCore\Database\Connection;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use CaptainPbx\CaptainCore\Security\CsrfTokenManager;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;
use CaptainPbx\Modules\CaptainConnect\Service\AppService;
use CaptainPbx\Modules\CaptainConnect\Service\ConnectSettings;
use CaptainPbx\Modules\CaptainConnect\Service\DeliveryRunner;
use CaptainPbx\Modules\CaptainConnect\Service\EventCatalog;
use CaptainPbx\Modules\CaptainConnect\Service\EventStore;
use CaptainPbx\Modules\CaptainConnect\Service\FlowService;
use CaptainPbx\Modules\CaptainConnect\Service\StreamService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/** The Captain Connect screens (signed-in admins). */
final class ConnectAdminController
{
    private const ULID = '[0-9A-HJKMNP-TV-Z]{26}';

    public function __construct(
        private readonly AppService $apps,
        private readonly FlowService $flows,
        private readonly StreamService $streams,
        private readonly ConnectSettings $settings,
        private readonly DeliveryRunner $runner,
        private readonly EventCatalog $catalog,
        private readonly Connection $connection,
        private readonly CurrentTenant $current,
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
        private readonly CsrfTokenManager $csrf,
    ) {
    }

    #[Route('/api/v1/connect/options', methods: ['GET'], priority: 40)]
    public function options(Request $r): JsonResponse
    {
        $ctx = $this->ctx('captainconnect.read');
        $id = $this->session->requireIdentity();

        return new JsonResponse([
            'abilities' => array_keys(AppService::ABILITIES),
            'purposes' => AppService::PURPOSES,
            'events' => $this->catalog->all(),
            'flow_actions' => FlowService::ACTIONS,
            'settings' => $this->settings->get($ctx),
            'base_url' => $r->getSchemeAndHttpHost(),
            'can' => ['write' => $this->authorizer->can($id, 'captainconnect.write')],
        ]);
    }

    // ---- apps ----

    #[Route('/api/v1/connect/apps', methods: ['GET'], priority: 40)]
    public function listApps(): JsonResponse
    {
        return new JsonResponse(['apps' => $this->apps->list($this->ctx('captainconnect.read'))]);
    }

    #[Route('/api/v1/connect/apps', methods: ['POST'], priority: 40)]
    public function createApp(Request $r): JsonResponse
    {
        $ctx = $this->ctx('captainconnect.write');

        return $this->ok($this->apps->create($ctx, $r->toArray(), $this->who()), 201);
    }

    #[Route('/api/v1/connect/apps/{id}', methods: ['PUT'], requirements: ['id' => self::ULID], priority: 40)]
    public function updateApp(Request $r, string $id): JsonResponse
    {
        return $this->ok($this->apps->update($this->ctx('captainconnect.write'), $id, $r->toArray()));
    }

    #[Route('/api/v1/connect/apps/{id}', methods: ['DELETE'], requirements: ['id' => self::ULID], priority: 40)]
    public function deleteApp(string $id): JsonResponse
    {
        $this->apps->delete($this->ctx('captainconnect.write'), $id);

        return $this->ok(['deleted' => true]);
    }

    #[Route('/api/v1/connect/apps/{id}/rotate', methods: ['POST'], requirements: ['id' => self::ULID], priority: 40)]
    public function rotate(Request $r, string $id): JsonResponse
    {
        $body = $r->getContent() !== '' ? $r->toArray() : [];

        return $this->ok($this->apps->rotate($this->ctx('captainconnect.write'), $id, filter_var($body['signing_secret'] ?? false, FILTER_VALIDATE_BOOLEAN)));
    }

    #[Route('/api/v1/connect/apps/{id}/enabled', methods: ['PUT'], requirements: ['id' => self::ULID], priority: 40)]
    public function enable(Request $r, string $id): JsonResponse
    {
        return $this->ok(['app' => $this->apps->setEnabled($this->ctx('captainconnect.write'), $id, filter_var($r->toArray()['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN))]);
    }

    #[Route('/api/v1/connect/apps/{id}/test', methods: ['POST'], requirements: ['id' => self::ULID], priority: 40)]
    public function test(Request $r, string $id): JsonResponse
    {
        $body = $r->getContent() !== '' ? $r->toArray() : [];
        $url = isset($body['webhook_url']) && is_string($body['webhook_url']) && $body['webhook_url'] !== '' ? $body['webhook_url'] : null;

        return $this->ok(['result' => $this->apps->test($this->ctx('captainconnect.write'), $id, $url)]);
    }

    // ---- activity ----

    #[Route('/api/v1/connect/activity', methods: ['GET'], priority: 40)]
    public function activity(Request $r): JsonResponse
    {
        $ctx = $this->ctx('captainconnect.read');
        $where = 'd.tenant_id = ?';
        $params = [(string) $ctx->tenantId()];
        $app = (string) $r->query->get('app_id', '');
        if ($app !== '') {
            $where .= ' AND d.app_id = ?';
            $params[] = $app;
        }
        $status = (string) $r->query->get('status', '');
        if (in_array($status, ['pending', 'delivered', 'failed', 'skipped'], true)) {
            $where .= ' AND d.status = ?';
            $params[] = $status;
        }
        $rows = $this->connection->select(
            'SELECT d.id, d.app_id, d.status, d.attempts, d.http_code, d.latency_ms, d.error, d.next_at, d.last_at, d.created_at, e.event_id, e.type, e.occurred_at, e.data, e.seq'
            . ' FROM captainconnect_deliveries d JOIN captainconnect_events e ON e.id = d.event_ref AND e.tenant_id = d.tenant_id'
            . ' WHERE ' . $where . ' ORDER BY d.id DESC LIMIT 200',
            $params,
        );
        $names = [];
        foreach ($this->apps->list($ctx) as $a) {
            $names[$a['id']] = $a['name'];
        }

        return new JsonResponse(['deliveries' => array_map(static fn (array $d): array => [
            'id' => (string) $d['id'],
            'app_id' => (string) $d['app_id'],
            'app_name' => $names[(string) $d['app_id']] ?? '',
            'status' => (string) $d['status'],
            'attempts' => (int) $d['attempts'],
            'http_code' => $d['http_code'] !== null ? (int) $d['http_code'] : null,
            'latency_ms' => $d['latency_ms'] !== null ? (int) $d['latency_ms'] : null,
            'error' => (string) ($d['error'] ?? ''),
            'next_at' => $d['next_at'],
            'last_at' => $d['last_at'],
            'event' => EventStore::envelope($d, false),
        ], $rows)]);
    }

    #[Route('/api/v1/connect/deliveries/{id}/retry', methods: ['POST'], requirements: ['id' => self::ULID], priority: 40)]
    public function retry(string $id): JsonResponse
    {
        $this->runner->retry($this->ctx('captainconnect.write'), $id);

        return $this->ok(['queued' => true]);
    }

    // ---- call flows and live audio ----

    #[Route('/api/v1/connect/flows', methods: ['GET'], priority: 40)]
    public function listFlows(): JsonResponse
    {
        $ctx = $this->ctx('captainconnect.read');

        return new JsonResponse(['flows' => $this->flows->list($ctx), 'streams' => $this->streams->recent($ctx)]);
    }

    #[Route('/api/v1/connect/flows', methods: ['POST'], priority: 40)]
    public function createFlow(Request $r): JsonResponse
    {
        return $this->ok(['flow' => $this->flows->save($this->ctx('captainconnect.write'), null, $r->toArray())], 201);
    }

    #[Route('/api/v1/connect/flows/{id}', methods: ['PUT'], requirements: ['id' => self::ULID], priority: 40)]
    public function updateFlow(Request $r, string $id): JsonResponse
    {
        return $this->ok(['flow' => $this->flows->save($this->ctx('captainconnect.write'), $id, $r->toArray())]);
    }

    #[Route('/api/v1/connect/flows/{id}', methods: ['DELETE'], requirements: ['id' => self::ULID], priority: 40)]
    public function deleteFlow(string $id): JsonResponse
    {
        $this->flows->delete($this->ctx('captainconnect.write'), $id);

        return $this->ok(['deleted' => true]);
    }

    // ---- settings ----

    #[Route('/api/v1/connect/settings', methods: ['PUT'], priority: 40)]
    public function saveSettings(Request $r): JsonResponse
    {
        return $this->ok(['settings' => $this->settings->save($this->ctx('captainconnect.write'), $r->toArray())]);
    }

    private function ctx(string $permission): TenantContext
    {
        $this->authorizer->authorize($this->session->requireIdentity(), $permission);

        return $this->current->requireTenant();
    }

    private function who(): string
    {
        return $this->session->requireIdentity()->username;
    }

    /** @param array<string, mixed> $data */
    private function ok(array $data, int $status = 200): JsonResponse
    {
        return new JsonResponse($data + ['csrf' => $this->csrf->token()], $status);
    }
}
