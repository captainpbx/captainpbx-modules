<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Paging\Config;

use CaptainPbx\CaptainCore\Asterisk\EndpointName;
use CaptainPbx\CaptainCore\Dialplan\CallStepUserEvent;
use CaptainPbx\CaptainCore\Dialplan\DialplanFragment;
use CaptainPbx\CaptainCore\Dialplan\DialplanProvider;
use CaptainPbx\CaptainCore\FeatureCode\FeatureCodeRegistry;
use CaptainPbx\CaptainCore\Telephony\DeviceDirectory;
use CaptainPbx\CaptainCore\Telephony\ExtensionLookup;
use CaptainPbx\Modules\Paging\Service\PagingService;

final class PagingDialplanProvider implements DialplanProvider
{
    public function __construct(
        private readonly PagingService $service,
        private readonly DeviceDirectory $devices,
        private readonly FeatureCodeRegistry $featureCodes,
        private readonly ExtensionLookup $extensions,
    ) {
    }

    public function fragments(): array
    {
        $endpointsByTenantExt = [];
        $endpointsByTenant = [];
        foreach ($this->devices->compileDialEndpoints() as $row) {
            $tid = (string) $row['tenant_id'];
            $eid = (string) $row['extension_id'];
            $ep = (string) $row['endpoint'];
            if ($ep === '') {
                continue;
            }
            $endpointsByTenantExt[$tid][$eid][] = $ep;
            $endpointsByTenant[$tid][$ep] = $ep;
        }

        $out = [];
        foreach ($this->service->compileSets() as $set) {
            $slug = $set['tenant_slug'];
            $ctx = $set['context'];
            $tenantId = $ctx->tenantId();
            $name = EndpointName::page($slug);
            $guard = EndpointName::guard($slug);
            $body = '[' . $name . "]\n";
            $any = false;

            $intercomPrefix = null;
            foreach ($this->featureCodes->resolve($ctx) as $code) {
                if ($code->id === 'paging.intercom' && $code->enabled) {
                    $intercomPrefix = $code->pattern;
                    break;
                }
            }
            if ($intercomPrefix !== null && preg_match('/^\*[0-9*#]+$/', $intercomPrefix)) {
                $any = true;
                $strip = strlen($intercomPrefix);
                $body .= 'exten => _' . $intercomPrefix . '.,1,NoOp(CaptainPBX intercom)' . "\n";
                $body .= ' same => n,Gosub(' . $guard . ",s,1)\n";
                $body .= $this->emitTransferGuard(false, 'ic');
                $body .= ' same => n,Set(CAPTAIN_IC=${EXTEN:' . $strip . "})\n";
                $body .= $this->emitAutoAnswerVars('info=alert-autoanswer');
                $icTargets = [];
                foreach ($this->extensions->compileHints() as $hint) {
                    if ((string) $hint['tenant_id'] !== $tenantId) {
                        continue;
                    }
                    $eid = (string) $hint['id'];
                    $eps = $endpointsByTenantExt[$tenantId][$eid] ?? [];
                    if ($eps !== []) {
                        $icTargets[(string) $hint['number']] = $eps;
                    }
                }
                $body .= " same => n,Set(CAPTAIN_IC_DIAL=)\n";
                $i = 0;
                foreach ($icTargets as $num => $eps) {
                    $ok = 'icok' . $i;
                    $nx = 'icn' . $i;
                    $dial = $this->localPageList($slug, $eps);
                    $body .= ' same => n,GotoIf($["${CAPTAIN_IC}" = "' . $this->safeExtNum((string) $num) . '"]?' . $ok . ':' . $nx . ')' . "\n";
                    $body .= ' same => n(' . $ok . '),Set(CAPTAIN_IC_DIAL=' . $dial . ')' . "\n";
                    $body .= ' same => n,Goto(icgo)' . "\n";
                    $body .= ' same => n(' . $nx . '),NoOp()' . "\n";
                    ++$i;
                }
                $body .= " same => n(icgo),GotoIf($[\"\${CAPTAIN_IC_DIAL}\" = \"\"]?icempty)\n";
                $body .= ' same => n,' . CallStepUserEvent::app('intercom', $slug, 'intercom') . "\n";
                $body .= " same => n,Page(\${CAPTAIN_IC_DIAL},d)\n";
                $body .= " same => n,Hangup()\n";
                $body .= " same => n(icempty),Playback(ss-noservice)\n";
                $body .= " same => n,Hangup()\n";
            }

            foreach ($set['rows'] as $row) {
                if (empty($row['enabled'])) {
                    continue;
                }
                $ext = $this->safeExt((string) $row['extension']);
                if ($ext === null) {
                    continue;
                }
                $eps = [];
                foreach ($row['members'] ?? [] as $member) {
                    $eid = (string) ($member['extension_id'] ?? '');
                    foreach ($endpointsByTenantExt[$tenantId][$eid] ?? [] as $ep) {
                        $eps[] = $ep;
                    }
                }
                $any = true;
                $allowXfer = !empty($row['allow_transfer_in']);
                $duplex = !empty($row['duplex']);
                $skip = (string) ($row['busy_mode'] ?? 'skip') === 'skip';
                $alert = $this->safeAlert(isset($row['alert_info']) ? (string) $row['alert_info'] : 'info=alert-autoanswer');
                $opts = $duplex ? 'd' : '';
                $body .= 'exten => ' . $ext . ',1,NoOp(CaptainPBX page ' . $this->safe((string) $row['name']) . ")\n";
                $body .= ' same => n,Gosub(' . $guard . ",s,1)\n";
                $body .= ' same => n,' . CallStepUserEvent::app('page', $slug, (string) $row['name'], $ext) . "\n";
                $body .= $this->emitTransferGuard($allowXfer, 'pg' . $ext);
                $body .= $this->emitAutoAnswerVars($alert);
                if ($eps === []) {
                    $body .= " same => n,NoOp(CaptainPBX page group has no endpoints)\n";
                    $body .= " same => n,Playback(ss-noservice)\n";
                } elseif ($skip) {
                    $body .= $this->emitSkipBusyPage($slug, $eps, $opts, $ext);
                } else {
                    $targets = $this->localPageList($slug, $eps);
                    $body .= ' same => n,Page(' . $targets . ($opts !== '' ? ',' . $opts : '') . ")\n";
                }
                $body .= " same => n,Hangup()\n";
            }
            if (!$any) {
                $body .= "; no page groups\n";
            }
            $body .= $this->compileAutoAnswerGosub($slug);
            $body .= $this->compilePageOut($slug, array_values($endpointsByTenant[$tenantId] ?? []));
            $out[] = new DialplanFragment($name, $body, 'paging');
        }

        return $out;
    }

    private function emitTransferGuard(bool $allow, string $tag): string
    {
        if ($allow) {
            return '';
        }
        $rej = 'pxrej' . $tag;

        return ' same => n,GotoIf($["${BLINDTRANSFER}${ATTENDEDTRANSFER}" != ""]?' . $rej . ')' . "\n"
            . ' same => n,Goto(pxok' . $tag . ')' . "\n"
            . ' same => n(' . $rej . '),NoOp(CaptainPBX page rejects transferred caller)' . "\n"
            . " same => n,Playback(ss-noservice)\n"
            . " same => n,Hangup()\n"
            . ' same => n(pxok' . $tag . '),NoOp()' . "\n";
    }

    private function emitAutoAnswerVars(string $alert): string
    {
        $info = $alert !== '' ? $alert : 'info=alert-autoanswer';

        return ' same => n,Set(__CAPTAIN_PAGE_INFO=' . $info . ")\n";
    }

    /**
     * Page() does not run Dial predial Gosub, so each dest is Local/ that Dial()s
     * PJSIP with b() - PJSIP_HEADER on the callee INVITE, not the pager.
     *
     * @param list<string> $eps
     */
    private function localPageList(string $slug, array $eps): string
    {
        return implode('&', array_map(
            static fn (string $ep): string => EndpointName::pageLocalDial($slug, $ep),
            $eps,
        ));
    }

    /**
     * @param list<string> $eps
     */
    private function emitSkipBusyPage(string $slug, array $eps, string $opts, string $ext): string
    {
        $body = " same => n,Set(CAPTAIN_PAGE_DIAL=)\n";
        foreach ($eps as $i => $ep) {
            $add = 'pgadd' . $ext . $i;
            $nx = 'pgn' . $ext . $i;
            $local = EndpointName::pageLocalDial($slug, $ep);
            $body .= ' same => n,GotoIf($["${' . EndpointName::deviceStatePjsip($ep) . '}" = "NOT_INUSE"]?' . $add . ':' . $nx . ')' . "\n";
            $body .= ' same => n(' . $add . '),Set(CAPTAIN_PAGE_DIAL=${CAPTAIN_PAGE_DIAL}&' . $local . ')' . "\n";
            $body .= ' same => n(' . $nx . '),NoOp()' . "\n";
        }
        $body .= ' same => n,GotoIf($["${CAPTAIN_PAGE_DIAL}" = ""]?pgempty' . $ext . ')' . "\n";
        $body .= " same => n,Set(CAPTAIN_PAGE_DIAL=\${CAPTAIN_PAGE_DIAL:1})\n";
        $body .= ' same => n,Page(${CAPTAIN_PAGE_DIAL}' . ($opts !== '' ? ',' . $opts : '') . ")\n";
        $body .= ' same => n,Goto(pgafter' . $ext . ')' . "\n";
        $body .= ' same => n(pgempty' . $ext . "),Playback(ss-noservice)\n";
        $body .= ' same => n(pgafter' . $ext . "),NoOp()\n";

        return $body;
    }

    /**
     * Callee INVITE headers. One token is not enough: desk phones look for
     * different Alert-Info forms, Call-Info answer-after=0, and RFC 5373 Answer-Mode.
     * URI Alert-Info is last so last-wins firmware still auto-answers.
     */
    private function compileAutoAnswerGosub(string $slug): string
    {
        $ctx = EndpointName::pageAutoAnswer($slug);
        $body = '[' . $ctx . "]\n";
        $body .= "exten => s,1,NoOp(CaptainPBX page auto-answer headers)\n";
        $body .= " same => n,GotoIf(\$[\"\${CAPTAIN_PAGE_INFO}\" = \"\"]?compat)\n";
        $body .= " same => n,GotoIf(\$[\"\${CAPTAIN_PAGE_INFO:0:5}\" = \"info=\"]?infoform)\n";
        $body .= ' same => n,Set(PJSIP_HEADER(add,Alert-Info)=${CAPTAIN_PAGE_INFO})' . "\n";
        $body .= " same => n,Goto(compat)\n";
        $body .= ' same => n(infoform),Set(PJSIP_HEADER(add,Alert-Info)=<http://127.0.0.1>\;${CAPTAIN_PAGE_INFO})' . "\n";
        $body .= ' same => n(compat),Set(PJSIP_HEADER(add,Alert-Info)=Ring Answer)' . "\n";
        $body .= ' same => n,Set(PJSIP_HEADER(add,Alert-Info)=Intercom)' . "\n";
        $body .= ' same => n,Set(PJSIP_HEADER(add,Alert-Info)=ring-answer)' . "\n";
        $body .= ' same => n,Set(PJSIP_HEADER(add,Alert-Info)=<http://127.0.0.1>\;info=alert-autoanswer)' . "\n";
        $body .= ' same => n,Set(PJSIP_HEADER(add,Call-Info)=<sip:127.0.0.1>\;answer-after=0)' . "\n";
        $body .= ' same => n,Set(PJSIP_HEADER(add,Answer-Mode)=Auto)' . "\n";
        $body .= " same => n,Return()\n";

        return $body;
    }

    /**
     * @param list<string> $endpoints
     */
    private function compilePageOut(string $slug, array $endpoints): string
    {
        $ctx = EndpointName::pageOut($slug);
        $aa = EndpointName::pageAutoAnswer($slug);
        $body = '[' . $ctx . "]\n";
        $seen = [];
        foreach ($endpoints as $ep) {
            $ep = trim($ep);
            if ($ep === '' || isset($seen[$ep])) {
                continue;
            }
            $seen[$ep] = true;
            $localExten = EndpointName::ringLocalExten($ep);
            $body .= 'exten => ' . $localExten . ',1,NoOp(CaptainPBX page dest ' . $this->safe($ep) . ")\n";
            $body .= ' same => n,Dial(' . EndpointName::dialPjsip($ep) . ',8,b(' . $aa . "^s^1))\n";
            $body .= " same => n,Hangup()\n";
        }
        if ($seen === []) {
            $body .= "; no page destinations\n";
        }

        return $body;
    }

    private function safe(string $value): string
    {
        return str_replace(["\r", "\n", ')', ',', ';'], '', $value);
    }

    private function safeExt(string $value): ?string
    {
        $value = trim($value);

        return preg_match('/^[0-9]{2,8}$/', $value) ? $value : null;
    }

    private function safeExtNum(string $value): string
    {
        return preg_match('/^[0-9]{2,8}$/', $value) ? $value : '0';
    }

    private function safeAlert(string $value): string
    {
        $value = trim($value);
        $clean = preg_replace('/[^\w.=+\- ]/', '', $value) ?? '';
        $clean = trim($clean);
        if ($clean === '' || str_contains(strtolower($clean), 'answer-after')) {
            return 'info=alert-autoanswer';
        }

        return $clean;
    }
}
