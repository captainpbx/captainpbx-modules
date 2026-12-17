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
     * @param list<array<string, mixed>> $callforward
     * @param list<array<string, mixed>> $dndRows
     * @param list<array<string, mixed>> $followStatus
     * @param list<array<string, mixed>> $callwaiting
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
        array $callforward = [],
        array $dndRows = [],
        bool $callforwardPresent = false,
        bool $dndPresent = false,
        array $followStatus = [],
        array $callwaiting = [],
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
        foreach ($followStatus as $row) {
            $ext = (string) ($row['grpnum'] ?? '');
            if ($ext !== '' && array_key_exists('ddial', $row) && isset($fmByExt[$ext])) {
                $fmByExt[$ext]['ddial'] = $row['ddial'];
            }
        }
        $cwByExt = [];
        foreach ($callwaiting as $row) {
            $cwByExt[(string) ($row['id'] ?? '')] = $this->on((string) ($row['value'] ?? ''));
        }
        $numbers = [];
        foreach ($users as $user) {
            $numbers[trim((string) ($user['extension'] ?? $user['id'] ?? ''))] = true;
        }
        $cfById = [];
        foreach ($callforward as $row) {
            $id = (string) ($row['id'] ?? '');
            if ($id !== '') {
                $cfById[$id] = $row;
            }
        }
        $dndById = [];
        foreach ($dndRows as $row) {
            $id = (string) ($row['id'] ?? '');
            if ($id !== '') {
                $dndById[$id] = $row;
            }
        }
        foreach ($users as $user) {
            $number = trim((string) ($user['extension'] ?? $user['id'] ?? ''));
            $issues = [];
            if ($number === '' || preg_match('/^[0-9]+$/', $number) !== 1) {
                continue;
            }
            if (preg_match('/^[0-9]{3,8}$/', $number) !== 1) {
                $suggest = $this->suggestNumber($number);
                $issues[] = [
                    'severity' => 'blocker',
                    'code' => 'invalid_number',
                    'field' => 'number',
                    'suggestion' => ['number' => $suggest, 'renumber' => $suggest],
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
            $follow = $this->followMe($fm, $ast, $number, $numbers, $issues);
            $payload = [
                'number' => $number,
                'display_name' => $name !== '' ? $name : 'Extension ' . $number,
                'email' => $user['email'] ?? ($vm['email'] ?? null),
                    'outbound_cid' => '',
                'emergency_cid' => (string) ($deskDevices[0]['emergency_cid'] ?? $firstSip['emergency_cid'] ?? ''),
                'language' => (string) ($ast['language'] ?? $user['language'] ?? 'en'),
                'ring_timeout' => $this->ringTimeout($user, $ast),
                'call_group' => (string) ($firstSip['callgroup'] ?? $firstSip['namedcallgroup'] ?? ''),
                'pickup_group' => (string) ($firstSip['pickupgroup'] ?? $firstSip['namedpickupgroup'] ?? ''),
                'account_code' => (string) ($firstSip['accountcode'] ?? ''),
                'vm_enabled' => $vm !== null,
                'fmfm_enabled' => $follow['enabled'],
                'fmfm_strategy' => $follow['strategy'],
                'fmfm_list' => $follow['list'],
                'create_device' => false,
                'create_user' => false,
            ];
            $deviceIds = [];
            foreach ($deskDevices as $device) {
                $did = (string) ($device['id'] ?? '');
                if ($did !== '') {
                    $deviceIds[] = $did;
                }
            }
            $payload['outbound_cid'] = $this->outboundCid($user, $ast, $number);
            $this->applyAst($payload, $issues, $ast, $number, $deviceIds, $cfById, $dndById, $callforwardPresent, $dndPresent);
            if ($cwByExt !== []) {
                // The old system drops a person from this list when call waiting is off.
                $payload['call_waiting'] = $cwByExt[$number] ?? false;
                $missing = array_values(array_diff($payload['not_in_backup'] ?? [], ['call_waiting']));
                unset($payload['not_in_backup']);
                if ($missing !== []) {
                    $payload['not_in_backup'] = $missing;
                }
            }
            $out[] = [
                'kind' => 'extension',
                'natural_key' => 'number:' . $number,
                'payload' => $payload,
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
     * @param array<string, string> $ast
     */
    private function ringTimeout(array $user, array $ast): int
    {
        $t = (int) ($user['ringtimer'] ?? 0);
        if ($t <= 0) {
            $t = (int) ($ast['ringtimer'] ?? 0);
        }

        return $t > 0 ? $t : 30;
    }

    /**
     * @param array<string, mixed> $user
     * @param array<string, string> $ast
     */
    private function outboundCid(array $user, array $ast, string $number): string
    {
        $fromUser = $this->cidNumber((string) ($user['outboundcid'] ?? ''));
        if ($fromUser === $number) {
            $fromUser = '';
        }
        $mask = trim((string) ($ast['cid_masquerade'] ?? ''));
        if ($mask !== '' && $mask !== $number) {
            return $mask;
        }

        return $fromUser;
    }

    /**
     * @param array<string, mixed> $payload
     * @param list<array<string, mixed>> $issues
     * @param array<string, string> $ast
     * @param list<string> $deviceIds
     * @param array<string, array<string, mixed>> $cfById
     * @param array<string, array<string, mixed>> $dndById
     */
    private function applyAst(
        array &$payload,
        array &$issues,
        array $ast,
        string $number,
        array $deviceIds,
        array $cfById,
        array $dndById,
        bool $callforwardPresent,
        bool $dndPresent,
    ): void {
        $missing = [];
        $this->applyPresenceBool($payload, $issues, $ast, 'call_waiting', ['callwaiting', 'cw'], $missing);
        $lookup = array_merge([$number], $deviceIds);
        if ($dndPresent) {
            $dnd = false;
            foreach ($lookup as $id) {
                if (isset($dndById[$id])) {
                    $dnd = $this->on((string) ($dndById[$id]['value'] ?? ''));
                    break;
                }
            }
            if (!$dnd && $this->astHas($ast, ['dnd'])) {
                $dnd = $this->on((string) ($ast['dnd'] ?? ''));
            }
            $payload['dnd'] = $dnd;
        } else {
            $this->applyPresenceBool($payload, $issues, $ast, 'dnd', ['dnd'], $missing);
        }
        if ($callforwardPresent) {
            $cf = [];
            foreach ($lookup as $id) {
                if (isset($cfById[$id])) {
                    $cf = $cfById[$id];
                    break;
                }
            }
            $payload['fwd_always'] = (string) ($cf['CF'] ?? '');
            $payload['fwd_busy'] = (string) ($cf['CFB'] ?? '');
            $payload['fwd_noanswer'] = (string) ($cf['CFU'] ?? '');
            $rt = (int) ($cf['ringtimer'] ?? 0);
            if ($rt > 0) {
                $payload['ring_timeout'] = $rt;
            }
        } else {
            $this->applyPresenceString($payload, $issues, $ast, 'fwd_always', ['cf', 'CF'], $missing);
            $this->applyPresenceString($payload, $issues, $ast, 'fwd_busy', ['cfb', 'CFB'], $missing);
            $this->applyPresenceString($payload, $issues, $ast, 'fwd_noanswer', ['cfu', 'CFU'], $missing);
        }
        $rec = $this->recordFromAst($ast);
        $payload['record_inbound'] = $rec['in'];
        $payload['record_outbound'] = $rec['out'];
        if ($rec['ondemand_info']) {
            $issues[] = ['severity' => 'info', 'code' => 'recording_ondemand', 'field' => 'record_inbound'];
        }
        $prio = trim((string) ($ast['recording_priority'] ?? ''));
        if ($prio !== '' && $prio !== '10') {
            $issues[] = ['severity' => 'info', 'code' => 'no_equivalent', 'field' => 'recording_priority'];
        }
        $cfr = (int) ($ast['cfringtimer'] ?? 0);
        if ($cfr !== 0) {
            $issues[] = ['severity' => 'info', 'code' => 'no_equivalent', 'field' => 'cfringtimer'];
        }
        if ($this->on((string) ($ast['answermode'] ?? '')) || $this->on((string) ($ast['intercom'] ?? ''))) {
            $issues[] = ['severity' => 'info', 'code' => 'no_equivalent', 'field' => 'answermode'];
        }
        $limit = (int) ($ast['concurrency_limit'] ?? 0);
        if ($limit > 0) {
            $issues[] = ['severity' => 'info', 'code' => 'no_equivalent', 'field' => 'concurrency_limit'];
        }
        if ($missing !== []) {
            $payload['not_in_backup'] = $missing;
        }
    }

    /**
     * @param array<string, mixed> $payload
     * @param list<array<string, mixed>> $issues
     * @param array<string, string> $ast
     * @param list<string> $keys
     * @param list<string> $missing
     */
    private function applyPresenceBool(array &$payload, array &$issues, array $ast, string $field, array $keys, array &$missing): void
    {
        unset($issues);
        if (!$this->astHas($ast, $keys)) {
            $missing[] = $field;

            return;
        }
        $raw = '';
        foreach ($keys as $key) {
            if (array_key_exists($key, $ast)) {
                $raw = (string) $ast[$key];
                break;
            }
        }
        $payload[$field] = $this->on($raw);
    }

    /**
     * @param array<string, mixed> $payload
     * @param list<array<string, mixed>> $issues
     * @param array<string, string> $ast
     * @param list<string> $keys
     * @param list<string> $missing
     */
    private function applyPresenceString(array &$payload, array &$issues, array $ast, string $field, array $keys, array &$missing): void
    {
        unset($issues);
        if (!$this->astHas($ast, $keys)) {
            $missing[] = $field;

            return;
        }
        $raw = '';
        foreach ($keys as $key) {
            if (array_key_exists($key, $ast)) {
                $raw = (string) $ast[$key];
                break;
            }
        }
        $payload[$field] = $raw;
    }

    /**
     * @param array<string, string> $ast
     * @param list<string> $keys
     */
    private function astHas(array $ast, array $keys): bool
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $ast) && trim((string) $ast[$key]) !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, string> $ast
     * @return array{in: string, out: string, ondemand_info: bool}
     */
    private function recordFromAst(array $ast): array
    {
        $in = $this->recordSide(
            (string) ($ast['recording_in_external'] ?? $ast['recording_in'] ?? $ast['recording_inbound'] ?? ''),
            (string) ($ast['recording_in_internal'] ?? ''),
        );
        $out = $this->recordSide(
            (string) ($ast['recording_out_external'] ?? $ast['recording_out'] ?? $ast['recording_outbound'] ?? ''),
            (string) ($ast['recording_out_internal'] ?? ''),
        );
        $ondemand = $this->on((string) ($ast['recording_ondemand'] ?? ''));
        if ($ondemand) {
            if ($in === 'no') {
                $in = 'ondemand';
            }
            if ($out === 'no') {
                $out = 'ondemand';
            }
        }

        return ['in' => $in, 'out' => $out, 'ondemand_info' => $ondemand];
    }

    private function recordSide(string $external, string $internal): string
    {
        $modes = [$this->recordMode($external), $this->recordMode($internal)];
        if (in_array('yes', $modes, true)) {
            return 'yes';
        }
        if (in_array('ondemand', $modes, true)) {
            return 'ondemand';
        }

        return 'no';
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
        if (in_array($v, ['ondemand', 'on demand', 'delayed'], true)) {
            return 'ondemand';
        }

        return 'no';
    }

    /**
     * The old list is "1001-1002-5550100#": numbers joined with a dash, outside numbers marked with a hash.
     * Follow me here rings local extensions only, after the person's own phone.
     *
     * @param array<string, mixed> $fm
     * @param array<string, string> $ast
     * @param array<array-key, true> $numbers
     * @param list<array<string, mixed>> $issues
     * @return array{enabled: bool, strategy: string, list: string}
     */
    private function followMe(array $fm, array $ast, string $number, array $numbers, array &$issues): array
    {
        $keep = [];
        $lost = [];
        foreach (preg_split('/[\s,;-]+/', (string) ($fm['grplist'] ?? '')) ?: [] as $part) {
            if ($part === '' || rtrim($part, '#') === $number) {
                continue;
            }
            if (isset($numbers[$part]) && preg_match('/^[0-9]{3,8}$/', $part) === 1) {
                $keep[$part] = $part;
            } else {
                $lost[$part] = rtrim($part, '#');
            }
        }
        $off = $this->followMeOff($fm, $ast);
        if ($lost !== []) {
            $issues[] = [
                'severity' => $off === true ? 'info' : 'warning',
                'code' => 'follow_me_outside',
                'field' => 'fmfm_list',
                'message_params' => ['numbers' => implode(', ', $lost)],
            ];
        }
        if ($off === null && $keep !== []) {
            $issues[] = ['severity' => 'warning', 'code' => 'follow_me_unknown', 'field' => 'fmfm_enabled'];
        }

        return [
            // A list with only the person's own number rings nobody else, so it is the same as off.
            'enabled' => $off === false && $keep !== [],
            'strategy' => str_starts_with(strtolower(trim((string) ($fm['strategy'] ?? ''))), 'ringall') ? 'ringall' : 'hunt',
            'list' => implode(',', $keep),
        ];
    }

    /**
     * The old flag says "ring the extension directly", so true means follow me is off. Null when the backup does not say.
     *
     * @param array<string, mixed> $fm
     * @param array<string, string> $ast
     */
    private function followMeOff(array $fm, array $ast): ?bool
    {
        if ($fm === []) {
            return true;
        }
        $raw = $fm['ddial'] ?? $ast['followme/ddial'] ?? null;
        if (is_bool($raw)) {
            return $raw;
        }
        $flag = strtolower(trim((string) $raw));
        if (in_array($flag, ['extension', 'checked', 'true', 'yes', '1'], true)) {
            return true;
        }
        if (in_array($flag, ['direct', 'false', 'no', '0'], true) || ($raw !== null && $flag === '')) {
            return false;
        }

        return null;
    }

    private function suggestNumber(string $raw): string
    {
        $digits = preg_replace('/\D+/', '', $raw) ?? '';
        if (strlen($digits) >= 3 && strlen($digits) <= 8) {
            return $digits;
        }
        if ($digits === '') {
            return '1000';
        }
        $padded = $digits . str_repeat('0', max(0, 3 - strlen($digits)));
        if ($padded === $digits) {
            $padded = $digits . '00';
        }
        if (strlen($padded) > 8) {
            $padded = substr($padded, 0, 8);
        }
        if ($padded === $digits) {
            $padded = '1' . $digits;
        }

        return $padded;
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
