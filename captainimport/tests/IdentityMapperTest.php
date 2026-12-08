<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Tests;

use CaptainPbx\Modules\CaptainImport\Map\DesksMapper;
use CaptainPbx\Modules\CaptainImport\Map\IdentityLinks;
use CaptainPbx\Modules\CaptainImport\Map\PeopleMapper;
use CaptainPbx\Modules\CaptainImport\Map\TeamsMapper;
use PHPUnit\Framework\TestCase;

final class IdentityMapperTest extends TestCase
{
    public function testTeamsSkipBuiltinAndAdminNotRangeLimits(): void
    {
        $items = (new TeamsMapper())->map(
            [
                ['id' => '1', 'groupname' => 'Sales'],
                ['id' => '2', 'groupname' => 'All Users'],
                ['id' => '3', 'groupname' => 'Office'],
                ['id' => '4', 'groupname' => 'Floor Two'],
            ],
            ['3' => ['pbx_admin' => '1'], '4' => ['pbx_low' => '100', 'pbx_high' => '199']],
        );
        $byName = [];
        foreach ($items as $item) {
            $byName[$item['payload']['name']] = $item;
        }
        self::assertSame('new', $byName['Sales']['status']);
        self::assertSame('skip', $byName['All Users']['status']);
        self::assertSame('skip', $byName['Office']['status']);
        self::assertSame('new', $byName['Floor Two']['status']);
        self::assertSame('seeded_team_match', $byName['Sales']['issues'][0]['code'] ?? null);
    }

    public function testPeopleLoginHashAndAdminProposal(): void
    {
        $items = (new PeopleMapper())->map(
            [
                ['id' => '10', 'username' => 'Jane.Doe', 'displayname' => 'Jane', 'email' => 'jane@example.com', 'password' => '$2a$10$abcdefghijklmnopqrstuv', 'default_extension' => '1001'],
                ['id' => '11', 'username' => 'Bad Name', 'password' => 'plain'],
                ['id' => '12', 'username' => 'office.admin', 'displayname' => 'Office', 'email' => 'a@example.com', 'password' => '$2b$10$abcdefghijklmnopqrstuv'],
            ],
            ['12' => ['pbx_admin' => '1']],
        );
        $people = array_values(array_filter($items, static fn (array $row): bool => $row['kind'] === 'person'));
        self::assertSame('login:jane.doe', $people[0]['natural_key']);
        self::assertSame('new', $people[0]['status']);
        self::assertSame('$2a$10$abcdefghijklmnopqrstuv', $people[0]['payload']['password_hash']);
        self::assertSame('blocked', $people[1]['status']);
        self::assertSame('propose_tenant_admin', $people[2]['issues'][0]['code'] ?? null);
        self::assertFalse($people[2]['issues'][0]['suggestion']['default'] ?? true);
        self::assertSame('tenant_user', $people[2]['payload']['role']);
    }

    public function testDesksBundleDevicesAndMailbox(): void
    {
        $items = (new DesksMapper())->map(
            [['extension' => '1001', 'name' => 'Front', 'outboundcid' => '"Front" <1001>']],
            [
                ['id' => '1001', 'user' => '1001', 'tech' => 'pjsip', 'description' => 'Poly'],
                ['id' => '1001b', 'user' => '1001', 'tech' => 'iax2', 'description' => 'Old'],
            ],
            [
                ['id' => '1001', 'keyword' => 'secret', 'data' => 'sekrit'],
                ['id' => '1001', 'keyword' => 'transport', 'data' => '0.0.0.0-udp'],
                ['id' => '1001', 'keyword' => 'dtmfmode', 'data' => 'rfc2833'],
                ['id' => '1001', 'keyword' => 'allow', 'data' => 'ulaw,alaw'],
                ['id' => '1001', 'keyword' => 'disallow', 'data' => 'gsm'],
            ],
            [['mailbox' => '1001', 'pin' => '1111', 'email' => 'a@example.com']],
            [['extension' => '1001', 'key' => 'dnd', 'value' => 'yes']],
        );
        $kinds = array_column($items, 'kind');
        self::assertContains('extension', $kinds);
        self::assertContains('device', $kinds);
        self::assertContains('vm_mailbox', $kinds);
        $ext = null;
        $dev = null;
        foreach ($items as $item) {
            if ($item['kind'] === 'extension') {
                $ext = $item;
            }
            if ($item['kind'] === 'device' && ($item['payload']['label'] ?? '') === 'Poly') {
                $dev = $item;
            }
        }
        self::assertSame('', $ext['payload']['outbound_cid'] ?? null);
        self::assertArrayNotHasKey('vm_pin', $ext['payload'] ?? []);
        self::assertTrue($ext['payload']['dnd'] ?? false);
        self::assertContains('fwd_always', $ext['payload']['not_in_backup'] ?? []);
        self::assertSame('rfc4733', $dev['payload']['dtmf_mode'] ?? null);
        self::assertSame('udp', $dev['payload']['transport'] ?? null);
        self::assertSame('sekrit', $dev['payload']['secret'] ?? null);
    }

    public function testDesksInvalidLengthIsBlockedNotDropped(): void
    {
        $items = (new DesksMapper())->map([['extension' => '12', 'name' => 'Short']]);
        $ext = null;
        foreach ($items as $item) {
            if ($item['kind'] === 'extension') {
                $ext = $item;
            }
        }
        self::assertNotNull($ext);
        self::assertSame('blocked', $ext['status']);
        self::assertSame('invalid_number', $ext['issues'][0]['code'] ?? null);
        $suggest = (string) ($ext['issues'][0]['suggestion']['number'] ?? '');
        self::assertMatchesRegularExpression('/^[0-9]{3,8}$/', $suggest);
        self::assertNotSame('12', $suggest);
    }

    public function testDesksRecordingAndMissingForward(): void
    {
        $items = (new DesksMapper())->map(
            [['extension' => '1001', 'name' => 'Front']],
            [],
            [],
            [],
            [
                ['extension' => '1001', 'key' => 'recording_in_external', 'value' => 'force'],
                ['extension' => '1001', 'key' => 'recording_in_internal', 'value' => 'yes'],
                ['extension' => '1001', 'key' => 'recording_out_external', 'value' => 'dontcare'],
                ['extension' => '1001', 'key' => 'recording_out_internal', 'value' => 'never'],
                ['extension' => '1001', 'key' => 'recording_ondemand', 'value' => 'disabled'],
                ['extension' => '1001', 'key' => 'recording_priority', 'value' => '5'],
                ['extension' => '1001', 'key' => 'ringtimer', 'value' => '40'],
                ['extension' => '1001', 'key' => 'cfringtimer', 'value' => '20'],
            ],
        );
        $ext = null;
        foreach ($items as $item) {
            if ($item['kind'] === 'extension') {
                $ext = $item;
            }
        }
        self::assertSame('yes', $ext['payload']['record_inbound'] ?? null);
        self::assertSame('no', $ext['payload']['record_outbound'] ?? null);
        self::assertSame(40, $ext['payload']['ring_timeout'] ?? null);
        self::assertContains('dnd', $ext['payload']['not_in_backup'] ?? []);
        self::assertContains('fwd_always', $ext['payload']['not_in_backup'] ?? []);
        self::assertArrayNotHasKey('dnd', $ext['payload'] ?? []);
        $codes = array_column($ext['issues'], 'code');
        self::assertContains('no_equivalent', $codes);
    }

    public function testDesksCallforwardDndAndCidMasquerade(): void
    {
        $items = (new DesksMapper())->map(
            [
                ['extension' => '1001', 'name' => 'Front', 'outboundcid' => '"Front" <1001>'],
                ['extension' => '2002', 'name' => 'Two'],
            ],
            [
                ['id' => '1001', 'user' => '1001', 'tech' => 'pjsip', 'description' => 'Poly'],
                ['id' => 'POLY2002', 'user' => '2002', 'tech' => 'pjsip', 'description' => 'Other'],
            ],
            [],
            [],
            [
                ['extension' => '1001', 'key' => 'cid_masquerade', 'value' => '1001'],
                ['extension' => '2002', 'key' => 'cid_masquerade', 'value' => '15550001'],
                ['extension' => '1001', 'key' => 'recording_priority', 'value' => '10'],
                ['extension' => '1001', 'key' => 'cfringtimer', 'value' => '0'],
            ],
            [],
            'keep',
            [
                ['id' => '1001', 'CF' => '2000', 'CFB' => '2001', 'CFU' => '2002', 'ringtimer' => '25'],
                ['id' => 'POLY2002', 'CF' => '18005550100'],
            ],
            [['id' => '1001', 'value' => 'YES']],
            true,
            true,
        );
        $byNumber = [];
        foreach ($items as $item) {
            if (($item['kind'] ?? '') === 'extension') {
                $byNumber[(string) ($item['payload']['number'] ?? '')] = $item;
            }
        }
        self::assertSame('', $byNumber['1001']['payload']['outbound_cid'] ?? null);
        self::assertTrue($byNumber['1001']['payload']['dnd'] ?? false);
        self::assertSame('2000', $byNumber['1001']['payload']['fwd_always'] ?? null);
        self::assertSame('2001', $byNumber['1001']['payload']['fwd_busy'] ?? null);
        self::assertSame('2002', $byNumber['1001']['payload']['fwd_noanswer'] ?? null);
        self::assertSame(25, $byNumber['1001']['payload']['ring_timeout'] ?? null);
        self::assertNotContains('dnd', $byNumber['1001']['payload']['not_in_backup'] ?? []);
        self::assertNotContains('fwd_always', $byNumber['1001']['payload']['not_in_backup'] ?? []);
        self::assertNotContains('no_equivalent', array_column($byNumber['1001']['issues'] ?? [], 'code'));
        self::assertSame('15550001', $byNumber['2002']['payload']['outbound_cid'] ?? null);
        self::assertSame('18005550100', $byNumber['2002']['payload']['fwd_always'] ?? null);
        self::assertFalse($byNumber['2002']['payload']['dnd'] ?? true);
    }

    public function testDesksRegenerateSecret(): void
    {
        $items = (new DesksMapper())->map(
            [['extension' => '1001', 'name' => 'Front']],
            [['id' => '1001', 'user' => '1001', 'tech' => 'pjsip', 'description' => 'Poly']],
            [['id' => '1001', 'keyword' => 'secret', 'data' => 'sekrit']],
            [],
            [],
            [],
            'regenerate',
        );
        $dev = null;
        foreach ($items as $item) {
            if ($item['kind'] === 'device') {
                $dev = $item;
            }
        }
        self::assertSame('', $dev['payload']['secret'] ?? null);
        self::assertSame('new', $dev['payload']['secret_policy'] ?? null);
    }

    public function testPeopleEmailRemoteAndGroupAdmin(): void
    {
        $items = (new PeopleMapper())->map(
            [
                ['id' => '1', 'username' => 'nologinmail', 'displayname' => 'No Mail'],
                ['id' => '2', 'username' => 'ad.user', 'displayname' => 'AD', 'email' => 'ad@example.com', 'auth' => 'd1'],
                ['id' => '3', 'username' => 'in.admin.group', 'displayname' => 'G', 'email' => 'g@example.com'],
            ],
            [],
            [['id' => 'd1', 'driver' => 'ldap']],
            [['uid' => '3', 'gid' => '9']],
            ['9' => ['pbx_login' => '1']],
        );
        $people = array_values(array_filter($items, static fn (array $row): bool => $row['kind'] === 'person'));
        $codes = static function (array $row): array {
            return array_column($row['issues'], 'code');
        };
        self::assertContains('missing_email', $codes($people[0]));
        self::assertContains('remote_directory', $codes($people[1]));
        self::assertContains('propose_tenant_admin', $codes($people[2]));
        self::assertFalse($people[2]['issues'][0]['suggestion']['default'] ?? true);
        self::assertSame('tenant_user', $people[2]['payload']['role']);
    }

    public function testTeamsMergeCaseDuplicates(): void
    {
        $items = (new TeamsMapper())->map([
            ['id' => '1', 'groupname' => 'Floor'],
            ['id' => '2', 'groupname' => 'FLOOR'],
        ]);
        self::assertSame('duplicate_team_name', $items[1]['issues'][0]['code'] ?? null);
        self::assertSame('Floor', $items[1]['issues'][0]['suggestion']['merge_into'] ?? null);
    }

    public function testIdentityLinksOwnerTeamAndDeskPerson(): void
    {
        $people = (new PeopleMapper())->map([
            ['id' => '10', 'username' => 'jane.doe', 'displayname' => 'Jane', 'email' => 'jane@example.com', 'default_extension' => '1001'],
            ['id' => '11', 'username' => '2002', 'displayname' => 'Num', 'email' => 'n@example.com'],
        ]);
        $desks = (new DesksMapper())->map([
            ['extension' => '1001', 'name' => 'Jane Desk'],
            ['extension' => '2002', 'name' => 'Num Desk'],
            ['extension' => '3003', 'name' => 'Orphan', 'email' => 'orphan@example.com'],
        ]);
        $teams = (new TeamsMapper())->map([['id' => '1', 'groupname' => 'Sales']]);
        $linked = (new IdentityLinks())->links($people, $desks, $teams, [['uid' => '10', 'gid' => '1']]);
        $kinds = array_column($linked, 'kind');
        self::assertContains('person_extension_link', $kinds);
        self::assertContains('team_member', $kinds);
        $links = array_values(array_filter($linked, static fn (array $row): bool => $row['kind'] === 'person_extension_link'));
        $prefs = array_map(static fn (array $row): string => (string) $row['payload']['person_ref'], $links);
        self::assertContains('login:jane.doe', $prefs);
        self::assertContains('login:2002', $prefs);
        $suggested = null;
        foreach ($linked as $item) {
            if (($item['kind'] ?? '') === 'person' && !empty($item['payload']['suggested_from_desk'])) {
                $suggested = $item;
            }
        }
        self::assertNotNull($suggested);
        self::assertSame('login:3003', $suggested['natural_key']);
        self::assertTrue($suggested['issues'][0]['suggestion']['default'] ?? false);
    }
}
