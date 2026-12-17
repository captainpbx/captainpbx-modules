<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Ringgroups\Config;

use CaptainPbx\Modules\Ringgroups\Service\RinggroupsService;
use CaptainPbx\CaptainCore\Asterisk\EndpointName;
use CaptainPbx\CaptainCore\Destination\DestinationRef;
use CaptainPbx\CaptainCore\Destination\DestinationRegistry;
use CaptainPbx\CaptainCore\Dialplan\CallStepUserEvent;
use CaptainPbx\CaptainCore\Dialplan\DialplanFragment;
use CaptainPbx\CaptainCore\Dialplan\DialplanProvider;
use CaptainPbx\CaptainCore\Dialplan\UnansweredReturn;
use CaptainPbx\CaptainCore\Media\RecordingDialplan;
use CaptainPbx\CaptainCore\Telephony\DeviceDirectory;
use CaptainPbx\CaptainCore\Telephony\MohClassLookup;
use CaptainPbx\CaptainCore\Telephony\PromptLookup;

final class RinggroupDialplanProvider implements DialplanProvider
{
    public function __construct(
        private readonly RinggroupsService $service,
        private readonly DestinationRegistry $destinations,
        private readonly DeviceDirectory $devices,
        private readonly MohClassLookup $moh,
        private readonly PromptLookup $prompts,
        private readonly RecordingDialplan $recording,
    ) {
    }

    public function fragments(): array
    {
        $endpointsByTenantExt = [];
        foreach ($this->devices->compileDialEndpoints() as $row) {
            $tid = (string) $row['tenant_id'];
            $eid = (string) $row['extension_id'];
            $endpointsByTenantExt[$tid][$eid][] = (string) $row['endpoint'];
        }

        $out = [];
        foreach ($this->service->compileSets() as $set) {
            $slug = $set['tenant_slug'];
            $ctx = $set['context'];
            $tenantId = $ctx->tenantId();
            $ctxName = EndpointName::ringgroups($slug);
            $this->recording->ensureDirs($tenantId);
            $body = '[' . $ctxName . "]\n";
            $any = false;
            foreach ($set['rows'] as $row) {
                if (empty($row['enabled'])) {
                    continue;
                }
                $any = true;
                $ext = $this->safeExt((string) $row['extension']);
                if ($ext === null) {
                    continue;
                }
                $strategy = RinggroupsService::normalizeStrategy((string) ($row['strategy'] ?? 'ringall'));
                $ringTime = max(5, min(300, (int) ($row['ring_time'] ?? 20)));
                $skipBusy = !empty($row['skip_busy']);
                $cid = $this->safeCid(isset($row['cid_prefix']) ? (string) $row['cid_prefix'] : '');
                $recording = (string) ($row['recording'] ?? 'never');
                $alert = $this->safeAlert(isset($row['alert_info']) ? (string) $row['alert_info'] : '');
                $mohClass = null;
                if (!empty($row['moh_class_id']) && is_string($row['moh_class_id'])) {
                    $mohClass = $this->moh->asteriskClassName($ctx, $row['moh_class_id']);
                }
                $announcePath = null;
                if (!empty($row['announcement_prompt_id']) && is_string($row['announcement_prompt_id'])) {
                    $announcePath = $this->prompts->playbackPath($ctx, $row['announcement_prompt_id']);
                }

                $members = [];
                foreach ($row['members'] ?? [] as $member) {
                    $eid = (string) ($member['extension_id'] ?? '');
                    $eps = $endpointsByTenantExt[$tenantId][$eid] ?? [];
                    if ($eps === []) {
                        continue;
                    }
                    $members[] = [
                        'number' => $this->safeMemberNum((string) ($member['number'] ?? '')),
                        'eps' => $eps,
                    ];
                }

                $body .= 'exten => ' . $ext . ',1,NoOp(CaptainPBX ringgroup ' . $this->safe((string) $row['name']) . ")\n";
                $body .= ' same => n,Gosub(' . EndpointName::guard($slug) . ",s,1)\n";
                $body .= ' same => n,' . CallStepUserEvent::app('ringgroup', $slug, (string) $row['name'], $ext) . "\n";
                if ($cid !== '') {
                    $body .= ' same => n,Set(CALLERID(name)=' . $cid . '${CALLERID(name)})' . "\n";
                }
                if ($alert !== '') {
                    $body .= ' same => n,Set(__ALERT_INFO=' . $alert . ")\n";
                }
                $body .= $this->recording->emitForPolicy($tenantId, $recording);
                if ($announcePath !== null) {
                    $body .= " same => n,Answer()\n";
                    $body .= ' same => n,Playback(' . $this->safePath($announcePath) . ")\n";
                }

                if ($members === []) {
                    $body .= " same => n,NoOp(CaptainPBX ringgroup has no endpoints)\n";
                } elseif ($strategy === 'hunt') {
                    $body .= $this->emitHunt($slug, $members, $ringTime, $skipBusy, $mohClass);
                } elseif ($strategy === 'memoryhunt') {
                    $body .= $this->emitMemoryHunt($slug, $members, $ringTime, $mohClass);
                } elseif ($strategy === 'firstavailable') {
                    $body .= $this->emitFirstMatch($slug, $members, $ringTime, false, $mohClass);
                } elseif ($strategy === 'firstnotonphone') {
                    $body .= $this->emitFirstMatch($slug, $members, $ringTime, true, $mohClass);
                } else {
                    $body .= $this->emitRingall($slug, $members, $ringTime, $skipBusy, $mohClass);
                }

                $body .= ' same => n,GotoIf($["${DIALSTATUS}" = "ANSWER"]?rgdone)' . "\n";
                $body .= " same => n(rgfail),NoOp(CaptainPBX ringgroup no answer)\n";
                $ref = new DestinationRef(
                    (string) ($row['destination_type'] ?? 'hangup'),
                    $row['destination_id'] ? (string) $row['destination_id'] : null,
                    $row['destination_arg'] ? (string) $row['destination_arg'] : null,
                );
                foreach (UnansweredReturn::before($this->destinations->compileOrHangup($ctx, $ref)) as $app) {
                    $body .= ' same => n,' . $app . "\n";
                }
                $body .= " same => n(rgdone),Hangup()\n";
            }
            if (!$any) {
                $body .= "; no ring groups\n";
            }
            $out[] = new DialplanFragment($ctxName, $body, 'ringgroups');
        }

        return $out;
    }

    /**
     * Skip a member when their presence lamp is DND (INUSE), busy, away, or offline.
     * Same mapping as internal Dial and queue-agent Local channels.
     */
    private function emitPresenceSkip(string $slug, string $num, string $skipLabel): string
    {
        if ($slug === '' || $num === '') {
            return '';
        }
        $out = ' same => n,Set(CAPTAIN_PRES=${' . EndpointName::presenceDeviceState($slug, $num) . "})\n";
        $out .= ' same => n,GotoIf($["${CAPTAIN_PRES}" = "INUSE"]?' . $skipLabel . ")\n";
        $out .= ' same => n,GotoIf($["${CAPTAIN_PRES}" = "BUSY"]?' . $skipLabel . ")\n";
        $out .= ' same => n,GotoIf($["${CAPTAIN_PRES}" = "ONHOLD"]?' . $skipLabel . ")\n";
        $out .= ' same => n,GotoIf($["${CAPTAIN_PRES}" = "UNAVAILABLE"]?' . $skipLabel . ")\n";

        return $out;
    }

    /**
     * @param list<array{number: string, eps: list<string>}> $members
     */
    private function emitRingall(string $slug, array $members, int $ringTime, bool $skipBusy, ?string $mohClass): string
    {
        $out = " same => n,Set(CAPTAIN_RG_DIAL=)\n";
        foreach ($members as $i => $member) {
            $skip = 'rgn' . $i;
            $out .= $this->emitPresenceSkip($slug, $member['number'], $skip);
            foreach ($member['eps'] as $j => $ep) {
                $dial = EndpointName::dialPjsip($ep);
                if ($skipBusy) {
                    $add = 'rga' . $i . '_' . $j;
                    $nextEp = 'rge' . $i . '_' . $j;
                    $out .= ' same => n,GotoIf($["${' . EndpointName::deviceStatePjsip($ep) . '}" = "NOT_INUSE"]?' . $add . ':' . $nextEp . ")\n";
                    $out .= ' same => n(' . $add . '),Set(CAPTAIN_RG_DIAL=${CAPTAIN_RG_DIAL}&' . $dial . ")\n";
                    $out .= ' same => n(' . $nextEp . '),NoOp()' . "\n";
                } else {
                    $out .= ' same => n,Set(CAPTAIN_RG_DIAL=${CAPTAIN_RG_DIAL}&' . $dial . ")\n";
                }
            }
            $out .= ' same => n(' . $skip . '),NoOp()' . "\n";
        }
        $out .= ' same => n,GotoIf($["${CAPTAIN_RG_DIAL}" = ""]?rgempty)' . "\n";
        $out .= ' same => n,Set(CAPTAIN_RG_DIAL=${CAPTAIN_RG_DIAL:1})' . "\n";
        $out .= $this->dialLine('${CAPTAIN_RG_DIAL}', $ringTime, $mohClass);
        $out .= " same => n,Goto(rgafter)\n";
        $out .= " same => n(rgempty),NoOp(CaptainPBX ringgroup no reachable members)\n";
        $out .= " same => n(rgafter),NoOp()\n";

        return $out;
    }

    /**
     * @param list<array{number: string, eps: list<string>}> $members
     */
    private function emitHunt(string $slug, array $members, int $ringTime, bool $skipBusy, ?string $mohClass): string
    {
        $out = '';
        foreach ($members as $i => $member) {
            $targets = EndpointName::dialPjsipJoin($member['eps']);
            $next = 'rgh' . ($i + 1);
            $out .= $this->emitPresenceSkip($slug, $member['number'], $next);
            if ($skipBusy) {
                $checks = [];
                foreach ($member['eps'] as $ep) {
                    $checks[] = '$["${' . EndpointName::deviceStatePjsip($ep) . '}" = "NOT_INUSE"]';
                }
                $cond = implode(' | ', $checks);
                $out .= ' same => n,GotoIf($[' . $cond . ']?' . 'rghd' . $i . ':' . $next . ")\n";
                $out .= ' same => n(rghd' . $i . '),' . $this->dialApp($targets, $ringTime, $mohClass) . "\n";
            } else {
                $out .= $this->dialLine($targets, $ringTime, $mohClass);
            }
            $out .= ' same => n,GotoIf($["${DIALSTATUS}" = "ANSWER"]?rgdone)' . "\n";
            $out .= ' same => n(' . $next . '),NoOp()' . "\n";
        }

        return $out;
    }

    /**
     * @param list<array{number: string, eps: list<string>}> $members
     */
    private function emitMemoryHunt(string $slug, array $members, int $ringTime, ?string $mohClass): string
    {
        $out = " same => n,Set(CAPTAIN_RG_DIAL=)\n";
        foreach ($members as $i => $member) {
            $skip = 'rgmh' . $i;
            $join = EndpointName::dialPjsipJoin($member['eps']);
            $out .= $this->emitPresenceSkip($slug, $member['number'], $skip);
            $out .= ' same => n,GotoIf($["${CAPTAIN_RG_DIAL}" = ""]?rgmhs' . $i . ':rgmha' . $i . ")\n";
            $out .= ' same => n(rgmhs' . $i . '),Set(CAPTAIN_RG_DIAL=' . $join . ")\n";
            $out .= ' same => n,Goto(rgmhd' . $i . ")\n";
            $out .= ' same => n(rgmha' . $i . '),Set(CAPTAIN_RG_DIAL=${CAPTAIN_RG_DIAL}&' . $join . ")\n";
            $out .= ' same => n(rgmhd' . $i . '),' . $this->dialApp('${CAPTAIN_RG_DIAL}', $ringTime, $mohClass) . "\n";
            $out .= ' same => n,GotoIf($["${DIALSTATUS}" = "ANSWER"]?rgdone)' . "\n";
            $out .= ' same => n(' . $skip . '),NoOp()' . "\n";
        }

        return $out;
    }

    /**
     * @param list<array{number: string, eps: list<string>}> $members
     */
    private function emitFirstMatch(string $slug, array $members, int $ringTime, bool $strictIdle, ?string $mohClass): string
    {
        $out = '';
        foreach ($members as $i => $member) {
            $next = 'rgf' . ($i + 1);
            $out .= $this->emitPresenceSkip($slug, $member['number'], $next);
            $checks = [];
            foreach ($member['eps'] as $ep) {
                $dev = EndpointName::deviceStatePjsip($ep);
                if ($strictIdle) {
                    $checks[] = '$["${' . $dev . '}" = "NOT_INUSE"]';
                } else {
                    $checks[] = '$["${' . $dev . '}" != "INUSE" & "${' . $dev . '}" != "ONHOLD" & "${' . $dev . '}" != "BUSY"]';
                }
            }
            $cond = implode(' | ', $checks);
            $targets = EndpointName::dialPjsipJoin($member['eps']);
            $out .= ' same => n,GotoIf($[' . $cond . ']?rgfd' . $i . ':' . $next . ")\n";
            $out .= ' same => n(rgfd' . $i . '),' . $this->dialApp($targets, $ringTime, $mohClass) . "\n";
            $out .= " same => n,Goto(rgfafter)\n";
            $out .= ' same => n(' . $next . '),NoOp()' . "\n";
        }
        $out .= " same => n(rgfafter),NoOp()\n";

        return $out;
    }

    private function dialLine(string $targets, int $ringTime, ?string $mohClass): string
    {
        return ' same => n,' . $this->dialApp($targets, $ringTime, $mohClass) . "\n";
    }

    private function dialApp(string $targets, int $ringTime, ?string $mohClass): string
    {
        if ($mohClass !== null && $mohClass !== '') {
            return 'Dial(' . $targets . ',' . $ringTime . ',tTXxWwm(' . $this->safeMoh($mohClass) . '))';
        }

        return 'Dial(' . $targets . ',' . $ringTime . ',tTXxWw)';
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

    private function safeMemberNum(string $value): string
    {
        $value = trim($value);

        return preg_match('/^[0-9]{2,8}$/', $value) ? $value : '';
    }

    private function safeCid(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }

        return str_replace(["\r", "\n", ')', ',', '"', ';', '|'], '', $value);
    }

    private function safeAlert(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }

        return str_replace(["\r", "\n", ')', ',', '"', ';', '|', ' '], '', $value);
    }

    private function safeMoh(string $value): string
    {
        return preg_replace('/[^A-Za-z0-9_\-]/', '', $value) ?? '';
    }

    private function safePath(string $path): string
    {
        return str_replace(["\r", "\n", ')', ',', ' '], '', $path);
    }
}
