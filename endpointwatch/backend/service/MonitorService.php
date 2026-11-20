<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\EndpointWatch\Service;

use CaptainPbx\CaptainCore\Asterisk\AmiClient;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\SystemClock;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Geoip\GeoIpLookup;
use CaptainPbx\CaptainCore\Net\IpHost;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use CaptainPbx\CaptainCore\Telephony\TrunkDirectory;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;

final class MonitorService
{
    public const SAMPLES_TABLE = 'endpointwatch_endpoint_samples';
    public const EVENTS_TABLE = 'endpointwatch_endpoint_events';
    public const REG_HISTORY_TABLE = 'endpointwatch_reg_history';

    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly CurrentTenant $current,
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
        private readonly AmiClient $ami,
        private readonly TrunkDirectory $trunks,
        private readonly GeoIpLookup $geoip,
        private readonly AlertSettingsService $settings,
        private readonly SystemClock $clock,
        private readonly TrunkUsageService $trunkUsage,
        private readonly TrunkHistoryService $trunkHistory,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function snapshot(?TenantContext $ctx = null): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'endpointwatch.read');
        $ctx ??= $this->current->requireTenant();

        $snap = $this->collect($ctx, authorize: false, persist: false, useAmi: false);
        $latest = $this->latestSampleRow($ctx);
        if ($latest !== null) {
            $snap['generated_at'] = (string) ($latest['sampled_at'] ?? $snap['generated_at']);
            $snap['online'] = (int) ($latest['online'] ?? $snap['online'] ?? 0);
            $snap['offline'] = (int) ($latest['offline'] ?? $snap['offline'] ?? 0);
            $snap['flapping'] = (int) ($latest['flapping'] ?? $snap['flapping'] ?? 0);
            $snap['high_rtt'] = (int) ($latest['high_rtt'] ?? $snap['high_rtt'] ?? 0);
            $snap['total'] = (int) ($latest['total'] ?? $snap['total'] ?? 0);
        }
        $snap['cached'] = true;

        return $snap;
    }

    /**
     * @return array<string, mixed>
     */
    public function summary(?TenantContext $ctx = null): array
    {
        $snap = $this->snapshot($ctx);

        $usage = is_array($snap['trunk_usage'] ?? null) ? $snap['trunk_usage'] : [];
        $overall = is_array($usage['overall'] ?? null) ? $usage['overall'] : [];

        return [
            'total' => $snap['total'] ?? 0,
            'online' => $snap['online'] ?? 0,
            'offline' => $snap['offline'] ?? 0,
            'flapping' => $snap['flapping'] ?? 0,
            'high_rtt' => $snap['high_rtt'] ?? 0,
            'generated_at' => $snap['generated_at'] ?? null,
            'geoip' => $snap['geoip'] ?? null,
            'maintenance' => $snap['maintenance'] ?? null,
            'trunks_on_a_call' => (int) ($overall['current'] ?? 0),
            'trunks_in' => (int) ($overall['inbound'] ?? 0),
            'trunks_out' => (int) ($overall['outbound'] ?? 0),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function history(string $range = '24h', ?TenantContext $ctx = null): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'endpointwatch.read');
        $ctx ??= $this->current->requireTenant();
        $hours = match ($range) {
            '7d' => 24 * 7,
            '30d' => 24 * 30,
            default => 24,
        };
        $since = $this->clock->now()->modify(sprintf('-%d hours', $hours))->format('Y-m-d H:i:s');
        $out = [];
        foreach ($this->factory->tenant(self::SAMPLES_TABLE, $ctx)->filter([['sampled_at', '>=', $since]], 'sampled_at', 'ASC') as $row) {
            $out[] = [
                'sampled_at' => (string) ($row['sampled_at'] ?? ''),
                'online' => (int) ($row['online'] ?? 0),
                'offline' => (int) ($row['offline'] ?? 0),
                'flapping' => (int) ($row['flapping'] ?? 0),
                'high_rtt' => (int) ($row['high_rtt'] ?? 0),
                'total' => (int) ($row['total'] ?? 0),
            ];
        }

        return $out;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function extensionEvents(string $extensionId, ?TenantContext $ctx = null): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'endpointwatch.read');
        $ctx ??= $this->current->requireTenant();
        $out = [];
        foreach ($this->factory->tenant(self::EVENTS_TABLE, $ctx)->where(['extension_id' => $extensionId]) as $row) {
            $out[] = [
                'id' => (string) $row['id'],
                'extension_id' => (string) $row['extension_id'],
                'kind' => (string) ($row['kind'] ?? ''),
                'payload' => $this->decodeJson($row['payload_json'] ?? null),
                'occurred_at' => (string) ($row['occurred_at'] ?? ''),
            ];
        }
        usort($out, static fn (array $a, array $b): int => strcmp((string) $b['occurred_at'], (string) $a['occurred_at']));

        return array_slice($out, 0, 100);
    }

    /**
     * Flat registration rows for an extension (newest first).
     *
     * @return list<array<string, mixed>>
     */
    public function regHistory(string $extensionId, ?TenantContext $ctx = null): array
    {
        $detail = $this->regHistoryDetail($extensionId, '30d', $ctx);

        return is_array($detail['events'] ?? null) ? $detail['events'] : [];
    }

    /**
     * Registration history detail (summary + unique IPs with GeoIP + event timeline).
     *
     * @return array<string, mixed>
     */
    public function regHistoryDetail(string $extensionId, string $range = '7d', ?TenantContext $ctx = null): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'endpointwatch.read');
        $ctx ??= $this->current->requireTenant();
        $hours = match ($range) {
            '24h' => 24,
            '30d' => 24 * 30,
            default => 24 * 7,
        };
        $since = $this->clock->now()->modify(sprintf('-%d hours', $hours))->format('Y-m-d H:i:s');
        $geoReady = $this->geoip->ready();

        $events = [];
        $ips = [];
        $dropCount = 0;
        $regCount = 0;
        $lastRegAt = null;
        $lastIp = null;
        $lastUa = null;

        foreach ($this->factory->tenant(self::REG_HISTORY_TABLE, $ctx)->where(['extension_id' => $extensionId]) as $row) {
            $at = (string) ($row['occurred_at'] ?? '');
            if ($at < $since) {
                continue;
            }
            $event = (string) ($row['event'] ?? '');
            $ip = isset($row['ip']) && is_string($row['ip']) && $row['ip'] !== '' ? (string) $row['ip'] : null;
            $ua = isset($row['user_agent']) && is_string($row['user_agent']) && $row['user_agent'] !== ''
                ? (string) $row['user_agent']
                : null;
            $country = isset($row['country']) && is_string($row['country']) && $row['country'] !== ''
                ? (string) $row['country']
                : null;
            $city = isset($row['city']) && is_string($row['city']) && $row['city'] !== ''
                ? (string) $row['city']
                : null;
            $hydrated = $this->hydrateHistoryGeo($ip, $country, $city, $row['asn'] ?? null, $row['org'] ?? null, $geoReady);
            $country = $hydrated['country'];
            $city = $hydrated['city'];
            $asn = $hydrated['asn'];
            $org = $hydrated['org'];
            $public = $hydrated['public'];

            if ($event === 'dereg') {
                ++$dropCount;
            }
            if ($event === 'reg') {
                ++$regCount;
                if ($lastRegAt === null || $at > $lastRegAt) {
                    $lastRegAt = $at;
                    $lastIp = $ip;
                    $lastUa = $ua;
                }
            }
            if ($ip !== null) {
                $ips[$ip] = true;
            }

            $events[] = [
                'id' => (string) $row['id'],
                'extension_id' => $extensionId,
                'type' => $event,
                'event' => $event,
                'device_ip' => $ip,
                'network_ip' => $ip,
                'ip' => $ip,
                'user_agent' => $ua,
                'country' => $country,
                'city' => $city,
                'asn' => $asn,
                'org' => $org,
                'public' => $public,
                'occurred_at' => $at,
                'ts' => $at,
            ];
        }

        usort($events, static fn (array $a, array $b): int => strcmp((string) $b['occurred_at'], (string) $a['occurred_at']));
        $events = array_slice($events, 0, 200);

        // Live contact count from current devices for this extension.
        $activeInstances = 0;
        $currentStatus = 'offline';
        foreach ($this->factory->tenant('devices_devices', $ctx)->where(['extension_id' => $extensionId]) as $device) {
            if ((int) ($device['registered'] ?? 0) === 1) {
                ++$activeInstances;
                $currentStatus = 'online';
            }
        }

        if ($currentStatus === 'online' && $events !== []) {
            $events = $this->overlayLiveHistoryGeo($ctx, $extensionId, $events, $ips, $geoReady);
            $lastIp = $events[0]['ip'] ?? $lastIp;
        }

        $ipDetails = $this->buildUniqueIpDetails(array_keys($ips), $geoReady);

        return [
            'id' => $extensionId,
            'range' => in_array($range, ['24h', '7d', '30d'], true) ? $range : '7d',
            'summary' => [
                'last_reg_at' => $lastRegAt,
                'last_device_ip' => $lastIp,
                'last_network_ip' => $lastIp,
                'last_user_agent' => $lastUa,
                'current_status' => $currentStatus,
                'active_instances' => $activeInstances,
                'instances_in_range' => $activeInstances,
                'reg_count' => $regCount,
                'drop_count' => $dropCount,
                'event_count' => count($events),
                'unique_ips' => array_keys($ips),
                'unique_ip_details' => $ipDetails,
                'retention_days' => 30,
            ],
            'events' => $events,
            'geoip' => [
                'ready' => $geoReady,
            ],
        ];
    }

    /**
     * @param list<string> $ips
     * @return list<array<string, mixed>>
     */
    private function buildUniqueIpDetails(array $ips, bool $geoReady): array
    {
        sort($ips);
        $out = [];
        foreach ($ips as $ip) {
            $ip = trim($ip);
            if ($ip === '') {
                continue;
            }
            $public = $this->isPublicIpAddress($ip);
            $geo = null;
            if ($geoReady && $public) {
                $looked = $this->geoip->lookup($ip);
                if (is_array($looked)) {
                    $geo = [
                        'country' => $looked['country'] ?? null,
                        'city' => $looked['city'] ?? null,
                        'asn' => $looked['asn'] ?? null,
                        'org' => $looked['org'] ?? null,
                    ];
                }
            }
            $out[] = [
                'ip' => $ip,
                'roles' => ['network'],
                'public' => $public,
                'geo' => $geo,
            ];
        }

        return $out;
    }

    private function isPublicIpAddress(string $ip): bool
    {
        return IpHost::isPublic($ip);
    }

    /**
     * Summaries for the endpoints table History column (last 7 days).
     *
     * @return array<string, array<string, mixed>>
     */
    private function regHistorySummaries7d(TenantContext $ctx): array
    {
        $since = $this->clock->now()->modify('-7 days')->format('Y-m-d H:i:s');
        /** @var array<string, array<string, mixed>> $byExt */
        $byExt = [];
        foreach ($this->factory->tenant(self::REG_HISTORY_TABLE, $ctx)->all() as $row) {
            $at = (string) ($row['occurred_at'] ?? '');
            if ($at < $since) {
                continue;
            }
            $eid = (string) ($row['extension_id'] ?? '');
            if ($eid === '') {
                continue;
            }
            if (!isset($byExt[$eid])) {
                $byExt[$eid] = [
                    'last_reg_at' => null,
                    'last_device_ip' => null,
                    'last_network_ip' => null,
                    'drops_7d' => 0,
                    'events_7d' => 0,
                    'active_instances' => 0,
                    'instances_7d' => 0,
                ];
            }
            ++$byExt[$eid]['events_7d'];
            $event = (string) ($row['event'] ?? '');
            if ($event === 'dereg') {
                ++$byExt[$eid]['drops_7d'];
            }
            if ($event === 'reg') {
                $prev = $byExt[$eid]['last_reg_at'];
                if ($prev === null || $at > (string) $prev) {
                    $byExt[$eid]['last_reg_at'] = $at;
                    $ip = isset($row['ip']) ? (string) $row['ip'] : null;
                    $byExt[$eid]['last_device_ip'] = $ip;
                    $byExt[$eid]['last_network_ip'] = $ip;
                }
            }
        }

        return $byExt;
    }

    /**
     * Build tenant-scoped monitor snapshot. Only endpoints/trunks for $ctx.
     *
     * @return array<string, mixed>
     */
    public function collect(?TenantContext $ctx = null, bool $authorize = true, bool $persist = true, bool $useAmi = true): array
    {
        if ($authorize) {
            $this->authorizer->authorize($this->session->requireIdentity(), 'endpointwatch.read');
        }
        $ctx ??= $this->current->requireTenant();
        $settings = $this->settings->getForTenant($ctx);
        $geoReady = $this->geoip->ready();
        $regSummaries = $this->regHistorySummaries7d($ctx);
        $lastHistory = $this->lastHistoryRowByExtension($ctx);
        $lastBoard = $useAmi ? [] : $this->lastBoardByExtension($ctx);

        $live = $useAmi ? $this->ami->registrations() : [];
        $contacts = $useAmi ? $this->ami->endpointContacts() : [];
        $flapWindow = max(1, (int) ($settings['flap_window_minutes'] ?? 30));
        $flapThreshold = max(2, (int) ($settings['flap_threshold'] ?? 8));
        $prevStatus = $this->lastEndpointStatusMap($ctx);

        $extensions = [];
        foreach ($this->factory->tenant('extensions_extensions', $ctx)->all() as $row) {
            $extensions[(string) $row['id']] = $row;
        }

        /** @var array<string, list<array<string, mixed>>> $devicesByExt */
        $devicesByExt = [];
        foreach ($this->factory->tenant('devices_devices', $ctx)->all() as $device) {
            $extId = (string) ($device['extension_id'] ?? '');
            if ($extId === '') {
                continue;
            }
            $devicesByExt[$extId][] = $device;
        }

        $endpoints = [];
        $online = 0;
        $offline = 0;
        $flapping = 0;
        $highRtt = 0;
        $rttWarn = (int) ($settings['rtt_warn_ms'] ?? 500);
        $rttCrit = (int) ($settings['rtt_critical_ms'] ?? 700);
        $now = $this->clock->now()->format('Y-m-d H:i:s');
        $statusSnapshot = [];

        // One monitor row per extension; SIP devices nest under instances.
        foreach ($extensions as $extId => $ext) {
            $devices = $devicesByExt[$extId] ?? [];
            $registered = false;
            $contactItems = [];
            $deviceIps = [];
            $networkIps = [];
            $userAgents = [];
            $rttMs = null;
            $maxContacts = 0;
            $primaryDeviceId = '';
            $primaryEndpointId = '';
            $pickedRegisteredDevice = false;
            $labels = [];
            $types = [];
            /** @var list<array<string, mixed>> $instances */
            $instances = [];

            foreach ($devices as $device) {
                $endpointId = trim((string) ($device['endpoint_id'] ?? ''));
                $registeredDb = (int) ($device['registered'] ?? 0) === 1;
                $registeredAmi = $endpointId !== '' && ($live[$endpointId] ?? false);
                $deviceRegistered = $registeredAmi || ($live === [] && $registeredDb);
                if ($deviceRegistered) {
                    $registered = true;
                }
                $label = trim((string) ($device['label'] ?? ''));
                if ($label !== '') {
                    $labels[] = $label;
                }
                $type = trim((string) ($device['type'] ?? ''));
                if ($type !== '') {
                    $types[] = $type;
                }
                if ($primaryDeviceId === '') {
                    $primaryDeviceId = (string) ($device['id'] ?? '');
                    $primaryEndpointId = $endpointId;
                }
                if ($deviceRegistered && !$pickedRegisteredDevice) {
                    $primaryDeviceId = (string) ($device['id'] ?? '');
                    $primaryEndpointId = $endpointId;
                    $pickedRegisteredDevice = true;
                }

                $deviceMax = 0;
                $deviceContacts = [];
                $instDeviceIp = null;
                $instNetworkIp = null;
                $instUa = null;
                $instRtt = null;
                if ($endpointId !== '' && isset($contacts[$endpointId]) && is_array($contacts[$endpointId])) {
                    $c = $contacts[$endpointId];
                    $deviceContacts = isset($c['items']) && is_array($c['items']) ? array_values($c['items']) : [];
                    foreach (isset($c['device_ips']) && is_array($c['device_ips']) ? $c['device_ips'] : [] as $ip) {
                        $ip = (string) $ip;
                        if ($ip !== '' && !in_array($ip, $deviceIps, true)) {
                            $deviceIps[] = $ip;
                        }
                    }
                    foreach (isset($c['network_ips']) && is_array($c['network_ips']) ? $c['network_ips'] : [] as $ip) {
                        $ip = (string) $ip;
                        if ($ip !== '' && !in_array($ip, $networkIps, true)) {
                            $networkIps[] = $ip;
                        }
                    }
                    foreach (isset($c['user_agents']) && is_array($c['user_agents']) ? $c['user_agents'] : [] as $ua) {
                        $ua = (string) $ua;
                        if ($ua !== '' && !in_array($ua, $userAgents, true)) {
                            $userAgents[] = $ua;
                        }
                    }
                    $instDeviceIp = isset($c['device_ip']) ? (string) $c['device_ip'] : null;
                    $instNetworkIp = isset($c['network_ip']) ? (string) $c['network_ip'] : null;
                    $instUa = isset($c['user_agent']) ? (string) $c['user_agent'] : null;
                    $instRtt = isset($c['rtt_ms']) && is_numeric($c['rtt_ms']) ? (int) $c['rtt_ms'] : null;
                    $deviceMax = isset($c['max_contacts']) && is_numeric($c['max_contacts']) ? (int) $c['max_contacts'] : 0;
                    if ($deviceContacts === [] && ($instDeviceIp !== null || $instNetworkIp !== null || $instUa !== null || $deviceRegistered)) {
                        $deviceContacts = [[
                            'device_ip' => $instDeviceIp,
                            'network_ip' => $instNetworkIp ?? $instDeviceIp,
                            'rtt_ms' => $instRtt,
                            'user_agent' => $instUa,
                        ]];
                    }
                    if ($instDeviceIp !== null && $instDeviceIp !== '' && !in_array($instDeviceIp, $deviceIps, true)) {
                        $deviceIps[] = $instDeviceIp;
                    }
                    if ($instNetworkIp !== null && $instNetworkIp !== '' && !in_array($instNetworkIp, $networkIps, true)) {
                        $networkIps[] = $instNetworkIp;
                    }
                    if ($instUa !== null && $instUa !== '' && !in_array($instUa, $userAgents, true)) {
                        $userAgents[] = $instUa;
                    }
                    if ($instRtt !== null && ($rttMs === null || $instRtt > $rttMs)) {
                        $rttMs = $instRtt;
                    }
                } elseif ($deviceRegistered) {
                    // Registered in AMI/DB but no contact detail yet - still one logical contact.
                    $deviceContacts = [[
                        'device_ip' => null,
                        'network_ip' => null,
                        'rtt_ms' => null,
                        'user_agent' => null,
                    ]];
                    $deviceMax = 1;
                }
                $maxContacts += max(0, $deviceMax);

                $instanceContacts = [];
                foreach ($deviceContacts as $ci) {
                    if (!is_array($ci)) {
                        continue;
                    }
                    if ($label !== '') {
                        $ci['device_label'] = $label;
                    }
                    if ($endpointId !== '') {
                        $ci['endpoint'] = $endpointId;
                    }
                    $ciDeviceIp = isset($ci['device_ip']) ? (string) $ci['device_ip'] : null;
                    $ciNetworkIp = isset($ci['network_ip']) ? (string) $ci['network_ip'] : null;
                    $ciRtt = isset($ci['rtt_ms']) && is_numeric($ci['rtt_ms']) ? (int) $ci['rtt_ms'] : null;
                    $ciDegraded = $ciRtt !== null && $ciRtt >= $rttWarn;
                    $ciLevel = null;
                    if ($ciRtt !== null && $ciRtt >= $rttCrit) {
                        $ciLevel = 'critical';
                    } elseif ($ciDegraded) {
                        $ciLevel = 'warn';
                    }
                    $ciGeo = $this->resolveGeo(
                        $geoReady,
                        $ciDeviceIp !== null && $ciDeviceIp !== '' ? [$ciDeviceIp] : [],
                        $ciNetworkIp !== null && $ciNetworkIp !== '' ? [$ciNetworkIp] : [],
                        $ciDeviceIp,
                        $ciNetworkIp,
                    );
                    $enriched = $ci + [
                        'degraded' => $ciDegraded,
                        'degrade_level' => $ciLevel,
                        'geo' => $ciGeo,
                    ];
                    $instanceContacts[] = $enriched;
                    $contactItems[] = $enriched;
                }

                if ($instDeviceIp === null && $instanceContacts !== []) {
                    $first = $instanceContacts[0];
                    $instDeviceIp = isset($first['device_ip']) ? (string) $first['device_ip'] : null;
                    $instNetworkIp = isset($first['network_ip']) ? (string) $first['network_ip'] : $instDeviceIp;
                    $instUa = isset($first['user_agent']) ? (string) $first['user_agent'] : null;
                    $instRtt = isset($first['rtt_ms']) && is_numeric($first['rtt_ms']) ? (int) $first['rtt_ms'] : null;
                }

                $instGeo = $this->resolveGeo(
                    $geoReady,
                    $instDeviceIp !== null && $instDeviceIp !== '' ? [$instDeviceIp] : [],
                    $instNetworkIp !== null && $instNetworkIp !== '' ? [$instNetworkIp] : [],
                    $instDeviceIp,
                    $instNetworkIp,
                );
                $instHighRtt = $instRtt !== null && $instRtt >= $rttWarn;
                $instDegrade = null;
                if ($instRtt !== null && $instRtt >= $rttCrit) {
                    $instDegrade = 'critical';
                } elseif ($instHighRtt) {
                    $instDegrade = 'warn';
                }

                $instances[] = [
                    'device_id' => (string) ($device['id'] ?? ''),
                    'label' => $label,
                    'type' => $type,
                    'endpoint' => $endpointId,
                    'status' => $deviceRegistered ? 'online' : 'offline',
                    'registered' => $deviceRegistered,
                    'rtt_ms' => $instRtt,
                    'high_rtt' => $instHighRtt,
                    'degraded' => $instHighRtt,
                    'degrade_level' => $instDegrade,
                    'device_ip' => $instDeviceIp,
                    'network_ip' => $instNetworkIp ?? $instDeviceIp,
                    'user_agent' => $instUa,
                    'geo' => $instGeo,
                    'contacts' => count($instanceContacts),
                    'max_contacts' => $deviceMax > 0 ? $deviceMax : null,
                    'contact_items' => $instanceContacts,
                ];
            }

            $status = $registered ? 'online' : 'offline';
            if (!$useAmi && isset($prevStatus[$extId]) && is_string($prevStatus[$extId]) && $prevStatus[$extId] !== '') {
                $status = $prevStatus[$extId];
                $registered = $status === 'online';
            }
            if ($registered) {
                ++$online;
            } else {
                ++$offline;
            }

            $contactCount = count($contactItems);
            $deviceIp = $deviceIps[0] ?? null;
            $networkIp = $networkIps[0] ?? $deviceIp;
            $userAgent = $userAgents[0] ?? null;
            $isHighRtt = $rttMs !== null && $rttMs >= $rttWarn;
            if ($isHighRtt) {
                ++$highRtt;
            }
            $degradeLevel = null;
            if ($rttMs !== null && $rttMs >= $rttCrit) {
                $degradeLevel = 'critical';
            } elseif ($isHighRtt) {
                $degradeLevel = 'warn';
            }

            $geo = $this->resolveGeo($geoReady, $deviceIps, $networkIps, $deviceIp, $networkIp);
            $historyIp = $this->historyDisplayIp($deviceIps, $networkIps, $deviceIp, $networkIp, $geo);
            $lastHist = $lastHistory[$extId] ?? null;
            if (($historyIp === null || $historyIp === '') && is_array($lastHist)) {
                $historyIp = isset($lastHist['ip']) && is_string($lastHist['ip']) && $lastHist['ip'] !== ''
                    ? (string) $lastHist['ip']
                    : $historyIp;
            }
            if ($this->blank($deviceIp) && $historyIp !== null && $historyIp !== '') {
                $deviceIp = $historyIp;
                $networkIp = $networkIp ?? $historyIp;
                if ($deviceIps === []) {
                    $deviceIps[] = $historyIp;
                }
                if ($networkIps === []) {
                    $networkIps[] = $historyIp;
                }
            }
            if ($geo === null && $historyIp !== null && $historyIp !== '') {
                $geo = $this->resolveGeo($geoReady, [$historyIp], [], $historyIp, null)
                    ?? $this->geoFromHistoryRow(is_array($lastHist) ? $lastHist : null, $geoReady);
            }

            $prev = $prevStatus[$extId] ?? null;
            if ($persist) {
                $this->persistRegHistory(
                    $ctx,
                    $extId,
                    $primaryEndpointId,
                    $registered,
                    $status,
                    $prev,
                    $historyIp,
                    $userAgent,
                    $geo,
                    is_array($lastHist) ? $lastHist : null,
                    $now,
                    $lastHistory,
                );
            }

            $flapCount = $useAmi ? $this->countRecentFlaps($ctx, $extId, $flapWindow) : 0;
            $isFlapping = $useAmi && $flapCount >= $flapThreshold;
            if ($isFlapping) {
                ++$flapping;
            }
            $statusSnapshot[$extId] = $status;

            $rh = $regSummaries[$extId] ?? [
                'last_reg_at' => null,
                'last_device_ip' => null,
                'last_network_ip' => null,
                'drops_7d' => 0,
                'events_7d' => 0,
                'active_instances' => 0,
                'instances_7d' => 0,
            ];
            $rh['active_instances'] = $registered ? max(0, $contactCount) : 0;
            if ((int) ($rh['instances_7d'] ?? 0) < (int) $rh['active_instances']) {
                $rh['instances_7d'] = (int) $rh['active_instances'];
            }
            if ($registered && $historyIp !== null && $historyIp !== '') {
                $rh['last_device_ip'] = $historyIp;
                $rh['last_network_ip'] = $historyIp;
            }

            $deviceCount = count($devices);
            $labelSummary = match (true) {
                $labels === [] => '',
                count($labels) === 1 => $labels[0],
                default => $deviceCount . ' devices',
            };

            // Always one row per extension - including offline / no devices.
            $row = [
                'id' => $extId,
                'device_id' => $primaryDeviceId,
                'extension_id' => $extId,
                'number' => (string) ($ext['number'] ?? ''),
                'display_name' => (string) ($ext['display_name'] ?? ''),
                'endpoint' => $primaryEndpointId,
                'label' => $labelSummary,
                'type' => $types[0] ?? '',
                'device_count' => $deviceCount,
                'status' => $status,
                'registered' => $registered,
                'rtt_ms' => $rttMs,
                'high_rtt' => $isHighRtt,
                'degraded' => $isHighRtt,
                'degrade_level' => $degradeLevel,
                'flapping' => $isFlapping,
                'flap_count' => $flapCount,
                'device_ip' => $deviceIp,
                'network_ip' => $networkIp,
                'device_ips' => $deviceIps,
                'network_ips' => $networkIps,
                'user_agents' => $userAgents,
                'contacts' => $contactCount,
                'max_contacts' => $maxContacts > 0 ? $maxContacts : null,
                'contact_items' => $contactItems,
                'instances' => $instances,
                'user_agent' => $userAgent,
                'geo' => $geo,
                'reg_history' => $rh,
            ];
            if (!$useAmi) {
                $cached = $lastBoard[$extId] ?? null;
                $row = $this->overlayCachedEndpoint(
                    $row,
                    is_array($cached) ? $cached : null,
                    is_array($lastHist) ? $lastHist : null,
                    $geoReady,
                    $rttWarn,
                    $rttCrit,
                );
            }
            $endpoints[] = $row;
        }

        usort(
            $endpoints,
            static fn (array $a, array $b): int => strnatcmp((string) ($a['number'] ?? ''), (string) ($b['number'] ?? '')),
        );

        $trunkLive = $useAmi ? $this->trunkUsage->liveForTenant($ctx) : $this->trunkHistory->lastLive($ctx);
        $usageById = [];
        foreach ($trunkLive['trunks'] as $row) {
            $usageById[(string) $row['id']] = $row;
        }
        $catalog = $this->trunks->listForTenant($ctx);
        $outboundRegs = $useAmi ? $this->ami->outboundRegistrations() : null;
        $lastRegs = $this->trunkHistory->lastRegByTrunk($ctx);
        if ($useAmi && $persist && $outboundRegs !== null) {
            $lastRegs = $this->trunkHistory->recordRegistrationChanges($ctx, $catalog, $outboundRegs);
        }
        $trunkItems = [];
        foreach ($catalog as $trunk) {
            $tid = (string) ($trunk['id'] ?? '');
            $endpoint = (string) ($trunk['endpoint'] ?? '');
            $regObject = (string) ($trunk['registration'] ?? '');
            $sendsRegister = !empty($trunk['sends_register']);
            $enabled = !empty($trunk['enabled']);
            $regStatus = null;
            $regUpdatedAt = null;
            $lastReg = $lastRegs[$tid] ?? null;
            if (is_array($lastReg)) {
                $regStatus = (string) ($lastReg['status'] ?? '') ?: null;
                $regUpdatedAt = (string) ($lastReg['occurred_at'] ?? '') ?: null;
            }
            if ($sendsRegister && $outboundRegs !== null) {
                $liveReg = $outboundRegs[$regObject] ?? ['status' => 'unregistered'];
                $regStatus = $this->trunkHistory->normalizeRegStatus((string) ($liveReg['status'] ?? ''));
            }
            $registered = $endpoint !== '' && ($live[$endpoint] ?? false);
            if (!$enabled) {
                $status = 'offline';
            } elseif ($sendsRegister) {
                $status = ($regStatus === 'registered' || $regStatus === 'trying') ? 'online' : 'offline';
            } else {
                $status = $live === [] ? 'online' : ($registered ? 'online' : 'offline');
            }
            $rttMs = null;
            $degradeLevel = '';
            if ($endpoint !== '' && isset($contacts[$endpoint]) && is_array($contacts[$endpoint])) {
                $rttMs = isset($contacts[$endpoint]['rtt_ms']) ? (int) $contacts[$endpoint]['rtt_ms'] : null;
            }
            $degraded = $rttMs !== null && $rttMs >= $rttWarn;
            if ($rttMs !== null && $rttMs >= $rttCrit) {
                $degradeLevel = 'critical';
            } elseif ($degraded) {
                $degradeLevel = 'warn';
            }
            $usage = $usageById[$tid] ?? [];
            $trunkItems[] = [
                'id' => $tid,
                'name' => (string) ($trunk['name'] ?? ''),
                'endpoint' => $endpoint,
                'direction' => (string) ($trunk['direction'] ?? ''),
                'enabled' => $enabled,
                'sends_register' => $sendsRegister,
                'status' => $status,
                'reg_status' => $sendsRegister ? $regStatus : null,
                'reg_updated_at' => $sendsRegister ? $regUpdatedAt : null,
                'degraded' => $degraded,
                'degrade_level' => $degradeLevel,
                'rtt_ms' => $rttMs,
                'calls' => (int) ($usage['current'] ?? 0),
                'inbound' => (int) ($usage['inbound'] ?? 0),
                'outbound' => (int) ($usage['outbound'] ?? 0),
                'max_channels' => (int) ($usage['max_channels'] ?? $trunk['max_channels'] ?? 0),
                'utilization' => $usage['utilization'] ?? null,
                'flapping' => false,
                'flap_count' => 0,
            ];
        }

        $total = count($endpoints);
        $snap = [
            'generated_at' => $now,
            'total' => $total,
            'online' => $online,
            'offline' => $offline,
            'flapping' => $flapping,
            'high_rtt' => $highRtt,
            'endpoints' => $endpoints,
            'trunks' => [
                'total' => count($trunkItems),
                'items' => $trunkItems,
                'overall' => $trunkLive['overall'],
            ],
            'trunk_usage' => $trunkLive,
            'geoip' => [
                'ready' => $geoReady,
            ],
            'maintenance' => AlertEngine::getMaintenanceStatus($settings),
        ];

        if ($persist) {
            $this->factory->tenant(self::SAMPLES_TABLE, $ctx)->insert([
                'sampled_at' => $now,
                'online' => $online,
                'offline' => $offline,
                'flapping' => $flapping,
                'high_rtt' => $highRtt,
                'total' => $total,
                'payload_json' => json_encode([
                    'status' => $statusSnapshot,
                    'board' => $this->compactBoard($endpoints),
                ], JSON_THROW_ON_ERROR),
            ]);
            $this->pruneSamples($ctx);
            $this->trunkHistory->persistSample($ctx, $trunkLive);
        }

        return $snap;
    }

    /** @return array<string, mixed>|null */
    private function latestSampleRow(TenantContext $ctx): ?array
    {
        $rows = $this->factory->tenant(self::SAMPLES_TABLE, $ctx)->filter([], 'sampled_at', 'DESC', 1);

        return $rows[0] ?? null;
    }

    /** @return array<string, string> */
    private function lastEndpointStatusMap(TenantContext $ctx): array
    {
        $latest = $this->latestSampleRow($ctx);
        if ($latest === null) {
            return [];
        }
        $payload = $this->decodeJson($latest['payload_json'] ?? null);
        if (!is_array($payload) || !isset($payload['status']) || !is_array($payload['status'])) {
            return [];
        }
        $out = [];
        foreach ($payload['status'] as $k => $v) {
            if (is_string($k) && is_string($v)) {
                $out[$k] = $v;
            }
        }

        return $out;
    }

    /**
     * Last collect's RTT / IP / geo so GET snapshot (no AMI) can fill the board.
     *
     * @return array<string, array<string, mixed>>
     */
    private function lastBoardByExtension(TenantContext $ctx): array
    {
        $latest = $this->latestSampleRow($ctx);
        if ($latest === null) {
            return [];
        }
        $payload = $this->decodeJson($latest['payload_json'] ?? null);
        if (!is_array($payload) || !isset($payload['board']) || !is_array($payload['board'])) {
            return [];
        }
        $out = [];
        foreach ($payload['board'] as $k => $v) {
            if (is_string($k) && is_array($v)) {
                $out[$k] = $v;
            }
        }

        return $out;
    }

    /**
     * @param list<array<string, mixed>> $endpoints
     * @return array<string, array<string, mixed>>
     */
    private function compactBoard(array $endpoints): array
    {
        $out = [];
        foreach ($endpoints as $ep) {
            $id = (string) ($ep['id'] ?? '');
            if ($id === '') {
                continue;
            }
            $out[$id] = [
                'rtt_ms' => $ep['rtt_ms'] ?? null,
                'high_rtt' => $ep['high_rtt'] ?? false,
                'degraded' => $ep['degraded'] ?? false,
                'degrade_level' => $ep['degrade_level'] ?? null,
                'device_ip' => $ep['device_ip'] ?? null,
                'network_ip' => $ep['network_ip'] ?? null,
                'device_ips' => $ep['device_ips'] ?? [],
                'network_ips' => $ep['network_ips'] ?? [],
                'user_agent' => $ep['user_agent'] ?? null,
                'user_agents' => $ep['user_agents'] ?? [],
                'geo' => $ep['geo'] ?? null,
                'contacts' => $ep['contacts'] ?? 0,
                'max_contacts' => $ep['max_contacts'] ?? null,
                'contact_items' => $ep['contact_items'] ?? [],
                'instances' => $ep['instances'] ?? [],
            ];
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed>|null $cached
     * @param array<string, mixed>|null $lastHist
     * @return array<string, mixed>
     */
    private function overlayCachedEndpoint(
        array $row,
        ?array $cached,
        ?array $lastHist,
        bool $geoReady,
        int $rttWarn,
        int $rttCrit,
    ): array {
        if (is_array($cached)) {
            if (!isset($row['rtt_ms']) || !is_numeric($row['rtt_ms'])) {
                if (isset($cached['rtt_ms']) && is_numeric($cached['rtt_ms'])) {
                    $row['rtt_ms'] = (int) $cached['rtt_ms'];
                }
            }
            if ($this->blank(isset($row['device_ip']) ? (string) $row['device_ip'] : null)) {
                if (isset($cached['device_ip'])) {
                    $row['device_ip'] = $cached['device_ip'];
                }
                if (isset($cached['network_ip'])) {
                    $row['network_ip'] = $cached['network_ip'];
                }
                if (isset($cached['device_ips']) && is_array($cached['device_ips'])) {
                    $row['device_ips'] = $cached['device_ips'];
                }
                if (isset($cached['network_ips']) && is_array($cached['network_ips'])) {
                    $row['network_ips'] = $cached['network_ips'];
                }
            }
            if ($this->blank(isset($row['user_agent']) ? (string) $row['user_agent'] : null) && isset($cached['user_agent'])) {
                $row['user_agent'] = $cached['user_agent'];
            }
            if ((!isset($row['contact_items']) || $row['contact_items'] === []) && isset($cached['contact_items'])) {
                $row['contact_items'] = $cached['contact_items'];
            }
            if (($row['max_contacts'] ?? null) === null && array_key_exists('max_contacts', $cached)) {
                $row['max_contacts'] = $cached['max_contacts'];
            }
            if ((int) ($row['contacts'] ?? 0) === 0 && isset($cached['contacts']) && is_numeric($cached['contacts'])) {
                $row['contacts'] = (int) $cached['contacts'];
            }
            if (isset($cached['instances']) && is_array($cached['instances'])) {
                $row['instances'] = $this->overlayInstances(
                    is_array($row['instances'] ?? null) ? $row['instances'] : [],
                    $cached['instances'],
                );
            }
        }

        $histIp = is_array($lastHist) && isset($lastHist['ip']) && is_string($lastHist['ip']) && $lastHist['ip'] !== ''
            ? (string) $lastHist['ip']
            : null;
        if ($this->blank(isset($row['device_ip']) ? (string) $row['device_ip'] : null) && $histIp !== null) {
            $row['device_ip'] = $histIp;
            $row['network_ip'] = $histIp;
            $row['device_ips'] = [$histIp];
            $row['network_ips'] = [$histIp];
        }
        if ($this->blank(isset($row['user_agent']) ? (string) $row['user_agent'] : null)
            && is_array($lastHist)
            && isset($lastHist['user_agent'])
            && is_string($lastHist['user_agent'])
            && $lastHist['user_agent'] !== '') {
            $row['user_agent'] = $lastHist['user_agent'];
        }

        $deviceIp = isset($row['device_ip']) ? (string) $row['device_ip'] : null;
        $networkIp = isset($row['network_ip']) ? (string) $row['network_ip'] : null;
        $deviceIps = isset($row['device_ips']) && is_array($row['device_ips']) ? $row['device_ips'] : [];
        $networkIps = isset($row['network_ips']) && is_array($row['network_ips']) ? $row['network_ips'] : [];
        $looked = $this->resolveGeo(
            $geoReady,
            array_map('strval', $deviceIps),
            array_map('strval', $networkIps),
            $this->blank($deviceIp) ? null : $deviceIp,
            $this->blank($networkIp) ? null : $networkIp,
        );
        if ($looked !== null) {
            $row['geo'] = $looked;
        } elseif (!isset($row['geo']) || !is_array($row['geo'])) {
            if (is_array($cached) && isset($cached['geo']) && is_array($cached['geo'])) {
                $row['geo'] = $cached['geo'];
            } else {
                $fromHist = $this->geoFromHistoryRow($lastHist, $geoReady);
                if ($fromHist !== null) {
                    $row['geo'] = $fromHist;
                }
            }
        }

        $rttMs = isset($row['rtt_ms']) && is_numeric($row['rtt_ms']) ? (int) $row['rtt_ms'] : null;
        $isHighRtt = $rttMs !== null && $rttMs >= $rttWarn;
        $row['high_rtt'] = $isHighRtt;
        $row['degraded'] = $isHighRtt;
        $row['degrade_level'] = null;
        if ($rttMs !== null && $rttMs >= $rttCrit) {
            $row['degrade_level'] = 'critical';
        } elseif ($isHighRtt) {
            $row['degrade_level'] = 'warn';
        }

        $row['instances'] = $this->fillInstanceHoles(
            is_array($row['instances'] ?? null) ? $row['instances'] : [],
            $row,
        );
        if ($this->blank(isset($row['device_ip']) ? (string) $row['device_ip'] : null)
            && isset($row['reg_history'])
            && is_array($row['reg_history'])) {
            $rh = $row['reg_history'];
            if ($histIp !== null) {
                $rh['last_device_ip'] = $histIp;
                $rh['last_network_ip'] = $histIp;
                $row['reg_history'] = $rh;
            }
        }

        return $row;
    }

    /**
     * @param list<array<string, mixed>> $current
     * @param list<array<string, mixed>> $cached
     * @return list<array<string, mixed>>
     */
    private function overlayInstances(array $current, array $cached): array
    {
        $byId = [];
        foreach ($cached as $inst) {
            if (!is_array($inst)) {
                continue;
            }
            $id = (string) ($inst['device_id'] ?? '');
            if ($id !== '') {
                $byId[$id] = $inst;
            }
        }
        $out = [];
        foreach ($current as $inst) {
            if (!is_array($inst)) {
                continue;
            }
            $id = (string) ($inst['device_id'] ?? '');
            $hit = $id !== '' && isset($byId[$id]) ? $byId[$id] : null;
            if (is_array($hit)) {
                if ($this->blank(isset($inst['device_ip']) ? (string) $inst['device_ip'] : null)) {
                    foreach (['device_ip', 'network_ip', 'user_agent', 'geo', 'contact_items'] as $key) {
                        if (array_key_exists($key, $hit)) {
                            $inst[$key] = $hit[$key];
                        }
                    }
                }
                if ((!isset($inst['rtt_ms']) || !is_numeric($inst['rtt_ms'])) && isset($hit['rtt_ms']) && is_numeric($hit['rtt_ms'])) {
                    $inst['rtt_ms'] = (int) $hit['rtt_ms'];
                }
            }
            $out[] = $inst;
        }

        return $out !== [] ? $out : $cached;
    }

    /**
     * @param list<array<string, mixed>> $instances
     * @param array<string, mixed> $row
     * @return list<array<string, mixed>>
     */
    private function fillInstanceHoles(array $instances, array $row): array
    {
        $out = [];
        foreach ($instances as $inst) {
            if (!is_array($inst)) {
                continue;
            }
            if ($this->blank(isset($inst['device_ip']) ? (string) $inst['device_ip'] : null) && !$this->blank(isset($row['device_ip']) ? (string) $row['device_ip'] : null)) {
                $inst['device_ip'] = $row['device_ip'];
                $inst['network_ip'] = $row['network_ip'] ?? $row['device_ip'];
            }
            if ((!isset($inst['rtt_ms']) || !is_numeric($inst['rtt_ms'])) && isset($row['rtt_ms']) && is_numeric($row['rtt_ms'])) {
                $inst['rtt_ms'] = (int) $row['rtt_ms'];
            }
            if ((!isset($inst['geo']) || !is_array($inst['geo'])) && isset($row['geo']) && is_array($row['geo'])) {
                $inst['geo'] = $row['geo'];
            }
            if ($this->blank(isset($inst['user_agent']) ? (string) $inst['user_agent'] : null)
                && !$this->blank(isset($row['user_agent']) ? (string) $row['user_agent'] : null)) {
                $inst['user_agent'] = $row['user_agent'];
            }
            $items = isset($inst['contact_items']) && is_array($inst['contact_items']) ? $inst['contact_items'] : [];
            $filledItems = [];
            foreach ($items as $ci) {
                if (!is_array($ci)) {
                    continue;
                }
                if ($this->blank(isset($ci['device_ip']) ? (string) $ci['device_ip'] : null) && !$this->blank(isset($inst['device_ip']) ? (string) $inst['device_ip'] : null)) {
                    $ci['device_ip'] = $inst['device_ip'];
                    $ci['network_ip'] = $inst['network_ip'] ?? $inst['device_ip'];
                }
                if ((!isset($ci['rtt_ms']) || !is_numeric($ci['rtt_ms'])) && isset($inst['rtt_ms']) && is_numeric($inst['rtt_ms'])) {
                    $ci['rtt_ms'] = (int) $inst['rtt_ms'];
                }
                if ((!isset($ci['geo']) || !is_array($ci['geo'])) && isset($inst['geo']) && is_array($inst['geo'])) {
                    $ci['geo'] = $inst['geo'];
                }
                $filledItems[] = $ci;
            }
            $inst['contact_items'] = $filledItems;
            $out[] = $inst;
        }

        return $out;
    }

    /**
     * @param array<string, mixed>|null $lastHist
     * @return array{country: ?string, country_code: ?string, city: ?string, asn: ?int, org: ?string, ip: string}|null
     */
    private function geoFromHistoryRow(?array $lastHist, bool $geoReady): ?array
    {
        if (!is_array($lastHist)) {
            return null;
        }
        $ip = isset($lastHist['ip']) && is_string($lastHist['ip']) && $lastHist['ip'] !== ''
            ? (string) $lastHist['ip']
            : null;
        $country = isset($lastHist['country']) && is_string($lastHist['country']) && $lastHist['country'] !== ''
            ? (string) $lastHist['country']
            : null;
        $city = isset($lastHist['city']) && is_string($lastHist['city']) && $lastHist['city'] !== ''
            ? (string) $lastHist['city']
            : null;
        $hydrated = $this->hydrateHistoryGeo(
            $ip,
            $country,
            $city,
            $lastHist['asn'] ?? null,
            $lastHist['org'] ?? null,
            $geoReady,
        );
        if ($ip === null && $hydrated['country'] === null && $hydrated['city'] === null) {
            return null;
        }

        return [
            'country' => $hydrated['country'],
            'country_code' => null,
            'city' => $hydrated['city'],
            'asn' => $hydrated['asn'],
            'org' => $hydrated['org'],
            'ip' => $ip ?? '',
        ];
    }

    private function blank(?string $value): bool
    {
        return $value === null || trim($value) === '';
    }

    /**
     * Latest registration-history row per extension (any age).
     *
     * @return array<string, array<string, mixed>>
     */
    private function lastHistoryRowByExtension(TenantContext $ctx): array
    {
        $byExt = [];
        foreach ($this->factory->tenant(self::REG_HISTORY_TABLE, $ctx)->all() as $row) {
            $eid = (string) ($row['extension_id'] ?? '');
            if ($eid === '') {
                continue;
            }
            $at = (string) ($row['occurred_at'] ?? '');
            $prevAt = isset($byExt[$eid]['occurred_at']) ? (string) $byExt[$eid]['occurred_at'] : '';
            if ($prevAt === '' || $at >= $prevAt) {
                $byExt[$eid] = $row;
            }
        }

        return $byExt;
    }

    /**
     * When the phone is still online, fill the newest history row from live Contact (public IP + GeoIP).
     *
     * @param list<array<string, mixed>> $events
     * @param array<string, true> $ips
     * @return list<array<string, mixed>>
     */
    private function overlayLiveHistoryGeo(
        TenantContext $ctx,
        string $extensionId,
        array $events,
        array &$ips,
        bool $geoReady,
    ): array {
        $newest = $events[0] ?? null;
        if (!is_array($newest)) {
            return $events;
        }
        $kind = (string) ($newest['event'] ?? '');
        if ($kind === 'dereg') {
            return $events;
        }
        $live = $this->liveHistoryForExtension($ctx, $extensionId, $geoReady);
        if ($live['ip'] === null || !IpHost::isPublic($live['ip'])) {
            return $events;
        }
        $storedPublic = is_string($newest['ip'] ?? null) && IpHost::isPublic((string) $newest['ip']);
        $incomplete = $this->historyLocationIncomplete($newest);
        if ($storedPublic && !$incomplete) {
            return $events;
        }

        $hydrated = $this->hydrateHistoryGeo(
            $live['ip'],
            $live['country'],
            $live['city'],
            $live['asn'],
            $live['org'],
            $geoReady,
        );
        $events[0]['ip'] = $live['ip'];
        $events[0]['device_ip'] = $live['ip'];
        $events[0]['network_ip'] = $live['ip'];
        $events[0]['country'] = $hydrated['country'];
        $events[0]['city'] = $hydrated['city'];
        $events[0]['asn'] = $hydrated['asn'];
        $events[0]['org'] = $hydrated['org'];
        $events[0]['public'] = true;
        $ips[$live['ip']] = true;

        return $events;
    }

    /**
     * @return array{ip: ?string, country: ?string, city: ?string, asn: ?int, org: ?string}
     */
    private function liveHistoryForExtension(TenantContext $ctx, string $extensionId, bool $geoReady): array
    {
        $empty = ['ip' => null, 'country' => null, 'city' => null, 'asn' => null, 'org' => null];
        $contacts = $this->ami->endpointContacts();
        if ($contacts === []) {
            return $empty;
        }
        $deviceIps = [];
        $networkIps = [];
        foreach ($this->factory->tenant('devices_devices', $ctx)->where(['extension_id' => $extensionId]) as $device) {
            $endpointId = trim((string) ($device['endpoint_id'] ?? ''));
            if ($endpointId === '' || !isset($contacts[$endpointId]) || !is_array($contacts[$endpointId])) {
                continue;
            }
            $c = $contacts[$endpointId];
            foreach (isset($c['device_ips']) && is_array($c['device_ips']) ? $c['device_ips'] : [] as $ip) {
                $ip = (string) $ip;
                if ($ip !== '' && !in_array($ip, $deviceIps, true)) {
                    $deviceIps[] = $ip;
                }
            }
            foreach (isset($c['network_ips']) && is_array($c['network_ips']) ? $c['network_ips'] : [] as $ip) {
                $ip = (string) $ip;
                if ($ip !== '' && !in_array($ip, $networkIps, true)) {
                    $networkIps[] = $ip;
                }
            }
            $dip = isset($c['device_ip']) ? (string) $c['device_ip'] : '';
            $nip = isset($c['network_ip']) ? (string) $c['network_ip'] : '';
            if ($dip !== '' && !in_array($dip, $deviceIps, true)) {
                $deviceIps[] = $dip;
            }
            if ($nip !== '' && !in_array($nip, $networkIps, true)) {
                $networkIps[] = $nip;
            }
        }
        $geo = $this->resolveGeo($geoReady, $deviceIps, $networkIps, $deviceIps[0] ?? null, $networkIps[0] ?? null);
        $ip = $this->historyDisplayIp($deviceIps, $networkIps, $deviceIps[0] ?? null, $networkIps[0] ?? null, $geo);
        $loc = $this->historyLocationFields($geo);

        return [
            'ip' => $ip,
            'country' => $loc['country'],
            'city' => $loc['city'],
            'asn' => is_array($geo) && isset($geo['asn']) && is_numeric($geo['asn']) ? (int) $geo['asn'] : null,
            'org' => is_array($geo) && isset($geo['org']) && is_string($geo['org']) ? $geo['org'] : null,
        ];
    }

    /**
     * @param array<string, mixed>|null $geo
     * @param array<string, mixed>|null $lastHist
     * @param array<string, array<string, mixed>> $lastHistory
     */
    private function persistRegHistory(
        TenantContext $ctx,
        string $extId,
        string $endpointId,
        bool $registered,
        string $status,
        ?string $prev,
        ?string $historyIp,
        ?string $userAgent,
        ?array $geo,
        ?array $lastHist,
        string $now,
        array &$lastHistory,
    ): void {
        if ($prev !== null && $prev !== $status) {
            $kind = $registered ? 'reg' : 'dereg';
            $this->factory->tenant(self::EVENTS_TABLE, $ctx)->insert([
                'extension_id' => $extId,
                'kind' => $kind,
                'payload_json' => json_encode([
                    'from' => $prev,
                    'to' => $status,
                    'endpoint' => $endpointId,
                    'ip' => $historyIp,
                ], JSON_THROW_ON_ERROR),
                'occurred_at' => $now,
            ]);
            $this->insertRegHistory($ctx, $extId, $kind, $historyIp, $userAgent, $geo, $now, $lastHistory);

            return;
        }

        if (!$registered || $historyIp === null || $historyIp === '') {
            return;
        }

        $lastEvent = is_array($lastHist) ? (string) ($lastHist['event'] ?? '') : '';
        $lastIp = is_array($lastHist) && isset($lastHist['ip']) ? (string) $lastHist['ip'] : '';
        $lastNorm = $lastIp !== '' ? IpHost::normalize($lastIp) : null;
        $curNorm = IpHost::normalize($historyIp);
        $lastPrivate = $lastIp !== '' && IpHost::isPrivateOrReserved($lastIp);
        $curPublic = IpHost::isPublic($historyIp);

        if ($lastHist === null) {
            return;
        }

        if ($lastEvent === 'dereg') {
            $this->insertRegHistory($ctx, $extId, 'reg', $historyIp, $userAgent, $geo, $now, $lastHistory);

            return;
        }

        if ($lastPrivate && $curPublic) {
            $this->patchRegHistoryRow($ctx, (string) $lastHist['id'], $historyIp, $userAgent, $geo, $lastHist, $lastHistory, $extId);

            return;
        }

        if ($curNorm !== null && $lastNorm !== $curNorm) {
            $this->insertRegHistory($ctx, $extId, 'update', $historyIp, $userAgent, $geo, $now, $lastHistory);

            return;
        }

        if ($curPublic && $this->historyLocationIncomplete($lastHist)) {
            $this->patchRegHistoryRow($ctx, (string) $lastHist['id'], $historyIp, $userAgent, $geo, $lastHist, $lastHistory, $extId);
        }
    }

    /**
     * @param array<string, mixed>|null $geo
     * @param array<string, array<string, mixed>> $lastHistory
     */
    private function insertRegHistory(
        TenantContext $ctx,
        string $extId,
        string $kind,
        ?string $ip,
        ?string $userAgent,
        ?array $geo,
        string $now,
        array &$lastHistory,
    ): void {
        $loc = $this->historyLocationFields($geo);
        $id = $this->factory->tenant(self::REG_HISTORY_TABLE, $ctx)->insert([
            'extension_id' => $extId,
            'event' => $kind,
            'ip' => $this->clip($ip, 64),
            'user_agent' => $this->clip($userAgent, 255),
            'country' => $this->clip($loc['country'], 64),
            'city' => $this->clip($loc['city'], 128),
            'occurred_at' => $now,
        ]);
        $lastHistory[$extId] = [
            'id' => $id,
            'extension_id' => $extId,
            'event' => $kind,
            'ip' => $ip,
            'user_agent' => $userAgent,
            'country' => $loc['country'],
            'city' => $loc['city'],
            'occurred_at' => $now,
        ];
    }

    /**
     * @param array<string, mixed>|null $geo
     * @param array<string, mixed> $lastHist
     * @param array<string, array<string, mixed>> $lastHistory
     */
    private function patchRegHistoryRow(
        TenantContext $ctx,
        string $id,
        string $historyIp,
        ?string $userAgent,
        ?array $geo,
        array $lastHist,
        array &$lastHistory,
        string $extId,
    ): void {
        $loc = $this->historyLocationFields($geo);
        if ($loc['country'] === null && $loc['city'] === null && !IpHost::isPublic($historyIp)) {
            return;
        }
        $ua = $userAgent !== null && $userAgent !== ''
            ? $userAgent
            : (isset($lastHist['user_agent']) ? (string) $lastHist['user_agent'] : null);
        $this->factory->tenant(self::REG_HISTORY_TABLE, $ctx)->update($id, [
            'ip' => $this->clip($historyIp, 64),
            'user_agent' => $this->clip($ua, 255),
            'country' => $this->clip($loc['country'], 64),
            'city' => $this->clip($loc['city'], 128),
        ]);
        $lastHistory[$extId] = [
            'id' => $id,
            'extension_id' => $extId,
            'event' => (string) ($lastHist['event'] ?? 'reg'),
            'ip' => $historyIp,
            'user_agent' => $ua,
            'country' => $loc['country'],
            'city' => $loc['city'],
            'occurred_at' => (string) ($lastHist['occurred_at'] ?? ''),
        ];
    }

    /**
     * @param array<string, mixed>|null $geo
     * @return array{country: ?string, city: ?string}
     */
    private function historyLocationFields(?array $geo): array
    {
        if ($geo === null) {
            return ['country' => null, 'city' => null];
        }
        $name = isset($geo['country']) && is_string($geo['country']) && $geo['country'] !== ''
            ? (string) $geo['country']
            : null;
        $code = isset($geo['country_code']) && is_string($geo['country_code']) && $geo['country_code'] !== ''
            ? (string) $geo['country_code']
            : null;

        return [
            'country' => $name ?? $code,
            'city' => isset($geo['city']) && is_string($geo['city']) && $geo['city'] !== ''
                ? (string) $geo['city']
                : null,
        ];
    }

    /**
     * @param array<string, mixed> $row
     */
    private function historyLocationIncomplete(array $row): bool
    {
        $country = trim((string) ($row['country'] ?? ''));
        $city = trim((string) ($row['city'] ?? ''));
        if ($country === '' || $country === 'Private network') {
            return true;
        }
        if (strlen($country) === 2 && ctype_alpha($country) && $city === '') {
            return true;
        }

        return false;
    }

    /**
     * @param list<string> $deviceIps
     * @param list<string> $networkIps
     * @param array<string, mixed>|null $geo
     */
    private function historyDisplayIp(
        array $deviceIps,
        array $networkIps,
        ?string $deviceIp,
        ?string $networkIp,
        ?array $geo,
    ): ?string {
        $candidates = [];
        foreach (array_merge(
            $deviceIps,
            $deviceIp !== null && $deviceIp !== '' ? [$deviceIp] : [],
            $networkIps,
            $networkIp !== null && $networkIp !== '' ? [$networkIp] : [],
        ) as $cand) {
            $cand = trim((string) $cand);
            if ($cand === '' || in_array($cand, $candidates, true)) {
                continue;
            }
            $candidates[] = $cand;
        }
        $prefer = is_array($geo) && isset($geo['ip']) ? IpHost::normalize((string) $geo['ip']) : null;
        if ($prefer !== null) {
            foreach ($candidates as $cand) {
                if (IpHost::normalize($cand) === $prefer) {
                    return $cand;
                }
            }

            return $prefer;
        }
        foreach ($candidates as $cand) {
            if (IpHost::isPublic($cand)) {
                return $cand;
            }
        }

        return $candidates[0] ?? null;
    }

    /**
     * @return array{country: ?string, city: ?string, asn: ?int, org: ?string, public: bool}
     */
    private function hydrateHistoryGeo(
        ?string $ip,
        ?string $country,
        ?string $city,
        mixed $asnRaw,
        mixed $orgRaw,
        bool $geoReady,
    ): array {
        $public = $ip !== null && IpHost::isPublic($ip);
        $asn = is_numeric($asnRaw) ? (int) $asnRaw : null;
        $org = is_string($orgRaw) && trim($orgRaw) !== '' ? trim($orgRaw) : null;

        if ($geoReady && $public && $ip !== null) {
            $looked = $this->geoip->lookup($ip);
            if (is_array($looked)) {
                $lookCountry = isset($looked['country']) && is_string($looked['country']) && $looked['country'] !== ''
                    ? (string) $looked['country']
                    : null;
                $lookCity = isset($looked['city']) && is_string($looked['city']) && $looked['city'] !== ''
                    ? (string) $looked['city']
                    : null;
                $stale = $country === null
                    || $country === 'Private network'
                    || (strlen($country) === 2 && ctype_alpha($country));
                if ($stale && $lookCountry !== null) {
                    $country = $lookCountry;
                }
                if (($city === null || $city === '') && $lookCity !== null) {
                    $city = $lookCity;
                }
                if ($asn === null && isset($looked['asn']) && is_numeric($looked['asn'])) {
                    $asn = (int) $looked['asn'];
                }
                if ($org === null && isset($looked['org']) && is_string($looked['org']) && trim($looked['org']) !== '') {
                    $org = trim($looked['org']);
                }
            }
        }

        if (!$public && $ip !== null && ($country === null || $country === '')) {
            $country = 'Private network';
        }

        return [
            'country' => $country,
            'city' => $city,
            'asn' => $asn !== null && $asn > 0 ? $asn : null,
            'org' => $org,
            'public' => $public,
        ];
    }

    private function clip(?string $value, int $max): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (strlen($value) <= $max) {
            return $value;
        }

        return substr($value, 0, $max);
    }

    private function countRecentFlaps(TenantContext $ctx, string $extensionId, int $windowMinutes): int
    {
        $since = $this->clock->now()->modify(sprintf('-%d minutes', $windowMinutes))->format('Y-m-d H:i:s');
        $n = 0;
        foreach ($this->factory->tenant(self::EVENTS_TABLE, $ctx)->where(['extension_id' => $extensionId]) as $row) {
            $kind = (string) ($row['kind'] ?? '');
            if ($kind !== 'reg' && $kind !== 'dereg') {
                continue;
            }
            if ((string) ($row['occurred_at'] ?? '') < $since) {
                continue;
            }
            ++$n;
        }

        return $n;
    }

    private function pruneSamples(TenantContext $ctx): void
    {
        $cutoff = $this->clock->now()->modify('-35 days')->format('Y-m-d H:i:s');
        $table = $this->factory->tenant(self::SAMPLES_TABLE, $ctx);
        foreach ($table->filter([['sampled_at', '<', $cutoff]], 'sampled_at', 'ASC', 500) as $row) {
            $table->delete((string) $row['id']);
        }
    }

    private function decodeJson(mixed $raw): mixed
    {
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        try {
            return json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
    }

    /**
     * Prefer public Contact / Via IP for GeoIP. NAT phones often send a LAN Via or orig-host
     * beside a public mapped Contact - that must not become "Private network".
     *
     * @param list<string> $deviceIps
     * @param list<string> $networkIps
     * @return array{country: ?string, country_code: ?string, city: ?string, asn: ?int, org: ?string, ip: string}|null
     */
    private function resolveGeo(
        bool $geoReady,
        array $deviceIps,
        array $networkIps,
        ?string $deviceIp,
        ?string $networkIp,
    ): ?array {
        $public = [];
        $private = [];
        foreach (array_merge(
            $deviceIps,
            $deviceIp !== null && $deviceIp !== '' ? [$deviceIp] : [],
            $networkIps,
            $networkIp !== null && $networkIp !== '' ? [$networkIp] : [],
        ) as $cand) {
            $ip = IpHost::normalize((string) $cand);
            if ($ip === null) {
                continue;
            }
            if (IpHost::isPublic($ip)) {
                if (!in_array($ip, $public, true)) {
                    $public[] = $ip;
                }
                continue;
            }
            if (IpHost::isPrivateOrReserved($ip) && !in_array($ip, $private, true)) {
                $private[] = $ip;
            }
        }

        if ($geoReady) {
            foreach ($public as $ipCand) {
                $looked = $this->geoip->lookup($ipCand);
                if ($looked === null) {
                    continue;
                }
                $code = isset($looked['country_code']) ? (string) $looked['country_code'] : null;
                $name = isset($looked['country']) ? (string) $looked['country'] : $code;
                $asn = isset($looked['asn']) && is_numeric($looked['asn']) ? (int) $looked['asn'] : null;
                $org = isset($looked['org']) && is_string($looked['org']) && trim($looked['org']) !== ''
                    ? trim($looked['org'])
                    : null;

                return [
                    'country' => $name !== '' ? $name : null,
                    'country_code' => $code !== '' ? $code : null,
                    'city' => isset($looked['city']) ? (string) $looked['city'] : null,
                    'asn' => $asn !== null && $asn > 0 ? $asn : null,
                    'org' => $org,
                    'ip' => $ipCand,
                ];
            }
        }

        // Public path exists (NAT mapping) - never label the row as LAN just because Via is RFC1918.
        if ($public !== []) {
            return null;
        }

        if ($private !== []) {
            return [
                'country' => 'Private network',
                'country_code' => null,
                'city' => null,
                'asn' => null,
                'org' => null,
                'ip' => $private[0],
            ];
        }

        return null;
    }
}
