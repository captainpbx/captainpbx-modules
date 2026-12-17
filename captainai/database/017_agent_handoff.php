<?php

declare(strict_types=1);

use CaptainPbx\CaptainCore\Database\Migration\Migration;
use CaptainPbx\CaptainCore\Database\Migration\OwnsTables;
use CaptainPbx\CaptainCore\Database\Schema\Schema;

return new class implements Migration, OwnsTables {
    private const SESSIONS = 'captainai_agent_sessions';

    public function module(): string
    {
        return 'captainai';
    }

    public function version(): string
    {
        return '017';
    }

    public function description(): string
    {
        return 'agent_handoff';
    }

    /** @return list<string> */
    public function ownedTables(): array
    {
        return [];
    }

    public function up(Schema $schema): void
    {
        $columns = [
            self::SESSIONS => ['timeline' => 'TEXT', 'after_result' => 'VARCHAR(16)', 'after_why' => 'VARCHAR(16)', 'after_at' => 'DATETIME'],
            'captainai_agents' => ['handoff' => 'TEXT'],
            'captainai_tenant_entitlements' => ['max_agent_calls' => 'INTEGER'],
        ];
        foreach ($columns as $table => $list) {
            foreach ($schema->hasTable($table) ? $list : [] as $column => $type) {
                if (!$schema->hasColumn($table, $column)) {
                    $schema->execute('ALTER TABLE ' . $table . ' ADD COLUMN ' . $column . ' ' . $type . ' NULL');
                }
            }
        }
        if (!$schema->hasTable(self::SESSIONS)) {
            return;
        }
        // Looked up at the start of every call.
        foreach (['caller_key', 'caller', 'linkedid'] as $column) {
            $name = 'captainai_agent_sessions_' . $column . '_at';
            if (!$schema->hasIndex(self::SESSIONS, $name)) {
                $schema->execute('CREATE INDEX ' . $name . ' ON ' . self::SESSIONS . ' (tenant_id, ' . $column . ', prepared_at)');
            }
        }
        $name = 'captainai_agent_sessions_after';
        if (!$schema->hasIndex(self::SESSIONS, $name)) {
            $schema->execute('CREATE INDEX ' . $name . ' ON ' . self::SESSIONS . ' (after_result, ended_at)');
        }
    }
};
