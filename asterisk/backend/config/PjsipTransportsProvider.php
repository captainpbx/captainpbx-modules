<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Asterisk\Config;

use CaptainPbx\CaptainCore\Config\ConfigFragment;
use CaptainPbx\CaptainCore\Config\ConfigProvider;
use CaptainPbx\CaptainCore\Firewall\ListenPorts;
use CaptainPbx\Modules\Asterisk\Service\GlobalSipService;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * PJSIP transports for Sync & Apply.
 *
 * transport-ws binds 127.0.0.1 (nginx TLS termination). Without
 * external_media_address, ICE advertises loopback and WebRTC media is silent.
 * transport-tls is emitted only when certificate files are readable.
 */
final class PjsipTransportsProvider implements ConfigProvider
{
    public function __construct(
        private readonly GlobalSipService $globalSip,
        private readonly ListenPorts $listenPorts,
        #[Autowire('%env(CAPTAIN_CORE_VERSION)%')]
        private readonly string $coreVersion = '1.0.0',
    ) {
    }

    public function fragments(): array
    {
        $cfg = $this->globalSip->compile();
        $media = $this->globalSip->resolveMediaAddress();
        $signaling = $this->globalSip->resolveSignalingAddress();
        $nets = $cfg['local_nets'];
        $udpPort = (int) $cfg['sip_udp_port'];
        $tcpPort = (int) $cfg['sip_tcp_port'];
        $tlsPort = (int) ($cfg['sip_tls_port'] ?? 5061);

        $body = "; CaptainPBX generated PJSIP transports — do not edit\n\n";
        $order = preg_replace('/[^a-z,_]/', '', strtolower((string) ($cfg['endpoint_identifier_order'] ?? 'ip,username,anonymous,header,auth_username'))) ?? '';
        if ($order === '') {
            $order = 'ip,username,anonymous,header,auth_username';
        }
        $body .= "[global]\ntype=global\n";
        $body .= "; pjsip reload does not replace [global] — Apply module-reloads res_pjsip when this section changes.\n";
        $body .= 'user_agent=' . $this->userAgent() . "\n";
        $body .= 'endpoint_identifier_order=' . $order . "\n\n";
        $body .= $this->transport('transport-udp', 'udp', '0.0.0.0:' . $udpPort, $media, $signaling, $nets);
        $body .= $this->transport('transport-tcp', 'tcp', '0.0.0.0:' . $tcpPort, $media, $signaling, $nets);
        // WS peers are always 127.0.0.1 (nginx). Never list loopback as local_net or
        // external_media_address is ignored and ICE advertises loopback (no browser audio).
        $body .= $this->transport(
            'transport-ws',
            'ws',
            '127.0.0.1:8088',
            $media,
            $signaling,
            $this->withoutLoopback($nets),
        );

        $cert = trim((string) ($cfg['tls_cert_file'] ?? ''));
        $key = trim((string) ($cfg['tls_privkey_file'] ?? ''));
        if ($cert === '') {
            $cert = '/etc/ssl/captainpbx/fullchain.pem';
        }
        if ($key === '') {
            $key = '/etc/ssl/captainpbx/privkey.pem';
        }
        if (@is_readable($cert) && @is_readable($key)) {
            $body .= $this->transport(
                'transport-tls',
                'tls',
                '0.0.0.0:' . $tlsPort,
                $media,
                $signaling,
                $nets,
                $cert,
                $key,
            );
        }

        foreach ($this->listenPorts->extraSipBinds() as $extra) {
            $proto = $extra['proto'];
            $port = $extra['port'];
            $id = 'transport-' . $proto . '-' . $port;
            if ($proto === 'tls') {
                if (!@is_readable($cert) || !@is_readable($key)) {
                    continue;
                }
                $body .= $this->transport($id, 'tls', '0.0.0.0:' . $port, $media, $signaling, $nets, $cert, $key);
                continue;
            }
            $body .= $this->transport($id, $proto, '0.0.0.0:' . $port, $media, $signaling, $nets);
        }

        return [new ConfigFragment('pjsip_transports_captain.conf', $body, 'asterisk')];
    }

    /**
     * @param list<string> $nets
     */
    private function transport(
        string $id,
        string $protocol,
        string $bind,
        string $media,
        string $signaling,
        array $nets,
        string $cert = '',
        string $key = '',
    ): string {
        $out = '[' . $id . "]\n";
        $out .= "type=transport\n";
        $out .= 'protocol=' . $protocol . "\n";
        $out .= 'bind=' . $bind . "\n";
        // WS must stay allow_reload=no so portal REGISTER survives Apply.
        // UDP/TCP/TLS must reload or Global SIP bind/NAT/TLS never reach Asterisk.
        $out .= 'allow_reload=' . ($protocol === 'ws' ? 'no' : 'yes') . "\n";
        if ($protocol === 'tls') {
            $out .= 'cert_file=' . $cert . "\n";
            $out .= 'priv_key_file=' . $key . "\n";
            $out .= "method=tlsv1_2\n";
        }
        if ($media !== '') {
            $out .= 'external_media_address=' . $media . "\n";
        }
        if ($signaling !== '') {
            $out .= 'external_signaling_address=' . $signaling . "\n";
        }
        foreach ($nets as $net) {
            $out .= 'local_net=' . $net . "\n";
        }
        $out .= "\n";

        return $out;
    }

    private function userAgent(): string
    {
        $version = preg_replace('/[^A-Za-z0-9._+-]/', '', $this->coreVersion) ?? '';
        if ($version === '') {
            $version = '1.0.0';
        }

        return 'CaptainPBX/' . $version;
    }

    /**
     * @param list<string> $nets
     * @return list<string>
     */
    private function withoutLoopback(array $nets): array
    {
        $out = [];
        foreach ($nets as $net) {
            $n = trim($net);
            if ($n === '' || $n === '127.0.0.1' || str_starts_with($n, '127.')) {
                continue;
            }
            if (preg_match('/^127\.0\.0\.0\/(?:8|255\.0\.0\.0)$/', $n) === 1) {
                continue;
            }
            $out[] = $n;
        }

        return $out;
    }
}
