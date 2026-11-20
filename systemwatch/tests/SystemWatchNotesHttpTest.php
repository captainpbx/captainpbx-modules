<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\SystemWatch\Tests;

use CaptainPbx\Tests\Support\ApiTestCase;

final class SystemWatchNotesHttpTest extends ApiTestCase
{
    public function testOwnerCanManageNotesAndCriticalIsShared(): void
    {
        $this->createPlatformAdmin();
        $this->createPlatformAdmin('bob', 'correct-horse-battery');
        $admin = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $admin['csrf'];
        $tenant = $this->api('POST', '/api/v1/tenants', ['name' => 'Acme', 'slug' => 'acme'], [], $csrf);
        $csrf = (string) $tenant['csrf'];
        $sel = $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tenant['tenant']['id']], [], $csrf);
        $tenantId = (string) $tenant['tenant']['id'];
        $csrf = (string) $sel['csrf'];

        $empty = $this->api('GET', '/api/v1/systemwatch/notes');
        self::assertSame([], $empty['notes']);
        self::assertSame(0, $empty['total']);

        $private = $this->api(
            'POST',
            '/api/v1/systemwatch/notes',
            ['body' => 'Night shift only', 'is_critical' => false],
            [],
            $csrf,
        );
        self::assertSame('Night shift only', $private['note']['body']);
        self::assertFalse($private['note']['is_critical']);
        self::assertSame('personal', $private['note']['visibility']);
        self::assertTrue($private['note']['mine']);

        $critical = $this->api(
            'POST',
            '/api/v1/systemwatch/notes',
            ['body' => 'SIP trunk down', 'visibility' => 'public'],
            [],
            (string) $private['csrf'],
        );
        self::assertTrue($critical['note']['is_critical']);
        self::assertSame('public', $critical['note']['visibility']);
        $criticalId = (string) $critical['note']['id'];
        $privateId = (string) $private['note']['id'];

        $mine = $this->api('GET', '/api/v1/systemwatch/notes');
        self::assertSame(2, $mine['total']);
        self::assertTrue($mine['notes'][0]['is_critical']);

        $search = $this->api('GET', '/api/v1/systemwatch/notes?q=trunk');
        self::assertSame(1, $search['total']);
        self::assertSame('SIP trunk down', $search['notes'][0]['body']);

        $this->login('bob', 'correct-horse-battery');
        $this->selectTenant($tenantId);
        $shared = $this->api('GET', '/api/v1/systemwatch/notes');
        self::assertSame(1, $shared['total']);
        self::assertSame($criticalId, $shared['notes'][0]['id']);
        self::assertFalse($shared['notes'][0]['mine']);

        $deny = $this->api('PATCH', '/api/v1/systemwatch/notes/' . $criticalId, ['body' => 'nope'], [], $this->csrfToken());
        self::assertArrayHasKey('error', $deny);

        $this->login('admin', 'correct-horse-battery');
        $this->selectTenant($tenantId);
        $csrf = $this->csrfToken();
        $edited = $this->api('PATCH', '/api/v1/systemwatch/notes/' . $privateId, ['body' => 'Updated handoff'], [], $csrf);
        self::assertSame('Updated handoff', $edited['note']['body']);

        $flagged = $this->api('PATCH', '/api/v1/systemwatch/notes/' . $privateId, ['visibility' => 'public'], [], (string) $edited['csrf']);
        self::assertTrue($flagged['note']['is_critical']);
        self::assertSame('public', $flagged['note']['visibility']);

        $this->login('bob', 'correct-horse-battery');
        $this->selectTenant($tenantId);
        $nowShared = $this->api('GET', '/api/v1/systemwatch/notes');
        self::assertSame(2, $nowShared['total']);

        $this->login('admin', 'correct-horse-battery');
        $this->selectTenant($tenantId);
        $csrf = $this->csrfToken();
        $gone = $this->api('DELETE', '/api/v1/systemwatch/notes/' . $privateId, [], [], $csrf);
        self::assertTrue($gone['ok']);
        $left = $this->api('GET', '/api/v1/systemwatch/notes');
        self::assertSame(1, $left['total']);
        self::assertSame($criticalId, $left['notes'][0]['id']);
    }

    public function testEmptyNoteIsRejected(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $tenant = $this->api('POST', '/api/v1/tenants', ['name' => 'Acme', 'slug' => 'acme'], [], $csrf);
        $csrf = (string) $tenant['csrf'];
        $sel = $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tenant['tenant']['id']], [], $csrf);
        $this->api('POST', '/api/v1/systemwatch/notes', ['body' => '   '], [], (string) $sel['csrf']);
        self::assertResponseStatusCodeSame(422);
    }

    public function testNotesStayInsideTheSelectedTenant(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $a = $this->api('POST', '/api/v1/tenants', ['name' => 'A', 'slug' => 'ten-a'], [], $csrf);
        $csrf = (string) $a['csrf'];
        $b = $this->api('POST', '/api/v1/tenants', ['name' => 'B', 'slug' => 'ten-b'], [], $csrf);
        $csrf = (string) $b['csrf'];

        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $a['tenant']['id']], [], $csrf);
        $this->api('POST', '/api/v1/systemwatch/notes', ['body' => 'Acme only', 'visibility' => 'public'], [], $this->csrfToken());

        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $b['tenant']['id']], [], $this->csrfToken());
        $other = $this->api('GET', '/api/v1/systemwatch/notes');
        self::assertSame(0, $other['total']);
        self::assertTrue($other['scoped'] ?? false);

        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $a['tenant']['id']], [], $this->csrfToken());
        $mine = $this->api('GET', '/api/v1/systemwatch/notes');
        self::assertSame(1, $mine['total']);
        self::assertSame('Acme only', $mine['notes'][0]['body']);
    }

    public function testSystemWorkspacePlatformNotes(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $empty = $this->api('GET', '/api/v1/systemwatch/notes');
        self::assertSame([], $empty['notes']);
        self::assertTrue($empty['scoped'] ?? false);
        self::assertSame('system', $empty['workspace'] ?? null);

        $created = $this->api(
            'POST',
            '/api/v1/systemwatch/notes',
            ['body' => 'Platform ops note', 'visibility' => 'public'],
            [],
            (string) $login['csrf'],
        );
        self::assertSame('Platform ops note', $created['note']['body'] ?? null);

        $listed = $this->api('GET', '/api/v1/systemwatch/notes');
        self::assertSame(1, $listed['total']);
        self::assertSame('Platform ops note', $listed['notes'][0]['body']);
    }

    private function selectTenant(string $tenantId): void
    {
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tenantId], [], $this->csrfToken());
    }
}
