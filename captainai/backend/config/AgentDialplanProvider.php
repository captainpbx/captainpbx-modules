<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainAi\Config;

use CaptainPbx\CaptainCore\Asterisk\EndpointName;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Destination\DestinationRef;
use CaptainPbx\CaptainCore\Destination\DestinationRegistry;
use CaptainPbx\CaptainCore\Dialplan\DialplanFragment;
use CaptainPbx\CaptainCore\Dialplan\DialplanProvider;
use CaptainPbx\CaptainCore\Logging\AppLogger;
use CaptainPbx\CaptainCore\Module\ModuleManager;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;
use CaptainPbx\Modules\CaptainAi\Agent\AgentProtection;
use CaptainPbx\Modules\CaptainAi\Agent\AgentService;
use CaptainPbx\Modules\CaptainAi\Agent\LocalSignature;
use CaptainPbx\Modules\CaptainAi\Http\AgentInternalController;

/**
 * One context per agent. "run" is a subroutine that sets CAPTAIN_AI_RESULT (else, finished or blocked)
 * and CAPTAIN_AI_REASON, or transfers the call. "s" is the direct destination and ends in the
 * agent's own fallback.
 */
final class AgentDialplanProvider implements DialplanProvider
{
    public const BRIDGE = '127.0.0.1:9094';

    /** AI attempts in one call before it goes to the agent's fixed fallback. */
    public const MAX_TRIES = 2;

    private const API = 'https://127.0.0.1/api/v1/captainai/internal';

    public function __construct(
        private readonly AgentService $agents,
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
            'Gosub(run,1)',
            ...[
            'GotoIf($["${CAPTAIN_AI_RESULT}" = "finished"]?done,1)',
            ...(AgentProtection::of($agent)['blocked'] === 'hangup' ? ['GotoIf($["${CAPTAIN_AI_RESULT}" = "blocked"]?done,1)'] : []),
            'Goto(fallback,1)',
            ],
        );
        $b .= "\nexten => done,1,Hangup()\n";
        $b .= "\nexten => fallback,1,NoOp(Voice agent fallback)\n" . $same(...($fallback ?? ['Hangup()']), ...['Hangup()']);

        $b .= "\nexten => run,1,Set(CAPTAIN_AI_RESULT=else)\n";
        $b .= $same(
            'Set(CAPTAIN_AI_REASON=error)',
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
            'CELGenUserEvent(AI_START,' . self::safe((string) $agent['name']) . ')',
            // Without TryExec a bridge that is down would end the call.
            'TryExec(AudioSocket(${CAI_S},' . self::BRIDGE . '))',
            'Set(CAI_R=${CURL(' . self::API . '/result?tenant=' . $tid . '&session=${CAI_S})})',
            'Set(CAPTAIN_AI_REASON=${FILTER(abcdefghijklmnopqrstuvwxyz0123456789_,${CUT(CAI_R,:,2)})})',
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
            $targets .= "\nexten => {$key},1,StackPop()\n" . $same('CELGenUserEvent(AI_TRANSFER,' . self::safe((string) $t['name']) . ')', ...$apps, ...['Hangup()']);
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
        $b .= $fallback !== null ? $same('StackPop()', 'Goto(fallback,1)') : $same('GotoIf($[${CAPTAIN_AI_TRIES} > 6]?done,1)', 'Return()');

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
