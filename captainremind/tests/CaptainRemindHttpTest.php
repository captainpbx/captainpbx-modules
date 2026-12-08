<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainRemind\Tests;

use CaptainPbx\CaptainCore\Asterisk\FakeAmiClient;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\Modules\CaptainRemind\Engine\OutreachEngine;
use CaptainPbx\Modules\CaptainRemind\Service\ReminderRunner;
use CaptainPbx\Tests\Support\ApiTestCase;

final class CaptainRemindHttpTest extends ApiTestCase
{
    private string $csrf = '';
    private string $tenantId = '';
    private string $dataDir = '';
    private string|false $previousDataDir = false;

    protected function setUp(): void
    {
        parent::setUp();
        // Keep speech clips and test recordings out of the real media tree.
        $this->previousDataDir = getenv('CAPTAIN_DATADIR');
        $this->dataDir = sys_get_temp_dir() . '/captainremind-test-' . bin2hex(random_bytes(4));
        putenv('CAPTAIN_DATADIR=' . $this->dataDir);
    }

    protected function tearDown(): void
    {
        putenv($this->previousDataDir === false ? 'CAPTAIN_DATADIR' : 'CAPTAIN_DATADIR=' . $this->previousDataDir);
        if ($this->dataDir !== '' && is_dir($this->dataDir)) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dataDir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($it as $f) {
                $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
            }
            @rmdir($this->dataDir);
        }
        parent::tearDown();
    }

    /** A ready prompt in the library, with a small WAV where Sounds keeps it. */
    private function prompt(string $name): string
    {
        $factory = static::getContainer()->get(\CaptainPbx\CaptainCore\Database\Repository\RecordsFactory::class);
        $id = $factory->tenant('prompts', TenantContext::forTenant($this->tenantId))->insert([
            'name' => $name, 'status' => 'ready', 'source' => 'upload', 'filename' => 'prompt.wav', 'bytes' => 44,
        ]);
        $dir = (new \CaptainPbx\CaptainCore\Media\TenantMediaPaths())->promptsDir($this->tenantId, $id);
        @mkdir($dir, 0750, true);
        file_put_contents($dir . '/prompt.wav', 'RIFF' . str_repeat("\0", 40));

        return $id;
    }

    private function signIn(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) ($login['csrf'] ?? $this->csrfToken());
        $tenant = $this->api('POST', '/api/v1/tenants', ['name' => 'Remind Lab', 'slug' => 'remind-lab'], [], $csrf);
        $this->tenantId = (string) $tenant['tenant']['id'];
        $selected = $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $this->tenantId], [], (string) $tenant['csrf']);
        $this->csrf = (string) $selected['csrf'];
    }

    /**
     * A time zone where it is daytime right now, so calling-hours rules (08:00-21:00 in the
     * recipient's time) allow a call whatever time the suite runs.
     */
    private function daytimeZone(): string
    {
        foreach (['Europe/London', 'Asia/Kolkata', 'Asia/Tokyo', 'Pacific/Auckland', 'America/New_York', 'America/Los_Angeles', 'Pacific/Honolulu', 'Asia/Dubai'] as $zone) {
            $hour = (int) (new \DateTimeImmutable('now', new \DateTimeZone($zone)))->format('G');
            if ($hour >= 10 && $hour <= 18) {
                return $zone;
            }
        }

        return 'UTC';
    }

    /** @param array<string, mixed> $body */
    private function call(string $method, string $path, array $body = []): array
    {
        $res = $this->api($method, $path, $body, [], $this->csrf);
        if (is_array($res) && isset($res['csrf'])) {
            $this->csrf = (string) $res['csrf'];
        }

        return is_array($res) ? $res : [];
    }

    public function testTypesRemindersImportAndAnalytics(): void
    {
        $this->signIn();
        $options = $this->call('GET', '/api/v1/captainremind/options');
        self::assertResponseIsSuccessful();
        self::assertGreaterThanOrEqual(25, count($options['templates']));
        self::assertTrue($options['can']['admin']);
        self::assertSame(1, $options['settings']['daily_cap']);

        $created = $this->call('POST', '/api/v1/captainremind/types', ['template_key' => 'clinic-appointment', 'name' => 'Clinic visit']);
        self::assertResponseStatusCodeSame(201);
        $type = $created['type'];
        self::assertSame('Clinic visit', $type['name']);
        self::assertTrue($type['paused'], 'new types start in testing');
        $type = $this->call('POST', '/api/v1/captainremind/types/' . $type['id'] . '/live', ['live' => true])['type'];
        self::assertFalse($type['paused']);
        self::assertSame('press1', $type['script']['identity']['mode']);
        self::assertSame('attended', $type['outcomes'][0]['key']);
        self::assertTrue($type['outcomes'][0]['success']);

        $this->call('POST', '/api/v1/captainremind/types', ['name' => 'Broken', 'script' => ['message' => 'Hi {nope}'], 'keys' => [['key' => '1', 'label' => 'OK', 'action' => 'result']], 'outcomes' => [['key' => 'ok', 'label' => 'OK']], 'schedule' => [['offset_minutes' => -60]]]);
        self::assertResponseStatusCodeSame(422);

        $due = (new \DateTimeImmutable('+3 days'))->format('Y-m-d') . ' 15:00';
        $reminder = $this->call('POST', '/api/v1/captainremind/reminders', [
            'type_id' => $type['id'],
            'contact_name' => 'Jane Doe',
            'phones' => ['07700 900123'],
            'due_at' => $due,
            'variables' => ['provider' => 'Dr Patel', 'location' => 'Main Street'],
        ]);
        self::assertResponseStatusCodeSame(201);
        self::assertSame('scheduled', $reminder['reminder']['status']);
        self::assertSame('Dr Patel', $reminder['reminder']['provider']);
        self::assertSame(['07700900123'], $reminder['reminder']['phones']);

        $this->call('POST', '/api/v1/captainremind/reminders', ['type_id' => $type['id'], 'contact_name' => '', 'phones' => [], 'due_at' => '']);
        self::assertResponseStatusCodeSame(422);

        $first = $this->call('PUT', '/api/v1/captainremind/reminders/by/crm/A-100', ['type_id' => $type['id'], 'contact_name' => 'Sam Lee', 'phone' => '07700900124', 'due_at' => $due]);
        self::assertResponseStatusCodeSame(201);
        self::assertTrue($first['created']);
        $second = $this->call('PUT', '/api/v1/captainremind/reminders/by/crm/A-100', ['contact_name' => 'Sam Lee-Smith']);
        self::assertResponseIsSuccessful();
        self::assertFalse($second['created']);
        self::assertSame($first['reminder']['id'], $second['reminder']['id']);
        self::assertSame('Sam Lee-Smith', $second['reminder']['contact_name']);

        $dry = $this->call('POST', '/api/v1/captainremind/import', [
            'type_id' => $type['id'],
            'dry_run' => true,
            'mapping' => ['contact_name' => 'Name', 'phones' => 'Mobile', 'due_date' => 'Date', 'due_time' => 'Time', 'external_id' => 'Ref', 'var.provider' => 'Doctor'],
            'rows' => [
                ['Name' => 'Ann', 'Mobile' => '07700900125', 'Date' => substr($due, 0, 10), 'Time' => '10:00', 'Ref' => 'R1', 'Doctor' => 'Dr Khan'],
                ['Name' => '', 'Mobile' => 'x', 'Date' => 'soon', 'Time' => '', 'Ref' => 'R2', 'Doctor' => ''],
            ],
        ]);
        self::assertResponseIsSuccessful();
        self::assertSame(1, $dry['valid']);
        self::assertSame(0, $dry['created']);
        self::assertSame(3, $dry['errors'][0]['row']);

        $list = $this->call('GET', '/api/v1/captainremind/reminders?q=Jane');
        self::assertSame(1, $list['total']);

        $outcome = $this->call('POST', '/api/v1/captainremind/reminders/' . $reminder['reminder']['id'] . '/outcome', ['outcome' => 'attended']);
        self::assertResponseIsSuccessful();
        self::assertTrue($outcome['reminder']['outcome_success']);
        $this->call('POST', '/api/v1/captainremind/reminders/' . $reminder['reminder']['id'] . '/outcome', ['outcome' => 'teleported']);
        self::assertResponseStatusCodeSame(422);

        $overview = $this->call('GET', '/api/v1/captainremind/overview');
        self::assertResponseIsSuccessful();
        self::assertArrayHasKey('counters', $overview);

        $report = $this->call('GET', '/api/v1/captainremind/analytics?from=' . date('Y-m-d') . '&to=' . date('Y-m-d', strtotime('+7 days')));
        self::assertResponseIsSuccessful();
        self::assertSame(2, $report['kpis']['due']);
        self::assertSame(100.0, (float) $report['kpis']['success_rate']);

        $this->call('DELETE', '/api/v1/captainremind/types/' . $type['id']);
        self::assertResponseStatusCodeSame(409);

        $this->call('POST', '/api/v1/asterisk/apply');
        self::assertResponseIsSuccessful();
        $dialplan = (string) file_get_contents('/tmp/captain-asterisk-test/extensions_captain.conf');
        self::assertStringContainsString('[captain-outreach-call]', $dialplan);
        self::assertStringContainsString('[captain-outreach-script]', $dialplan);
        self::assertStringContainsString('[tenant-remind-lab-remind-dest]', $dialplan);
        self::assertStringContainsString('UserEvent(CaptainOutreach,', $dialplan);
        self::assertStringContainsString('Dial(Local/${CAPTAIN_OR_XFER},${CAPTAIN_OR_RING},t)', $dialplan);
        self::assertStringNotContainsString('${CAPTAIN_OR_RING},tT)', $dialplan);
        self::assertStringContainsString("Dial(Local/\${CAPTAIN_OR_XFER},\${CAPTAIN_OR_RING},t)\n same => n(xferhang),Set(GOSUB_RESULT=ABORT)", $dialplan);
    }

    public function testTestCallAndKeypadResult(): void
    {
        $this->signIn();
        $type = $this->call('POST', '/api/v1/captainremind/types', ['template_key' => 'salon-booking'])['type'];

        $preview = $this->call('POST', '/api/v1/captainremind/types/preview', ['type_id' => $type['id']]);
        self::assertResponseIsSuccessful();
        self::assertTrue($preview['voice_available']);
        self::assertStringContainsString('Alex', $preview['clips'][0]['text']);

        $started = $this->call('POST', '/api/v1/captainremind/types/test-call', ['type_id' => $type['id'], 'number' => '1001', 'dial_kind' => 'extension']);
        self::assertResponseIsSuccessful();
        self::assertTrue($started['started']);
        $ami = static::getContainer()->get(FakeAmiClient::class);
        $orig = end($ami->dialplanOriginates);
        self::assertSame('Local/remind@captain-outreach-call/n', $orig['channel']);
        self::assertSame('tenant-remind-lab-extensions', $orig['variables']['__CAPTAIN_OR_DIALCTX']);
        self::assertSame('0', $orig['variables']['__CAPTAIN_OR_AMD']);
        self::assertSame('result:confirmed', $orig['variables']['__CAPTAIN_OR_K1']);
        self::assertStringStartsWith('confirm:cancelled', $orig['variables']['__CAPTAIN_OR_K2']);

        $engine = static::getContainer()->get(OutreachEngine::class);
        $ctx = TenantContext::forTenant($this->tenantId);
        $attempt = (string) $started['attempt_id'];
        $engine->onEvent($ctx, 'answered', ['attempt_id' => $attempt, 'amd' => 'human', 'linkedid' => '1700000000.1']);
        $engine->onEvent($ctx, 'result', ['attempt_id' => $attempt, 'result' => 'confirmed', 'keys' => '1']);
        $engine->onEvent($ctx, 'hangup', ['attempt_id' => $attempt, 'result' => 'confirmed', 'keys' => '1']);
        $status = $this->call('GET', '/api/v1/captainremind/types/test-call/' . $attempt);
        self::assertSame('done', $status['state']);
        self::assertSame('confirmed', $status['result']);
        self::assertTrue($status['answered']);
    }

    public function testTransferKeyDialsThePickedExtension(): void
    {
        $this->signIn();
        $ext = $this->call('POST', '/api/v1/extensions', ['number' => '1001', 'display_name' => 'Agent']);
        self::assertResponseIsSuccessful();
        $extId = (string) ($ext['extension']['id'] ?? '');
        $type = $this->call('POST', '/api/v1/captainremind/types', [
            'template_key' => 'blank',
            'name' => 'Connect after one',
            'script' => ['message' => 'Press one to speak to someone.'],
            'keys' => [[
                'key' => '1',
                'label' => 'Agent',
                'prompt' => 'Press 1.',
                'action' => 'transfer',
                'response' => 'acknowledged',
                'reply' => 'Connecting you now.',
                'dest' => ['type' => 'extension', 'id' => $extId],
            ]],
        ])['type'];
        $this->call('POST', '/api/v1/captainremind/types/test-call', ['type_id' => $type['id'], 'number' => '1009', 'dial_kind' => 'extension']);
        self::assertResponseIsSuccessful();
        $vars = end(static::getContainer()->get(FakeAmiClient::class)->dialplanOriginates)['variables'];
        self::assertSame('0', $vars['__CAPTAIN_OR_AMD']);
        self::assertStringStartsWith('transfer:acknowledged:', (string) $vars['__CAPTAIN_OR_K1']);
        self::assertSame('1001@tenant-remind-lab-extensions', $vars['__CAPTAIN_OR_X1']);
        self::assertSame('1', $vars['__CAPTAIN_NO_GREET']);
    }

    public function testDueReminderIsCalledAndRetriedThenAnswered(): void
    {
        $this->signIn();
        $type = $this->call('POST', '/api/v1/captainremind/types', [
            'template_key' => 'salon-booking',
            'rules' => ['window_days' => [1, 2, 3, 4, 5, 6, 7], 'window_start' => '00:00', 'window_end' => '23:59', 'retries' => 1, 'retry_minutes' => 5],
            'paused' => false,
        ])['type'];
        $tz = $this->daytimeZone();
        $this->call('PUT', '/api/v1/captainremind/settings', ['window_days' => [1, 2, 3, 4, 5, 6, 7], 'window_start' => '00:00', 'window_end' => '23:59', 'timezone' => $tz]);
        // Due in 30 minutes: both planned calls are already late, so one call is made now.
        $reminder = $this->call('POST', '/api/v1/captainremind/reminders', [
            'type_id' => $type['id'],
            'contact_name' => 'Pat Kim',
            'phones' => ['07700900200'],
            'timezone' => $tz,
            'due_at' => gmdate('Y-m-d H:i', time() + 1800) . 'Z',
        ])['reminder'];
        self::assertSame('scheduled', $reminder['status']);

        $runner = static::getContainer()->get(ReminderRunner::class);
        $ctx = TenantContext::forTenant($this->tenantId);
        $tick = $runner->tick($ctx, true);
        self::assertSame(1, $tick['queued']);
        self::assertSame(1, $tick['dialed']);

        $ami = static::getContainer()->get(FakeAmiClient::class);
        $orig = end($ami->dialplanOriginates);
        self::assertSame('07700900200', $orig['variables']['__CAPTAIN_OR_NUMBER']);
        self::assertSame('tenant-remind-lab-outbound', $orig['variables']['__CAPTAIN_OR_DIALCTX']);
        $attempt = (string) $orig['variables']['__CAPTAIN_OR_ATTEMPT'];

        $engine = static::getContainer()->get(OutreachEngine::class);
        $engine->onEvent($ctx, 'dial', ['attempt_id' => $attempt, 'dial_status' => 'NOANSWER']);
        $after = $this->call('GET', '/api/v1/captainremind/reminders/' . $reminder['id'])['reminder'];
        self::assertSame('scheduled', $after['status']);
        self::assertSame(1, $after['calls']);

        $detail = $this->call('GET', '/api/v1/captainremind/reminders/' . $reminder['id'])['reminder'];
        $kinds = array_column($detail['timeline'], 'kind');
        self::assertContains('call', $kinds);
        self::assertContains('planned', $kinds);

        // Bring the retry forward, then answer it: pressing 2 twice cancels and raises it on the worklist.
        $factory = static::getContainer()->get(\CaptainPbx\CaptainCore\Database\Repository\RecordsFactory::class);
        $touches = $factory->tenant('captainremind_touches', $ctx);
        foreach ($touches->where(['reminder_id' => $reminder['id'], 'state' => 'planned']) as $t) {
            $touches->update((string) $t['id'], ['next_try_at' => gmdate('Y-m-d H:i:s', time() - 60)]);
        }
        $tick = $runner->tick($ctx, false);
        self::assertSame(1, $tick['dialed']);
        $retry = (string) end($ami->dialplanOriginates)['variables']['__CAPTAIN_OR_ATTEMPT'];
        self::assertNotSame($attempt, $retry);
        $engine->onEvent($ctx, 'answered', ['attempt_id' => $retry, 'amd' => 'human']);
        $engine->onEvent($ctx, 'result', ['attempt_id' => $retry, 'result' => 'cancelled', 'keys' => '22']);
        $engine->onEvent($ctx, 'hangup', ['attempt_id' => $retry, 'result' => 'cancelled', 'keys' => '22']);

        $done = $this->call('GET', '/api/v1/captainremind/reminders/' . $reminder['id'])['reminder'];
        self::assertSame('cancelled', $done['response']);
        self::assertSame('cancelled', $done['attention']);
        self::assertSame('', $done['next_call_at']);
        $overview = $this->call('GET', '/api/v1/captainremind/overview');
        self::assertSame(1, $overview['counters']['attention']);

        // The cancellation is raised in the alert center for this organization, and cleared when handled.
        $center = static::getContainer()->get(\CaptainPbx\CaptainCore\Notification\NotificationCenter::class);
        $open = array_values(array_filter(
            $factory->system('captaincore_notifications')->where(['dedupe_key' => 'captainremind:cancelled:' . $reminder['id']]),
            static fn (array $n): bool => empty($n['dismissed_at']),
        ));
        self::assertCount(1, $open);
        self::assertSame($this->tenantId, $open[0]['subject_tenant_id']);
        self::assertSame('captainremind', $open[0]['source_module']);
        self::assertNotNull($center);

        $handled = $this->call('POST', '/api/v1/captainremind/reminders/' . $reminder['id'] . '/handled', ['note' => 'Rebooked for Friday']);
        self::assertSame('', $handled['reminder']['attention']);
        $still = array_filter(
            $factory->system('captaincore_notifications')->where(['dedupe_key' => 'captainremind:cancelled:' . $reminder['id']]),
            static fn (array $n): bool => empty($n['dismissed_at']),
        );
        self::assertSame([], array_values($still));
        self::assertStringContainsString('Rebooked for Friday', $handled['reminder']['notes']);
    }

    public function testEachOrganizationHasItsOwnSettingsTypesAndReminders(): void
    {
        $this->signIn();
        $firstTenant = $this->tenantId;
        $this->call('PUT', '/api/v1/captainremind/settings', ['business_name' => 'North Clinic', 'daily_cap' => 2, 'timezone' => 'Europe/London']);
        $typeA = $this->call('POST', '/api/v1/captainremind/types', ['template_key' => 'dental-checkup'])['type'];
        $this->call('POST', '/api/v1/captainremind/reminders', [
            'type_id' => $typeA['id'], 'contact_name' => 'Only North', 'phones' => ['07700900301'],
            'due_at' => (new \DateTimeImmutable('+2 days'))->format('Y-m-d') . ' 11:00',
        ]);
        $this->call('POST', '/api/v1/captainremind/suppressions', ['number' => '07700900999']);

        $second = $this->call('POST', '/api/v1/tenants', ['name' => 'South Garage', 'slug' => 'south-garage']);
        $this->call('POST', '/api/v1/tenants/select', ['tenant_id' => $second['tenant']['id']]);
        $settings = $this->call('GET', '/api/v1/captainremind/settings')['settings'];
        self::assertSame('South Garage', $settings['business_name']);
        self::assertSame(1, $settings['daily_cap']);
        self::assertSame([], $this->call('GET', '/api/v1/captainremind/types')['types']);
        self::assertSame(0, $this->call('GET', '/api/v1/captainremind/reminders')['total']);
        self::assertSame([], $this->call('GET', '/api/v1/captainremind/suppressions')['items']);
        $this->call('GET', '/api/v1/captainremind/types/' . $typeA['id']);
        self::assertResponseStatusCodeSame(404);
        $this->call('POST', '/api/v1/captainremind/reminders', ['type_id' => $typeA['id'], 'contact_name' => 'X', 'phones' => ['07700900302'], 'due_at' => '2030-01-01 10:00']);
        self::assertResponseStatusCodeSame(422);

        $this->call('POST', '/api/v1/tenants/select', ['tenant_id' => $firstTenant]);
        self::assertSame('North Clinic', $this->call('GET', '/api/v1/captainremind/settings')['settings']['business_name']);
        self::assertSame(1, $this->call('GET', '/api/v1/captainremind/reminders')['total']);
    }

    public function testTestingFlowReadinessCallRecordAndGoLive(): void
    {
        $this->signIn();
        $type = $this->call('POST', '/api/v1/captainremind/types', ['template_key' => 'salon-booking'])['type'];
        self::assertTrue($type['paused']);

        // Reminders added while testing are kept but not called.
        $reminder = $this->call('POST', '/api/v1/captainremind/reminders', [
            'type_id' => $type['id'], 'contact_name' => 'Kim Test', 'phones' => ['07700900401'],
            'due_at' => (new \DateTimeImmutable('+3 days'))->format('Y-m-d') . ' 15:00',
        ])['reminder'];
        self::assertSame('', $reminder['next_call_at']);

        $ready = $this->call('GET', '/api/v1/captainremind/types/' . $type['id'] . '/readiness');
        self::assertResponseIsSuccessful();
        $checks = array_column($ready['checks'], 'status', 'key');
        self::assertSame('ok', $checks['audio']);
        self::assertSame('error', $checks['outbound_route'], 'no outbound route in a fresh organization');
        self::assertSame('warning', $checks['test_call']);
        self::assertFalse($ready['ready']);
        self::assertFalse($ready['live']);

        $started = $this->call('POST', '/api/v1/captainremind/types/test-call', ['type_id' => $type['id'], 'number' => '1001', 'dial_kind' => 'extension']);
        $attempt = (string) $started['attempt_id'];
        $ctx = TenantContext::forTenant($this->tenantId);
        $engine = static::getContainer()->get(OutreachEngine::class);
        $engine->onEvent($ctx, 'answered', ['attempt_id' => $attempt, 'amd' => 'human', 'linkedid' => 'CaptainPBX-1700000001.0']);
        $engine->onEvent($ctx, 'hangup', ['attempt_id' => $attempt, 'result' => 'confirmed', 'keys' => '1']);
        // The call record written by CDR ingest for the same linkedid.
        $factory = static::getContainer()->get(\CaptainPbx\CaptainCore\Database\Repository\RecordsFactory::class);
        $factory->tenant('cdr_records', $ctx)->insert([
            'uniqueid' => 'CaptainPBX-1700000001.0', 'linkedid' => 'CaptainPBX-1700000001.0', 'source' => 'remind', 'destination' => '1001',
            'start_at' => gmdate('Y-m-d H:i:s'), 'answer_at' => gmdate('Y-m-d H:i:s'), 'end_at' => gmdate('Y-m-d H:i:s'),
            'duration' => 9, 'billsec' => 8, 'ringsec' => 1, 'disposition' => 'ANSWERED', 'direction' => 'internal',
        ]);
        $status = $this->call('GET', '/api/v1/captainremind/types/test-call/' . $attempt);
        self::assertSame('done', $status['state']);
        self::assertSame('1', $status['keys']);
        self::assertSame('remind', $status['cdr']['source']);
        self::assertTrue($status['cdr']['closed']);

        $ready = $this->call('GET', '/api/v1/captainremind/types/' . $type['id'] . '/readiness');
        self::assertSame('ok', array_column($ready['checks'], 'status', 'key')['test_call']);
        self::assertSame('confirmed', $ready['last_test']['result']);

        $live = $this->call('POST', '/api/v1/captainremind/types/' . $type['id'] . '/live', ['live' => true]);
        self::assertFalse($live['type']['paused']);
        $after = $this->call('GET', '/api/v1/captainremind/reminders/' . $reminder['id'])['reminder'];
        self::assertNotSame('', $after['next_call_at'], 'going live plans the waiting reminders');
    }

    public function testCallingRulesOptOutInternationalAndVoiceAlert(): void
    {
        $this->signIn();
        $type = $this->call('POST', '/api/v1/captainremind/types', [
            'template_key' => 'salon-booking', 'paused' => false,
            'rules' => ['window_days' => [1, 2, 3, 4, 5, 6, 7], 'window_start' => '00:00', 'window_end' => '23:59'],
        ])['type'];
        $tz = $this->daytimeZone();
        $this->call('PUT', '/api/v1/captainremind/settings', ['window_days' => [1, 2, 3, 4, 5, 6, 7], 'window_start' => '00:00', 'window_end' => '23:59', 'timezone' => $tz, 'home_country_code' => '44']);

        // Opt-out list blocks even test calls.
        $this->call('POST', '/api/v1/captainremind/suppressions', ['number' => '07700900500']);
        $this->call('POST', '/api/v1/captainremind/types/test-call', ['type_id' => $type['id'], 'number' => '07700 900500', 'dial_kind' => 'pstn']);
        self::assertResponseStatusCodeSame(422);

        $due = gmdate('Y-m-d H:i', time() + 1800) . 'Z';
        $foreign = $this->call('POST', '/api/v1/captainremind/reminders', ['type_id' => $type['id'], 'contact_name' => 'Abroad', 'phones' => ['+33612345678'], 'timezone' => $tz, 'due_at' => $due])['reminder'];
        $runner = static::getContainer()->get(ReminderRunner::class);
        $ctx = TenantContext::forTenant($this->tenantId);
        $runner->tick($ctx, false);
        $foreign = $this->call('GET', '/api/v1/captainremind/reminders/' . $foreign['id'])['reminder'];
        self::assertSame('check_number', $foreign['attention'], 'international numbers are refused unless allowed');

        // No voice: the reminder waits, and one alert is raised for the organization.
        $speech = static::getContainer()->get(\CaptainPbx\CaptainCore\Media\FakeSpeechSynthesizer::class);
        $speech->up = false;
        $local = $this->call('POST', '/api/v1/captainremind/reminders', ['type_id' => $type['id'], 'contact_name' => 'Local', 'phones' => ['07700900600'], 'timezone' => $tz, 'due_at' => $due])['reminder'];
        $runner->tick($ctx, false);
        $local = $this->call('GET', '/api/v1/captainremind/reminders/' . $local['id'])['reminder'];
        self::assertSame('voice_not_ready', $local['attention']);
        $factory = static::getContainer()->get(\CaptainPbx\CaptainCore\Database\Repository\RecordsFactory::class);
        $alerts = $factory->system('captaincore_notifications')->where(['dedupe_key' => 'captainremind:voice:' . $this->tenantId]);
        self::assertCount(1, $alerts);
        self::assertSame($this->tenantId, $alerts[0]['subject_tenant_id']);
        $speech->up = true;
    }

    public function testRecordingsReplaceCaptainAiPerPart(): void
    {
        $this->signIn();
        $speech = static::getContainer()->get(\CaptainPbx\CaptainCore\Media\FakeSpeechSynthesizer::class);
        $speech->up = false;
        try {
            $type = $this->call('POST', '/api/v1/captainremind/types', ['template_key' => 'dental-checkup'])['type'];
            // Without Captain AI, text-only parts cannot be played.
            $audio = array_column($this->call('GET', '/api/v1/captainremind/types/' . $type['id'] . '/readiness')['checks'], null, 'key')['audio'];
            self::assertSame('error', $audio['status']);
            self::assertStringContainsString('message', $audio['detail']);
            self::assertStringContainsString('second press for key 2', $audio['detail']);

            $intro = $this->prompt('Dental message');
            $again = $this->prompt('Dental press 2 again');
            $thanks = $this->prompt('Dental thank you');
            $keys = array_map(static function (array $k) use ($again, $thanks): array {
                if ($k['key'] === '1') {
                    $k['reply_prompt_id'] = $thanks;
                }
                if ($k['key'] === '2') {
                    $k['confirm_prompt_id'] = $again;
                }

                return $k;
            }, $type['keys']);
            $type = $this->call('PATCH', '/api/v1/captainremind/types/' . $type['id'], [
                'script' => ['message_prompt_id' => $intro, 'say_due_after' => true],
                'keys' => $keys,
            ])['type'];
            self::assertTrue($type['script']['say_due_after']);

            // Required parts are covered; replies still without audio are only a warning.
            $audio = array_column($this->call('GET', '/api/v1/captainremind/types/' . $type['id'] . '/readiness')['checks'], null, 'key')['audio'];
            self::assertSame('warning', $audio['status']);
            self::assertStringContainsString('reply after key 3', $audio['detail']);

            $preview = $this->call('POST', '/api/v1/captainremind/types/preview', ['type_id' => $type['id']]);
            self::assertSame('recording', $preview['clips'][0]['kind']);
            self::assertSame('/api/v1/prompts/' . $intro . '/stream', $preview['clips'][0]['url']);
            self::assertSame('system', $preview['clips'][1]['kind']);
            self::assertSame('reply_1', $preview['clips'][2]['part']);

            $this->call('POST', '/api/v1/captainremind/types/test-call', ['type_id' => $type['id'], 'number' => '1001', 'dial_kind' => 'extension']);
            self::assertResponseIsSuccessful();
            $vars = end(static::getContainer()->get(FakeAmiClient::class)->dialplanOriginates)['variables'];
            self::assertStringContainsString('/prompts/' . $intro . '/prompt', $vars['__CAPTAIN_OR_ASK']);
            self::assertStringContainsString('digits/mon-', $vars['__CAPTAIN_OR_ASK']);
            self::assertStringContainsString('/prompts/' . $thanks . '/prompt', $vars['__CAPTAIN_OR_R1']);
            self::assertStringContainsString('/prompts/' . $again . '/prompt', $vars['__CAPTAIN_OR_C2']);
            self::assertSame('', $vars['__CAPTAIN_OR_R3'], 'text-only reply without Captain AI stays silent');
        } finally {
            $speech->up = true;
        }
    }

    public function testTemplateKeysCanBeChangedAddedAndRemoved(): void
    {
        $this->signIn();
        $type = $this->call('POST', '/api/v1/captainremind/types', ['template_key' => 'blank'])['type'];
        self::assertSame(['1', '9'], array_column($type['keys'], 'key'));

        $keys = $type['keys'];
        $keys[0]['key'] = '5';
        $keys[0]['prompt'] = 'To confirm, press 5.';
        $keys[] = ['key' => '2', 'label' => 'Cannot come', 'prompt' => 'If you cannot come, press 2.', 'action' => 'worklist', 'reply' => 'We will call you back.', 'attention' => 'change_requested'];
        $keys = array_values(array_filter($keys, static fn (array $k): bool => $k['key'] !== '9'));
        $type = $this->call('PATCH', '/api/v1/captainremind/types/' . $type['id'], ['keys' => $keys])['type'];
        self::assertResponseIsSuccessful();
        self::assertSame(['5', '2'], array_column($type['keys'], 'key'));
        self::assertSame('cannot_come', $type['keys'][1]['response'], 'response code comes from the label when left empty');

        $this->call('POST', '/api/v1/captainremind/types/test-call', ['type_id' => $type['id'], 'number' => '1001', 'dial_kind' => 'extension']);
        $vars = end(static::getContainer()->get(FakeAmiClient::class)->dialplanOriginates)['variables'];
        self::assertSame('result:confirmed', $vars['__CAPTAIN_OR_K5']);
        self::assertSame('result:cannot_come', $vars['__CAPTAIN_OR_K2']);
        self::assertArrayNotHasKey('__CAPTAIN_OR_K1', $vars);
        self::assertArrayNotHasKey('__CAPTAIN_OR_K9', $vars);

        // Two keys on the same digit are refused.
        $keys[1]['key'] = '5';
        $this->call('PATCH', '/api/v1/captainremind/types/' . $type['id'], ['keys' => $keys]);
        self::assertResponseStatusCodeSame(422);
    }

    public function testViewOnlyAdministratorCanReadButNotChangeAnything(): void
    {
        $this->signIn();
        $type = $this->call('POST', '/api/v1/captainremind/types', ['template_key' => 'salon-booking'])['type'];
        $reminder = $this->call('POST', '/api/v1/captainremind/reminders', [
            'type_id' => $type['id'], 'contact_name' => 'Read Only', 'phones' => ['07700900700'],
            'due_at' => (new \DateTimeImmutable('+2 days'))->format('Y-m-d') . ' 11:00',
        ])['reminder'];

        static::getContainer()->get(\CaptainPbx\Modules\Auth\Service\AuthService::class)
            ->createPlatformAdmin('viewer', null, 'viewer-password-123', true);
        $login = $this->login('viewer', 'viewer-password-123');
        $this->csrf = (string) ($login['csrf'] ?? $this->csrfToken());
        $this->call('POST', '/api/v1/tenants/select', ['tenant_id' => $this->tenantId]);
        self::assertResponseIsSuccessful();

        // Reading works and the screen is told nothing may be changed.
        $options = $this->call('GET', '/api/v1/captainremind/options');
        self::assertSame(['write' => false, 'worklist' => false, 'admin' => false, 'record' => false], $options['can']);
        $this->call('GET', '/api/v1/captainremind/types/' . $type['id']);
        self::assertResponseIsSuccessful();
        $this->call('GET', '/api/v1/captainremind/analytics');
        self::assertResponseIsSuccessful();

        $writes = [
            ['POST', '/api/v1/captainremind/types', ['template_key' => 'blank']],
            ['PATCH', '/api/v1/captainremind/types/' . $type['id'], ['name' => 'Changed']],
            ['DELETE', '/api/v1/captainremind/types/' . $type['id'], []],
            ['POST', '/api/v1/captainremind/types/' . $type['id'] . '/live', ['live' => true]],
            ['POST', '/api/v1/captainremind/types/test-call', ['type_id' => $type['id'], 'number' => '1001']],
            ['POST', '/api/v1/captainremind/types/preview', ['type_id' => $type['id']]],
            ['POST', '/api/v1/captainremind/speak', ['text' => 'Hello']],
            ['PUT', '/api/v1/captainremind/settings', ['daily_cap' => 3]],
            ['POST', '/api/v1/captainremind/reminders', ['type_id' => $type['id'], 'contact_name' => 'X', 'phones' => ['07700900701'], 'due_at' => '2030-01-01 10:00']],
            ['PATCH', '/api/v1/captainremind/reminders/' . $reminder['id'], ['contact_name' => 'Changed']],
            ['DELETE', '/api/v1/captainremind/reminders/' . $reminder['id'], []],
            ['POST', '/api/v1/captainremind/reminders/' . $reminder['id'] . '/outcome', ['outcome' => 'attended']],
            ['POST', '/api/v1/captainremind/reminders/' . $reminder['id'] . '/handled', []],
            ['POST', '/api/v1/captainremind/reminders/' . $reminder['id'] . '/pause', ['paused' => true]],
            ['POST', '/api/v1/captainremind/import', ['type_id' => $type['id'], 'rows' => [], 'mapping' => []]],
            ['POST', '/api/v1/captainremind/suppressions', ['number' => '07700900702']],
        ];
        foreach ($writes as [$method, $path, $body]) {
            $this->call($method, $path, $body);
            self::assertResponseStatusCodeSame(403, $method . ' ' . $path);
        }
        // Nothing changed.
        $after = $this->call('GET', '/api/v1/captainremind/reminders/' . $reminder['id'])['reminder'];
        self::assertSame('Read Only', $after['contact_name']);
        self::assertSame('', $after['outcome']);
    }
}
