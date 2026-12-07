<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Sounds\Tests;

use CaptainPbx\Modules\Sounds\Service\AnswerGreetingMatcher;
use PHPUnit\Framework\TestCase;

final class AnswerGreetingMatcherTest extends TestCase
{
    public function testFirstMatchPerDeskPerKind(): void
    {
        $sales = 'team-sales';
        $support = 'team-support';
        $byTeam = [
            $sales => ['1001'],
            $support => ['1002'],
        ];
        $all = ['1001', '1002', '1003'];
        $maps = AnswerGreetingMatcher::deskMaps([
            [
                'enabled' => true,
                'on_outside' => true,
                'on_internal' => false,
                'audience' => 'teams',
                'team_ids' => [$sales],
                'path' => '/p/sales',
                'pause_ms' => 500,
            ],
            [
                'enabled' => true,
                'on_outside' => true,
                'on_internal' => true,
                'audience' => 'teams',
                'team_ids' => [$support],
                'path' => '/p/support',
                'pause_ms' => 400,
            ],
            [
                'enabled' => true,
                'on_outside' => true,
                'on_internal' => false,
                'audience' => 'all',
                'team_ids' => [],
                'path' => '/p/company',
                'pause_ms' => 500,
            ],
        ], $byTeam, $all);

        self::assertSame('/p/sales', $maps['1001']['out']);
        self::assertSame('', $maps['1001']['in']);
        self::assertSame('/p/support', $maps['1002']['out']);
        self::assertSame('/p/support', $maps['1002']['in']);
        self::assertSame('/p/company', $maps['1003']['out']);
        self::assertSame('', $maps['1003']['in']);
        self::assertArrayNotHasKey('1004', $maps);
    }

    public function testDisabledAndMissingPathSkipped(): void
    {
        $maps = AnswerGreetingMatcher::deskMaps([
            [
                'enabled' => false,
                'on_outside' => true,
                'on_internal' => true,
                'audience' => 'all',
                'team_ids' => [],
                'path' => '/p/off',
                'pause_ms' => 500,
            ],
            [
                'enabled' => true,
                'on_outside' => true,
                'on_internal' => true,
                'audience' => 'all',
                'team_ids' => [],
                'path' => null,
                'pause_ms' => 500,
            ],
        ], [], ['1001']);

        self::assertSame([], $maps);
    }

    public function testTeamIdsMatchIgnoringCase(): void
    {
        $id = '01ABCDEFGHJKMNPQRSTVWXYZAB';
        $maps = AnswerGreetingMatcher::deskMaps([
            [
                'enabled' => true,
                'on_outside' => true,
                'on_internal' => false,
                'audience' => 'teams',
                'team_ids' => [strtolower($id)],
                'path' => '/p/a',
                'pause_ms' => 500,
            ],
        ], [$id => ['1001']], ['1001']);

        self::assertSame('/p/a', $maps['1001']['out']);
    }

    public function testPauseSeconds(): void
    {
        self::assertSame('0.5', AnswerGreetingMatcher::pauseSeconds(500));
        self::assertSame('0', AnswerGreetingMatcher::pauseSeconds(0));
        self::assertSame('3', AnswerGreetingMatcher::pauseSeconds(4000));
    }
}
