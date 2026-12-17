<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Tests;

use CaptainPbx\Modules\CaptainImport\Map\DesksMapper;
use CaptainPbx\Modules\CaptainImport\Source\ModuleJsonStager;
use CaptainPbx\Modules\CaptainImport\Source\StagingDatabase;
use PHPUnit\Framework\TestCase;

final class DeskCallSettingsTest extends TestCase
{
    private const USERS = [
        ['extension' => '1001', 'name' => 'Front'],
        ['extension' => '1002', 'name' => 'Back'],
        ['extension' => '1003', 'name' => 'Side'],
    ];

    public function testFollowMeFlagIsReadFromItsOwnList(): void
    {
        [$staging, $pdo] = $this->stage([
            'module' => 'findmefollow',
            'configs' => [
                'tables' => ['findmefollow' => [
                    ['grpnum' => '1001', 'strategy' => 'ringallv2-prim', 'grplist' => '1001-1002-1003'],
                    ['grpnum' => '1002', 'strategy' => 'hunt', 'grplist' => '1002-1003'],
                    ['grpnum' => '1003', 'strategy' => 'hunt', 'grplist' => '1003'],
                ]],
                'fmstatus' => [
                    ['grpnum' => '1001', 'ddial' => false, 'changecid' => 'default'],
                    ['grpnum' => '1002', 'ddial' => true, 'changecid' => 'default'],
                    ['grpnum' => '1003', 'ddial' => false, 'changecid' => 'default'],
                ],
            ],
        ]);
        $desks = $this->desks(
            findme: $staging->all($pdo, 'findmefollow'),
            followStatus: $staging->all($pdo, 'fmstatus'),
        );
        self::assertTrue($desks['1001']['payload']['fmfm_enabled']);
        self::assertSame('1002,1003', $desks['1001']['payload']['fmfm_list']);
        self::assertSame('ringall', $desks['1001']['payload']['fmfm_strategy']);
        self::assertFalse($desks['1002']['payload']['fmfm_enabled']);
        self::assertSame('1003', $desks['1002']['payload']['fmfm_list']);
        self::assertFalse($desks['1003']['payload']['fmfm_enabled']);
        self::assertSame([], $desks['1003']['issues']);
    }

    public function testFollowMeFlagFromTheOlderDatabase(): void
    {
        $desks = $this->desks(
            astdb: [
                ['extension' => '1001', 'key' => 'followme/ddial', 'value' => 'DIRECT'],
                ['extension' => '1002', 'key' => 'followme/ddial', 'value' => 'EXTENSION'],
            ],
            findme: [
                ['grpnum' => '1001', 'grplist' => '1002'],
                ['grpnum' => '1002', 'grplist' => '1003'],
                ['grpnum' => '1003', 'grplist' => '1001'],
            ],
        );
        self::assertTrue($desks['1001']['payload']['fmfm_enabled']);
        self::assertFalse($desks['1002']['payload']['fmfm_enabled']);
        self::assertFalse($desks['1003']['payload']['fmfm_enabled']);
        self::assertSame(['follow_me_unknown'], array_column($desks['1003']['issues'], 'code'));
    }

    public function testOutsideFollowMeNumbersAreReported(): void
    {
        $desks = $this->desks(
            findme: [['grpnum' => '1001', 'grplist' => '1001-1002-5550100#']],
            followStatus: [['grpnum' => '1001', 'ddial' => false]],
        );
        self::assertSame('1002', $desks['1001']['payload']['fmfm_list']);
        self::assertSame('follow_me_outside', $desks['1001']['issues'][0]['code']);
        self::assertSame('warning', $desks['1001']['issues'][0]['severity']);
        self::assertSame('5550100', $desks['1001']['issues'][0]['message_params']['numbers']);
    }

    /**
     * @param array<string, mixed> $doc
     * @return array{StagingDatabase, \PDO}
     */
    private function stage(array $doc): array
    {
        $staging = new StagingDatabase();
        $pdo = $staging->open(':memory:');
        (new ModuleJsonStager($staging))->ingest($pdo, $doc);

        return [$staging, $pdo];
    }

    /**
     * @param list<array<string, mixed>> ...$rows
     * @return array<array-key, array<string, mixed>>
     */
    private function desks(array ...$rows): array
    {
        $out = [];
        foreach ((new DesksMapper())->map(self::USERS, ...$rows) as $item) {
            if ($item['kind'] === 'extension') {
                $out[$item['payload']['number']] = $item;
            }
        }

        return $out;
    }
}
