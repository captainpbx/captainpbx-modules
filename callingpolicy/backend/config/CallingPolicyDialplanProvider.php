<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CallingPolicy\Config;

use CaptainPbx\CaptainCore\Asterisk\EndpointName;
use CaptainPbx\CaptainCore\Dialplan\DialplanFragment;
use CaptainPbx\CaptainCore\Dialplan\DialplanProvider;
use CaptainPbx\Modules\CallingPolicy\Service\CallingPolicyService;

/**
 * Compiles calling-gate + per-policy outbound allow contexts + internal peer checks.
 *
 * Channel vars (from PJSIP):
 *   CAPTAIN_OUTSIDE_POLICY_ID - outside-lines policy (empty = unrestricted)
 *   CAPTAIN_INTERNAL_POLICY_ID - inside-calls policy (empty = anyone)
 *   CAPTAIN_POLICY_ID - alias of outside (legacy)
 */
final class CallingPolicyDialplanProvider implements DialplanProvider
{
    public function __construct(
        private readonly CallingPolicyService $policies,
    ) {
    }

    public function fragments(): array
    {
        $out = [];
        foreach ($this->policies->compileSets() as $set) {
            $slug = (string) $set['tenant_slug'];
            $tenantId = (string) $set['tenant_id'];
            $ctx = $set['context'];
            $routePatterns = $set['route_patterns'];
            $policies = $set['policies'];
            $internalPolicies = $set['internal_policies'] ?? [];

            $gate = '[' . EndpointName::callingGate($slug) . "]\n";
            $gate .= "; Calling Policy gate — outbound if that number exists, else inbound (DID / Business Hours)\n";
            $polDyn = 'tenant-' . $slug . '-pol-${CAPTAIN_OUTSIDE_POLICY_ID}';
            $outbound = EndpointName::outbound($slug);
            $inbound = EndpointName::inbound($slug);
            $unmatched = EndpointName::unmatched($slug);
            $gate .= $this->compileGatePattern('_X.', $outbound, $inbound, $unmatched, $polDyn);
            $gate .= $this->compileGatePattern('_.!', $outbound, $inbound, $unmatched, $polDyn);
            $out[] = new DialplanFragment(EndpointName::callingGate($slug), $gate, 'callingpolicy');

            // Check context: internal peer - ARG1=callee number, ARG2=callee internal policy id
            $check = '[' . EndpointName::callingCheck($slug) . "]\n";
            $check .= "exten => peer,1,NoOp(CaptainPBX calling policy internal check)\n";
            $check .= ' same => n,GotoIf($["${CAPTAIN_INTERNAL_POLICY_ID}" = ""]?ok)' . "\n";
            $check .= ' same => n,Set(CAPTAIN_CALLEE_POLICY=${ARG2})' . "\n";
            $check .= ' same => n,Set(CAPTAIN_CALLEE_TEAM=${ARG3})' . "\n";
            foreach ($internalPolicies as $pol) {
                $pid = strtolower((string) $pol['id']);
                $mode = (string) $pol['internal_mode'];
                $lab = preg_replace('/[^a-z0-9]/', '', $pid) ?: 'x';
                $check .= ' same => n,GotoIf($["${CAPTAIN_INTERNAL_POLICY_ID}" != "' . $this->safe($pid) . '"]?np_' . $lab . ')' . "\n";
                if ($mode === 'all') {
                    $check .= " same => n,Goto(ok)\n";
                } elseif ($mode === 'same_team') {
                    $check .= ' same => n,GotoIf($["${CAPTAIN_TEAM_ID}" = ""]?deny)' . "\n";
                    $check .= ' same => n,GotoIf($["${CAPTAIN_CALLEE_TEAM}" = ""]?deny)' . "\n";
                    $check .= ' same => n,GotoIf($["${CAPTAIN_TEAM_ID}" = "${CAPTAIN_CALLEE_TEAM}"]?ok)' . "\n";
                    $check .= " same => n,Goto(deny)\n";
                } elseif ($mode === 'same_policy') {
                    $check .= ' same => n,GotoIf($["${CAPTAIN_CALLEE_POLICY}" = "' . $this->safe($pid) . '"]?ok)' . "\n";
                    $check .= ' same => n,Goto(deny)' . "\n";
                } else {
                    $allowed = array_values(array_unique(array_merge(
                        [$pid],
                        array_map(static fn ($p) => strtolower((string) $p), $pol['internal_peer_policy_ids'] ?? []),
                    )));
                    foreach ($allowed as $peer) {
                        $check .= ' same => n,GotoIf($["${CAPTAIN_CALLEE_POLICY}" = "' . $this->safe((string) $peer) . '"]?ok)' . "\n";
                    }
                    $check .= " same => n,Goto(deny)\n";
                }
                $check .= ' same => n(np_' . $lab . '),NoOp()' . "\n";
            }
            $check .= " same => n(ok),Return()\n";
            $check .= ' same => n(deny),UserEvent(CaptainCallingPolicy,Event: policy_deny_internal,Tenant: ' . $this->safe($tenantId) . ',Caller: ${CAPTAIN_EXTEN},Peer: ${ARG1},Policy: ${CAPTAIN_INTERNAL_POLICY_ID})' . "\n";
            $check .= " same => n,Playback(ss-noservice)\n";
            $check .= " same => n,Hangup(21)\n";

            // Feature check uses outside policy (advanced limits on outside rules)
            $check .= "exten => feature,1,NoOp(CaptainPBX calling policy feature check)\n";
            $check .= ' same => n,GotoIf($["${CAPTAIN_OUTSIDE_POLICY_ID}" = ""]?okf)' . "\n";
            foreach ($policies as $pol) {
                $pid = (string) $pol['id'];
                $mode = (string) $pol['features_mode'];
                $fids = $pol['feature_ids'] ?? [];
                $check .= ' same => n,GotoIf($["${CAPTAIN_OUTSIDE_POLICY_ID}" != "' . $this->safe($pid) . '"]?nf_' . $this->safe($pid) . ')' . "\n";
                if ($mode === 'all') {
                    $check .= " same => n,Goto(okf)\n";
                } elseif ($mode === 'allow_list') {
                    foreach ($fids as $fid) {
                        $check .= ' same => n,GotoIf($["${ARG1}" = "' . $this->safe((string) $fid) . '"]?okf)' . "\n";
                    }
                    $check .= " same => n,Goto(denyf)\n";
                } else {
                    foreach ($fids as $fid) {
                        $check .= ' same => n,GotoIf($["${ARG1}" = "' . $this->safe((string) $fid) . '"]?denyf)' . "\n";
                    }
                    $check .= " same => n,Goto(okf)\n";
                }
                $check .= ' same => n(nf_' . $this->safe($pid) . '),NoOp()' . "\n";
            }
            $check .= " same => n(okf),Return()\n";
            $check .= ' same => n(denyf),UserEvent(CaptainCallingPolicy,Event: policy_deny_feature,Tenant: ' . $this->safe($tenantId) . ',Caller: ${CAPTAIN_EXTEN},Peer: ${ARG1},Policy: ${CAPTAIN_OUTSIDE_POLICY_ID})' . "\n";
            $check .= " same => n,Playback(ss-noservice)\n";
            $check .= " same => n,Hangup(21)\n";
            $out[] = new DialplanFragment(EndpointName::callingCheck($slug), $check, 'callingpolicy');

            foreach ($policies as $pol) {
                $pid = strtolower((string) $pol['id']);
                $body = '[' . EndpointName::callingPolicy($slug, $pid) . "]\n";
                $allowedIds = $pol['outbound_route_ids'] ?? [];
                $pinScope = (string) ($pol['pin_scope'] ?? 'none');
                $pinRoutes = $pol['pin_route_ids'] ?? [];
                $acctMode = (string) ($pol['account_code_mode'] ?? 'off');
                $acctRoutes = $pol['account_code_route_ids'] ?? [];
                $pins = [];
                if (($pol['pin_list_id'] ?? '') !== '') {
                    $pins = $this->policies->decryptPinsForList($ctx, (string) $pol['pin_list_id']);
                }
                $codes = [];
                if (($pol['account_code_list_id'] ?? '') !== '') {
                    $codes = $this->policies->decryptAccountCodesForList($ctx, (string) $pol['account_code_list_id']);
                }

                foreach ($pol['pattern_denies'] ?? [] as $deny) {
                    $match = (string) ($deny['match'] ?? '');
                    if ($match === '') {
                        continue;
                    }
                    $body .= 'exten => _' . $match . ',1,UserEvent(CaptainCallingPolicy,Event: policy_deny_pattern,Tenant: ' . $this->safe($tenantId) . ',Caller: ${CAPTAIN_EXTEN},Peer: ${EXTEN},Policy: ' . $this->safe($pid) . ")\n";
                    $body .= " same => n,Playback(ss-noservice)\n";
                    $body .= " same => n,Hangup(21)\n";
                }

                foreach ($routePatterns as $route) {
                    if (empty($route['emergency'])) {
                        continue;
                    }
                    foreach ($route['patterns'] as $pat) {
                        $match = (string) $pat['match'];
                        if ($match === '') {
                            continue;
                        }
                        $body .= 'exten => _' . $match . ',1,Goto(' . EndpointName::outbound($slug) . ',${EXTEN},1)' . "\n";
                    }
                }

                $outboundMode = (string) ($pol['outbound_mode'] ?? 'none');
                $allowAll = $outboundMode === 'all';
                $allowSet = array_flip(array_map('strval', $allowedIds));
                foreach ($routePatterns as $routeId => $route) {
                    if (!empty($route['emergency'])) {
                        continue;
                    }
                    if (!$allowAll && !isset($allowSet[(string) $routeId])) {
                        continue;
                    }
                    $needPin = $pinScope === 'all_non_emergency'
                        || ($pinScope === 'listed_routes' && in_array((string) $routeId, array_map('strval', $pinRoutes), true));
                    $needAcct = $acctMode === 'required_non_emergency'
                        || ($acctMode === 'required_listed' && in_array((string) $routeId, array_map('strval', $acctRoutes), true))
                        || ($acctMode === 'optional' && in_array((string) $routeId, array_map('strval', $acctRoutes), true));
                    foreach ($route['patterns'] as $pat) {
                        $match = (string) $pat['match'];
                        if ($match === '') {
                            continue;
                        }
                        $body .= 'exten => _' . $match . ',1,NoOp(CaptainPBX policy ' . $this->safe((string) $pol['name']) . ' route ' . $this->safe((string) $route['name']) . ")\n";
                        if ($needPin && $pins !== []) {
                            $body .= " same => n,Read(CAPTAIN_PIN,agent-pass,8,,,4)\n";
                            $body .= ' same => n,UserEvent(CaptainCallingPolicy,Event: pin_challenge,Tenant: ' . $this->safe($tenantId) . ',Caller: ${CAPTAIN_EXTEN},Peer: ${EXTEN},Policy: ' . $this->safe($pid) . ')' . "\n";
                            foreach ($pins as $i => $pin) {
                                $label = 'pinok' . $i;
                                $body .= ' same => n,GotoIf($["${CAPTAIN_PIN}" = "' . $this->safe($pin) . '"]?' . $label . ')' . "\n";
                            }
                            $body .= ' same => n,UserEvent(CaptainCallingPolicy,Event: pin_failure,Tenant: ' . $this->safe($tenantId) . ',Caller: ${CAPTAIN_EXTEN},Peer: ${EXTEN},Policy: ' . $this->safe($pid) . ')' . "\n";
                            $body .= " same => n,Playback(auth-incorrect)\n";
                            $body .= " same => n,Hangup(21)\n";
                            foreach ($pins as $i => $_) {
                                $body .= ' same => n(pinok' . $i . '),UserEvent(CaptainCallingPolicy,Event: pin_success,Tenant: ' . $this->safe($tenantId) . ',Caller: ${CAPTAIN_EXTEN},Peer: ${EXTEN},Policy: ' . $this->safe($pid) . ")\n";
                                if ($i < count($pins) - 1) {
                                    $body .= ' same => n,Goto(pin_done)' . "\n";
                                }
                            }
                            $body .= " same => n(pin_done),NoOp()\n";
                        }
                        if ($needAcct && $codes !== []) {
                            $body .= " same => n,Read(CAPTAIN_ACCT,agent-login,16,,,4)\n";
                            foreach ($codes as $i => $code) {
                                $body .= ' same => n,GotoIf($["${CAPTAIN_ACCT}" = "' . $this->safe($code) . '"]?acctok' . $i . ')' . "\n";
                            }
                            if ($acctMode !== 'optional') {
                                $body .= ' same => n,UserEvent(CaptainCallingPolicy,Event: account_code_failure,Tenant: ' . $this->safe($tenantId) . ',Caller: ${CAPTAIN_EXTEN},Peer: ${EXTEN},Policy: ' . $this->safe($pid) . ')' . "\n";
                                $body .= " same => n,Playback(auth-incorrect)\n";
                                $body .= " same => n,Hangup(21)\n";
                            } else {
                                $body .= " same => n,Goto(acct_skip)\n";
                            }
                            foreach ($codes as $i => $_) {
                                $body .= ' same => n(acctok' . $i . '),Set(CHANNEL(userfield)=${CHANNEL(userfield)}\\;acct=${CAPTAIN_ACCT})' . "\n";
                                $body .= ' same => n,UserEvent(CaptainCallingPolicy,Event: account_code_success,Tenant: ' . $this->safe($tenantId) . ',Caller: ${CAPTAIN_EXTEN},Peer: ${EXTEN},Policy: ' . $this->safe($pid) . ')' . "\n";
                                $body .= " same => n,Goto(acct_done)\n";
                            }
                            $body .= " same => n(acct_skip),NoOp()\n";
                            $body .= " same => n(acct_done),NoOp()\n";
                        }
                        $body .= ' same => n,Goto(' . EndpointName::outbound($slug) . ',${EXTEN},1)' . "\n";
                    }
                }

                $inbound = EndpointName::inbound($slug);
                $body .= 'exten => _X.,1,Set(CAPTAIN_HAS_IN=${DIALPLAN_EXISTS(' . $inbound . ',${EXTEN},1)})' . "\n";
                $body .= ' same => n,GotoIf($["${CAPTAIN_HAS_IN}" = "1"]?in_did)' . "\n";
                $body .= ' same => n,UserEvent(CaptainCallingPolicy,Event: policy_deny_outbound,Tenant: ' . $this->safe($tenantId) . ',Caller: ${CAPTAIN_EXTEN},Peer: ${EXTEN},Policy: ' . $this->safe($pid) . ')' . "\n";
                $body .= " same => n,Playback(ss-noservice)\n";
                $body .= " same => n,Hangup(21)\n";
                $body .= ' same => n(in_did),Goto(' . $inbound . ',${EXTEN},1)' . "\n";
                $body .= "exten => _.!,1,Goto(_X.,1)\n";

                $out[] = new DialplanFragment(EndpointName::callingPolicy($slug, $pid), $body, 'callingpolicy');
            }
        }

        return $out;
    }

    private function compileGatePattern(
        string $pattern,
        string $outbound,
        string $inbound,
        string $unmatched,
        string $polDyn,
    ): string {
        return 'exten => ' . $pattern . ',1,GotoIf($["${CAPTAIN_OUTSIDE_POLICY_ID}" != ""]?pol)' . "\n"
            . ' same => n,Set(CAPTAIN_HAS_OUT=${DIALPLAN_EXISTS(' . $outbound . ',${EXTEN},1)})' . "\n"
            . ' same => n,GotoIf($["${CAPTAIN_HAS_OUT}" = "1"]?out)' . "\n"
            . ' same => n,Set(CAPTAIN_HAS_IN=${DIALPLAN_EXISTS(' . $inbound . ',${EXTEN},1)})' . "\n"
            . ' same => n,GotoIf($["${CAPTAIN_HAS_IN}" = "1"]?in)' . "\n"
            . ' same => n,Goto(' . $unmatched . ',${EXTEN},1)' . "\n"
            . ' same => n(out),Goto(' . $outbound . ',${EXTEN},1)' . "\n"
            . ' same => n(in),Goto(' . $inbound . ',${EXTEN},1)' . "\n"
            . ' same => n(pol),Goto(' . $polDyn . ',${EXTEN},1)' . "\n";
    }

    private function safe(string $value): string
    {
        return str_replace(['"', "\n", ',', ';'], '', $value);
    }
}
