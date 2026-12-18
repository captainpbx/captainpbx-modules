<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Tests;

use CaptainPbx\CaptainCore\Asterisk\FakeAmiClient;
use CaptainPbx\CaptainCore\Cache\MemorySharedStore;
use CaptainPbx\CaptainCore\Database\Connection;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Jobs\DueScanner;
use CaptainPbx\CaptainCore\Jobs\JobExecutor;
use CaptainPbx\CaptainCore\Jobs\JobRepository;
use CaptainPbx\CaptainCore\Jobs\MemoryJobQueue;
use CaptainPbx\CaptainCore\Presence\MemoryPresenceBus;
use CaptainPbx\Modules\CaptainImport\Service\ImportApplyService;
use CaptainPbx\Tests\Support\ApiTestCase;

final class ImportApplyFlowTest extends ApiTestCase
{
    private ?string $dataDir = null;

    private mixed $prevDataDir = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->installModule('captainimport');
        $this->prevDataDir = getenv('CAPTAIN_DATADIR');
        $this->dataDir = sys_get_temp_dir() . '/ci-a-' . bin2hex(random_bytes(4));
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

    public function testApplyRetryIsNoopAndUndoRemovesRows(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) ($login['csrf'] ?? $this->csrfToken());
        $tenant = $this->api('POST', '/api/v1/tenants', ['name' => 'Import Apply', 'slug' => 'imp-apply'], [], $csrf);
        $csrf = (string) $tenant['csrf'];
        $tenantId = (string) $tenant['tenant']['id'];
        $selected = $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tenantId], [], $csrf);
        $csrf = (string) $selected['csrf'];
        $created = $this->api('POST', '/api/v1/captainimport/jobs', [], [], $csrf);
        $csrf = (string) $created['csrf'];
        $id = (string) $created['job']['id'];
        $csrf = $this->uploadTar($id, $this->archive(), $csrf);
        $queue = static::getContainer()->get(MemoryJobQueue::class);
        self::assertInstanceOf(MemoryJobQueue::class, $queue);
        $queue->clear();
        $this->api('POST', '/api/v1/captainimport/jobs/' . $id . '/scan', ['source' => 'upload'], [], $csrf);
        self::assertResponseStatusCodeSame(202);
        $this->drain($queue);
        $this->api('POST', '/api/v1/captainimport/jobs/' . $id . '/steps/teams/map', [], [], $csrf);
        $this->api('POST', '/api/v1/captainimport/jobs/' . $id . '/steps/people/map', [], [], $csrf);
        $this->api('POST', '/api/v1/captainimport/jobs/' . $id . '/steps/desks/map', [], [], $csrf);
        $this->api('POST', '/api/v1/captainimport/jobs/' . $id . '/decisions', [
            'source_key' => '13',
            'drop_email' => true,
        ], [], $csrf);
        $csrf = (string) json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];

        $beforeUsers = count($this->api('GET', '/api/v1/users?per_page=50')['users'] ?? []);
        $beforeExt = count($this->api('GET', '/api/v1/extensions?per_page=100')['extensions'] ?? []);
        $beforeDev = count($this->api('GET', '/api/v1/devices')['devices'] ?? []);
        $beforeVm = count(array_filter(
            $this->api('GET', '/api/v1/voicemail/mailboxes')['mailboxes'] ?? [],
            static fn (array $row): bool => !empty($row['enabled']) || (int) ($row['enabled'] ?? 0) === 1,
        ));
        $beforeGroups = count($this->api('GET', '/api/v1/groups')['groups'] ?? []);

        $csrf = $this->approve($id, 'teams', $csrf, $queue);
        $csrf = $this->approve($id, 'people', $csrf, $queue);
        $csrf = $this->excludeBlockers($id, 'desks', $csrf);
        $csrf = $this->approve($id, 'desks', $csrf, $queue);
        // jane.doe's account and the Sales team share id 10; her desk link must still find her, not the team.
        $links = array_filter(
            $this->api('GET', '/api/v1/captainimport/jobs/' . $id . '/items?step=desks&per_page=100')['items'] ?? [],
            static fn (array $item): bool => $item['kind'] === 'person_extension_link' && str_starts_with((string) $item['natural_key'], 'link:login:jane.doe:'),
        );
        self::assertNotSame([], $links);
        foreach ($links as $link) {
            self::assertSame('done', $link['status'], json_encode($link['issues'] ?? []));
        }
        $this->api('POST', '/api/v1/captainimport/jobs/' . $id . '/steps/contacts/map', [], [], $csrf);
        $beforeContacts = count($this->api('GET', '/api/v1/directory/contacts?kind=external&limit=100')['items'] ?? []);
        $csrf = $this->approve($id, 'contacts', $csrf, $queue);
        $afterContacts = $this->api('GET', '/api/v1/directory/contacts?kind=external&limit=100')['items'] ?? [];
        self::assertGreaterThan($beforeContacts, count($afterContacts));
        $kinds = array_column($afterContacts, 'kind');
        self::assertContains('external', $kinds);

        $users = $this->api('GET', '/api/v1/users?per_page=50')['users'] ?? [];
        $ext = $this->api('GET', '/api/v1/extensions?per_page=100')['extensions'] ?? [];
        $dev = $this->api('GET', '/api/v1/devices')['devices'] ?? [];
        $vm = array_values(array_filter(
            $this->api('GET', '/api/v1/voicemail/mailboxes')['mailboxes'] ?? [],
            static fn (array $row): bool => !empty($row['enabled']) || (int) ($row['enabled'] ?? 0) === 1,
        ));
        $numbers = array_map(static fn (array $row): string => (string) ($row['number'] ?? ''), $ext);
        self::assertContains('1001', $numbers);
        self::assertContains('2002', $numbers);
        self::assertNotContains('12', $numbers);
        self::assertGreaterThan($beforeUsers, count($users));
        self::assertGreaterThan($beforeExt, count($ext));
        self::assertGreaterThan($beforeDev, count($dev));
        self::assertGreaterThan($beforeVm, count($vm));
        $desk = null;
        foreach ($ext as $row) {
            if ((string) ($row['number'] ?? '') === '1001') {
                $desk = $row;
            }
        }
        self::assertNotNull($desk);
        self::assertTrue((bool) ($desk['dnd'] ?? false) || (int) ($desk['dnd'] ?? 0) === 1);
        self::assertSame('2000', (string) ($desk['fwd_always'] ?? ''));

        // The report lists every phone with the login to type into it.
        $report = $this->api('GET', '/api/v1/captainimport/jobs/' . $id . '/report')['devices'] ?? [];
        $logins = array_column($report, 'username', 'extension');
        self::assertSame('1001', (string) ($logins['1001'] ?? ''));
        self::assertNotContains('', array_map('strval', $logins));

        $afterDev = count($dev);
        $retry = $this->api('POST', '/api/v1/captainimport/jobs/' . $id . '/steps/desks/retry', [], [], $csrf);
        $csrf = (string) ($retry['csrf'] ?? $csrf);
        $this->drain($queue);
        self::assertSame($afterDev, count($this->api('GET', '/api/v1/devices')['devices'] ?? []));

        $this->api('POST', '/api/v1/captainimport/jobs/' . $id . '/steps/people/undo', [], [], $csrf);
        self::assertSame(409, $this->client->getResponse()->getStatusCode());

        $other = $this->api('POST', '/api/v1/tenants', ['name' => 'Import Apply B', 'slug' => 'imp-apply-b'], [], $csrf);
        $csrf = (string) $other['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $other['tenant']['id']], [], $csrf);
        $csrf = (string) json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        self::assertSame([], $this->api('GET', '/api/v1/extensions?per_page=100')['extensions'] ?? []);
        self::assertSame([], $this->api('GET', '/api/v1/devices')['devices'] ?? []);

        $selected = $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tenantId], [], $csrf);
        $csrf = (string) $selected['csrf'];
        $csrf = $this->undo($id, 'contacts', $csrf, $queue);
        $afterUndoContacts = $this->api('GET', '/api/v1/directory/contacts?kind=external&limit=100')['items'] ?? [];
        self::assertSame($beforeContacts, count($afterUndoContacts));
        $csrf = $this->undo($id, 'desks', $csrf, $queue);
        $csrf = $this->undo($id, 'people', $csrf, $queue);
        $this->undo($id, 'teams', $csrf, $queue);

        $afterUndoExt = $this->api('GET', '/api/v1/extensions?per_page=100')['extensions'] ?? [];
        if (count($afterUndoExt) !== $beforeExt) {
            self::fail('leftover desks: ' . json_encode($afterUndoExt));
        }
        $afterDev = $this->api('GET', '/api/v1/devices')['devices'] ?? [];
        if (count($afterDev) !== $beforeDev) {
            self::fail('leftover devices: ' . json_encode($afterDev));
        }
        $afterVm = array_values(array_filter(
            $this->api('GET', '/api/v1/voicemail/mailboxes')['mailboxes'] ?? [],
            static fn (array $row): bool => !empty($row['enabled']) || (int) ($row['enabled'] ?? 0) === 1,
        ));
        self::assertSame($beforeVm, count($afterVm));
        $afterUsers = $this->api('GET', '/api/v1/users?per_page=50')['users'] ?? [];
        self::assertSame($beforeUsers, count($afterUsers));
        foreach ($afterUsers as $user) {
            $links = $user['extensions'] ?? $user['extension_ids'] ?? [];
            if (is_array($links) && $links !== []) {
                self::fail('leftover person-desk links: ' . json_encode($user));
            }
        }
        self::assertSame($beforeGroups, count($this->api('GET', '/api/v1/groups')['groups'] ?? []));
    }

    public function testEmailTakenInAnotherOrgIsBlockedAtValidate(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) ($login['csrf'] ?? $this->csrfToken());
        $other = $this->api('POST', '/api/v1/tenants', ['name' => 'Import Email Hold', 'slug' => 'imp-email-hold'], [], $csrf);
        $csrf = (string) $other['csrf'];
        $this->api('POST', '/api/v1/users', [
            'username' => 'hold.jane',
            'password' => 'hold-password',
            'display_name' => 'Hold Jane',
            'email' => 'jane@example.com',
            'role' => 'tenant_user',
            'tenant_id' => (string) $other['tenant']['id'],
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];

        [$id, $csrf, $queue] = $this->mappedJob($csrf);
        $this->api('POST', '/api/v1/captainimport/jobs/' . $id . '/decisions', [
            'source_key' => '13',
            'drop_email' => true,
        ], [], $csrf);
        $csrf = (string) json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $checked = $this->api('POST', '/api/v1/captainimport/jobs/' . $id . '/steps/people/validate', [], [], $csrf);
        $codes = [];
        foreach ($checked['items'] ?? [] as $item) {
            foreach ($item['issues'] ?? [] as $issue) {
                $codes[] = (string) ($issue['code'] ?? '');
            }
        }
        self::assertContains('email_taken', $codes);
        $this->api('POST', '/api/v1/captainimport/jobs/' . $id . '/steps/people/approve', [], [], (string) ($checked['csrf'] ?? $csrf));
        self::assertSame(409, $this->client->getResponse()->getStatusCode());
        unset($queue);
    }

    public function testUndoThenSchedulerTwoHoursLaterDoesNotApplyAgain(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) ($login['csrf'] ?? $this->csrfToken());
        $tenant = $this->api('POST', '/api/v1/tenants', ['name' => 'Import Once', 'slug' => 'imp-once-' . bin2hex(random_bytes(2))], [], $csrf);
        $csrf = (string) $tenant['csrf'];
        $tenantId = (string) $tenant['tenant']['id'];
        $selected = $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tenantId], [], $csrf);
        $csrf = (string) $selected['csrf'];
        $created = $this->api('POST', '/api/v1/captainimport/jobs', [], [], $csrf);
        $csrf = (string) $created['csrf'];
        $id = (string) $created['job']['id'];
        $csrf = $this->uploadTar($id, $this->archive(), $csrf);
        $queue = static::getContainer()->get(MemoryJobQueue::class);
        self::assertInstanceOf(MemoryJobQueue::class, $queue);
        $queue->clear();
        $this->api('POST', '/api/v1/captainimport/jobs/' . $id . '/scan', ['source' => 'upload'], [], $csrf);
        self::assertResponseStatusCodeSame(202);
        $this->drain($queue);
        $this->api('POST', '/api/v1/captainimport/jobs/' . $id . '/steps/teams/map', [], [], $csrf);
        $before = count($this->api('GET', '/api/v1/groups')['groups'] ?? []);
        $csrf = $this->approve($id, 'teams', $csrf, $queue);
        $applied = count($this->api('GET', '/api/v1/groups')['groups'] ?? []);
        $this->undo($id, 'teams', $csrf, $queue);
        $restored = count($this->api('GET', '/api/v1/groups')['groups'] ?? []);
        self::assertSame($before, $restored);

        $step = static::getContainer()->get(RecordsFactory::class)
            ->tenant('captainimport_steps', TenantContext::forTenant($tenantId))
            ->where(['job_id' => $id, 'step_key' => 'teams'])[0] ?? null;
        self::assertIsArray($step);
        self::assertNull($step['approved_by'] ?? null);
        self::assertSame('review', (string) ($step['status'] ?? ''));

        $repo = static::getContainer()->get(JobRepository::class);
        $past = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('-2 hours')->format('Y-m-d H:i:s.u');
        $armed = 0;
        foreach ($repo->schedules()->where(['type_id' => 'captainimport.apply_step']) as $schedule) {
            if (!str_starts_with((string) ($schedule['scope_key'] ?? ''), $tenantId . ':' . $id . ':')) {
                continue;
            }
            $repo->schedules()->update((string) $schedule['id'], [
                'enabled' => 1,
                'next_run_at' => $past,
            ]);
            $armed++;
        }
        self::assertGreaterThan(0, $armed);
        $queue->clear();
        static::getContainer()->get(DueScanner::class)->scan();
        $manual = [
            'captainimport.scan',
            'captainimport.stage',
            'captainimport.map',
            'captainimport.validate',
            'captainimport.apply_step',
            'captainimport.media',
            'captainimport.ssh_pull',
            'captainimport.undo',
        ];
        foreach ($queue->all() as $job) {
            self::assertNotContains((string) ($job['type_id'] ?? ''), $manual);
        }
        foreach ($repo->schedules()->where(['type_id' => 'captainimport.apply_step']) as $schedule) {
            if (str_starts_with((string) ($schedule['scope_key'] ?? ''), $tenantId . ':' . $id . ':')) {
                self::assertSame(0, (int) ($schedule['enabled'] ?? 1));
            }
        }
        self::assertSame('noop', static::getContainer()->get(ImportApplyService::class)->apply($tenantId . ':' . $id . ':teams'));
        self::assertSame($restored, count($this->api('GET', '/api/v1/groups')['groups'] ?? []));
        self::assertGreaterThanOrEqual($before, $applied);
    }

    public function testSeatLimitBlocksApprove(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) ($login['csrf'] ?? $this->csrfToken());
        $tenant = $this->api('POST', '/api/v1/tenants', ['name' => 'Import Seats', 'slug' => 'imp-seats'], [], $csrf);
        $csrf = (string) $tenant['csrf'];
        $tenantId = (string) $tenant['tenant']['id'];
        $this->api('PATCH', '/api/v1/tenants/' . $tenantId, ['max_users' => 1], [], $csrf);
        $csrf = (string) json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $selected = $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tenantId], [], $csrf);
        $csrf = (string) $selected['csrf'];
        [$id, $csrf, $queue] = $this->mappedJob($csrf, false);
        $checked = $this->api('POST', '/api/v1/captainimport/jobs/' . $id . '/steps/people/validate', [], [], $csrf);
        $stepCodes = array_map(
            static fn (array $issue): string => (string) ($issue['code'] ?? ''),
            $checked['step_issues'] ?? [],
        );
        self::assertContains('seat_limit', $stepCodes);
        self::assertGreaterThan(0, (int) ($checked['blockers'] ?? 0));
        $this->api('POST', '/api/v1/captainimport/jobs/' . $id . '/steps/people/approve', [], [], (string) ($checked['csrf'] ?? $csrf));
        self::assertSame(409, $this->client->getResponse()->getStatusCode());
        unset($queue);
    }

    public function testDuplicateEmailInSameImportIsBlocked(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) ($login['csrf'] ?? $this->csrfToken());
        [$id, $csrf, $queue] = $this->mappedJob($csrf);
        $checked = $this->api('POST', '/api/v1/captainimport/jobs/' . $id . '/steps/people/validate', [], [], $csrf);
        $codes = [];
        foreach ($checked['items'] ?? [] as $item) {
            foreach ($item['issues'] ?? [] as $issue) {
                $codes[] = (string) ($issue['code'] ?? '');
            }
        }
        self::assertContains('email_duplicate_in_import', $codes);
        $this->api('POST', '/api/v1/captainimport/jobs/' . $id . '/steps/people/approve', [], [], (string) ($checked['csrf'] ?? $csrf));
        self::assertSame(409, $this->client->getResponse()->getStatusCode());
        unset($queue);
    }

    public function testRehearsalLeavesNothingBehindAndPredictsTheApply(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) ($login['csrf'] ?? $this->csrfToken());
        $tenant = $this->api('POST', '/api/v1/tenants', ['name' => 'Rehearsal', 'slug' => 'imp-rehearsal'], [], $csrf);
        $csrf = (string) $tenant['csrf'];
        $csrf = (string) $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => (string) $tenant['tenant']['id']], [], $csrf)['csrf'];
        // Already here, and overwritten by the import: its forward and do not disturb change on the live phone system.
        $csrf = (string) $this->api('POST', '/api/v1/extensions', ['number' => '1001', 'display_name' => 'Old front'], [], $csrf)['csrf'];
        [$id, $csrf, $queue] = $this->mappedJob($csrf, false);
        foreach ($this->api('GET', '/api/v1/captainimport/jobs/' . $id . '/items?step=desks&per_page=100')['items'] ?? [] as $item) {
            if ($item['kind'] === 'extension' && $item['natural_key'] === 'number:1001') {
                $csrf = (string) $this->api('POST', '/api/v1/captainimport/jobs/' . $id . '/decisions', [
                    'source_key' => (string) $item['source_key'],
                    'mode' => 'replace',
                ], [], $csrf)['csrf'];
            }
        }
        $csrf = (string) $this->api('POST', '/api/v1/captainimport/jobs/' . $id . '/decisions', ['source_key' => '13', 'drop_email' => true], [], $csrf)['csrf'];

        $ami = static::getContainer()->get(FakeAmiClient::class);
        $store = static::getContainer()->get(MemorySharedStore::class);
        $presence = static::getContainer()->get(MemoryPresenceBus::class);
        $queue->clear();
        $log = (string) getenv('CAPTAIN_LOG_PATH');
        clearstatcache();
        $logBefore = is_file($log) ? (int) filesize($log) : 0;
        $before = [$this->tables(), $this->files(), $ami->astDb, $ami->deviceStates, $store, $presence->publishedFor((string) $tenant['tenant']['id'])];

        $rehearsed = $this->api('POST', '/api/v1/captainimport/jobs/' . $id . '/rehearse', [], [], $csrf);
        self::assertResponseIsSuccessful();
        $csrf = (string) $rehearsed['csrf'];

        $after = [$this->tables(), $this->files(), $ami->astDb, $ami->deviceStates, $store, $presence->publishedFor((string) $tenant['tenant']['id'])];
        self::assertSame(array_keys($before[0]), array_keys($after[0]));
        foreach ($before[0] as $table => $hash) {
            self::assertSame($hash, $after[0][$table], 'rehearsal changed table ' . $table);
        }
        self::assertSame($before[1], $after[1], 'rehearsal wrote files');
        self::assertSame($before[2], $after[2], 'rehearsal changed the live phone database');
        self::assertSame($before[3], $after[3]);
        self::assertEquals($before[4], $after[4]);
        self::assertSame($before[5], $after[5]);
        self::assertSame([], $queue->all());
        clearstatcache();
        $lines = array_filter(explode("\n", (string) file_get_contents($log, false, null, $logBefore)));
        foreach ($lines as $line) {
            self::assertTrue((bool) (json_decode($line, true)['rehearsal'] ?? false), 'log line not marked: ' . $line);
        }
        self::assertGreaterThan(0, $rehearsed['held']['phone_system'] ?? 0, json_encode($rehearsed['held']));

        $byStep = array_column($rehearsed['steps'], null, 'key');
        self::assertSame(['teams', 'people', 'desks'], array_keys($byStep));
        self::assertGreaterThan(0, $rehearsed['totals']['create']);
        self::assertGreaterThan(0, $byStep['desks']['counts']['update']);
        // Extension 12 is too short: the rehearsal shows it failing, with the reason.
        $failed = array_values(array_filter($byStep['desks']['rows'], static fn (array $r): bool => $r['outcome'] === 'fail'));
        self::assertNotSame([], $failed);
        self::assertContains('invalid_number', array_merge(...array_map(static fn (array $r): array => array_column($r['issues'], 'code'), $failed)));

        // The real import of the same rows does what the rehearsal said.
        $csrf = $this->approve($id, 'teams', $csrf, $queue);
        $csrf = $this->approve($id, 'people', $csrf, $queue);
        $csrf = $this->excludeBlockers($id, 'desks', $csrf);
        $this->approve($id, 'desks', $csrf, $queue);
        $db = static::getContainer()->get(Connection::class);
        foreach (['teams', 'people', 'desks'] as $step) {
            $done = ['created' => 0, 'updated' => 0];
            foreach ($db->select('select action, count(*) n from captainimport_ledger where job_id = ? and step_key = ? group by action', [$id, $step]) as $row) {
                $done[(string) $row['action']] = (int) $row['n'];
            }
            self::assertSame($byStep[$step]['counts']['create'], $done['created'], $step . ' created');
            self::assertSame($byStep[$step]['counts']['update'], $done['updated'], $step . ' updated');
        }
    }

    /** @return array<string, string> table => hash of every row */
    private function tables(): array
    {
        $db = static::getContainer()->get(Connection::class);
        $out = [];
        $mysql = $db->driver() === 'mysql';
        $names = $mysql
            ? array_column($db->select('select table_name as name from information_schema.tables where table_schema = database() order by table_name'), 'name')
            : array_column($db->select("select name from sqlite_master where type = 'table' order by name"), 'name');
        foreach ($names as $name) {
            $name = (string) $name;
            $rows = $db->select('select * from ' . ($mysql ? '`' . $name . '` order by 1' : '"' . $name . '" order by rowid'));
            $out[$name] = md5(json_encode($rows, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
        }

        return $out;
    }

    /** @return list<string> */
    private function files(): array
    {
        $out = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator((string) $this->dataDir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
        foreach ($it as $file) {
            $out[] = substr($file->getPathname(), strlen((string) $this->dataDir)) . ' ' . ($file->isDir() ? 'dir' : $file->getSize() . ' ' . $file->getMTime());
        }
        sort($out);

        return $out;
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

    /**
     * @return array{0: string, 1: string, 2: MemoryJobQueue}
     */
    private function mappedJob(string $csrf, bool $createTenant = true): array
    {
        if ($createTenant) {
            $tenant = $this->api('POST', '/api/v1/tenants', ['name' => 'Import Mapped', 'slug' => 'imp-mapped-' . bin2hex(random_bytes(2))], [], $csrf);
            $csrf = (string) $tenant['csrf'];
            $selected = $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => (string) $tenant['tenant']['id']], [], $csrf);
            $csrf = (string) $selected['csrf'];
        }
        $created = $this->api('POST', '/api/v1/captainimport/jobs', [], [], $csrf);
        $csrf = (string) $created['csrf'];
        $id = (string) $created['job']['id'];
        $csrf = $this->uploadTar($id, $this->archive(), $csrf);
        $queue = static::getContainer()->get(MemoryJobQueue::class);
        self::assertInstanceOf(MemoryJobQueue::class, $queue);
        $queue->clear();
        $this->api('POST', '/api/v1/captainimport/jobs/' . $id . '/scan', ['source' => 'upload'], [], $csrf);
        self::assertResponseStatusCodeSame(202);
        $this->drain($queue);
        $this->api('POST', '/api/v1/captainimport/jobs/' . $id . '/steps/teams/map', [], [], $csrf);
        $this->api('POST', '/api/v1/captainimport/jobs/' . $id . '/steps/people/map', [], [], $csrf);
        $this->api('POST', '/api/v1/captainimport/jobs/' . $id . '/steps/desks/map', [], [], $csrf);

        return [$id, $csrf, $queue];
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
        $sql = "INSERT INTO `devices` (`id`,`tech`,`user`,`description`) VALUES "
            . "('1001','pjsip','1001','Poly'),('POLY2002','pjsip','2002','Other');\n"
            . "INSERT INTO `sip` (`id`,`keyword`,`data`) VALUES "
            . "('1001','secret','sekrit'),('1001','transport','0.0.0.0-udp'),"
            . "('1001','dtmfmode','rfc2833'),('1001','allow','ulaw,alaw'),('1001','disallow','gsm'),"
            . "('POLY2002','secret','sekrit2'),('POLY2002','transport','0.0.0.0-udp');\n";
        $files = [
            'metadata.json' => '{"date":1,"version":"17.0.28"}',
            'modulejson/Core.json' => json_encode([
                'module' => 'core',
                'configs' => [
                    'Users' => [
                        'users' => [
                            ['extension' => '1001', 'name' => 'Front', 'outboundcid' => '"Front" <1001>', 'email' => 'front@example.com'],
                            ['extension' => '12', 'name' => 'Short'],
                            ['extension' => '2002', 'name' => 'Two'],
                        ],
                        'astdbConfigs' => [
                            '1001' => [
                                'callwaiting' => 'ENABLED',
                                'recording_in_external' => 'force',
                                'recording_in_internal' => 'yes',
                                'recording_out_external' => 'dontcare',
                                'recording_out_internal' => 'never',
                                'recording_ondemand' => 'disabled',
                                'recording_priority' => '10',
                                'ringtimer' => '45',
                                'cid_masquerade' => '1001',
                                'cfringtimer' => '0',
                            ],
                            '2002' => [
                                'cid_masquerade' => '15550001',
                            ],
                        ],
                    ],
                ],
            ], JSON_THROW_ON_ERROR),
            'modulejson/Userman.json' => json_encode([
                'module' => 'userman',
                'configs' => [
                    'usermantables' => [
                        'userman_users' => [
                            ['id' => '10', 'username' => 'jane.doe', 'displayname' => 'Jane', 'email' => 'jane@example.com', 'password' => '$2y$10$abcdefghijklmnopqrstuv', 'default_extension' => '1001'],
                            ['id' => '12', 'username' => 'office.admin', 'displayname' => 'Office', 'email' => 'a@example.com', 'password' => '$2a$10$abcdefghijklmnopqrstuv'],
                            ['id' => '13', 'username' => 'jane.dup', 'displayname' => 'Jane Dup', 'email' => 'jane@example.com', 'password' => '$2y$10$abcdefghijklmnopqrstuv'],
                        ],
                        'userman_users_settings' => [
                            ['uid' => '12', 'key' => 'pbx_admin', 'val' => '1'],
                        ],
                        'userman_groups' => [
                            // Same id as jane.doe's account on purpose: ids are only unique per table.
                            ['id' => '10', 'groupname' => 'Sales', 'users' => ['10']],
                            ['id' => '2', 'groupname' => 'All Users'],
                            ['id' => '3', 'groupname' => 'Office', 'users' => json_encode(['12'])],
                        ],
                        'userman_groups_settings' => [
                            ['gid' => '3', 'key' => 'pbx_admin', 'val' => '1'],
                        ],
                    ],
                ],
            ], JSON_THROW_ON_ERROR),
            'modulejson/Voicemail.json' => json_encode([
                'module' => 'voicemail',
                'configs' => [
                    'mailboxData' => [
                        'default' => [
                            '1001' => ['pwd' => '1111', 'name' => 'Front', 'email' => 'a@example.com'],
                        ],
                    ],
                    'voicemailConf' => [
                        'default' => [
                            '1001' => ['pwd' => '1111', 'name' => 'Front', 'email' => 'a@example.com'],
                        ],
                    ],
                ],
            ], JSON_THROW_ON_ERROR),
            'modulejson/Contactmanager.json' => json_encode([
                'module' => 'contactmanager',
                'configs' => [
                    'groups' => [
                        ['id' => '10', 'name' => 'Internal Staff', 'type' => 'internal'],
                        ['id' => '20', 'name' => 'Vendors', 'type' => 'external'],
                        ['id' => '30', 'name' => 'Jane book', 'type' => 'private', 'owner' => '10'],
                        ['id' => '40', 'name' => 'Orphan book', 'type' => 'private', 'owner' => '99'],
                    ],
                    'data' => [
                        ['id' => '100', 'groupid' => '10', 'displayname' => 'Front staff', 'phone_1_number' => '1001', 'phone_1_type' => 'work', 'phone_2_number' => '15550009999', 'phone_2_type' => 'mobile'],
                        ['id' => '200', 'groupid' => '20', 'displayname' => 'Vendor Co', 'company' => 'Vendor Co', 'title' => 'Buyer', 'email' => 'vendor@example.com', 'image' => 'x', 'xmpp' => 'a@x',
                            'phone_1_number' => '15551110001', 'phone_1_type' => 'work',
                            'phone_2_number' => '15551110002', 'phone_2_type' => 'mobile',
                            'phone_3_number' => '15551110003', 'phone_3_type' => 'home',
                            'phone_4_number' => '15551110004', 'phone_4_type' => 'other',
                            'phone_1_speeddial' => '1',
                        ],
                        ['id' => '201', 'groupid' => '20', 'displayname' => 'Vendor Co', 'phone_1_number' => '15551110001', 'phone_1_type' => 'work'],
                        ['id' => '202', 'groupid' => '20', 'displayname' => 'Desk twin', 'phone_1_number' => '1001', 'phone_1_type' => 'work'],
                        ['id' => '300', 'groupid' => '30', 'fname' => 'Pat', 'lname' => 'Lee', 'phone_1_number' => '15552220001', 'phone_1_type' => 'mobile'],
                        ['id' => '400', 'groupid' => '40', 'displayname' => 'Orphan friend', 'phone_1_number' => '15553330001', 'phone_1_type' => 'work'],
                        ['id' => '101', 'groupid' => '10', 'user' => '10', 'displayname' => 'Jane desk', 'phone_1_number' => '1001', 'phone_1_type' => 'work'],
                        ['id' => '501', 'groupname' => 'Contacts for jane.doe', 'grouptype' => 'private', 'displayname' => 'Neighbor', 'phone_1_number' => '15556660001', 'phone_1_type' => 'mobile'],
                        ['id' => '502', 'groupname' => 'Partners', 'grouptype' => 'external', 'displayname' => 'Partner Co', 'phone_1_number' => '15557770001', 'phone_1_type' => 'work'],
                    ],
                    'favorite' => [
                        ['id' => '1', 'list_name' => 'Jane', 'user' => '10', 'contact_ids' => json_encode(['200'])],
                        ['id' => '10', 'list_name' => 'Desks', 'contact_ids' => json_encode(['101'])],
                    ],
                ],
            ], JSON_THROW_ON_ERROR),
            'modulejson/Fax.json' => json_encode([
                'module' => 'fax',
                'configs' => [
                    'users' => [
                        ['id' => '1', 'user' => '1', 'faxnum' => '100'],
                        ['id' => '2', 'user' => '2', 'faxnum' => '101'],
                    ],
                ],
            ], JSON_THROW_ON_ERROR),
            'modulejson/Queues.json' => json_encode([
                'module' => 'queues',
                'configs' => [
                    'astdb' => ['QPENALTY' => ['500/agents/1001' => '0']],
                    'queues_config' => [['extension' => '500', 'descr' => 'Support']],
                ],
            ], JSON_THROW_ON_ERROR),
            'modulejson/Callforward.json' => json_encode([
                'module' => 'callforward',
                'configs' => [
                    'data' => [
                        '1001' => ['numbers' => ['CF' => '2000', 'CFB' => '2001', 'CFU' => '2002'], 'ringtimer' => '25'],
                        'POLY2002' => ['numbers' => ['CF' => '18005550100']],
                    ],
                ],
            ], JSON_THROW_ON_ERROR),
            'modulejson/Donotdisturb.json' => json_encode([
                'module' => 'donotdisturb',
                'configs' => [
                    'astdb' => ['/DND/1001' => 'YES'],
                ],
            ], JSON_THROW_ON_ERROR),
            'files/tmp/Devices_dump/Devices.sql' => $sql,
        ];

        return $this->ustar($files);
    }

    /**
     * @param array<string, string> $files
     */
    private function ustar(array $files): string
    {
        $out = '';
        foreach ($files as $name => $body) {
            $h = str_repeat("\0", 512);
            $len = strlen($name);
            for ($i = 0; $i < $len && $i < 100; $i++) {
                $h[$i] = $name[$i];
            }
            $h[100] = '0';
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
