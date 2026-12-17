<?php

declare(strict_types=1);

use CaptainPbx\CaptainCore\Database\Migration\Migration;
use CaptainPbx\CaptainCore\Database\Migration\OwnsTables;
use CaptainPbx\CaptainCore\Database\Schema\Schema;

/** Voice agent settings move from fixed model columns to one list that each vendor defines. */
return new class implements Migration, OwnsTables {
    public function module(): string
    {
        return 'captainai';
    }

    public function version(): string
    {
        return '016';
    }

    public function description(): string
    {
        return 'vendor_agent_settings';
    }

    /** @return list<string> */
    public function ownedTables(): array
    {
        return [];
    }

    public function up(Schema $schema): void
    {
        $table = 'captainai_vendors';
        if (!$schema->hasTable($table)) {
            return;
        }
        if (!$schema->hasColumn($table, 'agent_settings')) {
            $schema->execute('ALTER TABLE ' . $table . ' ADD COLUMN agent_settings TEXT NULL');
        }
        $old = ['listen' => 'agent_listen_model', 'think_provider' => 'agent_think_provider', 'think' => 'agent_think_model'];
        $have = array_filter($old, static fn (string $c): bool => $schema->hasColumn($table, $c));
        if ($have === []) {
            return;
        }
        foreach ($schema->select('SELECT id, ' . implode(', ', $have) . ' FROM ' . $table) as $row) {
            $settings = [];
            foreach ($have as $key => $column) {
                $v = trim((string) ($row[$column] ?? ''));
                if ($v !== '') {
                    $settings[$key] = $v;
                }
            }
            if ($settings !== []) {
                $schema->execute('UPDATE ' . $table . ' SET agent_settings = ? WHERE id = ?', [json_encode($settings, JSON_THROW_ON_ERROR), $row['id']]);
            }
        }
        foreach ($have as $column) {
            $schema->execute('ALTER TABLE ' . $table . ' DROP COLUMN ' . $column);
        }
    }
};
