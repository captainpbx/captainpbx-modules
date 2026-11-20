<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\EndpointWatch\Tests;

use CaptainPbx\Modules\EndpointWatch\Service\AlertEngine;
use PHPUnit\Framework\TestCase;

final class AlertEngineRegDropTest extends TestCase
{
    public function testZeroBaselineDoesNotAlertAsDropFromOneToZero(): void
    {
        $state = [];
        $active = [];
        $engine = AlertEngine::create(
            static function () use (&$state): array {
                return $state;
            },
            static function (array $next) use (&$state): void {
                $state = $next;
            },
            static function (array $alerts) use (&$active): void {
                $active = $alerts;
            },
        );

        $settings = AlertEngine::defaultSettings();
        $settings['alert_grace_period'] = 0;
        $settings['reg_drop_percent'] = 20;

        // First poll: fresh PBX, nothing registered - learn baseline 0, no alert.
        $engine->evaluate(['total' => 1, 'online' => 0, 'endpoints' => [], 'trunks' => ['items' => []]], $settings);
        self::assertSame(0, (int) ($state['baseline']['reg_online'] ?? -1));
        self::assertSame([], $active);

        // Second poll: still 0 online - must not invent baseline 1 and fire 100% drop.
        $engine->evaluate(['total' => 1, 'online' => 0, 'endpoints' => [], 'trunks' => ['items' => []]], $settings);
        self::assertSame(0, (int) ($state['baseline']['reg_online'] ?? -1));
        self::assertSame([], $active);
    }

    public function testRealDropFromRegisteredBaselineStillAlerts(): void
    {
        $state = [
            'baseline' => ['reg_online' => 10, 'reg_total' => 10],
            'pending' => [],
            'active' => [],
            'cleared' => [],
            'resolved' => [],
            'geo' => [],
        ];
        $active = [];
        $engine = AlertEngine::create(
            static function () use (&$state): array {
                return $state;
            },
            static function (array $next) use (&$state): void {
                $state = $next;
            },
            static function (array $alerts) use (&$active): void {
                $active = $alerts;
            },
        );

        $settings = AlertEngine::defaultSettings();
        $settings['alert_grace_period'] = 0;
        $settings['reg_drop_percent'] = 20;

        // First poll: candidate enters pending; second poll (grace 0) promotes to active.
        $engine->evaluate(['total' => 10, 'online' => 0, 'endpoints' => [], 'trunks' => ['items' => []]], $settings);
        $engine->evaluate(['total' => 10, 'online' => 0, 'endpoints' => [], 'trunks' => ['items' => []]], $settings);
        self::assertNotSame([], $active);
        self::assertSame('reg_drop', $active[0]['id'] ?? null);
    }

    public function testBaselineLearnsUpFromZeroWhenPhonesRegister(): void
    {
        $state = [
            'baseline' => ['reg_online' => 0, 'reg_total' => 1],
            'pending' => [],
            'active' => [],
            'cleared' => [],
            'resolved' => [],
            'geo' => [],
        ];
        $active = [];
        $engine = AlertEngine::create(
            static function () use (&$state): array {
                return $state;
            },
            static function (array $next) use (&$state): void {
                $state = $next;
            },
            static function (array $alerts) use (&$active): void {
                $active = $alerts;
            },
        );

        $settings = AlertEngine::defaultSettings();
        $settings['alert_grace_period'] = 0;

        $engine->evaluate(['total' => 3, 'online' => 2, 'endpoints' => [], 'trunks' => ['items' => []]], $settings);
        self::assertSame(2, (int) ($state['baseline']['reg_online'] ?? 0));
        self::assertSame([], $active);
    }
}
