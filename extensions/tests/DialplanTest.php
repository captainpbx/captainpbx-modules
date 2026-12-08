<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Extensions\Tests;

use CaptainPbx\CaptainCore\Config\ConfigurationManager;
use CaptainPbx\Tests\Support\ApiTestCase;

final class DialplanTest extends ApiTestCase
{
    public function testDialplanDialsTenantQualifiedEndpointsAndSetsAccountcode(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $t = $this->api('POST', '/api/v1/tenants', ['name' => 'Demo', 'slug' => 'office'], [], $csrf);
        $tid = (string) $t['tenant']['id'];
        $csrf = (string) $t['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tid], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $this->api('POST', '/api/v1/extensions', ['number' => '1001', 'display_name' => 'Alice'], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $this->api('POST', '/api/v1/extensions', ['number' => '1002', 'display_name' => 'Bob'], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $this->api('POST', '/api/v1/asterisk/apply', [], [], $csrf);

        $dir = static::getContainer()->get(ConfigurationManager::class)->outputDirectory();
        $dp = (string) file_get_contents($dir . '/extensions_captain.conf');
        self::assertStringContainsString('[tenant-office-from-internal]', $dp);
        self::assertStringContainsString('[tenant-office-from-foreign]', $dp);
        self::assertStringContainsString('[tenant-office-guard]', $dp);
        self::assertStringContainsString('Set(DEVICE_STATE(Custom:captain-call-office-${CAPTAIN_EXTEN})=INUSE)', $dp);
        self::assertStringContainsString('Set(CHANNEL(hangup_handler_push)=tenant-office-callclear,s,1)', $dp);
        self::assertStringContainsString('Set(CHANNEL(hangup_handler_push)=captain-qos-hangup,s,1)', $dp);
        self::assertStringContainsString('[captain-qos-hangup]', $dp);
        self::assertStringContainsString('UserEvent(CaptainQos,', $dp);
        self::assertStringContainsString('Set(__CAPTAIN_CALLEE=${EXTEN})', $dp);
        self::assertStringContainsString('[tenant-office-callclear]', $dp);
        self::assertStringContainsString('Gosub(tenant-office-callclear,s,1)', $dp);
        self::assertStringContainsString('Set(DEVICE_STATE(Custom:captain-call-office-${CAPTAIN_EXTEN})=NOT_INUSE)', $dp);
        self::assertStringContainsString('Set(DEVICE_STATE(Custom:captain-call-office-${CAPTAIN_CALLEE})=NOT_INUSE)', $dp);
        self::assertStringContainsString('[tenant-office-capacity]', $dp);
        self::assertStringContainsString('[tenant-office-extensions]', $dp);
        self::assertStringContainsString('PJSIP_DIAL_CONTACTS(1001@office.sip.example.com)', $dp);
        self::assertStringContainsString('PJSIP_DIAL_CONTACTS(1002@office.sip.example.com)', $dp);
        self::assertStringContainsString(
            'Dial(${CAPTAIN_DIAL:1},30,tTXxWwrb(tenant-office-parkinglot^callee^1)U(tenant-office-callstate^${CAPTAIN_BLF}))',
            $dp,
        );
        self::assertStringContainsString('[tenant-office-record]', $dp);
        self::assertStringContainsString('Gosub(tenant-office-record,s,1(1001))', $dp);
        self::assertStringContainsString('MixMonitor(', $dp);
        self::assertStringContainsString('Set(__DYNAMIC_FEATURES=pauserec)', $dp);
        self::assertStringContainsString('Set(__CAPTAIN_BLF=${EXTEN})', $dp);
        self::assertStringContainsString('[tenant-office-callstate]', $dp);
        self::assertStringContainsString('Set(DEVICE_STATE(Custom:captain-call-office-${ARG1})=INUSE)', $dp);
        self::assertStringContainsString('GosubIf($[${DIALPLAN_EXISTS(tenant-office-greet-pick,${CAPTAIN_EXTEN},1)}]?tenant-office-greet-pick,${CAPTAIN_EXTEN},1)', $dp);
        self::assertStringContainsString('CHANNEL(channeltype)', $dp);
        self::assertStringContainsString('PJSIP_HEADER(read,X-Captain-Greet)', $dp);
        self::assertStringContainsString('GosubIf($["${gp}" != "" & ${DIALPLAN_EXISTS(tenant-office-greet-agent,${gp},1)}]?tenant-office-greet-agent,${gp},1)', $dp);
        self::assertStringContainsString('GosubIf($[${DIALPLAN_EXISTS(tenant-office-greet,s,1)}]?tenant-office-greet,s,1(in))', $dp);
        self::assertStringContainsString('[tenant-office-greet-pick]', $dp);
        self::assertStringContainsString('[tenant-office-greet]', $dp);
        self::assertStringContainsString('[tenant-office-greet-agent]', $dp);
        self::assertStringContainsString('GotoIf($["${CAPTAIN_NO_GREET}" = "1"]?nogreet)', $dp);
        self::assertStringContainsString('GotoIf($["${CAPTAIN_NO_GREET}" = "1"]?done)', $dp);
        self::assertStringContainsString('Set(DIALSTATUS=CHANUNAVAIL)', $dp);
        self::assertStringContainsString('Set(CHANNEL(accountcode)=' . $tid . ')', $dp);
        self::assertStringContainsString('Set(CHANNEL(userfield)=sip=', $dp);
        self::assertStringContainsString('\\;dir=internal)', $dp);
        self::assertStringContainsString('GROUP_COUNT(tenant-office)', $dp);
        self::assertStringContainsString("include => tenant-office-calling-gate\ninclude => tenant-office-inbound\ninclude => tenant-office-unmatched", $dp);
        self::assertStringContainsString('DIALPLAN_EXISTS(tenant-office-outbound,${EXTEN},1)', $dp);
        self::assertStringContainsString('DIALPLAN_EXISTS(tenant-office-inbound,${EXTEN},1)', $dp);
        self::assertStringContainsString('[tenant-office-unmatched]', $dp);
        self::assertStringContainsString('Playback(silence/1&cannot-complete-as-dialed&check-number-dial-again)', $dp);
        self::assertStringContainsString('Playback(vm-theperson)', $dp);
        self::assertStringContainsString('SayDigits(1001)', $dp);
        self::assertStringContainsString('Playback(vm-isunavail)', $dp);
        self::assertStringContainsString(
            'exten => 1001,hint,Custom:captain-call-office-1001&Custom:captain-pres-office-1001',
            $dp,
        );
        self::assertStringContainsString('DEVICE_STATE(Custom:captain-pres-office-1001)', $dp);
        self::assertStringContainsString('[tenant-office-queue-agent]', $dp);
        self::assertStringContainsString('NoOp(CaptainPBX queue agent 1001)', $dp);
        self::assertStringContainsString('DEVICE_STATE(Custom:captain-qpause-office-1001)', $dp);
        self::assertStringContainsString('GotoIf($["${CAPTAIN_QPAUSE}" = "INUSE"]?qskip)', $dp);
        self::assertStringContainsString('GotoIf($["${CAPTAIN_PRES}" = "INUSE"]?qskip)', $dp);
        self::assertStringContainsString('GotoIf($["${CAPTAIN_PRES}" = "INUSE"]?presbusy)', $dp);
        self::assertStringContainsString('GotoIf($["${CAPTAIN_PRES}" = "BUSY"]?presbusy)', $dp);
        self::assertStringContainsString('GotoIf($["${CAPTAIN_PRES}" = "ONHOLD"]?presunavail)', $dp);
        self::assertStringContainsString('GotoIf($["${CAPTAIN_PRES}" = "UNAVAILABLE"]?presunavail)', $dp);
        self::assertStringContainsString('NoOp(CaptainPBX presence busy 1001)', $dp);
        $pjsip = (string) file_get_contents($dir . '/pjsip_captain.conf');
        self::assertStringContainsString('subscribe_context=tenant-office-hints', $pjsip);
        self::assertStringContainsString('named_call_group=t-office', $pjsip);
        self::assertStringContainsString('named_pickup_group=t-office', $pjsip);
        self::assertStringContainsString('device_state_busy_at=1', $pjsip);
        self::assertStringContainsString('allow_transfer=yes', $pjsip);
        self::assertStringContainsString('set_var=__TRANSFER_CONTEXT=tenant-office-transfer', $pjsip);
        self::assertStringContainsString('Set(__PICKUPMARK=1001)', $dp);
        self::assertStringContainsString('Pickup()', $dp);
        self::assertStringContainsString('Pickup(${EXTEN:2}@PICKUPMARK)', $dp);
    }

    public function testVirtualExtensionCompilesWithoutPjsipDial(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $t = $this->api('POST', '/api/v1/tenants', ['name' => 'VirtDp', 'slug' => 'virtdp'], [], $csrf);
        $csrf = (string) $t['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $t['tenant']['id']], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $this->api('POST', '/api/v1/extensions', [
            'number' => '1600',
            'display_name' => 'Virtual Box',
            'virtual' => true,
            'vm_enabled' => true,
        ], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $this->api('POST', '/api/v1/asterisk/apply', [], [], $csrf);

        $dir = static::getContainer()->get(ConfigurationManager::class)->outputDirectory();
        $dp = (string) file_get_contents($dir . '/extensions_captain.conf');
        self::assertStringContainsString('exten => 1600,1,Gosub(tenant-virtdp-guard,s,1)', $dp);
        self::assertStringContainsString('NoOp(CaptainPBX virtual 1600)', $dp);
        self::assertStringNotContainsString('Dial(PJSIP/virtdp-1600', $dp);
        self::assertStringContainsString('Goto(tenant-virtdp-vm,1600,1)', $dp);
        self::assertStringContainsString('exten => 1600,hint,Custom:captain-call-virtdp-1600&Custom:captain-pres-virtdp-1600', $dp);
        self::assertStringContainsString('DEVICE_STATE(Custom:captain-pres-virtdp-1600)', $dp);
        $vm = (string) file_get_contents($dir . '/voicemail_captain.conf');
        self::assertStringContainsString('[vm-virtdp]', $vm);
        self::assertStringContainsString("1600 => ", $vm);
        self::assertStringContainsString('VoiceMail(1600@vm-virtdp', $dp);
    }
}
