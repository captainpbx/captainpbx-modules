<?php

declare(strict_types=1);

use CaptainPbx\CaptainCore\Database\Migration\Migration;
use CaptainPbx\CaptainCore\Database\Migration\OwnsTables;
use CaptainPbx\CaptainCore\Database\Schema\Schema;

return new class implements Migration, OwnsTables {
    public function module(): string
    {
        return 'captainai';
    }

    public function version(): string
    {
        return '011';
    }

    public function description(): string
    {
        return 'agent_memory';
    }

    /** @return list<string> */
    public function ownedTables(): array
    {
        return [];
    }

    public function up(Schema $schema): void
    {
        foreach (['captainai_agents' => ['memory', 'faqs'], 'captainai_agent_sessions' => ['transcript']] as $table => $columns) {
            foreach ($columns as $column) {
                if ($schema->hasTable($table) && !$schema->hasColumn($table, $column)) {
                    $schema->execute('ALTER TABLE ' . $table . ' ADD COLUMN ' . $column . ' TEXT NULL');
                }
            }
        }
        // Earlier calls belong to their callers too.
        if ($schema->hasColumn('captainai_agent_sessions', 'caller_key')) {
            $schema->execute("UPDATE captainai_agent_sessions SET caller_key = REPLACE(caller, '+', '') WHERE caller_key IS NULL AND caller <> ''");
        }
    }
};
