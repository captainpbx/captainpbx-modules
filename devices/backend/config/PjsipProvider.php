<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Devices\Config;

use CaptainPbx\Modules\Devices\Service\DeviceService;
use CaptainPbx\CaptainCore\Asterisk\AsteriskCodecCapabilities;
use CaptainPbx\CaptainCore\Asterisk\EndpointName;
use CaptainPbx\CaptainCore\Config\ConfigFragment;
use CaptainPbx\CaptainCore\Config\ConfigProvider;
use CaptainPbx\CaptainCore\Telephony\ApplianceMediaAddress;
use CaptainPbx\CaptainCore\Telephony\CallingPolicyLookup;
use CaptainPbx\CaptainCore\Telephony\VoicemailDialHints;

final class PjsipProvider implements ConfigProvider
{
    public function __construct(
        private readonly DeviceService $devices,
        private readonly VoicemailDialHints $mailboxes,
        private readonly AsteriskCodecCapabilities $codecs,
        private readonly ApplianceMediaAddress $mediaAddress,
        private readonly CallingPolicyLookup $callingPolicy,
    ) {
    }

    public function fragments(): array
    {
        $mailboxByExt = [];
        foreach ($this->mailboxes->enabledMailboxes() as $box) {
            $extId = (string) ($box['extension_id'] ?? '');
            if ($extId === '') {
                continue;
            }
            $mailboxByExt[$extId] = (string) $box['number'] . '@vm-' . (string) $box['tenant_slug'];
        }
        $policyByKey = [];
        $internalByKey = [];
        foreach ($this->callingPolicy->extensionPolicyMap() as $m) {
            $key = (string) $m['tenant_slug'] . '|' . (string) $m['number'];
            $outside = strtolower(trim((string) ($m['outside_policy_id'] ?? '')));
            $internal = strtolower(trim((string) ($m['internal_policy_id'] ?? '')));
            if ($outside !== '') {
                $policyByKey[$key] = $outside;
            }
            if ($internal !== '') {
                $internalByKey[$key] = $internal;
            }
        }

        $body = "; CaptainPBX generated PJSIP — do not edit\n\n";
        foreach ($this->devices->compileRows() as $row) {
            $ep = (string) $row['endpoint'];
            $auth = EndpointName::authForEndpoint($ep);
            $username = (string) $row['auth_username'];
            $realm = (string) $row['sip_domain'];
            $transport = strtolower(trim((string) ($row['transport'] ?? 'udp')));
            if (!in_array($transport, ['udp', 'tcp', 'tls', 'ws', 'wss'], true)) {
                $transport = 'udp';
            }
            $isWebrtc = ((string) ($row['type'] ?? '')) === 'webrtc' || $transport === 'ws' || $transport === 'wss';
            // Browser phones use localhost WS behind nginx TLS termination.
            if ($isWebrtc && $transport === 'wss') {
                $transport = 'ws';
            }

            $body .= '[' . $auth . "]\n";
            $body .= "type=auth\n";
            $body .= "auth_type=userpass\n";
            $body .= 'username=' . $username . "\n";
            $body .= 'password=' . $row['secret'] . "\n";
            $body .= 'realm=' . $realm . "\n\n";
            $body .= '[' . $ep . "]\n";
            $body .= "type=aor\n";
            $body .= 'max_contacts=' . max(1, (int) ($row['max_contacts'] ?? 1)) . "\n";
            $body .= "remove_existing=yes\n";
            $body .= 'qualify_frequency=' . max(0, (int) ($row['qualify_frequency'] ?? 60)) . "\n";
            $body .= "qualify_timeout=3\n";
            $body .= "\n";
            $body .= '[' . $ep . "]\n";
            $body .= "type=endpoint\n";
            $body .= 'context=' . $row['context'] . "\n";
            $body .= 'auth=' . $auth . "\n";
            $body .= 'aors=' . $ep . "\n";
            $body .= 'transport=transport-' . $transport . "\n";
            $body .= 'from_domain=' . $realm . "\n";
            $cidNum = trim((string) ($row['outbound_cid'] ?? ''));
            if ($cidNum === '') {
                $cidNum = (string) ($row['number'] ?? $username);
            }
            $body .= 'callerid="' . str_replace(['"', "\n"], '', (string) $row['display_name']) . '" <' . $cidNum . ">\n";
            $body .= "identify_by=username\n";
            $tid = preg_replace('/[^A-Za-z0-9]/', '', (string) ($row['tenant_id'] ?? '')) ?? '';
            if ($tid !== '') {
                $body .= 'set_var=CHANNEL(accountcode)=' . $tid . "\n";
            }
            $slug = preg_replace('/[^A-Za-z0-9-]/', '', (string) ($row['tenant_slug'] ?? '')) ?? '';
            if ($slug !== '') {
                $body .= 'set_var=__TRANSFER_CONTEXT=' . EndpointName::transfer($slug) . "\n";
            }
            $extenNum = preg_replace('/[^0-9*#A-Za-z]/', '', (string) ($row['number'] ?? '')) ?? '';
            if ($extenNum !== '') {
                $body .= 'set_var=__CAPTAIN_EXTEN=' . $extenNum . "\n";
            }
            $polKey = $slug . '|' . $extenNum;
            if ($slug !== '' && $extenNum !== '' && isset($policyByKey[$polKey])) {
                $body .= 'set_var=__CAPTAIN_OUTSIDE_POLICY_ID=' . $policyByKey[$polKey] . "\n";
                $body .= 'set_var=__CAPTAIN_POLICY_ID=' . $policyByKey[$polKey] . "\n";
            }
            if ($slug !== '' && $extenNum !== '' && isset($internalByKey[$polKey])) {
                $body .= 'set_var=__CAPTAIN_INTERNAL_POLICY_ID=' . $internalByKey[$polKey] . "\n";
            }
            $teamId = preg_replace('/[^A-Za-z0-9]/', '', (string) ($row['team_id'] ?? '')) ?? '';
            if ($teamId !== '') {
                $body .= 'set_var=__CAPTAIN_TEAM_ID=' . strtolower($teamId) . "\n";
            }
            $body .= 'dtmf_mode=' . (string) ($row['dtmf_mode'] ?? 'rfc4733') . "\n";
            $body .= "allow_subscribe=yes\n";
            $body .= 'subscribe_context=' . EndpointName::hints((string) $row['tenant_slug']) . "\n";
            // Desk SIP and WebRTC: native REFER plus DTMF *2 / ##. Same for every endpoint.
            $body .= "allow_transfer=yes\n";
            $body .= "refer_blind_progress=yes\n";
            $body .= "send_connected_line=yes\n";
            $body .= "connected_line_method=invite\n";
            $body .= "moh_passthrough=no\n";
            $body .= "device_state_busy_at=1\n";
            $body .= "notify_early_inuse_ringing=yes\n";
            $callGroup = $this->namedGroup((string) ($row['call_group'] ?? ''), (string) ($row['tenant_slug'] ?? ''));
            $pickupGroup = $this->namedGroup((string) ($row['pickup_group'] ?? ''), (string) ($row['tenant_slug'] ?? ''));
            $body .= 'named_call_group=' . $callGroup . "\n";
            $body .= 'named_pickup_group=' . $pickupGroup . "\n";
            $extId = (string) ($row['extension_id'] ?? '');
            if ($extId !== '' && isset($mailboxByExt[$extId])) {
                $body .= 'mailboxes=' . $mailboxByExt[$extId] . "\n";
                $body .= "aggregate_mwi=yes\n";
                $body .= "mwi_subscribe_replaces_unsolicited=yes\n";
            }
            $body .= "disallow=all\n";
            $defaultCodecs = $isWebrtc
                ? AsteriskCodecCapabilities::webrtcDesiredCodecs()
                : 'ulaw,alaw,g722';
            $codecs = (string) ($row['codecs'] ?? $defaultCodecs);
            if ($isWebrtc) {
                $codecs = $this->codecs->webrtcAllowList($codecs !== '' ? $codecs : $defaultCodecs);
            }
            $body .= 'allow=' . $this->codecList($codecs) . "\n";
            if ($isWebrtc) {
                $body .= "webrtc=yes\n";
                $body .= "dtls_auto_generate_cert=yes\n";
                $body .= "media_encryption=dtls\n";
                $body .= "media_use_received_transport=yes\n";
                $body .= "rtcp_mux=yes\n";
                $body .= "use_avpf=yes\n";
                $body .= "ice_support=yes\n";
                // Dial U() plays the answer greeting with no RTP toward the calling
                // browser until the message ends. Lab (1002-2 → 1001): after a ~6 s
                // prompt the browser had Rx=0 at bridge. Keepalive ticks RTP during
                // that wait. Browser ICE consent is ~30 s, not a 5 s drop.
                $body .= "rtp_keepalive=1\n";
                // Media must hairpin through Asterisk (DTLS-SRTP); defaults break WebRTC.
                $body .= "direct_media=no\n";
                $body .= "rtp_symmetric=yes\n";
                $body .= "force_rport=yes\n";
                $body .= "rewrite_contact=yes\n";
                // WS peers look like 127.0.0.1 via nginx. Bind RTP/ICE to the LAN/public
                // media address so STUN/host candidates are not loopback (silent audio).
                $mediaIp = $this->mediaAddress->ipv4();
                if ($mediaIp !== '' && filter_var($mediaIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                    $body .= 'media_address=' . $mediaIp . "\n";
                    $body .= "bind_rtp_to_media_address=yes\n";
                }
            } else {
                $body .= 'direct_media=' . ($this->flag($row, 'direct_media', false) ? 'yes' : 'no') . "\n";
                $body .= 'force_rport=' . ($this->flag($row, 'force_rport', true) ? 'yes' : 'no') . "\n";
                $body .= 'rewrite_contact=' . ($this->flag($row, 'rewrite_contact', true) ? 'yes' : 'no') . "\n";
                $body .= 'rtp_symmetric=' . ($this->flag($row, 'rtp_symmetric', true) ? 'yes' : 'no') . "\n";
            }
            $body .= "\n";
        }

        return [new ConfigFragment('pjsip_captain.conf', $body, 'devices')];
    }

    /** @param array<string, mixed> $row */
    private function flag(array $row, string $key, bool $default): bool
    {
        if (!array_key_exists($key, $row)) {
            return $default;
        }
        $v = $row[$key];
        if (is_bool($v)) {
            return $v;
        }

        return (int) $v === 1;
    }

    private function codecList(string $codecs): string
    {
        $parts = [];
        foreach (explode(',', $codecs) as $codec) {
            $codec = strtolower(trim($codec));
            if ($codec !== '' && preg_match('/^[a-z0-9]+$/', $codec) === 1) {
                $parts[] = $codec;
            }
        }

        return $parts === [] ? 'ulaw' : implode(',', $parts);
    }

    /**
     * Empty call/pickup group → tenant-wide named group so *8 works out of the box.
     * A filled field is the only group (comma-separated names).
     */
    private function namedGroup(string $raw, string $tenantSlug): string
    {
        $parts = [];
        foreach (preg_split('/[\s,;]+/', $raw) ?: [] as $part) {
            $part = preg_replace('/[^A-Za-z0-9_-]/', '', (string) $part) ?? '';
            if ($part === '') {
                continue;
            }
            $part = substr($part, 0, 32);
            if (!in_array($part, $parts, true)) {
                $parts[] = $part;
            }
        }
        if ($parts !== []) {
            return implode(',', $parts);
        }
        $slug = preg_replace('/[^A-Za-z0-9-]/', '', $tenantSlug) ?? '';

        return 't-' . ($slug !== '' ? $slug : 'tenant');
    }
}
