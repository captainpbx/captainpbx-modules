<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Map;

final class TrunksMapper
{
    /**
     * @param list<array<string, mixed>> $trunks
     * @param list<array<string, mixed>> $pjsip
     * @param list<array<string, mixed>> $patterns
     * @return list<array{kind: string, natural_key: string, payload: array<string, mixed>, status: string, issues: list<array<string, mixed>>}>
     */
    public function map(array $trunks, array $pjsip, array $patterns): array
    {
        if (count($trunks) === 1 && isset($trunks[0]['trunks']) && is_array($trunks[0]['trunks'])) {
            $bundle = $trunks[0];
            $trunks = array_values(array_filter($bundle['trunks'], 'is_array'));
            if ($patterns === [] && isset($bundle['dialpatterns']) && is_array($bundle['dialpatterns'])) {
                $patterns = array_values(array_filter($bundle['dialpatterns'], 'is_array'));
            }
            $tech = $bundle['techTables']['pjsip'] ?? [];
            if ($pjsip === [] && is_array($tech)) {
                $pjsip = array_values(array_filter($tech, 'is_array'));
            }
        }
        $byTrunk = [];
        foreach ($pjsip as $row) {
            $id = trim((string) ($row['id'] ?? ''));
            $keyword = strtolower(trim((string) ($row['keyword'] ?? '')));
            if ($id === '' || $keyword === '') {
                continue;
            }
            $byTrunk[$id][$keyword] = (string) ($row['data'] ?? '');
        }
        $items = [];
        foreach ($trunks as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = trim((string) ($row['trunkid'] ?? $row['id'] ?? ''));
            if ($id === '') {
                continue;
            }
            $tech = strtolower(trim((string) ($row['tech'] ?? '')));
            $name = trim((string) ($row['name'] ?? ''));
            if ($name === '') {
                $name = 'Line ' . $id;
            }
            $key = 'trunk:' . $id;
            if (!in_array($tech, ['pjsip', 'sip', ''], true)) {
                $items[] = $this->item($key, ['source_id' => $key, 'name' => $name], 'skip', [
                    ['severity' => 'info', 'code' => 'unsupported_trunk', 'field' => 'tech'],
                ]);
                continue;
            }
            if ($this->truthy($row['disabled'] ?? false)) {
                $items[] = $this->item($key, ['source_id' => $key, 'name' => $name], 'skip', [
                    ['severity' => 'info', 'code' => 'disabled_trunk', 'field' => 'enabled'],
                ]);
                continue;
            }
            $channel = trim((string) ($row['channelid'] ?? ''));
            $kw = $byTrunk[$id] ?? $byTrunk[$channel] ?? [];
            $registration = strtolower(trim((string) ($kw['registration'] ?? '')));
            $host = trim((string) ($kw['sip_server'] ?? $kw['host'] ?? ''));
            if ($host === '' && $this->looksLikeHost($channel)) {
                $host = $channel;
            }
            $username = trim((string) ($kw['username'] ?? ''));
            if ($username === '') {
                $username = trim((string) ($kw['auth_username'] ?? ''));
            }
            $secret = (string) ($kw['secret'] ?? '');
            // A blank username means the trunk's own name is the login.
            if ($username === '' && $secret !== '') {
                $username = trim((string) ($kw['trunk_name'] ?? $kw['sv_trunk_name'] ?? $name));
            }
            $auth = strtolower(trim((string) ($kw['authentication'] ?? '')));
            if (!in_array($auth, ['none', 'outbound', 'inbound', 'both'], true)) {
                $auth = ($username !== '' && $secret !== '') ? 'outbound' : 'none';
            }
            $issues = [];
            $status = 'new';
            $receives = $registration === 'receive';
            if ($receives) {
                // The provider registers to us; it signs in with this trunk's username and password.
                $auth = in_array($auth, ['inbound', 'both'], true) ? $auth : 'both';
                $issues[] = ['severity' => 'info', 'code' => 'trunk_receives_registration', 'field' => 'registration'];
            }
            if ($host === '' && !$receives) {
                $status = 'skip';
                $issues[] = ['severity' => 'warning', 'code' => 'trunk_host_missing', 'field' => 'host'];
            } elseif ($auth !== 'none' && ($secret === '' || $username === '')) {
                $status = 'skip';
                $issues[] = ['severity' => 'warning', 'code' => 'trunk_secret_missing', 'field' => 'secret'];
            }
            $port = (int) ($kw['sip_server_port'] ?? $kw['port'] ?? 5060);
            if ($port < 1 || $port > 65535) {
                $port = 5060;
            }
            $transport = strtolower(trim((string) ($kw['transport'] ?? 'udp')));
            if (str_contains($transport, 'tls')) {
                $transport = 'tls';
            } elseif (str_contains($transport, 'tcp')) {
                $transport = 'tcp';
            } else {
                $transport = 'udp';
            }
            $dtmf = strtolower(trim((string) ($kw['dtmfmode'] ?? $kw['dtmf_mode'] ?? 'rfc4733')));
            if ($dtmf === 'auto') {
                $dtmf = 'rfc4733';
                $issues[] = ['severity' => 'info', 'code' => 'dtmf_auto', 'field' => 'dtmf_mode'];
            } elseif (in_array($dtmf, ['rfc2833', 'rfc4733'], true)) {
                $dtmf = 'rfc4733';
            } elseif (!in_array($dtmf, ['inband', 'info'], true)) {
                $dtmf = 'rfc4733';
            }
            $rpid = strtolower(trim((string) ($kw['sendrpid'] ?? '')));
            $codecs = trim(str_replace('&', ',', (string) ($kw['codecs'] ?? $kw['allow'] ?? '')));
            $qualify = array_key_exists('qualify_frequency', $kw) ? (int) $kw['qualify_frequency'] : 60;
            $reg = $receives ? 'receive' : ($registration === 'none' || $auth === 'none' ? 'none' : 'send');
            $match = trim((string) ($kw['match'] ?? ''));
            $matchHosts = $match !== '' ? preg_split('/[\s,]+/', $match) ?: [] : ($host !== '' && $auth === 'none' ? [$host] : []);
            $items[] = $this->item($key, [
                'source_id' => $key,
                'name' => $this->clip($name, 128),
                'host' => $host,
                'port' => $port,
                'transport' => $transport,
                'username' => $username,
                'auth_username' => trim((string) ($kw['auth_username'] ?? '')) !== '' ? trim((string) $kw['auth_username']) : $username,
                'secret' => $secret,
                'from_user' => trim((string) ($kw['from_user'] ?? '')),
                'from_domain' => trim((string) ($kw['from_domain'] ?? '')),
                'contact_user' => trim((string) ($kw['contact_user'] ?? '')),
                'outbound_cid' => trim((string) ($row['outcid'] ?? '')),
                'callerid_as_received' => $this->truthy($row['keepcid'] ?? false),
                'max_channels' => max(0, (int) ($row['maxchans'] ?? $kw['maxchans'] ?? 0)),
                'dial_prefix' => trim((string) ($row['dialoutprefix'] ?? '')),
                'codecs' => $codecs !== '' ? $codecs : 'ulaw,alaw',
                'dtmf_mode' => $dtmf,
                'qualify_frequency' => max(0, $qualify),
                'send_rpid' => in_array($rpid, ['yes', 'both', 'send', '1'], true),
                'send_pai' => in_array($rpid, ['pai', 'both'], true),
                'trust_id_inbound' => $this->truthy($kw['trust_rpid'] ?? false),
                'auth_mode' => $auth,
                'registration' => $reg,
                'match_hosts' => array_values(array_filter(array_map('strval', $matchHosts))),
                'direction' => 'both',
                'enabled' => false,
            ], $status, array_merge($issues, [['severity' => 'info', 'code' => 'trunk_starts_off', 'field' => 'enabled']]));
        }

        return $items;
    }

    private function looksLikeHost(string $value): bool
    {
        return $value !== '' && (str_contains($value, '.') || str_contains($value, ':'));
    }

    private function truthy(mixed $value): bool
    {
        if (is_array($value)) {
            return $value !== [];
        }
        $text = strtolower(trim((string) $value));

        return in_array($text, ['1', 'true', 'yes', 'on'], true);
    }

    private function clip(string $value, int $max): string
    {
        return strlen($value) <= $max ? $value : substr($value, 0, $max);
    }

    /**
     * @param array<string, mixed> $payload
     * @param list<array<string, mixed>> $issues
     * @return array{kind: string, natural_key: string, payload: array<string, mixed>, status: string, issues: list<array<string, mixed>>}
     */
    private function item(string $key, array $payload, string $status, array $issues): array
    {
        return [
            'kind' => 'trunk',
            'natural_key' => $key,
            'payload' => $payload,
            'status' => $status,
            'issues' => $issues,
        ];
    }
}
