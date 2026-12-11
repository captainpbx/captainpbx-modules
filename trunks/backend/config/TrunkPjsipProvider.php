<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Trunks\Config;

use CaptainPbx\Modules\Trunks\Service\TrunkService;
use CaptainPbx\CaptainCore\Asterisk\EndpointName;
use CaptainPbx\CaptainCore\Config\ConfigFragment;
use CaptainPbx\CaptainCore\Config\ConfigProvider;

final class TrunkPjsipProvider implements ConfigProvider
{
    public function __construct(private readonly TrunkService $trunks)
    {
    }

    public function fragments(): array
    {
        $body = "; CaptainPBX generated carrier trunks — do not edit\n\n";
        foreach ($this->trunks->compileRows() as $row) {
            $slug = (string) $row['tenant_slug'];
            $id = (string) $row['id'];
            $ep = EndpointName::trunk($slug, $id);
            $auth = EndpointName::trunkAuth($slug, $id);
            $host = $this->safe((string) $row['host']);
            $port = (int) $row['port'];
            $mode = (string) $row['auth_mode'];
            $hasAuth = $mode !== 'none' && (string) $row['secret'] !== '';
            if ($hasAuth) {
                $body .= "[$auth]\ntype=auth\nauth_type=userpass\n";
                $body .= 'username=' . $this->safe((string) $row['auth_username']) . "\n";
                $body .= 'password=' . $this->safe((string) $row['secret']) . "\n";
                if ((string) $row['realm'] !== '') {
                    $body .= 'realm=' . $this->safe((string) $row['realm']) . "\n";
                }
                $body .= "\n";
            }
            $proxy = $this->outboundProxy((string) $row['outbound_proxy']);
            // When an SBC hop is set, the AOR contact is that hop - not the SIP
            // server host. Dial(PJSIP/${EXTEN}@endpoint) then sends
            // INVITE sip:number@proxy. Putting outbound_proxy on the endpoint
            // cannot work: pjsip.conf treats ; as a comment, so ;lr never loads
            // and PJSIP rewrites RURI to INVITE sip:proxy (number only in Route).
            $receives = (string) $row['registration'] === 'receive';
            $contact = $proxy !== '' ? $proxy : "sip:$host:$port";
            if ($receives) {
                // The far end registers to us; calls go to whatever contact it registered.
                $body .= "[$ep]\ntype=aor\nmax_contacts=1\nremove_existing=yes\n";
            } else {
                $body .= "[$ep]\ntype=aor\ncontact=$contact\n";
            }
            // Always write qualify_frequency, including 0. Omitting the line
            // leaves Asterisk at its AOR default (60) and pjsip reload will
            // not clear a previous 60.
            $body .= 'qualify_frequency=' . max(0, (int) $row['qualify_frequency']) . "\n";
            $body .= 'qualify_timeout=' . (max(100, (int) $row['qualify_timeout_ms']) / 1000) . "\n";
            $body .= "\n[$ep]\ntype=endpoint\n";
            $body .= 'context=' . EndpointName::fromPstn($slug) . "\n";
            $body .= "aors=$ep\ntransport=transport-" . $this->safe((string) $row['transport']) . "\n";
            if ($hasAuth && in_array($mode, ['inbound', 'both'], true)) {
                $body .= "auth=$auth\n";
            }
            if ($hasAuth) {
                $body .= "outbound_auth=$auth\n";
            }
            foreach (['from_user', 'from_domain'] as $key) {
                if ((string) $row[$key] !== '') {
                    $body .= $key . '=' . $this->safe((string) $row[$key]) . "\n";
                }
            }
            $body .= 'identify_by=' . $this->safe((string) $row['identify_by']) . "\n";
            $body .= "disallow=all\nallow=" . $this->codecs((string) $row['codecs']) . "\n";
            $body .= 'dtmf_mode=' . $this->safe((string) $row['dtmf_mode']) . "\n";
            foreach (['direct_media','force_rport','rewrite_contact','rtp_symmetric','trust_id_inbound','trust_id_outbound','send_connected_line','media_encryption_optimistic','t38_udptl'] as $key) {
                $body .= $key . '=' . (!empty($row[$key]) ? 'yes' : 'no') . "\n";
            }
            $body .= 'media_encryption=' . $this->safe((string) $row['media_encryption']) . "\n";
            $body .= 'send_rpid=' . (!empty($row['send_rpid']) ? 'yes' : 'no') . "\n";
            $body .= 'send_pai=' . (!empty($row['send_pai']) ? 'yes' : 'no') . "\n\n";

            $matches = is_array($row['match_hosts'] ?? null) ? $row['match_hosts'] : [];
            if ($matches === [] && (string) $row['identify_by'] === 'ip' && $host !== '') {
                $matches = [$host];
            }
            if ($matches !== [] || (string) $row['match_header'] !== '') {
                $identify = EndpointName::trunkIdentify($slug, $id);
                $body .= "[$identify]\ntype=identify\nendpoint=$ep\n";
                foreach ($matches as $match) $body .= 'match=' . $this->safe((string) $match) . "\n";
                if ((string) $row['match_header'] !== '') $body .= 'match_header=' . $this->safe((string) $row['match_header']) . "\n";
                $body .= "\n";
            }
            // Older Express saves stored registration=none on credential trunks. Still REGISTER.
            $sendReg = !$receives && ((string) $row['registration'] === 'send'
                || ($hasAuth && in_array($mode, ['outbound', 'both'], true)));
            if ($sendReg) {
                $reg = EndpointName::trunkRegistration($slug, $id);
                $client = (string) $row['client_uri_user'] ?: (string) $row['username'];
                $server = (string) $row['server_uri'] ?: "sip:$host:$port";
                $body .= "[$reg]\ntype=registration\ntransport=transport-" . $this->safe((string) $row['transport']) . "\n";
                $body .= 'server_uri=' . $this->safe($server) . "\nclient_uri=sip:" . $this->safe($client) . "@$host\n";
                if ($hasAuth) {
                    $body .= "outbound_auth=$auth\n";
                }
                if ($proxy !== '') {
                    $body .= "outbound_proxy=$proxy\n";
                }
                if ((string) ($row['contact_user'] ?? '') !== '') {
                    $body .= 'contact_user=' . $this->safe((string) $row['contact_user']) . "\n";
                }
                $body .= 'expiration=' . max(60, (int) ($row['expiration'] ?? 3600)) . "\n";
                $body .= 'retry_interval=' . max(5, (int) ($row['retry_interval'] ?? 60)) . "\n";
                $body .= 'max_retries=' . max(0, (int) ($row['max_retries'] ?? 10)) . "\n";
                $body .= 'auth_rejection_permanent=' . (!empty($row['auth_rejection_permanent']) ? 'yes' : 'no') . "\n";
                // Asterisk rejects registration+endpoint unless line=yes.
                $body .= "line=yes\nsupport_path=" . (!empty($row['support_path']) ? 'yes' : 'no') . "\nendpoint=$ep\n\n";
            }
        }
        return [new ConfigFragment('pjsip_trunks_captain.conf', $body, 'trunks')];
    }

    private function safe(string $value): string { return str_replace(["\r", "\n", "\0"], '', trim($value)); }

    /** SIP URI with host:port and no parameters (semicolon starts a pjsip.conf comment). */
    private function outboundProxy(string $value): string
    {
        $value = $this->safe($value);
        if ($value === '') {
            return '';
        }
        if (!preg_match('/^sips?:/i', $value)) {
            $value = 'sip:' . $value;
        }
        $value = preg_replace('/;.*$/s', '', $value) ?? $value;
        if (preg_match('/^(sips?:)(\[[0-9a-fA-F:.]+\]|[A-Za-z0-9][A-Za-z0-9.-]*|\d{1,3}(?:\.\d{1,3}){3})(?::(\d{1,5}))?$/i', $value, $m) !== 1) {
            return '';
        }
        $port = isset($m[3]) && $m[3] !== '' ? $m[3] : '5060';
        $scheme = strncasecmp($m[1], 'sips:', 5) === 0 ? 'sips:' : 'sip:';

        return $scheme . $m[2] . ':' . $port;
    }
    private function codecs(string $value): string
    {
        $out = array_filter(array_map('trim', explode(',', strtolower($value))), static fn (string $v): bool => preg_match('/^[a-z0-9]+$/', $v) === 1);
        return $out === [] ? 'ulaw,alaw' : implode(',', $out);
    }
}
