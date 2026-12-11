<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Tests;

use CaptainPbx\Modules\CaptainImport\Map\DestinationTranslator;
use CaptainPbx\Modules\CaptainImport\Map\HandlingMapper;
use CaptainPbx\Modules\CaptainImport\Map\InboundMapper;
use CaptainPbx\Modules\CaptainImport\Source\ModuleJsonStager;
use CaptainPbx\Modules\CaptainImport\Source\StagingDatabase;
use PHPUnit\Framework\TestCase;

final class Block8ShapeTest extends TestCase
{
    public function testTablesAndIdKeyedDictsBecomeRealRows(): void
    {
        $staging = new StagingDatabase();
        $pdo = $staging->open(':memory:');
        $stager = new ModuleJsonStager($staging);
        $stager->ingest($pdo, [
            'module' => 'queues',
            'configs' => [
                'tables' => [
                    'queues_config' => [
                        ['extension' => '700', 'descr' => 'Sales', 'dest' => 'app-blackhole,hangup,1', 'callback_id' => '3'],
                        ['extension' => '701', 'descr' => 'Support', 'dest' => 'app-blackhole,hangup,1'],
                    ],
                    'queues_details' => [
                        ['id' => '700', 'keyword' => 'member', 'data' => 'Local/1001@from-queue/n,0'],
                        ['id' => '700', 'keyword' => 'strategy', 'data' => 'ringall'],
                        ['id' => '701', 'keyword' => 'member', 'data' => 'Local/1002@from-queue/n,1'],
                    ],
                ],
                'astdb' => [
                    ['QPENALTY' => ['700/agents/1003' => '0', '700/dynmemberonly' => 'yes']],
                ],
            ],
        ], 'Queues.json');
        $stager->ingest($pdo, [
            'module' => 'ivr',
            'configs' => [
                'ivrs' => [
                    '7' => [[
                        'name' => 'Main',
                        'directdial' => 'Disabled',
                        'announcement' => '0',
                        'timeout_destination' => 'queuecallback-3,s,1',
                        'invalid_destination' => '',
                        'timeout_ivr_ret' => 0,
                        'invalid_ivr_ret' => 0,
                    ]],
                    '8' => [[
                        'name' => 'Other',
                        'directdial' => 'Disabled',
                        'timeout_destination' => 'queuecallback-999,s,1',
                        'invalid_destination' => 'queuecallback-999,s,1',
                    ]],
                ],
                'entries' => [
                    '7' => [[
                        'selection' => '1',
                        'dest' => 'queuecallback-3,s,1',
                        'ivr_ret' => 1,
                    ]],
                    '8' => [[
                        'selection' => '2',
                        'dest' => 'ext-queues,701,1',
                        'ivr_ret' => 0,
                    ]],
                ],
            ],
        ], 'Ivr.json');
        $stager->ingest($pdo, [
            'module' => 'blacklist',
            'configs' => [
                'data' => [
                    ['number' => 'anon', 'description' => 'withheld'],
                    ['number' => '15550001111', 'description' => 'known'],
                ],
            ],
        ], 'Blacklist.json');

        $config = $staging->all($pdo, 'queues_config');
        $details = $staging->all($pdo, 'queues_details');
        $ivrs = $staging->all($pdo, 'ivr_details');
        $entries = $staging->all($pdo, 'ivr_entries');
        self::assertCount(2, $config);
        self::assertCount(3, $details);
        self::assertCount(2, $ivrs);
        self::assertCount(2, $entries);
        self::assertSame('7', (string) $ivrs[0]['id']);
        self::assertSame('7', (string) $entries[0]['ivr_id']);
        foreach ([$config, $details, $ivrs, $entries, $staging->all($pdo, 'astdb')] as $table) {
            foreach ($table as $row) {
                foreach (array_keys($row) as $key) {
                    self::assertFalse(is_int($key) || (is_string($key) && preg_match('/^[0-9]+$/', $key) === 1));
                }
            }
        }

        $handling = (new HandlingMapper(new DestinationTranslator()))->map([
            'queues_config' => $config,
            'queues_details' => $details,
            'astdb' => $staging->all($pdo, 'astdb'),
            'ivr_details' => $ivrs,
            'ivr_entries' => $entries,
        ], []);
        $queues = [];
        $menus = [];
        foreach ($handling as $item) {
            if ($item['kind'] === 'queue') {
                $queues[$item['payload']['number']] = $item;
            }
            if ($item['kind'] === 'ivr') {
                $menus[$item['payload']['name']] = $item;
            }
        }
        self::assertCount(2, $queues);
        $salesMembers = $queues['700']['payload']['members'];
        $modes = [];
        foreach ($salesMembers as $member) {
            $modes[$member['extension_ref']] = $member['mode'];
        }
        self::assertSame('static', $modes['number:1001']);
        self::assertSame('dynamic', $modes['number:1003']);
        self::assertArrayNotHasKey('number:dynmemberonly', $modes);
        self::assertSame('static', $queues['701']['payload']['members'][0]['mode']);

        $main = $menus['Main'];
        self::assertSame('new', $main['status']);
        $mainEdges = [];
        foreach ($main['payload']['edges'] as $edge) {
            $mainEdges[$edge['match']] = $edge['to'];
        }
        self::assertArrayHasKey('1', $mainEdges);
        self::assertArrayHasKey('timeout', $mainEdges);
        $byNode = [];
        foreach ($main['payload']['nodes'] as $node) {
            $byNode[$node['id']] = $node;
        }
        self::assertSame('queue:700', $byNode[$mainEdges['1']]['config']['dest_ref']);
        self::assertTrue($byNode[$mainEdges['1']]['config']['return_to_ivr']);
        self::assertSame('queue:700', $byNode[$mainEdges['timeout']]['config']['dest_ref']);
        self::assertContains('queue_callback', array_column($main['issues'], 'code'));
        self::assertFalse($main['payload']['nodes'][1]['config']['direct_dial']);

        $other = $menus['Other'];
        // A callback no queue uses: the menu still comes in; that exit hangs up and the row says so.
        self::assertSame('new', $other['status']);
        self::assertContains('queue_callback_dropped', array_column($other['issues'], 'code'));
        self::assertSame('hangup', $this->nodeType($other, 'timeout'));

        $inbound = (new InboundMapper(new DestinationTranslator()))->map([], $staging->all($pdo, 'blacklist'), []);
        $held = null;
        $numeric = null;
        foreach ($inbound as $item) {
            if (($item['issues'][0]['code'] ?? '') === 'blocked_caller_non_numeric') {
                $held = $item;
            }
            if (($item['natural_key'] ?? '') === 'blocked:15550001111') {
                $numeric = $item;
            }
        }
        self::assertNotNull($held);
        self::assertSame('skip', $held['status']);
        self::assertSame('blocker', $held['issues'][0]['severity']);
        self::assertSame('anon', $held['issues'][0]['message_params']['value']);
        self::assertContains('anonymous', $held['issues'][0]['suggestion']['choices']);
        self::assertNotNull($numeric);
        self::assertSame('new', $numeric['status']);
    }

    public function testNumericRowKeysAreAStageError(): void
    {
        $staging = new StagingDatabase();
        $pdo = $staging->open(':memory:');
        $stager = new ModuleJsonStager($staging);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('staged_row_numeric_keys');
        $stager->ingest($pdo, [
            'configs' => [
                'queues_config' => [['0' => 'junk', '1' => 'row']],
            ],
        ], 'Queues.json');
    }

    /**
     * @param array<string, mixed> $item
     */
    private function nodeType(array $item, string $match): string
    {
        $to = '';
        foreach ($item['payload']['edges'] as $edge) {
            if ($edge['match'] === $match) {
                $to = (string) $edge['to'];
            }
        }
        foreach ($item['payload']['nodes'] as $node) {
            if ($node['id'] === $to) {
                return (string) ($node['config']['destination_type'] ?? '');
            }
        }

        return 'missing';
    }
}
