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
        return '013';
    }

    public function description(): string
    {
        return 'agent_quality';
    }

    /** @return list<string> */
    public function ownedTables(): array
    {
        return [];
    }

    public function up(Schema $schema): void
    {
        $table = 'captainai_agent_sessions';
        if (!$schema->hasTable($table)) {
            return;
        }
        $columns = ['q_grade' => 'VARCHAR(8)', 'q_issues' => 'VARCHAR(190)', 'quality' => 'TEXT'];
        foreach (['reply', 'first', 'stt', 'llm', 'tts', 'rtt', 'jitter', 'pauses', 'mos'] as $c) {
            $columns['q_' . $c] = 'INTEGER';
        }
        foreach ($columns as $column => $type) {
            if (!$schema->hasColumn($table, $column)) {
                $schema->execute('ALTER TABLE ' . $table . ' ADD COLUMN ' . $column . ' ' . $type . ' NULL');
            }
        }
    }
};
