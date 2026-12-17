<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainAi\Config;

use CaptainPbx\CaptainCore\Asterisk\EndpointName;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Destination\DestinationRef;
use CaptainPbx\CaptainCore\Destination\DestinationRegistry;
use CaptainPbx\CaptainCore\Dialplan\AiStep;
use CaptainPbx\CaptainCore\Dialplan\DialplanFragment;
use CaptainPbx\CaptainCore\Dialplan\DialplanProvider;
use CaptainPbx\CaptainCore\Dialplan\UnansweredReturn;
use CaptainPbx\CaptainCore\Logging\AppLogger;
use CaptainPbx\CaptainCore\Module\ModuleManager;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;
use CaptainPbx\Modules\CaptainAi\Agent\AgentHandoff;
use CaptainPbx\Modules\CaptainAi\Agent\AgentLines;
use CaptainPbx\Modules\CaptainAi\Agent\AgentProtection;
use CaptainPbx\Modules\CaptainAi\Agent\AgentRecordings;
use CaptainPbx\Modules\CaptainAi\Agent\AgentService;
use CaptainPbx\Modules\CaptainAi\Agent\LocalSignature;
use CaptainPbx\Modules\CaptainAi\Http\AgentInternalController;

/**
 * One context per agent. "run" is a subroutine that sets CAPTAIN_AI_RESULT (else, finished or blocked)
 * and CAPTAIN_AI_REASON, or transfers the call. "s" is the direct destination and ends in the
 * agent's own fallback.
 *
 * No caller is dropped without a word. A transfer nobody answers comes to "back": the agent takes the
 * caller again once, after that the fallback does. A fallback nobody answers ends in "bye".
 */
final class AgentDialplanProvider implements DialplanProvider
{
    public const BRIDGE = '127.0.0.1:9094';

    /** Where the bridge tells how a call ended. */
    public const RESULT = 'http://127.0.0.1:9095/result';

    /** Places that may have nobody to answer. A menu or a mailbox always takes the caller. */
    private const PEOPLE = ['extension', 'ringgroup', 'queue'];

    /** AI attempts in one call before it goes to the agent's fixed fallback. */
    public const MAX_TRIES = 2;

    /** Results of an earlier place must not be read as the next one's. */
    private const FRESH = ['Set(QUEUESTATUS=)', 'Set(CAPTAIN_STATUS=)', 'Set(DIALSTATUS=)', 'Set(CAPTAIN_QCID=)'];

    private const API = 'https://127.0.0.1/api/v1/captainai/internal';

    public function __construct(
        private readonly AgentService $agents,
        private readonly AgentLines $lines,
        private readonly AgentRecordings $recordings,
        private readonly DestinationRegistry $destinations,
        private readonly LocalSignature $signature,
        private readonly TenantLookup $tenants,
        private readonly ModuleManager $modules,
        private readonly AppLogger $log,
    ) {
    }

    public function fragments(): array
    {
        if (!$this->modules->isEnabled('captainai')) {
            return [];
        }
        $out = [];
        foreach ($this->tenants->activeTenants() as $t) {
            $slug = (string) $t['slug'];
            if (preg_match('/^[a-z0-9-]+$/', $slug) !== 1) {
                continue;
            }
            try {
                $ctx = TenantContext::forTenant((string) $t['id']);
                foreach ($this->agents->rows($ctx) as $agent) {
                    $name = EndpointName::aiAgent($slug, (string) $agent['id']);
                    $out[] = new DialplanFragment($name, $this->body($ctx, $slug, $name, $agent), 'captainai');
                }
            } catch (\Throwable $e) {
                $this->log->error('captainai', 'dialplan', 'Voice agent dialplan skipped for ' . $slug . ': ' . $e->getMessage());
            }
        }

        return $out;
    }

    /** @param array<string, mixed> $agent */
    private function body(TenantContext $ctx, string $slug, string $name, array $agent): string
    {
        $tid = (string) $ctx->tenantId();
        $fallback = $this->compile($ctx, (string) $agent['fallback_type'], $agent['fallback_id'], $agent['fallback_arg']);
        $same = static fn (string ...$apps): string => implode('', array_map(static fn (string $a): string => ' same => n,' . $a . "\n", $apps));

        $b = '[' . $name . "]\n";
        $b .= "exten => s,1,NoOp(Voice agent)\n";
        $b .= $same(
            'Set(__CAPTAIN_TENANT_SLUG=' . $slug . ')',
            'Set(' . AiStep::HOME . '=)',
            'Set(' . AiStep::ELSE_PATH . '=)',
            'Goto(talk,1)',
        );
        $b .= "\nexten => talk,1,Gosub(run,1)\n";
        $b .= $same(
            'GotoIf($["${CAPTAIN_AI_RESULT}" = "finished"]?done,1)',
            'GotoIf($["${CAPTAIN_AI_RESULT}" = "blocked"]?blocked,1)',
            'Goto(fallback,1)',
        );
        $b .= "\nexten => blocked,1,Goto(" . (AgentProtection::of($agent)['blocked'] === 'hangup' ? 'done' : 'fallback') . ",1)\n";
        $b .= "\nexten => done,1,Hangup()\n";
        $missed = 'Set(CAI_R=${CURL(' . self::API . '/missed?tenant=' . $tid . '&call_id=${URIENCODE(${CHANNEL(linkedid)})}&why=${URIENCODE(${CAI_WHY})})})';
        $why = 'Set(CAI_WHY=${IF($["${QUEUESTATUS}" != ""]?${QUEUESTATUS}:${IF($["${CAPTAIN_STATUS}" != ""]?${CAPTAIN_STATUS}:${DIALSTATUS})})})';
        $toPerson = in_array((string) $agent['fallback_type'], self::PEOPLE, true);
        $b .= "\nexten => fallback,1,NoOp(Voice agent fallback)\n";
        // An IVR step may have its own path, then that is used once instead.
        $b .= $same('GotoIf($["${' . AiStep::ELSE_PATH . '}" != ""]?other,1)');
        if ($fallback === null || (string) $agent['fallback_type'] === 'hangup') {
            $b .= $same(UnansweredReturn::clear(), 'Goto(bye,1)');
        } else {
            $b .= $same(
                'CELGenUserEvent(AI_FALLBACK,' . self::safe((string) $agent['fallback_type']) . ')',
                $this->lines->play($ctx, $agent, 'hold'),
                ...self::FRESH,
                ...[$toPerson ? UnansweredReturn::set($name, 'bye') : UnansweredReturn::clear()],
                ...$fallback,
                ...[$toPerson ? 'Goto(bye,1)' : 'Hangup()'],
            );
        }
        $b .= "\nexten => other,1,Set(CAI_TO=\${" . AiStep::ELSE_PATH . "})\n" . $same(
            'Set(' . AiStep::ELSE_PATH . '=)',
            'CELGenUserEvent(AI_FALLBACK,ivr)',
            ...self::FRESH,
            ...[UnansweredReturn::clear(), 'Goto(${CAI_TO})'],
        );
        $b .= "\nexten => bye,1,NoOp(Nobody answered the fallback)\n" . $same($why, $missed);
        $b .= $same($this->lines->play($ctx, $agent, 'bye'), 'Hangup()');
        $b .= "\nexten => back,1,NoOp(Nobody answered the transfer)\n" . $same(
            UnansweredReturn::clear(),
            $why,
            'CELGenUserEvent(AI_UNANSWERED,${FILTER(A-Z,${CAI_WHY})})',
            // On the way to the fallback the caller may still reach a person, so nothing is reported yet.
            ...(AgentHandoff::of($agent)['unanswered'] === 'agent' ? [
                'GotoIf($["${CAI_BACK}" = "1"]?sorry)',
                $missed,
                'Set(CAI_BACK=1)',
                // The IVR step runs the agent again, so its own paths still count.
                'GotoIf($["${' . AiStep::HOME . '}" != ""]?${' . AiStep::HOME . '})',
                'Goto(talk,1)',
            ] : []),
        );
        $b .= ' same => n(sorry),' . $this->lines->play($ctx, $agent, 'sorry') . "\n" . $same('Goto(fallback,1)');

        $b .= "\nexten => run,1,Set(CAPTAIN_AI_RESULT=else)\n";
        $b .= $same(
            'Set(CAPTAIN_AI_REASON=error)',
            UnansweredReturn::clear(),
            'Set(__CAPTAIN_AI_TRIES=$[0${CAPTAIN_AI_TRIES} + 1])',
            'GotoIf($[${CAPTAIN_AI_TRIES} > ' . self::MAX_TRIES . ']?many)',
            'Answer()',
            'Set(CURLOPT(ssl_verifypeer)=0)',
            'Set(CURLOPT(ssl_verifyhost)=0)',
            'Set(CURLOPT(conntimeout)=2)',
            'Set(CURLOPT(httptimeout)=4)',
            // Headers add up on a channel, so this one is set once per call.
            'ExecIf($["${CAI_LOCAL}" = ""]?Set(CURLOPT(httpheader)=' . AgentInternalController::TENANT_HEADER . ': ' . $this->signature->tenantKey($tid) . '))',
            'Set(CAI_LOCAL=1)',
            'Set(CAI_R=${CURL(' . self::API . '/start?tenant=' . $tid . '&agent=' . $agent['id'] . '&call_id=${URIENCODE(${CHANNEL(linkedid)})}&from=${URIENCODE(${CALLERID(num)})}&to=${URIENCODE(${CALLERID(dnid)})}&test=${FILTER(1,${CAPTAIN_AI_TEST})})})',
            'Set(CAI_S=${FILTER(a-f0-9\\-,${CUT(CAI_R,:,2)})})',
            'GotoIf($["${CUT(CAI_R,:,1)}" != "ok"]?refused)',
            'GotoIf($[${LEN(${CAI_S})} != 36]?out)',
            'GotoIf($["${CUT(CAI_R,:,3)}" != "1"]?speak)',
            'GotoIf($["${CAI_TOLD}" = "1"]?tape)',
            ...[...$this->recordings->noticeApps($tid), 'Set(CAI_TOLD=1)'],
        );
        // Only the agent's part. It starts with the agent, so the times of the transcript fit.
        $b .= ' same => n(tape),MixMonitor(' . $this->recordings->prepareDir($tid) . "/\${CAI_S}.wav,i(CAI_TAPE))\n";
        $b .= ' same => n(speak),CELGenUserEvent(AI_START,' . self::safe((string) $agent['name']) . ")\n";
        $b .= $same(
            // Without TryExec a bridge that is down would end the call.
            'TryExec(AudioSocket(${CAI_S},' . self::BRIDGE . '))',
            // What a person says afterwards follows the recording rules of that person's extension.
            'ExecIf($["${CAI_TAPE}" != ""]?StopMixMonitor(${CAI_TAPE}))',
            'Set(CAI_TAPE=)',
            // The bridge knows at once. Only when it is gone the server is asked.
            'Set(CAI_R=${CURL(' . self::RESULT . '?session=${CAI_S})})',
            'GotoIf($["${CUT(CAI_R,:,2)}" != ""]?known)',
            'Set(CAI_R=${CURL(' . self::API . '/result?tenant=' . $tid . '&session=${CAI_S})})',
        );
        $b .= ' same => n(known),Set(CAPTAIN_AI_REASON=${FILTER(abcdefghijklmnopqrstuvwxyz0123456789_,${CUT(CAI_R,:,2)})})' . "\n";
        $b .= $same(
            'Set(CAI_LABEL=${FILTER(A-Za-z0-9 .\\-,${CUT(CAI_R,:,3)})})',
            'Set(CAI_R=${CUT(CAI_R,:,1)})',
            'CELGenUserEvent(AI_END,${CAPTAIN_AI_REASON})',
            'ExecIf($[${LEN(${CAI_LABEL})} > 0]?Set(CALLERID(name)=${CAI_LABEL}))',
            'ExecIf($["${CAI_R}" = "finished" | "${CAI_R}" = "blocked"]?Set(CAPTAIN_AI_RESULT=${CAI_R}))',
        );
        $targets = '';
        foreach (AgentService::transfers($agent) as $t) {
            $key = (string) ($t['key'] ?? '');
            $apps = preg_match('/^t[0-9a-f]{8}$/', $key) === 1 ? $this->compile($ctx, (string) $t['type'], $t['id'], $t['arg']) : null;
            if ($apps === null) {
                continue;
            }
            $b .= $same('GotoIf($["${CAI_R}" = "' . $key . '"]?' . $key . ',1)');
            $toPerson = in_array((string) $t['type'], self::PEOPLE, true);
            $targets .= "\nexten => {$key},1,StackPop()\n" . $same(
                'CELGenUserEvent(AI_TRANSFER,' . self::safe((string) $t['name']) . ')',
                ...self::FRESH,
                ...[$toPerson ? UnansweredReturn::set($name, 'back') : UnansweredReturn::clear()],
                ...$apps,
                ...[$toPerson ? 'Goto(back,1)' : 'Hangup()'],
            );
        }
        $b .= $same('Return()');
        $b .= ' same => n(refused),Set(CAPTAIN_AI_REASON=${FILTER(abcdefghijklmnopqrstuvwxyz0123456789_,${CUT(CAI_R,:,2)})})' . "\n";
        $b .= $same(
            'ExecIf($["${CUT(CAI_R,:,1)}" = "blocked"]?Set(CAPTAIN_AI_RESULT=blocked))',
            'CELGenUserEvent(AI_SKIPPED,${CAPTAIN_AI_REASON})',
        );
        $b .= " same => n(out),Return()\n";
        $b .= " same => n(many),Set(CAPTAIN_AI_REASON=too_many_tries)\n";
        // A menu whose Else leads back here must not go round for ever.
        $b .= $fallback !== null ? $same('StackPop()', 'Set(' . AiStep::ELSE_PATH . '=)', 'Goto(fallback,1)') : $same('GotoIf($[${CAPTAIN_AI_TRIES} > 6]?bye,1)', 'Return()');

        return $b . $targets;
    }

    private static function safe(string $s): string
    {
        return trim(preg_replace('/[^A-Za-z0-9 ._-]/', '', $s) ?? '');
    }

    /** @return list<string>|null null when the target no longer exists */
    private function compile(TenantContext $ctx, string $type, mixed $id, mixed $arg): ?array
    {
        try {
            return $this->destinations->compile($ctx, new DestinationRef($type, $id !== null ? (string) $id : null, $arg !== null ? (string) $arg : null));
        } catch (\Throwable) {
            return null;
        }
    }
}
