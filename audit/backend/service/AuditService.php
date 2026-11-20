<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Audit\Service;

use CaptainPbx\CaptainCore\Database\Connection;
use CaptainPbx\CaptainCore\Database\Ulid;
use CaptainPbx\CaptainCore\Http\ListPage;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;
use CaptainPbx\Modules\Audit\Repository\DatabaseAuditHook;
use DateTimeImmutable;
use DateTimeZone;
use Exception;

final class AuditService
{
    private const SKIP_TYPES = DatabaseAuditHook::SKIP_TABLES;

    private const ENTITY_LABELS = [
        'tenants_tenants' => 'Tenant',
        'extensions_extensions' => 'Extension',
        'devices_devices' => 'Phone',
        'users_profiles' => 'User',
        'users_user_tenants' => 'Tenant member',
        'users_user_roles' => 'Role assignment',
        'users_user_extensions' => 'Extension link',
        'groups_groups' => 'Group',
        'groups_memberships' => 'Group member',
        'auth_accounts' => 'Account',
        'settings_platform' => 'Settings',
        'asterisk_manager_users' => 'Asterisk user',
        'asterisk_settings' => 'Asterisk settings',
        'captainshield_firewall' => 'Captain Shield',
        'captainshield_blocklist' => 'Blocklist',
        'captainshield_ban' => 'Temporary ban',
        'captainshield_whitelist_admin' => 'UI & SSH whitelist',
        'captainshield_whitelist_sip' => 'SIP whitelist',
        'framework_modules' => 'Module',
        'settings_retention' => 'Retention',
        'users_user_platform_roles' => 'Platform role',
        'users_tenant_roles' => 'Tenant role',
        'users_user_tenant_roles' => 'Tenant role assignment',
        'ivr_flows' => 'IVR',
        'trunks_trunks' => 'Trunk',
        'inbound_routes' => 'Inbound route',
        'outbound_routes' => 'Outbound route',
        'moh_classes' => 'Music on hold',
        'ringgroups_ringgroups' => 'Ring group',
        'vm_mailboxes' => 'Voicemail mailbox',
        'api_tokens' => 'API token',
        'certs_certs' => 'Certificate',
        'prompts' => 'Prompt',
        'announcements' => 'Announcement',
        'recordings_settings' => 'Recording settings',
        'parking_lots' => 'Parking lot',
        'paging_groups' => 'Paging group',
        'businesshours_profiles' => 'Business hours',
        'featurecodes_overrides' => 'Feature code',
        'directory_extension_presence' => 'Presence',
        'queue_members' => 'Queue member',
        'queue_pause_sessions' => 'Pause session',
    ];

    private const ACTION_LABELS = [
        'insert' => 'Created',
        'update' => 'Updated',
        'delete' => 'Deleted',
        'login.success' => 'Signed in',
        'login.failure' => 'Sign-in failed',
        'logout' => 'Signed out',
        'credential.rotate' => 'Password changed',
        'users.staff.create' => 'Created staff',
        'users.role.assign' => 'Assigned role',
        'users.tenant_role.create' => 'Created role',
        'users.tenant_role.update' => 'Updated role',
        'users.tenant_role.delete' => 'Deleted role',
    ];

    private const ACTION_KEYS = [
        'insert' => 'created',
        'update' => 'updated',
        'delete' => 'deleted',
        'login.success' => 'login',
        'login.failure' => 'login_failed',
        'logout' => 'logout',
        'credential.rotate' => 'updated',
        'users.staff.create' => 'created',
        'users.role.assign' => 'updated',
        'users.tenant_role.create' => 'created',
        'users.tenant_role.update' => 'updated',
        'users.tenant_role.delete' => 'deleted',
    ];

    private const PRIMARY_TYPES = [
        'tenants_tenants' => 1,
        'extensions_extensions' => 2,
        'groups_groups' => 3,
        'users_profiles' => 4,
        'auth_accounts' => 5,
        'devices_devices' => 6,
        'users_user_roles' => 7,
        'users_user_tenants' => 8,
        'groups_memberships' => 9,
        'settings_platform' => 10,
        'asterisk_manager_users' => 11,
    ];

    private const HIDDEN_FIELDS = [
        'id',
        'tenant_id',
        'created_at',
        'updated_at',
        'deleted_at',
        'auth_account_id',
        'identity_id',
        'is_primary',
        'password_hash',
        'password_enc',
        'sip_secret',
        'secret',
        'secret_enc',
        'web_password',
        'token',
        'request_id',
        'user_agent',
        'endpoint_id',
        'failed_login_count',
        'locked_until',
        'last_login_at',
        'password_changed_at',
        'registered',
        'registered_at',
        'apply_state',
        'is_platform_admin',
        'provider',
    ];

    private const FIELD_LABELS = [
        'number' => 'Number',
        'display_name' => 'Name',
        'name' => 'Name',
        'slug' => 'Slug',
        'username' => 'Username',
        'login' => 'Username',
        'email' => 'Email',
        'status' => 'Status',
        'role' => 'Role',
        'role_id' => 'Role',
        'user_id' => 'User',
        'extension_id' => 'Extension',
        'group_id' => 'Group',
        'product_name' => 'Product name',
        'outbound_cid' => 'Outbound CID',
        'emergency_cid' => 'Emergency CID',
        'vm_enabled' => 'Voicemail',
        'vm_pin' => 'Voicemail PIN',
        'type' => 'Type',
        'label' => 'Label',
        'transport' => 'Transport',
        'codecs' => 'Codecs',
        'department' => 'Department',
        'mobile' => 'Mobile',
        'notes' => 'Notes',
        'entry' => 'Entry',
        'ip' => 'IP',
        'source' => 'Source',
        'by' => 'Blocked by',
        'reason' => 'Reason',
        'hours' => 'Ban hours',
        'via' => 'Via',
        'list' => 'List',
        'mode' => 'UI & SSH mode',
        'sip_mode' => 'SIP mode',
        'geo_mode' => 'Country mode',
        'admin_allow' => 'UI & SSH whitelist',
        'sip_allow' => 'SIP whitelist',
        'block_permanent' => 'Blocklist',
        'admin_countries' => 'UI & SSH countries',
        'sip_countries' => 'SIP countries',
        'ssh_per_minute' => 'SSH rate',
        'sip_per_second' => 'SIP rate',
        'enabled' => 'Enabled',
        'key_configured' => 'API key',
        'key_updated' => 'API key updated',
        'ban_scope' => 'Ban scope',
        'logged_in' => 'Logged in',
        'paused' => 'Paused',
        'paused_reason' => 'Pause reason',
        'state' => 'Presence',
        'dnd' => 'Do not disturb',
        'fwd_always' => 'Always forward',
        'member_name' => 'Member',
        'custom_label' => 'Label',
        'override' => 'Override',
    ];

    private ?string $resolvedTimezone = null;

    public function __construct(
        private readonly Connection $connection,
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
        private readonly CurrentTenant $current,
    ) {
    }

    public function timezone(): string
    {
        if ($this->resolvedTimezone !== null) {
            return $this->resolvedTimezone;
        }
        try {
            $rows = $this->connection->select('SELECT timezone FROM settings_platform LIMIT 1');
            $timezone = is_string($rows[0]['timezone'] ?? null) && $rows[0]['timezone'] !== ''
                ? (string) $rows[0]['timezone']
                : 'UTC';
            new DateTimeZone($timezone);
            $this->resolvedTimezone = $timezone;
        } catch (Exception) {
            $this->resolvedTimezone = 'UTC';
        }

        return $this->resolvedTimezone;
    }

    /**
     * @return array{
     *   events: list<array<string, mixed>>,
     *   page: int,
     *   per_page: int,
     *   total: int|null,
     *   page_count: int|null,
     *   has_more: bool
     * }
     */
    public function listPage(int $page = 1, int $perPage = 25, string $query = '', string $who = '', string $from = '', string $to = ''): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'audit.read');
        $perPage = ListPage::perPage($perPage, 25);
        $window = ListPage::window(ListPage::page($page), $perPage);
        $page = $window['page'];
        $query = trim($query);
        $who = trim($who);

        [$whereSql, $whereParams] = $this->listWhere($query, $who, $from, $to);
        if ($whereSql === null) {
            return [
                'events' => [],
                'page' => 1,
                'per_page' => $perPage,
                'total' => 0,
                'page_count' => 1,
                'has_more' => false,
            ];
        }

        $table = $this->connection->quoteIdentifier('audit_events');
        $groupExpr = "COALESCE(NULLIF(TRIM(request_id), ''), id)";
        $total = $this->countGroups($table, $groupExpr, $whereSql, $whereParams);
        $totals = ListPage::totals($total, $page, $perPage, 0, $page * $perPage < $total, $window['capped']);

        $groupRows = $this->connection->select(
            'SELECT ' . $groupExpr . ' AS grp, MAX(created_at) AS ts FROM ' . $table
            . ' WHERE ' . $whereSql
            . ' GROUP BY ' . $groupExpr
            . ' ORDER BY ts DESC'
            . ' LIMIT ' . ($perPage + 1) . ' OFFSET ' . $window['offset'],
            $whereParams,
        );
        $sliced = ListPage::slice($groupRows, $perPage);
        $groups = [];
        foreach ($sliced['items'] as $row) {
            $grp = trim((string) ($row['grp'] ?? ''));
            if ($grp !== '') {
                $groups[] = $grp;
            }
        }
        if ($groups === []) {
            return [
                'events' => [],
                'page' => $page,
                'per_page' => $perPage,
                'total' => $totals['total'] ?? 0,
                'page_count' => $totals['page_count'] ?? 1,
                'has_more' => false,
            ];
        }

        $place = implode(', ', array_fill(0, count($groups), '?'));
        $raw = $this->connection->select(
            'SELECT * FROM ' . $table
            . ' WHERE ' . $whereSql
            . ' AND ' . $groupExpr . ' IN (' . $place . ')'
            . ' ORDER BY created_at DESC',
            [...$whereParams, ...$groups],
        );
        $names = $this->actorNames($raw);
        $grouped = [];
        foreach ($raw as $row) {
            $requestId = trim((string) ($row['request_id'] ?? ''));
            $key = $requestId !== '' ? $requestId : (string) $row['id'];
            $grouped[$key][] = $row;
        }
        $events = [];
        foreach ($groups as $key) {
            if (!isset($grouped[$key])) {
                continue;
            }
            $events[] = $this->presentGroup($key, $grouped[$key], $names);
        }

        return [
            'events' => $events,
            'page' => $page,
            'per_page' => $perPage,
            'total' => $totals['total'],
            'page_count' => $totals['page_count'],
            'has_more' => $sliced['has_more'] || ($totals['page_count'] !== null && $page < $totals['page_count']),
        ];
    }

    /**
     * Logins and API tokens that have an audit row, plus current accounts.
     *
     * @return list<array{id: string, username: string}>
     */
    public function actors(): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'audit.read');
        $byName = [];
        $ctx = $this->current->context();
        if ($ctx->isTenant()) {
            $tenantSql = ' AND subject_tenant_id = ?';
            $tenantParams = [$ctx->tenantId()];
        } elseif (!$this->session->requireIdentity()->isPlatformAdmin) {
            return [];
        } else {
            $tenantSql = '';
            $tenantParams = [];
        }

        try {
            foreach ($this->connection->select(
                'SELECT actor_user_id, actor_username FROM audit_events'
                . ' WHERE (actor_user_id IS NOT NULL OR actor_username IS NOT NULL)' . $tenantSql
                . ' GROUP BY actor_user_id, actor_username'
                . ' LIMIT 500',
                $tenantParams,
            ) as $row) {
                $username = $this->displayActor(trim((string) ($row['actor_username'] ?? '')));
                $id = trim((string) ($row['actor_user_id'] ?? ''));
                if ($username === '') {
                    continue;
                }
                $byName[strtolower($username)] = [
                    'id' => $id,
                    'username' => $username,
                ];
            }
        } catch (\Throwable) {
        }

        try {
            foreach ($this->connection->select(
                'SELECT i.user_id AS id, a.username FROM users_user_identities i'
                . ' INNER JOIN auth_accounts a ON a.id = i.identity_id'
                . ' ORDER BY a.username ASC LIMIT 500',
            ) as $row) {
                $username = trim((string) ($row['username'] ?? ''));
                $id = trim((string) ($row['id'] ?? ''));
                if ($username === '') {
                    continue;
                }
                $key = strtolower($username);
                if (!isset($byName[$key])) {
                    $byName[$key] = ['id' => $id, 'username' => $username];
                } elseif ($id !== '' && ($byName[$key]['id'] ?? '') === '') {
                    $byName[$key]['id'] = $id;
                }
            }
        } catch (\Throwable) {
        }

        $out = array_values($byName);
        usort($out, static fn (array $a, array $b): int => strcasecmp($a['username'], $b['username']));

        return $out;
    }

    /**
     * @return list<array<string, mixed>>
     * @deprecated Prefer listPage() for large tables
     */
    public function list(int $limit = 200): array
    {
        return $this->listPage(1, max(1, min(100, $limit)), '')['events'];
    }

    /**
     * @return array{0: ?string, 1: list<mixed>} null where means no access / empty
     */
    private function listWhere(string $query, string $who = '', string $from = '', string $to = ''): array
    {
        $skipPlace = implode(', ', array_fill(0, count(self::SKIP_TYPES), '?'));
        $sql = 'entity_type NOT IN (' . $skipPlace . ')';
        $params = [...self::SKIP_TYPES];
        $ctx = $this->current->context();
        if ($ctx->isTenant()) {
            $sql .= ' AND subject_tenant_id = ?';
            $params[] = $ctx->tenantId();
        } elseif (!$this->session->requireIdentity()->isPlatformAdmin) {
            return [null, []];
        }

        $whoSql = $this->whoPredicate($who);
        if ($whoSql === false) {
            return [null, []];
        }
        if ($whoSql !== null) {
            $sql .= ' AND ' . $whoSql[0];
            array_push($params, ...$whoSql[1]);
        }

        $fromUtc = $this->parseBound($from, false);
        if ($fromUtc !== null) {
            $sql .= ' AND created_at >= ?';
            $params[] = $fromUtc;
        }
        $toUtc = $this->parseBound($to, true);
        if ($toUtc !== null) {
            $sql .= ' AND created_at <= ?';
            $params[] = $toUtc;
        }

        $query = trim($query);
        if ($query === '') {
            return [$sql, $params];
        }

        $needle = '%' . $this->escapeLike($query) . '%';
        $ors = [
            $this->like('entity_id'),
            $this->like('entity_type'),
            $this->like('ip_address'),
            $this->like('action'),
            $this->like('after_json'),
            $this->like('before_json'),
            $this->like('actor_username'),
        ];
        $orParams = [$needle, $needle, $needle, $needle, $needle, $needle, $needle];

        $actionKeys = [];
        $qLower = strtolower($query);
        foreach (self::ACTION_LABELS as $key => $label) {
            if (str_contains(strtolower($label), $qLower) || str_contains($key, $qLower)) {
                $actionKeys[] = $key;
            }
        }
        if ($actionKeys !== []) {
            $ors[] = 'action IN (' . implode(', ', array_fill(0, count($actionKeys), '?')) . ')';
            array_push($orParams, ...$actionKeys);
        }

        $entityTypes = [];
        foreach (self::ENTITY_LABELS as $type => $label) {
            if (str_contains(strtolower($label), $qLower) || str_contains($type, $qLower)) {
                $entityTypes[] = $type;
            }
        }
        if ($entityTypes !== []) {
            $ors[] = 'entity_type IN (' . implode(', ', array_fill(0, count($entityTypes), '?')) . ')';
            array_push($orParams, ...$entityTypes);
        }

        $actorIds = $this->actorIdsMatching($query);
        if ($actorIds !== []) {
            $ors[] = 'actor_user_id IN (' . implode(', ', array_fill(0, count($actorIds), '?')) . ')';
            array_push($orParams, ...$actorIds);
        }

        $sql .= ' AND (' . implode(' OR ', $ors) . ')';
        array_push($params, ...$orParams);

        return [$sql, $params];
    }

    /**
     * @return array{0: string, 1: list<mixed>}|null|false false = no matches
     */
    private function whoPredicate(string $who): array|false|null
    {
        $who = trim($who);
        if ($who === '') {
            return null;
        }
        $ors = ['actor_username = ?'];
        $params = [$who];
        if (str_starts_with($who, 'API token ')) {
            $ors[] = 'actor_username = ?';
            $params[] = 'api-token:' . substr($who, strlen('API token '));
        }
        if (Ulid::isValid($who)) {
            $ors[] = 'actor_user_id = ?';
            $params[] = $who;
        }
        $ids = $this->actorIdsMatching($who);
        $exact = [];
        foreach ($ids as $id) {
            $exact[] = $id;
        }
        try {
            foreach ($this->connection->select(
                'SELECT i.user_id AS id FROM users_user_identities i'
                . ' INNER JOIN auth_accounts a ON a.id = i.identity_id'
                . ' WHERE a.username = ? LIMIT 20',
                [$who],
            ) as $row) {
                $id = trim((string) ($row['id'] ?? ''));
                if ($id !== '') {
                    $exact[] = $id;
                }
            }
        } catch (\Throwable) {
        }
        $exact = array_values(array_unique($exact));
        if ($exact !== []) {
            $ors[] = 'actor_user_id IN (' . implode(', ', array_fill(0, count($exact), '?')) . ')';
            array_push($params, ...$exact);
        }

        return ['(' . implode(' OR ', $ors) . ')', $params];
    }

    private function parseBound(string $value, bool $end): ?string
    {
        $value = trim(str_replace('T', ' ', $value));
        if ($value === '') {
            return null;
        }
        $tz = new DateTimeZone($this->timezone());
        $parsed = DateTimeImmutable::createFromFormat('Y-m-d H:i:s.u', $value, $tz)
            ?: DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $value, $tz)
            ?: DateTimeImmutable::createFromFormat('Y-m-d H:i', $value, $tz)
            ?: DateTimeImmutable::createFromFormat('Y-m-d', $value, $tz);
        if ($parsed === false) {
            try {
                $parsed = new DateTimeImmutable($value, $tz);
            } catch (Exception) {
                return null;
            }
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1) {
            $parsed = $end
                ? $parsed->setTime(23, 59, 59)
                : $parsed->setTime(0, 0, 0);
        } elseif ($end && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $value) === 1) {
            $parsed = $parsed->setTime((int) $parsed->format('H'), (int) $parsed->format('i'), 59);
        }

        return $parsed->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }

    /**
     * @param list<mixed> $params
     */
    private function countGroups(string $table, string $groupExpr, string $whereSql, array $params): int
    {
        $rows = $this->connection->select(
            'SELECT COUNT(*) AS c FROM ('
            . 'SELECT ' . $groupExpr . ' AS grp FROM ' . $table
            . ' WHERE ' . $whereSql
            . ' GROUP BY ' . $groupExpr
            . ') grouped_audit',
            $params,
        );

        return max(0, (int) ($rows[0]['c'] ?? 0));
    }

    /** @return list<string> */
    private function actorIdsMatching(string $query): array
    {
        $needle = '%' . $this->escapeLike($query) . '%';
        $ids = [];
        try {
            foreach ($this->connection->select(
                'SELECT i.user_id AS id FROM users_user_identities i'
                . ' INNER JOIN auth_accounts a ON a.id = i.identity_id'
                . ' WHERE ' . $this->like('a.username')
                . ' LIMIT 50',
                [$needle],
            ) as $row) {
                $id = trim((string) ($row['id'] ?? ''));
                if ($id !== '') {
                    $ids[$id] = $id;
                }
            }
        } catch (\Throwable) {
        }
        try {
            foreach ($this->connection->select(
                'SELECT id FROM auth_accounts WHERE ' . $this->like('username') . ' LIMIT 50',
                [$needle],
            ) as $row) {
                $id = trim((string) ($row['id'] ?? ''));
                if ($id !== '') {
                    $ids[$id] = $id;
                }
            }
        } catch (\Throwable) {
        }
        try {
            foreach ($this->connection->select(
                'SELECT id FROM users_profiles WHERE ' . $this->like('display_name') . ' LIMIT 50',
                [$needle],
            ) as $row) {
                $id = trim((string) ($row['id'] ?? ''));
                if ($id !== '') {
                    $ids[$id] = $id;
                }
            }
        } catch (\Throwable) {
        }

        return array_values($ids);
    }

    private function like(string $expr): string
    {
        return $expr . " LIKE ? ESCAPE '\\'";
    }

    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array<string, string>
     */
    private function actorNames(array $rows): array
    {
        $ids = [];
        foreach ($rows as $row) {
            $id = trim((string) ($row['actor_user_id'] ?? ''));
            if ($id !== '') {
                $ids[$id] = $id;
            }
        }
        if ($ids === []) {
            return [];
        }
        $place = implode(', ', array_fill(0, count($ids), '?'));
        $params = array_values($ids);
        $out = [];
        try {
            foreach ($this->connection->select(
                'SELECT i.user_id, a.username FROM users_user_identities i'
                . ' INNER JOIN auth_accounts a ON a.id = i.identity_id'
                . ' WHERE i.user_id IN (' . $place . ')',
                $params,
            ) as $row) {
                $out[(string) $row['user_id']] = (string) $row['username'];
            }
        } catch (\Throwable) {
        }
        $missing = array_values(array_diff($ids, array_keys($out)));
        if ($missing === []) {
            return $out;
        }
        $place = implode(', ', array_fill(0, count($missing), '?'));
        try {
            foreach ($this->connection->select(
                'SELECT id, username FROM auth_accounts WHERE id IN (' . $place . ')',
                $missing,
            ) as $row) {
                $out[(string) $row['id']] = (string) $row['username'];
            }
        } catch (\Throwable) {
        }
        $still = array_values(array_diff($ids, array_keys($out)));
        if ($still === []) {
            return $out;
        }
        $place = implode(', ', array_fill(0, count($still), '?'));
        try {
            foreach ($this->connection->select(
                'SELECT id, display_name FROM users_profiles WHERE id IN (' . $place . ')',
                $still,
            ) as $row) {
                $out[(string) $row['id']] = (string) $row['display_name'];
            }
        } catch (\Throwable) {
        }

        return $out;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param array<string, string> $names
     * @return array<string, mixed>
     */
    private function presentGroup(string $key, array $rows, array $names): array
    {
        $primary = $this->pickPrimary($rows);
        $action = (string) $primary['action'];
        $after = $this->decode($primary['after_json'] ?? null);
        $before = $this->decode($primary['before_json'] ?? null);
        $who = $this->who($primary, $names, $after);
        $entity = $this->entityLabel((string) $primary['entity_type']);
        $target = $this->target($after) ?? $this->target($before) ?? '';
        $what = $target !== '' ? $entity . ' ' . $target : $entity;
        if (str_starts_with($action, 'login') || $action === 'logout') {
            $what = $who !== '—' ? $who : 'Account';
        }

        $request = $this->requestDetails($primary);

        return [
            'id' => (string) ($primary['id'] ?? $key),
            'when' => $this->formatWhen((string) ($primary['created_at'] ?? '')),
            'who' => $who,
            'who_id' => trim((string) ($primary['actor_user_id'] ?? '')) ?: null,
            'action' => $this->actionLabel($action),
            'action_key' => $this->actionKey($action),
            'entity' => $entity,
            'what' => $what,
            'details' => [
                'ip' => $request['ip'] ?? ($primary['ip_address'] ?? null),
                'request' => $this->requestRows($request),
                'changes' => $this->changes($rows),
            ],
        ];
    }

    private function actionLabel(string $action): string
    {
        if (isset(self::ACTION_LABELS[$action])) {
            return self::ACTION_LABELS[$action];
        }

        return $this->titleCase(str_replace(['.', '_'], ' ', $action));
    }

    private function actionKey(string $action): string
    {
        if (isset(self::ACTION_KEYS[$action])) {
            return self::ACTION_KEYS[$action];
        }
        if (str_contains($action, 'delete') || str_ends_with($action, '.failure')) {
            return str_contains($action, 'login') ? 'login_failed' : 'deleted';
        }
        if (str_contains($action, 'create') || $action === 'insert' || str_contains($action, 'login.success')) {
            return 'created';
        }

        return 'updated';
    }

    private function displayActor(string $username): string
    {
        $username = trim($username);
        if (str_starts_with($username, 'api-token:')) {
            return 'API token ' . substr($username, strlen('api-token:'));
        }

        return $username;
    }

    private function formatWhen(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }
        $utc = new DateTimeZone('UTC');
        $parsed = DateTimeImmutable::createFromFormat('Y-m-d H:i:s.u', $value, $utc)
            ?: DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $value, $utc);
        if ($parsed === false) {
            try {
                $parsed = new DateTimeImmutable($value, $utc);
            } catch (Exception) {
                return $value;
            }
        }

        return $parsed->setTimezone(new DateTimeZone($this->timezone()))->format('Y-m-d H:i:s T');
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, string>
     */
    private function requestDetails(array $row): array
    {
        $stored = $this->decode($row['request_json'] ?? null) ?? [];
        $fallback = [
            'ip' => $row['ip_address'] ?? null,
            'user_agent' => $row['user_agent'] ?? null,
            'request_id' => $row['request_id'] ?? null,
        ];
        $out = [];
        foreach ([...$fallback, ...$stored] as $key => $value) {
            if (is_string($value) && trim($value) !== '') {
                $out[(string) $key] = trim($value);
            }
        }

        return $out;
    }

    /**
     * @param array<string, string> $request
     * @return list<array{label: string, value: string}>
     */
    private function requestRows(array $request): array
    {
        $labels = [
            'ip' => 'IP address',
            'forwarded_for' => 'Forwarded for',
            'method' => 'Method',
            'path' => 'Path',
            'host' => 'Host',
            'scheme' => 'Scheme',
            'origin' => 'Origin',
            'referer' => 'Referer',
            'user_agent' => 'Browser',
            'accept_language' => 'Language',
            'request_id' => 'Request ID',
        ];
        $out = [];
        foreach ($labels as $key => $label) {
            if (isset($request[$key])) {
                $out[] = ['label' => $label, 'value' => $request[$key]];
            }
        }

        return $out;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array<string, mixed>
     */
    private function pickPrimary(array $rows): array
    {
        $best = $rows[0];
        $bestRank = 99;
        foreach ($rows as $row) {
            $action = (string) $row['action'];
            if (in_array($action, ['login.success', 'login.failure', 'logout'], true)) {
                return $row;
            }
            $rank = self::PRIMARY_TYPES[(string) $row['entity_type']] ?? 50;
            if ($rank < $bestRank) {
                $best = $row;
                $bestRank = $rank;
            }
        }

        return $best;
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, string> $names
     * @param array<string, mixed>|null $after
     */
    private function who(array $row, array $names, ?array $after): string
    {
        $stored = $this->displayActor(trim((string) ($row['actor_username'] ?? '')));
        if ($stored !== '') {
            return $stored;
        }
        $actor = trim((string) ($row['actor_user_id'] ?? ''));
        if ($actor !== '' && isset($names[$actor])) {
            return $this->displayActor($names[$actor]);
        }
        $login = trim((string) ($after['login'] ?? $after['username'] ?? ''));
        if ($login !== '') {
            return $this->displayActor($login);
        }
        $by = trim((string) ($after['by'] ?? ''));
        if ($by !== '') {
            return $by;
        }
        $source = strtolower(trim((string) ($after['source'] ?? '')));
        if ($source === 'ids') {
            return 'IDS';
        }

        return $actor !== '' ? $actor : '—';
    }

    /**
     * @param array<string, mixed>|null $row
     */
    private function target(?array $row): ?string
    {
        if ($row === null) {
            return null;
        }
        foreach (['number', 'display_name', 'member_name', 'name', 'slug', 'username', 'login', 'product_name', 'label', 'entry', 'ip'] as $key) {
            $value = trim((string) ($row[$key] ?? ''));
            if ($value !== '') {
                return $value;
            }
        }

        return null;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array{entity: string, field: string, before: string|null, after: string|null}>
     */
    private function changes(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            $entity = $this->entityLabel((string) $row['entity_type']);
            $before = $this->decode($row['before_json'] ?? null) ?? [];
            $after = $this->decode($row['after_json'] ?? null) ?? [];
            $keys = array_unique([...array_keys($before), ...array_keys($after)]);
            foreach ($keys as $key) {
                $name = (string) $key;
                if (in_array($name, self::HIDDEN_FIELDS, true) || $this->isSecretField($name)) {
                    continue;
                }
                $left = $this->scalar($before[$name] ?? null);
                $right = $this->scalar($after[$name] ?? null);
                if ($left === $right) {
                    continue;
                }
                $out[] = [
                    'entity' => $entity,
                    'field' => self::FIELD_LABELS[$name] ?? $this->titleCase($name),
                    'before' => $left,
                    'after' => $right,
                ];
            }
        }

        return $out;
    }

    private function entityLabel(string $type): string
    {
        return self::ENTITY_LABELS[$type] ?? $this->titleCase(str_replace('_', ' ', $type));
    }

    private function isSecretField(string $name): bool
    {
        return preg_match('/password|secret|token|credential|passwd|auth_key/i', $name) === 1;
    }

    private function titleCase(string $name): string
    {
        return ucfirst(str_replace('_', ' ', $name));
    }

    private function scalar(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_bool($value)) {
            return $value ? 'yes' : 'no';
        }
        if (is_array($value)) {
            return null;
        }

        return (string) $value;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decode(mixed $json): ?array
    {
        if (is_array($json)) {
            return $json;
        }
        if (!is_string($json) || $json === '') {
            return null;
        }
        $data = json_decode($json, true);

        return is_array($data) ? $data : null;
    }
}
