<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Tests;

use CaptainPbx\Modules\CaptainImport\Map\ContactsMapper;
use PHPUnit\Framework\TestCase;

final class ContactsMapperTest extends TestCase
{
    public function testMapsExternalPrivateInternalDedupeAndStaff(): void
    {
        $people = [[
            'kind' => 'person',
            'natural_key' => 'login:jane.doe',
            'payload' => ['username' => 'jane.doe', 'source_id' => '10'],
            'status' => 'new',
            'issues' => [],
        ]];
        $teams = [[
            'kind' => 'team',
            'natural_key' => 'name:sales',
            'payload' => ['name' => 'Sales', 'source_id' => '1'],
            'status' => 'new',
            'issues' => [],
        ]];
        $desks = [[
            'kind' => 'extension',
            'natural_key' => 'number:1001',
            'payload' => ['number' => '1001'],
            'status' => 'new',
            'issues' => [],
        ]];
        $groups = [
            ['id' => '10', 'name' => 'Internal Staff', 'type' => 'internal'],
            ['id' => '20', 'name' => 'Vendors', 'type' => 'external'],
            ['id' => '30', 'name' => 'Jane book', 'type' => 'private', 'owner' => '10'],
            ['id' => '40', 'name' => 'Orphan book', 'type' => 'private', 'owner' => '99'],
            ['id' => '50', 'name' => 'Sales', 'type' => 'external'],
        ];
        $entries = [
            ['id' => '100', 'groupid' => '10', 'displayname' => 'Front staff', 'phone_1_number' => '1001', 'phone_1_type' => 'work', 'phone_2_number' => '15550009999', 'phone_2_type' => 'mobile'],
            ['id' => '200', 'groupid' => '20', 'displayname' => 'Vendor Co', 'company' => 'Vendor Co', 'title' => 'Buyer', 'email' => 'vendor@example.com', 'image' => 'x', 'xmpp' => 'a@x',
                'phone_1_number' => '15551110001', 'phone_1_type' => 'work',
                'phone_2_number' => '15551110002', 'phone_2_type' => 'mobile',
                'phone_3_number' => '15551110003', 'phone_3_type' => 'home',
                'phone_4_number' => '15551110004', 'phone_4_type' => 'other',
            ],
            ['id' => '201', 'groupid' => '20', 'displayname' => 'Vendor Co', 'phone_1_number' => '15551110001', 'phone_1_type' => 'work'],
            ['id' => '202', 'groupid' => '20', 'displayname' => 'Desk twin', 'phone_1_number' => '1001', 'phone_1_type' => 'work'],
            ['id' => '300', 'groupid' => '30', 'fname' => 'Pat', 'lname' => 'Lee', 'phone_1_number' => '15552220001', 'phone_1_type' => 'mobile'],
            ['id' => '400', 'groupid' => '40', 'displayname' => 'Orphan friend', 'phone_1_number' => '15553330001', 'phone_1_type' => 'work'],
            ['id' => '500', 'groupid' => '50', 'displayname' => 'Sales desk', 'phone_1_number' => '15554440001', 'phone_1_type' => 'work'],
        ];
        $items = (new ContactsMapper())->map($groups, $entries, [], [], [], [], $people, $teams, $desks);
        $byCode = [];
        foreach ($items as $item) {
            foreach ($item['issues'] as $issue) {
                $byCode[$issue['code']][] = $item;
            }
        }
        self::assertArrayHasKey('internal_group_skipped', $byCode);
        self::assertSame('skip', $byCode['internal_group_skipped'][0]['status']);
        self::assertArrayHasKey('extra_internal_number', $byCode);
        self::assertArrayHasKey('staff_duplicate', $byCode);
        self::assertArrayHasKey('merge', $byCode);
        self::assertSame('skip', $byCode['merge'][0]['status']);
        self::assertArrayHasKey('image_skipped', $byCode);
        self::assertArrayHasKey('xmpp_skipped', $byCode);
        self::assertArrayHasKey('owner_not_imported', $byCode);
        self::assertArrayHasKey('team_named_group', $byCode);
        $vendor = null;
        foreach ($items as $item) {
            if ($item['kind'] === 'contact' && ($item['payload']['name'] ?? '') === 'Vendor Co' && $item['status'] === 'new') {
                $vendor = $item;
            }
        }
        self::assertNotNull($vendor);
        self::assertSame('15551110001', $vendor['payload']['primary_number']);
        self::assertSame('15551110002', $vendor['payload']['secondary_number']);
        self::assertStringContainsString('Home:', (string) $vendor['payload']['notes']);
        self::assertSame('vendor@example.com', $vendor['payload']['email']);
        $private = null;
        foreach ($items as $item) {
            if ($item['kind'] === 'contact' && ($item['payload']['kind'] ?? '') === 'private' && $item['status'] === 'new') {
                $private = $item;
            }
        }
        self::assertNotNull($private);
        self::assertSame('login:jane.doe', $private['payload']['owner_ref']);
        self::assertSame('Pat Lee', $private['payload']['name']);
        $lists = array_values(array_filter($items, static fn (array $row): bool => $row['kind'] === 'contact_list' && $row['status'] === 'new'));
        $names = array_map(static fn (array $row): string => (string) $row['payload']['name'], $lists);
        self::assertContains('Vendors', $names);
        self::assertContains('Jane book', $names);
        $acl = array_values(array_filter($items, static fn (array $row): bool => $row['kind'] === 'list_acl'));
        self::assertNotEmpty($acl);
        self::assertSame('all', $acl[0]['payload']['subject_kind']);
    }

    public function testSplitModeOneContactPerNumber(): void
    {
        $items = (new ContactsMapper())->map(
            [['id' => '20', 'name' => 'Vendors', 'type' => 'external']],
            [[
                'id' => '200',
                'groupid' => '20',
                'displayname' => 'Vendor Co',
                'phone_1_number' => '15551110001',
                'phone_1_type' => 'work',
                'phone_2_number' => '15551110002',
                'phone_2_type' => 'mobile',
                'phone_3_number' => '15551110003',
                'phone_3_type' => 'home',
            ]],
            [],
            [],
            [],
            [],
            [],
            [],
            [],
            ContactsMapper::MODE_SPLIT,
        );
        $contacts = array_values(array_filter($items, static fn (array $row): bool => $row['kind'] === 'contact' && $row['status'] === 'new'));
        self::assertCount(3, $contacts);
        self::assertSame('Vendor Co (Mobile)', $contacts[1]['payload']['name']);
    }

    public function testFlattenPrivateLists(): void
    {
        $people = [[
            'kind' => 'person',
            'natural_key' => 'login:jane.doe',
            'payload' => ['source_id' => '10'],
            'status' => 'new',
            'issues' => [],
        ]];
        $items = (new ContactsMapper())->map(
            [
                ['id' => '30', 'name' => 'Book A', 'type' => 'private', 'owner' => '10'],
                ['id' => '31', 'name' => 'Book B', 'type' => 'private', 'owner' => '10'],
            ],
            [
                ['id' => '1', 'groupid' => '30', 'displayname' => 'A', 'phone_1_number' => '15550000001', 'phone_1_type' => 'work'],
                ['id' => '2', 'groupid' => '31', 'displayname' => 'B', 'phone_1_number' => '15550000002', 'phone_1_type' => 'work'],
            ],
            [],
            [],
            [],
            [],
            $people,
            [],
            [],
            ContactsMapper::MODE_NOTES,
            true,
        );
        $lists = array_values(array_filter($items, static fn (array $row): bool => $row['kind'] === 'contact_list' && $row['status'] === 'new'));
        self::assertCount(1, $lists);
        self::assertSame('private_lists_flattened', $lists[0]['issues'][0]['code'] ?? null);
        self::assertCount(2, $lists[0]['payload']['member_keys']);
    }

    public function testEntryNumbersTableBeatsFlattened(): void
    {
        $items = (new ContactsMapper())->map(
            [['id' => '20', 'name' => 'Vendors', 'type' => 'external']],
            [['id' => '200', 'groupid' => '20', 'displayname' => 'Vendor Co', 'phone_1_number' => '111']],
            [['entryid' => '200', 'number' => '15551110999', 'type' => 'work']],
            [['entryid' => '200', 'email' => 'v@example.com']],
        );
        $contact = null;
        foreach ($items as $item) {
            if ($item['kind'] === 'contact' && $item['status'] === 'new') {
                $contact = $item;
            }
        }
        self::assertNotNull($contact);
        self::assertSame('15551110999', $contact['payload']['primary_number']);
        self::assertSame('v@example.com', $contact['payload']['email']);
    }

    public function testFlatPrivateExternalOwnerMatchAndStaffSkip(): void
    {
        $people = [[
            'kind' => 'person',
            'natural_key' => 'login:jane.doe',
            'payload' => ['username' => 'jane.doe', 'display_name' => 'Jane', 'source_id' => '10'],
            'status' => 'new',
            'issues' => [],
        ]];
        $desks = [[
            'kind' => 'extension',
            'natural_key' => 'number:1001',
            'payload' => ['number' => '1001'],
            'status' => 'new',
            'issues' => [],
        ]];
        $items = (new ContactsMapper())->map(
            [['id' => '10', 'name' => 'Internal Staff', 'type' => 'internal']],
            [],
            [],
            [],
            [],
            [],
            $people,
            [],
            $desks,
            ContactsMapper::MODE_NOTES,
            false,
            [
                ['id' => '101', 'groupid' => '10', 'user' => '10', 'displayname' => 'Jane desk', 'phone_1_number' => '1001', 'phone_1_type' => 'work'],
                ['id' => '501', 'groupname' => 'Contacts for jane.doe', 'grouptype' => 'private', 'displayname' => 'Neighbor', 'phone_1_number' => '15556660001', 'phone_1_type' => 'mobile'],
                ['id' => '502', 'groupname' => 'Partners', 'grouptype' => 'external', 'displayname' => 'Partner Co', 'phone_1_number' => '15557770001', 'phone_1_type' => 'work'],
                ['id' => '503', 'groupname' => 'Partners', 'grouptype' => 'external', 'displayname' => 'Linked staff', 'phone_1_number' => '15558880001', 'phone_1_type' => 'work', 'phone_1_extension' => '1001'],
                ['id' => '504', 'groupname' => 'Contacts for jane.doe', 'grouptype' => 'private', 'displayname' => 'Desk pal', 'phone_1_number' => '1001', 'phone_1_type' => 'work'],
            ],
        );
        $codes = [];
        $private = [];
        $external = [];
        $staffN = 0;
        foreach ($items as $item) {
            foreach ($item['issues'] as $issue) {
                $codes[] = $issue['code'];
                if (($issue['code'] ?? '') === 'internal_group_skipped') {
                    $staffN += (int) ($issue['message_params']['n'] ?? 0);
                }
            }
            if (($item['kind'] ?? '') === 'contact' && ($item['status'] ?? '') === 'new') {
                if (($item['payload']['kind'] ?? '') === 'private') {
                    $private[] = $item;
                }
                if (($item['payload']['kind'] ?? '') === 'external') {
                    $external[] = $item;
                }
            }
        }
        self::assertSame(1, $staffN);
        self::assertContains('staff_duplicate', $codes);
        self::assertSame([], $private);
        self::assertCount(1, $external);
        $suggestion = null;
        foreach ($items as $item) {
            self::assertNotSame('login:jane.doe', $item['payload']['owner_ref'] ?? null);
            foreach ($item['issues'] as $issue) {
                if (($issue['code'] ?? '') === 'owner_name_match') {
                    $suggestion = $issue;
                }
            }
        }
        self::assertNotNull($suggestion);
        self::assertSame('warning', $suggestion['severity']);
        self::assertSame('login:jane.doe', $suggestion['suggestion']['owner_ref'] ?? null);
        $newLists = array_values(array_filter(
            $items,
            static fn (array $row): bool => $row['kind'] === 'contact_list' && $row['status'] === 'new',
        ));
        $newNames = array_map(static fn (array $row): string => (string) $row['payload']['name'], $newLists);
        self::assertNotContains('Contacts for jane.doe', $newNames);
        self::assertContains('Partners', $newNames);
        $held = array_values(array_filter(
            $items,
            static fn (array $row): bool => $row['kind'] === 'contact_list' && $row['status'] === 'skip' && ($row['payload']['name'] ?? '') === 'Contacts for jane.doe',
        ));
        self::assertCount(1, $held);
        self::assertEqualsCanonicalizing(['contact:501', 'contact:504'], $held[0]['payload']['member_keys']);
        self::assertContains('number_matches_desk', $codes);
    }

    public function testSalesDoesNotMatchShortLogin(): void
    {
        $items = $this->privateFlat('Sales', [
            ['kind' => 'person', 'natural_key' => 'login:al', 'payload' => ['username' => 'al', 'display_name' => 'Al'], 'status' => 'new', 'issues' => []],
        ]);
        self::assertNotContains('owner_name_match', $this->codes($items));
        foreach ($items as $item) {
            self::assertNotSame('login:al', $item['payload']['owner_ref'] ?? null);
        }
    }

    public function testGroupNameSuggestsJaneDoeForConfirmation(): void
    {
        $items = $this->privateFlat('Contacts for jane.doe', [
            ['kind' => 'person', 'natural_key' => 'login:jane.doe', 'payload' => ['username' => 'jane.doe', 'display_name' => 'Jane'], 'status' => 'new', 'issues' => []],
        ]);
        $suggestion = null;
        foreach ($items as $item) {
            self::assertNotSame('new', $item['status'] ?? null);
            self::assertNotSame('login:jane.doe', $item['payload']['owner_ref'] ?? null);
            foreach ($item['issues'] as $issue) {
                if (($issue['code'] ?? '') === 'owner_name_match') {
                    $suggestion = $issue;
                }
            }
        }
        self::assertNotNull($suggestion);
        self::assertSame('warning', $suggestion['severity']);
        self::assertSame('login:jane.doe', $suggestion['suggestion']['owner_ref'] ?? null);
    }

    public function testTwoOwnerNameMatchesSuggestNothing(): void
    {
        $items = $this->privateFlat('Contacts for jane.doe', [
            ['kind' => 'person', 'natural_key' => 'login:jane.doe', 'payload' => ['username' => 'jane.doe', 'display_name' => 'Jane'], 'status' => 'new', 'issues' => []],
            ['kind' => 'person', 'natural_key' => 'login:jane', 'payload' => ['username' => 'jane', 'display_name' => 'Janet'], 'status' => 'new', 'issues' => []],
        ]);
        self::assertNotContains('owner_name_match', $this->codes($items));
    }

    /**
     * @param list<array{kind: string, natural_key: string, payload: array<string, mixed>, status: string, issues: list<array<string, mixed>>}> $people
     * @return list<array{kind: string, natural_key: string, payload: array<string, mixed>, status: string, issues: list<array<string, mixed>>}>
     */
    private function privateFlat(string $groupName, array $people): array
    {
        return (new ContactsMapper())->map(
            [],
            [],
            [],
            [],
            [],
            [],
            $people,
            [],
            [],
            ContactsMapper::MODE_NOTES,
            false,
            [[
                'id' => '1',
                'groupname' => $groupName,
                'grouptype' => 'private',
                'displayname' => 'Neighbor',
                'phone_1_number' => '15556660001',
                'phone_1_type' => 'mobile',
            ]],
        );
    }

    /**
     * @param list<array{kind: string, natural_key: string, payload: array<string, mixed>, status: string, issues: list<array<string, mixed>>}> $items
     * @return list<string>
     */
    private function codes(array $items): array
    {
        $codes = [];
        foreach ($items as $item) {
            foreach ($item['issues'] as $issue) {
                $codes[] = (string) $issue['code'];
            }
        }

        return $codes;
    }
}
