<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainShield\Service;

use CaptainPbx\CaptainCore\Ops\OperatorFirewall;
use CaptainPbx\CaptainCore\Config\ApplyState;
use CaptainPbx\CaptainCore\Database\Audit\AuditEvent;
use CaptainPbx\CaptainCore\Database\Audit\AuditHook;
use CaptainPbx\CaptainCore\Database\TableKind;
use CaptainPbx\CaptainCore\Firewall\ListenPorts;
use CaptainPbx\CaptainCore\Http\ConflictException;
use CaptainPbx\CaptainCore\Media\TenantMediaPaths;
use CaptainPbx\CaptainCore\Ops\SystemAgent;
use CaptainPbx\CaptainCore\Ops\SystemAgentResult;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use CaptainPbx\CaptainCore\Telephony\RtpMediaPorts;
use RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RequestStack;
use Throwable;

/**
 * Host firewall (nftables) for CaptainPBX - Captain Shield module.
 *
 * PHP runs as user `captain` and never elevates. Desired policy is written
 * under {CAPTAIN_DATADIR}/captainshield/desired/; captain-system-agent applies it as root.
 * Design notes: https://github.com/captainpbx/captainpbx-distro/blob/master/shield.md
 */
final class FirewallService implements OperatorFirewall
{
    private const CIDR_RE = '/^(?:(?:\d{1,3}\.){3}\d{1,3})(?:\/(?:3[0-2]|[12]?\d))?$|(?:[0-9a-fA-F:]+)(?:\/(?:12[0-8]|1[01]\d|[1-9]?\d))?$/';
    private const FQDN_RE = '/^(?=.{1,253}$)(?!-)[a-zA-Z0-9-]{1,63}(?<!-)(?:\.(?!-)[a-zA-Z0-9-]{1,63}(?<!-))+$/';

    /** @var list<string> */
    private const COUNTRY_CODES = [
        'AF', 'AL', 'DZ', 'AR', 'AU', 'AT', 'BD', 'BE', 'BR', 'BG', 'CA', 'CL', 'CN', 'CO',
        'HR', 'CZ', 'DK', 'EG', 'EE', 'FI', 'FR', 'DE', 'GH', 'GR', 'HK', 'HU', 'IN', 'ID',
        'IE', 'IL', 'IT', 'JP', 'KE', 'KR', 'MY', 'MX', 'NL', 'NZ', 'NG', 'NO', 'PK', 'PE',
        'PH', 'PL', 'PT', 'RO', 'RU', 'SA', 'SG', 'ZA', 'ES', 'SE', 'CH', 'TW', 'TH', 'TR',
        'UA', 'AE', 'GB', 'US', 'VN',
    ];

    /** @var list<string> */
    private const IDS_JAILS = ['web_login', 'sip_auth', 'sip_scan', 'ssh'];

    public function __construct(
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
        private readonly SystemAgent $agent,
        private readonly RequestStack $requestStack,
        private readonly AuditHook $audit,
        private readonly TenantMediaPaths $paths,
        private readonly RtpMediaPorts $rtpPorts,
        private readonly ListenPorts $listenPorts,
        private readonly ApplyState $applyState,
        #[Autowire('%kernel.environment%')]
        private readonly string $environment,
        private readonly CaptainShieldHealthAlert $healthAlert,
    ) {
    }

    private function stateDir(): string
    {
        return $this->paths->dataRoot() . '/captainshield';
    }

    private function desiredDir(): string
    {
        return $this->stateDir() . '/desired';
    }

    /** @ - missing path or open_basedir must not become ErrorException under APP_DEBUG. */
    private function isReadableFile(string $path): bool
    {
        return @is_file($path);
    }

    /**
     * @return array<string, mixed>
     */
    public function status(): array
    {
        $this->authorizePermission('captainshield.read');

        return $this->snapshot();
    }

    /**
     * @return array<string, mixed>
     */
    public function snapshot(): array
    {
        $this->migrateLegacyLists();
        $this->ensureRtpDesired();
        $this->listenPorts->ensureFile();
        $geo = $this->readJson('geo.json', [
            'mode' => 'off',
            'admin_countries' => [],
            'sip_countries' => [],
        ]);
        $ids = $this->readJson('ids.json', [
            'ban_scope' => 'ip',
            'web_login' => ['threshold' => 10, 'window_minutes' => 10, 'ban_hours' => 24],
            'sip_auth' => ['threshold' => 10, 'window_minutes' => 10, 'ban_hours' => 24],
            'sip_scan' => ['threshold' => 50, 'window_minutes' => 1, 'ban_hours' => 1],
            'ssh' => ['threshold' => 10, 'window_minutes' => 10, 'ban_hours' => 24],
        ]);
        $ids['ban_scope'] = (($ids['ban_scope'] ?? 'ip') === 'subnet24') ? 'subnet24' : 'ip';
        $rates = $this->readJson('rates.json', [
            'ssh_per_minute' => 30,
            'sip_per_second' => 50,
        ]);
        $threat = $this->readJson('threat.json', [
            'enabled' => false,
            'last_sync' => null,
            'count' => 0,
            'provider' => 'apiban',
            'key_configured' => false,
            'last_error' => null,
        ]);
        $threat['provider'] = 'apiban';
        $threat['enabled'] = (bool) ($threat['enabled'] ?? false);
        $threat['key_configured'] = (bool) ($threat['key_configured'] ?? false);
        $threat['count'] = (int) ($threat['count'] ?? 0);
        $threat['last_error'] = isset($threat['last_error']) && is_string($threat['last_error']) && $threat['last_error'] !== ''
            ? $threat['last_error']
            : null;
        $clientIp = $this->clientIp();
        $adminAllow = $this->readEntryFile('admin.allow');
        $sipAllow = $this->readEntryFile('sip.allow');
        $blockPermanent = $this->readEntryFile('block.permanent');
        $adminAllowed = $clientIp !== null && $this->entryCoversIp($adminAllow, $clientIp);
        $mode = $this->readPolicy('mode') ?: 'open';
        $sipMode = $this->readPolicy('sip_mode') ?: 'lock';
        $bansRaw = $this->readJson('bans.active.json', ['entries' => []])['entries'] ?? [];
        $bansRaw = is_array($bansRaw) ? $bansRaw : [];
        $bansCount = count($this->presentBans($bansRaw));
        $sipLive = $this->sipLive();
        try {
            $this->healthAlert->syncFromLive($sipLive, $this->agent->available());
        } catch (Throwable) {
            // Watch alerts must not fail the Shield status payload.
        }

        return [
            'engine' => 'nftables',
            'apply_via' => 'system-agent',
            'mode' => $mode,
            'sip_mode' => $sipMode,
            'client_ip' => $clientIp,
            'client_ip_allowed' => $adminAllowed,
            // Full string lists kept for wizard draft / simple consumers; enriched rows come from /lists.
            'admin_allow' => $adminAllow,
            'sip_allow' => $sipAllow,
            'block_permanent' => $blockPermanent,
            'bans_active' => [],
            'list_counts' => [
                'whitelist_admin' => count($adminAllow),
                'whitelist_sip' => count($sipAllow),
                'blocklist' => count($blockPermanent),
                'bans_active' => $bansCount,
            ],
            'geo' => $geo,
            'ids' => $ids,
            'rates' => $rates,
            'threat' => $threat,
            'countries' => self::COUNTRY_CODES,
            'resolved' => [
                'admin' => [],
                'sip' => [],
                'block' => [],
                'admin_by_host' => [],
                'sip_by_host' => [],
                'block_by_host' => [],
            ],
            'lists' => [
                'whitelist_admin' => [],
                'whitelist_sip' => [],
                'blocklist' => [],
            ],
            'internet_exposure' => $this->internetExposure($mode, $sipMode),
            'trusted_ipv4' => $this->cidrsOnly($adminAllow),
            'trusted_ipv6' => $this->readListFile('trusted.ipv6'),
            'sip_allow_ipv4' => $this->cidrsOnly($sipAllow),
            'nftables_active' => $this->environment === 'test' || $this->agent->available(),
            'apply_available' => $this->environment === 'test' || $this->agent->available(),
            'sip_live' => $sipLive,
            'geo_load' => [
                'state' => $sipLive['geo_load'],
                'message' => $sipLive['geo_message'],
            ],
            'listen_ports' => $this->listenPorts->current(),
            'ports' => [
                'admin' => $this->listenPorts->firewallLabels()['admin'],
                'sip' => $this->listenPorts->firewallLabels()['sip'],
                'rtp' => [$this->rtpPorts->firewallLabel()],
                'blocked' => ['tcp/5038 AMI', 'tcp/8088-8089 ARI', 'tcp/3306 MariaDB', 'tcp/6379 Redis'],
            ],
            'guidance' => [
                'access' => 'Only listed IPs, networks, or hostnames may reach admin or SIP.',
                'block' => 'Blocklist addresses are dropped before whitelist or country rules.',
                'geo' => 'Country rules apply after allow lists. Allowed hosts skip geo.',
                'threat' => 'Community threat list (APIBAN) blocks known SIP/HTTP attackers.',
                'rtp' => 'RTP/media ports stay open always. Change the range under Asterisk → Global SIP Settings; Captain Shield follows that range automatically.',
            ],
            // Fresh appliance: nag until the operator finishes Captain Shield setup.
            'setup_needed' => $this->setupNeeded($adminAllow),
            'setup_steps' => [
                'Allow your current IP for CaptainPBX UI & SSH.',
                'Add trunk or phone IPs/hostnames under Phone / SIP.',
                'Optionally restrict Countries, then Apply changes.',
            ],
        ];
    }

    /**
     * Live sip_access health from captain-fw sip-check (not the desired lists).
     *
     * @return array{ok: bool|null, chain: string, allow_accept: bool|null, drop_packets: int, detail: string, geo_load: string, geo_message: string}
     */
    private function sipLive(): array
    {
        if ($this->environment === 'test') {
            return [
                'ok' => true,
                'chain' => 'ok',
                'allow_accept' => true,
                'drop_packets' => 0,
                'detail' => 'test',
                'geo_load' => 'off',
                'geo_message' => '',
            ];
        }
        if (!$this->agent->available()) {
            return [
                'ok' => null,
                'chain' => 'unknown',
                'allow_accept' => null,
                'drop_packets' => 0,
                'detail' => 'system-agent unavailable',
                'geo_load' => 'off',
                'geo_message' => '',
            ];
        }
        $result = $this->agent->call('firewall.inspect', []);
        $chain = (string) ($result->data['sip_chain'] ?? '');
        if ($chain === '') {
            $chain = $result->ok ? 'ok' : 'unknown';
        }
        $allowRaw = $result->data['sip_allow_accept'] ?? null;
        $allow = null;
        if ($allowRaw === true || $allowRaw === 'yes' || $allowRaw === '1') {
            $allow = true;
        } elseif ($allowRaw === false || $allowRaw === 'no' || $allowRaw === '0') {
            $allow = false;
        }
        $drop = $result->data['sip_drop_packets'] ?? 0;
        $dropPackets = is_numeric($drop) ? (int) $drop : 0;
        $ok = $chain === 'ok' && $result->ok;
        if ($chain === 'unknown' && !$result->ok && $result->error !== null) {
            $ok = null;
        }

        $geoLoad = (string) ($result->data['geo_load'] ?? 'off');
        if (!in_array($geoLoad, ['off', 'loading', 'ok', 'failed'], true)) {
            $geoLoad = 'off';
        }

        return [
            'ok' => $ok,
            'chain' => $chain,
            'allow_accept' => $allow,
            'drop_packets' => $dropPackets,
            'detail' => $result->ok ? $result->message : ($result->error ?? $result->message),
            'geo_load' => $geoLoad,
            'geo_message' => (string) ($result->data['geo_load_message'] ?? ''),
        ];
    }

    /**
     * First-login safety: record the browser IP (and private LAN /24) on the UI
     * allow list so later trusted mode cannot lock the operator out.
     *
     * Does not finish Captain Shield setup and does not change mode by itself.
     *
     * @return array<string, mixed>
     */
    public function ensureOperatorAccess(): array
    {
        $identity = $this->session->identity();
        if ($identity === null || !$identity->isPlatformAdmin) {
            return $this->snapshot();
        }

        $entries = $this->operatorAccessEntries();
        if ($entries === []) {
            return $this->snapshot();
        }

        $admin = $this->readEntryFile('admin.allow');
        $changed = false;
        foreach ($entries as $entry) {
            // A private /24 already covers the browser IP. Re-adding the host
            // makes nft reject the wider network (interval overlap).
            if (in_array($entry, $admin, true) || $this->coveredByAnother($admin, $entry)) {
                continue;
            }
            $admin[] = $entry;
            $changed = true;
        }
        if (!$changed) {
            return $this->snapshot();
        }

        $this->writeEntryList('admin.allow', $admin);
        $this->writeDesired('operator.seed', "1\n");
        try {
            $this->applySoft('firewall.apply');
        } catch (Throwable) {
            // Desired list is still written; live apply can retry on the next request.
        }

        return $this->snapshot();
    }

    /**
     * Paginated allow/block/ban rows for the UI (search + page). Status no longer embeds full enriched lists.
     *
     * @return array{
     *   kind: string,
     *   query: string,
     *   page: int,
     *   per_page: int,
     *   total: int,
     *   page_count: int,
     *   entries: list<array<string, mixed>>
     * }
     */
    public function queryList(string $kind, string $query = '', int $page = 1, int $perPage = 25): array
    {
        $this->authorizePermission('captainshield.read');
        $kind = strtolower(trim($kind));
        $allowed = ['admin', 'sip', 'block', 'bans'];
        if (!in_array($kind, $allowed, true)) {
            throw new ConflictException('kind must be admin, sip, block, or bans');
        }
        $perPage = max(10, min(100, $perPage));
        $page = max(1, $page);
        $query = trim($query);
        $needle = strtolower($query);

        if ($kind === 'bans') {
            $bansRaw = $this->readJson('bans.active.json', ['entries' => []])['entries'] ?? [];
            $rows = $this->presentBans(is_array($bansRaw) ? $bansRaw : []);
            if ($needle !== '') {
                $rows = array_values(array_filter(
                    $rows,
                    static function (array $row) use ($needle): bool {
                        $hay = strtolower(implode(' ', [
                            (string) ($row['ip'] ?? ''),
                            (string) ($row['blocked_label'] ?? ''),
                            (string) ($row['by'] ?? ''),
                            (string) ($row['reason'] ?? ''),
                            (string) ($row['source'] ?? ''),
                        ]));

                        return str_contains($hay, $needle);
                    },
                ));
            }
        } else {
            $file = match ($kind) {
                'admin' => 'admin.allow',
                'sip' => 'sip.allow',
                default => 'block.permanent',
            };
            $resolvedKey = match ($kind) {
                'admin' => 'admin',
                'sip' => 'sip',
                default => 'block',
            };
            $raw = $this->readEntryFile($file);
            $byHost = $this->readResolvedMap($resolvedKey)['by_host'];
            $meta = $kind === 'block' ? $this->readBlockMeta() : [];
            if ($needle !== '') {
                $raw = array_values(array_filter(
                    $raw,
                    static function (string $entry) use ($needle, $byHost, $meta): bool {
                        if (str_contains(strtolower($entry), $needle)) {
                            return true;
                        }
                        foreach ($byHost[$entry] ?? [] as $ip) {
                            if (str_contains(strtolower((string) $ip), $needle)) {
                                return true;
                            }
                        }
                        $row = $meta[$entry] ?? null;
                        if (is_array($row)) {
                            $by = strtolower((string) ($row['by'] ?? ''));
                            $source = strtolower((string) ($row['source'] ?? ''));
                            if (str_contains($by, $needle) || str_contains($source, $needle)) {
                                return true;
                            }
                        }

                        return false;
                    },
                ));
            }
            $total = count($raw);
            $pageCount = max(1, (int) ceil(max(0, $total) / $perPage));
            if ($page > $pageCount) {
                $page = $pageCount;
            }
            $slice = array_slice($raw, ($page - 1) * $perPage, $perPage);
            $rows = $kind === 'block'
                ? $this->describeBlockEntries($slice, $byHost)
                : $this->describeEntries($slice, $byHost);

            return [
                'kind' => $kind,
                'query' => $query,
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'page_count' => $pageCount,
                'entries' => $rows,
            ];
        }

        $total = count($rows);
        $pageCount = max(1, (int) ceil(max(0, $total) / $perPage));
        if ($page > $pageCount) {
            $page = $pageCount;
        }
        $slice = array_slice($rows, ($page - 1) * $perPage, $perPage);

        return [
            'kind' => $kind,
            'query' => $query,
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'page_count' => $pageCount,
            'entries' => $slice,
        ];
    }

    public function allowMyIp(bool $haveConsole = false): array
    {
        $this->authorizePermission('captainshield.write');
        $ip = $this->clientIp();
        if ($ip === null) {
            throw new ConflictException('Could not determine your IP address');
        }

        return $this->addAdminAllow($ip, $haveConsole);
    }

    public function applyPolicy(bool $haveConsole = false): array
    {
        $this->authorizePermission('captainshield.write');
        $this->assertNotLockingSelf($haveConsole);
        $this->ensureProductionFiles();
        $this->apply('firewall.apply');

        return $this->status();
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function saveListenPorts(array $payload): array
    {
        $this->authorizePermission('captainshield.write');
        try {
            $saved = $this->listenPorts->save($payload);
        } catch (\InvalidArgumentException $e) {
            throw new ConflictException($e->getMessage());
        }
        $this->applyState->markPending();
        $this->auditChange('update', 'captainshield_ports', 'listen', null, [
            'ssh' => $saved['ssh'],
            'http' => $saved['http'],
            'https' => $saved['https'],
            'sip_udp' => $saved['sip_udp'],
            'sip_tcp' => $saved['sip_tcp'],
            'sip_tls' => $saved['sip_tls'],
            'extra' => count($saved['extra']),
            'by' => $this->actorUsername(),
            'source' => 'user',
        ]);
        $this->throwIfListenFailed($this->apply('firewall.apply'));

        return $this->status();
    }

    /**
     * One-shot wizard commit: write Admin/SIP/geo desired files, then a single agent apply.
     *
     * @param array{
     *   have_console?: bool,
     *   include_client_ip?: bool,
     *   admin_allow?: list<mixed>,
     *   sip_allow?: list<mixed>,
     *   geo?: array{mode?: string, admin_countries?: list<mixed>, sip_countries?: list<mixed>}
     * } $payload
     *
     * @return array<string, mixed>
     */
    public function completeSetup(array $payload): array
    {
        $this->authorizePermission('captainshield.write');
        $haveConsole = (bool) ($payload['have_console'] ?? false);
        $includeClientIp = (bool) ($payload['include_client_ip'] ?? false);

        $adminRaw = $payload['admin_allow'] ?? [];
        if (!is_array($adminRaw)) {
            throw new ConflictException('admin_allow must be a list');
        }
        $sipRaw = $payload['sip_allow'] ?? [];
        if (!is_array($sipRaw)) {
            throw new ConflictException('sip_allow must be a list');
        }

        $admin = [];
        foreach ($adminRaw as $row) {
            $admin[] = $this->normalizeEntry((string) $row);
        }
        if ($includeClientIp) {
            $ip = $this->clientIp();
            if ($ip === null) {
                throw new ConflictException('Could not determine your IP address');
            }
            $admin[] = $this->normalizeEntry($ip);
        }
        $admin = array_values(array_unique($admin));
        if ($admin === []) {
            throw new ConflictException('Add at least one CaptainPBX UI & SSH whitelist entry before applying setup');
        }

        $sip = [];
        foreach ($sipRaw as $row) {
            $sip[] = $this->normalizeEntry((string) $row);
        }
        $sip = array_values(array_unique($sip));

        $geoIn = is_array($payload['geo'] ?? null) ? $payload['geo'] : [];
        $geoMode = strtolower(trim((string) ($geoIn['mode'] ?? 'off')));
        if (!in_array($geoMode, ['off', 'allow', 'deny'], true)) {
            throw new ConflictException('geo.mode must be off, allow, or deny');
        }
        $adminCountries = $this->normalizeCountries($geoIn['admin_countries'] ?? []);
        $sipCountries = $this->normalizeCountries($geoIn['sip_countries'] ?? []);
        if ($geoMode === 'allow' && $adminCountries === []) {
            throw new ConflictException('Pick at least one UI & SSH country for allow mode');
        }

        if (!$haveConsole) {
            $ip = $this->clientIp();
            if ($ip !== null && !$this->entryCoversIp($admin, $ip)) {
                throw new ConflictException(
                    'This change would lock out your current IP (' . $ip . '). Allow my IP first, or confirm console access.',
                );
            }
        }

        $this->writeDesired('mode', "trusted\n");
        $this->writeDesired('sip_mode', "lock\n");
        $this->writeEntryList('admin.allow', $admin);
        $this->writeEntryList('sip.allow', $sip);
        $this->writeDesired('geo.json', json_encode([
            'mode' => $geoMode,
            'admin_countries' => $adminCountries,
            'sip_countries' => $sipCountries,
        ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n");
        $this->syncLegacyTrusted();
        $this->syncLegacySip();

        if ($geoMode !== 'off') {
            $this->applySoft('geo.refresh');
        }
        $this->apply('firewall.apply');
        $this->markSetupDone();

        $this->auditChange('update', 'captainshield_firewall', 'setup', null, [
            'name' => 'Setup applied',
            'mode' => 'trusted',
            'sip_mode' => 'lock',
            'admin_allow' => implode(', ', $admin),
            'sip_allow' => implode(', ', $sip),
            'geo_mode' => $geoMode,
            'by' => $this->actorUsername(),
            'source' => 'user',
        ]);

        return $this->status();
    }

    /**
     * Immediate harden: Admin trusted + SIP lock. Keeps existing lists; seeds client IP if needed.
     *
     * @return array<string, mixed>
     */
    public function emergencyLockdown(bool $haveConsole = false): array
    {
        $this->authorizePermission('captainshield.write');

        $admin = $this->readEntryFile('admin.allow');
        $ip = $this->clientIp();
        if ($ip !== null) {
            $normalized = $this->normalizeEntry($ip);
            if (!in_array($normalized, $admin, true)) {
                $admin[] = $normalized;
            }
        }
        if ($admin === []) {
            throw new ConflictException(
                'Emergency lockdown needs at least one CaptainPBX UI & SSH whitelist entry. Allow my IP first, or confirm console access and add one.',
            );
        }

        $this->writeEntryList('admin.allow', $admin);
        $this->writeDesired('mode', "trusted\n");
        $this->writeDesired('sip_mode', "lock\n");
        $this->syncLegacyTrusted();
        $this->syncLegacySip();

        if (!$haveConsole && $ip !== null && !$this->entryCoversIp($admin, $ip)) {
            throw new ConflictException(
                'This change would lock out your current IP (' . $ip . '). Allow my IP first, or confirm console access.',
            );
        }

        $this->apply('firewall.apply');
        $this->markSetupDone();

        $this->auditChange('update', 'captainshield_firewall', 'lockdown', null, [
            'name' => 'Emergency lockdown',
            'mode' => 'trusted',
            'sip_mode' => 'lock',
            'admin_allow' => implode(', ', $admin),
            'by' => $this->actorUsername(),
            'source' => 'user',
        ]);

        return $this->status();
    }

    /**
     * Wipe allow/block/geo desired lists and leave Admin/SIP open so the UI stays reachable for a fresh wizard.
     * Does not wipe IDS/rates/threat config.
     *
     * @return array<string, mixed>
     */
    public function resetPolicy(bool $haveConsole = false): array
    {
        $this->authorizePermission('captainshield.write');
        if (!$haveConsole) {
            throw new ConflictException(
                'Clear & start fresh requires confirming console access. This removes all allow and block lists.',
            );
        }

        $before = [
            'admin_allow' => implode(', ', $this->readEntryFile('admin.allow')),
            'sip_allow' => implode(', ', $this->readEntryFile('sip.allow')),
            'block_permanent' => implode(', ', $this->readEntryFile('block.permanent')),
        ];
        $this->writeEntryList('admin.allow', []);
        $this->writeEntryList('sip.allow', []);
        $this->writeEntryList('block.permanent', []);
        $this->writeDesired('geo.json', json_encode([
            'mode' => 'off',
            'admin_countries' => [],
            'sip_countries' => [],
        ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n");
        // Open while empty so the browser is not locked out before re-setup.
        $this->writeDesired('mode', "open\n");
        $this->writeDesired('sip_mode', "open\n");
        $this->clearSetupDone();
        $this->syncLegacyTrusted();
        $this->syncLegacySip();
        $this->apply('firewall.apply');

        $this->auditChange('update', 'captainshield_firewall', 'reset', $before, [
            'name' => 'Clear & start fresh',
            'mode' => 'open',
            'sip_mode' => 'open',
            'admin_allow' => '',
            'sip_allow' => '',
            'block_permanent' => '',
            'by' => $this->actorUsername(),
            'source' => 'user',
        ]);

        return $this->status();
    }

    /**
     * Move one entry between whitelist (admin/sip) and blocklist in a single apply.
     *
     * @return array<string, mixed>
     */
    public function moveEntry(string $entry, string $from, string $to, bool $haveConsole = false): array
    {
        $this->authorizePermission('captainshield.write');
        $entry = $this->normalizeEntry($entry);
        $from = strtolower(trim($from));
        $to = strtolower(trim($to));
        $allowed = ['admin', 'sip', 'block'];
        if (!in_array($from, $allowed, true) || !in_array($to, $allowed, true)) {
            throw new ConflictException('from/to must be admin, sip, or block');
        }
        if ($from === $to) {
            throw new ConflictException('from and to must be different lists');
        }

        $map = [
            'admin' => 'admin.allow',
            'sip' => 'sip.allow',
            'block' => 'block.permanent',
        ];
        $fromFile = $map[$from];
        $toFile = $map[$to];
        $fromList = $this->readEntryFile($fromFile);
        if (!in_array($entry, $fromList, true)) {
            throw new ConflictException('Entry is not on the source list');
        }

        $this->removeDesiredList($fromFile, $entry);
        $this->appendDesiredList($toFile, $entry);
        if ($to === 'block') {
            $this->stampBlockMeta($entry, 'move');
        } elseif ($from === 'block') {
            $this->forgetBlockMeta($entry);
        }
        if ($to === 'admin' && ($this->readPolicy('mode') === '' || $this->readPolicy('mode') === 'open')) {
            $this->writeDesired('mode', "trusted\n");
        }
        if ($to === 'sip' && ($this->readPolicy('sip_mode') === '' || $this->readPolicy('sip_mode') === 'open')) {
            $this->writeDesired('sip_mode', "lock\n");
        }
        $this->syncLegacyTrusted();
        $this->syncLegacySip();
        if ($from === 'admin' || $to === 'admin') {
            $this->assertNotLockingSelf($haveConsole);
        }
        $this->apply('firewall.apply');

        $entity = $to === 'block' ? 'captainshield_blocklist' : ($to === 'sip' ? 'captainshield_whitelist_sip' : 'captainshield_whitelist_admin');
        $this->auditChange('update', $entity, $entry, [
            'entry' => $entry,
            'list' => $from,
        ], [
            'entry' => $entry,
            'list' => $to,
            'source' => 'user',
            'by' => $this->actorUsername(),
            'via' => 'move',
        ]);

        return $this->status();
    }

    public function setMode(string $mode, bool $haveConsole = false): array
    {
        $this->authorizePermission('captainshield.write');
        $mode = strtolower(trim($mode));
        if (!in_array($mode, ['open', 'trusted'], true)) {
            throw new ConflictException('mode must be open or trusted');
        }
        if ($mode === 'trusted' && $this->readEntryFile('admin.allow') === []) {
            throw new ConflictException('Add at least one CaptainPBX UI & SSH whitelist entry before enabling trusted mode');
        }
        if ($mode === 'trusted') {
            $this->assertNotLockingSelf($haveConsole);
        }
        $before = ['mode' => $this->readPolicy('mode') ?: 'open'];
        $this->writeDesired('mode', $mode . "\n");
        $this->apply('firewall.apply');
        $this->auditChange('update', 'captainshield_firewall', 'mode', $before, [
            'name' => 'UI & SSH exposure',
            'mode' => $mode,
            'by' => $this->actorUsername(),
            'source' => 'user',
        ]);

        return $this->status();
    }

    public function setSipMode(string $mode): array
    {
        $this->authorizePermission('captainshield.write');
        $mode = strtolower(trim($mode));
        if (!in_array($mode, ['open', 'lock'], true)) {
            throw new ConflictException('sip_mode must be open or lock');
        }
        if ($mode === 'lock' && $this->readEntryFile('sip.allow') === [] && $this->readEntryFile('admin.allow') === []) {
            throw new ConflictException('Add at least one SIP or CaptainPBX UI & SSH whitelist entry before locking SIP');
        }
        $before = ['sip_mode' => $this->readPolicy('sip_mode') ?: 'lock'];
        $this->writeDesired('sip_mode', $mode . "\n");
        $this->apply('firewall.apply');
        $this->auditChange('update', 'captainshield_firewall', 'sip_mode', $before, [
            'name' => 'SIP exposure',
            'sip_mode' => $mode,
            'by' => $this->actorUsername(),
            'source' => 'user',
        ]);

        return $this->status();
    }

    public function addAdminAllow(string $entry, bool $haveConsole = false): array
    {
        return $this->trustEntry($entry, ['admin'], $haveConsole);
    }

    public function revokeAdminAllow(string $entry): array
    {
        return $this->untrustEntry($entry, ['admin']);
    }

    /**
     * Allow-list an entry on Admin and/or SIP.
     *
     * @param list<string> $groups admin, sip
     * @return array<string, mixed>
     */
    public function trustEntry(string $entry, array $groups, bool $haveConsole = true): array
    {
        $this->authorizePermission('captainshield.write');
        $entry = $this->normalizeEntry($entry);
        $groups = $this->normalizeTrustGroups($groups);
        if ($groups === []) {
            throw new ConflictException('Pick at least one group: --all, --admin, --sip');
        }
        if (in_array('admin', $groups, true)) {
            $this->appendDesiredList('admin.allow', $entry);
            if ($this->readPolicy('mode') === '' || $this->readPolicy('mode') === 'open') {
                $this->writeDesired('mode', "trusted\n");
            }
        }
        if (in_array('sip', $groups, true)) {
            $this->appendDesiredList('sip.allow', $entry);
            if ($this->readPolicy('sip_mode') === '' || $this->readPolicy('sip_mode') === 'open') {
                $this->writeDesired('sip_mode', "lock\n");
            }
        }
        if (in_array('admin', $groups, true)) {
            $this->assertNotLockingSelf($haveConsole);
        }
        $this->apply('firewall.apply');
        foreach ($groups as $group) {
            $entity = $group === 'sip' ? 'captainshield_whitelist_sip' : 'captainshield_whitelist_admin';
            $this->auditChange('insert', $entity, $entry, null, [
                'entry' => $entry,
                'group' => $group,
                'source' => 'user',
                'by' => $this->actorUsername(),
            ]);
        }

        $out = $this->status();
        $out['trusted_groups'] = $groups;

        return $out;
    }

    /**
     * @param list<string> $groups
     * @return array<string, mixed>
     */
    public function untrustEntry(string $entry, array $groups): array
    {
        $this->authorizePermission('captainshield.write');
        $entry = $this->normalizeEntry($entry);
        $groups = $this->normalizeTrustGroups($groups);
        if ($groups === []) {
            throw new ConflictException('Pick at least one group: --all, --admin, --sip');
        }
        if (in_array('admin', $groups, true)) {
            $this->removeDesiredList('admin.allow', $entry);
        }
        if (in_array('sip', $groups, true)) {
            $this->removeDesiredList('sip.allow', $entry);
        }
        $this->apply('firewall.apply');
        foreach ($groups as $group) {
            $entity = $group === 'sip' ? 'captainshield_whitelist_sip' : 'captainshield_whitelist_admin';
            $this->auditChange('delete', $entity, $entry, [
                'entry' => $entry,
                'group' => $group,
                'by' => $this->actorUsername(),
                'source' => 'user',
            ], null);
        }

        $out = $this->status();
        $out['untrusted_groups'] = $groups;

        return $out;
    }

    public function addSipAllow(string $entry): array
    {
        $this->authorizePermission('captainshield.write');
        $entry = $this->normalizeEntry($entry);
        $this->appendDesiredList('sip.allow', $entry);
        if ($this->readPolicy('sip_mode') === '' || $this->readPolicy('sip_mode') === 'open') {
            $this->writeDesired('sip_mode', "lock\n");
        }
        $this->syncLegacySip();
        $this->apply('firewall.apply');
        $this->auditChange('insert', 'captainshield_whitelist_sip', $entry, null, [
            'entry' => $entry,
            'source' => 'user',
            'by' => $this->actorUsername(),
        ]);

        return $this->status();
    }

    public function revokeSipAllow(string $entry): array
    {
        $this->authorizePermission('captainshield.write');
        $entry = $this->normalizeEntry($entry);
        $this->removeDesiredList('sip.allow', $entry);
        $this->syncLegacySip();
        $this->apply('firewall.apply');
        $this->auditChange('delete', 'captainshield_whitelist_sip', $entry, [
            'entry' => $entry,
            'by' => $this->actorUsername(),
            'source' => 'user',
        ], null);

        return $this->status();
    }

    public function addBlock(string $entry): array
    {
        $this->authorizePermission('captainshield.write');
        $entry = $this->normalizeEntry($entry);
        $this->appendDesiredList('block.permanent', $entry);
        $meta = $this->stampBlockMeta($entry, 'block');
        $this->apply('firewall.apply');
        $this->auditChange('insert', 'captainshield_blocklist', $entry, null, [
            'entry' => $entry,
            'source' => 'user',
            'by' => $meta['by'],
            'via' => 'block',
        ]);

        return $this->status();
    }

    public function revokeBlock(string $entry): array
    {
        $this->authorizePermission('captainshield.write');
        $entry = $this->normalizeEntry($entry);
        $before = $this->blockMetaFor($entry);
        $this->removeDesiredList('block.permanent', $entry);
        $this->forgetBlockMeta($entry);
        $this->apply('firewall.apply');
        $this->auditChange('delete', 'captainshield_blocklist', $entry, [
            'entry' => $entry,
            'source' => $before['source'] ?? 'user',
            'by' => $before['by'] ?? $this->actorUsername(),
        ], null);

        return $this->status();
    }

    /**
     * @param array{mode?:string,admin_countries?:list<string>,sip_countries?:list<string>} $geo
     */
    public function setGeo(array $geo, bool $haveConsole = false): array
    {
        $this->authorizePermission('captainshield.write');
        $mode = strtolower(trim((string) ($geo['mode'] ?? 'off')));
        if (!in_array($mode, ['off', 'allow', 'deny'], true)) {
            throw new ConflictException('geo.mode must be off, allow, or deny');
        }
        $admin = $this->normalizeCountries($geo['admin_countries'] ?? []);
        $sip = $this->normalizeCountries($geo['sip_countries'] ?? []);
        if ($mode === 'allow' && $admin === []) {
            throw new ConflictException('Pick at least one UI & SSH country for allow mode');
        }
        if ($mode === 'allow') {
            $this->assertNotLockingSelf($haveConsole);
        }
        $this->writeDesired('geo.json', json_encode([
            'mode' => $mode,
            'admin_countries' => $admin,
            'sip_countries' => $sip,
        ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n");
        $this->applySoft('geo.refresh');
        $this->apply('firewall.apply');
        $this->auditChange('update', 'captainshield_firewall', 'geo', null, [
            'name' => 'Country rules',
            'geo_mode' => $mode,
            'admin_countries' => implode(', ', $admin),
            'sip_countries' => implode(', ', $sip),
            'by' => $this->actorUsername(),
            'source' => 'user',
        ]);

        return $this->status();
    }

    /**
     * @param array<string, mixed> $ids
     */
    public function setIds(array $ids): array
    {
        $this->authorizePermission('captainshield.write');
        $current = $this->snapshot()['ids'];
        if (!is_array($current)) {
            $current = [];
        }
        $scope = strtolower(trim((string) ($ids['ban_scope'] ?? $current['ban_scope'] ?? 'ip')));
        $current['ban_scope'] = $scope === 'subnet24' ? 'subnet24' : 'ip';
        foreach (['web_login', 'sip_auth', 'sip_scan', 'ssh'] as $jail) {
            if (!isset($ids[$jail]) || !is_array($ids[$jail])) {
                continue;
            }
            if (!isset($current[$jail]) || !is_array($current[$jail])) {
                $current[$jail] = [];
            }
            foreach (['threshold', 'window_minutes', 'ban_hours'] as $key) {
                if (!isset($ids[$jail][$key])) {
                    continue;
                }
                $value = (int) $ids[$jail][$key];
                $current[$jail][$key] = match ($key) {
                    'threshold' => max(1, min(500, $value)),
                    'window_minutes' => max(1, min(1440, $value)),
                    default => max(1, min(168, $value)),
                };
            }
        }
        $this->writeDesired('ids.json', json_encode($current, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n");
        $this->auditChange('update', 'captainshield_firewall', 'ids', null, [
            'name' => 'IDS thresholds',
            'ban_scope' => $current['ban_scope'],
            'by' => $this->actorUsername(),
            'source' => 'user',
        ]);

        return $this->status();
    }

    /**
     * @param array{ssh_per_minute?:int,sip_per_second?:int} $rates
     */
    public function setRates(array $rates): array
    {
        $this->authorizePermission('captainshield.write');
        $payload = [
            'ssh_per_minute' => max(1, min(600, (int) ($rates['ssh_per_minute'] ?? 30))),
            'sip_per_second' => max(1, min(500, (int) ($rates['sip_per_second'] ?? 50))),
        ];
        $this->writeDesired('rates.json', json_encode($payload, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n");
        $this->apply('firewall.apply');
        $this->auditChange('update', 'captainshield_firewall', 'rates', null, [
            'name' => 'Rate limits',
            'ssh_per_minute' => $payload['ssh_per_minute'],
            'sip_per_second' => $payload['sip_per_second'],
            'by' => $this->actorUsername(),
            'source' => 'user',
        ]);

        return $this->status();
    }

    public function setThreatEnabled(bool $enabled): array
    {
        return $this->configureThreat($enabled, null, $enabled);
    }

    /**
     * Save APIBAN key and/or enable/disable community list and/or force a refresh.
     */
    public function configureThreat(?bool $enabled = null, ?string $apiKey = null, bool $refresh = false): array
    {
        $this->authorizePermission('captainshield.write');
        $threat = $this->readJson('threat.json', [
            'enabled' => false,
            'last_sync' => null,
            'count' => 0,
            'provider' => 'apiban',
            'key_configured' => false,
            'last_error' => null,
        ]);

        $key = $apiKey !== null ? trim($apiKey) : null;
        if ($key !== null && $key !== '') {
            if (!preg_match('/^[A-Za-z0-9_-]{8,128}$/', $key)) {
                throw new ConflictException('APIBAN key must be 8–128 letters, numbers, _ or -');
            }
            if ($this->environment === 'test') {
                $threat['key_configured'] = true;
                $threat['last_error'] = null;
            } else {
                $this->apply('threat.key.set', ['key' => $key]);
                $threat = $this->readJson('threat.json', $threat);
                $threat['key_configured'] = true;
                $threat['last_error'] = null;
            }
        }

        if ($enabled !== null) {
            $threat['enabled'] = $enabled;
        }

        $threat['provider'] = 'apiban';
        $this->writeDesired('threat.json', json_encode([
            'enabled' => (bool) ($threat['enabled'] ?? false),
            'last_sync' => $threat['last_sync'] ?? null,
            'count' => (int) ($threat['count'] ?? 0),
            'provider' => 'apiban',
            'key_configured' => (bool) ($threat['key_configured'] ?? false),
            'last_error' => $threat['last_error'] ?? null,
        ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n");

        $shouldRefresh = $refresh || ($enabled === true);
        if ($enabled !== null) {
            $this->apply('firewall.apply');
        }

        if ($shouldRefresh && (bool) ($threat['enabled'] ?? false)) {
            if (!(bool) ($threat['key_configured'] ?? false)) {
                throw new ConflictException('Add an APIBAN API key before enabling or refreshing');
            }
            $this->apply('threat.refresh');
        } elseif ($enabled === false) {
            $this->applySoft('threat.refresh');
        } elseif ($refresh) {
            throw new ConflictException('Enable APIBAN before refreshing the threat list');
        }

        $this->auditChange('update', 'captainshield_firewall', 'threat', null, [
            'name' => 'APIBAN',
            'enabled' => (bool) ($threat['enabled'] ?? false) ? 'yes' : 'no',
            'key_configured' => (bool) ($threat['key_configured'] ?? false) ? 'yes' : 'no',
            'key_updated' => ($key !== null && $key !== '') ? 'yes' : 'no',
            'by' => $this->actorUsername(),
            'source' => 'user',
        ]);

        return $this->status();
    }

    public function ban(string $ip, int $hours = 1): array
    {
        $this->authorizePermission('captainshield.write');
        $ip = $this->normalizeCidr($ip);
        if ($hours < 1 || $hours > 168) {
            throw new ConflictException('hours must be 1–168');
        }
        $this->apply('firewall.ban', ['ip' => $ip, 'hours' => $hours]);
        $this->rememberBan($ip, $hours, 'manual');
        $this->auditChange('insert', 'captainshield_ban', $ip, null, [
            'entry' => $ip,
            'ip' => $ip,
            'hours' => $hours,
            'source' => 'user',
            'by' => $this->actorUsername(),
            'reason' => 'manual',
        ]);

        return $this->status();
    }

    public function unban(string $ip): array
    {
        $this->authorizePermission('captainshield.write');
        $ip = $this->normalizeCidr($ip);
        $this->apply('firewall.unban', ['ip' => $ip]);
        $this->forgetBan($ip);
        $this->auditChange('delete', 'captainshield_ban', $ip, [
            'entry' => $ip,
            'ip' => $ip,
            'by' => $this->actorUsername(),
            'source' => 'user',
        ], null);

        return $this->status();
    }

    /**
     * Console/UI helper: lift a temporary ban and/or remove a permanent block.
     * Does not dump or edit the community threat set (APIBAN). Trust that IP to override it.
     *
     * @return array<string, mixed>
     */
    public function releaseBlocked(string $entry): array
    {
        $this->authorizePermission('captainshield.write');
        $ip = $this->tryNormalizeCidr($entry);
        $name = $this->tryNormalizeEntry($entry);
        if ($ip === null && $name === null) {
            throw new ConflictException('Invalid IP, CIDR, or hostname');
        }

        $released = [];
        if ($ip !== null) {
            $this->apply('firewall.unban', ['ip' => $ip]);
            $this->forgetBan($ip);
            $this->auditChange('delete', 'captainshield_ban', $ip, [
                'entry' => $ip,
                'ip' => $ip,
                'by' => $this->actorUsername(),
                'source' => 'user',
                'via' => 'console',
            ], null);
            $released[] = 'temporary_ban';
        }
        $permanent = $name ?? $ip;
        if ($permanent !== null && in_array($permanent, $this->readEntryFile('block.permanent'), true)) {
            $before = $this->blockMetaFor($permanent);
            $this->removeDesiredList('block.permanent', $permanent);
            $this->forgetBlockMeta($permanent);
            $this->apply('firewall.apply');
            $this->auditChange('delete', 'captainshield_blocklist', $permanent, [
                'entry' => $permanent,
                'source' => $before['source'] ?? 'user',
                'by' => $before['by'] ?? $this->actorUsername(),
                'via' => 'console',
            ], null);
            $released[] = 'permanent_block';
        }
        if ($released === []) {
            throw new ConflictException(
                'Not on the permanent blocklist. Community threat IPs are not listed here. Use trust to allow-list an override.',
            );
        }

        $out = $this->snapshot();
        $out['released'] = $released;

        return $out;
    }

    /**
     * Where an IP/hostname appears on operator lists. Never expands the community threat set.
     *
     * @return array<string, mixed>
     */
    public function lookup(string $entry): array
    {
        $this->authorizePermission('captainshield.read');
        $raw = strtolower(trim($entry));
        if ($raw === '') {
            throw new ConflictException('IP, CIDR, or hostname is required');
        }
        $ip = $this->tryNormalizeCidr($raw);
        $name = $this->tryNormalizeEntry($raw);
        $needle = $name ?? $ip ?? $raw;

        $admin = $this->matchingEntries($this->readEntryFile('admin.allow'), $needle, $ip);
        $sip = $this->matchingEntries($this->readEntryFile('sip.allow'), $needle, $ip);
        $block = $this->matchingEntries($this->readEntryFile('block.permanent'), $needle, $ip);
        $bansRaw = $this->readJson('bans.active.json', ['entries' => []])['entries'] ?? [];
        $bans = [];
        foreach ($this->presentBans(is_array($bansRaw) ? $bansRaw : []) as $row) {
            $banIp = strtolower((string) ($row['ip'] ?? ''));
            if ($banIp === $needle || ($ip !== null && ($banIp === $ip || $this->ipInCidr($ip, $banIp) || $this->ipInCidr($banIp, $ip)))) {
                $bans[] = $row;
            }
        }
        $threat = $this->readJson('threat.json', [
            'enabled' => false,
            'count' => 0,
            'key_configured' => false,
            'provider' => 'apiban',
        ]);

        return [
            'entry' => $needle,
            'admin_allow' => $admin,
            'sip_allow' => $sip,
            'block_permanent' => $block,
            'bans' => $bans,
            'on_operator_lists' => $admin !== [] || $sip !== [] || $block !== [] || $bans !== [],
            'threat' => [
                'enabled' => (bool) ($threat['enabled'] ?? false),
                'key_configured' => (bool) ($threat['key_configured'] ?? false),
                'count' => (int) ($threat['count'] ?? 0),
                'listed' => null,
            ],
        ];
    }

    public function panicOpen(): array
    {
        $this->authorizePermission('captainshield.write');
        $this->apply('firewall.panic-open');
        $this->auditChange('update', 'captainshield_firewall', 'panic-open', null, [
            'name' => 'Panic open',
            'by' => $this->actorUsername(),
            'source' => 'user',
            'via' => 'console',
        ]);

        $out = $this->snapshot();
        $out['panic'] = true;

        return $out;
    }

    public function reload(): array
    {
        return $this->applyPolicy(false);
    }

    public function allowTrusted(string $cidr): array
    {
        return $this->addAdminAllow($cidr);
    }

    public function revokeTrusted(string $cidr): array
    {
        return $this->revokeAdminAllow($cidr);
    }

    public function sipAllow(string $cidr): array
    {
        return $this->addSipAllow($cidr);
    }

    public function sipRevoke(string $cidr): array
    {
        return $this->revokeSipAllow($cidr);
    }

    public function idsBan(string $ip, string $jail, int $hours): void
    {
        $ip = $this->normalizeCidr($ip);
        $host = explode('/', $ip, 2)[0];
        $clientIp = $this->clientIp();
        if ($clientIp !== null && $host === $clientIp) {
            return;
        }
        if ($this->entryCoversIp($this->readEntryFile('admin.allow'), $host)
            || $this->entryCoversIp($this->readEntryFile('sip.allow'), $host)) {
            return;
        }
        $hours = max(1, min(168, $hours));
        $target = $this->idsBanTarget($host);
        $this->apply('firewall.ban', ['ip' => $target, 'hours' => $hours]);
        $this->rememberBan($target, $hours, $jail);
        $this->auditChange('insert', 'captainshield_ban', $target, null, [
            'entry' => $target,
            'ip' => $target,
            'hours' => $hours,
            'source' => 'ids',
            'by' => 'IDS · ' . $this->jailLabel($jail),
            'reason' => $jail,
        ]);
    }

    /**
     * @param list<string> $groups
     * @return list<string>
     */
    private function normalizeTrustGroups(array $groups): array
    {
        $out = [];
        foreach ($groups as $group) {
            $group = strtolower(trim((string) $group));
            $group = match ($group) {
                'all' => 'all',
                'ui', 'admin', 'portal', 'https', 'http', 'ssh' => 'admin',
                'sip', 'phone' => 'sip',
                default => '',
            };
            if ($group === 'all') {
                return ['admin', 'sip'];
            }
            if ($group !== '' && !in_array($group, $out, true)) {
                $out[] = $group;
            }
        }

        return $out;
    }

    private function authorizePermission(string $permission): void
    {
        if ($this->requestStack->getCurrentRequest() === null) {
            return;
        }
        $this->authorizer->authorize($this->session->requireIdentity(), $permission);
    }

    private function tryNormalizeCidr(string $value): ?string
    {
        try {
            return $this->normalizeCidr($value);
        } catch (ConflictException) {
            return null;
        }
    }

    private function tryNormalizeEntry(string $value): ?string
    {
        try {
            return $this->normalizeEntry($value);
        } catch (ConflictException) {
            return null;
        }
    }

    /**
     * @param list<string> $entries
     * @return list<string>
     */
    private function matchingEntries(array $entries, string $needle, ?string $ip): array
    {
        $out = [];
        foreach ($entries as $entry) {
            if (strtolower($entry) === $needle || ($ip !== null && strtolower($entry) === $ip)) {
                $out[] = $entry;
                continue;
            }
            if ($ip !== null && $this->isCidr($entry) && $this->ipInCidr($ip, $entry)) {
                $out[] = $entry;
            }
        }

        return $out;
    }

    private function assertNotLockingSelf(bool $haveConsole): void
    {
        if ($haveConsole) {
            return;
        }
        $mode = $this->readPolicy('mode') ?: 'open';
        if ($mode !== 'trusted') {
            return;
        }
        $ip = $this->clientIp();
        if ($ip === null) {
            return;
        }
        if (!$this->entryCoversIp($this->readEntryFile('admin.allow'), $ip)) {
            throw new ConflictException(
                'This change would lock out your current IP (' . $ip . '). Allow my IP first, or confirm console access.',
            );
        }
    }

    private function ensureProductionFiles(): void
    {
        if ($this->readPolicy('mode') === '') {
            $this->writeDesired('mode', "open\n");
        }
        if ($this->readPolicy('sip_mode') === '') {
            $this->writeDesired('sip_mode', "lock\n");
        }
        $this->listenPorts->ensureFile();
        $this->syncLegacyTrusted();
        $this->syncLegacySip();
    }

    /** @param list<string> $adminAllow */
    private function setupNeeded(array $adminAllow): bool
    {
        if ($this->isReadableFile($this->desiredDir() . '/setup.done')) {
            return false;
        }
        if ($adminAllow === []) {
            return true;
        }

        // Auto-seeded operator IPs do not count as finishing Captain Shield setup.
        return $this->isReadableFile($this->desiredDir() . '/operator.seed');
    }

    private function markSetupDone(): void
    {
        $this->writeDesired('setup.done', "1\n");
        $seed = $this->desiredDir() . '/operator.seed';
        if ($this->isReadableFile($seed)) {
            @unlink($seed);
        }
    }

    private function clearSetupDone(): void
    {
        foreach (['setup.done', 'operator.seed'] as $name) {
            $path = $this->desiredDir() . '/' . $name;
            if ($this->isReadableFile($path)) {
                @unlink($path);
            }
        }
    }

    /**
     * Browser IP plus private LAN /24 (never a public /24).
     *
     * @return list<string>
     */
    public function operatorAccessEntries(): array
    {
        $ip = $this->clientIp();
        if ($ip === null) {
            return [];
        }
        $entries = [$this->normalizeEntry($ip)];
        $range = $this->localTrustRange($ip);
        if ($range !== null && !in_array($range, $entries, true)) {
            $entries[] = $this->normalizeEntry($range);
        }

        return $entries;
    }

    private function localTrustRange(string $ip): ?string
    {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return null;
        }
        $parts = array_map(static fn (string $octet): int => (int) $octet, explode('.', $ip));
        if (count($parts) !== 4) {
            return null;
        }
        $a = $parts[0];
        $b = $parts[1];
        $private = $a === 10
            || ($a === 192 && $b === 168)
            || ($a === 172 && $b >= 16 && $b <= 31);
        if (!$private) {
            return null;
        }

        return $a . '.' . $b . '.' . $parts[2] . '.0/24';
    }

    private function migrateLegacyLists(): void
    {
        if (!$this->isReadableFile($this->desiredDir() . '/admin.allow') && $this->isReadableFile($this->desiredDir() . '/trusted.ipv4')) {
            $lines = $this->readListFile('trusted.ipv4');
            if ($lines !== []) {
                $this->writeDesired('admin.allow', "# Managed by CaptainPBX Captain Shield\n" . implode("\n", $lines) . "\n");
            }
        }
        if (!$this->isReadableFile($this->desiredDir() . '/sip.allow') && $this->isReadableFile($this->desiredDir() . '/sip_allow.ipv4')) {
            $lines = $this->readListFile('sip_allow.ipv4');
            if ($lines !== []) {
                $this->writeDesired('sip.allow', "# Managed by CaptainPBX Captain Shield\n" . implode("\n", $lines) . "\n");
            }
        }
    }

    /**
     * Expanded IP lists (trusted.ipv4 / sip_allow.ipv4 / block.ipv4) are written by the
     * system agent as root on firewall.apply. PHP must not rewrite them - that caused
     * "Cannot write desired policy" when the files were root-owned.
     */
    private function syncLegacyTrusted(): void
    {
    }

    private function syncLegacySip(): void
    {
    }

    private function writeDesired(string $name, string $contents): void
    {
        $this->ensureDirs();
        $path = $this->desiredDir() . '/' . $name;
        if ($this->isReadableFile($path) && !is_writable($path)) {
            // Agent may have left a root-owned expand file; replace so captain can write.
            if (!@unlink($path)) {
                throw new RuntimeException('Cannot replace desired policy file ' . $name . ' (not writable)');
            }
        }
        if (file_put_contents($path, $contents) === false) {
            throw new RuntimeException('Cannot write desired policy');
        }
        @chmod($path, 0644);
    }

    /**
     * @param array<string, scalar> $args
     */
    private function apply(string $verb, array $args = []): SystemAgentResult
    {
        if ($this->environment === 'test') {
            return new SystemAgentResult(true, 'test');
        }
        $this->ensureDirs();
        $result = $this->agent->call($verb, $args);
        if (!$result->ok) {
            $recovered = $this->recoverLateApply($result);
            if ($recovered !== null) {
                return $recovered;
            }
            try {
                $this->healthAlert->sync();
            } catch (Throwable) {
            }
            throw new ConflictException(self::applyErrorMessage($result));
        }

        return $result;
    }

    /**
     * A late country load is not a failed apply. The allow list is already live.
     */
    private function recoverLateApply(SystemAgentResult $result): ?SystemAgentResult
    {
        if (!self::isLateApply($result) || self::hardSipFailure($result)) {
            return null;
        }
        if (self::allowListLive($result)) {
            return self::liveApplyResult($result);
        }
        $live = $this->agent->call('firewall.inspect');
        if (self::hardSipFailure($live)) {
            return null;
        }
        if (self::allowListLive($live)) {
            return self::liveApplyResult($live);
        }
        $state = $this->readGeoLoadState();
        if ($state === 'loading' || $state === 'ok') {
            return new SystemAgentResult(
                true,
                'Your network is allowed. The country filter keeps loading in the background.',
                null,
                ['geo_load' => $state],
            );
        }

        return null;
    }

    private static function isLateApply(SystemAgentResult $result): bool
    {
        $err = strtolower(trim((string) ($result->error ?? $result->message)));

        return $err === 'timeout'
            || str_contains($err, 'timed out')
            || str_contains($err, 'did not finish')
            || str_contains($err, 'not confirmed');
    }

    private static function hardSipFailure(SystemAgentResult $result): bool
    {
        $chain = $result->data['sip_chain'] ?? '';

        return is_string($chain) && in_array($chain, ['missing', 'drop_only', 'drop_before_allow'], true);
    }

    private static function allowListLive(SystemAgentResult $result): bool
    {
        $chain = $result->data['sip_chain'] ?? '';
        if ($chain === 'ok') {
            return true;
        }
        $geo = $result->data['geo_load'] ?? '';

        return $geo === 'loading' || $geo === 'ok';
    }

    private static function liveApplyResult(SystemAgentResult $result): SystemAgentResult
    {
        return new SystemAgentResult(
            true,
            'Your network is allowed. The country filter keeps loading in the background.',
            null,
            $result->data,
        );
    }

    private function readGeoLoadState(): string
    {
        $path = $this->stateDir() . '/geo-load.json';
        if (!$this->isReadableFile($path)) {
            return '';
        }
        $raw = @file_get_contents($path);
        if (!is_string($raw) || $raw === '') {
            return '';
        }
        try {
            $decoded = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return '';
        }
        if (!is_array($decoded)) {
            return '';
        }
        $state = $decoded['state'] ?? '';

        return is_string($state) ? $state : '';
    }

    private function throwIfListenFailed(SystemAgentResult $result): void
    {
        $listen = $result->data['listen_error'] ?? null;
        if (!is_string($listen) || trim($listen) === '') {
            return;
        }

        throw new ConflictException('Firewall reloaded. SSH or HTTPS listen failed: ' . trim($listen));
    }

    private static function applyErrorMessage(SystemAgentResult $result): string
    {
        $err = trim((string) ($result->error ?? $result->message));
        if ($err === 'forbidden') {
            return 'Captain Shield refused this login. Use captain or root on this host.';
        }
        $chain = isset($result->data['sip_chain']) && is_string($result->data['sip_chain'])
            ? $result->data['sip_chain']
            : '';
        if ($chain === '' && preg_match('/sip_chain=([a-z_]+)/', $err, $match) === 1) {
            $chain = $match[1];
        }
        if ($err === 'timeout' || str_contains($err, 'timed out') || str_contains($err, 'did not finish')) {
            $live = $chain !== '' ? ' Live SIP chain is ' . $chain . '.' : '';

            return 'Captain Shield apply did not finish in time. Not confirmed. Open Status or Apply again.' . $live;
        }
        if ($chain !== '' && $chain !== 'ok') {
            if (str_contains($err, 'SIP firewall')) {
                return $err;
            }
            $drop = $result->data['sip_drop_packets'] ?? 0;

            return sprintf(
                'SIP firewall is not allowing listed phones (sip_chain=%s, drop_packets=%s).',
                $chain,
                is_scalar($drop) ? (string) $drop : '0',
            );
        }
        if (strlen($err) > 400) {
            $err = ltrim(substr($err, -400));
        }

        return $err !== '' ? $err : 'Captain Shield apply failed';
    }

    /**
     * @param array<string, scalar> $args
     */
    private function applySoft(string $verb, array $args = []): void
    {
        if ($this->environment === 'test') {
            return;
        }
        $this->ensureDirs();
        $this->agent->call($verb, $args);
    }

    private function ensureDirs(): void
    {
        foreach ([$this->stateDir(), $this->desiredDir()] as $dir) {
            if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
                throw new RuntimeException('Cannot create ' . $dir);
            }
        }
    }

    /**
     * Keep desired/rtp.json aligned with Global SIP RTP range (always-open media ports).
     * Rewrites when missing or when the range drifted, then soft-applies so nft matches.
     */
    private function ensureRtpDesired(): void
    {
        try {
            $this->ensureDirs();
        } catch (\Throwable) {
            return;
        }
        $range = $this->rtpPorts->range();
        $path = $this->desiredDir() . '/rtp.json';
        $payload = [
            'start' => $range['start'],
            'end' => $range['end'],
            'always_open' => true,
            'source' => 'asterisk.global_sip',
        ];

        if ($this->isReadableFile($path)) {
            $existing = json_decode((string) @file_get_contents($path), true);
            if (is_array($existing)
                && (int) ($existing['start'] ?? 0) === $range['start']
                && (int) ($existing['end'] ?? 0) === $range['end']
                && !empty($existing['always_open'])
            ) {
                return;
            }
        }

        try {
            $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
        } catch (\Throwable) {
            return;
        }
        if (@file_put_contents($path, $json) === false) {
            return;
        }
        @chmod($path, 0644);
        // Push range to live nft without failing the status response.
        $this->applySoft('firewall.apply');
    }

    /** @param list<string> $entries */
    private function writeEntryList(string $name, array $entries): void
    {
        $entries = $this->dropCoveredEntries($entries);
        $this->writeDesired(
            $name,
            "# Managed by CaptainPBX Captain Shield\n" . ($entries === [] ? '' : implode("\n", $entries) . "\n"),
        );
        if ($name === 'block.permanent') {
            $this->pruneBlockMeta($entries);
        }
    }

    private function appendDesiredList(string $name, string $line): void
    {
        $lines = $this->readListFile($name);
        if (!in_array($line, $lines, true)) {
            $lines[] = $line;
        }
        $this->writeEntryList($name, $lines);
    }

    private function removeDesiredList(string $name, string $line): void
    {
        $lines = array_values(array_filter(
            $this->readListFile($name),
            static fn (string $row): bool => $row !== $line,
        ));
        $this->writeDesired($name, "# Managed by CaptainPBX Captain Shield\n" . ($lines === [] ? '' : implode("\n", $lines) . "\n"));
    }

    private function readPolicy(string $name): string
    {
        $path = $this->desiredDir() . '/' . $name;
        if (!$this->isReadableFile($path)) {
            return '';
        }

        return trim((string) @file_get_contents($path));
    }

    /** @return list<string> */
    private function readListFile(string $name): array
    {
        $path = $this->desiredDir() . '/' . $name;
        if (!$this->isReadableFile($path)) {
            return [];
        }
        $out = [];
        foreach (@file($path, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            $out[] = $line;
        }

        return array_values(array_unique($out));
    }

    /** @return list<string> */
    private function readEntryFile(string $name): array
    {
        return $this->readListFile($name);
    }

    /**
     * @param array<string, mixed> $default
     * @return array<string, mixed>
     */
    private function readJson(string $name, array $default): array
    {
        $path = $this->desiredDir() . '/' . $name;
        if (!$this->isReadableFile($path)) {
            return $default;
        }
        try {
            $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return $default;
        }

        return is_array($decoded) ? array_replace_recursive($default, $decoded) : $default;
    }

    /** @return list<string> */
    private function readResolved(string $which): array
    {
        return $this->readResolvedMap($which)['ips'];
    }

    /**
     * @return array{ips: list<string>, by_host: array<string, list<string>>}
     */
    private function readResolvedMap(string $which): array
    {
        $path = $this->stateDir() . '/resolved/' . $which . '.json';
        $empty = ['ips' => [], 'by_host' => []];
        if (!$this->isReadableFile($path)) {
            return $empty;
        }
        try {
            $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return $empty;
        }
        if (!is_array($decoded)) {
            return $empty;
        }
        $ips = $decoded['ips'] ?? [];
        $byHost = $decoded['by_host'] ?? [];
        $hosts = [];
        if (is_array($byHost)) {
            foreach ($byHost as $host => $list) {
                if (!is_string($host) || !is_array($list)) {
                    continue;
                }
                $hosts[strtolower($host)] = array_values(array_map('strval', $list));
            }
        }

        return [
            'ips' => is_array($ips) ? array_values(array_map('strval', $ips)) : [],
            'by_host' => $hosts,
        ];
    }

    /**
     * @param list<string> $entries
     * @param array<string, list<string>> $byHost
     * @return list<array{entry: string, kind: string, resolved: list<string>}>
     */
    private function describeEntries(array $entries, array $byHost): array
    {
        $out = [];
        foreach ($entries as $entry) {
            $kind = 'fqdn';
            if ($this->isCidr($entry)) {
                $kind = str_contains($entry, '/') ? 'cidr' : 'ip';
            }
            $resolved = $byHost[$entry] ?? [];
            if ($kind !== 'fqdn') {
                $resolved = [$entry];
            }
            $out[] = [
                'entry' => $entry,
                'kind' => $kind,
                'resolved' => $resolved,
            ];
        }

        return $out;
    }

    /**
     * @param list<string> $entries
     * @param array<string, list<string>> $byHost
     * @return list<array{
     *   entry: string,
     *   kind: string,
     *   resolved: list<string>,
     *   blocked_source: string,
     *   blocked_by: string|null,
     *   blocked_at: string|null,
     *   blocked_label: string
     * }>
     */
    private function describeBlockEntries(array $entries, array $byHost): array
    {
        $meta = $this->readBlockMeta();
        $out = [];
        foreach ($this->describeEntries($entries, $byHost) as $row) {
            $m = $meta[$row['entry']] ?? null;
            $source = is_array($m) ? (string) ($m['source'] ?? 'user') : 'unknown';
            $by = is_array($m) && isset($m['by']) && is_string($m['by']) && $m['by'] !== ''
                ? $m['by']
                : null;
            $at = is_array($m) && isset($m['at']) && is_string($m['at']) && $m['at'] !== ''
                ? $m['at']
                : null;
            $row['blocked_source'] = $source === 'ids' ? 'ids' : ($source === 'unknown' ? 'unknown' : 'user');
            $row['blocked_by'] = $by;
            $row['blocked_at'] = $at;
            $row['blocked_label'] = $this->blockedLabel($row['blocked_source'], $by);
            $out[] = $row;
        }

        return $out;
    }

    /**
     * @param list<mixed> $entries
     * @return list<array<string, mixed>>
     */
    /** A temporary ban lifts in nftables on its own; its row stays in the file until the next write. */
    public static function banStillActive(mixed $row, ?int $now = null): bool
    {
        if (!is_array($row)) {
            return false;
        }
        $until = strtotime((string) ($row['until'] ?? ''));

        return $until === false || $until > ($now ?? time());
    }

    private function presentBans(array $entries): array
    {
        $out = [];
        foreach ($entries as $row) {
            if (!self::banStillActive($row)) {
                continue;
            }
            $ip = (string) ($row['ip'] ?? '');
            if ($ip === '') {
                continue;
            }
            $reason = strtolower(trim((string) ($row['reason'] ?? 'ban')));
            $source = (string) ($row['source'] ?? '');
            if ($source === '') {
                $source = in_array($reason, self::IDS_JAILS, true) ? 'ids' : 'user';
            }
            $by = trim((string) ($row['by'] ?? ''));
            if ($by === '') {
                $by = $source === 'ids' ? $this->jailLabel($reason) : ($reason === 'manual' ? 'user' : $reason);
            }
            $out[] = [
                'ip' => $ip,
                'hours' => isset($row['hours']) ? (int) $row['hours'] : null,
                'reason' => $reason,
                'until' => $row['until'] ?? null,
                'source' => $source === 'ids' ? 'ids' : 'user',
                'by' => $by,
                'blocked_label' => $this->blockedLabel($source === 'ids' ? 'ids' : 'user', $by),
            ];
        }

        return $out;
    }

    private function blockedLabel(string $source, ?string $by): string
    {
        if ($source === 'ids') {
            return $by !== null && $by !== '' ? 'IDS · ' . $by : 'IDS';
        }
        if ($source === 'unknown' || $by === null || $by === '') {
            return $source === 'unknown' ? 'Unknown (before attribution)' : 'User';
        }

        return 'User · ' . $by;
    }

    private function jailLabel(string $jail): string
    {
        return match ($jail) {
            'web_login' => 'Web login',
            'sip_auth' => 'SIP auth',
            'sip_scan' => 'SIP scan',
            'ssh' => 'SSH',
            'manual' => 'Manual',
            default => $jail !== '' ? $jail : 'IDS',
        };
    }

    /** IDS temporary ban target - host IP by default; optional /24 for aggressive scanner blocking. */
    private function idsBanTarget(string $host): string
    {
        $scope = $this->readJson('ids.json', ['ban_scope' => 'ip'])['ban_scope'] ?? 'ip';
        if ($scope !== 'subnet24' || !filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return $host;
        }
        $parts = explode('.', $host);
        if (count($parts) !== 4) {
            return $host;
        }

        return $parts[0] . '.' . $parts[1] . '.' . $parts[2] . '.0/24';
    }

    /**
     * @return array{
     *   rows: list<array{service: string, ports: list<string>, exposure: string, detail: string}>,
     *   always_closed: list<string>
     * }
     */
    private function internetExposure(string $mode, string $sipMode): array
    {
        $listen = $this->listenPorts->firewallLabels();
        $adminOpen = $mode === 'open';
        $sipOpen = $sipMode === 'open';

        return [
            'rows' => [
                [
                    'service' => 'CaptainPBX UI & SSH',
                    'ports' => $listen['admin'],
                    'exposure' => $adminOpen ? 'open_to_internet' : 'whitelist_only',
                    'detail' => $adminOpen
                        ? 'Open to the internet (break-glass). Prefer whitelist only for the web UI and SSH.'
                        : 'Only the CaptainPBX UI & SSH whitelist (IPs, CIDRs, FQDNs) may connect.',
                ],
                [
                    'service' => 'SIP signaling',
                    'ports' => $listen['sip'],
                    'exposure' => $sipOpen ? 'open_to_internet' : 'whitelist_only',
                    'detail' => $sipOpen
                        ? 'Open to the internet. Prefer the SIP whitelist for phones and trunks.'
                        : 'Only the SIP whitelist (and UI & SSH whitelist) sources may signal.',
                ],
                [
                    'service' => 'RTP media',
                    'ports' => [$this->rtpPorts->firewallLabel()],
                    'exposure' => 'always_open',
                    'detail' => 'Always open. Configure the UDP range under Asterisk → Global SIP Settings; this firewall follows that range.',
                ],
            ],
            'always_closed' => ['tcp/5038 AMI', 'tcp/8088-8089 ARI', 'tcp/3306 MariaDB', 'tcp/6379 Redis'],
        ];
    }

    /** @param list<string> $entries @return list<string> */
    private function cidrsOnly(array $entries): array
    {
        return array_values(array_filter($entries, fn (string $e): bool => $this->isCidr($e)));
    }

    /** @param list<string> $countries @return list<string> */
    private function normalizeCountries(array $countries): array
    {
        $out = [];
        foreach ($countries as $code) {
            $code = strtoupper(trim((string) $code));
            if (in_array($code, self::COUNTRY_CODES, true)) {
                $out[] = $code;
            }
        }

        return array_values(array_unique($out));
    }

    private function normalizeEntry(string $value): string
    {
        $value = strtolower(trim($value));
        if ($value === '') {
            throw new ConflictException('Entry is required');
        }
        if ($this->isCidr($value)) {
            return $this->normalizeCidr($value);
        }
        if (!preg_match(self::FQDN_RE, $value)) {
            throw new ConflictException('Invalid IP, CIDR, or hostname');
        }

        return $value;
    }

    private function isCidr(string $value): bool
    {
        return (bool) preg_match(self::CIDR_RE, $value);
    }

    private function normalizeCidr(string $value): string
    {
        $value = trim($value);
        if ($value === '' || !preg_match(self::CIDR_RE, $value)) {
            throw new ConflictException('Invalid IP or CIDR');
        }
        if (str_contains($value, '.')) {
            $host = explode('/', $value, 2)[0];
            foreach (explode('.', $host) as $octet) {
                if ((int) $octet > 255) {
                    throw new ConflictException('Invalid IPv4 address');
                }
            }
        }

        return $value;
    }

    /**
     * Keep the wider network. A host or smaller subnet inside it is not written,
     * so nft can insert the network (192.168.1.0/24) instead of only 192.168.1.2.
     *
     * @param list<string> $entries
     * @return list<string>
     */
    private function dropCoveredEntries(array $entries): array
    {
        $kept = [];
        foreach ($entries as $entry) {
            if ($this->coveredByAnother($entries, $entry)) {
                continue;
            }
            $kept[] = $entry;
        }

        return array_values(array_unique($kept));
    }

    /** @param list<string> $entries */
    private function coveredByAnother(array $entries, string $entry): bool
    {
        foreach ($entries as $other) {
            if ($other === $entry) {
                continue;
            }
            if ($this->networkCovers($other, $entry)) {
                return true;
            }
        }

        return false;
    }

    private function networkCovers(string $outer, string $inner): bool
    {
        if (!str_contains($outer, '/') || !$this->isCidr($outer)) {
            return false;
        }
        if (!str_contains($inner, '/')) {
            return $this->ipInCidr($inner, $outer);
        }
        if (!$this->isCidr($inner)) {
            return false;
        }
        [$innerNet, $innerBits] = explode('/', $inner, 2);
        [, $outerBits] = explode('/', $outer, 2);
        if ((int) $innerBits <= (int) $outerBits) {
            return false;
        }

        return $this->ipInCidr($innerNet, $outer);
    }

    /** @param list<string> $entries */
    private function entryCoversIp(array $entries, string $ip): bool
    {
        foreach ($entries as $entry) {
            if ($entry === $ip) {
                return true;
            }
            if ($this->isCidr($entry) && $this->ipInCidr($ip, $entry)) {
                return true;
            }
        }
        $resolved = array_merge(
            $this->readResolved('admin'),
            $this->readResolved('sip'),
        );

        return in_array($ip, $resolved, true);
    }

    private function ipInCidr(string $ip, string $cidr): bool
    {
        if (!str_contains($cidr, '/')) {
            return $ip === $cidr;
        }
        [$subnet, $bits] = explode('/', $cidr, 2);
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            || !filter_var($subnet, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return $ip === $cidr;
        }
        $ipLong = ip2long($ip);
        $subLong = ip2long($subnet);
        $mask = -1 << (32 - (int) $bits);

        return ($ipLong & $mask) === ($subLong & $mask);
    }

    private function clientIp(): ?string
    {
        $request = $this->requestStack->getCurrentRequest();
        if ($request === null) {
            return null;
        }
        $ip = $request->getClientIp();
        if ($ip === null || $ip === '') {
            return null;
        }
        if (str_starts_with($ip, '::ffff:')) {
            $ip = substr($ip, 7);
        }

        return $ip;
    }

    private function rememberBan(string $ip, int $hours, string $reason): void
    {
        $data = $this->readJson('bans.active.json', ['entries' => []]);
        $entries = is_array($data['entries'] ?? null) ? $data['entries'] : [];
        $entries = array_values(array_filter(
            $entries,
            static fn ($row): bool => self::banStillActive($row) && ($row['ip'] ?? '') !== $ip,
        ));
        $isIds = in_array($reason, self::IDS_JAILS, true);
        $by = $isIds ? $this->jailLabel($reason) : $this->actorUsername();
        $entries[] = [
            'ip' => $ip,
            'hours' => $hours,
            'reason' => $reason,
            'source' => $isIds ? 'ids' : 'user',
            'by' => $by,
            'until' => gmdate('c', time() + ($hours * 3600)),
        ];
        $this->writeDesired('bans.active.json', json_encode(['entries' => $entries], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n");
    }

    private function forgetBan(string $ip): void
    {
        $data = $this->readJson('bans.active.json', ['entries' => []]);
        $entries = is_array($data['entries'] ?? null) ? $data['entries'] : [];
        $entries = array_values(array_filter(
            $entries,
            static fn ($row): bool => self::banStillActive($row) && ($row['ip'] ?? '') !== $ip,
        ));
        $this->writeDesired('bans.active.json', json_encode(['entries' => $entries], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n");
    }

    /**
     * @return array{source: string, by: string, actor_id: string|null, at: string, via: string}
     */
    private function stampBlockMeta(string $entry, string $via): array
    {
        $meta = $this->readBlockMeta();
        $row = [
            'source' => 'user',
            'by' => $this->actorUsername(),
            'actor_id' => $this->actorId(),
            'at' => gmdate('c'),
            'via' => $via,
        ];
        $meta[$entry] = $row;
        $this->writeBlockMeta($meta);

        return $row;
    }

    private function forgetBlockMeta(string $entry): void
    {
        $meta = $this->readBlockMeta();
        unset($meta[$entry]);
        $this->writeBlockMeta($meta);
    }

    /** @param list<string> $entries */
    private function pruneBlockMeta(array $entries): void
    {
        $meta = $this->readBlockMeta();
        $keep = array_fill_keys($entries, true);
        $next = [];
        foreach ($meta as $entry => $row) {
            if (isset($keep[$entry])) {
                $next[$entry] = $row;
            }
        }
        $this->writeBlockMeta($next);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function readBlockMeta(): array
    {
        $data = $this->readJson('block.meta.json', ['entries' => []]);
        $entries = $data['entries'] ?? [];
        if (!is_array($entries)) {
            return [];
        }
        $out = [];
        foreach ($entries as $key => $row) {
            if (is_string($key) && is_array($row)) {
                $out[$key] = $row;
            }
        }

        return $out;
    }

    /** @param array<string, array<string, mixed>> $meta */
    private function writeBlockMeta(array $meta): void
    {
        $this->writeDesired('block.meta.json', json_encode(['entries' => $meta], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n");
    }

    /**
     * @return array<string, mixed>
     */
    private function blockMetaFor(string $entry): array
    {
        return $this->readBlockMeta()[$entry] ?? [
            'source' => 'user',
            'by' => $this->actorUsername(),
        ];
    }

    private function actorUsername(): string
    {
        if ($this->requestStack->getCurrentRequest() === null) {
            $user = getenv('USER');

            return is_string($user) && $user !== '' ? $user : 'console';
        }

        return $this->session->identity()?->username ?? 'user';
    }

    private function actorId(): ?string
    {
        if ($this->requestStack->getCurrentRequest() === null) {
            return null;
        }

        return $this->session->identity()?->id;
    }

    /**
     * @param array<string, mixed>|null $before
     * @param array<string, mixed>|null $after
     */
    private function auditChange(string $action, string $entityType, string $entityId, ?array $before, ?array $after): void
    {
        $this->audit->record(new AuditEvent(
            $action,
            $entityType,
            TableKind::SYSTEM,
            $entityId,
            null,
            $before,
            $after,
        ));
    }
}
