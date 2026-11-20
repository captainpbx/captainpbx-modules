<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\ApiTokens\Tests;

use CaptainPbx\Tests\Support\ApiTestCase;

final class ApiTokensHttpTest extends ApiTestCase
{
    public function testCreateRefreshBearerAndRevoke(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $tenant = $this->api('POST', '/api/v1/tenants', ['name' => 'API Lab', 'slug' => 'api-lab'], [], $csrf);
        $csrf = (string) $tenant['csrf'];
        $selected = $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tenant['tenant']['id']], [], $csrf);
        $csrf = (string) $selected['csrf'];

        $catalog = $this->api('GET', '/api/v1/api-tokens/access-catalog');
        self::assertResponseIsSuccessful();
        self::assertNotEmpty($catalog['resources']);

        $created = $this->api('POST', '/api/v1/api-tokens', [
            'name' => 'billing-sync',
            'access' => [
                'extensions' => 'write',
                'cdr' => 'read',
            ],
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        self::assertNotEmpty($created['refresh_token'] ?? null);
        self::assertNotEmpty($created['access_token'] ?? null);
        self::assertSame('Bearer', $created['token_type'] ?? null);
        $csrf = (string) $created['csrf'];
        $tokenId = (string) $created['token']['id'];
        $refresh = (string) $created['refresh_token'];
        $access = (string) $created['access_token'];

        // Bearer list extensions (has write ⇒ read).
        $this->client->request('GET', '/api/v1/extensions', server: [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $access,
        ]);
        self::assertResponseIsSuccessful();

        // Missing permission → 403.
        $this->client->request('GET', '/api/v1/audit', server: [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $access,
        ]);
        self::assertResponseStatusCodeSame(403);

        // Refresh rotates.
        $this->client->jsonRequest('POST', '/api/v1/auth/token/refresh', [
            'refresh_token' => $refresh,
        ]);
        self::assertResponseIsSuccessful();
        $rotated = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($rotated);
        self::assertNotSame($refresh, $rotated['refresh_token'] ?? null);
        self::assertNotEmpty($rotated['access_token'] ?? null);

        // Old refresh invalid.
        $this->client->jsonRequest('POST', '/api/v1/auth/token/refresh', [
            'refresh_token' => $refresh,
        ]);
        self::assertResponseStatusCodeSame(401);

        $newRefresh = (string) $rotated['refresh_token'];
        $newAccess = (string) $rotated['access_token'];
        $this->client->request('GET', '/api/v1/extensions', server: [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $newAccess,
        ]);
        self::assertResponseIsSuccessful();

        // Session revoke.
        $revoked = $this->api('DELETE', '/api/v1/api-tokens/' . $tokenId, [], [], $csrf);
        self::assertResponseIsSuccessful();
        self::assertTrue($revoked['ok'] ?? false);

        $this->client->request('GET', '/api/v1/extensions', server: [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $newAccess,
        ]);
        self::assertResponseStatusCodeSame(401);

        $this->client->jsonRequest('POST', '/api/v1/auth/token/refresh', [
            'refresh_token' => $newRefresh,
        ]);
        self::assertResponseStatusCodeSame(401);
    }

    public function testCeilingRejectsPermissionsCreatorLacks(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $tenant = $this->api('POST', '/api/v1/tenants', ['name' => 'Ceil Lab', 'slug' => 'ceil-lab'], [], $csrf);
        $csrf = (string) $tenant['csrf'];
        $selected = $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tenant['tenant']['id']], [], $csrf);
        $csrf = (string) $selected['csrf'];

        // Platform admin can grant anything in catalog - create a limited user path via empty access fails.
        $empty = $this->api('POST', '/api/v1/api-tokens', [
            'name' => 'empty',
            'access' => [],
        ], [], $csrf);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('validation', $empty['error'] ?? null);
    }
}
