<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Conferences\Config;

use CaptainPbx\CaptainCore\Asterisk\EndpointName;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Destination\DestinationRef;
use CaptainPbx\CaptainCore\Destination\DestinationRegistry;
use CaptainPbx\CaptainCore\Dialplan\CallStepUserEvent;
use CaptainPbx\CaptainCore\Dialplan\DialplanFragment;
use CaptainPbx\CaptainCore\Dialplan\DialplanProvider;
use CaptainPbx\CaptainCore\Media\TenantMediaPaths;
use CaptainPbx\CaptainCore\Telephony\PromptLookup;
use CaptainPbx\Modules\Conferences\Service\ConferenceService;

final class ConferenceDialplanProvider implements DialplanProvider
{
    public function __construct(
        private readonly ConferenceService $service,
        private readonly DestinationRegistry $destinations,
        private readonly PromptLookup $prompts,
        private readonly TenantMediaPaths $paths,
    ) {
    }

    public function fragments(): array
    {
        $out = [];
        foreach ($this->service->compileSets() as $set) {
            $out[] = $this->context(
                (string) $set['tenant_slug'],
                $set['context'],
                $set['rooms'],
                $set['directories'],
            );
        }

        return $out;
    }

    /**
     * @param list<array<string, mixed>> $rooms
     * @param list<array<string, mixed>> $directories
     */
    private function context(string $slug, TenantContext $ctx, array $rooms, array $directories): DialplanFragment
    {
        $name = EndpointName::conferences($slug);
        $body = '[' . $name . "]\n";
        $any = false;
        foreach ($rooms as $row) {
            if (empty($row['enabled'])) {
                continue;
            }
            $num = $this->safeExt((string) ($row['number'] ?? ''));
            if ($num === null) {
                continue;
            }
            $any = true;
            $label = $this->token((string) ($row['name'] ?? $num));
            $bridge = EndpointName::conferenceBridge($slug, $num);
            $bProf = EndpointName::conferenceProfile($slug, $num, 'bridge');
            $uProf = EndpointName::conferenceProfile($slug, $num, 'user');
            $aProf = EndpointName::conferenceProfile($slug, $num, 'admin');
            $uMenu = EndpointName::conferenceProfile($slug, $num, 'umenu');
            $aMenu = EndpointName::conferenceProfile($slug, $num, 'amenu');
            $uMenuArg = !empty($row['allow_menu']) ? ',' . $uMenu : '';
            $aMenuArg = !empty($row['allow_menu']) ? ',' . $aMenu : '';
            $body .= 'exten => ' . $num . ',1,NoOp(CaptainPBX conference ' . $num . ")\n";
            $body .= ' same => n,' . CallStepUserEvent::app('conference', $slug, $label, $num) . "\n";
            $body .= ' same => n,Gosub(' . EndpointName::guard($slug) . ",s,1)\n";
            $body .= " same => n,Answer()\n";
            if (!empty($row['window_enabled'])) {
                $spec = $this->safeTime((string) ($row['window_timespec'] ?? ''));
                if ($spec !== '') {
                    $body .= ' same => n,GotoIfTime(' . $spec . '?open)' . "\n";
                    $body .= $this->compileDest($ctx, $row, 'dest_closed');
                    $body .= " same => n,Hangup()\n";
                    $body .= " same => n(open),NoOp(CaptainPBX conference window open)\n";
                }
            }
            $join = !empty($row['join_prompt_id']) && is_string($row['join_prompt_id'])
                ? $this->prompts->playbackPath($ctx, $row['join_prompt_id'])
                : null;
            if ($join !== null) {
                $body .= ' same => n,Playback(' . $this->safePath($join) . ")\n";
            }
            $userPin = preg_replace('/\D/', '', (string) ($row['user_pin'] ?? '')) ?? '';
            $adminPin = preg_replace('/\D/', '', (string) ($row['admin_pin'] ?? '')) ?? '';
            if ($userPin === '' && $adminPin === '') {
                $body .= " same => n,Goto(user)\n";
            } elseif ($userPin !== '' || $adminPin !== '') {
                $body .= " same => n,Read(CAPTAIN_CONF_PIN,conf-getpin,8,,1,10)\n";
                if ($adminPin !== '') {
                    $body .= ' same => n,GotoIf($["${CAPTAIN_CONF_PIN}" = "' . $adminPin . '"]?admin)' . "\n";
                }
                if ($userPin !== '') {
                    $body .= ' same => n,GotoIf($["${CAPTAIN_CONF_PIN}" = "' . $userPin . '"]?user)' . "\n";
                    $body .= " same => n,Playback(conf-invalidpin)\n";
                    $body .= " same => n,Hangup()\n";
                } else {
                    $body .= " same => n,Goto(user)\n";
                }
            }
            $rec = '';
            if (!empty($row['record_mix'])) {
                $dir = $this->paths->recordingsDir($ctx->tenantId());
                $rec = $dir . '/${STRFTIME(${EPOCH},,%Y/%m)}/conf-' . $num . '-${UNIQUEID}';
            }
            $body .= ' same => n(admin),Set(CONFBRIDGE(user,template)=' . $aProf . ")\n";
            if ($rec !== '') {
                $body .= ' same => n,Set(CONFBRIDGE(bridge,record_file)=' . $this->safePath($rec) . ")\n";
            }
            $body .= ' same => n,ConfBridge(' . $bridge . ',' . $bProf . ',' . $aProf . $aMenuArg . ")\n";
            $body .= " same => n,Hangup()\n";
            $body .= ' same => n(user),Set(CONFBRIDGE(user,template)=' . $uProf . ")\n";
            if ($rec !== '') {
                $body .= ' same => n,Set(CONFBRIDGE(bridge,record_file)=' . $this->safePath($rec) . ")\n";
            }
            $body .= ' same => n,ConfBridge(' . $bridge . ',' . $bProf . ',' . $uProf . $uMenuArg . ")\n";
            $body .= " same => n,Hangup()\n";
        }
        foreach ($directories as $row) {
            if (empty($row['enabled'])) {
                continue;
            }
            $num = $this->safeExt((string) ($row['number'] ?? ''));
            if ($num === null) {
                continue;
            }
            $any = true;
            $digits = max(2, min(8, (int) ($row['digits'] ?? 4)));
            $body .= 'exten => ' . $num . ",1,NoOp(CaptainPBX conference directory)\n";
            $body .= ' same => n,' . CallStepUserEvent::app('conference', $slug, 'Directory', $num) . "\n";
            $body .= ' same => n,Gosub(' . EndpointName::guard($slug) . ",s,1)\n";
            $body .= " same => n,Answer()\n";
            $greet = !empty($row['greeting_prompt_id']) && is_string($row['greeting_prompt_id'])
                ? $this->prompts->playbackPath($ctx, $row['greeting_prompt_id'])
                : null;
            if ($greet !== null) {
                $body .= ' same => n,Playback(' . $this->safePath($greet) . ")\n";
            }
            $body .= ' same => n,Read(CAPTAIN_CONF_ROOM,vm-enter-num-to-call,' . $digits . ",,1,8)\n";
            $body .= ' same => n,GotoIf($["${CAPTAIN_CONF_ROOM}" = ""]?bad)' . "\n";
            $body .= ' same => n,GotoIf($[${DIALPLAN_EXISTS(' . $name . ',${CAPTAIN_CONF_ROOM},1)}]?ok)' . "\n";
            $body .= " same => n(bad),NoOp(CaptainPBX unknown conference room)\n";
            $body .= $this->compileDest($ctx, $row, 'dest_invalid');
            $body .= " same => n,Hangup()\n";
            $body .= ' same => n(ok),Goto(' . $name . ',${CAPTAIN_CONF_ROOM},1)' . "\n";
        }
        if (!$any) {
            $body .= "exten => s,1,Hangup()\n";
        }

        return new DialplanFragment($name, $body, 'conferences');
    }

    /**
     * @param array<string, mixed> $row
     */
    private function compileDest(TenantContext $ctx, array $row, string $prefix): string
    {
        $ref = new DestinationRef(
            (string) ($row[$prefix . '_type'] ?? 'hangup'),
            isset($row[$prefix . '_id']) && is_string($row[$prefix . '_id']) && $row[$prefix . '_id'] !== ''
                ? $row[$prefix . '_id'] : null,
            isset($row[$prefix . '_arg']) && is_string($row[$prefix . '_arg']) ? $row[$prefix . '_arg'] : null,
        );
        $lines = $this->destinations->compile($ctx, $ref);
        $out = '';
        foreach ($lines as $line) {
            $out .= ' same => n,' . $line . "\n";
        }

        return $out;
    }

    private function safeExt(string $n): ?string
    {
        $n = preg_replace('/\D/', '', $n) ?? '';

        return strlen($n) >= 2 && strlen($n) <= 8 ? $n : null;
    }

    private function safePath(string $path): string
    {
        return str_replace([',', '|', "\n", "\r", ')', '('], '', $path);
    }

    private function safeTime(string $spec): string
    {
        $spec = trim($spec);
        if ($spec === '' || !preg_match('/^[0-9:,*a-zA-Z|-]+$/', $spec)) {
            return '';
        }

        return $spec;
    }

    private function token(string $value): string
    {
        return str_replace(["\r", "\n", ')', ',', ':'], '', $value);
    }
}
