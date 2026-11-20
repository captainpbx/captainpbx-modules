<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Groups\Tests;

use CaptainPbx\Tests\Support\ApiTestCase;

final class GroupHttpTest extends ApiTestCase
{
    public function testCreateGroupAddMemberRejectCrossTenantUser(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];

        $a = $this->api('POST', '/api/v1/tenants', ['name' => 'Acme', 'slug' => 'acme'], [], $csrf);
        $csrf = (string) $a['csrf'];
        $b = $this->api('POST', '/api/v1/tenants', ['name' => 'Other', 'slug' => 'other'], [], $csrf);
        $csrf = (string) $b['csrf'];

        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $a['tenant']['id']], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $alice = $this->api('POST', '/api/v1/users', [
            'username' => 'alice',
            'password' => 'alice-password',
            'display_name' => 'Alice',
            'role' => 'tenant_user',
        ], [], $csrf);
        $csrf = (string) $alice['csrf'];
        $sales = $this->api('POST', '/api/v1/groups', ['name' => 'Sales', 'description' => 'Sales team'], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $sales['csrf'];
        $added = $this->api('POST', '/api/v1/groups/' . $sales['group']['id'] . '/members', [
            'user_id' => $alice['user']['id'],
        ], [], $csrf);
        self::assertContains($alice['user']['id'], $added['group']['members']);
        $csrf = (string) $added['csrf'];

        $listed = $this->api('GET', '/api/v1/groups');
        $salesRow = null;
        foreach ($listed['groups'] as $row) {
            if ($row['id'] === $sales['group']['id']) {
                $salesRow = $row;
                break;
            }
        }
        self::assertIsArray($salesRow);
        self::assertSame(1, $salesRow['member_count']);
        self::assertArrayNotHasKey('members', $salesRow);
        $members = $this->api('GET', '/api/v1/groups/' . $sales['group']['id'] . '/members');
        self::assertCount(1, $members['members']);
        self::assertSame($alice['user']['id'], $members['members'][0]['id']);

        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $b['tenant']['id']], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $other = $this->api('POST', '/api/v1/groups', ['name' => 'Sales'], [], $csrf);
        $csrf = (string) $other['csrf'];
        $this->api('POST', '/api/v1/groups/' . $other['group']['id'] . '/members', [
            'user_id' => $alice['user']['id'],
        ], [], $csrf);
        self::assertResponseStatusCodeSame(422);
    }

    public function testListSeedsDefaultTeamsAndProtectsGeneral(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];

        $a = $this->api('POST', '/api/v1/tenants', ['name' => 'SeedCo', 'slug' => 'seedco'], [], $csrf);
        $csrf = (string) $a['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $a['tenant']['id']], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];

        $list = $this->api('GET', '/api/v1/groups');
        self::assertResponseIsSuccessful();
        $names = array_column($list['groups'], 'name');
        self::assertContains('Organization-wide', $names);
        self::assertContains('Sales', $names);
        self::assertContains('Engineering (R&D)', $names);
        $general = null;
        foreach ($list['groups'] as $row) {
            if (($row['seed_key'] ?? '') === 'general') {
                $general = $row;
                break;
            }
        }
        self::assertIsArray($general);
        $this->api('DELETE', '/api/v1/groups/' . $general['id'], [], [], $csrf);
        self::assertResponseStatusCodeSame(422);
    }
}
