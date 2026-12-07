<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Outbound\Config;

use CaptainPbx\Modules\Outbound\Service\OutboundService;
use CaptainPbx\CaptainCore\Asterisk\EndpointName;
use CaptainPbx\CaptainCore\Dialplan\DialplanFragment;
use CaptainPbx\CaptainCore\Dialplan\DialplanProvider;
use CaptainPbx\CaptainCore\Dialplan\QosHangupDialplan;
use CaptainPbx\CaptainCore\Media\RecordingDialplan;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;
use CaptainPbx\CaptainCore\Telephony\TrunkDirectory;

final class OutboundDialplanProvider implements DialplanProvider
{
    public function __construct(
        private readonly OutboundService $routes,
        private readonly TrunkDirectory $trunks,
        private readonly TenantLookup $tenants,
        private readonly RecordingDialplan $recording,
    ) {
    }

    public function fragments(): array
    {
        $out = [];
        foreach ($this->routes->compileSets() as $set) {
            $slug = $set['tenant_slug'];
            $tenantId = $set['context']->tenantId();
            $sipDomain = $this->tenants->sipDomain($tenantId) ?? '';
            $this->recording->ensureDirs($tenantId);
            $body = '[' . EndpointName::outbound($slug) . "]\n";
            $count = 0;
            $trunkNames = [];
            $usableEndpoints = [];
            foreach ($this->trunks->listForTenant($set['context']) as $trunk) {
                $tid = (string) $trunk['id'];
                $trunkNames[$tid] = (string) ($trunk['name'] ?? $tid);
                if (!empty($trunk['enabled']) && in_array((string) $trunk['direction'], ['both', 'outbound'], true)) {
                    $usableEndpoints[$tid] = (string) $trunk['endpoint'];
                }
            }
            foreach ($set['routes'] as $route) {
                if (empty($route['enabled'])) {
                    continue;
                }
                foreach ($route['patterns'] as $pattern) {
                    $match = (string) $pattern['match'];
                    $first = true;
                    $drop = strlen((string) $pattern['prefix_remove']) + (int) $pattern['strip'];
                    $number = (string) $pattern['prepend'] . '${EXTEN' . ($drop > 0 ? ':' . $drop : '') . '}';
                    $tried = [];
                    foreach ($route['trunk_ids'] as $trunkId) {
                        $tried[] = $trunkNames[(string) $trunkId] ?? (string) $trunkId;
                    }
                    $triedLabel = $this->safe(implode(' -> ', $tried));
                    $userfield = 'sip=' . $this->safe($sipDomain) . '\\;dir=outbound';
                    $body .= 'exten => _' . $match . ',1,NoOp(CaptainPBX outbound ' . $this->safe((string) $route['name']) . ")\n";
                    $body .= ' same => n,Set(CHANNEL(accountcode)=' . $this->safe($tenantId) . ")\n";
                    $policy = (string) ($route['record'] ?? 'inherit');
                    if ($this->recording->willStart($tenantId, $policy)) {
                        $userfield .= '\\;rec=1';
                    }
                    $body .= ' same => n,Set(CHANNEL(userfield)=' . $userfield . ")\n";
                    $body .= ' same => n,' . QosHangupDialplan::pushApp() . "\n";
                    $applied = $this->recording->emitForPolicy($tenantId, $policy);
                    if ($applied !== '') {
                        $body .= $applied;
                    } else {
                        $body .= ' same => n,Gosub(' . EndpointName::record($slug) . ",s,1)\n";
                    }
                    if (!empty($route['notify_excess'])) {
                        $body .= ' same => n,Set(CAPTAIN_OUTBOUND_ROUTE=' . $this->safe((string) $route['name']) . ")\n";
                        $body .= ' same => n,Set(CAPTAIN_OUTBOUND_ROUTE_ID=' . $this->safe((string) $route['id']) . ")\n";
                        $body .= ' same => n,Set(CAPTAIN_OUTBOUND_DIALED_SENT=' . $this->safe($number) . ")\n";
                        $body .= ' same => n,Set(CAPTAIN_OUTBOUND_TRUNKS=' . $triedLabel . ")\n";
                        $body .= ' same => n,Set(CAPTAIN_OUTBOUND_REASON=trunk_exhausted)' . "\n";
                        $body .= ' same => n,Set(CAPTAIN_OUTBOUND_NOTIFY_EXCESS=1)' . "\n";
                        if (!empty($route['notify_in_app'])) {
                            $body .= " same => n,Set(CAPTAIN_OUTBOUND_NOTIFY_INAPP=1)\n";
                        }
                        if (!empty($route['notify_email_enabled']) && (string) ($route['notify_email'] ?? '') !== '') {
                            $body .= ' same => n,Set(CAPTAIN_OUTBOUND_NOTIFY_EMAIL=' . $this->safe((string) $route['notify_email']) . ")\n";
                        }
                    }
                    if ((string) $route['cid_mode'] === 'force' && (string) $route['outbound_cid'] !== '') {
                        $body .= ' same => n,Set(CALLERID(num)=' . $this->safe((string) $route['outbound_cid']) . ")\n";
                    }
                    $emergency = !empty($route['emergency']);
                    if (!$emergency) {
                        $greet = EndpointName::answerGreet($slug);
                        $body .= ' same => n,Set(CAPTAIN_GREET_OPT=${IF($[${DIALPLAN_EXISTS(' . $greet . ',s,1)} & "${CAPTAIN_GREET_OUT}" != ""]?U(' . $greet . "^out):)})\n";
                    }
                    foreach ($route['trunk_ids'] as $trunkId) {
                        $endpoint = $usableEndpoints[(string) $trunkId] ?? '';
                        if ($endpoint === '') {
                            continue;
                        }
                        $flags = $emergency ? 'tTXxWw' : 'tTXxWw${CAPTAIN_GREET_OPT}';
                        $body .= ' same => n,Dial(PJSIP/' . $number . '@' . $endpoint . ',60,' . $flags . ")\n";
                        $body .= ' same => n,GotoIf($["${DIALSTATUS}" = "ANSWER"]?done)' . "\n";
                        $first = false;
                    }
                    if (!$first) {
                        if (!empty($route['notify_excess'])) {
                            $body .= ' same => n,UserEvent(CaptainOutboundExcess,Route: ${CAPTAIN_OUTBOUND_ROUTE}'
                                . ',RouteId: ${CAPTAIN_OUTBOUND_ROUTE_ID}'
                                . ',Dialed: ${EXTEN}'
                                . ',DialedSent: ${CAPTAIN_OUTBOUND_DIALED_SENT}'
                                . ',Status: ${DIALSTATUS}'
                                . ',Reason: ${CAPTAIN_OUTBOUND_REASON}'
                                . ',Trunks: ${CAPTAIN_OUTBOUND_TRUNKS}'
                                . ',Caller: ${CALLERID(num)}'
                                . ',Email: ${CAPTAIN_OUTBOUND_NOTIFY_EMAIL}'
                                . ',InApp: ${CAPTAIN_OUTBOUND_NOTIFY_INAPP})' . "\n";
                        }
                        $body .= " same => n,Congestion(10)\n";
                        $body .= " same => n(done),Hangup()\n";
                    } elseif ($route['trunk_ids'] !== []) {
                        $body .= " same => n,Congestion(10)\n";
                        $body .= " same => n,Hangup()\n";
                    }
                    $count++;
                }
            }
            if ($count === 0) {
                $body .= "; no outbound routes configured\n";
            }
            $out[] = new DialplanFragment(EndpointName::outbound($slug), $body, 'outbound');
        }

        return $out;
    }

    private function safe(string $value): string
    {
        return str_replace(["\r", "\n", ')', ','], '', $value);
    }
}
