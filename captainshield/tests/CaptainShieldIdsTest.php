<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainShield\Tests;

use CaptainPbx\CaptainCore\Console\CaptainApplication;
use CaptainPbx\Modules\CaptainShield\Service\CaptainShieldIntrusionBan;
use CaptainPbx\Tests\Support\ApiTestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class CaptainShieldIdsTest extends ApiTestCase
{
    private string $dataDir = '';

    private ?string $previousDataDir = null;

    protected function setUp(): void
    {
        $this->previousDataDir = getenv('CAPTAIN_DATADIR') ?: null;
        $this->dataDir = sys_get_temp_dir() . '/captain-shield-ids-' . getmypid() . '-' . bin2hex(random_bytes(4));
        mkdir($this->dataDir . '/captainshield/desired', 0777, true);
        mkdir($this->dataDir . '/captainshield/ids', 0777, true);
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

    public function testOnePollWithManyTriesBansTheSource(): void
    {
        // The agent sends one row per source with how many tries it made since its last poll.
        $this->writeFile('ids/detected.json', ['failures' => [
            ['ip' => '198.51.100.50', 'jail' => 'ssh', 'count' => 14],
            ['ip' => '198.51.100.51', 'jail' => 'ssh', 'count' => 3],
            ['ip' => '198.51.100.52', 'jail' => 'sip_auth'],
        ]]);

        $result = static::getContainer()->get(CaptainShieldIntrusionBan::class)->pollHostDetectors();

        self::assertSame(18, $result['failures']);
        self::assertSame(1, $result['banned']);
        $blocked = $this->runShieldCommand('captain:captainshield:blocked');
        self::assertStringContainsString('198.51.100.50', $blocked['out']);
        self::assertStringContainsString('IDS · SSH', $blocked['out']);
        self::assertStringNotContainsString('198.51.100.51', $blocked['out']);
        self::assertStringNotContainsString('198.51.100.52', $blocked['out']);
    }

    /** @param array<string, mixed> $data */
    private function writeFile(string $name, array $data): void
    {
        file_put_contents($this->dataDir . '/captainshield/' . $name, json_encode($data, JSON_PRETTY_PRINT));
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
