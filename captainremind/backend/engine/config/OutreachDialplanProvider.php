<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainRemind\Engine\Config;

use CaptainPbx\CaptainCore\Dialplan\DialplanFragment;
use CaptainPbx\CaptainCore\Dialplan\DialplanProvider;

/**
 * Shared contexts for automated calls. They are the same for every tenant: everything that differs
 * per call (tenant, number, sound files, key actions) arrives as inherited channel variables set by
 * the engine at originate time. Nothing includes these contexts, so phones cannot dial into them.
 *
 *   captain-outreach-call    rings the person through the tenant's outbound routes (or an extension
 *                            for test calls) and runs the script on the answered leg
 *   captain-outreach-script  answering machine check, identity check, message, keys, results
 *   captain-outreach-hold    where the originating half of the Local channel ends up
 *
 * Progress is reported with UserEvent(CaptainOutreach, …) which captain-events turns into
 * outreach.* domain events.
 */
final class OutreachDialplanProvider implements DialplanProvider
{
    public const CALL_CONTEXT = 'captain-outreach-call';
    public const SCRIPT_CONTEXT = 'captain-outreach-script';
    public const HOLD_CONTEXT = 'captain-outreach-hold';

    /** Extension of the originated Local channel. Shows as the CDR source when no caller ID number is set. */
    public const CALL_EXTEN = 'remind';

    public function fragments(): array
    {
        return [
            new DialplanFragment(self::CALL_CONTEXT, $this->call(), 'captainremind'),
            new DialplanFragment(self::SCRIPT_CONTEXT, $this->script(), 'captainremind'),
            new DialplanFragment(self::HOLD_CONTEXT, '[' . self::HOLD_CONTEXT . "]\nexten => s,1,Hangup()\n", 'captainremind'),
        ];
    }

    private function event(string $stage, string $extra = ''): string
    {
        return 'UserEvent(CaptainOutreach,Tenant: ${CAPTAIN_OR_TENANT},Attempt: ${CAPTAIN_OR_ATTEMPT},Stage: ' . $stage . $extra . ')';
    }

    private function call(): string
    {
        $b = '[' . self::CALL_CONTEXT . "]\n";
        $b .= 'exten => ' . self::CALL_EXTEN . ",1,NoOp(CaptainPBX outreach call)\n";
        $b .= ' same => n,GotoIf($["${CAPTAIN_OR_ATTEMPT}" = ""]?end)' . "\n";
        $b .= ' same => n,Set(CHANNEL(accountcode)=${CAPTAIN_OR_TENANT})' . "\n";
        $b .= ' same => n,ExecIf($["${CAPTAIN_OR_CIDNUM}" != ""]?Set(CALLERID(num)=${CAPTAIN_OR_CIDNUM}))' . "\n";
        $b .= ' same => n,ExecIf($["${CAPTAIN_OR_CIDNAME}" != ""]?Set(CALLERID(name)=${CAPTAIN_OR_CIDNAME}))' . "\n";
        $b .= ' same => n,Dial(Local/${CAPTAIN_OR_NUMBER}@${CAPTAIN_OR_DIALCTX},${CAPTAIN_OR_RING},U(' . self::SCRIPT_CONTEXT . "^s^1))\n";
        $b .= ' same => n,' . $this->event('dial', ',Status: ${DIALSTATUS},Cause: ${HANGUPCAUSE}') . "\n";
        $b .= " same => n(end),Hangup()\n";

        return $b;
    }

    private function script(): string
    {
        $ev = fn (string $stage, string $extra = ''): string => ' same => n,' . $this->event($stage, $extra) . "\n";
        $abort = " same => n,Set(GOSUB_RESULT=ABORT)\n same => n,Return()\n";

        $b = '[' . self::SCRIPT_CONTEXT . "]\n";
        $b .= "exten => s,1,NoOp(CaptainPBX outreach script)\n";
        $b .= ' same => n,Set(CHANNEL(hangup_handler_push)=' . self::SCRIPT_CONTEXT . ",hup,1)\n";
        $b .= ' same => n,Set(CHANNEL(language)=${CAPTAIN_OR_LANG})' . "\n";
        $b .= " same => n,Set(CAPTAIN_OR_RESULT=)\n";
        $b .= " same => n,Set(CAPTAIN_OR_KEYS=)\n";
        $b .= " same => n,Set(CAPTAIN_OR_AMDR=off)\n";
        // Answering machine check.
        $b .= ' same => n,GotoIf($["${CAPTAIN_OR_AMD}" != "1"]?human)' . "\n";
        $b .= " same => n,AMD()\n";
        $b .= ' same => n,Set(CAPTAIN_OR_AMDR=${TOLOWER(${AMDSTATUS})})' . "\n";
        $b .= ' same => n,GotoIf($["${AMDSTATUS}" != "MACHINE"]?human)' . "\n";
        $b .= $ev('answered', ',Amd: machine,Linkedid: ${CHANNEL(linkedid)}');
        $b .= ' same => n,GotoIf($["${CAPTAIN_OR_MACHINE}" = ""]?mhang)' . "\n";
        $b .= " same => n,WaitForSilence(1500,1,20)\n";
        $b .= ' same => n,Playback(${CAPTAIN_OR_MACHINE})' . "\n";
        $b .= " same => n,Set(CAPTAIN_OR_RESULT=machine_message)\n";
        $b .= $abort;
        $b .= " same => n(mhang),Set(CAPTAIN_OR_RESULT=machine)\n";
        $b .= $abort;
        $b .= ' same => n(human),' . $this->event('answered', ',Amd: ${CAPTAIN_OR_AMDR},Linkedid: ${CHANNEL(linkedid)}') . "\n";
        // Identity check before any details.
        $b .= ' same => n,GotoIf($["${CAPTAIN_OR_GATE}" = ""]?main)' . "\n";
        $b .= " same => n,Set(CAPTAIN_OR_TRY=0)\n";
        $b .= ' same => n(gate),Read(CAPTAIN_OR_IN,${CAPTAIN_OR_GATEPLAY},${LEN(${CAPTAIN_OR_GATE})},,1,7)' . "\n";
        $b .= ' same => n,GotoIf($["${CAPTAIN_OR_IN}" = "${CAPTAIN_OR_GATE}"]?main)' . "\n";
        $b .= ' same => n,Set(CAPTAIN_OR_TRY=$[${CAPTAIN_OR_TRY} + 1])' . "\n";
        $b .= ' same => n,GotoIf($[${CAPTAIN_OR_TRY} < 2]?gate)' . "\n";
        $b .= ' same => n,ExecIf($["${CAPTAIN_OR_GATEFAIL}" != ""]?Playback(${CAPTAIN_OR_GATEFAIL}))' . "\n";
        $b .= ' same => n,Set(CAPTAIN_OR_RESULT=${IF($["${CAPTAIN_OR_IN}" = ""]?no_response:wrong_person)})' . "\n";
        $b .= $abort;
        // Message and keys. The message is the prompt of Read(), so a key can be pressed at any time.
        $b .= " same => n(main),Set(CAPTAIN_OR_TRY=0)\n";
        $b .= " same => n,Set(CAPTAIN_OR_PROMPT=\${CAPTAIN_OR_ASK})\n";
        $b .= ' same => n(ask),Read(CAPTAIN_OR_IN,${CAPTAIN_OR_PROMPT},1,,1,7)' . "\n";
        $b .= ' same => n,GotoIf($["${CAPTAIN_OR_IN}" = ""]?noin)' . "\n";
        $b .= ' same => n,Set(CAPTAIN_OR_KEYS=${CAPTAIN_OR_KEYS}${CAPTAIN_OR_IN})' . "\n";
        $b .= ' same => n,Set(CAPTAIN_OR_ACT=${CAPTAIN_OR_K${CAPTAIN_OR_IN}})' . "\n";
        $b .= ' same => n,GotoIf($["${CAPTAIN_OR_ACT}" = ""]?bad)' . "\n";
        $b .= ' same => n,Goto(act${CUT(CAPTAIN_OR_ACT,:,1)})' . "\n";
        // result: record, reply, hang up.
        $b .= ' same => n(actresult),Set(CAPTAIN_OR_RESULT=${CUT(CAPTAIN_OR_ACT,:,2)})' . "\n";
        $b .= $ev('result', ',Result: ${CAPTAIN_OR_RESULT},Keys: ${CAPTAIN_OR_KEYS}');
        $b .= ' same => n,Set(CAPTAIN_OR_REPLY=${CAPTAIN_OR_R${CAPTAIN_OR_IN}})' . "\n";
        $b .= ' same => n,ExecIf($["${CAPTAIN_OR_REPLY}" != ""]?Playback(${CAPTAIN_OR_REPLY}))' . "\n";
        $b .= $abort;
        // confirm: same key again before recording (cancellations).
        $b .= ' same => n(actconfirm),Set(CAPTAIN_OR_FIRST=${CAPTAIN_OR_IN})' . "\n";
        $b .= ' same => n,Read(CAPTAIN_OR_IN,${CAPTAIN_OR_C${CAPTAIN_OR_FIRST}},1,,1,7)' . "\n";
        $b .= ' same => n,GotoIf($["${CAPTAIN_OR_IN}" != "${CAPTAIN_OR_FIRST}"]?again)' . "\n";
        $b .= ' same => n,Set(CAPTAIN_OR_KEYS=${CAPTAIN_OR_KEYS}${CAPTAIN_OR_IN})' . "\n";
        $b .= ' same => n,Goto(actresult)' . "\n";
        $b .= ' same => n(again),Set(CAPTAIN_OR_PROMPT=${CAPTAIN_OR_MENU})' . "\n";
        $b .= " same => n,Goto(ask)\n";
        // transfer: play the reply on this answered leg, then Dial the agent so this person stays.
        $b .= ' same => n(acttransfer),Set(CAPTAIN_OR_RESULT=${CUT(CAPTAIN_OR_ACT,:,2)})' . "\n";
        $b .= $ev('result', ',Result: ${CAPTAIN_OR_RESULT},Keys: ${CAPTAIN_OR_KEYS}');
        $b .= ' same => n,Set(CAPTAIN_OR_REPLY=${CAPTAIN_OR_R${CAPTAIN_OR_IN}})' . "\n";
        $b .= ' same => n,ExecIf($["${CAPTAIN_OR_REPLY}" != ""]?Playback(${CAPTAIN_OR_REPLY}))' . "\n";
        $b .= ' same => n,Set(CAPTAIN_OR_XFER=${CAPTAIN_OR_X${CAPTAIN_OR_IN}})' . "\n";
        $b .= ' same => n,GotoIf($["${CAPTAIN_OR_XFER}" = ""]?xferhang)' . "\n";
        // t only: the agent may pass the call on; the person called gets no feature codes.
        $b .= ' same => n,Dial(Local/${CAPTAIN_OR_XFER},${CAPTAIN_OR_RING},t)' . "\n";
        $b .= " same => n(xferhang),Set(GOSUB_RESULT=ABORT)\n";
        $b .= " same => n,Return()\n";
        // repeat: play the whole message again (counts as a try so it cannot loop forever).
        $b .= ' same => n(actrepeat),Set(CAPTAIN_OR_TRY=$[${CAPTAIN_OR_TRY} + 1])' . "\n";
        $b .= ' same => n,GotoIf($[${CAPTAIN_OR_TRY} > 3]?noin2)' . "\n";
        $b .= ' same => n,Set(CAPTAIN_OR_PROMPT=${CAPTAIN_OR_ASK})' . "\n";
        $b .= " same => n,Goto(ask)\n";
        $b .= " same => n(bad),Playback(option-is-invalid)\n";
        $b .= ' same => n,Set(CAPTAIN_OR_PROMPT=${CAPTAIN_OR_MENU})' . "\n";
        $b .= ' same => n(noin),Set(CAPTAIN_OR_TRY=$[${CAPTAIN_OR_TRY} + 1])' . "\n";
        $b .= ' same => n,Set(CAPTAIN_OR_PROMPT=${CAPTAIN_OR_MENU})' . "\n";
        $b .= ' same => n,GotoIf($[${CAPTAIN_OR_TRY} < 3]?ask)' . "\n";
        $b .= ' same => n(noin2),ExecIf($["${CAPTAIN_OR_NOIN}" != ""]?Playback(${CAPTAIN_OR_NOIN}))' . "\n";
        $b .= " same => n,Set(CAPTAIN_OR_RESULT=no_response)\n";
        $b .= $abort;
        // Hangup handler: the final word on every answered call.
        $b .= 'exten => hup,1,' . $this->event('hangup', ',Result: ${CAPTAIN_OR_RESULT},Keys: ${CAPTAIN_OR_KEYS},Amd: ${CAPTAIN_OR_AMDR},Linkedid: ${CHANNEL(linkedid)}') . "\n";
        $b .= " same => n,Return()\n";

        return $b;
    }
}
