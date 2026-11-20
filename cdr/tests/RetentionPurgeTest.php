<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CDR\Tests;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Retention\RetentionPolicy;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Events\CelRow;
use CaptainPbx\CaptainCore\Events\EventManager;
use CaptainPbx\CaptainCore\Events\InMemoryCelSource;
use CaptainPbx\Tests\Support\ApiTestCase;
use DateTimeImmutable;

final class RetentionPurgeTest extends ApiTestCase
{
    public function testIngestPurgesExpiredDetailAndKeepsDailyRollup(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $t = $this->api('POST', '/api/v1/tenants', ['name' => 'Keep', 'slug' => 'keep'], [], $csrf);
        $tid = (string) $t['tenant']['id'];
        $csrf = (string) $t['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tid], [], $csrf);

        $factory = static::getContainer()->get(RecordsFactory::class);
        $factory->system(RetentionPolicy::TABLE)->insert([
            'enabled' => 1,
            'cdr_events_days' => 7,
            'cdr_records_days' => 7,
            'cdr_report_daily_days' => 1095,
            'audit_events_days' => 730,
            'auth_login_events_days' => 90,
            'cel_source_days' => 7,
            'purge_batch_size' => 50,
        ]);

        $old = (new DateTimeImmutable('-40 days'))->format('Y-m-d H:i:s');
        $source = static::getContainer()->get(InMemoryCelSource::class);
        $source->push(new CelRow(1, 'CHAN_START', 'old', 'old', '1001', '1002', 'PJSIP/keep-1001', $tid, $old, []));
        $source->push(new CelRow(2, 'ANSWER', 'old', 'old', '1001', '1002', 'PJSIP/keep-1001', $tid, $old, []));
        $source->push(new CelRow(3, 'HANGUP', 'old', 'old', '1001', '1002', 'PJSIP/keep-1001', $tid, $old, []));
        $result = static::getContainer()->get(EventManager::class)->runOnce();

        self::assertSame(3, $result['processed']);
        self::assertGreaterThan(0, $result['purged']['cdr_records']);

        $ctx = TenantContext::forTenant($tid);
        self::assertSame(0, $factory->tenant('cdr_records', $ctx)->count());
        self::assertSame(0, $factory->tenant('cdr_events', $ctx)->count());
        self::assertGreaterThan(0, $factory->tenant('cdr_report_daily', $ctx)->count());
    }

    public function testCleanupStaysOffUntilEnabled(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $t = $this->api('POST', '/api/v1/tenants', ['name' => 'KeepAll', 'slug' => 'keepall'], [], $csrf);
        $tid = (string) $t['tenant']['id'];
        $csrf = (string) $t['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tid], [], $csrf);

        $settings = $this->api('GET', '/api/v1/settings');
        self::assertFalse((bool) $settings['settings']['retention']['enabled']);

        $old = (new DateTimeImmutable('-40 days'))->format('Y-m-d H:i:s');
        $source = static::getContainer()->get(InMemoryCelSource::class);
        $source->push(new CelRow(1, 'CHAN_START', 'old', 'old', '1001', '1002', 'PJSIP/keepall-1001', $tid, $old, []));
        $source->push(new CelRow(2, 'HANGUP', 'old', 'old', '1001', '1002', 'PJSIP/keepall-1001', $tid, $old, []));
        $result = static::getContainer()->get(EventManager::class)->runOnce();
        self::assertSame(0, $result['purged']['cdr_records']);

        $factory = static::getContainer()->get(RecordsFactory::class);
        $ctx = TenantContext::forTenant($tid);
        self::assertGreaterThan(0, $factory->tenant('cdr_records', $ctx)->count());

        $csrf = (string) $this->api('GET', '/api/v1/auth/csrf')['token'];
        $this->api('PUT', '/api/v1/settings', [
            'retention' => [
                'enabled' => true,
                'cdr_events_days' => 7,
                'cdr_records_days' => 7,
                'cdr_report_daily_days' => 1095,
                'audit_events_days' => 730,
                'auth_login_events_days' => 90,
                'cel_source_days' => 7,
                'purge_batch_size' => 50,
            ],
        ], [], $csrf);
        $reclaim = $this->api('POST', '/api/v1/settings/maintenance/reclaim', [], [], $csrf);
        self::assertArrayHasKey('reclaim', $reclaim);
        self::assertArrayHasKey('note', $reclaim['reclaim']);
    }
}
