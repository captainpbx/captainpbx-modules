<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Asterisk\Service;

use CaptainPbx\CaptainCore\Config\ApplyState;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Firewall\ListenPorts;
use CaptainPbx\CaptainCore\Logging\AppLogger;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use CaptainPbx\CaptainCore\Security\SecretBox;
use CaptainPbx\CaptainCore\Telephony\DefaultRtpMediaPorts;
use CaptainPbx\Modules\Asterisk\Repository\GlobalSipRepository;

/**
 * Appliance-wide SIP/RTP settings (NAT, RTP ports, ICE/STUN/TURN). Not per extension.
 */
final class GlobalSipService
{
    public const DEFAULT_LOCAL_NETS = [
        '10.0.0.0/8',
        '172.16.0.0/12',
        '192.168.0.0/16',
    ];

    public const DEFAULT_ENDPOINT_IDENTIFIER_ORDER = 'ip,username,anonymous,header,auth_username';

    private const ENDPOINT_IDENTIFIERS = [
        'ip' => true,
        'username' => true,
        'anonymous' => true,
        'header' => true,
        'auth_username' => true,
    ];

    public function __construct(
        private readonly GlobalSipRepository $repo,
        private readonly SecretBox $secrets,
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
        private readonly ApplyState $applyState,
        private readonly AppLogger $log,
        private readonly RtpFirewallSync $rtpFirewall,
        private readonly ListenPorts $listenPorts,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function get(): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'asterisk.sip.read');

        return $this->publicRow($this->repo->current());
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function save(array $payload): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'asterisk.sip.write');
        $existing = $this->repo->current() ?? [];

        $ice = array_key_exists('ice_support', $payload)
            ? $this->asFlag($payload['ice_support'])
            : ($existing === [] ? true : $this->asFlag($existing['ice_support'] ?? true, true));

        $asteriskStun = array_key_exists('asterisk_stun', $payload)
            ? $this->asFlag($payload['asterisk_stun'])
            : ($existing === [] ? false : $this->asFlag($existing['asterisk_stun'] ?? 0));

        $stun = array_key_exists('stun_addr', $payload)
            ? trim((string) $payload['stun_addr'])
            : (string) ($existing['stun_addr'] ?? '');

        $turn = array_key_exists('turn_addr', $payload)
            ? trim((string) $payload['turn_addr'])
            : (string) ($existing['turn_addr'] ?? '');

        $turnUser = array_key_exists('turn_username', $payload)
            ? trim((string) $payload['turn_username'])
            : (string) ($existing['turn_username'] ?? '');

        $media = array_key_exists('external_media_address', $payload)
            ? trim((string) $payload['external_media_address'])
            : (string) ($existing['external_media_address'] ?? '');

        $signaling = array_key_exists('external_signaling_address', $payload)
            ? trim((string) $payload['external_signaling_address'])
            : (string) ($existing['external_signaling_address'] ?? '');

        $localNets = array_key_exists('local_nets', $payload)
            ? $this->normalizeLocalNets($payload['local_nets'])
            : $this->localNetsFromRow($existing);

        $rtpStart = array_key_exists('rtp_start', $payload)
            ? (int) $payload['rtp_start']
            : (int) ($existing['rtp_start'] ?? DefaultRtpMediaPorts::START);
        $rtpEnd = array_key_exists('rtp_end', $payload)
            ? (int) $payload['rtp_end']
            : (int) ($existing['rtp_end'] ?? DefaultRtpMediaPorts::END);

        $sipUdp = array_key_exists('sip_udp_port', $payload)
            ? (int) $payload['sip_udp_port']
            : (int) ($existing['sip_udp_port'] ?? 5060);
        $sipTcp = array_key_exists('sip_tcp_port', $payload)
            ? (int) $payload['sip_tcp_port']
            : (int) ($existing['sip_tcp_port'] ?? 5060);
        $sipTls = array_key_exists('sip_tls_port', $payload)
            ? (int) $payload['sip_tls_port']
            : (int) ($existing['sip_tls_port'] ?? 5061);
        $tlsCert = array_key_exists('tls_cert_file', $payload)
            ? trim((string) $payload['tls_cert_file'])
            : (string) ($existing['tls_cert_file'] ?? '');
        $tlsKey = array_key_exists('tls_privkey_file', $payload)
            ? trim((string) $payload['tls_privkey_file'])
            : (string) ($existing['tls_privkey_file'] ?? '');
        $identifierOrder = array_key_exists('endpoint_identifier_order', $payload)
            ? $this->normalizeEndpointIdentifierOrder($payload['endpoint_identifier_order'])
            : $this->normalizeEndpointIdentifierOrder($existing['endpoint_identifier_order'] ?? self::DEFAULT_ENDPOINT_IDENTIFIER_ORDER);

        $this->assertHostPort('stun_addr', $stun, true);
        $this->assertHostPort('turn_addr', $turn, true);
        $this->assertIpv4OrEmpty('external_media_address', $media);
        $this->assertIpv4OrEmpty('external_signaling_address', $signaling);
        $this->assertRtpRange($rtpStart, $rtpEnd);
        $this->assertSipPort('sip_udp_port', $sipUdp);
        $this->assertSipPort('sip_tcp_port', $sipTcp);
        $this->assertSipPort('sip_tls_port', $sipTls);
        $this->assertCertPath('tls_cert_file', $tlsCert);
        $this->assertCertPath('tls_privkey_file', $tlsKey);
        if ($turnUser !== '' && !preg_match('/^[\x21-\x7E]{1,128}$/', $turnUser)) {
            throw new ValidationException(['turn_username' => ['Invalid TURN username']]);
        }

        $turnEnc = $existing['turn_password_enc'] ?? null;
        if (array_key_exists('turn_password', $payload)) {
            $plain = (string) $payload['turn_password'];
            if ($plain === '') {
                $turnEnc = null;
            } else {
                if (strlen($plain) > 256 || preg_match('/[\r\n=]/', $plain)) {
                    throw new ValidationException(['turn_password' => ['Invalid TURN password']]);
                }
                $turnEnc = $this->secrets->encrypt($plain);
            }
        }

        $this->repo->save([
            'ice_support' => $ice ? 1 : 0,
            'asterisk_stun' => $asteriskStun ? 1 : 0,
            'stun_addr' => $stun,
            'turn_addr' => $turn !== '' ? $turn : null,
            'turn_username' => $turnUser !== '' ? $turnUser : null,
            'turn_password_enc' => $turnEnc,
            'external_media_address' => $media !== '' ? $media : null,
            'external_signaling_address' => $signaling !== '' ? $signaling : null,
            'local_nets' => implode("\n", $localNets),
            'rtp_start' => $rtpStart,
            'rtp_end' => $rtpEnd,
            'sip_udp_port' => $sipUdp,
            'sip_tcp_port' => $sipTcp,
            'sip_tls_port' => $sipTls,
            'tls_cert_file' => $tlsCert !== '' ? $tlsCert : null,
            'tls_privkey_file' => $tlsKey !== '' ? $tlsKey : null,
            'endpoint_identifier_order' => $identifierOrder,
        ]);
        $this->applyState->markPending();
        try {
            $this->listenPorts->mergeSip($sipUdp, $sipTcp, $sipTls);
        } catch (\InvalidArgumentException $e) {
            throw new ValidationException(['sip_udp_port' => [$e->getMessage()]]);
        }
        // Keep Shield media ports in sync immediately so a range change cannot black-hole RTP
        // before the next Asterisk Sync & Apply.
        $this->rtpFirewall->sync(true);
        $this->log->info('Asterisk', 'global_sip.save', 'Global SIP settings updated');

        return $this->publicRow($this->repo->current());
    }

    /**
     * @return array{
     *   ice_support: bool,
     *   asterisk_stun: bool,
     *   stun_addr: string,
     *   turn_addr: string,
     *   turn_username: string,
     *   turn_password: string,
     *   external_media_address: string,
     *   external_signaling_address: string,
     *   local_nets: list<string>,
     *   rtp_start: int,
     *   rtp_end: int,
     *   sip_udp_port: int,
     *   sip_tcp_port: int,
     *   sip_tls_port: int,
     *   endpoint_identifier_order: string
     * }
     */
    public function compile(): array
    {
        $row = $this->repo->current();
        $pub = $this->publicRow($row);
        $password = '';
        $enc = is_array($row) ? ($row['turn_password_enc'] ?? null) : null;
        if (is_string($enc) && $enc !== '') {
            try {
                $password = $this->secrets->decrypt($enc);
            } catch (\Throwable) {
                $password = '';
            }
        }

        return [
            'ice_support' => (bool) $pub['ice_support'],
            'asterisk_stun' => (bool) $pub['asterisk_stun'],
            'stun_addr' => (string) $pub['stun_addr'],
            'turn_addr' => (string) ($pub['turn_addr'] ?? ''),
            'turn_username' => (string) ($pub['turn_username'] ?? ''),
            'turn_password' => $password,
            'external_media_address' => (string) ($pub['external_media_address'] ?? ''),
            'external_signaling_address' => (string) ($pub['external_signaling_address'] ?? ''),
            'local_nets' => is_array($pub['local_nets'] ?? null) ? $pub['local_nets'] : self::DEFAULT_LOCAL_NETS,
            'rtp_start' => (int) $pub['rtp_start'],
            'rtp_end' => (int) $pub['rtp_end'],
            'sip_udp_port' => (int) $pub['sip_udp_port'],
            'sip_tcp_port' => (int) $pub['sip_tcp_port'],
            'sip_tls_port' => (int) $pub['sip_tls_port'],
            'tls_cert_file' => (string) ($pub['tls_cert_file'] ?? ''),
            'tls_privkey_file' => (string) ($pub['tls_privkey_file'] ?? ''),
            'endpoint_identifier_order' => (string) $pub['endpoint_identifier_order'],
        ];
    }

    public function resolveMediaAddress(): string
    {
        $override = trim((string) ($this->compile()['external_media_address'] ?? ''));
        if ($override !== '' && filter_var($override, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return $override;
        }

        return $this->hintMediaAddress();
    }

    public function resolveSignalingAddress(): string
    {
        $override = trim((string) ($this->compile()['external_signaling_address'] ?? ''));
        if ($override !== '' && filter_var($override, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return $override;
        }

        return $this->resolveMediaAddress();
    }

    /**
     * @param array<string, mixed>|null $row
     * @return array<string, mixed>
     */
    private function publicRow(?array $row): array
    {
        if ($row === null) {
            [$ice, $stun, $asteriskStun] = $this->resolveIce(null);

            return $this->withSipListenPorts([
                'ice_support' => $ice,
                'asterisk_stun' => $asteriskStun,
                'stun_addr' => $stun,
                'turn_addr' => '',
                'turn_username' => '',
                'turn_password_set' => false,
                'external_media_address' => '',
                'external_signaling_address' => '',
                'resolved_media_address' => $this->hintMediaAddress(),
                'local_nets' => self::DEFAULT_LOCAL_NETS,
                'local_nets_text' => implode("\n", self::DEFAULT_LOCAL_NETS),
                'rtp_start' => DefaultRtpMediaPorts::START,
                'rtp_end' => DefaultRtpMediaPorts::END,
                'sip_udp_port' => 5060,
                'sip_tcp_port' => 5060,
                'sip_tls_port' => 5061,
                'tls_cert_file' => '',
                'tls_privkey_file' => '',
                'tls_ready' => false,
                'endpoint_identifier_order' => self::DEFAULT_ENDPOINT_IDENTIFIER_ORDER,
                'needs_apply' => $this->applyState->pending(),
            ]);
        }

        $media = (string) ($row['external_media_address'] ?? '');
        $signaling = (string) ($row['external_signaling_address'] ?? '');
        $nets = $this->localNetsFromRow($row);
        $tlsCert = (string) ($row['tls_cert_file'] ?? '');
        $tlsKey = (string) ($row['tls_privkey_file'] ?? '');
        [$ice, $stun, $asteriskStun] = $this->resolveIce($row);

        return $this->withSipListenPorts([
            'ice_support' => $ice,
            'asterisk_stun' => $asteriskStun,
            'stun_addr' => $stun,
            'turn_addr' => (string) ($row['turn_addr'] ?? ''),
            'turn_username' => (string) ($row['turn_username'] ?? ''),
            'turn_password_set' => is_string($row['turn_password_enc'] ?? null) && $row['turn_password_enc'] !== '',
            'external_media_address' => $media,
            'external_signaling_address' => $signaling,
            'resolved_media_address' => $media !== '' ? $media : $this->hintMediaAddress(),
            'local_nets' => $nets,
            'local_nets_text' => implode("\n", $nets),
            'rtp_start' => (int) ($row['rtp_start'] ?? DefaultRtpMediaPorts::START),
            'rtp_end' => (int) ($row['rtp_end'] ?? DefaultRtpMediaPorts::END),
            'sip_udp_port' => (int) ($row['sip_udp_port'] ?? 5060),
            'sip_tcp_port' => (int) ($row['sip_tcp_port'] ?? 5060),
            'sip_tls_port' => (int) ($row['sip_tls_port'] ?? 5061),
            'tls_cert_file' => $tlsCert,
            'tls_privkey_file' => $tlsKey,
            'tls_ready' => $this->tlsFilesReady($tlsCert, $tlsKey),
            'endpoint_identifier_order' => $this->coerceEndpointIdentifierOrder($row['endpoint_identifier_order'] ?? self::DEFAULT_ENDPOINT_IDENTIFIER_ORDER),
            'needs_apply' => $this->applyState->pending(),
        ]);
    }

    /**
     * @param array<string, mixed> $out
     * @return array<string, mixed>
     */
    private function withSipListenPorts(array $out): array
    {
        $listen = $this->listenPorts->current();
        $out['sip_udp_port'] = $listen['sip_udp'];
        $out['sip_tcp_port'] = $listen['sip_tcp'];
        $out['sip_tls_port'] = $listen['sip_tls'];

        return $out;
    }

    /**
     * ICE/STUN come from Global SIP settings only. Empty STUN is allowed.
     *
     * @param array<string, mixed>|null $row
     * @return array{0: bool, 1: string, 2: bool}
     */
    private function resolveIce(?array $row): array
    {
        if ($row === null) {
            return [true, '', false];
        }
        $stun = trim((string) ($row['stun_addr'] ?? ''));
        $ice = array_key_exists('ice_support', $row)
            ? $this->asFlag($row['ice_support'], true)
            : true;
        $asteriskStun = $this->asFlag($row['asterisk_stun'] ?? 0);

        return [$ice, $stun, $asteriskStun];
    }

    /**
     * MariaDB TINYINT / PDO may hand back 0/1, bool, "1", or a single byte.
     */
    private function asFlag(mixed $value, bool $whenMissing = false): bool
    {
        if ($value === null || $value === '') {
            return $whenMissing;
        }
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (int) $value !== 0;
        }
        if (is_string($value)) {
            $v = strtolower(trim($value));
            if (in_array($v, ['1', 'true', 'yes', 'on'], true) || $value === "\x01") {
                return true;
            }
            if (in_array($v, ['0', 'false', 'no', 'off'], true) || $value === "\x00") {
                return false;
            }
        }

        return (int) $value === 1;
    }

    /**
     * @param array<string, mixed> $row
     * @return list<string>
     */
    private function localNetsFromRow(array $row): array
    {
        $raw = $row['local_nets'] ?? null;
        if (is_string($raw) && trim($raw) !== '') {
            return $this->normalizeLocalNets($raw);
        }

        return self::DEFAULT_LOCAL_NETS;
    }

    /**
     * @param mixed $value
     * @return list<string>
     */
    private function normalizeLocalNets(mixed $value): array
    {
        $lines = [];
        if (is_array($value)) {
            foreach ($value as $v) {
                $lines[] = trim((string) $v);
            }
        } else {
            foreach (preg_split('/[\r\n,]+/', (string) $value) ?: [] as $line) {
                $lines[] = trim($line);
            }
        }
        $out = [];
        foreach ($lines as $line) {
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            if (!$this->isCidrOrIpv4($line)) {
                throw new ValidationException(['local_nets' => ['Use IPv4 or CIDR lines (e.g. 192.168.0.0/16)']]);
            }
            // Loopback must never be local_net: portal WebRTC peers appear as 127.0.0.1
            // via nginx, and local_net would defeat external_media_address (silent audio).
            if ($this->isLoopbackNet($line)) {
                continue;
            }
            $out[] = $line;
        }
        if ($out === []) {
            return self::DEFAULT_LOCAL_NETS;
        }

        return array_values(array_unique($out));
    }

    private function isLoopbackNet(string $value): bool
    {
        if ($value === '127.0.0.1' || str_starts_with($value, '127.')) {
            return true;
        }
        if (preg_match('/^127\.0\.0\.0\/(?:8|255\.0\.0\.0)$/', $value) === 1) {
            return true;
        }

        return false;
    }

    private function isCidrOrIpv4(string $value): bool
    {
        if (filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return true;
        }
        if (!preg_match('/^(\d{1,3}(?:\.\d{1,3}){3})\/(\d{1,2})$/', $value, $m)) {
            return false;
        }
        if (filter_var($m[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            return false;
        }
        $pref = (int) $m[2];

        return $pref >= 0 && $pref <= 32;
    }

    private function assertRtpRange(int $start, int $end): void
    {
        if ($start < 1024 || $start > 65534) {
            throw new ValidationException(['rtp_start' => ['RTP start must be 1024–65534']]);
        }
        if ($end <= $start || $end > 65535) {
            throw new ValidationException(['rtp_end' => ['RTP end must be greater than start and ≤ 65535']]);
        }
        if (($end - $start) < 100) {
            throw new ValidationException(['rtp_end' => ['Allow at least 100 RTP ports']]);
        }
    }

    private function assertSipPort(string $field, int $port): void
    {
        if ($port < 1 || $port > 65535) {
            throw new ValidationException([$field => ['Invalid SIP port']]);
        }
    }

    private function assertCertPath(string $field, string $value): void
    {
        if ($value === '') {
            return;
        }
        if (preg_match('#^/[A-Za-z0-9._/-]{1,240}$#', $value) !== 1 || str_contains($value, '..')) {
            throw new ValidationException([$field => ['Use an absolute path under /etc or /var']]);
        }
    }

    private function normalizeEndpointIdentifierOrder(mixed $value): string
    {
        $parsed = $this->parseEndpointIdentifierOrder($value);
        if ($parsed === []) {
            throw new ValidationException(['endpoint_identifier_order' => ['format']]);
        }

        return implode(',', $parsed);
    }

    private function coerceEndpointIdentifierOrder(mixed $value): string
    {
        $parsed = $this->parseEndpointIdentifierOrder($value);

        return $parsed === [] ? self::DEFAULT_ENDPOINT_IDENTIFIER_ORDER : implode(',', $parsed);
    }

    /**
     * @return list<string>
     */
    private function parseEndpointIdentifierOrder(mixed $value): array
    {
        $raw = strtolower(trim((string) $value));
        if ($raw === '') {
            return explode(',', self::DEFAULT_ENDPOINT_IDENTIFIER_ORDER);
        }
        $out = [];
        foreach (explode(',', $raw) as $part) {
            $token = trim($part);
            if ($token === '' || !isset(self::ENDPOINT_IDENTIFIERS[$token])) {
                return [];
            }
            if (!in_array($token, $out, true)) {
                $out[] = $token;
            }
        }

        return $out;
    }

    private function tlsFilesReady(string $cert, string $key): bool
    {
        $cert = $cert !== '' ? $cert : '/etc/ssl/captainpbx/fullchain.pem';
        $key = $key !== '' ? $key : '/etc/ssl/captainpbx/privkey.pem';

        return @is_readable($cert) && @is_readable($key);
    }

    private function hintMediaAddress(): string
    {
        $hint = '';
        foreach ($this->mediaAddressHintPaths() as $path) {
            if (!is_readable($path)) {
                continue;
            }
            $raw = trim((string) @file_get_contents($path));
            if ($raw !== '' && filter_var($raw, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                $hint = $raw;
                break;
            }
        }
        if ($hint === '') {
            return '';
        }
        // Boot can record a NAT address before DHCP. Wizard Sync & Apply must
        // publish the address that is on the NIC now, not that stale hint.
        $byIface = self::localIpv4ByIface();
        if ($byIface === [] || in_array($hint, $byIface, true)) {
            return $hint;
        }
        $primary = self::primaryLocalIpv4($byIface);

        return $primary !== '' ? $primary : $hint;
    }

    /**
     * @return array<string, string> interface name => IPv4
     */
    private static function localIpv4ByIface(): array
    {
        if (!function_exists('net_get_interfaces')) {
            return [];
        }
        $out = [];
        foreach (net_get_interfaces() ?: [] as $name => $info) {
            if (!is_array($info)) {
                continue;
            }
            foreach ($info['unicast'] ?? [] as $addr) {
                if (!is_array($addr) || (int) ($addr['family'] ?? 0) !== AF_INET) {
                    continue;
                }
                $ip = (string) ($addr['address'] ?? '');
                if ($ip === '' || str_starts_with($ip, '127.')) {
                    continue;
                }
                $out[(string) $name] = $ip;
            }
        }

        return $out;
    }

    /**
     * @param array<string, string> $byIface
     */
    private static function primaryLocalIpv4(array $byIface): string
    {
        $route = @file_get_contents('/proc/net/route');
        if (is_string($route)) {
            foreach (preg_split('/\R/', $route) ?: [] as $line) {
                $cols = preg_split('/\s+/', trim($line)) ?: [];
                if (count($cols) >= 2 && $cols[1] === '00000000' && isset($byIface[$cols[0]])) {
                    return $byIface[$cols[0]];
                }
            }
        }
        $ips = array_values($byIface);
        sort($ips);

        return $ips[0] ?? '';
    }

    /**
     * @return list<string>
     */
    private function mediaAddressHintPaths(): array
    {
        if (getenv('APP_ENV') === 'test') {
            return [];
        }
        $paths = ['/var/lib/captainpbx/asterisk/media_address'];
        $dataDir = getenv('CAPTAIN_DATADIR');
        if (is_string($dataDir) && $dataDir !== '') {
            $paths[] = rtrim($dataDir, '/') . '/asterisk/media_address';
        }

        return array_values(array_unique($paths));
    }

    private function assertIpv4OrEmpty(string $field, string $value): void
    {
        if ($value === '') {
            return;
        }
        if (filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            throw new ValidationException([$field => ['Use an IPv4 address']]);
        }
    }

    private function assertHostPort(string $field, string $value, bool $allowEmpty): void
    {
        if ($value === '') {
            if ($allowEmpty) {
                return;
            }
            throw new ValidationException([$field => ['Required']]);
        }
        if (!preg_match('/^(?:\[[0-9A-Fa-f:]+\]|[A-Za-z0-9._\-]+)(?::\d{1,5})?$/', $value)) {
            throw new ValidationException([$field => ['Use host or host:port']]);
        }
        if (str_contains($value, ':') && !str_starts_with($value, '[')) {
            $port = (int) substr($value, (int) strrpos($value, ':') + 1);
            if ($port < 1 || $port > 65535) {
                throw new ValidationException([$field => ['Invalid port']]);
            }
        }
    }
}
