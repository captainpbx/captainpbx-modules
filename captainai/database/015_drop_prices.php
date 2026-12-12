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
        return '015';
    }

    public function description(): string
    {
        return 'drop_prices';
    }

    /** @return list<string> */
    public function ownedTables(): array
    {
        return [];
    }

    public function up(Schema $schema): void
    {
        $drop = [
            'captainai_vendors' => ['price_minute_micros', 'price_kchar_micros', 'price_agent_minute_micros', 'currency'],
            'captainai_usage_records' => ['cost_micros', 'currency'],
        ];
        foreach ($drop as $table => $columns) {
            if (!$schema->hasTable($table)) {
                continue;
            }
            foreach ($columns as $column) {
                if ($schema->hasColumn($table, $column)) {
                    $schema->execute('ALTER TABLE ' . $table . ' DROP COLUMN ' . $column);
                }
            }
        }
    }
};
