<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Core\Tests;

use CaptainPbx\Tests\Support\ApiTestCase;

final class DashboardAndWizardTest extends ApiTestCase
{
    public function testDemoWizardCreatesAliceBobAndDashboardReads(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $demo = $this->api('POST', '/api/v1/core/setup/demo', [], [], (string) $login['csrf']);
        self::assertResponseIsSuccessful();
        self::assertTrue($demo['created']);
        self::assertSame('demo', $demo['tenant']['slug']);
        self::assertCount(2, $demo['users']);
        self::assertSame('1001', $demo['extensions'][0]['number']);
        self::assertSame('1002', $demo['extensions'][1]['number']);

        $dash = $this->api('GET', '/api/v1/core/dashboard');
        self::assertTrue($dash['dashboard']['database']);
        self::assertSame(2, $dash['dashboard']['extensions']);

        $again = $this->api('POST', '/api/v1/core/setup/demo', [], [], (string) $demo['csrf']);
        self::assertFalse($again['created']);
    }
}
