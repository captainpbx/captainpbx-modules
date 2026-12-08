<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Tests;

use CaptainPbx\Modules\CaptainImport\Map\FavoritesMapper;
use CaptainPbx\Modules\Directory\Module;
use PHPUnit\Framework\TestCase;

final class FavoritesMapperTest extends TestCase
{
    public function testResolvesContactAndSpeedDialOrder(): void
    {
        $people = [[
            'kind' => 'person',
            'natural_key' => 'login:jane.doe',
            'payload' => ['username' => 'jane.doe', 'source_id' => '10'],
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
        $contacts = [[
            'kind' => 'contact',
            'natural_key' => 'contact:200',
            'payload' => ['source_id' => '200', 'name' => 'Vendor Co'],
            'status' => 'new',
            'issues' => [],
        ]];
        $items = (new FavoritesMapper())->map(
            [['id' => '1', 'list_name' => 'Jane', 'user' => '10', 'contact_ids' => json_encode(['200', '999'])]],
            [
                ['uid' => '10', 'entryid' => '200', 'speeddial' => '9'],
                ['uid' => '10', 'number' => '1001', 'speeddial' => '1'],
            ],
            [['id' => '200', 'phone_1_number' => '15551110001']],
            $people,
            $desks,
            $contacts,
        );
        $favs = array_values(array_filter($items, static fn (array $row): bool => $row['kind'] === 'favorite'));
        $resolved = array_values(array_filter($favs, static fn (array $row): bool => $row['status'] === 'new'));
        $skipped = array_values(array_filter($favs, static fn (array $row): bool => $row['status'] === 'skip'));
        self::assertNotEmpty($resolved);
        self::assertContains('unresolved_favorite_ref', array_column(array_merge(...array_column($skipped, 'issues')), 'code'));
        $codes = [];
        foreach ($items as $item) {
            foreach ($item['issues'] as $issue) {
                if (($issue['code'] ?? '') === 'speed_dial_code') {
                    $codes[] = (int) $item['payload']['sort_order'];
                }
            }
        }
        self::assertSame($codes, array_values($codes));
        self::assertLessThanOrEqual($codes[count($codes) - 1] ?? 0, $codes[0] ?? 0);
    }

    public function testStarterWhenNobodyHadFavorites(): void
    {
        $desks = [];
        for ($i = 0; $i < 20; $i++) {
            $n = (string) (1000 + $i);
            $desks[] = [
                'kind' => 'extension',
                'natural_key' => 'number:' . $n,
                'payload' => ['number' => $n],
                'status' => 'new',
                'issues' => [],
            ];
        }
        $teams = [[
            'kind' => 'team',
            'natural_key' => 'name:sales',
            'payload' => ['name' => 'Sales'],
            'status' => 'new',
            'issues' => [],
        ]];
        $items = (new FavoritesMapper())->map([], [], [], [], $desks, [], $teams);
        $office = null;
        $team = null;
        foreach ($items as $item) {
            if (($item['issues'][0]['code'] ?? '') === 'starter_office') {
                $office = $item;
            }
            if (($item['issues'][0]['code'] ?? '') === 'starter_team') {
                $team = $item;
            }
        }
        self::assertNotNull($office);
        self::assertCount(Module::STARTER_OFFICE_MAX, $office['payload']['member_keys']);
        self::assertNotNull($team);
        self::assertTrue((bool) $office['payload']['is_starter']);
    }

    public function testLampWarningOverFortyDesks(): void
    {
        $people = [[
            'kind' => 'person',
            'natural_key' => 'login:jane.doe',
            'payload' => ['source_id' => '10'],
            'status' => 'new',
            'issues' => [],
        ]];
        $desks = [];
        $ids = [];
        for ($i = 0; $i < 41; $i++) {
            $n = (string) (2000 + $i);
            $desks[] = [
                'kind' => 'extension',
                'natural_key' => 'number:' . $n,
                'payload' => ['number' => $n],
                'status' => 'new',
                'issues' => [],
            ];
            $ids[] = $n;
        }
        $items = (new FavoritesMapper())->map(
            [['id' => '1', 'user' => '10', 'contact_ids' => $ids]],
            [],
            [],
            $people,
            $desks,
            [],
        );
        $codes = [];
        foreach ($items as $item) {
            foreach ($item['issues'] as $issue) {
                $codes[] = $issue['code'];
            }
        }
        self::assertContains('favorites_lamp_budget', $codes);
    }

    public function testIdAsUidResolvesInternalEntryToDeskWithoutStarter(): void
    {
        $people = [[
            'kind' => 'person',
            'natural_key' => 'login:jane.doe',
            'payload' => ['username' => 'jane.doe', 'source_id' => '10', 'default_extension' => '1001'],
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
        $items = (new FavoritesMapper())->map(
            [['id' => '10', 'list_name' => 'Desks', 'contact_ids' => json_encode(['101'])]],
            [],
            [['id' => '101', 'user' => '10', 'phone_1_number' => '1001', 'grouptype' => '']],
            $people,
            $desks,
            [],
        );
        $codes = [];
        $favs = [];
        foreach ($items as $item) {
            foreach ($item['issues'] as $issue) {
                $codes[] = $issue['code'];
            }
            if (($item['kind'] ?? '') === 'favorite' && ($item['status'] ?? '') === 'new') {
                $favs[] = $item;
            }
        }
        self::assertNotContains('starter_office', $codes);
        self::assertCount(1, $favs);
        self::assertSame('extension', $favs[0]['payload']['ref_kind'] ?? null);
        self::assertSame('number:1001', $favs[0]['payload']['ref_key'] ?? null);
        self::assertSame('login:jane.doe', $favs[0]['payload']['person_ref'] ?? null);
    }
}
