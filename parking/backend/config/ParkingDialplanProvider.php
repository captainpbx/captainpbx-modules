<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Parking\Config;

use CaptainPbx\CaptainCore\Asterisk\EndpointName;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Destination\DestinationRef;
use CaptainPbx\CaptainCore\Destination\DestinationRegistry;
use CaptainPbx\CaptainCore\Dialplan\CallStepUserEvent;
use CaptainPbx\CaptainCore\Dialplan\DialplanFragment;
use CaptainPbx\CaptainCore\Dialplan\DialplanProvider;
use CaptainPbx\Modules\Parking\Service\ParkingService;

final class ParkingDialplanProvider implements DialplanProvider
{
    public function __construct(
        private readonly ParkingService $service,
        private readonly DestinationRegistry $destinations,
    ) {
    }

    public function fragments(): array
    {
        $out = [];
        foreach ($this->service->compileSets() as $set) {
            $slug = $set['tenant_slug'];
            $ctx = $set['context'];
            $out[] = $this->parkinglotSetup($slug, $set['rows']);
            $out[] = $this->parkingContext($slug, $set['rows']);
            $out[] = $this->timeoutContext($slug, $ctx, $set['rows']);
            $out[] = $this->hintsFragment($slug, $set['rows']);
        }

        return $out;
    }

    /**
     * CHANNEL(parkinglot) for every internal caller and every SIP callee (transfer / lot dial).
     *
     * @param list<array<string, mixed>> $rows
     */
    private function parkinglotSetup(string $slug, array $rows): DialplanFragment
    {
        $name = EndpointName::parking($slug) . 'lot';
        $lot = null;
        foreach ($rows as $row) {
            if (!empty($row['enabled']) && !empty($row['is_default'])) {
                $lot = EndpointName::parkingLot($slug, (string) $row['id']);
                break;
            }
        }
        if ($lot === null) {
            foreach ($rows as $row) {
                if (!empty($row['enabled']) && ($row['spaces'] ?? []) !== []) {
                    $lot = EndpointName::parkingLot($slug, (string) $row['id']);
                    break;
                }
            }
        }
        $body = '[' . $name . "]\n";
        $body .= "exten => s,1,NoOp(CaptainPBX parkinglot " . $slug . ")\n";
        if ($lot !== null) {
            $body .= $this->compileParkingLotVars($lot);
        }
        $body .= " same => n,Return()\n";
        $body .= "exten => callee,1,NoOp(CaptainPBX callee parkinglot " . $slug . ")\n";
        $group = 't-' . preg_replace('/[^A-Za-z0-9-]/', '', $slug);
        $body .= ' same => n,Set(CHANNEL(namedcallgroup)=' . $group . ")\n";
        $body .= ' same => n,Set(CHANNEL(namedpickupgroup)=' . $group . ")\n";
        $body .= ' same => n,Set(__TRANSFER_CONTEXT=' . EndpointName::transfer($slug) . ")\n";
        if ($lot !== null) {
            $body .= $this->compileParkingLotVars($lot);
        }
        $body .= " same => n,Return()\n";

        return new DialplanFragment($name, $body, 'parking');
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    private function parkingContext(string $slug, array $rows): DialplanFragment
    {
        $name = EndpointName::parking($slug);
        $guard = EndpointName::guard($slug);
        $body = '[' . $name . "]\n";
        $any = false;
        foreach ($rows as $row) {
            if (empty($row['enabled'])) {
                continue;
            }
            $spaces = $row['spaces'] ?? [];
            if ($spaces === []) {
                continue;
            }
            $lotExt = $this->safeExt((string) $row['lot_extension']);
            if ($lotExt === null) {
                continue;
            }
            $any = true;
            $lot = EndpointName::parkingLot($slug, (string) $row['id']);
            $body .= 'exten => ' . $lotExt . ',1,NoOp(CaptainPBX park lot ' . $this->safe((string) $row['name']) . ")\n";
            $body .= ' same => n,Gosub(' . $guard . ",s,1)\n";
            $body .= ' same => n,' . CallStepUserEvent::app('park', $slug, (string) $row['name'], $lotExt) . "\n";
            $body .= $this->compileParkingLotVars($lot);
            $body .= ' same => n,Park(' . $lot . ",s)\n";
            $body .= " same => n,Playback(pbx-parkingfailed)\n";
            $body .= " same => n,Hangup()\n";

            foreach ($spaces as $space) {
                $slot = $this->safeExt((string) $space['tenant_slot']);
                $ast = (int) $space['asterisk_space'];
                if ($slot === null || $ast < 1) {
                    continue;
                }
                $body .= 'exten => ' . $slot . ',1,NoOp(CaptainPBX pick up slot ' . $slot . ")\n";
                $body .= ' same => n,Gosub(' . $guard . ",s,1)\n";
                $body .= ' same => n,' . CallStepUserEvent::app('unpark', $slug, (string) $row['name'], $slot) . "\n";
                $body .= $this->compileParkingLotVars($lot);
                $body .= ' same => n,ParkedCall(' . $lot . ',' . $ast . ")\n";
                $body .= " same => n,Playback(pbx-parkingfailed)\n";
                $body .= " same => n,Hangup()\n";
            }
        }
        if (!$any) {
            $body .= "; no parking lots\n";
        }

        return new DialplanFragment($name, $body, 'parking');
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    private function timeoutContext(string $slug, TenantContext $ctx, array $rows): DialplanFragment
    {
        $name = EndpointName::parkingTimeout($slug);
        $body = '[' . $name . "]\n";
        $lots = [];
        foreach ($rows as $row) {
            if (empty($row['enabled']) || ($row['spaces'] ?? []) === []) {
                continue;
            }
            $lots[] = $row;
        }
        if ($lots === []) {
            $body .= "; no parking timeouts\n";

            return new DialplanFragment($name, $body, 'parking');
        }

        // res_parking comebacktoorigin=no starts at flattened PARKER
        // (PJSIP_1001@domain), then s - never the parking-space number.
        $body .= "exten => _PJSIP_.,1,Goto(s,1)\n";
        $body .= "exten => _X.,1,Goto(s,1)\n";
        $body .= "exten => s,1,NoOp(CaptainPBX park timeout \${PARKEDLOT} \${PARKING_SPACE} \${PARKER})\n";
        $body .= ' same => n,Set(__TRANSFER_CONTEXT=' . EndpointName::transfer($slug) . ")\n";
        foreach ($lots as $i => $row) {
            $lot = EndpointName::parkingLot($slug, (string) $row['id']);
            $body .= ' same => n,GotoIf($["${PARKEDLOT}" = "' . $lot . '"]?l' . $i . ',1)' . "\n";
        }
        $body .= " same => n,Goto(l0,1)\n";

        foreach ($lots as $i => $row) {
            $comeback = !empty($row['comeback_to_parker']);
            $ring = max(5, (int) ($row['comeback_dial_time'] ?? 20));
            $cid = $this->safeCid(isset($row['cid_prefix']) ? (string) $row['cid_prefix'] : '');
            $alert = $this->safeAlert(isset($row['alert_info']) ? (string) $row['alert_info'] : '');
            $ref = new DestinationRef(
                (string) ($row['destination_type'] ?? 'hangup'),
                $row['destination_id'] ? (string) $row['destination_id'] : null,
                $row['destination_arg'] ? (string) $row['destination_arg'] : null,
            );
            $fb = 'l' . $i . 'fb';
            $ok = 'l' . $i . 'ok';
            $body .= 'exten => l' . $i . ',1,NoOp(CaptainPBX park timeout lot ' . $i . ")\n";
            if ($cid !== '') {
                $body .= ' same => n,Set(CALLERID(name)=' . $cid . '${CALLERID(name)})' . "\n";
            }
            if ($alert !== '') {
                $body .= ' same => n,Set(__ALERT_INFO=' . $alert . ")\n";
            }
            if ($comeback) {
                $body .= ' same => n,Gosub(' . $name . ',parker,1)' . "\n";
                $body .= ' same => n,GotoIf($["${CAPTAIN_PARKER_DIAL}" = ""]?' . $fb . ')' . "\n";
                $body .= ' same => n,Ringing()' . "\n";
                $body .= ' same => n,Dial(${CAPTAIN_PARKER_DIAL},' . $ring . ",r)\n";
                $body .= ' same => n,GotoIf($["${DIALSTATUS}" = "ANSWER"]?' . $ok . ')' . "\n";
            }
            $body .= ' same => n(' . $fb . '),NoOp(CaptainPBX park timeout fallback)' . "\n";
            foreach ($this->destinations->compileOrHangup($ctx, $ref) as $app) {
                $body .= ' same => n,' . $app . "\n";
            }
            $body .= ' same => n(' . $ok . '),Hangup()' . "\n";
        }
        $body .= $this->compileParkerResolve();

        return new DialplanFragment($name, $body, 'parking');
    }

    /**
     * PARKER is a dead channel (PJSIP/user@domain-hex). Dial that string cannot
     * ring the phone. Build the same escaped PJSIP/user\@domain Dial used for
     * extensions. Never use ';' here - it is an extensions.conf comment.
     */
    private function compileParkerResolve(): string
    {
        $out = "exten => parker,1,NoOp(CaptainPBX resolve parker \${PARKER} flat \${PARKER_FLAT})\n";
        $out .= " same => n,Set(CAPTAIN_PARKER_DIAL=)\n";
        $out .= " same => n,Set(CAPTAIN_PARKER_EP=)\n";
        $out .= " same => n,GotoIf(\$[\"\${PARKER}\" != \"\"]?fromchan)\n";
        $out .= " same => n,GotoIf(\$[\"\${PARKER_FLAT:0:6}\" = \"PJSIP_\"]?fromflat)\n";
        $out .= " same => n,Goto(fail)\n";
        $out .= " same => n(fromflat),Set(CAPTAIN_PARKER_EP=\${PARKER_FLAT:6})\n";
        $out .= " same => n,Goto(parts)\n";
        $out .= " same => n(fromchan),Set(CAPTAIN_PARKER_RAW=\${CUT(PARKER,/,2)})\n";
        $out .= " same => n,GotoIf(\$[\"\${CAPTAIN_PARKER_RAW}\" = \"\"]?fail)\n";
        $out .= " same => n,Set(CAPTAIN_PARKER_EP=\${CAPTAIN_PARKER_RAW})\n";
        $out .= " same => n,GotoIf(\$[\"\${CAPTAIN_PARKER_RAW:-9:1}\" != \"-\"]?parts)\n";
        $out .= " same => n,Set(CAPTAIN_PARKER_EP=\${CAPTAIN_PARKER_RAW:0:\${MATH(\${LEN(\${CAPTAIN_PARKER_RAW})}-9,i)}})\n";
        $out .= " same => n(parts),GotoIf(\$[\"\${CAPTAIN_PARKER_EP}\" = \"\"]?fail)\n";
        $out .= " same => n,Set(CAPTAIN_PARKER_USER=\${CUT(CAPTAIN_PARKER_EP,@,1)})\n";
        $out .= " same => n,Set(CAPTAIN_PARKER_DOM=\${CUT(CAPTAIN_PARKER_EP,@,2)})\n";
        $out .= " same => n,GotoIf(\$[\"\${CAPTAIN_PARKER_USER}\" = \"\"]?fail)\n";
        $out .= " same => n,GotoIf(\$[\"\${CAPTAIN_PARKER_DOM}\" = \"\"]?fail)\n";
        $out .= " same => n,Set(CAPTAIN_PARKER_DIAL=PJSIP/\${CAPTAIN_PARKER_USER}\\@\${CAPTAIN_PARKER_DOM})\n";
        $out .= " same => n,Set(CAPTAIN_PARKER_NUM=\${CUT(CAPTAIN_PARKER_USER,-,1)})\n";
        $out .= " same => n,GotoIf(\$[\"\${CAPTAIN_PARKER_NUM}\" = \"\"]?ok)\n";
        $out .= " same => n,GotoIf(\$[\"\${CAPTAIN_PARKER_NUM}\" = \"\${CAPTAIN_PARKER_USER}\"]?ok)\n";
        $out .= " same => n,Set(CAPTAIN_PARKER_DIAL=\${CAPTAIN_PARKER_DIAL}&PJSIP/\${CAPTAIN_PARKER_NUM}\\@\${CAPTAIN_PARKER_DOM})\n";
        $out .= " same => n,Goto(ok)\n";
        $out .= " same => n(fail),Set(CAPTAIN_PARKER_DIAL=)\n";
        $out .= " same => n,Return()\n";
        $out .= " same => n(ok),Return()\n";

        return $out;
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    private function hintsFragment(string $slug, array $rows): DialplanFragment
    {
        $name = EndpointName::hints($slug);
        $body = '[' . $name . "]\n";
        $any = false;
        foreach ($rows as $row) {
            if (empty($row['enabled']) || empty($row['hints'])) {
                continue;
            }
            $lot = EndpointName::parkingLot($slug, (string) $row['id']);
            foreach ($row['spaces'] ?? [] as $space) {
                $slot = $this->safeExt((string) $space['tenant_slot']);
                $ast = (int) $space['asterisk_space'];
                if ($slot === null || $ast < 1) {
                    continue;
                }
                $any = true;
                $body .= 'exten => ' . $slot . ',hint,park:' . $ast . '@' . $lot . "\n";
            }
        }
        if (!$any) {
            $body .= "; no parking hints\n";
        }

        return new DialplanFragment($name, $body, 'parking');
    }

    private function compileParkingLotVars(string $lot): string
    {
        return ' same => n,Set(__PARKINGLOT=' . $lot . ")\n"
            . ' same => n,Set(CHANNEL(parkinglot)=' . $lot . ")\n";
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
}
