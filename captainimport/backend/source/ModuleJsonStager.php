<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Source;

final class ModuleJsonStager
{
    /**
     * Explicit (module, config key) -> staging table. Nested Users.users is special-cased.
     * Unknown keys are skipped (names only).
     *
     * @var array<string, array<string, string>>
     */
    private const ALLOW = [
        'core' => [
            'incoming' => 'core_incoming',
            'trunks' => 'core_trunks',
            'routing' => 'outbound_routes',
            'devices' => 'devices',
            'sip' => 'sip',
            'featurecodes' => 'featurecodes',
            'did' => 'core_incoming',
            'outbound_routes' => 'outbound_routes',
            'outbound_route_patterns' => 'outbound_route_patterns',
            'outbound_route_trunks' => 'outbound_route_trunks',
            'outbound_route_sequence' => 'outbound_route_sequence',
        ],
        'fax' => [
            'users' => 'fax_users',
            'incoming' => 'fax_incoming',
        ],
        'callforward' => [
            'data' => 'callforward_data',
        ],
        'donotdisturb' => [
            'astdb' => 'dnd_astdb',
        ],
        'userman' => [
            'userman_users' => 'userman_users',
            'userman_users_settings' => 'userman_users_settings',
            'userman_groups' => 'userman_groups',
            'userman_groups_settings' => 'userman_groups_settings',
            'userman_directories' => 'userman_directories',
            'userman_users_groups' => 'userman_users_groups',
            'userman_groups_users' => 'userman_users_groups',
        ],
        'voicemail' => [
            'voicemail_admin' => 'voicemail_admin',
        ],
        'findmefollow' => [
            'findmefollow' => 'findmefollow',
            'fmstatus' => 'fmstatus',
        ],
        'contactmanager' => [
            'contactmanager_groups' => 'contactmanager_groups',
            'contactmanager_group_entries' => 'contactmanager_group_entries',
            'contactmanager_entry_numbers' => 'contactmanager_entry_numbers',
            'contactmanager_entry_emails' => 'contactmanager_entry_emails',
            'contactmanager_entry_speeddials' => 'contactmanager_entry_speeddials',
            'groups' => 'contactmanager_groups',
            'favorite' => 'favorite',
        ],
        'recordings' => [
            'recordings' => 'recordings',
            'data' => 'recordings',
        ],
        'announcement' => [
            'announcement' => 'announcement',
            'data' => 'announcement',
        ],
        'music' => [
            'music' => 'music',
            'data' => 'music',
        ],
        'queues' => [
            'queues_config' => 'queues_config',
            'queues_details' => 'queues_details',
        ],
        'ringgroups' => [
            'ringgroups' => 'ringgroups',
            'groups' => 'ringgroups',
        ],
        'ivr' => [
            'ivr_details' => 'ivr_details',
            'ivr_entries' => 'ivr_entries',
            'ivrs' => 'ivr_details',
            'entries' => 'ivr_entries',
        ],
        'timegroups' => [
            'timegroups_groups' => 'timegroups_groups',
            'timegroups_details' => 'timegroups_details',
        ],
        'timeconditions' => [
            'timeconditions' => 'timeconditions',
            'timegroups_groups' => 'timegroups_groups',
            'timegroups_details' => 'timegroups_details',
        ],
        'daynight' => [
            'daynight' => 'daynight',
        ],
        'conferences' => [
            'meetme' => 'meetme',
            'data' => 'meetme',
        ],
        'paging' => [
            'paging_config' => 'paging_config',
            'paging_groups' => 'paging_groups',
            'data' => 'paging_config',
        ],
        'parking' => [
            'parkplus' => 'parkplus',
        ],
        'featurecodeadmin' => [
            'featurecodes' => 'featurecodes',
        ],
        'pinsets' => [
            'pinsets' => 'pinsets',
            'listpinsets' => 'pinsets',
            'pinsetusage' => 'pinset_usage',
        ],
        'miscdests' => [
            'miscdests' => 'miscdests',
        ],
        'vmblast' => [
            'vmblast' => 'vmblast',
        ],
        'directory' => [
            'directory_details' => 'directory_details',
            'directory_entries' => 'directory_entries',
            'directories' => 'directory_details',
            'entries' => 'directory_entries',
        ],
        'languages' => [
            'languages' => 'languages',
        ],
        'setcid' => [
            'setcid' => 'setcid',
        ],
        'dynroute' => [
            'dynroute' => 'dynroute',
            'dynroutes' => 'dynroute',
        ],
        'disa' => [
            'disa' => 'disa',
        ],
        'callback' => [
            'callback' => 'callback',
        ],
        'customcontexts' => [
            'customcontexts' => 'customcontexts',
        ],
        'sipsettings' => [
            'kvstore_sipsettings' => 'kvstore_Sipsettings',
            'sipsettings' => 'sipsettings',
            'database' => 'sipsettings',
        ],
        'blacklist' => [
            'blacklist' => 'blacklist',
            'data' => 'blacklist',
        ],
        'cidlookup' => [
            'cidlookup' => 'cidlookup',
            'sources' => 'cidlookup',
        ],
        'manager' => [
            'outbound_routes' => 'outbound_routes',
            'outbound_route_patterns' => 'outbound_route_patterns',
            'outbound_route_trunks' => 'outbound_route_trunks',
            'outbound_route_sequence' => 'outbound_route_sequence',
        ],
    ];

    /** @var array<string, array<string, true>> */
    private array $skipped = [];

    /** @var array<string, array<string, int>> */
    private array $dropped = [];

    /** @var array<string, int> */
    private array $moduleRows = [];

    /** Module being ingested, for per-module row counts. */
    private string $module = '';

    public function __construct(
        private readonly StagingDatabase $staging,
    ) {
    }

    public function resetSkipped(): void
    {
        $this->skipped = [];
        $this->dropped = [];
        $this->moduleRows = [];
    }

    /**
     * @return array<string, list<string>>
     */
    public function skipped(): array
    {
        $out = [];
        foreach ($this->skipped as $module => $keys) {
            $names = array_keys($keys);
            sort($names);
            $out[$module] = $names;
        }
        ksort($out);

        return $out;
    }

    /**
     * @param array<string, mixed> $doc
     */
    public function ingest(\PDO $pdo, array $doc, string $entryName = ''): void
    {
        $module = $this->moduleId($doc, $entryName);
        $this->module = $module;
        if ($module !== '') {
            $this->staging->insert($pdo, 'staged_modules', ['module' => $module]);
        }
        $configs = $doc['configs'] ?? null;
        if (!is_array($configs)) {
            return;
        }
        foreach ($configs as $key => $value) {
            if (!is_string($key)) {
                continue;
            }
            $this->ingestKey($pdo, $module, $key, $value);
        }
    }

    /**
     * @param mixed $value
     */
    private function ingestKey(\PDO $pdo, string $module, string $key, mixed $value): void
    {
        if ($module === 'core' && strcasecmp($key, 'Users') === 0) {
            $this->coreUsers($pdo, $value);

            return;
        }
        if ($module === 'core' && strcasecmp($key, 'Trunks') === 0 && is_array($value) && isset($value['trunks']) && is_array($value['trunks'])) {
            $this->rows($pdo, 'core_trunks', $value['trunks']);
            $this->rows($pdo, 'trunk_dialpatterns', $value['dialpatterns'] ?? []);
            $tech = $value['techTables']['pjsip'] ?? [];
            $this->rows($pdo, 'pjsip', is_array($tech) ? $tech : []);

            return;
        }
        if ($module === 'voicemail' && in_array($key, ['mailboxData', 'voicemailConf'], true)) {
            $this->voicemailBundle($pdo, [$key => is_array($value) ? $value : []]);

            return;
        }
        if ($module === 'userman' && strcasecmp($key, 'usermantables') === 0) {
            if (!is_array($value)) {
                $this->skip($module, $key, $value);

                return;
            }
            foreach ($value as $inner => $rows) {
                if (!is_string($inner)) {
                    continue;
                }
                $table = $this->allow($module, $inner);
                if ($table === null) {
                    $this->skip($module, 'usermantables.' . $inner, $rows);
                    continue;
                }
                $this->rows($pdo, $table, $rows);
            }

            return;
        }
        if ($module === 'donotdisturb' && strcasecmp($key, 'astdb') === 0) {
            $this->dndRows($pdo, $value);

            return;
        }
        if ($module === 'callforward' && strcasecmp($key, 'data') === 0) {
            $this->callforwardRows($pdo, $value);

            return;
        }
        if ($module === 'callwaiting' && strcasecmp($key, 'data') === 0) {
            $this->callwaitingRows($pdo, $value);

            return;
        }
        if ($module === 'contactmanager' && strcasecmp($key, 'data') === 0) {
            $this->rows($pdo, 'contactmanager_flat', $value);

            return;
        }
        if ($module === 'queues' && strcasecmp($key, 'astdb') === 0) {
            $this->queuePenalty($pdo, $value);

            return;
        }
        if (strcasecmp($key, 'tables') === 0) {
            $this->unpackTables($pdo, $module, $value);

            return;
        }
        if (strcasecmp($key, 'astdb') === 0 || strcasecmp($key, 'astdbConfigs') === 0) {
            $this->skip($module, $key, $value);

            return;
        }
        $table = $this->allow($module, $key);
        if ($table === null) {
            $this->skip($module, $key, $value);

            return;
        }
        $this->rows($pdo, $table, $value);
    }

    /**
     * @param mixed $users
     */
    private function coreUsers(\PDO $pdo, mixed $users): void
    {
        if (!is_array($users)) {
            $this->skip('core', 'Users', $users);

            return;
        }
        if (isset($users['users']) && is_array($users['users'])) {
            $this->rows($pdo, 'core_users', $users['users']);
        }
        $astdb = $users['astdbConfigs'] ?? null;
        if (is_array($astdb)) {
            foreach ($astdb as $ext => $keys) {
                if (!is_array($keys)) {
                    continue;
                }
                foreach ($keys as $key => $val) {
                    $this->staging->insert($pdo, 'astdb', [
                        'extension' => (string) $ext,
                        'key' => (string) $key,
                        'value' => is_scalar($val) ? (string) $val : json_encode($val),
                    ]);
                }
            }
        }
        foreach ($users as $inner => $rest) {
            if (!is_string($inner) || $inner === 'users' || $inner === 'astdbConfigs') {
                continue;
            }
            $this->skip('core', 'Users.' . $inner, $rest);
        }
    }

    /**
     * @param array<string, mixed> $configs
     */
    private function voicemailBundle(\PDO $pdo, array $configs): void
    {
        $data = $configs['mailboxData'] ?? null;
        if (is_array($data)) {
            foreach ($this->flattenMailboxes($data) as $box) {
                $this->staging->insert($pdo, 'voicemail_mailboxes', $box);
            }
        }
        $conf = $configs['voicemailConf'] ?? null;
        if (!is_array($conf)) {
            return;
        }
        foreach ($conf as $context => $boxes) {
            if (!is_array($boxes) || $context === 'general') {
                continue;
            }
            foreach ($boxes as $ext => $line) {
                if (is_array($line)) {
                    $this->staging->insert($pdo, 'voicemail_mailboxes', [
                        'mailbox' => (string) ($line['mailbox'] ?? $ext),
                        'context' => (string) $context,
                        'pin' => (string) ($line['pwd'] ?? $line['password'] ?? $line['pin'] ?? ''),
                        'name' => (string) ($line['name'] ?? ''),
                        'email' => (string) ($line['email'] ?? ''),
                    ]);
                    continue;
                }
                if (!is_string($line) && !is_numeric($line)) {
                    continue;
                }
                $parsed = $this->parseVmLine((string) $ext, (string) $line);
                if ($parsed !== null) {
                    $parsed['context'] = (string) $context;
                    $this->staging->insert($pdo, 'voicemail_mailboxes', $parsed);
                }
            }
        }
    }

    /**
     * @param array<string, mixed> $data
     * @return list<array<string, mixed>>
     */
    private function flattenMailboxes(array $data): array
    {
        $out = [];
        foreach ($data as $context => $boxes) {
            if (!is_array($boxes)) {
                continue;
            }
            if (isset($boxes['pwd']) || isset($boxes['password']) || isset($boxes['pin']) || isset($boxes['mailbox'])) {
                $out[] = [
                    'mailbox' => (string) ($boxes['mailbox'] ?? $context),
                    'context' => 'default',
                    'pin' => (string) ($boxes['pwd'] ?? $boxes['password'] ?? $boxes['pin'] ?? ''),
                    'name' => (string) ($boxes['name'] ?? ''),
                    'email' => (string) ($boxes['email'] ?? ''),
                ];
                continue;
            }
            foreach ($boxes as $ext => $row) {
                if (!is_array($row)) {
                    continue;
                }
                $out[] = [
                    'mailbox' => (string) ($row['mailbox'] ?? $ext),
                    'context' => (string) $context,
                    'pin' => (string) ($row['pwd'] ?? $row['password'] ?? $row['pin'] ?? ''),
                    'name' => (string) ($row['name'] ?? ''),
                    'email' => (string) ($row['email'] ?? ''),
                ];
            }
        }

        return $out;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function parseVmLine(string $ext, string $line): ?array
    {
        if ($ext === '' || preg_match('/^[0-9]+$/', $ext) !== 1) {
            return null;
        }
        $parts = explode(',', $line);

        return [
            'mailbox' => $ext,
            'pin' => $parts[0] ?? '',
            'name' => $parts[1] ?? '',
            'email' => $parts[2] ?? '',
        ];
    }

    /**
     * @param mixed $value
     */
    private function callforwardRows(\PDO $pdo, mixed $value): void
    {
        if (!is_array($value)) {
            return;
        }
        foreach ($value as $id => $row) {
            if (!is_array($row)) {
                continue;
            }
            $numbers = is_array($row['numbers'] ?? null) ? $row['numbers'] : $row;
            $this->staging->insert($pdo, 'callforward_data', [
                'id' => (string) ($row['id'] ?? $id),
                'CF' => (string) ($numbers['CF'] ?? $row['CF'] ?? ''),
                'CFB' => (string) ($numbers['CFB'] ?? $row['CFB'] ?? ''),
                'CFU' => (string) ($numbers['CFU'] ?? $row['CFU'] ?? ''),
                'ringtimer' => (string) ($row['ringtimer'] ?? $numbers['ringtimer'] ?? ''),
            ]);
        }
    }

    /**
     * @param mixed $value
     */
    private function callwaitingRows(\PDO $pdo, mixed $value): void
    {
        if (!is_array($value)) {
            return;
        }
        foreach ($value as $ext => $row) {
            if (is_array($row) && array_key_exists('callwaiting_enable', $row)) {
                $this->insertRow($pdo, 'callwaiting_data', ['id' => (string) $ext, 'value' => $row['callwaiting_enable']]);
            }
        }
    }

    /**
     * @param mixed $value
     */
    private function dndRows(\PDO $pdo, mixed $value): void
    {
        if (!is_array($value)) {
            return;
        }
        foreach ($value as $key => $raw) {
            if (is_array($raw) && (isset($raw['DND']) || array_is_list($raw) === false)) {
                if (isset($raw['DND']) && is_array($raw['DND'])) {
                    foreach ($raw['DND'] as $id => $val) {
                        $this->staging->insert($pdo, 'dnd_astdb', [
                            'id' => (string) $id,
                            'value' => is_scalar($val) ? (string) $val : 'yes',
                        ]);
                    }
                    continue;
                }
                if (isset($raw['id'])) {
                    $this->staging->insert($pdo, 'dnd_astdb', [
                        'id' => (string) $raw['id'],
                        'value' => (string) ($raw['value'] ?? $raw['data'] ?? 'yes'),
                    ]);
                    continue;
                }
            }
            $id = $this->dndId((string) $key);
            if ($id === '' && is_array($raw)) {
                continue;
            }
            if ($id === '') {
                $id = $this->dndId(is_scalar($raw) ? (string) $raw : '');
            }
            $val = is_scalar($raw) ? (string) $raw : 'yes';
            if ($id !== '') {
                $this->staging->insert($pdo, 'dnd_astdb', ['id' => $id, 'value' => $val]);
            }
        }
    }

    private function dndId(string $key): string
    {
        $key = trim($key, '/');
        if (preg_match('#(?:^|/)DND/([^/]+)$#i', $key, $m) === 1) {
            return $m[1];
        }
        if (preg_match('#^DND/(.+)$#i', $key, $m) === 1) {
            return $m[1];
        }

        return $key !== '' && !str_contains(strtolower($key), 'dnd') ? $key : '';
    }

    /**
     * A `tables` object is several tables, not one row. Each inner key is a table name.
     *
     * @param mixed $value
     */
    private function unpackTables(\PDO $pdo, string $module, mixed $value): void
    {
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            $this->skip($module, 'tables', $value);

            return;
        }
        foreach ($value as $inner => $rows) {
            if (!is_string($inner)) {
                continue;
            }
            $table = $this->allow($module, $inner);
            if ($table === null && in_array(strtolower($inner), StagingDatabase::TABLES, true)) {
                $table = strtolower($inner);
            }
            if ($table === null) {
                $this->skip($module, 'tables.' . $inner, $rows);
                continue;
            }
            $this->rows($pdo, $table, $rows);
        }
    }

    /**
     * @param mixed $value
     */
    private function queuePenalty(\PDO $pdo, mixed $value): void
    {
        if (!is_array($value)) {
            $this->skip('queues', 'astdb', $value);

            return;
        }
        $rows = array_is_list($value) ? $value : [$value];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $map = $row['QPENALTY'] ?? $row['qpenalty'] ?? null;
            if (!is_array($map)) {
                continue;
            }
            foreach ($map as $path => $penalty) {
                if (!is_string($path) && !is_int($path)) {
                    continue;
                }
                $this->staging->insert($pdo, 'astdb', [
                    'family' => 'QPENALTY',
                    'key' => (string) $path,
                    'value' => is_scalar($penalty) ? (string) $penalty : '',
                ]);
            }
        }
    }

    /**
     * @param mixed $value
     */
    private function rows(\PDO $pdo, string $table, mixed $value): void
    {
        if (!is_array($value) || $value === []) {
            return;
        }
        if (array_is_list($value)) {
            foreach ($value as $row) {
                if (is_array($row)) {
                    $this->insertRow($pdo, $table, $row);
                }
            }

            return;
        }
        foreach ($value as $id => $row) {
            if (!is_array($row)) {
                continue;
            }
            if (array_is_list($row)) {
                foreach ($row as $inner) {
                    if (!is_array($inner)) {
                        continue;
                    }
                    $this->insertRow($pdo, $table, $this->withParentId($table, $inner, (string) $id));
                }
                continue;
            }
            $this->insertRow($pdo, $table, $this->withParentId($table, $row, (string) $id));
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function withParentId(string $table, array $row, string $id): array
    {
        if ($id === '') {
            return $row;
        }
        if (!isset($row['id']) || $row['id'] === '') {
            $row['id'] = $id;
        }
        if ($table === 'ivr_entries' && (!isset($row['ivr_id']) || $row['ivr_id'] === '')) {
            $row['ivr_id'] = $id;
        }

        return $row;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function insertRow(\PDO $pdo, string $table, array $row): void
    {
        foreach (array_keys($row) as $key) {
            if (is_int($key) || (is_string($key) && preg_match('/^[0-9]+$/', $key) === 1)) {
                throw new \RuntimeException('staged_row_numeric_keys');
            }
        }
        $this->staging->insert($pdo, $table, $row);
        if ($this->module !== '') {
            $this->moduleRows[$this->module] = ($this->moduleRows[$this->module] ?? 0) + 1;
        }
    }

    /**
     * @param array<string, mixed> $doc
     */
    private function moduleId(array $doc, string $entryName): string
    {
        $fromDoc = strtolower(trim((string) ($doc['module'] ?? '')));
        if ($fromDoc !== '') {
            return $fromDoc;
        }
        $base = basename(str_replace('\\', '/', $entryName));
        $fromFile = strtolower((string) preg_replace('/\.json$/i', '', $base));

        return $fromFile !== '' ? $fromFile : 'unknown';
    }

    private function allow(string $module, string $key): ?string
    {
        $map = self::ALLOW[$module] ?? [];
        if (isset($map[$key])) {
            return $map[$key];
        }
        $lower = strtolower($key);

        return $map[$lower] ?? null;
    }

    private function skip(string $module, string $key, mixed $value = null): void
    {
        $this->skipped[$module][$key] = true;
        $this->dropped[$module][$key] = ($this->dropped[$module][$key] ?? 0) + self::size($value);
    }

    /** Rows (for a list or a map of rows) or values (for a map of settings) a dropped key held; 0 when empty. */
    public static function size(mixed $value): int
    {
        if (is_array($value)) {
            $n = 0;
            foreach ($value as $inner) {
                $n += is_array($inner) ? ($inner === [] ? 0 : 1) : ($inner === null || $inner === '' || $inner === false ? 0 : 1);
            }

            return $n;
        }

        return $value === null || $value === '' || $value === false ? 0 : 1;
    }

    /**
     * What each module held that was not copied: module => key => rows or values.
     *
     * @return array<string, array<string, int>>
     */
    public function dropped(): array
    {
        $out = $this->dropped;
        foreach ($out as &$keys) {
            ksort($keys);
        }
        unset($keys);
        ksort($out);

        return $out;
    }

    /**
     * Rows copied into staging, per module.
     *
     * @return array<string, int>
     */
    public function moduleRows(): array
    {
        $out = $this->moduleRows;
        ksort($out);

        return $out;
    }
}
