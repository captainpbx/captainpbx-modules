<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\EndpointWatch\Service;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;

final class AlertSettingsService
{
    public const TABLE = 'endpointwatch_alert_settings';

    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly CurrentTenant $current,
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function get(?TenantContext $ctx = null): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'endpointwatch.read');
        $ctx ??= $this->current->requireTenant();

        return $this->getForTenant($ctx);
    }

    /**
     * @return array<string, mixed>
     */
    public function getForTenant(TenantContext $ctx): array
    {
        $row = $this->singleton($ctx);
        $saved = [];
        if ($row !== null && is_string($row['settings_json'] ?? null) && $row['settings_json'] !== '') {
            try {
                $decoded = json_decode((string) $row['settings_json'], true, 512, JSON_THROW_ON_ERROR);
                $saved = is_array($decoded) ? $decoded : [];
            } catch (\JsonException) {
                $saved = [];
            }
        }

        return AlertEngine::normalizeSettings($saved);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function put(array $payload, ?TenantContext $ctx = null): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'endpointwatch.write');
        $ctx ??= $this->current->requireTenant();
        $settings = AlertEngine::normalizeSettings($payload);
        $json = json_encode($settings, JSON_THROW_ON_ERROR);
        $row = $this->singleton($ctx);
        $table = $this->factory->tenant(self::TABLE, $ctx);
        if ($row === null) {
            $table->insert(['settings_json' => $json]);
        } else {
            $table->update((string) $row['id'], ['settings_json' => $json]);
        }

        return $settings;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function singleton(TenantContext $ctx): ?array
    {
        $rows = $this->factory->tenant(self::TABLE, $ctx)->all();

        return $rows[0] ?? null;
    }
}
