<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainShield\Tests;

use CaptainPbx\CaptainCore\Console\CaptainApplication;
use CaptainPbx\Tests\Support\ApiTestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class CaptainShieldConsoleTest extends ApiTestCase
{
    private string $dataDir = '';

    private ?string $previousDataDir = null;

    protected function setUp(): void
    {
        $this->previousDataDir = getenv('CAPTAIN_DATADIR') ?: null;
        $this->dataDir = sys_get_temp_dir() . '/captain-shield-cli-' . getmypid() . '-' . bin2hex(random_bytes(4));
        mkdir($this->dataDir . '/captainshield/desired', 0777, true);
        putenv('CAPTAIN_DATADIR=' . $this->dataDir);
        $_ENV['CAPTAIN_DATADIR'] = $this->dataDir;

        parent::setUp();
    }

    protected function tearDown(): void
    {
        if ($this->previousDataDir !== null && $this->previousDataDir !== '') {
            putenv('CAPTAIN_DATADIR=' . $this->previousDataDir);
            $_ENV['CAPTAIN_DATADIR'] = $this->previousDataDir;
        } else {
            putenv('CAPTAIN_DATADIR');
            unset($_ENV['CAPTAIN_DATADIR']);
        }
        $this->removeTree($this->dataDir);
        parent::tearDown();
    }

    public function testStatusTrustBanLookupUnbanNeverMentionsCommunityDump(): void
    {
        $status = $this->runShieldCommand('captain:captainshield:status');
        self::assertSame(0, $status['code'], $status['out']);
        self::assertStringContainsString('community:', $status['out']);
        self::assertStringContainsString('not listed', $status['out']);
        self::assertStringContainsString('lists:', $status['out']);
        self::assertStringContainsString('sip_chain=ok', $status['out']);
        self::assertStringContainsString('sip_allow_accept=yes', $status['out']);

        $trust = $this->runShieldCommand('captain:captainshield:trust', ['entry' => '192.168.1.10']);
        self::assertSame(0, $trust['code'], $trust['out']);
        self::assertStringContainsString('192.168.1.10', $trust['out']);
        self::assertStringContainsString('admin+sip', $trust['out']);

        $adminOnly = $this->runShieldCommand('captain:captainshield:trust', ['entry' => '192.168.1.20', '--admin' => true]);
        self::assertSame(0, $adminOnly['code'], $adminOnly['out']);
        self::assertStringContainsString('on admin.', $adminOnly['out']);

        $sshAlias = $this->runShieldCommand('captain:captainshield:trust', ['entry' => '192.168.1.21', '--ssh' => true]);
        self::assertSame(0, $sshAlias['code'], $sshAlias['out']);
        self::assertStringContainsString('on admin.', $sshAlias['out']);

        $sip = $this->runShieldCommand('captain:captainshield:trust', ['entry' => '203.0.113.20', '--sip' => true]);
        self::assertSame(0, $sip['code'], $sip['out']);
        self::assertStringContainsString('on sip.', $sip['out']);

        $ban = $this->runShieldCommand('captain:captainshield:ban', ['ip' => '198.51.100.8', '--hours' => '2']);
        self::assertSame(0, $ban['code'], $ban['out']);

        $perm = $this->runShieldCommand('captain:captainshield:ban', ['ip' => '198.51.100.9', '--permanent' => true]);
        self::assertSame(0, $perm['code'], $perm['out']);

        $blocked = $this->runShieldCommand('captain:captainshield:blocked');
        self::assertSame(0, $blocked['code'], $blocked['out']);
        self::assertStringContainsString('198.51.100.8', $blocked['out']);
        self::assertStringContainsString('198.51.100.9', $blocked['out']);
        self::assertStringContainsString('not listed', $blocked['out']);

        $lookup = $this->runShieldCommand('captain:captainshield:lookup', ['ip' => '192.168.1.10']);
        self::assertSame(0, $lookup['code'], $lookup['out']);
        self::assertStringContainsString('admin_allow=192.168.1.10', $lookup['out']);
        self::assertStringContainsString('sip_allow=192.168.1.10', $lookup['out']);
        self::assertStringContainsString('listed=not-queried', $lookup['out']);

        $unban = $this->runShieldCommand('captain:captainshield:unban', ['ip' => '198.51.100.9']);
        self::assertSame(0, $unban['code'], $unban['out']);

        $gone = $this->runShieldCommand('captain:captainshield:lookup', ['ip' => '198.51.100.9']);
        self::assertSame(0, $gone['code'], $gone['out']);
        self::assertStringContainsString('block_permanent=(none)', $gone['out']);
    }

    /**
     * @param array<string, mixed> $input
     * @return array{code: int, out: string}
     */
    private function runShieldCommand(string $name, array $input = []): array
    {
        $application = new CaptainApplication(self::$kernel);
        $application->setAutoExit(false);
        $tester = new CommandTester($application->find($name));
        $code = $tester->execute($input);

        return ['code' => $code, 'out' => $tester->getDisplay()];
    }

    private function removeTree(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        $items = scandir($path);
        if ($items === false) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $full = $path . '/' . $item;
            if (is_dir($full)) {
                $this->removeTree($full);
                continue;
            }
            @unlink($full);
        }
        @rmdir($path);
    }
}
