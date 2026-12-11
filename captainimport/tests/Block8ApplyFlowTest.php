<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Tests;

use CaptainPbx\CaptainCore\Jobs\JobExecutor;
use CaptainPbx\CaptainCore\Jobs\JobQueue;
use CaptainPbx\CaptainCore\Jobs\MemoryJobQueue;
use CaptainPbx\Tests\Support\ApiTestCase;

final class Block8ApplyFlowTest extends ApiTestCase
{
    private ?string $dataDir = null;

    private mixed $prevDataDir = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->installModule('captainimport');
        $this->prevDataDir = getenv('CAPTAIN_DATADIR');
        $this->dataDir = sys_get_temp_dir() . '/ci-b8-' . bin2hex(random_bytes(4));
        mkdir($this->dataDir, 0700, true);
        putenv('CAPTAIN_DATADIR=' . $this->dataDir);
        $_ENV['CAPTAIN_DATADIR'] = $this->dataDir;
    }

    protected function tearDown(): void
    {
        if (is_string($this->prevDataDir) && $this->prevDataDir !== '') {
            putenv('CAPTAIN_DATADIR=' . $this->prevDataDir);
            $_ENV['CAPTAIN_DATADIR'] = $this->prevDataDir;
        } else {
            putenv('CAPTAIN_DATADIR');
            unset($_ENV['CAPTAIN_DATADIR']);
        }
        parent::tearDown();
    }

    public function testTwoPassApplyUndoAndSecondOrg(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) ($login['csrf'] ?? $this->csrfToken());
        $tenant = $this->api('POST', '/api/v1/tenants', ['name' => 'Import Block8', 'slug' => 'imp-b8'], [], $csrf);
        $csrf = (string) $tenant['csrf'];
        $tenantId = (string) $tenant['tenant']['id'];
        $selected = $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tenantId], [], $csrf);
        $csrf = (string) $selected['csrf'];
        $created = $this->api('POST', '/api/v1/captainimport/jobs', [], [], $csrf);
        $csrf = (string) $created['csrf'];
        $id = (string) $created['job']['id'];
        $csrf = $this->uploadTar($id, $this->archive(), $csrf);
        $queue = static::getContainer()->get(JobQueue::class);
        self::assertInstanceOf(MemoryJobQueue::class, $queue);
        $queue->clear();
        $this->api('POST', '/api/v1/captainimport/jobs/' . $id . '/scan', ['source' => 'upload'], [], $csrf);
        self::assertResponseStatusCodeSame(202);
        $this->drain($queue);

        $this->api('POST', '/api/v1/captainimport/jobs/' . $id . '/steps/desks/map', [], [], $csrf);
        $this->api('POST', '/api/v1/captainimport/jobs/' . $id . '/steps/handling/map', [], [], $csrf);
        self::assertResponseIsSuccessful();
        $this->api('POST', '/api/v1/captainimport/jobs/' . $id . '/steps/inbound/map', [], [], $csrf);
        self::assertResponseIsSuccessful();
        $handlingItems = $this->api('GET', '/api/v1/captainimport/jobs/' . $id . '/items?step=handling&per_page=50')['items'] ?? [];
        $masked = false;
        $blockedCustom = false;
        foreach ($handlingItems as $item) {
            if (($item['kind'] ?? '') === 'conference') {
                $pin = $item['payload']['user_pin'] ?? null;
                self::assertIsArray($pin);
                self::assertSame('kept', $pin['secret'] ?? null);
                $masked = true;
            }
            if (($item['payload']['name'] ?? '') === 'Odd') {
                self::assertSame('blocked', $item['status']);
                self::assertSame('', $item['payload']['destination_type'] ?? null);
                $blockedCustom = true;
            }
        }
        self::assertTrue($masked);
        self::assertTrue($blockedCustom);

        $csrf = $this->approve($id, 'desks', $csrf, $queue);
        // Leave the call handling rows that must be fixed out with one call instead of fixing them.
        $checked = $this->api('POST', '/api/v1/captainimport/jobs/' . $id . '/steps/handling/validate', [], [], $csrf);
        $csrf = (string) ($checked['csrf'] ?? $csrf);
        self::assertGreaterThan(0, (int) $checked['blockers']);
        // Review list: server-side filter tabs, counts, search and type filter.
        $base = '/api/v1/captainimport/jobs/' . $id . '/items?step=handling';
        $all = $this->api('GET', $base . '&per_page=1');
        $facets = $all['facets'];
        self::assertSame($facets['all'], $all['total']);
        self::assertCount(1, $all['items']);
        self::assertSame($facets['all'], $facets['attention'] + $facets['warnings'] + $facets['skipped'] + $facets['ready']);
        self::assertSame($facets['all'], array_sum($all['kinds']));
        $must = $this->api('GET', $base . '&filter=attention&per_page=200');
        self::assertGreaterThan(0, $must['total']);
        foreach ($must['items'] as $row) {
            self::assertContains($row['status'], ['blocked', 'failed']);
        }
        $found = $this->api('GET', $base . '&q=odd');
        self::assertContains('Odd', array_column(array_column($found['items'], 'payload'), 'name'));
        self::assertLessThan($facets['all'], $found['total']);
        $queues = $this->api('GET', $base . '&kind=queue');
        self::assertSame(['queue'], array_values(array_unique(array_column($queues['items'], 'kind'))));
        $out = $this->api('POST', '/api/v1/captainimport/jobs/' . $id . '/steps/handling/skip', ['all_blocked' => true, 'skip' => true], [], $csrf);
        self::assertResponseIsSuccessful();
        $csrf = (string) $out['csrf'];
        self::assertGreaterThan(0, $out['changed']);
        $checked = $this->api('POST', '/api/v1/captainimport/jobs/' . $id . '/steps/handling/validate', [], [], $csrf);
        $csrf = (string) ($checked['csrf'] ?? $csrf);
        self::assertSame(0, (int) $checked['blockers']);
        $after = $this->api('GET', $base . '&filter=skipped&per_page=1');
        self::assertSame(0, $after['facets']['attention']);
        self::assertGreaterThanOrEqual((int) $out['changed'], $after['facets']['skipped']);
        self::assertSame($after['facets']['all'], $after['facets']['attention'] + $after['facets']['warnings'] + $after['facets']['skipped'] + $after['facets']['ready']);
        $csrf = $this->excludeBlockers($id, 'handling', $csrf);
        $csrf = $this->approve($id, 'handling', $csrf, $queue);
        $groups = $this->api('GET', '/api/v1/ringgroups')['ringgroups'] ?? [];
        self::assertCount(1, $groups);
        self::assertSame('extension', $groups[0]['destination_type'] ?? null);
        self::assertNotSame('', (string) ($groups[0]['destination_id'] ?? ''));
        self::assertTrue((bool) ($groups[0]['enabled'] ?? false));
        $after = $this->api('GET', '/api/v1/captainimport/jobs/' . $id . '/items?step=handling&per_page=50')['items'] ?? [];
        $failed = array_values(array_filter($after, static fn (array $item): bool => ($item['status'] ?? '') === 'failed'));
        self::assertSame([], $failed);
        $held = array_values(array_filter($after, static fn (array $item): bool => ($item['payload']['name'] ?? '') === 'Sales'));
        self::assertSame('blocked', $held[0]['status'] ?? null);
        self::assertContains('dest_unresolved', array_column($held[0]['issues'] ?? [], 'code'));
        $queues = $this->api('GET', '/api/v1/queues')['queues'] ?? [];
        self::assertSame(['Support'], array_column($queues, 'name'));
        $support = $queues[0];
        self::assertSame(120, (int) $support['max_wait']);
        self::assertSame('SUP:', $support['cid_prefix']);
        self::assertSame('yes', $support['announce_position']);
        self::assertSame('once', $support['announce_holdtime']);
        self::assertTrue((bool) $support['enabled']);
        foreach (['timeout', 'full', 'empty'] as $which) {
            self::assertSame('extension', $support['dest_' . $which . '_type'] ?? null, $which);
            self::assertNotSame('', (string) ($support['dest_' . $which . '_id'] ?? ''), $which);
        }

        $csrf = $this->excludeBlockers($id, 'inbound', $csrf);
        $csrf = $this->approve($id, 'inbound', $csrf, $queue);
        $routes = $this->api('GET', '/api/v1/inbound-routes')['routes'] ?? [];
        $names = array_column($routes, 'name');
        self::assertContains('Blocked 15550001111', $names);
        self::assertNotContains('Custom', $names);

        $other = $this->api('POST', '/api/v1/tenants', ['name' => 'Import Block8 B', 'slug' => 'imp-b8b'], [], $csrf);
        $csrf = (string) $other['csrf'];
        $selected = $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $other['tenant']['id']], [], $csrf);
        $csrf = (string) $selected['csrf'];
        self::assertSame([], $this->api('GET', '/api/v1/ringgroups')['ringgroups'] ?? null);
        self::assertSame([], $this->api('GET', '/api/v1/inbound-routes')['routes'] ?? null);
        $selected = $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tenantId], [], $csrf);
        $csrf = (string) $selected['csrf'];

        $csrf = $this->undo($id, 'inbound', $csrf, $queue);
        $csrf = $this->undo($id, 'handling', $csrf, $queue);
        $this->undo($id, 'desks', $csrf, $queue);
        self::assertSame([], $this->api('GET', '/api/v1/ringgroups')['ringgroups'] ?? null);
        self::assertSame([], $this->api('GET', '/api/v1/queues')['queues'] ?? null);
        self::assertSame([], $this->api('GET', '/api/v1/inbound-routes')['routes'] ?? null);
    }

    private function drain(MemoryJobQueue $queue): void
    {
        $executor = static::getContainer()->get(JobExecutor::class);
        $last = null;
        for ($i = 0; $i < 12; $i++) {
            foreach ($queue->all() as $job) {
                if (in_array((string) ($job['type_id'] ?? ''), ['captainimport.scan', 'captainimport.stage', 'captainimport.apply_step', 'captainimport.undo'], true)) {
                    try {
                        $executor->execute((string) $job['run_id']);
                    } catch (\Throwable $e) {
                        $last = $e;
                    }
                }
            }
        }
        if ($last !== null) {
            throw $last;
        }
    }

    private function excludeBlockers(string $jobId, string $step, string $csrf): string
    {
        for ($pass = 0; $pass < 5; $pass++) {
            $checked = $this->api('POST', '/api/v1/captainimport/jobs/' . $jobId . '/steps/' . $step . '/validate', [], [], $csrf);
            $csrf = (string) ($checked['csrf'] ?? $csrf);
            $excluded = 0;
            foreach ($checked['items'] ?? [] as $item) {
                $blocker = false;
                foreach ($item['issues'] ?? [] as $issue) {
                    if (($issue['severity'] ?? '') === 'blocker') {
                        $blocker = true;
                        break;
                    }
                }
                if (!$blocker) {
                    continue;
                }
                $saved = $this->api('POST', '/api/v1/captainimport/jobs/' . $jobId . '/decisions', [
                    'source_key' => (string) ($item['source_key'] ?? ''),
                    'include' => false,
                ], [], $csrf);
                $csrf = (string) ($saved['csrf'] ?? $csrf);
                $excluded++;
            }
            if ($excluded === 0) {
                break;
            }
        }

        return $csrf;
    }

    private function approve(string $jobId, string $step, string $csrf, MemoryJobQueue $queue): string
    {
        $checked = $this->api('POST', '/api/v1/captainimport/jobs/' . $jobId . '/steps/' . $step . '/validate', [], [], $csrf);
        $csrf = (string) ($checked['csrf'] ?? $csrf);
        $res = $this->api('POST', '/api/v1/captainimport/jobs/' . $jobId . '/steps/' . $step . '/approve', [], [], $csrf);
        if ($this->client->getResponse()->getStatusCode() !== 200) {
            self::fail($step . ' approve: ' . json_encode($checked));
        }
        $this->drain($queue);

        return (string) ($res['csrf'] ?? $csrf);
    }

    private function undo(string $jobId, string $step, string $csrf, MemoryJobQueue $queue): string
    {
        $res = $this->api('POST', '/api/v1/captainimport/jobs/' . $jobId . '/steps/' . $step . '/undo', [], [], $csrf);
        self::assertResponseIsSuccessful();
        $this->drain($queue);

        return (string) ($res['csrf'] ?? $csrf);
    }

    private function uploadTar(string $jobId, string $bytes, string $csrf): string
    {
        $started = $this->api('POST', '/api/v1/captainimport/jobs/' . $jobId . '/uploads', [
            'filename' => 'a.tar',
            'size' => strlen($bytes),
            'chunk_size' => max(64, strlen($bytes)),
        ], [], $csrf);
        $csrf = (string) $started['csrf'];
        $uploadId = (string) $started['upload']['id'];
        $this->client->request(
            'PUT',
            '/api/v1/captainimport/uploads/' . $uploadId . '/chunks/0',
            [],
            [],
            [
                'HTTP_X_CSRF_TOKEN' => $csrf,
                'HTTP_X_CHUNK_SHA256' => hash('sha256', $bytes),
                'CONTENT_TYPE' => 'application/octet-stream',
            ],
            $bytes,
        );
        $csrf = (string) (json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'] ?? $csrf);
        $done = $this->api('POST', '/api/v1/captainimport/uploads/' . $uploadId . '/complete', [], [], $csrf);

        return (string) $done['csrf'];
    }

    private function archive(): string
    {
        $files = [
            'metadata.json' => '{"date":1,"version":"17.0.21"}',
            'modulejson/Core.json' => json_encode([
                'module' => 'core',
                'configs' => [
                    'Users' => ['users' => [['extension' => '1001', 'name' => 'Desk']]],
                ],
            ], JSON_THROW_ON_ERROR),
            'modulejson/Ringgroups.json' => json_encode([
                'module' => 'ringgroups',
                'configs' => [
                    'ringgroups' => [[
                        'grpnum' => '600',
                        'description' => 'Front',
                        'strategy' => 'ringall',
                        'grplist' => '1001',
                        'postdest' => 'ext-local,1001,1',
                    ], [
                        'grpnum' => '601',
                        'description' => 'Odd',
                        'strategy' => 'ringall',
                        'grplist' => '1001',
                        'postdest' => 'customdests,1,1',
                    ]],
                ],
            ], JSON_THROW_ON_ERROR),
            'modulejson/Queues.json' => json_encode([
                'module' => 'queues',
                'configs' => [
                    'queues_config' => [
                        ['extension' => '700', 'descr' => 'Sales'],
                        // Failover destination and max wait sit on the queue row in real backups.
                        ['extension' => '701', 'descr' => 'Support', 'dest' => 'ext-local,1001,1', 'maxwait' => '120', 'grppre' => 'SUP:'],
                    ],
                    'queues_details' => [
                        ['id' => '701', 'keyword' => 'member', 'data' => 'Local/1001@from-queue/n,3'],
                        ['id' => '701', 'keyword' => 'announce-position', 'data' => 'yes'],
                        ['id' => '701', 'keyword' => 'announce-holdtime', 'data' => 'once'],
                        ['id' => '700', 'keyword' => 'strategy', 'data' => 'ringall'],
                        ['id' => '700', 'keyword' => 'member', 'data' => 'Local/1001@from-queue/n,0'],
                        ['id' => '700', 'keyword' => 'dest', 'data' => 'ivr-99,s,1'],
                    ],
                ],
            ], JSON_THROW_ON_ERROR),
            'modulejson/Ivr.json' => json_encode([
                'module' => 'ivr',
                'configs' => [
                    'ivr_details' => [['id' => '3', 'name' => 'Main', 'directdial' => 'ext-local']],
                    'ivr_entries' => [
                        ['ivr_id' => '3', 'selection' => '1', 'dest' => 'ext-group,600,1'],
                        ['ivr_id' => '3', 'selection' => 't', 'dest' => 'app-blackhole,hangup,1'],
                        ['ivr_id' => '3', 'selection' => 'i', 'dest' => 'app-blackhole,hangup,1'],
                    ],
                ],
            ], JSON_THROW_ON_ERROR),
            'modulejson/Conferences.json' => json_encode([
                'module' => 'conferences',
                'configs' => [
                    'meetme' => [['exten' => '800', 'description' => 'Room', 'userpin' => '1111', 'adminpin' => '2222', 'options' => 'm']],
                ],
            ], JSON_THROW_ON_ERROR),
            'modulejson/Timegroups.json' => json_encode([
                'module' => 'timegroups',
                'configs' => [
                    'timegroups_groups' => [['id' => '1', 'description' => 'Week']],
                    'timegroups_details' => [['timegroupid' => '1', 'time' => '09:00-17:00|mon-fri|*|*']],
                ],
            ], JSON_THROW_ON_ERROR),
            'modulejson/Timeconditions.json' => json_encode([
                'module' => 'timeconditions',
                'configs' => [
                    'timeconditions' => [[
                        'timeconditions_id' => '4',
                        'displayname' => 'Open',
                        'time' => '1',
                        'truegoto' => 'ext-local,1001,1',
                        'falsegoto' => 'app-blackhole,hangup,1',
                    ]],
                ],
            ], JSON_THROW_ON_ERROR),
            'modulejson/Incoming.json' => json_encode([
                'module' => 'core',
                'configs' => [
                    'incoming' => [[
                        'id' => '1',
                        'extension' => '18005550100',
                        'cidnum' => '',
                        'description' => 'Main',
                        'destination' => 'ext-group,600,1',
                    ], [
                        'id' => '2',
                        'extension' => '18005550199',
                        'cidnum' => '',
                        'description' => 'Custom',
                        'destination' => 'customdests,1,1',
                    ]],
                ],
            ], JSON_THROW_ON_ERROR),
            'modulejson/Blacklist.json' => json_encode([
                'module' => 'blacklist',
                'configs' => [
                    'blacklist' => [['number' => '15550001111']],
                ],
            ], JSON_THROW_ON_ERROR),
        ];

        return $this->ustar($files);
    }

    /** @param array<string, string> $files */
    private function ustar(array $files): string
    {
        $out = '';
        foreach ($files as $name => $body) {
            $h = str_repeat("\0", 512);
            $len = strlen($name);
            for ($i = 0; $i < $len && $i < 100; $i++) {
                $h[$i] = $name[$i];
            }
            $size = str_pad(decoct(strlen($body)), 11, '0', STR_PAD_LEFT) . "\0";
            for ($i = 0; $i < 12; $i++) {
                $h[124 + $i] = $size[$i];
            }
            $h[156] = '0';
            for ($i = 0; $i < 5; $i++) {
                $h[257 + $i] = 'ustar'[$i];
            }
            $sum = 0;
            for ($i = 0; $i < 512; $i++) {
                $sum += ($i >= 148 && $i < 156) ? 32 : ord($h[$i]);
            }
            $chk = str_pad(decoct($sum), 6, '0', STR_PAD_LEFT) . "\0 ";
            for ($i = 0; $i < 8; $i++) {
                $h[148 + $i] = $chk[$i];
            }
            $out .= $h . $body . str_repeat("\0", (512 - (strlen($body) % 512)) % 512);
        }

        return $out . str_repeat("\0", 1024);
    }
}
