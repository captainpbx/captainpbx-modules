<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Map;

final class DesksMapper
{
    /**
     * @param list<array<string, mixed>> $users
     * @param list<array<string, mixed>> $devices
     * @param list<array<string, mixed>> $sipRows
     * @param list<array<string, mixed>> $mailboxes
     * @param list<array<string, mixed>> $astdb
     * @param list<array<string, mixed>> $findme
     * @return list<array{kind: string, natural_key: string, payload: array<string, mixed>, status: string, issues: list<array<string, mixed>>}>
     */
    public function map(
        array $users,
        array $devices = [],
        array $sipRows = [],
        array $mailboxes = [],
        array $astdb = [],
        array $findme = [],
        string $secretPolicy = 'keep',
    ): array {
        $out = [];
        $sip = $this->sipById($sipRows);
        $devicesByUser = [];
        foreach ($devices as $device) {
            $id = (string) ($device['id'] ?? '');
            $owner = trim((string) ($device['user'] ?? ''));
            if ($owner === '' || strtolower($owner) === 'none' || strtolower($owner) === 'newuser') {
                $owner = $id;
            }
            $kv = $sip[$id] ?? [];
            $devicesByUser[$owner][] = $device + ['_sip' => $kv];
        }
        $vmByExt = [];
        foreach ($mailboxes as $box) {
            $vmByExt[(string) ($box['mailbox'] ?? $box['extension'] ?? '')] = $box;
        }
        $astByExt = [];
        foreach ($astdb as $row) {
            $ext = (string) ($row['extension'] ?? '');
            if ($ext !== '') {
                $astByExt[$ext][(string) ($row['key'] ?? '')] = (string) ($row['value'] ?? '');
            }
        }
        $fmByExt = [];
        foreach ($findme as $row) {
            $ext = (string) ($row['grpnum'] ?? $row['extension'] ?? $row['id'] ?? '');
            if ($ext !== '') {
                $fmByExt[$ext] = $row;
            }
        }
        foreach ($users as $user) {
            $number = trim((string) ($user['extension'] ?? $user['id'] ?? ''));
            $issues = [];
            if ($number === '' || preg_match('/^[0-9]+$/', $number) !== 1) {
                continue;
            }
            if (preg_match('/^[0-9]{3,8}$/', $number) !== 1) {
                $issues[] = [
                    'severity' => 'blocker',
                    'code' => 'invalid_number',
                    'field' => 'number',
                    'suggestion' => ['renumber' => substr(preg_replace('/\D+/', '', $number) ?? '', 0, 8)],
                ];
            }
            $name = trim((string) ($user['name'] ?? $number));
            $deskDevices = $devicesByUser[$number] ?? [];
            $firstSip = $deskDevices[0]['_sip'] ?? [];
            foreach ($deskDevices as $device) {
                $tech = strtolower((string) ($device['tech'] ?? $device['_sip']['tech'] ?? 'pjsip'));
                if (in_array($tech, ['iax2', 'dahdi', 'custom'], true)) {
                    $issues[] = ['severity' => 'warning', 'code' => 'unsupported_device_tech', 'field' => 'tech'];
                    continue;
                }
                $kv = is_array($device['_sip'] ?? null) ? $device['_sip'] : [];
                $secret = (string) ($device['secret'] ?? $kv['secret'] ?? '');
                $keep = $secretPolicy !== 'regenerate';
                $out[] = [
                    'kind' => 'device',
                    'natural_key' => 'device:number:' . $number . ':' . trim((string) ($device['description'] ?? $device['id'] ?? 'phone')),
                    'payload' => [
                        'extension_ref' => 'number:' . $number,
                        'label' => trim((string) ($device['description'] ?? $number . ' phone')),
                        'type' => $this->deviceType($kv),
                        'secret' => $keep && $secret !== '' ? $secret : '',
                        'secret_policy' => $keep && $secret !== '' ? 'keep' : ($secret === '' ? 'none' : 'new'),
                        'transport' => $this->transport((string) ($kv['transport'] ?? 'udp')),
                        'dtmf_mode' => $this->dtmf((string) ($kv['dtmfmode'] ?? $kv['dtmf_mode'] ?? 'rfc4733')),
                        'codecs' => $this->codecs($kv),
                        'max_contacts' => max(1, (int) ($kv['max_contacts'] ?? 1)),
                        'force_rport' => $this->flag($kv, 'force_rport', true),
                        'rewrite_contact' => $this->flag($kv, 'rewrite_contact', true),
                        'rtp_symmetric' => $this->rtpSymmetric($kv),
                        'direct_media' => $this->flag($kv, 'direct_media', false),
                    ],
                    'status' => 'new',
                    'issues' => [],
                ];
            }
            $vm = $vmByExt[$number] ?? null;
            $ast = $astByExt[$number] ?? [];
            $fm = $fmByExt[$number] ?? [];
            $out[] = [
                'kind' => 'extension',
                'natural_key' => 'number:' . $number,
                'payload' => [
                    'number' => $number,
                    'display_name' => $name !== '' ? $name : 'Extension ' . $number,
                    'email' => $user['email'] ?? ($vm['email'] ?? null),
                    'outbound_cid' => $this->cidNumber((string) ($user['outboundcid'] ?? '')),
                    'emergency_cid' => (string) ($deskDevices[0]['emergency_cid'] ?? $firstSip['emergency_cid'] ?? ''),
                    'language' => (string) ($ast['language'] ?? $user['language'] ?? 'en'),
                    'ring_timeout' => $this->ringTimeout($user),
                    'call_waiting' => $this->on($ast['callwaiting'] ?? $ast['cw'] ?? 'ENABLED'),
                    'dnd' => $this->on($ast['dnd'] ?? ''),
                    'fwd_always' => (string) ($ast['cf'] ?? $ast['CF'] ?? ''),
                    'fwd_busy' => (string) ($ast['cfb'] ?? $ast['CFB'] ?? ''),
                    'fwd_noanswer' => (string) ($ast['cfu'] ?? $ast['CFU'] ?? ''),
                    'record_inbound' => $this->recordMode($ast['recording_in'] ?? $ast['recording_inbound'] ?? ''),
                    'record_outbound' => $this->recordMode($ast['recording_out'] ?? $ast['recording_outbound'] ?? ''),
                    'call_group' => (string) ($firstSip['callgroup'] ?? $firstSip['namedcallgroup'] ?? ''),
                    'pickup_group' => (string) ($firstSip['pickupgroup'] ?? $firstSip['namedpickupgroup'] ?? ''),
                    'account_code' => (string) ($firstSip['accountcode'] ?? ''),
                    'vm_enabled' => $vm !== null,
                    'fmfm_enabled' => $this->fmEnabled($fm),
                    'fmfm_strategy' => (string) ($fm['strategy'] ?? 'hunt'),
                    'fmfm_list' => (string) ($fm['grplist'] ?? ''),
                    'create_device' => false,
                    'create_user' => false,
                ],
                'status' => $this->hasBlocker($issues) ? 'blocked' : 'new',
                'issues' => $issues,
            ];
            if ($vm !== null) {
                $out[] = [
                    'kind' => 'vm_mailbox',
                    'natural_key' => 'mailbox:number:' . $number,
                    'payload' => [
                        'extension_ref' => 'number:' . $number,
                        'pin' => (string) ($vm['pin'] ?? ''),
                        'email_to' => array_values(array_filter([(string) ($vm['email'] ?? '')])),
                    ],
                    'status' => 'new',
                    'issues' => [],
                ];
            }
        }

        return $out;
    }

    /**
     * @param list<array<string, mixed>> $sipRows
     * @return array<string, array<string, string>>
     */
    private function sipById(array $sipRows): array
    {
        $out = [];
        foreach ($sipRows as $row) {
            $id = (string) ($row['id'] ?? '');
            $key = (string) ($row['keyword'] ?? $row['key'] ?? '');
            if ($id === '' || $key === '') {
                continue;
            }
            $out[$id][$key] = (string) ($row['data'] ?? $row['value'] ?? '');
        }

        return $out;
    }

    /**
     * @param array<string, string> $kv
     */
    private function deviceType(array $kv): string
    {
        $webrtc = strtolower((string) ($kv['webrtc'] ?? ''));
        $avpf = strtolower((string) ($kv['avpf'] ?? ''));
        $ice = strtolower((string) ($kv['icesupport'] ?? ''));
        if ($webrtc === 'yes' || ($avpf === 'yes' && $ice === 'yes')) {
            return 'webrtc';
        }

        return 'desk_phone';
    }

    private function transport(string $raw): string
    {
        $raw = strtolower($raw);
        foreach (['wss', 'ws', 'tls', 'tcp', 'udp'] as $t) {
            if (str_contains($raw, $t)) {
                return $t === 'ws' ? 'ws' : $t;
            }
        }

        return 'udp';
    }

    private function dtmf(string $raw): string
    {
        $raw = strtolower($raw);
        if ($raw === 'rfc2833' || $raw === 'rfc4733') {
            return 'rfc4733';
        }

        return $raw !== '' ? $raw : 'rfc4733';
    }

    /**
     * @param array<string, string> $kv
     */
    private function codecs(array $kv): string
    {
        $allow = array_filter(array_map('trim', explode(',', strtolower((string) ($kv['allow'] ?? 'ulaw,alaw,g722')))));
        $deny = array_filter(array_map('trim', explode(',', strtolower((string) ($kv['disallow'] ?? '')))));
        $keep = array_values(array_diff($allow, $deny, ['all']));
        if ($keep === [] || in_array('all', $allow, true)) {
            $keep = ['ulaw', 'alaw', 'g722'];
        }

        return implode(',', $keep);
    }

    /**
     * @param array<string, string> $kv
     */
    private function flag(array $kv, string $key, bool $default): bool
    {
        if (!array_key_exists($key, $kv)) {
            return $default;
        }
        $v = strtolower((string) $kv[$key]);

        return !in_array($v, ['no', '0', 'false', 'off'], true);
    }

    /**
     * @param array<string, string> $kv
     */
    private function rtpSymmetric(array $kv): bool
    {
        $nat = strtolower((string) ($kv['nat'] ?? ''));
        if (str_contains($nat, 'comedia') || str_contains($nat, 'force_rport')) {
            return true;
        }

        return $this->flag($kv, 'rtp_symmetric', true);
    }

    private function cidNumber(string $raw): string
    {
        if (preg_match('/<([^>]+)>/', $raw, $m) === 1) {
            return trim($m[1]);
        }

        return trim($raw);
    }

    /**
     * @param array<string, mixed> $user
     */
    private function ringTimeout(array $user): int
    {
        $t = (int) ($user['ringtimer'] ?? 0);

        return $t > 0 ? $t : 30;
    }

    private function on(string $raw): bool
    {
        $v = strtolower(trim($raw));

        return in_array($v, ['yes', '1', 'enabled', 'on', 'true'], true);
    }

    private function recordMode(string $raw): string
    {
        $v = strtolower(trim($raw));
        if (in_array($v, ['force', 'yes', 'always'], true)) {
            return 'yes';
        }

        return 'no';
    }

    /**
     * @param array<string, mixed> $fm
     */
    private function fmEnabled(array $fm): bool
    {
        if ($fm === []) {
            return false;
        }
        $ddial = strtolower((string) ($fm['ddial'] ?? ''));

        return $ddial === '' || $ddial === 'no' || $ddial === 'disabled';
    }

    /**
     * @param list<array<string, mixed>> $issues
     */
    private function hasBlocker(array $issues): bool
    {
        foreach ($issues as $issue) {
            if (($issue['severity'] ?? '') === 'blocker') {
                return true;
            }
        }

        return false;
    }
}
