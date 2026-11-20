<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Inbound\Config;

use CaptainPbx\CaptainCore\Asterisk\EndpointName;
use CaptainPbx\CaptainCore\Dialplan\DialplanFragment;
use CaptainPbx\CaptainCore\Dialplan\DialplanProvider;
use CaptainPbx\Modules\Inbound\Service\InboundService;

/**
 * Jail for leftover INVITEs on the bare anonymous endpoint. Maps to one tenant from-pstn.
 */
final class AnonymousInboundDialplanProvider implements DialplanProvider
{
    public function __construct(private readonly InboundService $inbound)
    {
    }

    public function fragments(): array
    {
        $tenants = $this->inbound->unidentifiedIngressTenants();
        $ctx = EndpointName::anonymousJail();
        $body = '[' . $ctx . "]\n";
        if ($tenants === []) {
            $body .= "; no organization accepts unidentified SIP\n";

            return [new DialplanFragment($ctx, $body, 'inbound')];
        }

        $body .= "exten => _.,1,NoOp(CaptainPBX unidentified SIP \${EXTEN})\n";
        $body .= " same => n,Set(DID=\${EXTEN})\n";
        $body .= " same => n,Goto(s,1)\n";
        $body .= "exten => s,1,NoOp(CaptainPBX unidentified SIP DID \${DID})\n";
        $body .= " same => n,Set(CAPTAIN_SIPHOST=\${CUT(CUT(PJSIP_HEADER(read,To),@,2),>,1)})\n";
        $body .= " same => n,Set(CAPTAIN_SIPHOST=\${CUT(CAPTAIN_SIPHOST,:,1)})\n";

        foreach ($tenants as $tenant) {
            $slug = $this->safe((string) $tenant['slug']);
            $domain = $this->safe((string) $tenant['sip_domain']);
            if ($slug === '' || $domain === '') {
                continue;
            }
            $label = 'org-' . $slug;
            $body .= ' same => n,GotoIf($["${CAPTAIN_SIPHOST}"="' . $domain . '"]?' . $label . ")\n";
        }

        $didOwners = [];
        foreach ($tenants as $tenant) {
            $slug = $this->safe((string) $tenant['slug']);
            foreach ($tenant['exact_dids'] as $did) {
                $did = $this->safe((string) $did);
                if ($did === '') {
                    continue;
                }
                $didOwners[$did][] = $slug;
            }
        }
        foreach ($didOwners as $did => $slugs) {
            if (count($slugs) !== 1) {
                continue;
            }
            $label = 'org-' . $slugs[0];
            $body .= ' same => n,GotoIf($["${DID}"="' . $did . '"]?' . $label . ")\n";
        }

        if (count($tenants) === 1) {
            $slug = $this->safe((string) $tenants[0]['slug']);
            if ($slug !== '') {
                $body .= ' same => n,Goto(org-' . $slug . ")\n";
            }
        }

        $body .= " same => n,Hangup()\n";
        $seen = [];
        foreach ($tenants as $tenant) {
            $slug = $this->safe((string) $tenant['slug']);
            if ($slug === '' || isset($seen[$slug])) {
                continue;
            }
            $seen[$slug] = true;
            $body .= ' same => n(org-' . $slug . '),Goto(' . EndpointName::fromPstn($slug) . ",\${DID},1)\n";
        }

        return [new DialplanFragment($ctx, $body, 'inbound')];
    }

    private function safe(string $value): string
    {
        return str_replace(["\r", "\n", '"', ')', ',', ' '], '', $value);
    }
}
