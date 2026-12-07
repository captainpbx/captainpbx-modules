<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Source;

final class ModuleJsonStager
{
    public function __construct(
        private readonly StagingDatabase $staging,
    ) {
    }

    /**
     * @param array<string, mixed> $doc
     */
    public function ingest(\PDO $pdo, array $doc): void
    {
        $configs = $doc['configs'] ?? null;
        if (!is_array($configs)) {
            return;
        }
        $this->usersBundle($pdo, $configs['Users'] ?? $configs['users'] ?? null);
        $this->voicemailBundle($pdo, $configs);
        $this->findme($pdo, $configs);
        $tables = $configs['usermantables'] ?? null;
        if (is_array($tables)) {
            foreach ($tables as $key => $value) {
                if (!is_string($key)) {
                    continue;
                }
                $table = $this->tableName($key);
                if ($table !== null) {
                    $this->rows($pdo, $table, $value);
                }
            }
        }
        foreach ($configs as $key => $value) {
            if (!is_string($key) || !is_array($value)) {
                continue;
            }
            $table = $this->tableName($key);
            if ($table !== null) {
                $this->rows($pdo, $table, $value);
            }
        }
    }

    private function usersBundle(\PDO $pdo, mixed $users): void
    {
        if (!is_array($users)) {
            return;
        }
        if (isset($users['users']) && is_array($users['users'])) {
            $this->rows($pdo, 'users', $users['users']);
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
        if (is_array($conf)) {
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
    }

    /**
     * @param array<string, mixed> $configs
     */
    private function findme(\PDO $pdo, array $configs): void
    {
        foreach (['findmefollow', 'Findmefollow'] as $key) {
            if (isset($configs[$key]) && is_array($configs[$key])) {
                $this->rows($pdo, 'findmefollow', $configs[$key]);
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
        if ($ext === '' || !preg_match('/^[0-9]+$/', $ext)) {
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
    private function rows(\PDO $pdo, string $table, mixed $value): void
    {
        if (!is_array($value)) {
            return;
        }
        if ($value !== [] && array_is_list($value)) {
            foreach ($value as $row) {
                if (is_array($row)) {
                    $this->staging->insert($pdo, $table, $row);
                }
            }

            return;
        }
        foreach ($value as $id => $row) {
            if (is_array($row)) {
                if (!isset($row['id'])) {
                    $row['id'] = $id;
                }
                $this->staging->insert($pdo, $table, $row);
            }
        }
    }

    private function tableName(string $key): ?string
    {
        $direct = [
            'userman_users' => 'userman_users',
            'userman_users_settings' => 'userman_users_settings',
            'userman_groups' => 'userman_groups',
            'userman_groups_settings' => 'userman_groups_settings',
            'userman_directories' => 'userman_directories',
            'userman_users_groups' => 'userman_users_groups',
            'userman_groups_users' => 'userman_users_groups',
            'favorite' => 'favorite',
            'findmefollow' => 'findmefollow',
        ];
        if (isset($direct[$key])) {
            return $direct[$key];
        }
        if (in_array($key, StagingDatabase::TABLES, true)) {
            return $key;
        }

        return null;
    }
}
