<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Logs\Tests;

use CaptainPbx\Tests\Support\ApiTestCase;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;

final class LogsHttpTest extends ApiTestCase
{
    public function testPlatformSourcesAndTenantTrace(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) ($login['csrf'] ?? $this->csrfToken());

        $sources = $this->api('GET', '/api/v1/logs/sources');
        self::assertResponseIsSuccessful();
        self::assertNotEmpty($sources['sources'] ?? []);

        $tail = $this->api('GET', '/api/v1/logs/tail?source=all&lines=50');
        self::assertResponseIsSuccessful();
        self::assertArrayHasKey('lines', $tail);
        self::assertArrayHasKey('via', $tail);

        $tenant = $this->api('POST', '/api/v1/tenants', ['name' => 'Logs Lab', 'slug' => 'logs-lab'], [], $csrf);
        $csrf = (string) $tenant['csrf'];
        $tenantId = (string) $tenant['tenant']['id'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tenantId], [], $csrf);

        /** @var RecordsFactory $factory */
        $factory = static::getContainer()->get(RecordsFactory::class);
        $ctx = TenantContext::forTenant($tenantId);
        $factory->tenant('cdr_records', $ctx)->insert([
            'uniqueid' => 'uid-logs-1',
            'linkedid' => 'lid-logs-1',
            'source' => '1001',
            'destination' => '1002',
            'start_at' => '2026-09-07 10:00:00.000000',
            'duration' => 12,
            'billsec' => 10,
            'disposition' => 'ANSWERED',
            'hangup_cause' => 'NORMAL_CLEARING',
        ]);
        $factory->tenant('logs_activity_events', $ctx)->insert([
            'level' => 'info',
            'category' => 'voice',
            'message' => 'Dialplan answered 1002',
            'uniqueid' => 'uid-logs-1',
            'linkedid' => 'lid-logs-1',
            'extension' => '1002',
            'occurred_at' => '2026-09-07 10:00:01.000000',
        ]);

        $activity = $this->api('GET', '/api/v1/logs/activity');
        self::assertResponseIsSuccessful();
        self::assertGreaterThanOrEqual(1, count($activity['events'] ?? []));

        $trace = $this->api('GET', '/api/v1/logs/trace?q=lid-logs-1');
        self::assertResponseIsSuccessful();
        $kinds = array_column($trace['items'] ?? [], 'kind');
        self::assertContains('cdr', $kinds);
        self::assertContains('activity', $kinds);

        $this->api('GET', '/api/v1/logs/sources');
        self::assertResponseStatusCodeSame(403);
    }
}
