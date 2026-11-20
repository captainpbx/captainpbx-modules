<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainCode\Tests;

use CaptainPbx\CaptainCore\Asterisk\FakeAmiClient;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Events\AmiEventNormalizer;
use CaptainPbx\CaptainCore\Events\AmiEventRow;
use CaptainPbx\CaptainCore\Events\DomainEvent;
use CaptainPbx\CaptainCore\Module\ModuleManager;
use CaptainPbx\Modules\CaptainCode\Events\CaptainCodeEventConsumer;
use CaptainPbx\Modules\CaptainCode\Service\IncidentService;
use CaptainPbx\Tests\Support\ApiTestCase;

final class CaptainCodeTest extends ApiTestCase
{
    private string $csrf = '';
    private string $tenantId = '';
    private string $slug = 'code-lab';
    private string $dataDir = '';
    private string|false $previousDataDir = false;
    /** @var array<string, string> */
    private array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousDataDir = getenv('CAPTAIN_DATADIR');
        $this->dataDir = sys_get_temp_dir() . '/captaincode-test-' . bin2hex(random_bytes(4));
        putenv('CAPTAIN_DATADIR=' . $this->dataDir);
        $modules = static::getContainer()->get(ModuleManager::class);
        if (!$modules->isEnabled('captaincode')) {
            try {
                $modules->install('captaincode');
            } catch (\Throwable) {
                $modules->enable('captaincode');
            }
        }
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

    public function testCodesValidateReuseExistingTargetsAndReserveTheirNumber(): void
    {
        $this->lab();

        $bad = $this->call('POST', '/api/v1/captaincode/codes', ['name' => '', 'dial_number' => '5', 'targets' => []]);
        self::assertResponseStatusCodeSame(422);
        self::assertArrayHasKey('name', $bad['fields'] ?? $bad['errors'] ?? []);

        $this->call('POST', '/api/v1/captaincode/codes', $this->codePayload(['dial_number' => '1001']));
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('extension 1001', json_encode($this->body()) ?: '');

        $code = $this->call('POST', '/api/v1/captaincode/codes', $this->codePayload())['code'];
        self::assertResponseStatusCodeSame(201);
        self::assertFalse($code['live'], 'New codes start in testing.');
        self::assertCount(4, $code['targets']);
        self::assertSame(['page', 'ringgroup', 'extension', 'phone'], array_column($code['targets'], 'kind'));

        // The emergency number is now taken for every other module.
        $this->call('POST', '/api/v1/paging', ['name' => 'Clash', 'extension' => '5555', 'member_ids' => [$this->ids['e1']]]);
        self::assertFalse($this->client->getResponse()->isSuccessful());
        self::assertStringContainsString('emergency code', json_encode($this->body()) ?: '');
        $this->call('POST', '/api/v1/extensions', ['number' => '5555', 'display_name' => 'Clash']);
        self::assertFalse($this->client->getResponse()->isSuccessful());

        $updated = $this->call('PATCH', '/api/v1/captaincode/codes/' . $code['id'], ['name' => 'Code Blue adult'])['code'];
        self::assertSame('Code Blue adult', $updated['name']);
        $off = $this->call('POST', '/api/v1/captaincode/codes/' . $code['id'] . '/enabled', ['enabled' => false])['code'];
        self::assertFalse($off['enabled']);

        $ready = $this->call('GET', '/api/v1/captaincode/codes/' . $code['id'] . '/readiness');
        self::assertTrue($ready['ready'], json_encode($ready) ?: '');
        self::assertContains('busy_phones', array_column($ready['checks'], 'key'), 'Page group skips busy phones: warn.');
        $live = $this->call('POST', '/api/v1/captaincode/codes/' . $code['id'] . '/live', ['live' => true])['code'];
        self::assertTrue($live['live']);

        // A deleted page group shows as missing and blocks going live again.
        $this->call('DELETE', '/api/v1/paging/' . $this->ids['page']);
        $again = $this->call('GET', '/api/v1/captaincode/codes/' . $code['id'])['code'];
        self::assertTrue($again['targets'][0]['missing']);
        self::assertFalse($this->call('GET', '/api/v1/captaincode/codes/' . $code['id'] . '/readiness')['ready']);

        // Soft delete frees the number.
        $this->call('DELETE', '/api/v1/captaincode/codes/' . $code['id']);
        self::assertResponseIsSuccessful();
        self::assertSame([], $this->call('GET', '/api/v1/captaincode/codes')['codes']);
        $this->call('POST', '/api/v1/extensions', ['number' => '5555', 'display_name' => 'Now free']);
        self::assertResponseStatusCodeSame(201);
    }

    public function testOrganizationsCannotSeeOrUseEachOthersCodesOrTargets(): void
    {
        $this->lab();
        $code = $this->call('POST', '/api/v1/captaincode/codes', $this->codePayload())['code'];
        $firstPage = $this->ids['page'];

        $this->switchTenant('Other Hospital', 'other-hospital');
        $this->call('GET', '/api/v1/captaincode/codes/' . $code['id']);
        self::assertResponseStatusCodeSame(404);
        self::assertSame([], $this->call('GET', '/api/v1/captaincode/codes')['codes']);
        $this->call('POST', '/api/v1/captaincode/codes', [
            'name' => 'Borrowed', 'dial_number' => '5555', 'message_text' => 'Test', 'targets' => [['kind' => 'page', 'target_id' => $firstPage]],
        ]);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('page group does not exist', json_encode($this->body()) ?: '');
        self::assertSame(0, $this->call('GET', '/api/v1/captaincode/incidents')['total']);
    }

    public function testGeneratedDialplanUsesPagingAndRingGroupsAndSkipsTheCallLimit(): void
    {
        $this->lab();
        $this->call('POST', '/api/v1/captaincode/locations', ['number' => '412', 'name' => 'Ward 4 West room 412', 'department' => 'Cardiology']);
        $code = $this->call('POST', '/api/v1/captaincode/codes', $this->codePayload(['ask_location' => 'required', 'ask_confirm' => true, 'allow_mode' => 'list', 'callers' => [['kind' => 'extension', 'ref_id' => $this->ids['e1']]]]))['code'];
        $this->call('POST', '/api/v1/captaincode/codes/' . $code['id'] . '/live', ['live' => true]);
        $dp = $this->apply();

        $s = $this->slug;
        self::assertStringContainsString('include => cc-' . $s . "\n", $dp);
        self::assertLessThan(strpos($dp, 'include => tenant-' . $s . '-features'), strpos($dp, 'include => cc-' . $s . "\n"), 'Emergency numbers are checked first.');
        self::assertStringContainsString('exten => 5555,1,NoOp(Captain Code', $dp);
        self::assertStringContainsString('Set(__CAPTAIN_PRIORITY=emergency)', $dp);
        self::assertStringContainsString('GotoIf($["${CAPTAIN_PRIORITY}" = "emergency"]?priority)', $dp, 'Call limit bypass for emergency calls.');
        self::assertStringContainsString('Gosub(tenant-' . $s . '-guard,s,1)', $dp);
        self::assertStringContainsString('ExecIf($["${CAPTAIN_EXTEN}" = "1001"]?Set(CC_OK=1))', $dp);
        self::assertStringContainsString('Read(CC_KEY,', $dp);
        self::assertStringContainsString('Read(CC_LOC,', $dp);
        self::assertStringContainsString('[cc-' . $s . '-loc]', $dp);
        self::assertStringContainsString('exten => 412,1,Return()', $dp);
        // Journal is written before anything is started.
        $journal = strpos($dp, 'Set(DB(CC/' . $s . '/${CC_UID})=');
        $fire = strpos($dp, 'Gosub(cc-' . $s . '-fire,0,1(');
        self::assertNotFalse($journal);
        self::assertNotFalse($fire);
        self::assertLessThan($fire, $journal);
        // Overhead runs Paging's own dialplan; call-outs run the ring group's / extension's own dialplan.
        self::assertStringContainsString('Originate(Local/o0*${CC_U}*${CC_L}@cc-' . $s . '-run,exten,cc-' . $s . '-say,', $dp);
        self::assertStringContainsString('Page(Local/p0k0*${CC_U}*${CC_L}@cc-' . $s . '-act,qi,60)', $dp);
        self::assertStringContainsString('Goto(tenant-' . $s . '-page,9000,1)', $dp);
        self::assertStringContainsString('Dial(Local/600@tenant-' . $s . '-ringgroups,30,U(cc-' . $s . '-ask^0^c0^${CC_U}^${CC_L}))', $dp);
        self::assertStringContainsString('Dial(Local/1002@tenant-' . $s . '-extensions,', $dp);
        self::assertStringContainsString('Dial(Local/447700900123@tenant-' . $s . '-outbound,', $dp);
        self::assertStringContainsString('UserEvent(CaptainApp,App: captaincode,Stage: activated,Tenant: ' . $this->tenantId, $dp);
        self::assertStringContainsString('DB_EXISTS(CCS/' . $s . '/${CC_U})', $dp, 'Repeats and retries stop on all clear.');
        self::assertStringContainsString('Set(GOSUB_RESULT=ABORT)', $dp);

        // A turned-off code still answers its number (never falls through to something else).
        $this->call('POST', '/api/v1/captaincode/codes/' . $code['id'] . '/enabled', ['enabled' => false]);
        $dp = $this->apply();
        self::assertStringContainsString('Stage: refused,Tenant: ' . $this->tenantId . ',Code: ' . $code['id'] . ',Uid: ${CC_UID},Ext: ${CAPTAIN_EXTEN},Reason: disabled', $dp);

        // Module off: no emergency contexts and no include.
        static::getContainer()->get(ModuleManager::class)->disable('captaincode');
        $dp = $this->apply();
        self::assertStringNotContainsString('cc-' . $s, $dp);
    }

    public function testIncidentLifecycleFromPhoneEventsWithResponsesAndAllClear(): void
    {
        $this->lab();
        $code = $this->call('POST', '/api/v1/captaincode/codes', $this->codePayload())['code'];
        $this->call('POST', '/api/v1/captaincode/codes/' . $code['id'] . '/live', ['live' => true]);
        $this->call('POST', '/api/v1/captaincode/locations', ['number' => '412', 'name' => 'Room 412', 'department' => 'Cardiology']);

        $uid = '1763550000123';
        $this->event('activated', ['Uid' => $uid, 'Code' => $code['id'], 'Ext' => '1001', 'Loc' => '412', 'Method' => 'phone', 'Test' => '0', 'Join' => '']);
        $this->event('activated', ['Uid' => $uid, 'Code' => $code['id'], 'Ext' => '1001', 'Loc' => '412', 'Method' => 'phone', 'Test' => '0', 'Join' => '']);
        $list = $this->call('GET', '/api/v1/captaincode/incidents?status=open');
        self::assertSame(1, $list['total'], 'Same activation twice is one incident.');
        $id = $list['rows'][0]['id'];
        self::assertSame('EC-000001', $list['rows'][0]['number']);
        self::assertSame('Room 412', $list['rows'][0]['location_name']);
        self::assertSame('Cardiology', $list['rows'][0]['department']);

        $this->event('target', ['Uid' => $uid, 'Ref' => 'p0', 'State' => 'started']);
        $this->event('target', ['Uid' => $uid, 'Ref' => 'p0', 'State' => 'ended', 'Cause' => '16']);
        $this->event('target', ['Uid' => $uid, 'Ref' => 'c0', 'State' => 'started']);
        $this->event('target', ['Uid' => $uid, 'Ref' => 'c0', 'State' => 'attempt', 'Status' => 'NOANSWER', 'Try' => '1']);
        $this->event('answered', ['Uid' => $uid, 'Ref' => 'c0', 'Who' => '1002/5555']);
        $this->event('response', ['Uid' => $uid, 'Ref' => 'c0', 'Kind' => 'responding', 'Who' => '1002/5555', 'Rid' => '99887766']);
        $this->event('response', ['Uid' => $uid, 'Ref' => 'c0', 'Kind' => 'responding', 'Who' => '1002/5555', 'Rid' => '99887766']);
        $this->event('target', ['Uid' => $uid, 'Ref' => 'c2', 'State' => 'unanswered']);
        $this->event('announced', ['Uid' => $uid, 'Count' => '1']);
        // A second person calls the same code: a new incident by default (policy "new").
        $this->event('refused', ['Uid' => '1763550000999', 'Code' => $code['id'], 'Ext' => '1002', 'Reason' => 'not_allowed']);

        $d = $this->call('GET', '/api/v1/captaincode/incidents/' . $id);
        self::assertSame('acknowledged', $d['incident']['status']);
        self::assertNotNull($d['incident']['first_response_at']);
        $actions = array_column($d['actions'], null, 'ref');
        self::assertSame('ended', $actions['p0']['status']);
        self::assertSame('responded', $actions['c0']['status']);
        self::assertSame('1002', $actions['c0']['answered_by'], 'The answering phone, not the code number.');
        self::assertSame('unanswered', $actions['c2']['status']);
        self::assertCount(1, $d['responses'], 'The same key press reported twice counts once.');
        self::assertSame('desk_phone', $d['responses'][0]['channel']);
        $types = array_column($d['timeline'], 'type');
        foreach (['activated', 'location_received', 'page_started', 'page_ended', 'call_attempt', 'call_answered', 'response', 'call_unanswered', 'announcement_played'] as $t) {
            self::assertContains($t, $types);
        }

        $ami = static::getContainer()->get(FakeAmiClient::class);
        $closed = $this->call('POST', '/api/v1/captaincode/incidents/' . $id . '/resolve', ['notes' => 'Patient stable']);
        self::assertSame('resolved', $closed['incident']['status']);
        self::assertSame('Patient stable', $closed['incident']['resolution_notes']);
        self::assertIsInt($closed['incident']['duration_seconds']);
        self::assertSame('1', $ami->astDb['CCS/' . $this->slug . '/' . $uid] ?? null, 'Repeats and retries are stopped.');
        $last = end($ami->dialplanOriginates);
        self::assertSame('Local/allclear@cc-' . $this->slug . '-api', $last['channel']);
        self::assertSame($code['id'], $last['variables']['__CC_CODE']);

        $this->call('POST', '/api/v1/captaincode/incidents/' . $id . '/resolve', []);
        self::assertResponseStatusCodeSame(409);
        // An answer after closing is kept but marked late.
        $this->event('response', ['Uid' => $uid, 'Ref' => 'c1', 'Kind' => 'cannot', 'Who' => '1001/5555', 'Rid' => '11223344']);
        $d = $this->call('GET', '/api/v1/captaincode/incidents/' . $id);
        self::assertTrue($d['responses'][1]['late']);
        // Incidents can never be deleted.
        $this->client->request('DELETE', '/api/v1/captaincode/incidents/' . $id, [], [], ['HTTP_X_CSRF_TOKEN' => $this->csrf]);
        self::assertContains($this->client->getResponse()->getStatusCode(), [404, 405], (string) $this->client->getResponse()->getContent());
        self::assertSame(1, $this->call('GET', '/api/v1/captaincode/incidents?status=resolved')['total']);
    }

    public function testWebActivationPortalAnswersAndDuplicatePolicy(): void
    {
        $this->lab();
        $code = $this->call('POST', '/api/v1/captaincode/codes', $this->codePayload(['duplicate_policy' => 'join_rebroadcast', 'ask_location' => 'required']))['code'];

        // Not live and no test phone: refuse instead of alerting real people.
        $this->call('POST', '/api/v1/captaincode/incidents', ['code_id' => $code['id'], 'location' => '412']);
        self::assertResponseStatusCodeSame(422);
        $this->call('POST', '/api/v1/captaincode/codes/' . $code['id'] . '/live', ['live' => true]);
        $this->call('POST', '/api/v1/captaincode/incidents', ['code_id' => $code['id']]);
        self::assertResponseStatusCodeSame(422, 'Location required.');

        $made = $this->call('POST', '/api/v1/captaincode/incidents', ['code_id' => $code['id'], 'location' => '412']);
        self::assertResponseStatusCodeSame(201);
        self::assertSame('web', $made['incident']['trigger_method']);
        self::assertSame('admin', $made['incident']['trigger_user']);
        $orig = end(static::getContainer()->get(FakeAmiClient::class)->dialplanOriginates);
        self::assertSame('Local/web@cc-' . $this->slug . '-api', $orig['channel']);
        self::assertSame('412', $orig['variables']['__CC_LOC']);
        $uid = $orig['variables']['__CC_UID'];
        $this->event('activated', ['Uid' => $uid, 'Code' => $code['id'], 'Loc' => '412', 'Method' => 'web', 'User' => 'admin', 'Test' => '0', 'Join' => '']);
        self::assertSame(1, $this->call('GET', '/api/v1/captaincode/incidents?status=open')['total']);

        // Same code dialed again while active joins the incident (policy join_rebroadcast).
        $this->event('activated', ['Uid' => '1763551111222', 'Code' => $code['id'], 'Ext' => '1002', 'Loc' => '412', 'Method' => 'phone', 'Test' => '0', 'Join' => $uid]);
        $rows = $this->call('GET', '/api/v1/captaincode/incidents?status=open')['rows'];
        self::assertCount(1, $rows);
        self::assertSame(1, $rows[0]['repeat_activations']);

        $id = $made['incident']['id'];
        $r = $this->call('POST', '/api/v1/captaincode/incidents/' . $id . '/responses', ['kind' => 'responding']);
        self::assertSame('admin_portal', $r['responses'][0]['channel']);
        $this->call('POST', '/api/v1/captaincode/incidents/' . $id . '/notes', ['note' => 'Team on the way']);
        $this->call('POST', '/api/v1/captaincode/incidents/' . $id . '/location', ['location' => '7']);
        self::assertSame('7', $this->call('GET', '/api/v1/captaincode/incidents/' . $id)['incident']['location_number']);
        $this->call('POST', '/api/v1/captaincode/incidents/' . $id . '/repeat');
        self::assertResponseIsSuccessful();
        self::assertSame('Local/repeat@cc-' . $this->slug . '-api', end(static::getContainer()->get(FakeAmiClient::class)->dialplanOriginates)['channel']);

        $active = $this->call('GET', '/api/v1/captaincode/incidents/active')['incidents'];
        self::assertCount(1, $active);
        $fa = $this->call('POST', '/api/v1/captaincode/incidents/' . $id . '/false-alarm', ['notes' => 'Pressed by mistake']);
        self::assertSame('false_alarm', $fa['incident']['status']);
        self::assertSame([], $this->call('GET', '/api/v1/captaincode/incidents/active')['incidents']);
    }

    public function testPortalPeopleListsAlertOnlyWhileNeededAndControlWhoManages(): void
    {
        $this->lab();
        $code = $this->call('POST', '/api/v1/captaincode/codes', $this->codePayload([
            'allow_mode' => 'list',
            'people' => [
                ['role' => 'caller', 'kind' => 'extension', 'ref_id' => $this->ids['e1']],
                ['role' => 'manager', 'kind' => 'extension', 'ref_id' => $this->ids['e1']],
            ],
            'targets' => [['kind' => 'extension', 'target_id' => $this->ids['e2']]],
        ]))['code'];
        self::assertSame(['caller', 'manager'], array_column($code['people'], 'role'));
        $this->call('POST', '/api/v1/captaincode/codes/' . $code['id'] . '/live', ['live' => true]);

        $ctx = TenantContext::forTenant($this->tenantId);
        $factory = static::getContainer()->get(RecordsFactory::class);
        $userOf = fn (string $ext): string => (string) $factory->tenant('users_user_extensions', $ctx)->where(['extension_id' => $ext])[0]['user_id'];
        $nurse = $userOf($this->ids['e1']);   // may call, manages
        $doctor = $userOf($this->ids['e2']);  // alerted by the call-out
        $svc = static::getContainer()->get(IncidentService::class);

        self::assertSame([$code['id']], array_column($svc->portalState($ctx, $nurse, false)['can_call'], 'id'));
        self::assertSame([], $svc->portalState($ctx, $doctor, false)['can_call'], 'Not on the caller list.');

        $bus = static::getContainer()->get(\CaptainPbx\CaptainCore\Presence\MemoryPresenceBus::class);
        $before = count($bus->publishedFor($this->tenantId));
        $this->event('activated', ['Uid' => '1763554000001', 'Code' => $code['id'], 'Ext' => '1001', 'Loc' => '', 'Method' => 'phone', 'Test' => '0', 'Join' => '']);
        $signals = array_values(array_filter(array_slice($bus->publishedFor($this->tenantId), $before), static fn (array $m): bool => ($m['topic'] ?? '') === 'user.signal'));
        self::assertNotEmpty($signals);
        self::assertEqualsCanonicalizing([$nurse, $doctor], $signals[0]['user_ids'], 'Alerted people and managers are signalled; nothing else is sent.');
        self::assertSame('captaincode.changed', $signals[0]['signal']);

        $doc = $svc->portalState($ctx, $doctor, false)['incidents'];
        self::assertCount(1, $doc);
        self::assertTrue($doc[0]['my']['alarm']);
        self::assertFalse($doc[0]['my']['manager']);
        $this->expectAccessDenied(fn () => $svc->assertPortalAccess($ctx, $doc[0]['id'], $doctor, false, false));

        // Answering stops the alarm for that person; the manager is no longer alarmed once acknowledged.
        $svc->respondFromWeb($ctx, $doc[0]['id'], 'responding', 'user_portal', 'doctor', $doctor);
        $doc = $svc->portalState($ctx, $doctor, false)['incidents'];
        self::assertFalse($doc[0]['my']['alarm']);
        self::assertSame('responding', $doc[0]['my']['answer']['kind']);
        self::assertSame(1, $doc[0]['counts']['responding']);
        $svc->respondFromWeb($ctx, $doc[0]['id'], 'responding', 'user_portal', 'doctor', $doctor);
        self::assertSame(1, $svc->portalState($ctx, $doctor, false)['incidents'][0]['counts']['responding'], 'One person counts once.');
        $mgr = $svc->portalState($ctx, $nurse, false)['incidents'];
        self::assertTrue($mgr[0]['my']['manager']);
        self::assertFalse($mgr[0]['my']['alarm']);

        // The manager closes it; closed incidents disappear from everyone's portal.
        $svc->assertPortalAccess($ctx, $mgr[0]['id'], $nurse, false, false);
        $svc->close($ctx, $mgr[0]['id'], 'resolved', '', 'nurse');
        self::assertSame([], $svc->portalState($ctx, $doctor, false)['incidents']);
        self::assertSame([], $svc->portalState($ctx, $nurse, false)['incidents']);
    }

    private function expectAccessDenied(callable $fn): void
    {
        try {
            $fn();
            self::fail('Expected access to be refused.');
        } catch (\CaptainPbx\CaptainCore\Security\AccessDeniedException) {
            self::assertTrue(true);
        }
    }

    public function testViewOnlyAdministratorCannotChangeOrCallCodes(): void
    {
        $this->lab();
        $code = $this->call('POST', '/api/v1/captaincode/codes', $this->codePayload())['code'];
        static::getContainer()->get(\CaptainPbx\Modules\Auth\Service\AuthService::class)->createPlatformAdmin('viewer', null, 'viewer-password-123', true);
        $login = $this->login('viewer', 'viewer-password-123');
        $this->csrf = (string) ($login['csrf'] ?? $this->csrfToken());
        $this->call('POST', '/api/v1/tenants/select', ['tenant_id' => $this->tenantId]);

        $options = $this->call('GET', '/api/v1/captaincode/options');
        self::assertSame(['write' => false, 'respond' => false, 'activate' => false, 'record' => false], $options['can']);
        foreach ([
            ['POST', '/api/v1/captaincode/codes', $this->codePayload(['dial_number' => '5556'])],
            ['PATCH', '/api/v1/captaincode/codes/' . $code['id'], ['name' => 'X']],
            ['DELETE', '/api/v1/captaincode/codes/' . $code['id'], []],
            ['POST', '/api/v1/captaincode/incidents', ['code_id' => $code['id']]],
            ['PUT', '/api/v1/captaincode/settings', ['organization_name' => 'X']],
            ['POST', '/api/v1/captaincode/locations', ['number' => '1', 'name' => 'X']],
        ] as [$m, $u, $b]) {
            $this->call($m, $u, $b);
            self::assertResponseStatusCodeSame(403, $m . ' ' . $u);
        }
        $this->call('GET', '/api/v1/captaincode/reports/summary');
        self::assertResponseIsSuccessful();
    }

    public function testJournalReplayRecordsWhatTheEventServiceMissed(): void
    {
        $this->lab();
        $code = $this->call('POST', '/api/v1/captaincode/codes', $this->codePayload())['code'];
        $ami = static::getContainer()->get(FakeAmiClient::class);
        $old = time() - 120;
        $ami->astDb['CC/' . $this->slug . '/1763552222333'] = $code['id'] . '|1001||' . $old . '|phone|0|';
        $ami->astDb['CCR/' . $this->slug . '/55554444'] = '1763552222333|c1|responding|1002/5555|' . $old;
        $ami->astDb['CC/' . $this->slug . '/1763559999999'] = $code['id'] . '|1001||' . time() . '|phone|0|';

        $r = static::getContainer()->get(IncidentService::class)->replayJournal(TenantContext::forTenant($this->tenantId));
        self::assertSame(['activations' => 1, 'responses' => 1], $r, 'Fresh entries are left to the event path.');
        $rows = $this->call('GET', '/api/v1/captaincode/incidents')['rows'];
        self::assertCount(1, $rows);
        self::assertTrue($rows[0]['recorded_late']);
        self::assertSame(gmdate('Y-m-d H:i:s', $old), $rows[0]['activated_at'], 'The time the code was really called.');
        self::assertArrayNotHasKey('CC/' . $this->slug . '/1763552222333', $ami->astDb);
        self::assertArrayHasKey('CC/' . $this->slug . '/1763559999999', $ami->astDb);
        self::assertCount(1, $this->call('GET', '/api/v1/captaincode/incidents/' . $rows[0]['id'])['responses']);
    }

    public function testReportsFiltersExportsAndCodeSnapshot(): void
    {
        $this->lab();
        $blue = $this->call('POST', '/api/v1/captaincode/codes', $this->codePayload(['name' => 'Code Blue']))['code'];
        $red = $this->call('POST', '/api/v1/captaincode/codes', $this->codePayload(['name' => 'Code Red', 'dial_number' => '5560', 'color' => 'red']))['code'];
        $this->event('activated', ['Uid' => '1763553000001', 'Code' => $blue['id'], 'Ext' => '1001', 'Loc' => '', 'Method' => 'phone', 'Test' => '0', 'Join' => '']);
        $this->event('activated', ['Uid' => '1763553000002', 'Code' => $blue['id'], 'Ext' => '1002', 'Loc' => '', 'Method' => 'phone', 'Test' => '0', 'Join' => '']);
        $this->event('activated', ['Uid' => '1763553000003', 'Code' => $red['id'], 'Ext' => '1001', 'Loc' => '', 'Method' => 'phone', 'Test' => '0', 'Join' => '']);
        $this->event('activated', ['Uid' => '1763553000004', 'Code' => $red['id'], 'Ext' => '1001', 'Loc' => '', 'Method' => 'phone', 'Test' => '1', 'Join' => '']);
        $first = $this->call('GET', '/api/v1/captaincode/incidents?code_id=' . $blue['id'])['rows'][0];
        $this->call('POST', '/api/v1/captaincode/incidents/' . $first['id'] . '/resolve', []);

        // Renaming the code later does not change history.
        $this->call('PATCH', '/api/v1/captaincode/codes/' . $blue['id'], ['name' => 'Medical emergency']);
        self::assertSame('Code Blue', $this->call('GET', '/api/v1/captaincode/incidents/' . $first['id'])['incident']['code']['name']);

        $s = $this->call('GET', '/api/v1/captaincode/reports/summary');
        self::assertSame(3, $s['totals']['incidents'], 'Tests are left out unless asked for.');
        self::assertSame(1, $s['totals']['resolved']);
        self::assertSame(2, $s['totals']['open']);
        self::assertNull($s['totals']['avg_first_response_seconds'], 'No response data: no response figure.');
        self::assertSame(['Code Blue', 'Code Red'], array_column($s['by_code'], 'name'));
        $ranged = $this->call('GET', '/api/v1/captaincode/reports/summary?from=' . gmdate('Y-m-d', time() - 6 * 86400) . '&to=' . gmdate('Y-m-d') . '&tz=UTC');
        self::assertCount(7, $ranged['by_day'], 'Every day of the range, empty days too.');
        self::assertSame(3, array_sum(array_map(static fn (array $d): int => $d['resolved'] + $d['false_alarm'] + $d['open'], $ranged['by_day'])));
        self::assertSame(3, array_sum(array_column($ranged['heatmap'], 'count')));
        self::assertSame(4, $this->call('GET', '/api/v1/captaincode/reports/summary?tests=1')['totals']['incidents']);
        self::assertSame(2, $this->call('GET', '/api/v1/captaincode/incidents?extension=1001')['total']);
        self::assertSame(0, $this->call('GET', '/api/v1/captaincode/incidents?from=2001-01-01&to=2001-01-02')['total']);
        $page = $this->call('GET', '/api/v1/captaincode/incidents?per_page=1&page=2');
        self::assertCount(1, $page['rows']);
        self::assertSame(3, $page['total']);

        $this->client->request('GET', '/api/v1/captaincode/reports/export?format=csv');
        self::assertResponseIsSuccessful();
        $csv = (string) $this->client->getResponse()->getContent();
        self::assertStringStartsWith('Incident,Code,', $csv);
        self::assertSame(4, substr_count(trim($csv), "\n") + 1);
        $this->client->request('GET', '/api/v1/captaincode/reports/export?format=pdf');
        self::assertStringStartsWith('%PDF', (string) $this->client->getResponse()->getContent());
        $this->client->request('GET', '/api/v1/captaincode/incidents/' . $first['id'] . '/export');
        self::assertStringStartsWith('%PDF', (string) $this->client->getResponse()->getContent());
    }

    public function testLocationsImportAndExport(): void
    {
        $this->lab();
        $dry = $this->call('POST', '/api/v1/captaincode/locations/import', ['dry_run' => true, 'rows' => [
            ['number' => '12', 'name' => 'ICU room 12', 'department' => 'ICU'],
            ['number' => 'abc', 'name' => 'Bad'],
            ['number' => '12', 'name' => 'Twice'],
        ]]);
        self::assertSame(1, $dry['created']);
        self::assertCount(2, $dry['errors']);
        self::assertSame([], $this->call('GET', '/api/v1/captaincode/locations')['locations']);
        $this->call('POST', '/api/v1/captaincode/locations/import', ['rows' => [['number' => '12', 'name' => 'ICU room 12', 'department' => 'ICU']]]);
        $this->client->request('GET', '/api/v1/captaincode/locations/export');
        self::assertStringContainsString('12,"ICU room 12",ICU', (string) $this->client->getResponse()->getContent());
    }

    public function testCaptainAppEventsAreMappedForAnyModule(): void
    {
        $n = static::getContainer()->get(AmiEventNormalizer::class);
        $tenant = '01HZZZZZZZZZZZZZZZZZZZZZZZ';
        $e = $n->normalize(new AmiEventRow(1, 'UserEvent', '2026-11-19 10:00:00', [
            'UserEvent' => 'CaptainApp', 'App' => 'captaincode', 'Stage' => 'activated', 'Tenant' => $tenant, 'Uid' => '123456', 'Loc' => '4,12',
        ]));
        self::assertNotNull($e);
        self::assertSame('app.captaincode.activated', $e->type);
        self::assertSame('123456', $e->payload['uid']);
        self::assertSame('412', $e->payload['loc'], 'Header values are cleaned.');
        self::assertNull($n->normalize(new AmiEventRow(2, 'UserEvent', '2026-11-19 10:00:00', ['UserEvent' => 'CaptainApp', 'App' => 'captaincode', 'Stage' => 'x', 'Tenant' => 'nope'])));
    }

    // ------------------------------------------------------------------ helpers

    private function lab(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $this->csrf = (string) ($login['csrf'] ?? $this->csrfToken());
        $this->switchTenant('Code Lab', $this->slug);
        $e1 = $this->call('POST', '/api/v1/extensions', ['number' => '1001', 'display_name' => 'Nurse station']);
        $e2 = $this->call('POST', '/api/v1/extensions', ['number' => '1002', 'display_name' => 'Doctor on call']);
        $this->ids['e1'] = (string) $e1['extension']['id'];
        $this->ids['e2'] = (string) $e2['extension']['id'];
        $pg = $this->call('POST', '/api/v1/paging', ['name' => 'All wards', 'extension' => '9000', 'busy_mode' => 'skip', 'member_ids' => [$this->ids['e1'], $this->ids['e2']]]);
        $this->ids['page'] = (string) $pg['group']['id'];
        $rg = $this->call('POST', '/api/v1/ringgroups', ['name' => 'Resus team', 'extension' => '600', 'strategy' => 'ringall', 'ring_time' => 25, 'member_ids' => [$this->ids['e1'], $this->ids['e2']]]);
        $this->ids['rg'] = (string) $rg['ringgroup']['id'];
    }

    private function switchTenant(string $name, string $slug): void
    {
        $tenant = $this->call('POST', '/api/v1/tenants', ['name' => $name, 'slug' => $slug]);
        $this->tenantId = (string) $tenant['tenant']['id'];
        $this->slug = $slug;
        $this->call('POST', '/api/v1/tenants/select', ['tenant_id' => $this->tenantId]);
    }

    /** @return array<string, mixed> */
    private function codePayload(array $over = []): array
    {
        return $over + [
            'name' => 'Code Blue',
            'short_name' => 'CODE BLUE',
            'dial_number' => '5555',
            'priority' => 'emergency',
            'color' => 'blue',
            'ask_location' => 'optional',
            'message_text' => 'Code Blue, {location}. Resuscitation team respond.',
            'repeat_count' => 3,
            'repeat_interval' => 5,
            'targets' => [
                ['kind' => 'page', 'target_id' => $this->ids['page']],
                ['kind' => 'ringgroup', 'target_id' => $this->ids['rg']],
                ['kind' => 'extension', 'target_id' => $this->ids['e2']],
                ['kind' => 'phone', 'phone_number' => '+447700900123', 'label' => 'Dr Patel mobile'],
            ],
        ];
    }

    /** @param array<string, string> $headers */
    private function event(string $stage, array $headers): void
    {
        $payload = [];
        foreach ($headers as $k => $v) {
            $payload[strtolower($k)] = $v;
        }
        static::getContainer()->get(CaptainCodeEventConsumer::class)->consume(new DomainEvent(
            id: 'x', type: 'app.captaincode.' . $stage, tenantId: $this->tenantId, source: 'ami', celRowId: null, ts: gmdate('Y-m-d H:i:s'), payload: $payload,
        ));
    }

    private function apply(): string
    {
        $this->call('POST', '/api/v1/asterisk/apply');
        self::assertResponseIsSuccessful();

        return (string) file_get_contents('/tmp/captain-asterisk-test/extensions_captain.conf');
    }

    /** @return array<string, mixed> */
    private function call(string $method, string $url, array $body = []): array
    {
        $data = $this->api($method, $url, $body, [], $this->csrf);
        if (isset($data['csrf']) && is_string($data['csrf'])) {
            $this->csrf = $data['csrf'];
        }

        return $data;
    }

    /** @return array<string, mixed> */
    private function body(): array
    {
        $b = json_decode((string) $this->client->getResponse()->getContent(), true);

        return is_array($b) ? $b : [];
    }
}
