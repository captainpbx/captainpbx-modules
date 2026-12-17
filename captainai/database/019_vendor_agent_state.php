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
        return '019';
    }

    public function description(): string
    {
        return 'vendor_agent_state';
    }

    /** @return list<string> */
    public function ownedTables(): array
    {
        return [];
    }

    public function up(Schema $schema): void
    {
        $table = 'captainai_vendors';
        if ($schema->hasTable($table) && !$schema->hasColumn($table, 'agent_state')) {
            $schema->execute('ALTER TABLE ' . $table . ' ADD COLUMN agent_state TEXT NULL');
        }
    }
};
