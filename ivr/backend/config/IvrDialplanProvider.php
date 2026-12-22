<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Ivr\Config;

use CaptainPbx\CaptainCore\Dialplan\AiStep;
use CaptainPbx\CaptainCore\Dialplan\CallStep;
use CaptainPbx\CaptainCore\Dialplan\CallStepDirectory;
use CaptainPbx\Modules\Ivr\Service\IvrService;
use CaptainPbx\CaptainCore\Asterisk\EndpointName;
use CaptainPbx\CaptainCore\Destination\DestinationRef;
use CaptainPbx\CaptainCore\Destination\DestinationRegistry;
use CaptainPbx\CaptainCore\Dialplan\DialplanFragment;
use CaptainPbx\CaptainCore\Dialplan\DialplanProvider;
use CaptainPbx\CaptainCore\Media\RecordingDialplan;
use CaptainPbx\CaptainCore\Telephony\MohClassLookup;
use CaptainPbx\CaptainCore\Telephony\PromptLookup;

final class IvrDialplanProvider implements DialplanProvider
{
    public function __construct(
        private readonly IvrService $ivr,
        private readonly DestinationRegistry $destinations,
        private readonly PromptLookup $prompts,
        private readonly MohClassLookup $moh,
        private readonly RecordingDialplan $recording,
        private readonly CallStepDirectory $steps,
    ) {
    }

    public function fragments(): array
    {
        $out = [];
        foreach ($this->ivr->compileSets() as $set) {
            foreach ($set['flows'] as $flow) {
                $graph = $flow['published_graph_json'];
                if (is_string($graph)) {
                    $decoded = json_decode($graph, true);
                    $graph = is_array($decoded) ? $decoded : null;
                }
                if (!is_array($graph) || empty($graph['entry_node_id']) || empty($graph['nodes'])) {
                    continue;
                }
                $flowId = (string) $flow['id'];
                $slug = $set['tenant_slug'];
                $this->recording->ensureDirs($set['context']->tenantId());
                $ctxName = EndpointName::ivr($slug, $flowId);
                $body = $this->compileFlow($slug, $flowId, (string) ($flow['name'] ?? ''), $graph, $set['context'], (string) ($flow['published_at'] ?? ''));
                $out[] = new DialplanFragment($ctxName, $body, 'ivr');
            }
        }

        return $out;
    }

    /**
     * @param array{entry_node_id: mixed, nodes: mixed, edges?: mixed} $graph
     */
    private function compileFlow(
        string $slug,
        string $flowId,
        string $name,
        array $graph,
        \CaptainPbx\CaptainCore\Database\Tenant\TenantContext $tenantCtx,
        string $version,
    ): string {
        $nodes = [];
        foreach ($graph['nodes'] as $node) {
            if (!is_array($node)) {
                continue;
            }
            $nodes[(string) $node['id']] = $node;
        }
        $edgesByFrom = [];
        foreach ($graph['edges'] ?? [] as $edge) {
            if (!is_array($edge)) {
                continue;
            }
            $from = (string) $edge['from_node_id'];
            $edgesByFrom[$from][] = $edge;
        }
        $entry = (string) $graph['entry_node_id'];
        $main = EndpointName::ivr($slug, $flowId);
        $safeName = $this->safe($name);
        $ver = $this->safe($version !== '' ? $version : 'draft');

        $body = '[' . $main . "]\n";
        $body .= 'exten => s,1,NoOp(CaptainPBX IVR ' . $safeName . ")\n";
        $body .= " same => n,Progress()\n";
        $body .= " same => n,Answer()\n";
        $body .= " same => n,Set(__CAPTAIN_IVR_FLOW={$flowId})\n";
        $body .= " same => n,Set(__CAPTAIN_IVR_VERSION={$ver})\n";
        $body .= " same => n,Set(__CAPTAIN_IVR_SESSION=\${UNIQUEID})\n";
        $body .= " same => n,Set(__CAPTAIN_IVR_SEQ=0)\n";
        $body .= " same => n,Set(__CAPTAIN_TENANT_SLUG={$slug})\n";
        $body .= ' same => n,Goto(' . $this->nodeExt($entry) . ",1)\n";

        $steps = null;
        foreach ($nodes as $id => $node) {
            $kind = (string) ($node['kind'] ?? '');
            $label = $this->safe((string) ($node['label'] ?? $kind));
            $config = is_array($node['config'] ?? null) ? $node['config'] : [];
            $ext = $this->nodeExt($id);
            $body .= "\nexten => {$ext},1,NoOp(node {$label})\n";
            $body .= " same => n,Set(CAPTAIN_IVR_NODE={$id})\n";
            $body .= " same => n,Set(CAPTAIN_IVR_KIND={$kind})\n";
            $body .= " same => n,Set(CAPTAIN_IVR_LABEL={$label})\n";
            $body .= ' same => n,Set(CAPTAIN_IVR_SEQ=$[${CAPTAIN_IVR_SEQ}+1])' . "\n";
            $body .= ' same => n,' . $this->userEvent('enter', '') . "\n";

            if ($kind === 'play') {
                $body .= " same => n,Answer()\n";
                $body .= ' same => n,' . $this->playbackApp($tenantCtx, $config) . "\n";
                $next = $this->edgeTarget($edgesByFrom[$id] ?? [], 'next')
                    ?? $this->edgeTarget($edgesByFrom[$id] ?? [], 'default');
                if ($next !== null) {
                    $body .= ' same => n,Goto(' . $this->nodeExt($next) . ",1)\n";
                } else {
                    $body .= " same => n,Hangup()\n";
                }
                continue;
            }

            if ($kind === 'moh') {
                $mohId = trim((string) ($config['moh_class_id'] ?? ''));
                if ($mohId !== '') {
                    $mohClass = $this->moh->asteriskClassName($tenantCtx, $mohId);
                    if ($mohClass !== null && $mohClass !== '') {
                        $body .= ' same => n,Set(CHANNEL(musicclass)=' . $this->safe($mohClass) . ")\n";
                    }
                }
                $next = $this->edgeTarget($edgesByFrom[$id] ?? [], 'next')
                    ?? $this->edgeTarget($edgesByFrom[$id] ?? [], 'default');
                if ($next !== null) {
                    $body .= ' same => n,Goto(' . $this->nodeExt($next) . ",1)\n";
                } else {
                    $body .= " same => n,Hangup()\n";
                }
                continue;
            }

            if ($kind === 'announcement') {
                $annId = trim((string) ($config['announcement_id'] ?? '')) ?: null;
                $body .= ' same => n,' . $this->userEvent('exit', 'announcement') . "\n";
                if (!empty($config['return_to_ivr'])) {
                    $body .= ' same => n,Set(__CAPTAIN_IVR_RETURN=' . $main . ',' . $this->nodeExt($entry) . ",1)\n";
                }
                if ($annId === null || $annId === '') {
                    $body .= " same => n,Hangup()\n";
                    continue;
                }
                try {
                    $apps = $this->destinations->compile($tenantCtx, new DestinationRef('announcement', $annId, null));
                } catch (\Throwable) {
                    $body .= " same => n,Hangup()\n";
                    continue;
                }
                foreach ($apps as $app) {
                    $body .= ' same => n,' . $app . "\n";
                }
                continue;
            }

            if ($kind === 'ai') {
                $edges = $edgesByFrom[$id] ?? [];
                $else = $this->edgeTarget($edges, 'else');
                $blocked = $this->edgeTarget($edges, 'blocked');
                $finished = $this->edgeTarget($edges, 'finished');
                $agent = strtolower(preg_replace('/[^0-9A-Za-z]/', '', (string) ($config['destination_id'] ?? '')) ?? '');
                $agentCtx = EndpointName::aiAgent($slug, $agent);
                $go = fn (?string $to): string => $to !== null && isset($nodes[$to]) ? $this->nodeExt($to) . ',1' : '';
                $body .= " same => n,Set(CAPTAIN_AI_RESULT=else)\n";
                $body .= " same => n,Set(CAPTAIN_AI_REASON=agent_gone)\n";
                $body .= ' same => n,Set(' . AiStep::HOME . '=' . $main . ',' . $ext . ",1)\n";
                $body .= ' same => n,Set(' . AiStep::ELSE_PATH . '=' . ($go($else) !== '' ? $main . ',' . $go($else) : '') . ")\n";
                // Checked on every call: the agent may be deleted after Apply.
                $body .= ' same => n,GosubIf($[${DIALPLAN_EXISTS(' . $agentCtx . ',run,1)}]?' . $agentCtx . ",run,1)\n";
                $body .= ' same => n,' . $this->userEvent('ai_${CAPTAIN_AI_RESULT}', '${CAPTAIN_AI_REASON}') . "\n";
                if ($go($finished) !== '') {
                    $body .= ' same => n,GotoIf($["${CAPTAIN_AI_RESULT}" = "finished"]?' . $go($finished) . ")\n";
                } else {
                    $body .= ' same => n,ExecIf($["${CAPTAIN_AI_RESULT}" = "finished"]?Hangup())' . "\n";
                }
                $body .= ' same => n,GotoIf($["${CAPTAIN_AI_RESULT}" = "blocked"]?' . ($go($blocked) ?: $agentCtx . ',blocked,1') . ")\n";
                // The agent's own fallback; it takes the Else path when this step has one.
                $body .= ' same => n,GotoIf($[${DIALPLAN_EXISTS(' . $agentCtx . ',fallback,1)}]?' . $agentCtx . ",fallback,1)\n";
                if ($go($else) !== '') {
                    $body .= ' same => n,Goto(' . $go($else) . ")\n";
                }
                $body .= " same => n,Hangup()\n";
                continue;
            }

            if (in_array($kind, CallStep::KINDS, true)) {
                $edges = $edgesByFrom[$id] ?? [];
                $targets = [];
                foreach ($edges as $edge) {
                    if (isset($nodes[(string) ($edge['to_node_id'] ?? '')])) {
                        $targets[(string) $edge['match_key']] = $this->nodeExt((string) $edge['to_node_id']) . ',1';
                    }
                }
                $steps ??= $this->stepsOf($tenantCtx);
                $step = $steps[$kind . ':' . ($config['step_id'] ?? '')] ?? null;
                $body .= ' same => n,Set(' . CallStep::STATE . "=failed)\n";
                if ($step !== null) {
                    if ($step->asks) {
                        $promptId = trim((string) ($config['prompt_id'] ?? ''));
                        $path = $promptId === '' ? '' : (string) $this->prompts->playbackPath($tenantCtx, $promptId);
                        $body .= ' same => n,Set(' . CallStep::PROMPT . '=' . str_replace(["\r", "\n", ')', ',', ' '], '', $path) . ")\n";
                    }
                    // Checked on every call: the step may be gone after the next Apply.
                    $body .= ' same => n,GosubIf($[${DIALPLAN_EXISTS(' . $step->context . ',run,1)}]?' . $step->context . ",run,1)\n";
                }
                $body .= ' same => n,' . $this->userEvent('step_${' . CallStep::STATE . '}', '${' . CallStep::RESULT . '}') . "\n";
                $body .= StepRouting::dialplan(StepRouting::rules($config, $edges), $targets, !empty($config['dial_number']), $slug);
                continue;
            }

            if ($kind === 'hangup') {
                $body .= ' same => n,' . $this->userEvent('exit', 'hangup') . "\n";
                $body .= " same => n,Hangup()\n";
                continue;
            }

            if ($kind === 'destination') {
                $type = trim((string) ($config['destination_type'] ?? ''));
                $destId = trim((string) ($config['destination_id'] ?? '')) ?: null;
                $arg = trim((string) ($config['destination_arg'] ?? '')) ?: null;
                $mohId = trim((string) ($config['moh_class_id'] ?? ''));
                $body .= ' same => n,' . $this->userEvent('exit', $type) . "\n";
                if (!empty($config['return_to_ivr'])) {
                    // Announcements (and similar) Goto this after play when “Return to IVR” is enabled.
                    $body .= ' same => n,Set(__CAPTAIN_IVR_RETURN=' . $main . ',' . $this->nodeExt($entry) . ",1)\n";
                }
                if ($mohId !== '') {
                    $mohClass = $this->moh->asteriskClassName($tenantCtx, $mohId);
                    if ($mohClass !== null && $mohClass !== '') {
                        $safeMoh = $this->safe($mohClass);
                        $body .= ' same => n,Set(CHANNEL(musicclass)=' . $safeMoh . ")\n";
                    }
                }
                if ($type === '') {
                    $body .= " same => n,Hangup()\n";
                    continue;
                }
                try {
                    $apps = $this->destinations->compile($tenantCtx, new DestinationRef($type, $destId, $arg));
                } catch (\Throwable) {
                    $body .= " same => n,Hangup()\n";
                    continue;
                }
                foreach ($apps as $app) {
                    $body .= ' same => n,' . $app . "\n";
                }
                continue;
            }

            if ($kind === 'menu') {
                $menuCtx = EndpointName::ivrMenu($slug, $flowId, $id);
                $timeout = max(1, min(60, (int) ($config['timeout_seconds'] ?? 10)));
                $timeoutRetries = max(0, min(9, (int) ($config['timeout_retries'] ?? 3)));
                $invalidRetries = max(0, min(9, (int) ($config['invalid_retries'] ?? 3)));
                $directDial = !empty($config['direct_dial']);
                $record = (string) ($config['record'] ?? 'inherit');
                $cidPrefix = $this->safe((string) ($config['cid_prefix'] ?? ''));
                $alertInfo = $this->safe((string) ($config['alert_info'] ?? ''));

                $body .= ' same => n,Goto(' . $menuCtx . ",s,1)\n";
                $body .= "\n[" . $menuCtx . "]\n";
                $body .= "exten => s,1,Progress()\n";
                $body .= " same => n,Answer()\n";
                $body .= " same => n,Set(IVR_T_COUNT=0)\n";
                $body .= " same => n,Set(IVR_I_COUNT=0)\n";
                $body .= $this->recording->emitForPolicy($tenantCtx->tenantId(), $record);
                if ($record === 'yes' && $this->recording->master($tenantCtx->tenantId()) === 'follow') {
                    $body .= " same => n,Set(__CAPTAIN_RECORD=yes)\n";
                }
                if ($cidPrefix !== '') {
                    $body .= ' same => n,Set(CALLERID(name)=' . $cidPrefix . '${CALLERID(name)})' . "\n";
                }
                if ($alertInfo !== '') {
                    $body .= " same => n,Set(__ALERT_INFO={$alertInfo})\n";
                }
                $body .= ' same => n(loop),' . $this->playbackApp($tenantCtx, $config, true) . "\n";
                $body .= " same => n,WaitExten({$timeout})\n";

                foreach ($edgesByFrom[$id] ?? [] as $edge) {
                    $match = (string) ($edge['match_key'] ?? '');
                    $to = (string) ($edge['to_node_id'] ?? '');
                    if ($to === '' || !isset($nodes[$to])) {
                        continue;
                    }
                    if (preg_match('/^[0-9*#]$/', $match) === 1) {
                        $digitExt = $match === '*' ? '*' : ($match === '#' ? '#' : $match);
                        $body .= "exten => {$digitExt},1,NoOp(digit {$match})\n";
                        $body .= ' same => n,' . $this->userEvent('digit', $match) . "\n";
                        $body .= ' same => n,Goto(' . $main . ',' . $this->nodeExt($to) . ",1)\n";
                    }
                }

                // Direct dial: typed extension numbers (single-digit menu options still win).
                if ($directDial) {
                    $extCtx = EndpointName::extensions($slug);
                    $body .= "exten => _X.,1,NoOp(direct dial)\n";
                    $body .= ' same => n,' . $this->userEvent('digit', '${EXTEN}') . "\n";
                    $body .= ' same => n,Goto(' . $extCtx . ',${EXTEN},1)' . "\n";
                }

                $timeoutPromptId = trim((string) ($config['timeout_prompt_id'] ?? ''));
                $invalidPromptId = trim((string) ($config['invalid_prompt_id'] ?? ''));
                $timeoutRetryPlay = $timeoutPromptId !== ''
                    ? $this->playbackApp($tenantCtx, ['prompt_id' => $timeoutPromptId], true)
                    : null;
                $invalidRetryPlay = $invalidPromptId !== ''
                    ? $this->playbackApp($tenantCtx, ['prompt_id' => $invalidPromptId], true)
                    : null;

                $timeoutTo = $this->edgeTarget($edgesByFrom[$id] ?? [], 'timeout');
                $body .= "exten => t,1,NoOp(timeout)\n";
                $body .= ' same => n,Set(IVR_T_COUNT=$[${IVR_T_COUNT}+1])' . "\n";
                $body .= ' same => n,GotoIf($[${IVR_T_COUNT} > ' . $timeoutRetries . ']?tout_final)' . "\n";
                if ($timeoutRetryPlay !== null) {
                    $body .= ' same => n,' . $timeoutRetryPlay . "\n";
                }
                $body .= " same => n,Goto(s,loop)\n";
                $body .= " same => n(tout_final),NoOp(timeout exhausted)\n";
                $body .= ' same => n,' . $this->userEvent('timeout', 't') . "\n";
                if ($timeoutTo !== null) {
                    $body .= ' same => n,Goto(' . $main . ',' . $this->nodeExt($timeoutTo) . ",1)\n";
                } else {
                    $body .= " same => n,Hangup()\n";
                }

                $invalidTo = $this->edgeTarget($edgesByFrom[$id] ?? [], 'invalid');
                $body .= "exten => i,1,NoOp(invalid)\n";
                $body .= ' same => n,Set(IVR_I_COUNT=$[${IVR_I_COUNT}+1])' . "\n";
                $body .= ' same => n,GotoIf($[${IVR_I_COUNT} > ' . $invalidRetries . ']?inv_final)' . "\n";
                if ($invalidRetryPlay !== null) {
                    $body .= ' same => n,' . $invalidRetryPlay . "\n";
                }
                $body .= " same => n,Goto(s,loop)\n";
                $body .= " same => n(inv_final),NoOp(invalid exhausted)\n";
                $body .= ' same => n,' . $this->userEvent('invalid', 'i') . "\n";
                if ($invalidTo !== null) {
                    $body .= ' same => n,Goto(' . $main . ',' . $this->nodeExt($invalidTo) . ",1)\n";
                } else {
                    $body .= " same => n,Hangup()\n";
                }
                // Menu opened its own context. Re-enter the flow context so later
                // destination nodes are not compiled into the digit menu.
                $body .= "\n[" . $main . "]\n";
                continue;
            }

            $body .= " same => n,Hangup()\n";
        }

        return $body;
    }

    /** @return array<string, CallStep> */
    private function stepsOf(\CaptainPbx\CaptainCore\Database\Tenant\TenantContext $context): array
    {
        $out = [];
        foreach ($this->steps->available($context) as $step) {
            $out[$step->kind . ':' . $step->id] = $step;
        }

        return $out;
    }

    private function nodeExt(string $nodeId): string
    {
        return 'n' . strtolower($nodeId);
    }

    private function userEvent(string $outcome, string $input): string
    {
        return 'UserEvent(CaptainIvrStep,Tenant: ${CAPTAIN_TENANT_SLUG}'
            . ',Flow: ${CAPTAIN_IVR_FLOW}'
            . ',Version: ${CAPTAIN_IVR_VERSION}'
            . ',Session: ${CAPTAIN_IVR_SESSION}'
            . ',Seq: ${CAPTAIN_IVR_SEQ}'
            . ',Node: ${CAPTAIN_IVR_NODE}'
            . ',Kind: ${CAPTAIN_IVR_KIND}'
            . ',Label: ${CAPTAIN_IVR_LABEL}'
            . ',Outcome: ' . $this->safe($outcome)
            . ',Input: ' . $this->safe($input)
            . ',Uniqueid: ${UNIQUEID}'
            . ',Linkedid: ${CHANNEL(linkedid)})';
    }

    /** @param list<array<string, mixed>> $edges */
    private function edgeTarget(array $edges, string $match): ?string
    {
        foreach ($edges as $edge) {
            if ((string) ($edge['match_key'] ?? '') === $match) {
                $to = (string) ($edge['to_node_id'] ?? '');

                return $to !== '' ? $to : null;
            }
        }

        return null;
    }

    /** @param array<string, mixed> $config */
    private function playbackApp(\CaptainPbx\CaptainCore\Database\Tenant\TenantContext $tenantCtx, array $config, bool $listen = false): string
    {
        $app = $listen ? 'Background' : 'Playback';
        $promptId = trim((string) ($config['prompt_id'] ?? ''));
        if ($promptId !== '') {
            $path = $this->prompts->playbackPath($tenantCtx, $promptId);
            if ($path !== null && $path !== '') {
                $safe = str_replace(["\r", "\n", ')', ',', ' '], '', $path);

                return $app . '(' . $safe . ')';
            }
        }

        return $app . '(silence/1)';
    }

    private function safe(string $value): string
    {
        return str_replace(["\r", "\n", ',', '|', ')'], '', $value);
    }
}
