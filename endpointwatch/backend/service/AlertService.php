<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\EndpointWatch\Service;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Notification\NotificationCenter;
use CaptainPbx\CaptainCore\Notification\NotificationSeverity;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;

final class AlertService
{
    public const STATE_TABLE = 'endpointwatch_alert_state';
    public const ACTIVE_TABLE = 'endpointwatch_alerts_active';

    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly CurrentTenant $current,
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
        private readonly AlertSettingsService $settings,
        private readonly MonitorService $monitor,
        private readonly NotificationCenter $notifications,
    ) {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listActive(?TenantContext $ctx = null): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'endpointwatch.read');
        $ctx ??= $this->current->requireTenant();

        return $this->listActiveForTenant($ctx);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listActiveForTenant(TenantContext $ctx): array
    {
        $out = [];
        foreach ($this->factory->tenant(self::ACTIVE_TABLE, $ctx)->all() as $row) {
            $out[] = $this->publicAlert($row);
        }

        return $out;
    }

    /**
     * @return array{success: bool, resolved: list<string>, remaining: int}
     */
    public function resolve(string $alertId, ?TenantContext $ctx = null): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'endpointwatch.write');
        $ctx ??= $this->current->requireTenant();
        $key = $alertId;
        foreach ($this->factory->tenant(self::ACTIVE_TABLE, $ctx)->all() as $row) {
            if ((string) $row['id'] === $alertId || (string) ($row['alert_key'] ?? '') === $alertId) {
                $key = (string) ($row['alert_key'] ?? $alertId);
                break;
            }
        }
        $engine = $this->engine($ctx);

        return $engine->resolveAlerts($key);
    }

    /**
     * @return array{success: bool, resolved: list<string>, remaining: int}
     */
    public function resolveAll(?TenantContext $ctx = null): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'endpointwatch.write');
        $ctx ??= $this->current->requireTenant();
        $engine = $this->engine($ctx);

        return $engine->resolveAlerts('all');
    }

    /**
     * Collect snapshot then evaluate alerts for the tenant.
     *
     * @return array{snapshot: array<string, mixed>, alerts: list<array<string, mixed>>}
     */
    public function collectAndEvaluate(?TenantContext $ctx = null, bool $authorize = true): array
    {
        if ($authorize) {
            $this->authorizer->authorize($this->session->requireIdentity(), 'endpointwatch.write');
        }
        $ctx ??= $this->current->requireTenant();
        $snapshot = $this->monitor->collect($ctx, authorize: false);
        $settings = $this->settings->getForTenant($ctx);
        $tenantId = (string) $ctx->tenantId();
        $engine = $this->engine($ctx, $tenantId);
        $alerts = $engine->evaluate($snapshot, $settings);

        return ['snapshot' => $snapshot, 'alerts' => $alerts];
    }

    private function engine(TenantContext $ctx, ?string $tenantId = null): AlertEngine
    {
        $tenantId ??= (string) $ctx->tenantId();

        return AlertEngine::create(
            readState: fn (): array => $this->readState($ctx),
            writeState: function (array $state) use ($ctx): void {
                $this->writeState($ctx, $state);
            },
            writeActiveList: function (array $alerts) use ($ctx): void {
                $this->writeActiveList($ctx, $alerts);
            },
            onActivated: function (array $alert) use ($tenantId): void {
                $sev = match ((string) ($alert['severity'] ?? 'warn')) {
                    'critical' => NotificationSeverity::Critical,
                    'notice', 'info' => NotificationSeverity::Info,
                    default => NotificationSeverity::Warning,
                };
                $this->notifications->publish(
                    title: (string) ($alert['title'] ?? 'EndpointWatch alert'),
                    body: (string) ($alert['message'] ?? ''),
                    severity: $sev,
                    category: 'endpointwatch',
                    subjectTenantId: $tenantId,
                    sourceModule: 'endpointwatch',
                    dedupeKey: 'endpointwatch:' . $tenantId . ':' . (string) ($alert['id'] ?? '') . ':' . (string) ($alert['active_since'] ?? time()),
                    meta: ['alert_key' => $alert['id'] ?? null, 'category' => $alert['category'] ?? null],
                );
            },
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function readState(TenantContext $ctx): array
    {
        $row = $this->factory->tenant(self::STATE_TABLE, $ctx)->all()[0] ?? null;
        if ($row === null || !is_string($row['state_json'] ?? null) || $row['state_json'] === '') {
            return [];
        }
        try {
            $decoded = json_decode((string) $row['state_json'], true, 512, JSON_THROW_ON_ERROR);

            return is_array($decoded) ? $decoded : [];
        } catch (\JsonException) {
            return [];
        }
    }

    /**
     * @param array<string, mixed> $state
     */
    private function writeState(TenantContext $ctx, array $state): void
    {
        $json = json_encode($state, JSON_THROW_ON_ERROR);
        $table = $this->factory->tenant(self::STATE_TABLE, $ctx);
        $row = $table->all()[0] ?? null;
        if ($row === null) {
            $table->insert(['state_json' => $json]);
        } else {
            $table->update((string) $row['id'], ['state_json' => $json]);
        }
    }

    /**
     * @param list<array<string, mixed>> $alerts
     */
    private function writeActiveList(TenantContext $ctx, array $alerts): void
    {
        $table = $this->factory->tenant(self::ACTIVE_TABLE, $ctx);
        foreach ($table->all() as $row) {
            $table->delete((string) $row['id']);
        }
        foreach ($alerts as $alert) {
            if (!is_array($alert)) {
                continue;
            }
            $key = (string) ($alert['id'] ?? '');
            if ($key === '') {
                continue;
            }
            $table->insert([
                'alert_key' => $key,
                'severity' => (string) ($alert['severity'] ?? 'warn'),
                'title' => (string) ($alert['title'] ?? ''),
                'message' => (string) ($alert['message'] ?? ''),
                'category' => (string) ($alert['category'] ?? 'endpoints'),
                'since' => (int) ($alert['since'] ?? time()),
                'active_since' => (int) ($alert['active_since'] ?? time()),
                'meta_json' => null,
            ]);
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function publicAlert(array $row): array
    {
        return [
            'id' => (string) $row['id'],
            'alert_key' => (string) ($row['alert_key'] ?? ''),
            'severity' => (string) ($row['severity'] ?? ''),
            'title' => (string) ($row['title'] ?? ''),
            'message' => (string) ($row['message'] ?? ''),
            'category' => (string) ($row['category'] ?? ''),
            'since' => (int) ($row['since'] ?? 0),
            'active_since' => (int) ($row['active_since'] ?? 0),
        ];
    }
}
