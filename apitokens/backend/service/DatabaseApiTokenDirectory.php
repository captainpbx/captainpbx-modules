<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\ApiTokens\Service;

use CaptainPbx\CaptainCore\Database\Clock;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\Ulid;
use CaptainPbx\CaptainCore\Security\ApiToken\ApiTokenDirectory;

final class DatabaseApiTokenDirectory implements ApiTokenDirectory
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly Clock $clock,
    ) {
    }

    public function findActive(string $tenantId, string $tokenId): ?array
    {
        if (!Ulid::isValid($tenantId) || !Ulid::isValid($tokenId)) {
            return null;
        }
        $row = $this->factory->tenant('api_tokens', TenantContext::forTenant($tenantId))->find($tokenId);
        if ($row === null) {
            return null;
        }
        if (!(bool) ($row['enabled'] ?? false)) {
            return null;
        }
        if (($row['revoked_at'] ?? null) !== null && (string) $row['revoked_at'] !== '') {
            return null;
        }
        $now = $this->clock->now();
        foreach (['expires_at', 'refresh_expires_at'] as $col) {
            $raw = $row[$col] ?? null;
            if (!is_string($raw) || $raw === '') {
                continue;
            }
            try {
                if ($now > new \DateTimeImmutable($raw)) {
                    return null;
                }
            } catch (\Exception) {
                return null;
            }
        }

        return [
            'id' => (string) $row['id'],
            'tenant_id' => $tenantId,
            'name' => (string) $row['name'],
            'permissions' => $this->decodeList($row['permissions_json'] ?? '[]'),
            'access' => $this->decodeMap($row['access_json'] ?? '{}'),
            'enabled' => true,
            'revoked_at' => isset($row['revoked_at']) && is_string($row['revoked_at']) && $row['revoked_at'] !== ''
                ? $row['revoked_at']
                : null,
            'expires_at' => isset($row['expires_at']) && is_string($row['expires_at']) && $row['expires_at'] !== ''
                ? $row['expires_at']
                : null,
        ];
    }

    public function touchLastUsed(string $tenantId, string $tokenId): void
    {
        if (!Ulid::isValid($tenantId) || !Ulid::isValid($tokenId)) {
            return;
        }
        try {
            $this->factory->tenant('api_tokens', TenantContext::forTenant($tenantId))->update($tokenId, [
                'last_used_at' => $this->clock->now()->format('Y-m-d H:i:s.u'),
            ]);
        } catch (\Throwable) {
            // Never fail the request because of last-used bookkeeping.
        }
    }

    /** @return list<string> */
    private function decodeList(mixed $raw): array
    {
        if (is_array($raw)) {
            return array_values(array_map(strval(...), $raw));
        }
        if (!is_string($raw) || $raw === '') {
            return [];
        }
        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }

        return is_array($decoded) ? array_values(array_map(strval(...), $decoded)) : [];
    }

    /** @return array<string, string> */
    private function decodeMap(mixed $raw): array
    {
        if (is_array($raw)) {
            $out = [];
            foreach ($raw as $k => $v) {
                $out[(string) $k] = (string) $v;
            }

            return $out;
        }
        if (!is_string($raw) || $raw === '') {
            return [];
        }
        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }
        if (!is_array($decoded)) {
            return [];
        }
        $out = [];
        foreach ($decoded as $k => $v) {
            $out[(string) $k] = (string) $v;
        }

        return $out;
    }
}
