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
        return '009';
    }

    public function description(): string
    {
        return 'agent_protection';
    }

    /** @return list<string> */
    public function ownedTables(): array
    {
        return [];
    }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable('captainai_agents') && !$schema->hasColumn('captainai_agents', 'protection')) {
            $schema->execute('ALTER TABLE captainai_agents ADD COLUMN protection TEXT NULL');
        }
    }
};
