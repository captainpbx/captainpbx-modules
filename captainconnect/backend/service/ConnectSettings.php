<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainConnect\Service;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;

/** Organization settings: screen pop address and the key the phone system uses to reach Connect. */
final class ConnectSettings
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly TenantLookup $tenants,
    ) {
    }

    /** @return array{screen_pop_url: string} */
    public function get(TenantContext $ctx): array
    {
        return ['screen_pop_url' => (string) ($this->row($ctx)['screen_pop_url'] ?? '')];
    }

    /** @param array<string, mixed> $p */
    public function save(TenantContext $ctx, array $p): array
    {
        $url = trim((string) ($p['screen_pop_url'] ?? ''));
        if ($url !== '') {
            $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
            if (!in_array($scheme, ['https', 'http'], true) || (string) parse_url(str_replace(['{from}', '{call_id}', '{extension}'], 'x', $url), PHP_URL_HOST) === '' || strlen($url) > 500) {
                throw new ValidationException(['screen_pop_url' => ['Use a full address starting with https://, for example https://crm.example.com/search?phone={from}']]);
            }
        }
        $row = $this->row($ctx);
        $this->factory->tenant('captainconnect_settings', $ctx)->update((string) $row['id'], ['screen_pop_url' => $url === '' ? null : $url]);

        return $this->get($ctx);
    }

    /** Per-organization key in the generated dialplan; only accepted from this server itself. */
    public function localKey(TenantContext $ctx): string
    {
        $state = $this->factory->tenant('captainconnect_state', $ctx);
        $row = $state->filter([], 'id', 'ASC', 1)[0] ?? null;
        $key = (string) ($row['local_key'] ?? '');
        if ($key === '') {
            if (!$this->tenants->exists((string) $ctx->tenantId())) {
                return '';
            }
            $key = bin2hex(random_bytes(24));
            if ($row === null) {
                $state->insert(['cdr_cursor' => null, 'local_key' => $key]);
            } else {
                $state->update((string) $row['id'], ['local_key' => $key]);
            }
        }

        return $key;
    }

    /** @return array<string, mixed> */
    private function row(TenantContext $ctx): array
    {
        $settings = $this->factory->tenant('captainconnect_settings', $ctx);
        $row = $settings->filter([], 'id', 'ASC', 1)[0] ?? null;
        if ($row === null) {
            if (!$this->tenants->exists((string) $ctx->tenantId())) {
                return ['id' => '', 'screen_pop_url' => null];
            }
            $settings->insert(['screen_pop_url' => null]);
            $row = $settings->filter([], 'id', 'ASC', 1)[0];
        }

        return $row;
    }
}
