<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Inbound\Config;

use CaptainPbx\Modules\Inbound\Service\InboundService;
use CaptainPbx\CaptainCore\Asterisk\EndpointName;
use CaptainPbx\CaptainCore\Destination\DestinationRef;
use CaptainPbx\CaptainCore\Destination\DestinationRegistry;
use CaptainPbx\CaptainCore\Dialplan\DialplanFragment;
use CaptainPbx\CaptainCore\Dialplan\DialplanProvider;
use CaptainPbx\CaptainCore\Dialplan\QosHangupDialplan;
use CaptainPbx\CaptainCore\Media\RecordingDialplan;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;

final class InboundDialplanProvider implements DialplanProvider
{
    public function __construct(
        private readonly InboundService $routes,
        private readonly DestinationRegistry $destinations,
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
            $body = '[' . EndpointName::inbound($slug) . "]\n";
            $count = 0;
            foreach ($set['routes'] as $route) {
                if (empty($route['enabled'])) {
                    continue;
                }
                $did = trim((string) $route['did']);
                $extension = $did === '' ? '_X!' : (strpbrk($did, 'XNZ!.[]') !== false ? '_' . ltrim($did, '_') : $did);
                $cid = trim((string) $route['cid']);
                if ($cid !== '') {
                    $extension .= '/' . (strpbrk($cid, 'XNZ!.[]') !== false ? '_' . ltrim($cid, '_') : $cid);
                }
                $ref = new DestinationRef(
                    (string) $route['destination_type'],
                    $route['destination_id'] ? (string) $route['destination_id'] : null,
                    $route['destination_arg'] ? (string) $route['destination_arg'] : null,
                );
                $apps = $this->destinations->compileOrHangup($set['context'], $ref);
                $didStamp = '${EXTEN}';
                $userfield = 'sip=' . $this->safe($sipDomain) . '\\;dir=inbound\\;did=' . $didStamp;
                $body .= 'exten => ' . $extension . ',1,NoOp(CaptainPBX inbound ' . $this->safe((string) $route['name']) . ")\n";
                $body .= ' same => n,Set(CHANNEL(accountcode)=' . $this->safe($tenantId) . ")\n";
                $policy = (string) ($route['record'] ?? 'inherit');
                if ($this->recording->willStart($tenantId, $policy)) {
                    $userfield .= '\\;rec=1';
                }
                $body .= ' same => n,Set(CHANNEL(userfield)=' . $userfield . ")\n";
                $body .= ' same => n,' . QosHangupDialplan::pushApp() . "\n";
                $body .= $this->recording->emitForPolicy($tenantId, $policy);
                foreach ($apps as $app) {
                    $body .= ' same => n,' . $app . "\n";
                }
                $count++;
            }
            if ($count === 0) {
                $body .= "; no inbound routes configured\n";
            }
            $out[] = new DialplanFragment(EndpointName::inbound($slug), $body, 'inbound');
        }

        return $out;
    }

    private function safe(string $value): string
    {
        return str_replace(["\r", "\n", ')', ','], '', $value);
    }
}
