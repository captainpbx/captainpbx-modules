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
        return '018';
    }

    public function description(): string
    {
        return 'agent_about';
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
        if (!$schema->hasColumn($table, 'about')) {
            $schema->execute('ALTER TABLE ' . $table . ' ADD COLUMN about TEXT NULL');
        }
        // Ready-made templates are gone.
        if ($schema->hasColumn($table, 'template')) {
            $schema->execute('ALTER TABLE ' . $table . ' DROP COLUMN template');
        }
    }
};
