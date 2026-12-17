<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Source;

final class StagingDatabase
{
    /** @var list<string> */
    public const TABLES = [
        'users',
        'core_users',
        'fax_users',
        'callforward_data',
        'callwaiting_data',
        'dnd_astdb',
        'staged_modules',
        'core_incoming',
        'fax_incoming',
        'core_trunks',
        'devices',
        'sip',
        'findmefollow',
        'fmstatus',
        'userman_users',
        'userman_users_settings',
        'userman_groups',
        'userman_groups_settings',
        'userman_directories',
        'userman_users_groups',
        'contactmanager_groups',
        'contactmanager_group_entries',
        'contactmanager_entry_numbers',
        'contactmanager_entry_emails',
        'contactmanager_entry_speeddials',
        'contactmanager_flat',
        'favorite',
        'trunks',
        'pjsip',
        'trunk_dialpatterns',
        'extensionroutes',
        'outbound_routes',
        'outbound_route_patterns',
        'outbound_route_trunks',
        'outbound_route_sequence',
        'pinsets',
        'pinset_usage',
        'incoming',
        'blacklist',
        'cidlookup',
        'ringgroups',
        'queues_config',
        'queues_details',
        'ivr_details',
        'ivr_entries',
        'recordings',
        'announcement',
        'music',
        'timegroups_groups',
        'timegroups_details',
        'timeconditions',
        'daynight',
        'meetme',
        'paging_config',
        'paging_groups',
        'parkplus',
        'featurecodes',
        'miscdests',
        'vmblast',
        'directory_details',
        'directory_entries',
        'languages',
        'setcid',
        'dynroute',
        'disa',
        'callback',
        'customcontexts',
        'kvstore_Sipsettings',
        'sipsettings',
        'voicemail_admin',
        'astdb',
        'voicemail_mailboxes',
        'cdr',
        'cel',
    ];

    public function open(string $path): \PDO
    {
        $pdo = new \PDO('sqlite:' . $path, null, null, [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
        ]);
        $pdo->exec('PRAGMA journal_mode=WAL');
        foreach (self::TABLES as $table) {
            $pdo->exec('CREATE TABLE IF NOT EXISTS "' . $table . '" (id INTEGER PRIMARY KEY AUTOINCREMENT, payload TEXT NOT NULL)');
        }

        return $pdo;
    }

    /**
     * @param array<string, mixed> $row
     */
    public function insert(\PDO $pdo, string $table, array $row): void
    {
        if (!in_array($table, self::TABLES, true)) {
            return;
        }
        $st = $pdo->prepare('INSERT INTO "' . $table . '" (payload) VALUES (:p)');
        $st->execute(['p' => json_encode($row, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE)]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function all(\PDO $pdo, string $table): array
    {
        if (!in_array($table, self::TABLES, true)) {
            return [];
        }
        $out = [];
        foreach ($pdo->query('SELECT payload FROM "' . $table . '"') ?: [] as $row) {
            $decoded = json_decode((string) $row['payload'], true);
            if (is_array($decoded)) {
                $out[] = $decoded;
            }
        }

        return $out;
    }

    /**
     * @return array<string, int>
     */
    public function counts(\PDO $pdo): array
    {
        $out = [];
        foreach (self::TABLES as $table) {
            $n = (int) $pdo->query('SELECT COUNT(*) FROM "' . $table . '"')->fetchColumn();
            if ($n > 0) {
                $out[$table] = $n;
            }
        }
        ksort($out);

        return $out;
    }
}
