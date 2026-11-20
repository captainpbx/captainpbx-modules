<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Audit\Tests;

use CaptainPbx\Tests\Support\ApiTestCase;

final class AuditHttpTest extends ApiTestCase
{
    public function testAuditListsUiCrudAndLoginWithoutSecretsOrJunk(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $this->api('POST', '/api/v1/tenants', ['name' => 'Audited', 'slug' => 'audited'], [], $csrf);
        $events = $this->api('GET', '/api/v1/audit');
        self::assertResponseIsSuccessful();
        self::assertNotEmpty($events['events']);
        self::assertSame('UTC', $events['timezone']);

        self::assertArrayHasKey('page', $events);
        self::assertArrayHasKey('per_page', $events);
        self::assertArrayHasKey('has_more', $events);
        self::assertGreaterThanOrEqual(1, (int) $events['page']);
        self::assertGreaterThanOrEqual(1, count($events['events']));
        if (empty($events['has_more'])) {
            self::assertSame(count($events['events']), (int) $events['total']);
        } else {
            self::assertCount((int) $events['per_page'], $events['events']);
        }

        $actions = array_column($events['events'], 'action');
        self::assertContains('Created', $actions);
        self::assertContains('Signed in', $actions);
        self::assertNotContains('insert', $actions);
        self::assertNotContains('update', $actions);

        $created = null;
        foreach ($events['events'] as $event) {
            self::assertArrayHasKey('who', $event);
            self::assertArrayHasKey('what', $event);
            self::assertArrayHasKey('details', $event);
            self::assertArrayNotHasKey('before_json', $event);
            self::assertArrayNotHasKey('after_json', $event);
            if ($event['action'] === 'Created' && str_contains((string) $event['what'], 'Audited')) {
                $created = $event;
            }
        }
        self::assertNotNull($created);
        self::assertSame('admin', $created['who']);
        self::assertNotEmpty($created['who_id'] ?? null);
        self::assertStringContainsString('UTC', (string) $created['when']);
        $fields = array_column($created['details']['changes'], 'field');
        self::assertContains('Name', $fields);
        $reqLabels = array_column($created['details']['request'], 'label');
        self::assertContains('Method', $reqLabels);
        self::assertContains('Path', $reqLabels);
        self::assertContains('IP address', $reqLabels);
        $reqValues = array_column($created['details']['request'], 'value', 'label');
        self::assertSame('POST', $reqValues['Method'] ?? null);
        self::assertSame('/api/v1/tenants', $reqValues['Path'] ?? null);

        $blob = json_encode($events);
        self::assertIsString($blob);
        self::assertStringNotContainsString('$argon2id$', $blob);
        self::assertStringNotContainsString('auth_login_events', $blob);
        self::assertStringNotContainsString('failed_login_count', $blob);
    }

    public function testSystemNavShowsCaptainAudit(): void
    {
        $this->createPlatformAdmin();
        $this->login('admin', 'correct-horse-battery');
        $nav = $this->api('GET', '/api/v1/captaincore/nav');
        self::assertResponseIsSuccessful();
        self::assertSame('system', $nav['view']);
        $audit = null;
        foreach ($nav['items'] as $item) {
            if (($item['id'] ?? '') === 'audit') {
                $audit = $item;
                break;
            }
        }
        self::assertNotNull($audit);
        self::assertSame('Captain Audit', $audit['label']);
        self::assertSame('system', $audit['category']);
        self::assertSame('platform', $audit['scope']);
        self::assertSame('/audit', $audit['path']);
    }

    public function testAuditBindsActorFiltersAndPaginates(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $created = $this->api('POST', '/api/v1/tenants', ['name' => 'FilterMe', 'slug' => 'filter-me'], [], $csrf);
        $csrf = (string) $created['csrf'];
        $tid = (string) $created['tenant']['id'];
        $this->api('PATCH', '/api/v1/tenants/' . $tid, ['name' => 'FilterMe2'], [], $csrf);

        $actors = $this->api('GET', '/api/v1/audit/actors');
        self::assertResponseIsSuccessful();
        $names = array_column($actors['actors'], 'username');
        self::assertContains('admin', $names);

        $byWho = $this->api('GET', '/api/v1/audit?who=admin&q=FilterMe');
        self::assertResponseIsSuccessful();
        self::assertNotEmpty($byWho['events']);
        foreach ($byWho['events'] as $event) {
            self::assertSame('admin', $event['who']);
        }
        $actions = array_column($byWho['events'], 'action');
        self::assertContains('Created', $actions);
        self::assertContains('Updated', $actions);

        $today = (new \DateTimeImmutable('now'))->format('Y-m-d');
        $ranged = $this->api('GET', '/api/v1/audit?from=' . $today . '&to=' . $today);
        self::assertResponseIsSuccessful();
        self::assertGreaterThanOrEqual(1, (int) $ranged['total']);
        self::assertNotNull($ranged['page_count']);

        $factory = static::getContainer()->get(\CaptainPbx\CaptainCore\Database\Repository\RecordsFactory::class);
        $rows = $factory->system('audit_events');
        for ($i = 0; $i < 30; $i++) {
            $rows->insert([
                'action' => 'insert',
                'entity_type' => 'tenants_tenants',
                'entity_id' => 'seed' . $i,
                'actor_username' => 'admin',
                'request_id' => 'page-seed-' . $i,
            ]);
        }
        $page1 = $this->api('GET', '/api/v1/audit?who=admin&per_page=10&page=1');
        self::assertResponseIsSuccessful();
        self::assertCount(10, $page1['events']);
        self::assertGreaterThanOrEqual(31, (int) $page1['total']);
        self::assertGreaterThanOrEqual(4, (int) $page1['page_count']);
        self::assertTrue($page1['has_more']);
        $page2 = $this->api('GET', '/api/v1/audit?who=admin&per_page=10&page=2');
        self::assertCount(10, $page2['events']);
        self::assertNotSame($page1['events'][0]['id'], $page2['events'][0]['id']);

        $emptyWho = $this->api('GET', '/api/v1/audit?who=nobody-here');
        self::assertSame(0, (int) $emptyWho['total']);
        self::assertSame([], $emptyWho['events']);
    }
}
