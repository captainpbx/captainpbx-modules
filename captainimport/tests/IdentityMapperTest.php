<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Tests;

use CaptainPbx\Modules\CaptainImport\Map\DesksMapper;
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
        self::assertSame('1001', $ext['payload']['outbound_cid'] ?? null);
        self::assertArrayNotHasKey('vm_pin', $ext['payload'] ?? []);
        self::assertTrue($ext['payload']['dnd'] ?? false);
        self::assertSame('rfc4733', $dev['payload']['dtmf_mode'] ?? null);
        self::assertSame('udp', $dev['payload']['transport'] ?? null);
        self::assertSame('sekrit', $dev['payload']['secret'] ?? null);
    }
}
