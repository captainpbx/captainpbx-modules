<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\SystemWatch\Tests;

use CaptainPbx\CaptainCore\Notification\NotificationCenter;
use CaptainPbx\Tests\Support\ApiTestCase;

final class AlertPrivacyTest extends ApiTestCase
{
    public function testOrganizationStaffReachOnlyTheirOwnAlerts(): void
    {
        $this->createPlatformAdmin();
        $csrf = (string) $this->login('admin', 'correct-horse-battery')['csrf'];
        $ids = [];
        foreach (['acme' => 'Acme', 'globex' => 'Globex'] as $slug => $name) {
            $made = $this->api('POST', '/api/v1/tenants', ['name' => $name, 'slug' => $slug], [], $csrf);
            self::assertResponseStatusCodeSame(201);
            $ids[$slug] = (string) $made['tenant']['id'];
            $csrf = (string) $made['csrf'];
        }
        $this->api('POST', '/api/v1/users', [
            'username' => 'acmeadmin',
            'password' => 'acme-password-xx',
            'role' => 'tenant_admin',
            'tenant_id' => $ids['acme'],
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);

        $center = static::getContainer()->get(NotificationCenter::class);
        $own = $center->publish(title: 'Acme alert', body: 'x', subjectTenantId: $ids['acme']);
        $other = $center->publish(title: 'Globex alert', body: 'x', subjectTenantId: $ids['globex']);
        $platform = $center->publish(title: 'Platform alert', body: 'x');

        $csrf = (string) $this->login('acmeadmin', 'acme-password-xx')['csrf'];
        $list = $this->api('GET', '/api/v1/captaincore/notifications');
        self::assertResponseIsSuccessful();
        self::assertSame(['Acme alert'], array_column($list['notifications'], 'title'));
        self::assertSame(1, $list['unread']);

        foreach ([$other, $platform] as $row) {
            foreach (['read', 'dismiss'] as $action) {
                $this->api('POST', '/api/v1/captaincore/notifications/' . $row['id'] . '/' . $action, [], [], $csrf);
                self::assertResponseStatusCodeSame(404);
            }
        }

        $read = $this->api('POST', '/api/v1/captaincore/notifications/' . $own['id'] . '/read', [], [], $csrf);
        self::assertResponseIsSuccessful();
        $all = $this->api('POST', '/api/v1/captaincore/notifications/dismiss-all', [], [], (string) $read['csrf']);
        self::assertResponseIsSuccessful();
        self::assertSame(1, $all['dismissed']);

        $this->login('admin', 'correct-horse-battery');
        $titles = array_column($this->api('GET', '/api/v1/captaincore/notifications')['notifications'], 'title');
        self::assertContains('Globex alert', $titles);
        self::assertContains('Platform alert', $titles);
        self::assertNotContains('Acme alert', $titles);
    }
}
