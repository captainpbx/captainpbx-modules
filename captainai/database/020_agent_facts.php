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
        return '020';
    }

    public function description(): string
    {
        return 'agent_facts';
    }

    /** @return list<string> */
    public function ownedTables(): array
    {
        return [];
    }

    public function up(Schema $schema): void
    {
        $table = 'captainai_agents';
        if (!$schema->hasTable($table)) {
            return;
        }
        if (!$schema->hasColumn($table, 'facts')) {
            $schema->execute('ALTER TABLE ' . $table . ' ADD COLUMN facts TEXT NULL');
        }
    }
};
