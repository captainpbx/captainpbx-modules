<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Inbound\Config;

use CaptainPbx\CaptainCore\Asterisk\EndpointName;
use CaptainPbx\CaptainCore\Config\ConfigFragment;
use CaptainPbx\CaptainCore\Config\ConfigProvider;
use CaptainPbx\Modules\Inbound\Service\InboundService;

/**
 * Reserved PJSIP anonymous endpoints for organizations that accept unidentified SIP.
 */
final class PjsipAnonymousProvider implements ConfigProvider
{
    public function __construct(private readonly InboundService $inbound)
    {
    }

    public function fragments(): array
    {
        $tenants = $this->inbound->unidentifiedIngressTenants();
        $body = "; CaptainPBX unidentified inbound SIP — do not edit\n\n";
        if ($tenants === []) {
            return [new ConfigFragment('pjsip_anonymous_captain.conf', $body, 'inbound')];
        }
        $jail = EndpointName::anonymousJail();
        $body .= $this->endpoint(EndpointName::anonymous(), $jail);
        foreach ($tenants as $tenant) {
            $domain = (string) $tenant['sip_domain'];
            if ($domain === '') {
                continue;
            }
            $body .= $this->endpoint(
                EndpointName::anonymous($domain),
                EndpointName::fromPstn((string) $tenant['slug']),
            );
        }

        return [new ConfigFragment('pjsip_anonymous_captain.conf', $body, 'inbound')];
    }

    private function endpoint(string $id, string $context): string
    {
        $out = '[' . $id . "]\n";
        $out .= "type=endpoint\n";
        $out .= 'context=' . $context . "\n";
        $out .= "disallow=all\nallow=ulaw,alaw\n";
        $out .= "direct_media=no\nforce_rport=yes\nrewrite_contact=yes\nrtp_symmetric=yes\n";
        $out .= "trust_id_inbound=no\n\n";

        return $out;
    }
}
