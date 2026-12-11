<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Directory\Tests;

use CaptainPbx\Tests\Support\ApiTestCase;

final class DirectoryHttpTest extends ApiTestCase
{
    public function testContactsSearchFavoritesCapAndLists(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];

        $tenant = $this->api('POST', '/api/v1/tenants', ['name' => 'Acme', 'slug' => 'acme'], [], $csrf);
        $csrf = (string) $tenant['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tenant['tenant']['id']], [], $csrf);
        $csrf = (string) json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];

        $ext = $this->api('POST', '/api/v1/extensions', [
            'number' => '1001',
            'display_name' => 'Alice Desk',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $ext['csrf'];
        $extId = (string) $ext['extension']['id'];

        $contact = $this->api('POST', '/api/v1/directory/contacts', [
            'kind' => 'external',
            'name' => 'Bob Vendor',
            'primary_number' => '15551212',
            'organization' => 'Vendor Co',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $contact['csrf'];
        $contactRef = (string) $contact['contact']['ref'];

        $people = $this->api('GET', '/api/v1/directory/contacts?limit=50&q=Alice');
        self::assertResponseStatusCodeSame(200);
        $refs = array_column($people['items'], 'ref');
        self::assertContains('extension:' . strtoupper($extId), $refs);
        $alice = null;
        foreach ($people['items'] as $row) {
            if ((string) ($row['ref'] ?? '') === 'extension:' . strtoupper($extId)) {
                $alice = $row;
                break;
            }
        }
        self::assertNotNull($alice);
        self::assertSame($extId, (string) ($alice['extension_id'] ?? ''));
        self::assertNotSame('', (string) ($alice['owner_user_id'] ?? ''));

        $fav = $this->api('POST', '/api/v1/directory/favorites', [
            'refs' => ['extension:' . $extId, $contactRef],
        ], [], $csrf);
        self::assertResponseStatusCodeSame(200);
        $csrf = (string) $fav['csrf'];
        self::assertSame(2, $fav['count']);
        self::assertCount(2, $fav['items']);
        self::assertNotNull($fav['items'][0]['contact']);

        $list = $this->api('POST', '/api/v1/directory/lists', [
            'name' => 'Sales book',
            'list_type' => 'shared',
            'visibility' => 'all',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $list['csrf'];
        $added = $this->api('POST', '/api/v1/directory/lists/' . $list['list']['id'] . '/members', [
            'refs' => [$contactRef],
        ], [], $csrf);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(1, $added['list']['member_count']);

        $page = $this->api('GET', '/api/v1/directory/contacts?limit=1');
        self::assertResponseStatusCodeSame(200);
        self::assertCount(1, $page['items']);
        self::assertNotNull($page['next_cursor']);
        $page2 = $this->api('GET', '/api/v1/directory/contacts?limit=1&cursor=' . urlencode((string) $page['next_cursor']));
        self::assertResponseStatusCodeSame(200);
        self::assertNotSame($page['items'][0]['ref'], $page2['items'][0]['ref'] ?? null);
    }

    public function testTeamLookupAndCappedTeamFavorites(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $tenant = $this->api('POST', '/api/v1/tenants', ['name' => 'TeamCo', 'slug' => 'teamco'], [], $csrf);
        $csrf = (string) $tenant['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tenant['tenant']['id']], [], $csrf);
        $csrf = (string) json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];

        $extPage = $this->api('GET', '/api/v1/extensions');
        $sales = null;
        $support = null;
        foreach ($extPage['teams'] ?? [] as $team) {
            if (($team['seed_key'] ?? '') === 'sales') {
                $sales = $team;
            }
            if (($team['seed_key'] ?? '') === 'support') {
                $support = $team;
            }
        }
        self::assertIsArray($sales);
        self::assertIsArray($support);

        $alice = $this->api('POST', '/api/v1/extensions', [
            'number' => '1101',
            'display_name' => 'Alice Sales',
            'team_id' => $sales['id'],
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $alice['csrf'];
        $bob = $this->api('POST', '/api/v1/extensions', [
            'number' => '1102',
            'display_name' => 'Bob Support',
            'team_id' => $support['id'],
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $bob['csrf'];

        $catalog = $this->api('GET', '/api/v1/directory/teams');
        self::assertResponseStatusCodeSame(200);
        self::assertNotEmpty($catalog['teams']);

        $lookup = $this->api('GET', '/api/v1/directory/contacts?team_id=' . rawurlencode((string) $sales['id']));
        self::assertResponseStatusCodeSame(200);
        $numbers = array_column($lookup['items'], 'number');
        self::assertContains('1101', $numbers);
        self::assertNotContains('1102', $numbers);
        self::assertArrayNotHasKey('teams', $lookup);

        $pack = $this->api('POST', '/api/v1/directory/favorites/from-team/' . $sales['id'], [], [], $csrf);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(40, $pack['team_copy_cap']);
        self::assertGreaterThanOrEqual(1, $pack['count']);
        $favNumbers = [];
        foreach ($pack['items'] as $item) {
            if (isset($item['contact']['number'])) {
                $favNumbers[] = $item['contact']['number'];
            }
        }
        self::assertContains('1101', $favNumbers);
        self::assertNotContains('1102', $favNumbers);
    }

    public function testOfficeStarterThenPersonalFavorites(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $tenant = $this->api('POST', '/api/v1/tenants', ['name' => 'PackCo', 'slug' => 'packco'], [], $csrf);
        $csrf = (string) $tenant['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tenant['tenant']['id']], [], $csrf);
        $csrf = (string) json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];

        $vendor = $this->api('POST', '/api/v1/directory/contacts', [
            'kind' => 'external',
            'name' => 'Main Desk',
            'primary_number' => '15550000',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $vendor['csrf'];
        $vendorRef = (string) $vendor['contact']['ref'];

        $pack = $this->api('POST', '/api/v1/directory/lists', [
            'name' => 'Office starters',
            'list_type' => 'office_starter',
            'is_starter' => true,
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $pack['csrf'];
        self::assertTrue($pack['list']['is_starter']);
        self::assertSame('office', $pack['list']['starter_kind']);
        self::assertSame(15, $pack['list']['member_cap']);

        $added = $this->api('POST', '/api/v1/directory/lists/' . $pack['list']['id'] . '/members', [
            'refs' => [$vendorRef],
        ], [], $csrf);
        self::assertResponseStatusCodeSame(200);
        $csrf = (string) $added['csrf'];

        $dup = $this->api('POST', '/api/v1/directory/lists', [
            'name' => 'Office again',
            'list_type' => 'office_starter',
            'is_starter' => true,
        ], [], $csrf);
        self::assertResponseStatusCodeSame(409);

        $fav = $this->api('GET', '/api/v1/directory/favorites');
        self::assertResponseStatusCodeSame(200);
        $favRefs = array_column($fav['items'], 'ref');
        self::assertContains($vendorRef, $favRefs);

        $own = $this->api('POST', '/api/v1/directory/contacts', [
            'kind' => 'external',
            'name' => 'My Vendor',
            'primary_number' => '15559999',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $own['csrf'];
        $star = $this->api('POST', '/api/v1/directory/favorites', [
            'refs' => [(string) $own['contact']['ref']],
        ], [], $csrf);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(2, $star['count']);
        self::assertSame(500, $star['hard_cap']);
        self::assertSame(40, $star['blf_slice']);
        self::assertSame(15, $star['caps']['office_starter']);

        $catalog = $this->api('GET', '/api/v1/directory/lists');
        self::assertResponseStatusCodeSame(200);
        self::assertSame(15, $catalog['caps']['office_starter']);
        self::assertSame(40, $catalog['caps']['team_starter']);
        self::assertSame(40, $catalog['caps']['starter_apply']);
        self::assertSame(500, $catalog['caps']['favorites_hard']);
    }

    public function testTeamCompanyContactsAndFavoritesSeedPriority(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $tenant = $this->api('POST', '/api/v1/tenants', ['name' => 'ScopeCo', 'slug' => 'scopeco'], [], $csrf);
        $csrf = (string) $tenant['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tenant['tenant']['id']], [], $csrf);
        $csrf = (string) json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];

        $extPage = $this->api('GET', '/api/v1/extensions');
        $sales = null;
        foreach ($extPage['teams'] ?? [] as $team) {
            if (($team['seed_key'] ?? '') === 'sales') {
                $sales = $team;
            }
        }
        self::assertIsArray($sales);

        $global = $this->api('POST', '/api/v1/directory/contacts', [
            'kind' => 'external',
            'name' => 'Global Desk',
            'primary_number' => '15551001',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $global['csrf'];
        $globalRef = (string) $global['contact']['ref'];
        self::assertNull($global['contact']['team_id'] ?? null);

        $teamContact = $this->api('POST', '/api/v1/directory/contacts', [
            'kind' => 'external',
            'name' => 'Sales Desk',
            'primary_number' => '15551002',
            'team_id' => $sales['id'],
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $teamContact['csrf'];
        $teamRef = (string) $teamContact['contact']['ref'];
        self::assertSame($sales['id'], $teamContact['contact']['team_id']);

        $globalOnly = $this->api('GET', '/api/v1/directory/contacts?kind=external&team_id=__global__');
        self::assertResponseStatusCodeSame(200);
        $globalNumbers = array_column($globalOnly['items'], 'number');
        self::assertContains('15551001', $globalNumbers);
        self::assertNotContains('15551002', $globalNumbers);

        $teamFilter = $this->api('GET', '/api/v1/directory/contacts?kind=external&team_id=' . rawurlencode((string) $sales['id']));
        self::assertResponseStatusCodeSame(200);
        $teamNumbers = array_column($teamFilter['items'], 'number');
        self::assertContains('15551001', $teamNumbers);
        self::assertContains('15551002', $teamNumbers);

        $pbx = $this->api('POST', '/api/v1/directory/lists', [
            'name' => 'PBX Favorites',
            'list_type' => 'pbx_favorites',
            'is_starter' => true,
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $pbx['csrf'];
        self::assertSame('pbx', $pbx['list']['favorites_scope']);
        $this->api('POST', '/api/v1/directory/lists/' . $pbx['list']['id'] . '/members', [
            'refs' => [$globalRef],
        ], [], $csrf);
        $csrf = (string) json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];

        $teamFav = $this->api('POST', '/api/v1/directory/lists', [
            'name' => 'Sales Favorites',
            'list_type' => 'team_favorites',
            'is_starter' => true,
            'team_id' => $sales['id'],
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $teamFav['csrf'];
        self::assertSame('team', $teamFav['list']['favorites_scope']);
        $this->api('POST', '/api/v1/directory/lists/' . $teamFav['list']['id'] . '/members', [
            'refs' => [$teamRef],
        ], [], $csrf);
        $csrf = (string) json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];

        $dupTeam = $this->api('POST', '/api/v1/directory/lists', [
            'name' => 'Sales again',
            'list_type' => 'team_favorites',
            'is_starter' => true,
            'team_id' => $sales['id'],
        ], [], $csrf);
        self::assertResponseStatusCodeSame(409);

        // Admin (no desk team) seeds from PBX Favorites, not the team list.
        $adminFav = $this->api('GET', '/api/v1/directory/favorites');
        self::assertResponseStatusCodeSame(200);
        $adminRefs = array_column($adminFav['items'], 'ref');
        self::assertContains($globalRef, $adminRefs);
        self::assertNotContains($teamRef, $adminRefs);
    }

    public function testContactKindsPrivateIsolationAndDuplicates(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $tenant = $this->api('POST', '/api/v1/tenants', ['name' => 'BookCo', 'slug' => 'bookco'], [], $csrf);
        $csrf = (string) $tenant['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tenant['tenant']['id']], [], $csrf);
        $csrf = (string) json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];

        $ext = $this->api('POST', '/api/v1/extensions', [
            'number' => '2101',
            'display_name' => 'Desk Ann',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $ext['csrf'];

        $company = $this->api('POST', '/api/v1/directory/contacts', [
            'kind' => 'external',
            'name' => 'Parts Desk',
            'primary_number' => '15557000',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $company['csrf'];
        self::assertSame('external', $company['contact']['kind']);
        self::assertTrue($company['contact']['editable']);

        $dupCompany = $this->api('POST', '/api/v1/directory/contacts', [
            'kind' => 'external',
            'name' => 'Parts again',
            'primary_number' => '15557000',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(['This value is already in use'], $dupCompany['fields']['primary_number'] ?? null);

        $internal = $this->api('POST', '/api/v1/directory/contacts', [
            'kind' => 'internal',
            'name' => 'Should fail',
            'primary_number' => '2101',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(['Staff appear automatically from extensions. Add them on Extensions, not here.'], $internal['fields']['kind'] ?? null);

        $alice = $this->api('POST', '/api/v1/users', [
            'username' => 'alice',
            'password' => 'alice-password',
            'display_name' => 'Alice',
            'role' => 'tenant_user',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $alice['csrf'];
        $bob = $this->api('POST', '/api/v1/users', [
            'username' => 'bob',
            'password' => 'bob-password',
            'display_name' => 'Bob',
            'role' => 'tenant_user',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $this->api('POST', '/api/v1/auth/logout', [], [], (string) $bob['csrf']);

        $aliceLogin = $this->login('alice', 'alice-password');
        self::assertResponseIsSuccessful();
        $csrf = (string) $aliceLogin['csrf'];

        $deniedCompany = $this->api('POST', '/api/v1/directory/contacts', [
            'kind' => 'external',
            'name' => 'Secret vendor',
            'primary_number' => '15558000',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(403);

        $mine = $this->api('POST', '/api/v1/directory/contacts', [
            'kind' => 'private',
            'name' => 'My doctor',
            'primary_number' => '15551111',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $mine['csrf'];
        $mineRef = (string) $mine['contact']['ref'];
        self::assertSame('private', $mine['contact']['kind']);
        self::assertTrue($mine['contact']['editable']);
        self::assertSame($alice['user']['id'], $mine['contact']['owner_user_id']);

        $dupMine = $this->api('POST', '/api/v1/directory/contacts', [
            'kind' => 'private',
            'name' => 'Doctor copy',
            'primary_number' => '15551111',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(422);

        $staffOnly = $this->api('GET', '/api/v1/directory/contacts?kind=internal&limit=50');
        self::assertResponseStatusCodeSame(200);
        self::assertContains('2101', array_column($staffOnly['items'], 'number'));
        self::assertNotContains('15557000', array_column($staffOnly['items'], 'number'));
        self::assertNotContains($mineRef, array_column($staffOnly['items'], 'ref'));

        $companyOnly = $this->api('GET', '/api/v1/directory/contacts?kind=external&limit=50');
        self::assertResponseStatusCodeSame(200);
        self::assertContains('15557000', array_column($companyOnly['items'], 'number'));
        self::assertNotContains('2101', array_column($companyOnly['items'], 'number'));
        self::assertNotContains($mineRef, array_column($companyOnly['items'], 'ref'));

        $personal = $this->api('GET', '/api/v1/directory/contacts?kind=private&limit=50');
        self::assertResponseStatusCodeSame(200);
        self::assertContains($mineRef, array_column($personal['items'], 'ref'));

        $this->api('POST', '/api/v1/auth/logout', [], [], $csrf);

        $bobLogin = $this->login('bob', 'bob-password');
        self::assertResponseIsSuccessful();
        $csrf = (string) $bobLogin['csrf'];

        $bobPersonal = $this->api('GET', '/api/v1/directory/contacts?kind=private&limit=50');
        self::assertResponseStatusCodeSame(200);
        self::assertNotContains($mineRef, array_column($bobPersonal['items'], 'ref'));

        $bobAll = $this->api('GET', '/api/v1/directory/contacts?limit=50');
        self::assertResponseStatusCodeSame(200);
        $bobRefs = array_column($bobAll['items'], 'ref');
        self::assertNotContains($mineRef, $bobRefs);
        self::assertContains((string) $company['contact']['ref'], $bobRefs);

        $this->api('GET', '/api/v1/directory/contacts/' . rawurlencode($mineRef));
        self::assertResponseStatusCodeSame(404);

        $bobSameNumber = $this->api('POST', '/api/v1/directory/contacts', [
            'kind' => 'private',
            'name' => 'Bob doctor',
            'primary_number' => '15551111',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        self::assertSame('private', $bobSameNumber['contact']['kind']);
        self::assertNotSame($mineRef, $bobSameNumber['contact']['ref']);
    }
}
