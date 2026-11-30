<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\SystemWatch\Tests;

use CaptainPbx\CaptainCore\Notification\NotificationCenter;
use CaptainPbx\CaptainCore\Notification\NotificationSeverity;
use CaptainPbx\Tests\Support\ApiTestCase;

final class SystemWatchHttpTest extends ApiTestCase
{
    public function testSystemSnapshotReturnsPlatformWidgetsOnly(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');

        $body = $this->api('GET', '/api/v1/systemwatch');
        self::assertArrayHasKey('systemwatch', $body);
        self::assertIsArray($body['systemwatch']['widgets'] ?? null);
        $ids = array_map(static fn (array $row): string => (string) $row['id'], $body['systemwatch']['widgets']);
        sort($ids);
        self::assertSame(
            ['alerts', 'asterisk_connection', 'disk_usage', 'notes', 'process_status', 'system_health'],
            $ids,
        );

        $health = null;
        foreach ($body['systemwatch']['widgets'] as $tile) {
            if ($tile['id'] === 'system_health') {
                $health = $tile;
            }
        }
        self::assertIsArray($health);
        self::assertSame('System health', $health['title']);
        self::assertIsArray($health['data']['metrics'] ?? null);
        $metricIds = array_map(static fn (array $row): string => (string) $row['id'], $health['data']['metrics']);
        self::assertContains('cpu', $metricIds);
        self::assertContains('memory', $metricIds);
        self::assertContains('network', $metricIds);
        self::assertContains('disk', $metricIds);
        self::assertArrayNotHasKey('services', $health['data']);
        self::assertIsArray($health['data']['history'] ?? null);
        self::assertArrayHasKey('today', $health['data']['history']);
        self::assertArrayHasKey('7d', $health['data']['history']);
        self::assertArrayHasKey('30d', $health['data']['history']);

        $process = null;
        foreach ($body['systemwatch']['widgets'] as $tile) {
            if ($tile['id'] === 'process_status') {
                $process = $tile;
            }
        }
        self::assertIsArray($process);
        self::assertSame('Process health', $process['title']);
        self::assertIsArray($process['data']['processes'] ?? null);
        $disk = $this->widgetData($body, 'disk_usage');
        self::assertIsArray($disk['filesystems'] ?? null);
        self::assertNotEmpty($disk['filesystems']);
        self::assertSame('system', $health['data']['scope'] ?? null);
        self::assertSame('system', $body['systemwatch']['workspace'] ?? null);
        self::assertTrue($this->widgetData($body, 'notes')['scoped'] ?? false);
        self::assertSame('system', $this->widgetData($body, 'notes')['workspace'] ?? null);
        self::assertSame('system', $this->widgetData($body, 'alerts')['scope'] ?? null);
        self::assertSame('system', $this->widgetData($body, 'asterisk_connection')['scope'] ?? null);

        $missingTenant = $this->api('GET', '/api/v1/systemwatch/widgets/calls');
        self::assertSame('not_found', $missingTenant['error'] ?? null);

        $refresh = $this->api('POST', '/api/v1/systemwatch/refresh', [], [], (string) $login['csrf']);
        self::assertTrue($refresh['refreshed']);
        self::assertArrayHasKey('generated_at', $refresh['systemwatch']);
        self::assertCount(count($ids), $refresh['systemwatch']['widgets']);

        $prefs = $this->api('GET', '/api/v1/auth/preferences');
        self::assertFalse($prefs['preferences']['sidebar_collapsed']);
        self::assertSame([], $prefs['preferences']['pulse_layout']);
        self::assertSame('', $prefs['preferences']['pulse_notes']);
    }

    public function testCatalogReturnsShellsWithoutLiveData(): void
    {
        $this->createPlatformAdmin();
        $this->login('admin', 'correct-horse-battery');

        $body = $this->api('GET', '/api/v1/systemwatch/widgets');
        self::assertSame('system', $body['workspace'] ?? null);
        self::assertIsArray($body['widgets'] ?? null);
        $ids = array_map(static fn (array $row): string => (string) $row['id'], $body['widgets']);
        sort($ids);
        self::assertSame(
            ['alerts', 'asterisk_connection', 'disk_usage', 'notes', 'process_status', 'system_health'],
            $ids,
        );
        foreach ($body['widgets'] as $tile) {
            self::assertArrayHasKey('title', $tile);
            self::assertArrayHasKey('w', $tile);
            self::assertArrayHasKey('h', $tile);
            self::assertArrayNotHasKey('data', $tile);
            self::assertArrayNotHasKey('metrics', $tile);
        }
        $ordered = array_map(static fn (array $row): string => (string) $row['id'], $body['widgets']);
        self::assertSame(
            ['system_health', 'alerts', 'process_status', 'disk_usage', 'asterisk_connection', 'notes'],
            $ordered,
        );
        $sizes = [];
        foreach ($body['widgets'] as $tile) {
            $sizes[$tile['id']] = [$tile['w'], $tile['h']];
        }
        self::assertSame([
            'system_health' => [12, 3],
            'alerts' => [6, 4],
            'process_status' => [6, 4],
            'disk_usage' => [6, 3],
            'asterisk_connection' => [6, 3],
            'notes' => [12, 4],
        ], $sizes);

        $health = $this->api('GET', '/api/v1/systemwatch/widgets/system_health');
        self::assertSame('system_health', $health['widget']['id'] ?? null);
        self::assertSame('System health', $health['widget']['title'] ?? null);
        self::assertIsArray($health['widget']['data']['metrics'] ?? null);
        self::assertArrayHasKey('generated_at', $health['widget']);

        $missing = $this->api('GET', '/api/v1/systemwatch/widgets/not_a_widget');
        self::assertSame('not_found', $missing['error'] ?? null);
    }

    public function testTenantWidgetsScopeToSelectedTenant(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $acme = $this->api('POST', '/api/v1/tenants', ['name' => 'Acme', 'slug' => 'acme'], [], $csrf);
        $csrf = (string) $acme['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $acme['tenant']['id']], [], $csrf);

        $this->api('POST', '/api/v1/users', [
            'username' => 'alice',
            'password' => 'alice-password',
            'role' => 'tenant_user',
        ], [], $this->csrfToken());

        $body = $this->api('GET', '/api/v1/systemwatch');
        self::assertSame('tenant', $body['systemwatch']['workspace'] ?? null);
        $ids = array_map(static fn (array $row): string => (string) $row['id'], $body['systemwatch']['widgets']);
        sort($ids);
        self::assertSame(['alerts', 'endpoints', 'notes'], $ids);
        $tenantCatalog = $this->api('GET', '/api/v1/systemwatch/widgets');
        $tenantOrdered = array_map(static fn (array $row): string => (string) $row['id'], $tenantCatalog['widgets'] ?? []);
        self::assertSame(['endpoints', 'alerts', 'notes'], $tenantOrdered);
        $sizes = [];
        foreach ($tenantCatalog['widgets'] as $tile) {
            $sizes[$tile['id']] = [$tile['w'], $tile['h']];
        }
        self::assertSame(['endpoints' => [6, 4], 'alerts' => [6, 4], 'notes' => [12, 4]], $sizes);
        self::assertSame('tenant', $this->widgetData($body, 'alerts')['scope'] ?? null);
        self::assertTrue($this->widgetData($body, 'endpoints')['scoped'] ?? false);
        self::assertArrayHasKey('total', $this->widgetData($body, 'endpoints'));
        self::assertArrayHasKey('online', $this->widgetData($body, 'endpoints'));
        self::assertArrayHasKey('items', $this->widgetData($body, 'endpoints'));
        self::assertTrue($this->widgetData($body, 'notes')['scoped'] ?? false);
        self::assertSame('tenant', $this->widgetData($body, 'notes')['workspace'] ?? null);

        $denied = $this->api('GET', '/api/v1/systemwatch/widgets/system_health');
        self::assertSame('not_found', $denied['error'] ?? null);
        $deniedAmi = $this->api('GET', '/api/v1/systemwatch/widgets/asterisk_connection');
        self::assertSame('not_found', $deniedAmi['error'] ?? null);
    }

    public function testTenantAlertsShowOnlyThatOrganization(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $acme = $this->api('POST', '/api/v1/tenants', ['name' => 'Acme', 'slug' => 'acme'], [], $csrf);
        $csrf = (string) $acme['csrf'];
        $globex = $this->api('POST', '/api/v1/tenants', ['name' => 'Globex', 'slug' => 'globex'], [], $csrf);
        $csrf = (string) $globex['csrf'];

        $center = static::getContainer()->get(NotificationCenter::class);
        $center->publish('Acme trunk down', 'Acme trunk is unreachable.', NotificationSeverity::Critical, 'trunks', null, (string) $acme['tenant']['id']);
        $center->publish('Globex trunk down', 'Globex trunk is unreachable.', NotificationSeverity::Critical, 'trunks', null, (string) $globex['tenant']['id']);
        $center->publish('Appliance disk full', 'Free up space.', NotificationSeverity::Warning, 'system');

        $platform = $this->api('GET', '/api/v1/systemwatch/widgets/alerts');
        $platformTitles = array_column($platform['widget']['data']['items'] ?? [], 'title');
        self::assertContains('Appliance disk full', $platformTitles);
        self::assertNotContains('Acme trunk down', $platformTitles);

        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $acme['tenant']['id']], [], $csrf);
        $acmeAlerts = $this->api('GET', '/api/v1/systemwatch/widgets/alerts');
        self::assertSame('tenant', $acmeAlerts['widget']['data']['scope'] ?? null);
        self::assertSame(['Acme trunk down'], array_column($acmeAlerts['widget']['data']['items'] ?? [], 'title'));
        self::assertSame(1, $acmeAlerts['widget']['data']['unread'] ?? null);

        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $globex['tenant']['id']], [], $this->csrfToken());
        $globexAlerts = $this->api('GET', '/api/v1/systemwatch/widgets/alerts');
        self::assertSame(['Globex trunk down'], array_column($globexAlerts['widget']['data']['items'] ?? [], 'title'));
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function widgetData(array $body, string $id): array
    {
        foreach ($body['systemwatch']['widgets'] as $tile) {
            if (($tile['id'] ?? '') === $id) {
                return is_array($tile['data'] ?? null) ? $tile['data'] : [];
            }
        }

        return [];
    }
}
