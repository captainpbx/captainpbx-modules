<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\ApiTokens\Service;

use CaptainPbx\CaptainCore\Database\Clock;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\Ulid;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Http\NotFoundException;
use CaptainPbx\CaptainCore\Security\ApiToken\JwtService;
use CaptainPbx\CaptainCore\Security\ApiToken\TokenAccessExpander;
use CaptainPbx\CaptainCore\Security\AuthenticationException;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use CaptainPbx\CaptainCore\Security\PasswordHasher;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;

final class ApiTokenService
{
    private const REFRESH_PREFIX = 'axv_rfr_';

    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly CurrentTenant $current,
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
        private readonly TokenAccessExpander $expander,
        private readonly JwtService $jwt,
        private readonly PasswordHasher $hasher,
        private readonly Clock $clock,
    ) {
    }

    /** @return list<array{id: string, label: string, levels: list<string>}> */
    public function accessCatalog(): array
    {
        $this->auth('api.tokens.read');

        return $this->expander->catalog();
    }

    /** @return list<array<string, mixed>> */
    public function list(): array
    {
        $this->auth('api.tokens.read');
        $ctx = $this->current->requireTenant();
        $rows = $this->factory->tenant('api_tokens', $ctx)->all();
        $out = [];
        foreach ($rows as $row) {
            if (($row['revoked_at'] ?? null) !== null && (string) $row['revoked_at'] !== '') {
                continue;
            }
            $out[] = $this->publicRow($row);
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{token: array<string, mixed>, refresh_token: string, access_token: string, token_type: string, expires_in: int}
     */
    public function create(array $payload): array
    {
        $this->auth('api.tokens.write');
        $ctx = $this->current->requireTenant();
        $identity = $this->session->requireIdentity();
        $name = trim((string) ($payload['name'] ?? ''));
        if ($name === '' || strlen($name) > 128) {
            throw new ValidationException(['name' => ['required']]);
        }
        $notes = isset($payload['notes']) ? trim((string) $payload['notes']) : null;
        if ($notes !== null && strlen($notes) > 255) {
            throw new ValidationException(['notes' => ['too_long']]);
        }
        $accessRaw = $payload['access'] ?? [];
        if (!is_array($accessRaw)) {
            throw new ValidationException(['access' => ['invalid']]);
        }
        $expanded = $this->expander->expand($accessRaw);
        if ($expanded['permissions'] === []) {
            throw new ValidationException(['access' => ['at_least_one_resource']]);
        }
        if (!$identity->isPlatformAdmin) {
            $this->expander->assertWithinCeiling($expanded['access'], $identity->permissions);
        }
        $expiresAt = $this->parseOptionalDatetime($payload['expires_at'] ?? null, 'expires_at');
        $refreshExpiresAt = $expiresAt;
        if ($refreshExpiresAt === null) {
            $refreshExpiresAt = $this->clock->now()->modify('+365 days')->format('Y-m-d H:i:s.u');
        }
        $id = Ulid::generate();
        $refreshPlain = $this->mintRefresh($ctx->tenantId(), $id);
        $prefix = self::REFRESH_PREFIX . '…' . substr($refreshPlain, -4);
        $createdBy = Ulid::isValid($identity->id) ? $identity->id : null;
        $this->factory->tenant('api_tokens', $ctx)->insert([
            'id' => $id,
            'name' => $name,
            'notes' => $notes !== '' ? $notes : null,
            'token_prefix' => $prefix,
            'refresh_hash' => $this->hasher->hash($refreshPlain),
            'access_json' => json_encode($expanded['access'], JSON_THROW_ON_ERROR),
            'permissions_json' => json_encode($expanded['permissions'], JSON_THROW_ON_ERROR),
            'created_by_user_id' => $createdBy,
            'expires_at' => $expiresAt,
            'refresh_expires_at' => $refreshExpiresAt,
            'last_used_at' => null,
            'revoked_at' => null,
            'enabled' => true,
        ]);
        $row = $this->requireRow($ctx, $id);
        $accessJwt = $this->issueAccess($ctx->tenantId(), $row);

        return [
            'token' => $this->publicRow($row),
            'refresh_token' => $refreshPlain,
            'access_token' => $accessJwt,
            'token_type' => 'Bearer',
            'expires_in' => $this->jwt->accessTtlSeconds(),
        ];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function update(string $id, array $payload): array
    {
        $this->auth('api.tokens.write');
        $ctx = $this->current->requireTenant();
        $row = $this->requireActive($ctx, $id);
        $patch = [];
        if (array_key_exists('name', $payload)) {
            $name = trim((string) $payload['name']);
            if ($name === '' || strlen($name) > 128) {
                throw new ValidationException(['name' => ['invalid']]);
            }
            $patch['name'] = $name;
        }
        if (array_key_exists('notes', $payload)) {
            $notes = $payload['notes'] === null ? null : trim((string) $payload['notes']);
            if ($notes !== null && strlen($notes) > 255) {
                throw new ValidationException(['notes' => ['too_long']]);
            }
            $patch['notes'] = $notes !== '' ? $notes : null;
        }
        if (array_key_exists('enabled', $payload)) {
            $patch['enabled'] = (bool) $payload['enabled'];
        }
        if ($patch !== []) {
            $this->factory->tenant('api_tokens', $ctx)->update($id, $patch);
        }

        return $this->publicRow($this->requireRow($ctx, $id));
    }

    public function revoke(string $id): void
    {
        $this->auth('api.tokens.write');
        $ctx = $this->current->requireTenant();
        $this->requireActive($ctx, $id);
        $this->factory->tenant('api_tokens', $ctx)->update($id, [
            'revoked_at' => $this->clock->now()->format('Y-m-d H:i:s.u'),
            'enabled' => false,
        ]);
    }

    /**
     * @return array{access_token: string, token_type: string, expires_in: int, refresh_token: string}
     */
    public function refresh(string $refreshToken): array
    {
        [$tenantId, $tokenId] = $this->parseRefresh($refreshToken);
        $ctx = TenantContext::forTenant($tenantId);
        $row = $this->factory->tenant('api_tokens', $ctx)->find($tokenId);
        if ($row === null || !$this->isUsable($row)) {
            throw new AuthenticationException('Invalid refresh token');
        }
        if (!$this->hasher->verify($refreshToken, (string) $row['refresh_hash'])) {
            throw new AuthenticationException('Invalid refresh token');
        }
        $newRefresh = $this->mintRefresh($tenantId, $tokenId);
        $this->factory->tenant('api_tokens', $ctx)->update($tokenId, [
            'refresh_hash' => $this->hasher->hash($newRefresh),
            'token_prefix' => self::REFRESH_PREFIX . '…' . substr($newRefresh, -4),
            'last_used_at' => $this->clock->now()->format('Y-m-d H:i:s.u'),
        ]);
        $fresh = $this->requireRow($ctx, $tokenId);

        return [
            'access_token' => $this->issueAccess($tenantId, $fresh),
            'token_type' => 'Bearer',
            'expires_in' => $this->jwt->accessTtlSeconds(),
            'refresh_token' => $newRefresh,
        ];
    }

    public function revokeByRefresh(string $refreshToken): void
    {
        try {
            [$tenantId, $tokenId] = $this->parseRefresh($refreshToken);
        } catch (AuthenticationException) {
            return;
        }
        $ctx = TenantContext::forTenant($tenantId);
        $row = $this->factory->tenant('api_tokens', $ctx)->find($tokenId);
        if ($row === null) {
            return;
        }
        if (!$this->hasher->verify($refreshToken, (string) $row['refresh_hash'])) {
            return;
        }
        $this->factory->tenant('api_tokens', $ctx)->update($tokenId, [
            'revoked_at' => $this->clock->now()->format('Y-m-d H:i:s.u'),
            'enabled' => false,
        ]);
    }

    /** @param array<string, mixed> $row */
    private function issueAccess(string $tenantId, array $row): string
    {
        $access = $this->decodeMap($row['access_json'] ?? '{}');
        $perms = $this->decodeList($row['permissions_json'] ?? '[]');

        return $this->jwt->issue([
            'sub' => 'api_token:' . (string) $row['id'],
            'tid' => $tenantId,
            'access' => $access,
            'perms' => $perms,
            'jti' => Ulid::generate(),
        ]);
    }

    private function mintRefresh(string $tenantId, string $tokenId): string
    {
        return self::REFRESH_PREFIX . $tenantId . '_' . $tokenId . '_' . bin2hex(random_bytes(24));
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function parseRefresh(string $refreshToken): array
    {
        $refreshToken = trim($refreshToken);
        if (!str_starts_with($refreshToken, self::REFRESH_PREFIX)) {
            throw new AuthenticationException('Invalid refresh token');
        }
        $body = substr($refreshToken, strlen(self::REFRESH_PREFIX));
        $parts = explode('_', $body, 3);
        if (count($parts) !== 3 || !Ulid::isValid($parts[0]) || !Ulid::isValid($parts[1]) || $parts[2] === '') {
            throw new AuthenticationException('Invalid refresh token');
        }

        return [$parts[0], $parts[1]];
    }

    /** @param array<string, mixed> $row */
    private function isUsable(array $row): bool
    {
        if (!(bool) ($row['enabled'] ?? false)) {
            return false;
        }
        if (($row['revoked_at'] ?? null) !== null && (string) $row['revoked_at'] !== '') {
            return false;
        }
        $now = $this->clock->now();
        foreach (['expires_at', 'refresh_expires_at'] as $col) {
            $raw = $row[$col] ?? null;
            if (!is_string($raw) || $raw === '') {
                continue;
            }
            try {
                if ($now > new \DateTimeImmutable($raw)) {
                    return false;
                }
            } catch (\Exception) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function publicRow(array $row): array
    {
        $access = $this->decodeMap($row['access_json'] ?? '{}');

        return [
            'id' => (string) $row['id'],
            'name' => (string) $row['name'],
            'notes' => isset($row['notes']) && $row['notes'] !== null && $row['notes'] !== '' ? (string) $row['notes'] : null,
            'token_prefix' => (string) $row['token_prefix'],
            'access' => $access,
            'access_summary' => $this->expander->summary($access),
            'permissions' => $this->decodeList($row['permissions_json'] ?? '[]'),
            'enabled' => (bool) ($row['enabled'] ?? false),
            'expires_at' => $this->isoOrNull($row['expires_at'] ?? null),
            'refresh_expires_at' => $this->isoOrNull($row['refresh_expires_at'] ?? null),
            'last_used_at' => $this->isoOrNull($row['last_used_at'] ?? null),
            'created_at' => $this->isoOrNull($row['created_at'] ?? null),
            'created_by_user_id' => isset($row['created_by_user_id']) && is_string($row['created_by_user_id']) && $row['created_by_user_id'] !== ''
                ? $row['created_by_user_id']
                : null,
        ];
    }

    /** @return array<string, mixed> */
    private function requireRow(TenantContext $ctx, string $id): array
    {
        Ulid::assertValid($id);
        $row = $this->factory->tenant('api_tokens', $ctx)->find($id);
        if ($row === null) {
            throw new NotFoundException('API token not found');
        }

        return $row;
    }

    /** @return array<string, mixed> */
    private function requireActive(TenantContext $ctx, string $id): array
    {
        $row = $this->requireRow($ctx, $id);
        if (($row['revoked_at'] ?? null) !== null && (string) $row['revoked_at'] !== '') {
            throw new NotFoundException('API token not found');
        }

        return $row;
    }

    private function parseOptionalDatetime(mixed $value, string $field): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value)) {
            throw new ValidationException([$field => ['invalid']]);
        }
        try {
            $dt = new \DateTimeImmutable($value);

            return $dt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
        } catch (\Exception) {
            throw new ValidationException([$field => ['invalid']]);
        }
    }

    private function isoOrNull(mixed $value): ?string
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        try {
            return (new \DateTimeImmutable($value))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
        } catch (\Exception) {
            return $value;
        }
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
        if (!is_array($decoded)) {
            return [];
        }

        return array_values(array_map(strval(...), $decoded));
    }

    private function auth(string $permission): void
    {
        $this->authorizer->authorize($this->session->requireIdentity(), $permission);
    }
}
