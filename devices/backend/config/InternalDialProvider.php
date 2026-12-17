<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Devices\Config;

use CaptainPbx\CaptainCore\Dialplan\InternalDialInclude;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use CaptainPbx\CaptainCore\Asterisk\EndpointName;
use CaptainPbx\CaptainCore\Dialplan\CallStepUserEvent;
use CaptainPbx\CaptainCore\Dialplan\DialplanFragment;
use CaptainPbx\CaptainCore\Dialplan\DialplanProvider;
use CaptainPbx\CaptainCore\Dialplan\QosHangupDialplan;
use CaptainPbx\CaptainCore\Dialplan\UnansweredReturn;
use CaptainPbx\CaptainCore\Media\RecordingDialplan;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;
use CaptainPbx\CaptainCore\Telephony\CallingPolicyLookup;
use CaptainPbx\CaptainCore\Telephony\ExtensionDialHints;
use CaptainPbx\CaptainCore\Telephony\VoicemailDialHints;
use CaptainPbx\Modules\Devices\Service\DeviceService;

/**
 * Internal extension dialplan: DND → CFA → live presence → ring → CW/CFB/FMFM/CFNA/CFU → VM.
 *
 * Presence is live, not compiled: DEVICE_STATE(Custom:captain-pres-{slug}-{num}) at call time.
 * That path is shared: DND from portal, admin, or any SIP client skip-dials to voicemail.
 * Queue members use tenant-*-queue-agent instead (Hangup on DND - never Answer/Busy/VM).
 * BLF hints are Custom call-state + presence (not PJSIP user@domain - those DEVICE_STATE as INVALID).
 *
 * Status after the desk Dial is preserved in CAPTAIN_STATUS so FMFM cannot erase CFB/CFNA/CFU.
 */
final class InternalDialProvider implements DialplanProvider
{
    public function __construct(
        private readonly DeviceService $devices,
        private readonly TenantLookup $tenants,
        private readonly VoicemailDialHints $voicemail,
        private readonly ExtensionDialHints $extensions,
        private readonly RecordingDialplan $recording,
        private readonly CallingPolicyLookup $callingPolicy,
        /** @var iterable<InternalDialInclude> */
        #[AutowireIterator('captain.internal_dial_include')]
        private readonly iterable $dialIncludes = [],
    ) {
    }

    public function fragments(): array
    {
        $byTenant = [];
        foreach ($this->devices->compileRows() as $row) {
            $slug = (string) $row['tenant_slug'];
            $num = (string) $row['number'];
            $isWebrtc = ((string) ($row['type'] ?? '')) === 'webrtc'
                || in_array(strtolower((string) ($row['transport'] ?? '')), ['ws', 'wss'], true);
            $ep = (string) $row['endpoint'];
            $byTenant[$slug]['endpoint_rows'][$num][] = [
                'id' => (string) ($row['id'] ?? ''),
                'endpoint' => $ep,
                'webrtc' => $isWebrtc,
            ];
            if ($isWebrtc && $ep !== '') {
                $byTenant[$slug]['webrtc'][$num][$ep] = true;
            }
            $timeout = max(5, (int) ($row['ring_timeout'] ?? 30));
            $byTenant[$slug]['timeout'][$num] = $timeout;
        }
        foreach ($this->extensions->dialableExtensions() as $ext) {
            $slug = (string) $ext['tenant_slug'];
            $num = (string) $ext['number'];
            $byTenant[$slug]['numbers'][$num] = $ext;
            if (!isset($byTenant[$slug]['timeout'][$num])) {
                $byTenant[$slug]['timeout'][$num] = max(5, (int) ($ext['ring_timeout'] ?? 30));
            }
        }
        foreach ($byTenant as $slug => $data) {
            foreach ($data['endpoint_rows'] ?? [] as $num => $rows) {
                $byTenant[$slug]['endpoints'][$num] = $this->orderEndpoints(
                    is_array($rows) ? $rows : [],
                    $byTenant[$slug]['numbers'][$num] ?? [],
                );
            }
        }
        $vmEnabled = [];
        foreach ($this->voicemail->enabledMailboxes() as $box) {
            $vmEnabled[$box['tenant_slug']][$box['number']] = true;
        }
        $fragments = [];
        foreach ($this->tenants->activeTenants() as $tenant) {
            $slug = (string) $tenant['slug'];
            $tenantId = (string) $tenant['id'];
            $sipDomain = (string) $tenant['sip_domain'];
            $max = max(1, (int) $tenant['max_concurrent_calls']);
            $endpoints = $byTenant[$slug]['endpoints'] ?? [];
            $timeouts = $byTenant[$slug]['timeout'] ?? [];
            $numbers = $byTenant[$slug]['numbers'] ?? [];
            $webrtc = $byTenant[$slug]['webrtc'] ?? [];
            $fragments[] = new DialplanFragment(
                EndpointName::fromInternal($slug),
                $this->stack(
                    $slug,
                    $tenantId,
                    $sipDomain,
                    $max,
                    $endpoints,
                    $timeouts,
                    $vmEnabled[$slug] ?? [],
                    $numbers,
                    $webrtc,
                ),
                'devices',
            );
        }

        return $fragments;
    }

    /**
     * @param array<string, list<string>> $endpoints
     * @param array<string, int> $timeouts
     * @param array<string, bool> $vmNumbers
     * @param array<string, array<string, mixed>> $numbers
     * @param array<string, array<string, true>> $webrtc
     */
    private function stack(
        string $slug,
        string $tenantId,
        string $sipDomain,
        int $maxConcurrent,
        array $endpoints,
        array $timeouts,
        array $vmNumbers,
        array $numbers,
        array $webrtc,
    ): string {
        $fromInternal = EndpointName::fromInternal($slug);
        $fromForeign = EndpointName::fromForeign($slug);
        $fromPstn = EndpointName::fromPstn($slug);
        $guard = EndpointName::guard($slug);
        $capacity = EndpointName::capacity($slug);
        $extensions = EndpointName::extensions($slug);
        $features = EndpointName::features($slug);
        $intertenant = EndpointName::intertenant($slug);
        $outbound = EndpointName::outbound($slug);
        $callingGate = EndpointName::callingGate($slug);
        $inbound = EndpointName::inbound($slug);
        $vmExit = 'tenant-' . $slug . '-vm';
        $group = 'tenant-' . $slug;

        $policyByNumber = [];
        $teamByNumber = [];
        foreach ($this->callingPolicy->extensionPolicyMap() as $m) {
            if ((string) $m['tenant_slug'] === $slug) {
                $policyByNumber[(string) $m['number']] = strtolower(trim((string) ($m['internal_policy_id'] ?? '')));
            }
        }
        foreach ($numbers as $num => $meta) {
            $tid = strtolower(preg_replace('/[^A-Za-z0-9]/', '', (string) ($meta['team_id'] ?? '')) ?? '');
            if ($tid !== '') {
                $teamByNumber[(string) $num] = $tid;
            }
        }

        $out = '[' . $fromInternal . "]\n";
        foreach ($this->dialIncludes as $include) {
            foreach ($include->contexts($slug, $tenantId) as $context) {
                if (preg_match('/^[A-Za-z0-9_-]+$/', $context) === 1) {
                    $out .= 'include => ' . $context . "\n";
                }
            }
        }
        $out .= 'include => ' . $features . "\n";
        $out .= 'include => ' . EndpointName::ringgroups($slug) . "\n";
        $out .= 'include => ' . EndpointName::queues($slug) . "\n";
        $out .= 'include => ' . EndpointName::conferences($slug) . "\n";
        $out .= 'include => ' . EndpointName::parking($slug) . "\n";
        $out .= 'include => ' . EndpointName::page($slug) . "\n";
        $out .= 'include => ' . $extensions . "\n";
        $out .= 'include => ' . $intertenant . "\n";
        $out .= 'include => ' . $callingGate . "\n";
        $out .= 'include => ' . $inbound . "\n";
        $out .= 'include => ' . EndpointName::unmatched($slug) . "\n";
        $out .= $this->compileCallBlfHangup($slug);

        $out .= '[' . $fromForeign . "]\n";
        $out .= 'include => ' . $extensions . "\n";
        $out .= 'include => ' . EndpointName::unmatched($slug) . "\n\n";

        $out .= '[' . $fromPstn . "]\n";
        $out .= 'include => ' . $inbound . "\n\n";

        $out .= '[' . $guard . "]\n";
        $out .= "exten => s,1,NoOp(CaptainPBX tenant guard " . $slug . ")\n";
        $out .= ' same => n,Set(CHANNEL(accountcode)=' . $tenantId . ")\n";
        $out .= ' same => n,Set(CHANNEL(userfield)=sip=' . $sipDomain . "\\;dir=internal)\n";
        $out .= ' same => n,' . QosHangupDialplan::pushApp() . "\n";
        $out .= ' same => n,Set(__TRANSFER_CONTEXT=' . EndpointName::transfer($slug) . ")\n";
        $out .= ' same => n,Gosub(' . EndpointName::parking($slug) . "lot,s,1)\n";
        $out .= ' same => n,Gosub(' . $capacity . ",s,1)\n";
        $out .= ' same => n,GotoIf($["${CAPTAIN_NO_GREET}" = "1"]?nogreet)' . "\n";
        $out .= ' same => n,GotoIf($["${CAPTAIN_EXTEN}" = ""]?nogreet)' . "\n";
        $out .= " same => n,Set(__CAPTAIN_GREET_OUT=)\n";
        $out .= " same => n,Set(__CAPTAIN_GREET_IN=)\n";
        $out .= ' same => n,GosubIf($[${DIALPLAN_EXISTS(' . EndpointName::answerGreetPick($slug) . ',${CAPTAIN_EXTEN},1)}]?'. EndpointName::answerGreetPick($slug) . ',${CAPTAIN_EXTEN},1)' . "\n";
        $agent = EndpointName::answerGreetAgent($slug);
        $out .= ' same => n,ExecIf($["${CHANNEL(channeltype)}" = "PJSIP"]?Set(LOCAL(gp)=${FILTER(0123456789ABCDEFGHJKMNPQRSTVWXYZ,${PJSIP_HEADER(read,X-Captain-Greet)})}))' . "\n";
        $out .= ' same => n,GosubIf($["${gp}" != "" & ${DIALPLAN_EXISTS(' . $agent . ',${gp},1)}]?'. $agent . ',${gp},1)' . "\n";
        $out .= ' same => n(nogreet),GotoIf($["${CAPTAIN_EXTEN}" = ""]?nocalblf)' . "\n";
        $out .= ' same => n,Set(CHANNEL(hangup_handler_push)=' . EndpointName::callClearContext($slug) . ",s,1)\n";
        $out .= ' same => n,Set(DEVICE_STATE(' . EndpointName::callStateDevice($slug, '${CAPTAIN_EXTEN}') . ")=INUSE)\n";
        $out .= " same => n(nocalblf),Return()\n\n";

        $out .= '[' . EndpointName::transfer($slug) . "]\n";
        $out .= 'include => ' . $features . "\n";
        $out .= 'include => ' . EndpointName::ringgroups($slug) . "\n";
        $out .= 'include => ' . EndpointName::queues($slug) . "\n";
        $out .= 'include => ' . EndpointName::conferences($slug) . "\n";
        $out .= 'include => ' . EndpointName::parking($slug) . "\n";
        $out .= 'include => ' . EndpointName::page($slug) . "\n";
        $out .= 'include => ' . $extensions . "\n";
        $out .= 'include => ' . $inbound . "\n";
        $out .= 'include => ' . EndpointName::unmatched($slug) . "\n";
        $out .= $this->compileCallBlfHangup($slug);

        $out .= '[' . $capacity . "]\n";
        // Emergency calls (CAPTAIN_PRIORITY=emergency, set by emergency features) are never refused.
        $out .= 'exten => s,1,GotoIf($["${CAPTAIN_PRIORITY}" = "emergency"]?priority)' . "\n";
        $out .= ' same => n,Set(GROUP()=' . $group . ")\n";
        $out .= ' same => n,GotoIf($[${GROUP_COUNT(' . $group . ')}>' . $maxConcurrent . "]?congested)\n";
        $out .= " same => n,Return()\n";
        $out .= " same => n(priority),Return()\n";
        $out .= " same => n(congested),Playback(ss-noservice)\n";
        $out .= " same => n,Hangup(34)\n\n";

        $out .= '[' . $extensions . "]\n";
        $allNumbers = array_unique(array_merge(array_keys($endpoints), array_keys($numbers)));
        sort($allNumbers, SORT_STRING);
        if ($allNumbers === []) {
            $out .= "; no extensions compiled\n";
        } else {
            foreach ($allNumbers as $num) {
                $out .= $this->compileExtension(
                    (string) $num,
                    $endpoints[$num] ?? [],
                    $numbers[$num] ?? [],
                    max(5, (int) ($timeouts[$num] ?? 30)),
                    !empty($vmNumbers[$num]),
                    $guard,
                    $extensions,
                    $vmExit,
                    $endpoints,
                    $webrtc[$num] ?? [],
                    $policyByNumber[(string) $num] ?? '',
                    $teamByNumber[(string) $num] ?? '',
                    $slug,
                    $webrtc,
                );
            }
        }
        $out .= $this->compileCallBlfHangup($slug);

        $out .= $this->compileUnmatchedContext($slug);

        $out .= $this->compileRingDeviceContext($slug, $webrtc);

        $out .= $this->compileQueueAgentContext(
            $slug,
            $allNumbers,
            $endpoints,
            $timeouts,
            $numbers,
            $webrtc,
        );

        $out .= $this->compileCallStateContext($slug);
        $out .= $this->compileCallClearContext($slug);
        $out .= $this->compileRecordContext($slug, $tenantId, $numbers);

        // [tenant-*-features] is compiled solely by Core FeatureCodesDialplanProvider.
        $out .= '[' . $intertenant . "]\n";
        $out .= "; inter-tenant *9 / URI routing — not compiled yet\n\n";

        $hints = EndpointName::hints($slug);
        $out .= '[' . $hints . "]\n";
        if ($allNumbers === []) {
            $out .= "; no presence hints\n";
        } else {
            foreach ($allNumbers as $num) {
                $num = (string) $num;
                $out .= 'exten => ' . $num . ',hint,' . EndpointName::presenceHint($slug, $num, $endpoints[$num] ?? []) . "\n";
            }
        }
        $out .= "\n";

        return $out;
    }

    /**
     * @param list<string> $eps
     * @param array<string, mixed> $meta
     * @param array<string, list<string>> $allEndpoints
     * @param array<string, true> $webrtcEps
     * @param array<string, array<string, true>> $webrtcByNumber
     */
    private function compileExtension(
        string $num,
        array $eps,
        array $meta,
        int $timeout,
        bool $hasVm,
        string $guard,
        string $extensions,
        string $vmExit,
        array $allEndpoints,
        array $webrtcEps,
        string $calleePolicyId = '',
        string $calleeTeamId = '',
        string $slugHint = '',
        array $webrtcByNumber = [],
    ): string {
        $dnd = !empty($meta['dnd']);
        $callWaiting = array_key_exists('call_waiting', $meta) ? (bool) $meta['call_waiting'] : true;
        $fwdAlways = $this->safeLocalDest((string) ($meta['fwd_always'] ?? ''));
        $fwdBusy = $this->safeLocalDest((string) ($meta['fwd_busy'] ?? ''));
        $fwdNoanswer = $this->safeLocalDest((string) ($meta['fwd_noanswer'] ?? ''));
        $fwdUnavail = $this->safeLocalDest((string) ($meta['fwd_unavailable'] ?? ''));
        $fmfmEnabled = !empty($meta['fmfm_enabled']);
        $fmfmStrategy = strtolower(trim((string) ($meta['fmfm_strategy'] ?? 'hunt'))) === 'ringall' ? 'ringall' : 'hunt';
        $fmfmList = $this->parseFmfmList((string) ($meta['fmfm_list'] ?? ''), $num);
        $hasFmfm = $fmfmEnabled && $fmfmList !== [];
        $slug = $slugHint !== '' ? $slugHint : (preg_match('/^tenant-(.+)-guard$/', $guard, $m) === 1 ? $m[1] : '');
        $allWebrtcEps = [];
        foreach ($webrtcByNumber as $epsMap) {
            foreach (array_keys($epsMap) as $ep) {
                $allWebrtcEps[(string) $ep] = true;
            }
        }

        $out = 'exten => ' . $num . ',1,Gosub(' . $guard . ",s,1)\n";
        if ($slug !== '') {
            $out .= ' same => n,Gosub(' . EndpointName::callingCheck($slug) . ',peer,1('
                . $num . ','
                . ($calleePolicyId !== '' ? $calleePolicyId : '') . ','
                . ($calleeTeamId !== '' ? $calleeTeamId : '')
                . "))\n";
        }
        // CFA: AstDB (live *72 toggle) first; compiled admin row as fallback until rehydrate.
        if ($slug !== '') {
            $out .= ' same => n,Set(CAPTAIN_CF=${' . EndpointName::callForwardDb($slug, $num) . "})\n";
        } else {
            $out .= " same => n,Set(CAPTAIN_CF=)\n";
        }
        if ($fwdAlways !== null && $fwdAlways !== $num) {
            $out .= ' same => n,GotoIf($["${CAPTAIN_CF}" != ""]?cfa_go)' . "\n";
            $out .= ' same => n,Set(CAPTAIN_CF=' . $fwdAlways . ")\n";
        }
        $out .= ' same => n,GotoIf($["${CAPTAIN_CF}" = ""]?cfa_done)' . "\n";
        $out .= ' same => n,GotoIf($["${CAPTAIN_CF}" = "' . $num . '"]?cfa_done)' . "\n";
        $out .= ' same => n(cfa_go),NoOp(CaptainPBX CFA ' . $num . ")\n";
        $out .= ' same => n,' . CallStepUserEvent::app('forward', $slug, 'always', '${CAPTAIN_CF}') . "\n";
        $out .= ' same => n,Goto(' . $extensions . ',${CAPTAIN_CF},1)' . "\n";
        $out .= ' same => n(cfa_done),NoOp()' . "\n";
        // DND via Custom:captain-pres (portal / *78 toggle / admin). Compiled dnd is rehydrated into presence.
        if ($dnd && $slug === '') {
            $out .= ' same => n,NoOp(CaptainPBX DND ' . $num . ")\n";
            $out .= ' same => n,' . CallStepUserEvent::app('busy', $slug, 'dnd', (string) $num) . "\n";
            $out .= " same => n,Set(CAPTAIN_STATUS=BUSY)\n";
            $out .= $this->compileFinalTreatment($num, $hasVm, $vmExit);

            return $out;
        }
        $out .= $this->compilePresenceCheck($slug, $num);
        if ($slug !== '') {
            $out .= ' same => n,Gosub(' . EndpointName::record($slug) . ',s,1(' . $num . "))\n";
        }

        if ($eps !== []) {
            $out .= ' same => n,NoOp(CaptainPBX internal ' . $num . ")\n";
            $out .= ' same => n,Set(__PICKUPMARK=' . $num . ")\n";
            if (!$callWaiting) {
                // Use BLF call-state (inbound ring/talk + outbound from guard), not GROUP().
                // GROUP was lost on capacity overwrite and never set for outbound legs.
                if ($slug !== '') {
                    $callDev = EndpointName::callStateDevice($slug, $num);
                    $out .= ' same => n,Set(CAPTAIN_CALL=${DEVICE_STATE(' . $callDev . ")})\n";
                    $out .= ' same => n,GotoIf($["${CAPTAIN_CALL}" = "INUSE"]?cwbusy)' . "\n";
                    $out .= ' same => n,GotoIf($["${CAPTAIN_CALL}" = "RINGING"]?cwbusy)' . "\n";
                    $out .= ' same => n,GotoIf($["${CAPTAIN_CALL}" = "BUSY"]?cwbusy)' . "\n";
                    $out .= ' same => n,GotoIf($["${CAPTAIN_CALL}" = "ONHOLD"]?cwbusy)' . "\n";
                }
            }
            $out .= $this->compileDeviceRing($eps, $timeout, $meta, $slug, $webrtcEps);
            $out .= ' same => n,GotoIf($["${DIALSTATUS}" = "ANSWER"]?done)' . "\n";
            $out .= ' same => n,Set(CAPTAIN_STATUS=${DIALSTATUS})' . "\n";
            if (!$callWaiting) {
                $out .= ' same => n,Goto(postdial)' . "\n";
                $out .= ' same => n(cwbusy),NoOp(CaptainPBX CW off busy ' . $num . ")\n";
                $out .= ' same => n,' . CallStepUserEvent::app('busy', $slug, 'call-waiting-off', (string) $num) . "\n";
                $out .= " same => n,Set(CAPTAIN_STATUS=BUSY)\n";
                $out .= ' same => n(postdial),NoOp(CaptainPBX post-dial ${CAPTAIN_STATUS} cause=${HANGUPCAUSE})' . "\n";
            } else {
                $out .= ' same => n,NoOp(CaptainPBX post-dial ${CAPTAIN_STATUS} cause=${HANGUPCAUSE})' . "\n";
            }
            $out .= $this->normalizeDialStatus();
            // CFB before FMFM.
            if ($fwdBusy !== null && $fwdBusy !== $num) {
                $out .= ' same => n,GotoIf($["${CAPTAIN_STATUS}" = "BUSY"]?' . $extensions . ',' . $fwdBusy . ",1)\n";
            }
            // FMFM after desk no-answer / unavailable / busy-without-CFB.
                    $out .= $this->compileFmfm(
                $hasFmfm,
                $fmfmStrategy,
                $fmfmList,
                $allEndpoints,
                $allWebrtcEps,
                $extensions,
                $timeout,
                'done',
                true,
                $slug,
            );
            if ($fwdNoanswer !== null && $fwdNoanswer !== $num) {
                $out .= ' same => n,GotoIf($["${CAPTAIN_STATUS}" = "NOANSWER"]?' . $extensions . ',' . $fwdNoanswer . ",1)\n";
            }
            if ($fwdUnavail !== null && $fwdUnavail !== $num) {
                $out .= ' same => n,GotoIf($["${CAPTAIN_STATUS}" = "CHANUNAVAIL"]?' . $extensions . ',' . $fwdUnavail . ",1)\n";
            }
            $out .= $this->compilePresenceRejects($slug, $num, $extensions, $fwdBusy, $fwdUnavail);
            $out .= $this->compileFinalTreatment($num, $hasVm, $vmExit);

            return $out;
        }

        // Virtual extension (no SIP device): CFA already handled; FMFM then CFNA/CFU then VM.
        $out .= ' same => n,NoOp(CaptainPBX virtual ' . $num . ")\n";
        $out .= " same => n,Set(CAPTAIN_STATUS=NOANSWER)\n";
        $out .= $this->compileFmfm(
            $hasFmfm,
            $fmfmStrategy,
            $fmfmList,
            $allEndpoints,
            $allWebrtcEps,
            $extensions,
            $timeout,
            'vdone',
            false,
            $slug,
        );
        if ($fwdNoanswer !== null && $fwdNoanswer !== $num) {
            $out .= ' same => n,Goto(' . $extensions . ',' . $fwdNoanswer . ",1)\n";
        }
        if ($fwdUnavail !== null && $fwdUnavail !== $num) {
            $out .= ' same => n,Goto(' . $extensions . ',' . $fwdUnavail . ",1)\n";
        }
        $out .= $this->compilePresenceRejects($slug, $num, $extensions, $fwdBusy, $fwdUnavail);
        $out .= $this->compileFinalTreatment($num, $hasVm, $vmExit);
        $out .= " same => n(vdone),Hangup()\n";

        return $out;
    }

    /**
     * Live extension presence (no apply). INUSE/BUSY → busy/CFB; ONHOLD/UNAVAILABLE → CFU / unavail.
     * Applies to every SIP device that dials this number. NOT_INUSE / INVALID / UNKNOWN ring.
     */
    private function compilePresenceCheck(string $slug, string $num): string
    {
        if ($slug === '') {
            return '';
        }
        $out = ' same => n,Set(CAPTAIN_PRES=${' . EndpointName::presenceDeviceState($slug, $num) . "})\n";
        $out .= ' same => n,GotoIf($["${CAPTAIN_PRES}" = "INUSE"]?presbusy)' . "\n";
        $out .= ' same => n,GotoIf($["${CAPTAIN_PRES}" = "BUSY"]?presbusy)' . "\n";
        $out .= ' same => n,GotoIf($["${CAPTAIN_PRES}" = "ONHOLD"]?presunavail)' . "\n";
        $out .= ' same => n,GotoIf($["${CAPTAIN_PRES}" = "UNAVAILABLE"]?presunavail)' . "\n";

        return $out;
    }

    /**
     * Labels jumped to from compilePresenceCheck. Placed after Dial so ANSWER?done still works.
     */
    private function compilePresenceRejects(
        string $slug,
        string $num,
        string $extensions,
        ?string $fwdBusy,
        ?string $fwdUnavail,
    ): string {
        if ($slug === '') {
            return '';
        }
        $out = ' same => n,Goto(pres_treat)' . "\n";
        $out .= ' same => n(presbusy),NoOp(CaptainPBX presence busy ' . $num . ")\n";
        $out .= ' same => n,' . CallStepUserEvent::app('busy', $slug, 'presence', $num) . "\n";
        $out .= " same => n,Set(CAPTAIN_STATUS=BUSY)\n";
        if ($fwdBusy !== null && $fwdBusy !== $num) {
            $out .= ' same => n,Goto(' . $extensions . ',' . $fwdBusy . ",1)\n";
        }
        $out .= ' same => n,Goto(pres_treat)' . "\n";
        $out .= ' same => n(presunavail),NoOp(CaptainPBX presence unavail ' . $num . ")\n";
        $out .= ' same => n,' . CallStepUserEvent::app('unavail', $slug, 'presence', $num) . "\n";
        $out .= " same => n,Set(CAPTAIN_STATUS=CHANUNAVAIL)\n";
        if ($fwdUnavail !== null && $fwdUnavail !== $num) {
            $out .= ' same => n,Goto(' . $extensions . ',' . $fwdUnavail . ",1)\n";
        }
        $out .= " same => n(pres_treat),NoOp()\n";

        return $out;
    }

    /**
     * Ring only registered contacts. Offline endpoints are omitted so the call
     * reaches CFU / FMFM / unavailable voicemail instead of Dial() on a dead URI.
     *
     * DEVICE_STATE() is INVALID for user@domain PJSIP objects; PJSIP_DIAL_CONTACTS
     * returns an empty string when the endpoint has no live contact.
     *
     * @param list<string> $eps
     * @param array<string, mixed> $meta
     * @param array<string, true> $webrtcEps
     */
    private function compileDeviceRing(array $eps, int $timeout, array $meta, string $slug, array $webrtcEps): string
    {
        $mode = strtolower(trim((string) ($meta['device_ring_mode'] ?? 'together')));
        $delay = max(2, min(15, (int) ($meta['device_ring_delay'] ?? 5)));
        if ($mode === 'ordered' && count($eps) > 1) {
            return $this->compileReachableCascade($eps, $timeout, $delay, $slug, $webrtcEps);
        }

        return $this->compileReachableDial($eps, $timeout, $slug, $webrtcEps);
    }

    /**
     * @param list<string> $eps
     * @param array<string, true> $webrtcEps
     */
    private function compileReachableDial(array $eps, int $timeout, string $slug, array $webrtcEps): string
    {
        $out = $this->compileDialSlice($eps, 'dsk', $slug, $webrtcEps);
        $out .= ' same => n,GotoIf($["${CAPTAIN_DIAL}" = ""]?offline)' . "\n";
        $out .= " same => n,Set(__CAPTAIN_RINGTO=" . $timeout . ")\n";
        // Ringing() + Dial r: caller hears ringback, not carrier/early busy while the far end is still ringing.
        $out .= " same => n,Ringing()\n";
        // CAPTAIN_BLF must be the dialed number - nested WebRTC Local Dial has a different ${EXTEN}.
        $out .= ' same => n,Set(__CAPTAIN_BLF=${EXTEN})' . "\n";
        $out .= ' same => n,Set(__CAPTAIN_CALLEE=${EXTEN})' . "\n";
        $out .= ' same => n,Set(CHANNEL(hangup_handler_push)=' . EndpointName::callClearContext($slug) . ",s,1)\n";
        $out .= ' same => n,Set(DEVICE_STATE(' . EndpointName::callStateDevice($slug, '${EXTEN}') . ")=RINGING)\n";
        $out .= ' same => n,Dial(${CAPTAIN_DIAL:1},' . $timeout . ',' . $this->ringDialFlags($slug) . ")\n";
        $out .= ' same => n,Set(DEVICE_STATE(' . EndpointName::callStateDevice($slug, '${EXTEN}') . ")=NOT_INUSE)\n";
        $out .= ' same => n,Goto(gotdial)' . "\n";
        $out .= " same => n(offline),Set(DIALSTATUS=CHANUNAVAIL)\n";
        $out .= " same => n,Progress()\n";
        $out .= " same => n(gotdial),NoOp()\n";

        return $out;
    }

    /**
     * @param list<string> $eps
     * @param array<string, true> $webrtcEps
     */
    private function compileReachableCascade(array $eps, int $timeout, int $delay, string $slug, array $webrtcEps): string
    {
        $n = count($eps);
        $lastTimeout = max(5, $timeout - $delay * ($n - 1));
        $out = '';
        for ($stage = 0; $stage < $n; $stage++) {
            $label = $stage === 0 ? '' : 'rstg' . $stage;
            $out .= ' same => n' . ($label !== '' ? '(' . $label . ')' : '')
                . ',NoOp(CaptainPBX ring stage ' . ($stage + 1) . ")\n";
            $out .= $this->compileDialSlice(array_slice($eps, 0, $stage + 1), 'r' . $stage . 'e', $slug, $webrtcEps);
            $emptyTarget = $stage === $n - 1 ? 'roffline' : 'rstg' . ($stage + 1);
            $out .= ' same => n,GotoIf($["${CAPTAIN_DIAL}" = ""]?' . $emptyTarget . ')' . "\n";
            $stageTimeout = $stage === $n - 1 ? $lastTimeout : $delay;
            $out .= ' same => n,Set(__CAPTAIN_RINGTO=' . $stageTimeout . ")\n";
            $out .= " same => n,Ringing()\n";
            $out .= ' same => n,Set(__CAPTAIN_BLF=${EXTEN})' . "\n";
            $out .= ' same => n,Set(__CAPTAIN_CALLEE=${EXTEN})' . "\n";
            $out .= ' same => n,Set(CHANNEL(hangup_handler_push)=' . EndpointName::callClearContext($slug) . ",s,1)\n";
            $out .= ' same => n,Set(DEVICE_STATE(' . EndpointName::callStateDevice($slug, '${EXTEN}') . ")=RINGING)\n";
            $out .= ' same => n,Dial(${CAPTAIN_DIAL:1},' . $stageTimeout . ',' . $this->ringDialFlags($slug) . ")\n";
            $out .= ' same => n,Set(DEVICE_STATE(' . EndpointName::callStateDevice($slug, '${EXTEN}') . ")=NOT_INUSE)\n";
            $out .= ' same => n,GotoIf($["${DIALSTATUS}" = "ANSWER"]?rgot)' . "\n";
        }
        $out .= ' same => n,Goto(rgot)' . "\n";
        $out .= " same => n(roffline),Set(DIALSTATUS=CHANUNAVAIL)\n";
        $out .= " same => n,Progress()\n";
        $out .= " same => n(rgot),NoOp()\n";

        return $out;
    }

    /**
     * Desk/softphone contacts join Dial() directly. Browser (WebRTC) contacts
     * go through Local/ so ICE/DTLS setup cannot delay the SIP INVITE.
     *
     * @param list<string> $eps
     * @param array<string, true> $webrtcEps
     */
    private function compileDialSlice(array $eps, string $labelPrefix, string $slug, array $webrtcEps): string
    {
        $out = " same => n,Set(CAPTAIN_DIAL=)\n";
        foreach ($eps as $i => $ep) {
            $skip = $labelPrefix . $i;
            $out .= ' same => n,Set(CAPTAIN_PART=${PJSIP_DIAL_CONTACTS(' . $ep . ")})\n";
            $out .= ' same => n,GotoIf($["${CAPTAIN_PART}" = ""]?' . $skip . ')' . "\n";
            if (isset($webrtcEps[$ep])) {
                // Omit /n so after answer Local optimizes away. In-call park
                // and transfer then see the real far party on every SIP client.
                $out .= ' same => n,Set(CAPTAIN_DIAL=${CAPTAIN_DIAL}&Local/'
                    . EndpointName::ringLocalExten($ep) . '@' . EndpointName::ringDevice($slug) . ")\n";
            } else {
                $out .= ' same => n,Set(CAPTAIN_DIAL=${CAPTAIN_DIAL}&${CAPTAIN_PART})' . "\n";
            }
            $out .= ' same => n(' . $skip . "),NoOp()\n";
        }

        return $out;
    }

    /**
     * Ringback, in-call DTMF transfer, and parking-module predial.
     * t/T = transfer features (*2 / ##). W/w = in-call MixMonitor *1 (featuremap).
     * No Dial k/K - park is lot/slot only
     * (transfer to lot, dial/BLF slot, portal Park), not an in-call * code.
     * Dial U() is U(context^arg…) - always Gosubs to s,1 in that context.
     * Pass CAPTAIN_BLF as ARG1 (dialed number). Never U(...^s^1(...)): that
     * makes ARG1 literal "s" and lights Custom:captain-call-{slug}-s.
     * Do not use ${EXTEN} here - WebRTC Local re-Dial has a different EXTEN.
     */
    private function ringDialFlags(string $slug): string
    {
        return 'tTXxWwrb(' . EndpointName::parking($slug) . 'lot^callee^1)U('
            . EndpointName::callStateContext($slug) . '^${CAPTAIN_BLF})';
    }

    /**
     * Queue member legs: presence skip → ring devices → Hangup only.
     * Never Answer()/Busy()/VM - that answers the Queue call and cancels ringall.
     *
     * @param list<string|int> $allNumbers
     * @param array<string, list<string>> $endpoints
     * @param array<string, int> $timeouts
     * @param array<string, array<string, mixed>> $numbers
     * @param array<string, array<string, true>> $webrtc
     */
    private function compileQueueAgentContext(
        string $slug,
        array $allNumbers,
        array $endpoints,
        array $timeouts,
        array $numbers,
        array $webrtc,
    ): string {
        $ctx = EndpointName::queueAgent($slug);
        $out = '[' . $ctx . "]\n";
        if ($allNumbers === []) {
            $out .= "; no queue agents\n\n";

            return $out;
        }
        foreach ($allNumbers as $num) {
            $num = (string) $num;
            $eps = $endpoints[$num] ?? [];
            $meta = $numbers[$num] ?? [];
            $timeout = max(5, (int) ($timeouts[$num] ?? 30));
            $webrtcEps = $webrtc[$num] ?? [];
            $out .= 'exten => ' . $num . ',1,NoOp(CaptainPBX queue agent ' . $num . ")\n";
            // Queue pause (AMI may be lost after reload) - Custom:captain-qpause.
            $out .= ' same => n,Set(CAPTAIN_QPAUSE=${' . EndpointName::queuePauseDeviceState($slug, $num) . "})\n";
            $out .= ' same => n,GotoIf($["${CAPTAIN_QPAUSE}" = "INUSE"]?qskip)' . "\n";
            $out .= ' same => n,GotoIf($["${CAPTAIN_QPAUSE}" = "BUSY"]?qskip)' . "\n";
            // Presence DND/away/busy/offline.
            $out .= ' same => n,Set(CAPTAIN_PRES=${' . EndpointName::presenceDeviceState($slug, $num) . "})\n";
            $out .= ' same => n,GotoIf($["${CAPTAIN_PRES}" = "INUSE"]?qskip)' . "\n";
            $out .= ' same => n,GotoIf($["${CAPTAIN_PRES}" = "BUSY"]?qskip)' . "\n";
            $out .= ' same => n,GotoIf($["${CAPTAIN_PRES}" = "ONHOLD"]?qskip)' . "\n";
            $out .= ' same => n,GotoIf($["${CAPTAIN_PRES}" = "UNAVAILABLE"]?qskip)' . "\n";
            if ($eps === []) {
                $out .= " same => n,Hangup(20)\n";
                $out .= " same => n(qskip),Hangup(17)\n";
                continue;
            }
            $callWaiting = array_key_exists('call_waiting', $meta) ? (bool) $meta['call_waiting'] : true;
            if (!$callWaiting) {
                $callDev = EndpointName::callStateDevice($slug, $num);
                $out .= ' same => n,Set(CAPTAIN_CALL=${DEVICE_STATE(' . $callDev . ")})\n";
                $out .= ' same => n,GotoIf($["${CAPTAIN_CALL}" = "INUSE"]?qskip)' . "\n";
                $out .= ' same => n,GotoIf($["${CAPTAIN_CALL}" = "RINGING"]?qskip)' . "\n";
                $out .= ' same => n,GotoIf($["${CAPTAIN_CALL}" = "BUSY"]?qskip)' . "\n";
                $out .= ' same => n,GotoIf($["${CAPTAIN_CALL}" = "ONHOLD"]?qskip)' . "\n";
            }
            $out .= $this->compileQueueAgentRing($eps, $timeout, $slug, $webrtcEps);
            $out .= " same => n,Hangup()\n";
            $out .= " same => n(qskip),Hangup(17)\n";
        }

        return $out . "\n";
    }

    /**
     * Ring registered contacts for a queue offer. No Progress()/Answer() on miss.
     *
     * @param list<string> $eps
     * @param array<string, true> $webrtcEps
     */
    private function compileQueueAgentRing(array $eps, int $timeout, string $slug, array $webrtcEps): string
    {
        $out = $this->compileDialSlice($eps, 'qag', $slug, $webrtcEps);
        $out .= ' same => n,GotoIf($["${CAPTAIN_DIAL}" = ""]?qoff)' . "\n";
        $out .= ' same => n,Set(__CAPTAIN_RINGTO=' . $timeout . ")\n";
        $out .= ' same => n,Set(__CAPTAIN_BLF=${EXTEN})' . "\n";
        $out .= ' same => n,Set(__CAPTAIN_CALLEE=${EXTEN})' . "\n";
        // Queue Local often has CALLERID=DID/DNID while CONNECTEDLINE is the real party.
        // Dial() presents CALLERID to the agent phone / portal softphone.
        $out .= ' same => n,GotoIf($["${CONNECTEDLINE(num)}" = "" | "${CONNECTEDLINE(num)}" = "<unknown>" | "${CONNECTEDLINE(num)}" = "unknown"]?cidkeep)' . "\n";
        $out .= ' same => n,Set(CALLERID(num)=${CONNECTEDLINE(num)})' . "\n";
        $out .= ' same => n,GotoIf($["${CONNECTEDLINE(name)}" = "" | "${CONNECTEDLINE(name)}" = "<unknown>" | "${CONNECTEDLINE(name)}" = "unknown"]?cidkeep)' . "\n";
        $out .= ' same => n,Set(CALLERID(name)=${CONNECTEDLINE(name)})' . "\n";
        $out .= " same => n(cidkeep),NoOp()\n";
        $out .= ' same => n,Set(CHANNEL(hangup_handler_push)=' . EndpointName::callClearContext($slug) . ",s,1)\n";
        $out .= ' same => n,Set(DEVICE_STATE(' . EndpointName::callStateDevice($slug, '${EXTEN}') . ")=RINGING)\n";
        $out .= ' same => n,Dial(${CAPTAIN_DIAL:1},' . $timeout . ',' . $this->ringDialFlags($slug) . ")\n";
        $out .= ' same => n,Set(DEVICE_STATE(' . EndpointName::callStateDevice($slug, '${EXTEN}') . ")=NOT_INUSE)\n";
        $out .= ' same => n,Goto(qdone)' . "\n";
        $out .= " same => n(qoff),Set(DIALSTATUS=CHANUNAVAIL)\n";
        $out .= " same => n(qdone),NoOp()\n";

        return $out;
    }

    /**
     * One Local destination per WebRTC endpoint. Do not restore "@" with
     * ${REPLACE(...,@)} - Asterisk parses @ before } as channel syntax and
     * leaves CAPTAIN_EP empty, so PJSIP_DIAL_CONTACTS never dials.
     *
     * @param array<string, array<string, true>> $webrtc
     */
    private function compileRingDeviceContext(string $slug, array $webrtc): string
    {
        $ctx = EndpointName::ringDevice($slug);
        $out = '[' . $ctx . "]\n";
        $seen = [];
        foreach ($webrtc as $eps) {
            foreach (array_keys($eps) as $ep) {
                $ep = (string) $ep;
                if ($ep === '' || isset($seen[$ep])) {
                    continue;
                }
                $seen[$ep] = true;
                $localExten = EndpointName::ringLocalExten($ep);
                $out .= 'exten => ' . $localExten . ",1,NoOp(CaptainPBX ring device " . $ep . ")\n";
                $out .= ' same => n,Set(CAPTAIN_PART=${PJSIP_DIAL_CONTACTS(' . $ep . ")})\n";
                $out .= ' same => n,GotoIf($["${CAPTAIN_PART}" = ""]?empty)' . "\n";
                $out .= ' same => n,Dial(${CAPTAIN_PART},${CAPTAIN_RINGTO},' . $this->ringDialFlags($slug) . ")\n";
                $out .= " same => n,Hangup()\n";
                $out .= " same => n(empty),Hangup()\n";
            }
        }
        if ($seen === []) {
            $out .= "; no webrtc devices\n";
        }

        return $out . "\n";
    }

    /** Caller hangup clears the shared extension lamp (desk SIP and portal). */
    private function compileCallBlfHangup(string $slug): string
    {
        $clear = EndpointName::callClearContext($slug);
        $out = 'exten => h,1,Gosub(' . $clear . ",s,1)\n";
        $out .= " same => n,NoOp()\n\n";

        return $out;
    }

    private function compileCallStateContext(string $slug): string
    {
        $ctx = EndpointName::callStateContext($slug);
        $dev = EndpointName::callStateDevice($slug, '${ARG1}');
        $out = '[' . $ctx . "]\n";
        // Answered → solid in-call on Custom:captain-call (desk SIP + portal).
        // Dial honors one U(); chain the answer greeting after BLF so the called desk hears it.
        $out .= "exten => s,1,GotoIf(\$[\"\${ARG1}\" = \"\"]?greet)\n";
        $out .= ' same => n,Set(DEVICE_STATE(' . $dev . ")=INUSE)\n";
        $out .= " same => n(greet),GotoIf(\$[\"\${CAPTAIN_NO_GREET}\" = \"1\"]?done)\n";
        $out .= " same => n,GotoIf(\$[\"\${CAPTAIN_GREET_IN}\" = \"\"]?done)\n";
        $out .= ' same => n,GosubIf($[${DIALPLAN_EXISTS(' . EndpointName::answerGreet($slug) . ',s,1)}]?'. EndpointName::answerGreet($slug) . ",s,1(in))\n";
        $out .= " same => n(done),Return()\n\n";

        return $out;
    }

    /**
     * Hangup during Dial() does not run the next priority. Clear caller + callee
     * lamps from a hangup handler (and the h extension as backup).
     */
    private function compileCallClearContext(string $slug): string
    {
        $ctx = EndpointName::callClearContext($slug);
        $out = '[' . $ctx . "]\n";
        $out .= "exten => s,1,NoOp(CaptainPBX BLF clear)\n";
        $out .= ' same => n,GotoIf($["${CAPTAIN_EXTEN}" = ""]?clrcal)' . "\n";
        $out .= ' same => n,Set(DEVICE_STATE(' . EndpointName::callStateDevice($slug, '${CAPTAIN_EXTEN}') . ")=NOT_INUSE)\n";
        $out .= ' same => n(clrcal),GotoIf($["${CAPTAIN_CALLEE}" = ""]?clrend)' . "\n";
        $out .= ' same => n,Set(DEVICE_STATE(' . EndpointName::callStateDevice($slug, '${CAPTAIN_CALLEE}') . ")=NOT_INUSE)\n";
        $out .= " same => n(clrend),Return()\n\n";

        return $out;
    }

    /**
     * @param array<string, array<string, mixed>> $numbers
     */
    private function compileRecordContext(string $slug, string $tenantId, array $numbers): string
    {
        $rec = EndpointName::record($slug);
        $recIn = EndpointName::recordInbound($slug);
        $recOut = EndpointName::recordOutbound($slug);
        $out = '[' . $rec . "]\n";
        $out .= "exten => s,1,NoOp(CaptainPBX record)\n";
        $out .= " same => n,GotoIf(\$[\"\${MIXMONITOR_FILENAME}\" != \"\"]?done)\n";
        $master = $this->recording->master($tenantId);
        if ($master === RecordingDialplan::MASTER_OFF) {
            $out .= " same => n,Set(__CAPTAIN_RECORD=never)\n";
            $out .= " same => n,Goto(done)\n";
        } elseif ($master === RecordingDialplan::MASTER_ALWAYS) {
            $out .= " same => n,Goto(start)\n";
        }
        $out .= " same => n,GotoIf(\$[\"\${CAPTAIN_RECORD}\" = \"no\"]?done)\n";
        $out .= " same => n,GotoIf(\$[\"\${CAPTAIN_RECORD}\" = \"never\"]?done)\n";
        $out .= " same => n,GotoIf(\$[\"\${CAPTAIN_RECORD}\" = \"yes\"]?start)\n";
        $out .= " same => n,GotoIf(\$[\"\${CAPTAIN_RECORD}\" = \"always\"]?start)\n";
        $out .= " same => n,Set(CAPTAIN_REC_HIT=)\n";
        $out .= " same => n,GotoIf(\$[\"\${ARG1}\" = \"\"]?skipin)\n";
        $out .= ' same => n,GosubIf($[${DIALPLAN_EXISTS(' . $recIn . ',${ARG1},1)}]?'. $recIn . ',${ARG1},1)' . "\n";
        $out .= " same => n(skipin),GotoIf(\$[\"\${CAPTAIN_REC_HIT}\" = \"yes\"]?start)\n";
        $out .= " same => n,GotoIf(\$[\"\${CAPTAIN_EXTEN}\" = \"\"]?skipout)\n";
        $out .= ' same => n,GosubIf($[${DIALPLAN_EXISTS(' . $recOut . ',${CAPTAIN_EXTEN},1)}]?'. $recOut . ',${CAPTAIN_EXTEN},1)' . "\n";
        $out .= " same => n(skipout),GotoIf(\$[\"\${CAPTAIN_REC_HIT}\" = \"yes\"]?start)\n";
        $out .= " same => n,GotoIf(\$[\"\${CAPTAIN_RECORD}\" = \"ondemand\"]?demand)\n";
        $out .= " same => n,GotoIf(\$[\"\${CAPTAIN_REC_HIT}\" = \"ondemand\"]?demand)\n";
        $out .= " same => n(done),Return()\n";
        $out .= " same => n(start),NoOp(CaptainPBX MixMonitor)\n";
        $out .= $this->recording->emitStart($tenantId);
        $out .= " same => n,GotoIf(\$[\"\${CHANNEL(userfield)}\" = \"\"]?ufempty)\n";
        $out .= " same => n,Set(CHANNEL(userfield)=\${CHANNEL(userfield)}\\;rec=1)\n";
        $out .= " same => n,Goto(ufdone)\n";
        $out .= " same => n(ufempty),Set(CHANNEL(userfield)=rec=1)\n";
        $out .= " same => n(ufdone),Return()\n";
        $out .= " same => n(demand),Set(__DYNAMIC_FEATURES=pauserec)\n";
        $out .= " same => n,Return()\n\n";

        $out .= '[' . $recIn . "]\n";
        $out .= $this->compileRecordHits($numbers, 'record_inbound');
        $out .= '[' . $recOut . "]\n";
        $out .= $this->compileRecordHits($numbers, 'record_outbound');

        return $out;
    }

    /**
     * @param array<string, array<string, mixed>> $numbers
     */
    private function compileRecordHits(array $numbers, string $field): string
    {
        $out = '';
        $any = false;
        foreach ($numbers as $num => $meta) {
            $num = (string) $num;
            if (preg_match('/^[0-9]{2,8}$/', $num) !== 1) {
                continue;
            }
            $mode = strtolower(trim((string) ($meta[$field] ?? 'no')));
            if ($mode !== 'yes' && $mode !== 'ondemand') {
                continue;
            }
            $any = true;
            $out .= 'exten => ' . $num . ',1,Set(CAPTAIN_REC_HIT=' . $mode . ")\n";
            $out .= " same => n,Return()\n";
        }
        if (!$any) {
            $out .= "; no {$field} yes/ondemand\n";
        }

        return $out . "\n";
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param array<string, mixed> $meta
     * @return list<string>
     */
    private function orderEndpoints(array $rows, array $meta): array
    {
        if ($rows === []) {
            return [];
        }
        $mode = strtolower(trim((string) ($meta['device_ring_mode'] ?? 'together')));
        if ($mode === 'ordered') {
            $rank = [];
            foreach (preg_split('/[\s,;]+/', (string) ($meta['device_ring_order'] ?? '')) ?: [] as $i => $id) {
                $id = trim((string) $id);
                if ($id !== '' && !array_key_exists($id, $rank)) {
                    $rank[$id] = (int) $i;
                }
            }
            usort(
                $rows,
                static function (array $a, array $b) use ($rank): int {
                    $ia = (string) ($a['id'] ?? '');
                    $ib = (string) ($b['id'] ?? '');
                    $ra = $rank[$ia] ?? PHP_INT_MAX;
                    $rb = $rank[$ib] ?? PHP_INT_MAX;
                    if ($ra !== $rb) {
                        return $ra <=> $rb;
                    }

                    return strcmp($ia, $ib);
                },
            );
        } else {
            usort(
                $rows,
                static fn (array $a, array $b): int => ((int) (!empty($a['webrtc']))) <=> ((int) (!empty($b['webrtc']))),
            );
        }

        return array_values(array_filter(
            array_map(
                static fn (array $r): string => (string) ($r['endpoint'] ?? ''),
                $rows,
            ),
            static fn (string $ep): bool => $ep !== '',
        ));
    }

    /**
     * After CF / FMFM: mailbox if enabled, otherwise a spoken status. Never Hangup with no audio.
     * VoiceMail Goto is followed by the same announcement so a missing mailbox still speaks.
     */
    private function compileFinalTreatment(string $num, bool $hasVm, string $vmExit): string
    {
        $out = " same => n,Progress()\n";
        $out .= " same => n,Answer()\n";
        $out .= " same => n,Wait(0.5)\n";
        if ($hasVm) {
            $out .= ' same => n,Set(VM_DIALSTATUS=${CAPTAIN_STATUS})' . "\n";
            $out .= ' same => n,Goto(' . $vmExit . ',' . $num . ",1)\n";
        }
        $out .= ' same => n,' . UnansweredReturn::check() . "\n";
        $out .= ' same => n,GotoIf($["${CAPTAIN_STATUS}" = "BUSY"]?busy_ann)' . "\n";
        $out .= ' same => n,GotoIf($["${CAPTAIN_STATUS}" = "CONGESTION"]?busy_ann)' . "\n";
        $out .= " same => n(unavail_ann),Playback(vm-theperson)\n";
        $out .= ' same => n,SayDigits(' . $num . ")\n";
        $out .= " same => n,Playback(vm-isunavail)\n";
        $out .= " same => n,Goto(done)\n";
        $out .= " same => n(busy_ann),Busy(8)\n";
        $out .= " same => n(done),Hangup()\n";

        return $out;
    }

    /** Unknown dialed digits: announcement then congestion. Included last so real routes win. */
    private function compileUnmatchedContext(string $slug): string
    {
        $ctx = EndpointName::unmatched($slug);
        $play = ' same => n,Progress()' . "\n"
            . " same => n,Answer()\n"
            . " same => n,Wait(1)\n"
            . " same => n,Playback(silence/1&cannot-complete-as-dialed&check-number-dial-again)\n"
            . " same => n,Congestion(5)\n"
            . " same => n,Hangup()\n";

        $out = '[' . $ctx . "]\n";
        $out .= "exten => _X.,1,NoOp(CaptainPBX unmatched \${EXTEN})\n";
        $out .= $play;
        $out .= "exten => _*X.,1,NoOp(CaptainPBX unmatched \${EXTEN})\n";
        $out .= $play;

        return $out . "\n";
    }

    /**
     * Map Dial() results so callee decline/reject is BUSY (CFB, busy VM, busy tone).
     * chan_pjsip often reports SIP 603 Decline as NOANSWER; Q.850 21 still means reject.
     * True caller abandon (CANCEL + normal clearing) still jumps to done.
     */
    private function normalizeDialStatus(): string
    {
        $out = ' same => n,GotoIf($["${CAPTAIN_STATUS}" = "DONTCALL"]?as_busy)' . "\n";
        $out .= ' same => n,GotoIf($["${CAPTAIN_STATUS}" = "CONGESTION"]?as_busy)' . "\n";
        // Q.850 17 = user busy (SIP 486). 21 = call rejected (SIP 603 Decline).
        // Apply even when DIALSTATUS is NOANSWER - that is how many phones report Decline.
        $out .= ' same => n,GotoIf($["${HANGUPCAUSE}" = "17"]?as_busy)' . "\n";
        $out .= ' same => n,GotoIf($["${HANGUPCAUSE}" = "21"]?as_busy)' . "\n";
        $out .= ' same => n,GotoIf($["${CAPTAIN_STATUS}" != "CANCEL"]?status_ok)' . "\n";
        // 16 = normal clearing (caller hung up while ringing). Other CANCEL = callee reject.
        $out .= ' same => n,GotoIf($["${HANGUPCAUSE}" = "16"]?done)' . "\n";
        $out .= ' same => n,GotoIf($["${HANGUPCAUSE}" = "18"]?as_noanswer)' . "\n";
        $out .= ' same => n,GotoIf($["${HANGUPCAUSE}" = "19"]?as_noanswer)' . "\n";
        $out .= " same => n(as_busy),Set(CAPTAIN_STATUS=BUSY)\n";
        $out .= ' same => n,Goto(status_ok)' . "\n";
        $out .= " same => n(as_noanswer),Set(CAPTAIN_STATUS=NOANSWER)\n";
        $out .= ' same => n(status_ok),NoOp(CaptainPBX status ${CAPTAIN_STATUS})' . "\n";

        return $out;
    }

    /**
     * Ring Follow Me targets with the same contact resolution as desk dial
     * (PJSIP_DIAL_CONTACTS + WebRTC Local). Bare PJSIP/user\@domain fails with
     * "No route to destination" when the AOR has no contact URI in the Dial string.
     *
     * @param list<string> $fmfmList
     * @param array<string, list<string>> $allEndpoints
     * @param array<string, true> $allWebrtcEps
     */
    private function compileFmfm(
        bool $enabled,
        string $strategy,
        array $fmfmList,
        array $allEndpoints,
        array $allWebrtcEps,
        string $extensions,
        int $timeout,
        string $answerLabel,
        bool $gateOnDeskStatus,
        string $slug,
    ): string {
        if (!$enabled || $fmfmList === []) {
            return '';
        }
        $out = '';
        if ($gateOnDeskStatus) {
            // Run FMFM for desk NOANSWER / CHANUNAVAIL / BUSY (CFB already jumped away when set).
            $out .= ' same => n,GotoIf($["${CAPTAIN_STATUS}" = "NOANSWER"]?fmfm)' . "\n";
            $out .= ' same => n,GotoIf($["${CAPTAIN_STATUS}" = "CHANUNAVAIL"]?fmfm)' . "\n";
            $out .= ' same => n,GotoIf($["${CAPTAIN_STATUS}" = "BUSY"]?fmfm)' . "\n";
            $out .= ' same => n,Goto(fmfm_done)' . "\n";
            $out .= " same => n(fmfm),NoOp(CaptainPBX FMFM)\n";
        } else {
            $out .= " same => n,NoOp(CaptainPBX FMFM)\n";
        }
        $flags = $slug !== '' ? $this->ringDialFlags($slug) : 'tTXxWwr';
        if ($strategy === 'ringall') {
            $eps = $this->fmfmEndpointIds($fmfmList, $allEndpoints);
            if ($eps === []) {
                $locals = [];
                foreach ($fmfmList as $dest) {
                    $locals[] = 'Local/' . $dest . '@' . $extensions;
                }
                $out .= ' same => n,Dial(' . implode('&', $locals) . ',' . $timeout . ",tTXxWwr)\n";
                $out .= ' same => n,GotoIf($["${DIALSTATUS}" = "ANSWER"]?' . $answerLabel . ")\n";
            } else {
                $out .= $this->compileDialSlice($eps, 'fm', $slug, $allWebrtcEps);
                $out .= ' same => n,GotoIf($["${CAPTAIN_DIAL}" = ""]?fmfm_skip)' . "\n";
                $out .= " same => n,Set(__CAPTAIN_RINGTO=" . $timeout . ")\n";
                $out .= ' same => n,Dial(${CAPTAIN_DIAL:1},' . $timeout . ',' . $flags . ")\n";
                $out .= ' same => n,GotoIf($["${DIALSTATUS}" = "ANSWER"]?' . $answerLabel . ")\n";
                $out .= " same => n(fmfm_skip),NoOp()\n";
            }
        } else {
            foreach ($fmfmList as $i => $dest) {
                $eps = $this->fmfmEndpointIds([$dest], $allEndpoints);
                if ($eps === []) {
                    $out .= ' same => n,Dial(Local/' . $dest . '@' . $extensions . ',' . $timeout . ",tTXxWwr)\n";
                    $out .= ' same => n,GotoIf($["${DIALSTATUS}" = "ANSWER"]?' . $answerLabel . ")\n";
                    continue;
                }
                $prefix = 'fm' . $i;
                $out .= $this->compileDialSlice($eps, $prefix, $slug, $allWebrtcEps);
                $out .= ' same => n,GotoIf($["${CAPTAIN_DIAL}" = ""]?' . $prefix . '_skip)' . "\n";
                $out .= " same => n,Set(__CAPTAIN_RINGTO=" . $timeout . ")\n";
                $out .= ' same => n,Dial(${CAPTAIN_DIAL:1},' . $timeout . ',' . $flags . ")\n";
                $out .= ' same => n,GotoIf($["${DIALSTATUS}" = "ANSWER"]?' . $answerLabel . ")\n";
                $out .= ' same => n(' . $prefix . "_skip),NoOp()\n";
            }
        }
        if ($gateOnDeskStatus) {
            $out .= " same => n(fmfm_done),NoOp(CaptainPBX FMFM end)\n";
        }

        return $out;
    }

    /**
     * @param list<string> $dests
     * @param array<string, list<string>> $allEndpoints
     * @return list<string>
     */
    private function fmfmEndpointIds(array $dests, array $allEndpoints): array
    {
        $parts = [];
        foreach ($dests as $dest) {
            foreach ($allEndpoints[$dest] ?? [] as $ep) {
                $ep = (string) $ep;
                if ($ep !== '' && !in_array($ep, $parts, true)) {
                    $parts[] = $ep;
                }
            }
        }

        return $parts;
    }

    /**
     * @return list<string>
     */
    private function parseFmfmList(string $raw, string $self): array
    {
        $parts = preg_split('/[\s,;]+/', $raw) ?: [];
        $out = [];
        foreach ($parts as $part) {
            $dest = $this->safeLocalDest((string) $part);
            if ($dest === null || $dest === $self || in_array($dest, $out, true)) {
                continue;
            }
            $out[] = $dest;
        }

        return $out;
    }

    private function safeLocalDest(string $dest): ?string
    {
        $dest = trim($dest);
        if ($dest === '' || !preg_match('/^[0-9]{3,8}$/', $dest)) {
            return null;
        }

        return $dest;
    }
}
